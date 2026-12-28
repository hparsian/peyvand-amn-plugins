<?php
/**
 * آزمون مستقل ماشین حالت نوبت (client-portal 1.17.0).
 * - نگاشت status قدیمی → booking_state/payment_state و پرکردن اولیه
 * - کارت‌به‌کارت: رسیدهای متعدد، رد با دلیل + اعلان پنل/بله، تأیید
 * - درگاه: پرداخت ≠ تأیید (منتظر تأیید پذیرش)، تأیید نهایی پذیرش
 * - انتقال‌های غیرمجاز، تاریخچه (چه کسی/کی/چرا)، نقش «پذیرش»
 * اجرا: php tests/booking-state-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';
    // نقش‌ها (حداقل لازم برای Reception_Role)
    final class WP_Role {
        public array $capabilities;
        public function __construct(public string $name, array $caps) { $this->capabilities = $caps; }
        public function add_cap($c, $g = true) { $this->capabilities[$c] = $g; }
        public function has_cap($c) { return !empty($this->capabilities[$c]); }
    }
    final class WP_User {
        public function __construct(public int $ID, public array $caps = []) {}
        public function has_cap($c) { return !empty($this->caps[$c]); }
    }
    $GLOBALS['__roles'] = ['administrator' => new WP_Role('administrator', ['manage_options' => true, 'edit_posts' => true])];
    function get_role($r) { return $GLOBALS['__roles'][$r] ?? null; }
    function add_role($r, $name, $caps) { $GLOBALS['__roles'][$r] = new WP_Role($r, $caps); return $GLOBALS['__roles'][$r]; }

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

    use ZoojDarman\ClientPortal\Booking_State as S;
    use ZoojDarman\ClientPortal\Booking_Receipts as R;
    use ZoojDarman\ClientPortal\Reception_Role as Role;

    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "SKIP  (pdo_sqlite not available)\n";
        exit(0);
    }

    global $wpdb;
    $wpdb = new Mini_WPDB();
    harness_create_tables(['bookings', 'packages', 'package_ledger', 'booking_state_log', 'booking_receipts', 'messages']);
    $cols = array_column($wpdb->pdo->query('PRAGMA table_info(wp_zdp_bookings)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    check('bookings has additive booking_state + payment_state, keeps status', in_array('booking_state', $cols, true) && in_array('payment_state', $cols, true) && in_array('status', $cols, true));

    update_option('zdp_services_list', [
        ['id' => 'svc_ind_inp', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person'],
    ]);

    $security = new ZoojDarman\ClientPortal\Security();
    $booking  = new ZoojDarman\ClientPortal\Booking($security, new ZoojDarman\ClientPortal\Leads());
    $packages = new ZoojDarman\ClientPortal\Packages($security, $booking);
    S::boot($booking);

    $confirm_notices = 0;
    add_action('zdp_booking_confirmed_for_client', function () use (&$confirm_notices) { $confirm_notices++; }, 10, 1);
    $clear_rl = function () {
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_'), ARRAY_FILTER_USE_KEY);
    };
    $state = fn (int $id) => S::get($id);
    $legacy = fn (int $id) => (string) $booking->get_booking($id)->status;
    $lastHist = function (int $id) { $h = S::history($id); return $h ? $h[count($h) - 1] : (object) ['reason' => '', 'legacy_status' => '', 'forced' => 0]; };

    // ───── ۱. پرکردن اولیه از status قدیمی ─────
    $legacy_rows = [
        ['در انتظار پرداخت', '1800000', '', ''],
        ['در انتظار تایید واریز', '1800000', '', ''],
        ['در انتظار تایید واریز', '1800000', 'zdp-receipts/2026/12/r1.jpg', ''],
        ['تایید شده', '1800000', 'zdp-receipts/2026/12/r2.jpg', 'DP-ABC123'],
        ['فعال', '0', '', ''],
        ['انجام شده', '1800000', '', 'A1'],
        ['لغو شده', '1800000', '', ''],
        ['ناموفق', '1800000', '', ''],
        ['در انتظار بررسی', '1800000', '', 'Z99'],
    ];
    $ids = [];
    foreach ($legacy_rows as [$st, $price, $rp, $ref]) {
        $wpdb->insert('wp_zdp_bookings', ['user_id' => 50, 'service_name' => 'x', 'price' => $price, 'booking_date' => '2026-12-01', 'booking_time' => '10:00', 'status' => $st, 'ref_id' => $ref, 'receipt_path' => $rp, 'created_at' => gmdate('Y-m-d H:i:s')]);
        $ids[] = (int) $wpdb->insert_id;
    }
    $n = S::backfill();
    check('backfill filled every legacy row', $n === count($legacy_rows));
    $expect = [
        ['pending_payment', 'pending_gateway'], ['pending_payment', 'unpaid'], ['awaiting_reception', 'receipt_submitted'],
        ['confirmed', 'paid'], ['confirmed', 'none'], ['completed', 'paid'], ['cancelled', 'paid'], ['failed', 'failed'], ['awaiting_reception', 'paid'],
    ];
    foreach ($ids as $i => $id) {
        $s = $state($id);
        check("backfill «{$legacy_rows[$i][0]}» → {$expect[$i][0]}/{$expect[$i][1]}", $s['booking_state'] === $expect[$i][0] && $s['payment_state'] === $expect[$i][1]);
    }
    check('backfill is idempotent', S::backfill() === 0);
    check('backfill writes no history rows', (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_zdp_booking_state_log') === 0);
    check('backfill copies existing receipts (pending / accepted)', count(R::for_booking($ids[2])) === 1 && R::for_booking($ids[2])[0]->status === 'pending' && R::for_booking($ids[3])[0]->status === 'accepted');
    check('legacy status untouched by backfill', $legacy($ids[3]) === 'تایید شده' && $legacy($ids[0]) === 'در انتظار پرداخت');

    // ───── ۲. کارت‌به‌کارت: رسیدهای متعدد، رد با دلیل، تأیید ─────
    update_option('zdp_payment_method', 'manual');
    $GLOBALS['__uid'] = 7;
    $date = (new DateTimeImmutable('now', wp_timezone()))->modify('+3 days')->format('Y-m-d');
    $r = $booking->create_booking_internal(7, ['service_id' => 'svc_ind_inp', 'booking_date' => $date, 'booking_time' => '10:00', 'full_name' => 'مراجع آزمون']);
    $clear_rl();
    $b = (int) $r['data']['booking_id'];
    check('manual booking → pending_payment/unpaid, legacy «در انتظار تایید واریز»', $state($b) === ['booking_state' => 'pending_payment', 'payment_state' => 'unpaid'] && $legacy($b) === 'در انتظار تایید واریز');

    $booking->save_receipt($b, 'zdp-receipts/2026/12/a.jpg');
    check('receipt → «منتظر تأیید پذیرش» / receipt_submitted', $state($b) === ['booking_state' => 'awaiting_reception', 'payment_state' => 'receipt_submitted']);
    $booking->save_receipt($b, 'zdp-receipts/2026/12/b.jpg', 'bale');
    $list = R::for_booking($b);
    check('second receipt kept as a separate row (multiple receipts per payment)', count($list) === 2 && $list[0]->status === 'pending' && $list[1]->status === 'pending' && $list[1]->channel === 'bale');
    check('legacy receipt_path points to latest receipt', (string) $booking->get_booking($b)->receipt_path === 'zdp-receipts/2026/12/b.jpg');

    check('reject without reason refused', R::reject((int) $list[0]->id, ' ')['success'] === false && R::get((int) $list[0]->id)->status === 'pending');
    Pam_Bot::$linked[7] = true;
    $rj = R::reject((int) $list[0]->id, 'مبلغ رسید با مبلغ نوبت یکی نیست');
    check('reject first receipt with reason', $rj['success'] && R::get((int) $list[0]->id)->status === 'rejected' && R::get((int) $list[0]->id)->rejection_reason === 'مبلغ رسید با مبلغ نوبت یکی نیست' && (int) R::get((int) $list[0]->id)->reviewed_by === 7);
    check('other receipt still pending → booking stays awaiting reception', $state($b)['booking_state'] === 'awaiting_reception');
    R::reject((int) $list[1]->id, 'تصویر ناخواناست');
    check('all receipts rejected → pending_payment / receipt_rejected', $state($b) === ['booking_state' => 'pending_payment', 'payment_state' => 'receipt_rejected']);
    check('legacy receipt_path cleared so the panel shows the upload form again', (string) $booking->get_booking($b)->receipt_path === '' && $legacy($b) === 'در انتظار تایید واریز');
    check('panel shows latest rejection reason', R::latest_rejection($b) !== null && R::latest_rejection($b)->rejection_reason === 'تصویر ناخواناست');
    $msgs = (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_zdp_messages WHERE user_id = 7 AND message_text LIKE '%رد شد%'");
    check('client notified in panel inbox for each rejection', $msgs === 2);
    check('client notified on Bale (linked chat) with reason', count(Pam_Bot::$sent) === 2 && str_contains(Pam_Bot::$sent[1][1], 'تصویر ناخواناست'));
    check('rejecting an already-rejected receipt refused', R::reject((int) $list[1]->id, 'دوباره')['success'] === false);

    $booking->save_receipt($b, 'zdp-receipts/2026/12/c.jpg');
    check('new receipt after rejection → receipt_submitted again', $state($b) === ['booking_state' => 'awaiting_reception', 'payment_state' => 'receipt_submitted']);
    $GLOBALS['__caps'] = [Role::CAP => true];
    $before = $confirm_notices;
    $c = R::for_booking($b)[2];
    $acc = R::accept((int) $c->id, true);
    check('accept receipt + reception approval confirms booking', $acc['success'] && $state($b) === ['booking_state' => 'confirmed', 'payment_state' => 'paid'] && $legacy($b) === 'تایید شده');
    check('confirmation notice sent once on approval', $confirm_notices === $before + 1);
    check('accepted receipt marked accepted', R::get((int) $c->id)->status === 'accepted');

    // تاریخچه
    $hist = S::history($b);
    check('history records every transition', count($hist) >= 7);
    $last = $hist[count($hist) - 1];
    check('history has who/when/why', (int) $last->actor_id === 7 && $last->source === 'reception' && str_contains($last->reason, 'تأیید') && $last->created_at !== '');
    $rej_row = array_values(array_filter($hist, fn ($h) => $h->to_state === 'receipt_rejected'))[0] ?? null;
    check('history keeps rejection reason', $rej_row && str_contains($rej_row->reason, 'تصویر ناخواناست'));

    // ───── ۳. درگاه: پرداخت ≠ تأیید ─────
    update_option('zdp_payment_method', 'zarinpal');
    $wpdb->insert('wp_zdp_bookings', ['user_id' => 8, 'service_name' => 'x', 'price' => '1800000', 'booking_date' => $date, 'booking_time' => '12:00', 'status' => 'در انتظار پرداخت', 'authority' => 'A000', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $g = (int) $wpdb->insert_id;
    S::sync_from_legacy($g, 'نوبت ثبت شد (درگاه)', 'client');
    check('gateway booking → pending_payment/pending_gateway', $state($g) === ['booking_state' => 'pending_payment', 'payment_state' => 'pending_gateway']);
    $before = $confirm_notices;
    $GLOBALS['__caps'] = [];
    $GLOBALS['__uid'] = 0;
    check('gateway paid', $booking->mark_gateway_paid($g, 'REF777'));
    check('paid ≠ confirmed: awaiting_reception/paid, legacy «در انتظار بررسی»', $state($g) === ['booking_state' => 'awaiting_reception', 'payment_state' => 'paid'] && $legacy($g) === 'در انتظار بررسی');
    check('no confirmation SMS before reception approval', $confirm_notices === $before);
    check('client told payment received (panel inbox)', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_zdp_messages WHERE user_id = 8 AND message_text LIKE '%دریافت شد%'") === 1);
    check('slot stays blocked while awaiting reception', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_zdp_bookings WHERE id = $g AND status NOT IN ('ناموفق', 'لغو شده')") === 1);
    check('gateway callback idempotent: second paid call ignored', $booking->mark_gateway_paid($g, 'REF778') === false && (string) $booking->get_booking($g)->ref_id === 'REF777');
    $GLOBALS['__uid'] = 9;
    $GLOBALS['__caps'] = [Role::CAP => true];
    $ap = S::reception_approve($g, 'تماس گرفته شد');
    check('reception approval → confirmed, legacy «تایید شده»', $ap['success'] && $state($g)['booking_state'] === 'confirmed' && $legacy($g) === 'تایید شده');
    check('confirmation sent after approval', $confirm_notices === $before + 1);
    check('ref id from gateway kept', (string) $booking->get_booking($g)->ref_id === 'REF777');
    check('approval note in history', str_contains((string) $lastHist($g)->reason, 'تماس گرفته شد'));
    check('approve twice refused', S::reception_approve($g)['success'] === false);

    // گزینه‌ی خاموش → رفتار ۱.۱۶
    update_option('zdp_reception_gate', 0);
    $wpdb->insert('wp_zdp_bookings', ['user_id' => 8, 'service_name' => 'x', 'price' => '1800000', 'booking_date' => $date, 'booking_time' => '13:00', 'status' => 'در انتظار پرداخت', 'authority' => 'A001', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $g2 = (int) $wpdb->insert_id;
    S::sync_from_legacy($g2);
    $booking->mark_gateway_paid($g2, 'REF9');
    check('gate off: gateway paid confirms directly (1.16 behaviour)', $legacy($g2) === 'تایید شده' && $state($g2)['booking_state'] === 'confirmed');
    update_option('zdp_reception_gate', 1);

    // ───── ۴. انتقال‌های غیرمجاز و تغییرات پیشخوان ─────
    check('approve refused for pending_payment booking', S::reception_approve($ids[0])['success'] === false);
    check('explicit invalid transition refused (completed → pending_payment)', S::apply($ids[5], ['booking_state' => 'pending_payment'], 'x') === false && $state($ids[5])['booking_state'] === 'completed');
    check('explicit invalid payment transition refused (paid → unpaid)', S::apply($ids[3], ['payment_state' => 'unpaid'], 'x') === false);
    check('unknown state refused', S::apply($ids[3], ['booking_state' => 'teleported'], 'x') === false);
    check('valid explicit transition allowed (confirmed → completed)', S::apply($ids[3], ['booking_state' => 'completed'], 'جلسه برگزار شد') === true);
    $booking->update_status($g, 'لغو شده');
    check('admin dropdown change syncs state (legacy → cancelled)', $state($g)['booking_state'] === 'cancelled' && $lastHist($g)->legacy_status === 'لغو شده');
    $booking->update_booking_fields($g, ['status' => 'انجام شده']);
    check('edit form status syncs state (forced, flagged)', $state($g)['booking_state'] === 'completed' && (int) $lastHist($g)->forced === 1);
    $wpdb->insert('wp_zdp_bookings', ['user_id' => 8, 'service_name' => 'x', 'price' => '1800000', 'booking_date' => $date, 'booking_time' => '14:00', 'status' => 'در انتظار پرداخت', 'created_at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
    $old = (int) $wpdb->insert_id;
    S::sync_from_legacy($old);
    $booking->expire_stale_pending_bookings();
    check('expired pending payment → failed', $state($old)['booking_state'] === 'failed' && $legacy($old) === 'ناموفق');

    // ───── ۵. نقش «پذیرش» ─────
    Role::install();
    $role = get_role(Role::ROLE);
    check('reception role created with only read + zdp_manage_bookings', $role && $role->capabilities === ['read' => true, Role::CAP => true]);
    check('administrator also gets zdp_manage_bookings', get_role('administrator')->has_cap(Role::CAP));
    Role::install();
    check('role install idempotent', count(get_role(Role::ROLE)->capabilities) === 2);
    check('managers granted the cap via user_has_cap', !empty(Role::grant_to_managers(['zdp_manage_clients' => true])[Role::CAP]) && !empty(Role::grant_to_managers(['manage_options' => true])[Role::CAP]) && empty(Role::grant_to_managers(['read' => true])[Role::CAP]));
    $GLOBALS['__caps'] = [Role::CAP => true];
    check('reception-only detected', Role::is_reception_only() && Role::can());
    $GLOBALS['__caps'] = [Role::CAP => true, 'manage_options' => true];
    check('admin is not reception-only', !Role::is_reception_only());
    check('reception user is staff (never linked/relinked as a client)', Role::is_staff_user(new WP_User(5, [Role::CAP => true])) && !Role::is_staff_user(new WP_User(6, ['read' => true])));
    check('reception tabs limited to bookings + messages + packages (1.22.1)', Role::TABS === ['bookings', 'messages', 'packages']);

    // ───── ۶. اعتبار بسته ─────
    update_option('zdp_payment_method', 'manual');
    $GLOBALS['__uid'] = 7;
    $pr = $packages->create_purchase(7, 'svc_ind_inp', 5);
    $packages->activate((int) $pr['data']['package_id'], '', 'admin');
    $cr = $booking->create_booking_internal(7, ['service_id' => 'svc_ind_inp', 'booking_date' => $date, 'booking_time' => '15:00', 'full_name' => 'مراجع آزمون', 'use_credit' => true]);
    check('credit booking → confirmed / package_credit', $cr['success'] && $state((int) $cr['data']['booking_id']) === ['booking_state' => 'confirmed', 'payment_state' => 'package_credit']);

    echo "\n{$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
