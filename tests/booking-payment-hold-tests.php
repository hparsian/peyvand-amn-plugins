<?php
/**
 * آزمون مستقل «مهلت پرداخت» نوبت‌های پرداخت‌نشده (client-portal 1.21.0).
 * - ساخت نوبت کارت‌به‌کارت → hold_expires_at؛ اعتبار بسته و ثبت دستی بدون مهلت
 * - ارسال رسید مهلت را برمی‌دارد؛ رد آخرین رسید مهلت تازه می‌دهد
 * - اشغال بازه: مهلتِ گذشته پیش از کرون هم «آزاد»؛ انقضای پیش از درج داخل قفل
 * - کرون: شرطی، idempotent، بی‌اثر روی پرداخت‌شده/رسیددار؛ قاعده‌ی قدیمی زرین‌پال بدون پردازش دوباره
 * - یادآوری یک‌باره، رسید دیرهنگام (بازه آزاد / پر)، کیف پول بله، سقف نوبت پرداخت‌نشده
 * اجرا: php tests/booking-payment-hold-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    // ربات بله: نسخه‌ی ساختگی برای شمردن اعلان‌ها (فقط گفتگوهای متصل).
    final class Pam_Bot {
        public static array $sent = [];
        public static array $linked = [];
        public static function notify_user(int $user_id, string $text): int {
            if (empty(self::$linked[$user_id])) { return 0; }
            self::$sent[] = [$user_id, $text];
            return 1;
        }
    }
}

namespace ZoojDarman\ClientPortal {
    // کمکی‌های functions-helpers.php که create_manual_booking لازم دارد.
    function to_local_format(string $m): string { return $m; }
    function is_valid_mobile(string $m): bool { return (bool) preg_match('/^09\d{9}$/', $m); }
    function zdp_find_or_create_user_by_mobile(string $m) { return 500 + (int) substr($m, -2); }
    function zdp_set_user_mobile(int $u, string $m): void {}
}

namespace {
    use ZoojDarman\ClientPortal\Payment_Hold as H;
    use ZoojDarman\ClientPortal\Booking_State as S;
    use ZoojDarman\ClientPortal\Booking_Receipts as R;

    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "SKIP  (pdo_sqlite not available)\n";
        exit(0);
    }

    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-bale-api.php';
    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-wallet-store.php';
    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-wallet.php';

    final class Fake_Api extends Pam_Bale_Api {
        public array $calls = [];
        public function call(string $method, array $params = []): ?array { $this->calls[] = [$method, $params]; return ['ok' => true]; }
        public function send(string $chat_id, string $text, ?array $markup = null): void {}
        public function last_call(string $method): ?array { foreach (array_reverse($this->calls) as [$m, $p]) { if ($m === $method) { return $p; } } return null; }
    }

    global $wpdb;
    $wpdb = new Mini_WPDB();
    harness_create_tables(['bookings', 'packages', 'package_ledger', 'booking_state_log', 'booking_receipts', 'messages']);
    $wpdb->pdo->exec("CREATE TABLE wp_pam_wallet_payments (id INTEGER PRIMARY KEY AUTOINCREMENT, kind varchar(10) NOT NULL DEFAULT '', ref_id bigint NOT NULL DEFAULT 0, user_id bigint NOT NULL DEFAULT 0, pay_token varchar(40), amount_rial bigint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'pending', test_mode tinyint NOT NULL DEFAULT 0, chat_id varchar(64) NOT NULL DEFAULT '', payer_id varchar(64) NOT NULL DEFAULT '', charge_id varchar(80), provider_charge_id varchar(80) NOT NULL DEFAULT '', paid_amount bigint NOT NULL DEFAULT 0, note varchar(255) NOT NULL DEFAULT '', created_at datetime, updated_at datetime, paid_at datetime)");

    $cols = array_column($wpdb->pdo->query('PRAGMA table_info(wp_zdp_bookings)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    check('bookings has additive hold_expires_at / hold_reminder_sent_at / hold_expired_at', in_array('hold_expires_at', $cols, true) && in_array('hold_reminder_sent_at', $cols, true) && in_array('hold_expired_at', $cols, true));
    $installer = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-installer.php');
    check('installer DDL: nullable hold columns + index (additive, no default backfill)', str_contains($installer, 'hold_expires_at datetime NULL DEFAULT NULL') && str_contains($installer, 'KEY hold_expires_at (hold_expires_at)') && !preg_match('/UPDATE[^;]*hold_expires_at/i', $installer));
    $main = file_get_contents(ZDP_PLUGIN_DIR . 'pivand-amn-client-portal.php');
    check('ZDP_DB_VERSION bumped to at least 1.0.9', preg_match("/define\\('ZDP_DB_VERSION', '([0-9.]+)'\\)/", $main, $dbv) === 1 && version_compare($dbv[1], '1.0.9', '>='));

    update_option('zdp_services_list', [['id' => 'svc', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person']]);
    update_option('zdp_payment_method', 'manual');
    update_option('admin_email', 'admin@example.test');

    $security = new ZoojDarman\ClientPortal\Security();
    $booking  = new ZoojDarman\ClientPortal\Booking($security, new ZoojDarman\ClientPortal\Leads());
    S::boot($booking);

    $status_events = [];
    add_action('zdp_booking_status_changed', function ($id, $old, $new) use (&$status_events) { $status_events[] = [$id, $old, $new]; }, 50, 3);

    $clear_rl = function () {
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_'), ARRAY_FILTER_USE_KEY);
    };
    $date   = (new DateTimeImmutable('now', wp_timezone()))->modify('+3 days')->format('Y-m-d');
    $create = function (int $user, string $time, array $extra = []) use ($booking, $date, $clear_rl) {
        $clear_rl();
        return $booking->create_booking_internal($user, ['service_id' => 'svc', 'booking_date' => $date, 'booking_time' => $time, 'full_name' => 'مراجع آزمون'] + $extra);
    };
    $row     = fn (int $id) => $booking->get_booking($id);
    $utc     = fn (int $offset) => gmdate('Y-m-d H:i:s', time() + $offset);
    $set     = function (int $id, array $f) use ($wpdb) { $wpdb->update('wp_zdp_bookings', $f, ['id' => $id]); };
    $insert  = function (array $f) use ($wpdb, $date) {
        $wpdb->insert('wp_zdp_bookings', $f + ['user_id' => 90, 'service_name' => 'x', 'price' => '1800000', 'booking_date' => $date, 'booking_time' => '20:00', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $id = (int) $wpdb->insert_id;
        S::sync_from_legacy($id, 'test');
        return $id;
    };
    $inbox   = fn (int $u) => array_map(fn ($m) => (string) $m->message_text, $wpdb->get_results("SELECT message_text FROM wp_zdp_messages WHERE user_id = $u ORDER BY id"));
    $last    = fn (array $a) => $a ? (string) $a[count($a) - 1] : '';
    $sent_to = fn (int $u) => array_values(array_filter(Pam_Bot::$sent, fn ($s) => $s[0] === $u));
    $near    = fn (?string $v, int $offset) => $v !== null && $v !== '' && abs(strtotime($v . ' UTC') - (time() + $offset)) <= 90;
    $persian = fn (string $s) => (bool) preg_match('/[۰-۹]/u', $s) && !preg_match('/ساعت \d/', $s);

    // ───── ۰. تنظیمات ─────
    check('defaults: hold 30 minutes, unpaid cap 1 (ON)', H::minutes() === 30 && H::cap() === 1 && H::enabled());
    check('sanitize minutes: 0 disables, clamps 5..1440, Persian digits, invalid keeps current',
        H::sanitize_minutes('0', 30) === 0 && H::sanitize_minutes('3', 30) === 5 && H::sanitize_minutes('2000', 30) === 1440
        && H::sanitize_minutes('۴۵', 30) === 45 && H::sanitize_minutes('', 45) === 45 && H::sanitize_minutes('abc', 30) === 30 && H::sanitize_minutes('-5', 30) === 30);
    check('sanitize cap: 0 off, clamps to 20, invalid keeps current', H::sanitize_cap('0', 1) === 0 && H::sanitize_cap('99', 1) === 20 && H::sanitize_cap('x', 1) === 1 && H::sanitize_cap('2', 1) === 2);
    $sched = ZoojDarman\ClientPortal\Booking::add_cron_schedule([]);
    check('5-minute custom cron schedule registered', ($sched[H::CRON_SCHEDULE]['interval'] ?? 0) === 300 && has_filter('cron_schedules'));

    // ───── ۱. ساخت نوبت کارت‌به‌کارت → مهلت ─────
    $GLOBALS['__uid'] = 7;
    Pam_Bot::$linked = [7 => true, 9 => true, 11 => true, 12 => true, 21 => true];
    $r  = $create(7, '10:00');
    $a  = (int) ($r['data']['booking_id'] ?? 0);
    check('card booking created', $r['success'] && $a > 0 && $row($a)->status === 'در انتظار تایید واریز');
    check('creation sets hold_expires_at = now + 30 min (UTC)', $near($row($a)->hold_expires_at, 30 * 60));
    $ht = (string) ($r['data']['hold_text'] ?? '');
    check('creation text: «تا ساعت … واریز کنید … آزاد می‌شود» with Persian digits (Tehran time)',
        str_starts_with($ht, 'تا ') && str_contains($ht, 'واریز کنید و عکس رسید را بفرستید؛ بعد از آن زمان این نوبت آزاد می‌شود.') && $persian($ht)
        && (str_contains($ht, H::fa_digits((new DateTimeImmutable('@' . (time() + 1800)))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('H:i'))) || str_contains($ht, H::fa_digits((new DateTimeImmutable('@' . (time() + 1740)))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('H:i')))));
    check('AJAX/bot message carries the deadline', str_contains((string) $r['data']['message'], $ht) && ($r['data']['hold_expires_at'] ?? '') === $row($a)->hold_expires_at);
    check('deadline_label fixed sample: 17:35 UTC → ساعت ۲۱:۰۵ (Tehran)', str_ends_with(H::deadline_label(gmdate('Y-m-d') . ' 17:35:00'), 'ساعت ۲۱:۰۵'));

    // ───── ۲. سقف نوبت پرداخت‌نشده (پیش‌فرض روشن = ۱) ─────
    $r2 = $create(7, '11:00');
    check('cap ON by default: second payable booking refused with Persian message', !$r2['success'] && !empty($r2['data']['unpaid_cap']) && str_contains((string) $r2['data']['message'], 'نوبت پرداخت‌نشده'));
    check('refused booking inserted nothing', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_zdp_bookings WHERE booking_time = '11:00'") === 0);
    update_option(H::OPTION_CAP, 0);
    $r3 = $create(7, '11:00');
    check('cap 0 (off): second payable booking allowed', $r3['success']);
    $b11 = (int) $r3['data']['booking_id'];
    update_option(H::OPTION_CAP, 2);
    check('cap 2: third refused, message names the count', !$create(7, '13:00')['success']);
    delete_option(H::OPTION_CAP);
    $set($b11, ['status' => 'لغو شده']);
    check('expired hold does not count toward cap', (function () use ($set, $a, $utc) { $set($a, ['hold_expires_at' => $utc(-60)]); $n = H::count_active_unpaid_holds(7); $set($a, ['hold_expires_at' => $utc(1800)]); return $n === 0; })());

    // ───── ۳. اعتبار بسته و ثبت دستی بدون مهلت ─────
    add_filter('zdp_find_usable_package', fn ($v, $u, $s) => ['id' => 77], 10, 3);
    add_filter('zdp_consume_package_credit', fn ($v, $p, $u) => 5, 10, 3);
    $rc = $create(7, '16:00', ['use_credit' => true]);
    check('package-credit booking: confirmed, hold NULL, cap not applied', $rc['success'] && !empty($rc['data']['credit_used']) && $row((int) $rc['data']['booking_id'])->hold_expires_at === null && $row((int) $rc['data']['booking_id'])->status === 'تایید شده');
    $GLOBALS['__filters']['zdp_find_usable_package'] = [];
    $GLOBALS['__filters']['zdp_consume_package_credit'] = [];
    $rm = $booking->create_manual_booking(['full_name' => 'مراجع تلفنی', 'mobile' => '09120000033', 'booking_date' => $date, 'booking_time' => '17:00', 'session_type' => 'in_person', 'booking_source' => 'phone']);
    check('manual (reception) booking: hold NULL', $rm['success'] && $row((int) $rm['data']['booking_id'])->hold_expires_at === null);
    $old = $insert(['status' => 'در انتظار تایید واریز', 'booking_time' => '18:00', 'created_at' => $utc(-86400)]);
    H::run();
    check('pre-existing unpaid row (hold NULL) never expires and keeps occupying', $row($old)->status === 'در انتظار تایید واریز' && in_array('18:00', $booking->get_booked_slots($date), true));

    // ───── ۴. رسید مهلت را برمی‌دارد؛ رد آخرین رسید مهلت تازه می‌دهد ─────
    $out = $booking->save_receipt($a, 'zdp-receipts/2026/12/a.jpg');
    check('receipt clears hold, state awaiting reception', $out === 'normal' && $row($a)->hold_expires_at === null && S::get($a)['payment_state'] === 'receipt_submitted');
    $list = R::for_booking($a);
    $set($a, ['hold_reminder_sent_at' => $utc(-10)]);
    Pam_Bot::$sent = [];
    $rj = R::reject((int) $list[0]->id, 'مبلغ رسید با مبلغ نوبت یکی نیست');
    check('rejecting last pending receipt → fresh hold = now + 30 min, reminder flag reset', $rj['success'] && $near($row($a)->hold_expires_at, 1800) && $row($a)->hold_reminder_sent_at === null);
    $msgs = $inbox(7);
    check('rejection notice (panel + Bale) includes the new deadline', str_contains($last($msgs), 'واریز کنید و عکس رسید را بفرستید') && count($sent_to(7)) === 1 && str_contains($sent_to(7)[0][1], 'آزاد می‌شود'));
    $booking->save_receipt($a, 'zdp-receipts/2026/12/a2.jpg');
    $list = R::for_booking($a);
    R::reject((int) $list[1]->id, 'ارسال برای تست دوم');
    $booking->save_receipt($a, 'zdp-receipts/2026/12/a3.jpg');
    $wpdb->query("UPDATE wp_zdp_booking_receipts SET status = 'pending' WHERE booking_id = $a"); // دو رسید در انتظار
    $list = R::for_booking($a);
    $before = $row($a)->hold_expires_at;
    R::reject((int) $list[0]->id, 'یکی از دو رسید');
    check('rejecting a receipt while another is pending does not reset hold', $row($a)->hold_expires_at === $before);

    // ───── ۵. اشغال: مهلتِ گذشته پیش از کرون «آزاد» است ─────
    $GLOBALS['__uid'] = 9;
    $rb = $create(9, '12:00');
    $b9 = (int) $rb['data']['booking_id'];
    check('unexpired hold occupies the slot', in_array('12:00', $booking->get_booked_slots($date), true));
    $set($b9, ['hold_expires_at' => $utc(-60)]);
    check('expired hold is free in get_booked_slots even before cron', !in_array('12:00', $booking->get_booked_slots($date), true));
    $grid = $booking->get_booking_grid(5);
    $cell = null;
    foreach ($grid['days'] as $d) { if ($d['date'] === $date) { $cell = $d['slots']['12:00'] ?? null; } }
    check('booking grid shows the expired-hold slot as open', $cell === 'open');
    check('row still unpaid (cron not run yet)', $row($b9)->status === 'در انتظار تایید واریز');
    $GLOBALS['__audit'] = [];
    Pam_Bot::$sent = [];
    $GLOBALS['__uid'] = 10;
    $r10 = $create(10, '12:00');
    check('another client can book the slot held by an expired hold', $r10['success']);
    check('expired hold was expired first inside the lock (status ناموفق, hold_expired_at set)', $row($b9)->status === 'ناموفق' && !empty($row($b9)->hold_expired_at) && in_array('booking_payment_hold_expired', $GLOBALS['__audit'], true));
    check('expired client notified once (panel + Bale)', count($sent_to(9)) === 1 && str_contains($sent_to(9)[0][1], 'مهلت پرداخت نوبت') && str_contains($last($inbox(9)), 'زمان آزاد شد'));
    check('state synced: failed, reason «مهلت پرداخت تمام شد»', S::get($b9)['booking_state'] === 'failed' && (function () use ($b9) { $h = S::history($b9); return end($h)->reason === 'مهلت پرداخت تمام شد'; })());
    $set((int) $r10['data']['booking_id'], ['hold_expires_at' => $utc(1800)]);
    check('slot now occupied by the new booking', in_array('12:00', $booking->get_booked_slots($date), true));
    $mb = $booking->create_manual_booking(['full_name' => 'مراجع تلفنی', 'mobile' => '09120000044', 'booking_date' => $date, 'booking_time' => '19:00', 'session_type' => 'in_person', 'booking_source' => 'phone']);
    $exp19 = $insert(['status' => 'در انتظار تایید واریز', 'booking_time' => '09:00', 'hold_expires_at' => $utc(-60)]);
    $mb2 = $booking->create_manual_booking(['full_name' => 'مراجع تلفنی', 'mobile' => '09120000045', 'booking_date' => $date, 'booking_time' => '09:00', 'session_type' => 'in_person', 'booking_source' => 'phone']);
    check('manual-booking conflict check ignores an expired hold', $mb2['success'] && !str_contains((string) $mb2['data']['message'], 'توجه'));

    // ───── ۶. کرون: شرطی، idempotent، فقط پرداخت‌نشده‌ی بی‌رسید ─────
    $GLOBALS['__audit'] = [];
    Pam_Bot::$sent = [];
    $status_events = [];
    $c  = $insert(['user_id' => 21, 'status' => 'در انتظار تایید واریز', 'booking_time' => '14:00', 'booking_date' => '2030-01-02', 'hold_expires_at' => $utc(-120)]);
    $dr = $insert(['user_id' => 22, 'status' => 'در انتظار تایید واریز', 'booking_time' => '14:00', 'booking_date' => '2030-01-03', 'hold_expires_at' => $utc(-120)]);
    $wpdb->insert('wp_zdp_booking_receipts', ['booking_id' => $dr, 'user_id' => 22, 'file_path' => 'r.jpg', 'channel' => 'site', 'status' => 'pending', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $e  = $insert(['user_id' => 23, 'status' => 'در انتظار بررسی', 'booking_time' => '14:00', 'booking_date' => '2030-01-04', 'hold_expires_at' => $utc(-120), 'ref_id' => 'R1']);
    $f  = $insert(['user_id' => 24, 'status' => 'تایید شده', 'booking_time' => '14:00', 'booking_date' => '2030-01-05', 'hold_expires_at' => $utc(-120)]);
    $g  = $insert(['user_id' => 25, 'status' => 'در انتظار پرداخت', 'booking_time' => '14:00', 'booking_date' => '2030-01-06', 'created_at' => $utc(-40 * 60)]);
    $hh = $insert(['user_id' => 26, 'status' => 'در انتظار پرداخت', 'booking_time' => '14:00', 'booking_date' => '2030-01-07', 'created_at' => $utc(-40 * 60), 'hold_expires_at' => $utc(600)]);
    $i  = $insert(['user_id' => 27, 'status' => 'در انتظار پرداخت', 'booking_time' => '14:00', 'booking_date' => '2030-01-08', 'created_at' => $utc(-40 * 60), 'hold_expires_at' => $utc(-60)]);
    $run1 = $booking->run_payment_hold_cron();
    check('cron expires unpaid expired holds without receipt (card + gateway)', in_array($c, $run1['expired'], true) && in_array($i, $run1['expired'], true));
    check('cron skips: pending receipt, paid/awaiting reception, confirmed', !in_array($dr, $run1['expired'], true) && $row($dr)->status === 'در انتظار تایید واریز' && $row($e)->status === 'در انتظار بررسی' && $row($f)->status === 'تایید شده');
    check('legacy Zarinpal 30-min rule still works for rows without hold', $run1['legacy_expired'] === [$g] && $row($g)->status === 'ناموفق' && in_array('booking_pending_payment_expired', $GLOBALS['__audit'], true));
    check('no double handling: gateway row with unexpired hold untouched; hold-expired gateway row not in legacy list', $row($hh)->status === 'در انتظار پرداخت' && !in_array($i, $run1['legacy_expired'], true));
    check('legacy expiry is silent (no hold_expired_at)', empty($row($g)->hold_expired_at));
    $run2 = $booking->run_payment_hold_cron();
    $booking->expire_stale_pending_bookings(); // هوک ساعتی قدیمی
    check('cron idempotent: second run (and old hourly hook) changes nothing', $run2['expired'] === [] && $run2['legacy_expired'] === [] && $row($c)->status === 'ناموفق');
    check('expiry audit + notification exactly once', count(array_filter($GLOBALS['__audit'], fn ($x) => $x === 'booking_payment_hold_expired')) === count($run1['expired']) && count($sent_to(21)) === 1);
    check('expiry text: «مهلت پرداخت نوبت … تمام شد و زمان آزاد شد. برای رزرو دوباره «📅 رزرو نوبت» را بزنید.»', (bool) preg_match('/^⌛️ مهلت پرداخت نوبت .+ تمام شد و زمان آزاد شد\. برای رزرو دوباره «📅 رزرو نوبت» را بزنید\.$/u', $sent_to(21)[0][1]));
    check('expiry does not fire zdp_booking_status_changed (no generic «ناموفق» bot text)', $status_events === []);
    check('expire_one is conditional (already failed → false)', H::expire_one($c) === false);

    // ───── ۷. یادآوری یک‌باره ─────
    Pam_Bot::$sent = [];
    Pam_Bot::$linked[31] = true;
    $j = $insert(['user_id' => 31, 'status' => 'در انتظار تایید واریز', 'booking_time' => '15:00', 'booking_date' => '2030-02-01', 'hold_expires_at' => $utc(8 * 60)]);
    $k = $insert(['user_id' => 32, 'status' => 'در انتظار تایید واریز', 'booking_time' => '15:00', 'booking_date' => '2030-02-02', 'hold_expires_at' => $utc(25 * 60)]);
    $l = $insert(['user_id' => 33, 'status' => 'در انتظار تایید واریز', 'booking_time' => '15:00', 'booking_date' => '2030-02-03', 'hold_expires_at' => $utc(5 * 60)]);
    $wpdb->insert('wp_zdp_booking_receipts', ['booking_id' => $l, 'user_id' => 33, 'file_path' => 'r.jpg', 'channel' => 'site', 'status' => 'pending', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $rr1 = H::run();
    $rr2 = H::run();
    check('reminder sent when ≤10 min remain, not earlier, not with pending receipt', in_array($j, $rr1['reminded'], true) && !in_array($k, $rr1['reminded'], true) && !in_array($l, $rr1['reminded'], true));
    check('reminder sent once (flag)', $rr2['reminded'] === [] && count($sent_to(31)) === 1 && !empty($row($j)->hold_reminder_sent_at) && str_contains($sent_to(31)[0][1], 'یادآوری'));
    update_option(H::OPTION_MINUTES, 10);
    $m10 = $insert(['user_id' => 34, 'status' => 'در انتظار تایید واریز', 'booking_time' => '15:00', 'booking_date' => '2030-02-04', 'hold_expires_at' => $utc(8 * 60)]);
    check('very short hold (10 min): no reminder', !in_array($m10, H::run()['reminded'], true));
    delete_option(H::OPTION_MINUTES);

    // ───── ۸. رسید دیرهنگام ─────
    $GLOBALS['__uid'] = 11;
    $rl  = $create(11, '14:00');
    $b11 = (int) $rl['data']['booking_id'];
    $set($b11, ['hold_expires_at' => $utc(-60)]);
    H::run();
    check('late booking failed by hold', H::is_hold_expired_failure($row($b11)) && H::accepts_receipt($row($b11)));
    check('get_late_receipt_booking finds it (bot/panel fallback)', ($booking->get_late_receipt_booking(11)->id ?? 0) == $b11);
    $GLOBALS['__audit'] = [];
    $o1 = $booking->save_receipt($b11, 'zdp-receipts/2026/12/late1.jpg', 'bale');
    check('late receipt, slot still free → restored to awaiting reception', $o1 === 'late_revived' && $row($b11)->status === 'در انتظار تایید واریز' && $row($b11)->hold_expires_at === null && empty($row($b11)->hold_expired_at)
        && S::get($b11) === ['booking_state' => 'awaiting_reception', 'payment_state' => 'receipt_submitted'] && in_array('booking_late_receipt_revived', $GLOBALS['__audit'], true));
    check('revived booking occupies the slot again', in_array('14:00', $booking->get_booked_slots($date), true));

    $GLOBALS['__uid'] = 12;
    $rm12 = $create(12, '15:00');
    $b12  = (int) $rm12['data']['booking_id'];
    $set($b12, ['hold_expires_at' => $utc(-60)]);
    $GLOBALS['__uid'] = 13;
    check('other client takes the slot', $create(13, '15:00')['success'] && $row($b12)->status === 'ناموفق');
    $GLOBALS['__mails'] = [];
    $o2 = $booking->save_receipt($b12, 'zdp-receipts/2026/12/late2.jpg');
    $rc12 = R::for_booking($b12);
    check('late receipt, slot taken → booking stays failed, receipt stored (not deleted)', $o2 === 'late_slot_taken' && $row($b12)->status === 'ناموفق' && count($rc12) === 1 && $rc12[0]->file_path === 'zdp-receipts/2026/12/late2.jpg' && $row($b12)->receipt_path === 'zdp-receipts/2026/12/late2.jpg');
    check('client told reception will contact for refund/another time (panel inbox)', str_contains($last($inbox(12)), 'بازگرداندن وجه یا تعیین زمان دیگر'));
    check('admin emailed about the late receipt', count(array_filter($GLOBALS['__mails'], fn ($s) => str_contains($s, 'رسید دیرهنگام'))) === 1);
    check('state stays failed after late receipt (slot taken)', S::get($b12)['booking_state'] === 'failed');
    check('late receipt no longer offered after it was stored', $booking->get_late_receipt_booking(12) === null);
    $zp = $insert(['status' => 'ناموفق', 'booking_time' => '21:00']);
    check('ordinary failed booking (gateway cancel) does not accept receipts', !H::accepts_receipt($row($zp)));
    $wpdb->pdo->exec("UPDATE wp_zdp_bookings SET hold_expired_at = '" . $utc(-3 * 86400) . "' WHERE id = $c");
    check('late receipt window closes after 48h', !H::accepts_receipt($row($c)));

    // ───── ۹. کیف پول بله ─────
    update_option('pam_wallet_enabled', 1);
    $api    = new Fake_Api();
    $store  = new Pam_Wallet_Store();
    $wallet = new Pam_Wallet($api, $store);
    $GLOBALS['__uid'] = 14;
    $w   = (int) $create(14, '13:00')['data']['booking_id'];
    $pay = $wallet->ensure_payment(Pam_Wallet::KIND_BOOKING, $w, 14);
    check('wallet: unexpired hold is payable', $pay !== null && $store->payable_target('booking', $w) !== null);
    $payload = 'pw:' . (int) $pay['id'] . ':' . Pam_Wallet::sign((int) $pay['id'], (int) $pay['amount_rial'], (string) $pay['pay_token']);
    $q = ['id' => 'q1', 'currency' => 'IRR', 'invoice_payload' => $payload, 'total_amount' => (int) $pay['amount_rial']];
    check('wallet pre_checkout ok before expiry', $wallet->handle_pre_checkout($q) === true);
    $set($w, ['hold_expires_at' => $utc(-60)]);
    check('wallet pre_checkout refuses expired hold (even before cron)', $wallet->handle_pre_checkout(['id' => 'q2'] + $q) === false && ($api->last_call('answerPreCheckoutQuery')['ok'] ?? true) === false);
    H::run();
    check('wallet pre_checkout refuses after cron expiry too', $wallet->handle_pre_checkout(['id' => 'q3'] + $q) === false);
    $GLOBALS['__uid'] = 15;
    $w2 = (int) $create(15, '20:00')['data']['booking_id'];
    check('wallet successful payment (apply_paid) clears hold', $store->apply_paid('booking', $w2, 'BW-1', 'ch-1') && $row($w2)->hold_expires_at === null && $row($w2)->status === 'در انتظار بررسی');

    // ───── ۱۰. درگاه: پرداخت موفق مهلت را برمی‌دارد ─────
    $gp = $insert(['user_id' => 16, 'status' => 'در انتظار پرداخت', 'booking_time' => '16:00', 'booking_date' => '2030-03-01', 'hold_expires_at' => $utc(600)]);
    check('gateway paid clears hold', $booking->mark_gateway_paid($gp, 'Z-1') && $row($gp)->hold_expires_at === null);

    // ───── ۱۱. پیشخوان + خاموش ─────
    $lbl = H::admin_label((object) ['status' => 'در انتظار تایید واریز', 'hold_expires_at' => $utc(24 * 60 + 30)]);
    check('admin list: remaining minutes in Persian', str_contains($lbl, '۲۵ دقیقه تا پایان مهلت پرداخت'));
    check('admin list: «مهلت پرداخت تمام شد» for expired / failed-by-hold', H::admin_label($row($b12)) === 'مهلت پرداخت تمام شد' && H::admin_label((object) ['status' => 'در انتظار تایید واریز', 'hold_expires_at' => $utc(-5)]) === 'مهلت پرداخت تمام شد');
    check('admin list: nothing for paid/no-hold rows', H::admin_label($row($f)) === '' && H::admin_label($row($old)) === '');

    update_option(H::OPTION_MINUTES, 0);
    $GLOBALS['__uid'] = 17;
    $off = $create(17, '11:00');
    check('hold disabled (0): new booking has no hold', $off['success'] && $row((int) $off['data']['booking_id'])->hold_expires_at === null && ($off['data']['hold_text'] ?? 'x') === '');
    $dz = $insert(['status' => 'در انتظار تایید واریز', 'booking_time' => '13:00', 'booking_date' => '2030-04-01', 'hold_expires_at' => $utc(-60)]);
    check('hold disabled: expired hold keeps occupying (kill switch) and cron does not expire it', in_array('13:00', $booking->get_booked_slots('2030-04-01'), true) && H::run()['expired'] === [] && $row($dz)->status === 'در انتظار تایید واریز');
    delete_option(H::OPTION_MINUTES);

    echo "\n" . $GLOBALS['__pass'] . ' passed, ' . $GLOBALS['__fail'] . " failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
