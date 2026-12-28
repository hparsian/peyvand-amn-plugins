<?php
/**
 * آزمون مستقل اندپوینت آمار فقط‌مدیر (client-portal 1.20.0).
 * - مهمان → 401، کاربر بدون قابلیت → 403، مدیر/پذیرش → اجازه
 * - هیچ کلید یا مقدار شخصی (نام، موبایل، ایمیل، کد ملی، user_id، chat_id، مسیر رسید، توکن، آدرس Webhook)
 * - نوع عددها (int/float/bool) و درستی شمارش‌ها و جمع‌ها
 * اجرا: php tests/admin-stats-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    function nocache_headers() {}
    function register_rest_route(...$a) { $GLOBALS['__routes'][] = $a; return true; }

    final class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public array $data = []) {}
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->data; }
    }
    final class WP_REST_Response {
        public function __construct(public $data = null, public int $status = 200) {}
        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
    }
    final class WP_REST_Request {
        public function __construct(private array $params = [], private array $headers = []) {}
        public function get_param($k) { return $this->params[$k] ?? null; }
        public function get_header($k) { return $this->headers[strtolower($k)] ?? null; }
    }

    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "SKIP  (pdo_sqlite not available)\n";
        exit(0);
    }

    define('ZDP_VERSION', '1.20.0');

    global $wpdb;
    $wpdb = new Mini_WPDB();
    harness_create_tables(['bookings', 'packages', 'package_ledger', 'booking_receipts']);
    $wpdb->pdo->exec("CREATE TABLE wp_pam_wallet_payments (id INTEGER PRIMARY KEY AUTOINCREMENT, kind varchar(10) NOT NULL DEFAULT '', ref_id bigint NOT NULL DEFAULT 0, user_id bigint NOT NULL DEFAULT 0, pay_token varchar(40), amount_rial bigint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'pending', test_mode tinyint NOT NULL DEFAULT 0, chat_id varchar(64) NOT NULL DEFAULT '', payer_id varchar(64) NOT NULL DEFAULT '', charge_id varchar(80), provider_charge_id varchar(80) NOT NULL DEFAULT '', paid_amount bigint NOT NULL DEFAULT 0, note varchar(255) NOT NULL DEFAULT '', created_at datetime, updated_at datetime, paid_at datetime)");
    $wpdb->pdo->exec("CREATE TABLE wp_pam_channel_links (id INTEGER PRIMARY KEY AUTOINCREMENT, channel varchar(20) NOT NULL DEFAULT '', external_id varchar(64) NOT NULL DEFAULT '', chat_id varchar(64) NOT NULL DEFAULT '', user_id bigint NOT NULL DEFAULT 0, mobile varchar(20) NOT NULL DEFAULT '', verified_at datetime, revoked_at datetime, created_at datetime)");

    require_once ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet.php';

    update_option('zdp_db_version', '1.0.8');
    update_option('pam_msg_db_version', '2');
    update_option('pam_bale_enabled', 1);
    update_option('pam_wallet_enabled', 1);
    update_option('pam_wallet_test_mode', 0);
    update_option('pam_wallet_provider_token', 'REALTOKEN-SECRET-abcdef123456');
    update_option('zdp_services_list', [
        ['id' => 'svc_joint_inp', 'name' => 'مشاوره مشترک حضوری', 'price' => '2500000', 'type' => 'in_person'],
        ['id' => 'svc_single_on', 'name' => 'مشاوره فردی آنلاین', 'price' => '1500000', 'type' => 'online'],
    ]);

    $tz  = new DateTimeZone('Asia/Tehran');
    $now = new DateTimeImmutable('2026-12-28 12:00:00', $tz);
    $utc = fn (string $local) => (new DateTimeImmutable($local, $tz))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $today = '2026-12-28';
    $tomorrow = '2026-12-29';

    $ins = function (array $row) use ($wpdb) {
        $wpdb->insert('wp_zdp_bookings', $row + ['booking_source' => 'site', 'session_type' => '', 'receipt_path' => '']);
        return $wpdb->insert_id;
    };
    // امروز: تأییدشده و پرداخت‌شده (مشترک حضوری)
    $b1 = $ins(['user_id' => 42, 'service_name' => 'مشاوره مشترک حضوری', 'price' => '2500000', 'booking_date' => $tomorrow, 'booking_time' => '14:00:00', 'status' => 'تایید شده', 'booking_state' => 'confirmed', 'payment_state' => 'paid', 'created_at' => $utc('2026-12-28 09:00:00'), 'receipt_path' => 'zdp-receipts/secret-receipt.jpg']);
    // امروز: منتظر تأیید پذیرش (فردی آنلاین)
    $b2 = $ins(['user_id' => 43, 'service_name' => 'مشاوره فردی آنلاین', 'price' => '1500000', 'booking_date' => $today, 'booking_time' => '16:00:00', 'status' => 'در انتظار بررسی', 'booking_state' => 'awaiting_reception', 'payment_state' => 'paid', 'created_at' => $utc('2026-12-28 10:00:00')]);
    // ۳ روز پیش: لغوشده
    $b3 = $ins(['user_id' => 44, 'service_name' => 'مشاوره مشترک حضوری', 'price' => '2500000', 'booking_date' => $tomorrow, 'booking_time' => '15:00:00', 'status' => 'لغو شده', 'booking_state' => 'cancelled', 'payment_state' => 'unpaid', 'created_at' => $utc('2026-12-25 10:00:00')]);
    // ۲۰ روز پیش: برگزار شد (قدیمی، فقط در ۳۰ روز)
    $b4 = $ins(['user_id' => 45, 'service_name' => 'مشاوره فردی آنلاین', 'price' => '1500000', 'booking_date' => '2026-12-09', 'booking_time' => '11:00:00', 'status' => 'انجام شده', 'booking_state' => 'completed', 'payment_state' => 'paid', 'created_at' => $utc('2026-12-08 10:00:00')]);
    // امروز ۲ ساعت پیش: منتظر پرداخت → منقضی (بدون booking_state؛ نگاشت قدیمی)
    $b5 = $ins(['user_id' => 46, 'service_name' => 'مشاوره فردی آنلاین', 'price' => '1500000', 'booking_date' => '2026-12-30', 'booking_time' => '12:00:00', 'status' => 'در انتظار تایید واریز', 'booking_state' => null, 'payment_state' => null, 'created_at' => $utc('2026-12-28 10:00:00')]);

    $wpdb->insert('wp_zdp_booking_receipts', ['booking_id' => $b2, 'user_id' => 43, 'file_path' => 'zdp-receipts/secret-2.jpg', 'channel' => 'site', 'status' => 'pending', 'created_at' => $utc('2026-12-28 10:05:00')]);
    $wpdb->insert('wp_zdp_booking_receipts', ['booking_id' => $b1, 'user_id' => 42, 'file_path' => 'zdp-receipts/secret-1.jpg', 'channel' => 'bale', 'status' => 'approved', 'created_at' => $utc('2026-12-27 10:05:00')]);

    $pkg = function (array $row) use ($wpdb) {
        $wpdb->insert('wp_zdp_packages', $row + ['service_id' => 'svc_joint_inp', 'service_name' => 'مشاوره مشترک حضوری', 'unit_price' => 2500000, 'sessions_free' => 0, 'sessions_bonus' => 0, 'sessions_used' => 0, 'payment_method' => 'manual', 'authority' => '', 'ref_id' => '', 'receipt_path' => '']);
    };
    // فعال، ۵ جلسه، ۱ مصرف، انقضا ۱۰ روز دیگر
    $pkg(['user_id' => 42, 'sessions_total' => 5, 'sessions_used' => 1, 'amount' => 11250000, 'status' => 'active', 'created_at' => $utc('2026-12-26 10:00:00'), 'activated_at' => $utc('2026-12-26 11:00:00'), 'expires_at' => $utc('2027-01-07 10:00:00')]);
    // در انتظار تأیید رسید
    $pkg(['user_id' => 43, 'sessions_total' => 3, 'amount' => 7000000, 'status' => 'pending_receipt', 'created_at' => $utc('2026-12-28 08:00:00'), 'receipt_uploaded_at' => $utc('2026-12-28 08:10:00'), 'receipt_path' => 'zdp-receipts/pkg-secret.jpg']);
    // ردشده
    $pkg(['user_id' => 44, 'sessions_total' => 3, 'amount' => 7000000, 'status' => 'rejected', 'created_at' => $utc('2026-12-27 08:00:00')]);
    // فعال بدون انقضا، ۱۰ جلسه + ۱ هدیه، ۱۱ مصرف → بدون اعتبار
    $pkg(['user_id' => 45, 'sessions_total' => 10, 'sessions_bonus' => 1, 'sessions_used' => 11, 'amount' => 20000000, 'status' => 'active', 'created_at' => $utc('2026-11-01 08:00:00'), 'activated_at' => $utc('2026-11-01 09:00:00'), 'expires_at' => null]);

    $wpdb->insert('wp_pam_wallet_payments', ['kind' => 'booking', 'ref_id' => $b2, 'user_id' => 43, 'pay_token' => 'tok-secret-1', 'amount_rial' => 15000000, 'status' => 'paid', 'test_mode' => 0, 'chat_id' => '777888999', 'payer_id' => '555666', 'charge_id' => 'ch-1', 'paid_amount' => 15000000, 'created_at' => $utc('2026-12-28 09:55:00'), 'paid_at' => $utc('2026-12-28 10:00:00')]);
    $wpdb->insert('wp_pam_wallet_payments', ['kind' => 'booking', 'ref_id' => $b1, 'user_id' => 42, 'pay_token' => 'tok-secret-2', 'amount_rial' => 25000000, 'status' => 'paid', 'test_mode' => 1, 'chat_id' => '777888999', 'payer_id' => '555666', 'charge_id' => 'ch-2', 'paid_amount' => 25000000, 'created_at' => $utc('2026-12-27 09:55:00'), 'paid_at' => $utc('2026-12-27 10:00:00')]);
    $wpdb->insert('wp_pam_wallet_payments', ['kind' => 'package', 'ref_id' => 2, 'user_id' => 43, 'pay_token' => 'tok-secret-3', 'amount_rial' => 70000000, 'status' => 'invoiced', 'test_mode' => 0, 'chat_id' => '777888999', 'created_at' => $utc('2026-12-28 08:30:00')]);

    $wpdb->insert('wp_pam_channel_links', ['channel' => 'bale', 'external_id' => '111222', 'chat_id' => '777888999', 'user_id' => 42, 'mobile' => '09121112233', 'created_at' => $utc('2026-12-20 10:00:00')]);
    $wpdb->insert('wp_pam_channel_links', ['channel' => 'bale', 'external_id' => '333444', 'chat_id' => '123123123', 'user_id' => 43, 'mobile' => '09124445566', 'created_at' => $utc('2026-12-21 10:00:00')]);
    $wpdb->insert('wp_pam_channel_links', ['channel' => 'bale', 'external_id' => '999', 'chat_id' => '999', 'user_id' => 0, 'mobile' => '', 'created_at' => $utc('2026-12-21 10:00:00')]);

    update_user_meta(42, 'zdp_full_name', 'مراجع محرمانه');
    update_user_meta(42, 'zdp_mobile', '09121112233');

    $security = new ZoojDarman\ClientPortal\Security();
    $booking  = new ZoojDarman\ClientPortal\Booking($security, new ZoojDarman\ClientPortal\Leads());
    $probe    = fn () => ['url' => 'https://peyvandamn.ir/wp-json/pamsg/v1/bale/SECRETWEBHOOKPATH1234567890', 'pending_update_count' => 3, 'last_error_message' => ''];
    $stats    = new ZoojDarman\ClientPortal\Admin_Stats($booking, $probe);

    // ─── ثبت route و دسترسی ───
    $route = $GLOBALS['__routes'] ?? [];
    check('route not registered before rest_api_init', $route === []);
    do_action('rest_api_init');
    $r = [];
    foreach ($GLOBALS['__routes'] ?? [] as $cand) { if (($cand[1] ?? '') === '/admin/stats') { $r = $cand; } }
    check('route zdp/v1 /admin/stats GET registered', ($r[0] ?? '') === 'zdp/v1' && ($r[1] ?? '') === '/admin/stats' && ($r[2]['methods'] ?? '') === 'GET');

    $GLOBALS['__uid'] = 0;
    $GLOBALS['__caps'] = [];
    $p = $stats->permission_check(new WP_REST_Request());
    check('guest → WP_Error 401', $p instanceof WP_Error && ($p->get_error_data()['status'] ?? 0) === 401);
    $GLOBALS['__uid'] = 42;
    $p = $stats->permission_check(new WP_REST_Request());
    check('logged-in client without cap → WP_Error 403', $p instanceof WP_Error && ($p->get_error_data()['status'] ?? 0) === 403);
    $GLOBALS['__caps'] = ['manage_options' => true];
    check('admin (manage_options) → allowed', $stats->permission_check(new WP_REST_Request()) === true);
    $GLOBALS['__caps'] = ['zdp_manage_bookings' => true];
    check('reception (zdp_manage_bookings) → allowed', $stats->permission_check(new WP_REST_Request()) === true);
    $GLOBALS['__caps'] = ['edit_posts' => true];
    check('editor without stats caps → 403', $stats->permission_check(new WP_REST_Request()) instanceof WP_Error);

    // ─── پاسخ ───
    $resp = $stats->rest_stats(new WP_REST_Request());
    check('rest_stats → 200', $resp->get_status() === 200);

    $d    = $stats->build($now);
    $json = json_encode($d, JSON_UNESCAPED_UNICODE);

    // ─── بدون داده‌ی شخصی ───
    $badKeys = ['user_id', 'mobile', 'phone', 'email', 'national_id', 'national_code', 'full_name', 'name', 'first_name', 'last_name',
        'message', 'message_text', 'admin_reply', 'chat_id', 'payer_id', 'external_id', 'file_path', 'receipt_path', 'receipt_url',
        'token', 'pay_token', 'provider_token', 'url', 'authority', 'ref_id', 'charge_id', 'provider_charge_id', 'therapist_note', 'note', 'admin_note'];
    $found = [];
    $walk = function ($v) use (&$walk, &$found, $badKeys) {
        if (!is_array($v)) { return; }
        foreach ($v as $k => $x) {
            if (is_string($k) && in_array(strtolower($k), $badKeys, true)) { $found[] = $k; }
            $walk($x);
        }
    };
    $walk($d);
    check('no PII/secret keys anywhere in payload', $found === []);
    foreach (['مراجع محرمانه', '0912', '777888999', '555666', '111222', 'secret', 'SECRETWEBHOOK', 'REALTOKEN', 'tok-', 'ch-1', 'zdp-receipts', '.jpg'] as $needle) {
        check("payload does not contain '$needle'", !str_contains($json, $needle));
    }

    // ─── شکل و نوع‌ها ───
    check('generated_at iso + jalali', $d['generated_at']['iso'] === '2026-12-28T12:00:00+03:30' && $d['generated_at']['jalali'] === '1405/10/07 12:00');
    check('timezone Asia/Tehran', $d['generated_at']['timezone'] === 'Asia/Tehran');
    $nonNumeric = [];
    $numPaths = ['count', 'sum_toman', 'total', 'free', 'booked', 'past', 'closed', 'linked_users', 'pending_count', 'revenue_confirmed_toman',
        'active_with_credit', 'sessions_remaining_total', 'expiring_within_30_days', 'booking_id', 'booking_receipts', 'package_receipts'];
    $walkNum = function ($v, $path = '') use (&$walkNum, &$nonNumeric, $numPaths) {
        if (!is_array($v)) { return; }
        foreach ($v as $k => $x) {
            if (is_string($k) && in_array($k, $numPaths, true) && !is_array($x) && !is_int($x) && $x !== null) { $nonNumeric[] = "$path.$k"; }
            $walkNum($x, "$path.$k");
        }
    };
    $walkNum($d);
    check('all count/sum/id fields are integers', $nonNumeric === []);
    if ($nonNumeric) { echo '      non-int: ' . implode(', ', $nonNumeric) . "\n"; }
    check('occupancy_pct is float', is_float($d['capacity']['occupancy_pct']));
    check('wallet_enabled/bot_enabled are bool', is_bool($d['bale']['wallet_enabled']) && is_bool($d['bale']['bot_enabled']));

    // ─── امروز ───
    $t = $d['today'];
    check('today bookings total = 3', $t['bookings']['total'] === 3);
    check('today by_state confirmed=1 awaiting=1 pending_payment=1', $t['bookings']['by_state']['confirmed']['count'] === 1 && $t['bookings']['by_state']['awaiting_reception']['count'] === 1 && $t['bookings']['by_state']['pending_payment']['count'] === 1);
    check('state labels Persian', $t['bookings']['by_state']['awaiting_reception']['label'] === 'منتظر تأیید پذیرش');
    check('today by_service joint_in_person=1 single_online=2', $t['bookings']['by_service']['joint_in_person']['count'] === 1 && $t['bookings']['by_service']['single_online']['count'] === 2);
    check('today packages pending 1 / 7,000,000', $t['packages']['pending']['count'] === 1 && $t['packages']['pending']['sum_toman'] === 7000000);
    check('today bale wallet real paid 1 / 1,500,000 toman', $t['bale_wallet']['paid']['count'] === 1 && $t['bale_wallet']['paid']['sum_toman'] === 1500000);
    check('today bale wallet open invoice 1', $t['bale_wallet']['open']['count'] === 1);
    check('today booking receipts pending=1', $t['card_receipts']['booking_receipts']['pending']['count'] === 1 && $t['card_receipts']['booking_receipts']['approved']['count'] === 0);
    check('today revenue confirmed = 2,500,000', $t['revenue_confirmed_toman'] === 2500000);

    // ─── ۷ و ۳۰ روز ───
    $w = $d['last_7_days'];
    check('7d bookings total = 4 (incl. cancelled)', $w['bookings']['total'] === 4 && $w['bookings']['by_state']['cancelled']['count'] === 1);
    check('7d packages approved 1 / 11,250,000, rejected 1', $w['packages']['approved']['count'] === 1 && $w['packages']['approved']['sum_toman'] === 11250000 && $w['packages']['rejected']['count'] === 1);
    check('7d bale wallet test paid separate (1 / 2,500,000), real sum unchanged', $w['bale_wallet']['paid_test']['count'] === 1 && $w['bale_wallet']['paid_test']['sum_toman'] === 2500000 && $w['bale_wallet']['paid']['sum_toman'] === 1500000);
    check('7d revenue = booking 2.5M + package 11.25M', $w['revenue_confirmed_toman'] === 13750000);
    $m = $d['last_30_days'];
    check('30d bookings total = 5, completed=1', $m['bookings']['total'] === 5 && $m['bookings']['by_state']['completed']['count'] === 1);
    check('30d revenue includes completed booking', $m['revenue_confirmed_toman'] === 13750000 + 1500000);

    // ─── صف‌ها ───
    $q = $d['queues'];
    check('queue receipts awaiting review: booking 1 + package 1', $q['receipts_awaiting_review']['booking_receipts'] === 1 && $q['receipts_awaiting_review']['package_receipts'] === 1 && $q['receipts_awaiting_review']['total'] === 2);
    check('queue awaiting reception = [b2] with jalali date/time only', $q['awaiting_reception']['count'] === 1 && $q['awaiting_reception']['bookings'][0]['booking_id'] === $b2 && $q['awaiting_reception']['bookings'][0]['date_jalali'] === '1405/10/07' && $q['awaiting_reception']['bookings'][0]['time'] === '16:00');
    check('queue unpaid expired = [b5]', $q['unpaid_expired']['count'] === 1 && $q['unpaid_expired']['bookings'][0]['booking_id'] === $b5);

    // ─── پیش‌رو ───
    $u = $d['upcoming'];
    check('upcoming excludes cancelled: 3 sessions', $u['count'] === 3);
    check('upcoming per_day has 7 days', count($u['per_day']) === 7 && $u['per_day'][1]['count'] === 1);
    check('today sessions = [b2]', $u['today']['count'] === 1 && $u['today']['sessions'][0]['booking_id'] === $b2);
    $s0 = $u['sessions'][0];
    check('session row has service_label/mode/state labels', $s0['service_label'] === 'مشاوره فردی آنلاین' && $s0['mode'] === 'online' && $s0['state_label'] === 'منتظر تأیید پذیرش');
    $allowedSessionKeys = ['booking_id', 'date', 'date_jalali', 'weekday', 'time', 'service_label', 'kind', 'mode', 'mode_label', 'state', 'state_label', 'payment_state'];
    check('session rows carry only allowed keys', array_diff(array_keys($s0), $allowedSessionKeys) === []);

    // ─── ظرفیت ───
    check('capacity available with 7 day rows', $d['capacity']['available'] === true && count($d['capacity']['per_day']) === 7);

    // ─── بله ───
    check('bale linked users = 2 (unlinked row ignored)', $d['bale']['linked_users'] === 2);
    check('bale wallet enabled real', $d['bale']['wallet_enabled'] === true && $d['bale']['wallet_mode'] === 'real');
    check('webhook pending 3, registered true, no url', $d['bale']['webhook']['pending_count'] === 3 && $d['bale']['webhook']['registered'] === true);
    $d2 = $stats->build($now);
    check('webhook info cached second time', $d2['bale']['webhook']['cached'] === true);
    check('webhook=0 skips probe', $stats->build($now, false)['bale']['webhook'] === null);

    // ─── بسته‌ها ───
    $pk = $d['packages'];
    check('packages: 1 active with credit, 4 sessions remaining', $pk['active_with_credit'] === 1 && $pk['sessions_remaining_total'] === 4);
    check('packages: 1 expiring within 30 days', $pk['expiring_within_30_days'] === 1);

    // ─── متا ───
    check('meta versions', $d['meta']['plugin_version'] === '1.20.0' && $d['meta']['db_version'] === '1.0.8');

    // ─── جدول پیام‌رسان نبود → بدون خطا ───
    $wpdb->pdo->exec('DROP TABLE wp_pam_channel_links');
    $wpdb->pdo->exec('DROP TABLE wp_pam_wallet_payments');
    $d3 = $stats->build($now, false);
    check('missing messaging tables → linked_users null, wallet zero, no crash', $d3['bale']['linked_users'] === null && $d3['today']['bale_wallet']['paid']['count'] === 0);

    echo "\n{$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
