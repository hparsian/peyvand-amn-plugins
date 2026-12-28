<?php
/**
 * آزمون مستقل دسترسی عمومی booking-grid (client-portal 1.18.1).
 * - مهمان بدون nonce / با nonce نامعتبر → اجازه (نه 403)
 * - محدودیت نرخ هر IP (۶۰ در دقیقه) → 429
 * - پاسخ مهمان: فقط وضعیت بازه‌ها، بدون نام/موبایل/اعتبار
 * - کاربر لاگین با nonce معتبر → نام و اعتبار؛ بدون nonce → پاسخ مهمان
 * - قالب‌بندی عدد در توضیح صورتحساب بله (ظاهری)
 * اجرا: php tests/booking-grid-public-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    $GLOBALS['__nonce_ok'] = 'good-nonce';
    function wp_verify_nonce($n, $a = -1) { return ($a === 'wp_rest' && $n === $GLOBALS['__nonce_ok']) ? 1 : false; }
    function nocache_headers() {}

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

    global $wpdb;
    $wpdb = new Mini_WPDB();
    harness_create_tables(['bookings', 'packages', 'package_ledger']);

    update_option('zdp_services_list', [
        ['id' => 'svc_joint_inp', 'name' => 'مشاوره مشترک حضوری', 'price' => '2500000', 'type' => 'in_person'],
    ]);

    // یک نوبت پر با داده‌ی شخصی؛ نباید در پاسخ دیده شود.
    $tomorrow = (new DateTimeImmutable('tomorrow', wp_timezone()))->format('Y-m-d');
    $wpdb->insert('wp_zdp_bookings', [
        'user_id' => 42, 'service_name' => 'مشاوره مشترک حضوری', 'price' => '2500000',
        'booking_date' => $tomorrow, 'booking_time' => '10:00:00', 'status' => 'تایید شده',
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    update_user_meta(42, 'zdp_full_name', 'مراجع محرمانه');
    update_user_meta(42, 'zdp_mobile', '09120000000');

    $security = new ZoojDarman\ClientPortal\Security();
    $booking  = new ZoojDarman\ClientPortal\Booking($security, new ZoojDarman\ClientPortal\Leads());
    $packages = new ZoojDarman\ClientPortal\Packages($security, $booking);

    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

    // ─── دسترسی مهمان ───
    $GLOBALS['__uid'] = 0;
    $r = $booking->rest_grid_permission_check(new WP_REST_Request(['service_id' => 'svc_joint_inp'], []));
    check('guest without nonce → permission true (no 403)', $r === true);
    $r = $booking->rest_grid_permission_check(new WP_REST_Request([], ['x-wp-nonce' => 'stale-cached']));
    check('guest with stale/invalid nonce → permission true (no 403)', $r === true);

    // ─── پاسخ مهمان بدون داده‌ی شخصی ───
    $resp = $booking->rest_booking_grid(new WP_REST_Request(['service_id' => 'svc_joint_inp'], ['x-wp-nonce' => 'stale-cached']));
    check('guest grid → 200', $resp->get_status() === 200);
    $data = $resp->get_data()['data'];
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    check('guest payload logged_in=false, full_name empty', $data['logged_in'] === false && $data['full_name'] === '');
    check('guest payload has no PII (name/mobile/user_id)', !str_contains($json, 'مراجع محرمانه') && !str_contains($json, '0912') && !str_contains($json, '"user_id"'));
    check('guest payload credits empty', isset($data['credits']) && (array) $data['credits'] === []);
    $states = [];
    foreach ($data['days'] as $d) { foreach ($d['slots'] as $s) { $states[$s] = true; } }
    check('slot values only open/taken/past/closed', array_diff(array_keys($states), ['open', 'taken', 'past', 'closed']) === []);
    $allowedDayKeys = ['date', 'weekday', 'jalali_day', 'jalali_month', 'closed', 'mode_label', 'slots'];
    $extraKeys = [];
    foreach ($data['days'] as $d) { $extraKeys = array_merge($extraKeys, array_diff(array_keys($d), $allowedDayKeys)); }
    check('day rows carry only schedule keys', $extraKeys === []);
    check('top-level keys are schedule + logged_in/full_name/credits only',
        array_diff(array_keys($data), ['slot_times', 'days', 'credits', 'logged_in', 'full_name']) === []);

    // ─── کاربر لاگین ───
    $GLOBALS['__uid'] = 42;
    $resp = $booking->rest_booking_grid(new WP_REST_Request([], []));
    $d2 = $resp->get_data()['data'];
    check('logged-in cookie but no nonce → treated as guest (no name)', $d2['logged_in'] === false && $d2['full_name'] === '');
    $resp = $booking->rest_booking_grid(new WP_REST_Request([], ['x-wp-nonce' => 'bad']));
    check('logged-in cookie + invalid nonce → guest, still 200', $resp->get_status() === 200 && $resp->get_data()['data']['logged_in'] === false);
    $resp = $booking->rest_booking_grid(new WP_REST_Request([], ['x-wp-nonce' => 'good-nonce']));
    $d3 = $resp->get_data()['data'];
    check('logged-in + valid nonce → logged_in true with own name', $d3['logged_in'] === true && $d3['full_name'] === 'مراجع محرمانه');
    check('logged-in + valid nonce → credits object present', isset($d3['credits']) && is_object($d3['credits']));
    $GLOBALS['__uid'] = 0;

    // ─── محدودیت نرخ ───
    $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
    $ok = 0;
    for ($i = 0; $i < 60; $i++) {
        if ($booking->rest_grid_permission_check(new WP_REST_Request()) === true) { $ok++; }
    }
    check('60 requests/min from one IP allowed', $ok === 60);
    $r = $booking->rest_grid_permission_check(new WP_REST_Request());
    check('61st request → WP_Error 429', $r instanceof WP_Error && $r->get_error_code() === 'zdp_rate_limited' && ($r->get_error_data()['status'] ?? 0) === 429);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
    check('other IP unaffected by rate limit', $booking->rest_grid_permission_check(new WP_REST_Request()) === true);
    add_filter('zdp_booking_grid_rate_limit', fn () => 0);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
    check('rate limit filter 0 disables limit', $booking->rest_grid_permission_check(new WP_REST_Request()) === true);

    // ─── قالب‌بندی عدد در توضیح صورتحساب بله ───
    require_once ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet.php';
    $fmt = [\Pam_Wallet::class, 'format_desc_numbers'];
    check('wallet desc: 25000000 → 25,000,000', $fmt('مشاوره مشترک حضوری: 25000000') === 'مشاوره مشترک حضوری: 25,000,000');
    check('wallet desc: date/time/short ids untouched', $fmt('نوبت X — 2026-12-30 10:00 (شماره 123)') === 'نوبت X — 2026-12-30 10:00 (شماره 123)');
    check('wallet desc: already formatted untouched', $fmt('مبلغ 2,500,000') === 'مبلغ 2,500,000');

    echo "\n{$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}

namespace ZoojDarman\ClientPortal {
    function get_client_ip(): string { return (string) ($_SERVER['REMOTE_ADDR'] ?? ''); }
}
