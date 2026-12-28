<?php
/**
 * آزمون مستقل client-portal 1.23.0 — محافظت در برابر سوءاستفاده:
 * A) اتصال بله با دکمه‌ی ارسال شماره (contact.user_id برابر فرستنده) بدون پیامک؛ user_id متفاوت/نبودنش،
 *    شماره‌ی غیرایرانی و حساب کارکنان.
 * B) سقف روزانه‌ی کد برای هر موبایل/ایمیل و هر IP (سایت) و کلید مشترک موبایل بین سایت و بله.
 * C) بودجه‌ی ساعتی پیامک (سایت + بله)، هشدار حداکثر یک‌بار در ساعت، مسیر دکمه‌ی شماره بی‌اثر از بودجه.
 * D) فیلد تله + توکن زمان‌دار امضاشده روی فرم درخواست کد سایت و مسیر پشتیبان /otp-form-token.
 * E) بستن رزرو آنلاین پرداختی بعد از نوبت‌های پرداخت‌نشده‌ی منقضی؛ معافیت ثبت دستی و اعتبار بسته؛ برداشتن محدودیت.
 * هسته‌ی واقعی (Security، Anti_Abuse، OTP_Auth، Channel_Gateway، Booking، Pam_Bot، Admin) روی SQLite؛
 * فقط API بله، ذخیره‌ی گفتگو/اتصال، توابع کاربر وردپرس و پیامک بدل حافظه‌ای‌اند.
 * اجرا: php tests/anti-abuse-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
    $GLOBALS['__usercaps'] = [];
    $GLOBALS['__caps']     = [];
    $GLOBALS['__ip']       = '10.0.0.1';
    $GLOBALS['__sms']      = [];
    $GLOBALS['__sms_ok']   = true;
    $GLOBALS['__next_uid'] = 77;
    $GLOBALS['__routes']   = [];

    final class Test_Die extends \Exception {}
    final class Test_Redirect extends \Exception {}

    function wp_salt($scheme = 'auth') { return 'test-salt-' . $scheme; }
    function nocache_headers() {}
    function wp_die($m = '', $c = 0) { throw new Test_Die((string) $m); }
    function wp_nonce_field($action, $name = '_wpnonce', $ref = true, $echo = true) { $f = '<input type="hidden" name="' . $name . '" value="n:' . $action . '">'; if ($echo) { echo $f; } return $f; }
    function check_admin_referer($action, $name = '_wpnonce') { if (($_POST[$name] ?? '') !== 'n:' . $action) { wp_die('nonce'); } return 1; }
    function wp_safe_redirect($url, $status = 302) { throw new Test_Redirect((string) $url); }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }
    function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
    function sanitize_email($e) { return trim((string) $e); }
    function is_email($e) { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }
    function get_bloginfo($k = '') { return 'پیوند امن'; }
    function wp_strip_all_tags($s) { return strip_tags((string) $s); }
    function register_rest_route($ns, $route, $args) { $GLOBALS['__routes'][$ns . $route] = $args; return true; }
    function user_can($u, $cap) { return !empty($GLOBALS['__usercaps'][(int) $u][$cap]); }

    final class WP_User
    {
        public int $ID;
        public function __construct($id) { $this->ID = (int) $id; }
        public function has_cap($c) { return !empty($GLOBALS['__usercaps'][$this->ID][$c]); }
        public function set_role($r) {}
    }
    function get_user_by($f, $v) { return new WP_User((int) $v); }
    function get_users($a) {
        $out = [];
        foreach ($GLOBALS['__meta'] as $uid => $m) {
            if (($m[$a['meta_key']] ?? null) === $a['meta_value']) { $out[] = (object) ['ID' => $uid]; }
        }
        return array_slice($out, 0, (int) ($a['number'] ?? 100));
    }
    function wp_create_user($login, $pw, $email) { return $GLOBALS['__next_uid']++; }
    function username_exists($l) { return false; }
    function email_exists($e) { return false; }
    function wp_update_user($a) { return $a['ID']; }

    final class WP_REST_Request
    {
        public function __construct(private array $p = []) {}
        public function get_param($k) { return $this->p[$k] ?? null; }
        public function get_header($k) { return null; }
    }
    final class WP_REST_Response
    {
        public function __construct(public $data = null, public int $status = 200) {}
        public function get_data() { return $this->data; }
    }

    // ذخیره‌ی حافظه‌ای گفتگو و اتصال (Pam_Store واقعی SQL مخصوص MySQL دارد).
    final class Pam_Store
    {
        public static array $sessions = [];
        public static array $links = [];
        public static function get_session(string $c, string $chat): array { return self::$sessions[$c][$chat] ?? ['step' => '', 'data' => []]; }
        public static function save_session(string $c, string $chat, string $step, array $data): void { self::$sessions[$c][$chat] = ['step' => $step, 'data' => $data]; }
        public static function linked_user(string $c, string $ext): int { return self::$links[$ext]['user_id'] ?? 0; }
        public static function link(string $c, string $ext, string $chat, int $u, string $m): void { self::$links[$ext] = ['user_id' => $u, 'chat' => $chat, 'mobile' => $m]; }
        public static function unlink(string $c, string $ext): void { unset(self::$links[$ext]); }
        public static function chats_for_user(string $c, int $u): array { $o = []; foreach (self::$links as $l) { if ($l['user_id'] === $u) { $o[] = $l['chat']; } } return $o; }
    }
    // هشدار گفتگوهای پذیرش: فقط ثبت می‌شود.
    final class Pam_Staff
    {
        public static array $broadcasts = [];
        public static function broadcast(string $text, ?array $markup = null, string $photo = '', string $mime = 'image/jpeg'): int { self::$broadcasts[] = $text; return 1; }
        public static function handle_message($api, string $chat, string $from, string $text): bool { return false; }
        public static function handle_callback($api, string $chat, string $from, string $kind, string $value): void {}
    }

    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bale-api.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bot.php';

    final class Fake_Api extends Pam_Bale_Api
    {
        public array $sent = [];
        public function call(string $method, array $params = []): ?array { return []; }
        public function send(string $chat_id, string $text, ?array $markup = null): void { $this->sent[] = ['chat' => (string) $chat_id, 'text' => $text, 'markup' => $markup]; }
        public function send_photo(string $chat_id, string $bytes, string $caption = '', ?array $markup = null, string $mime = 'image/jpeg'): bool { return true; }
        public function answer_callback(string $id, string $t = ''): void {}
        public function download(string $file_id): string { return ''; }
        public function last_to(string $chat): array { $a = array_values(array_filter($this->sent, fn ($m) => $m['chat'] === $chat)); return $a ? $a[count($a) - 1] : ['text' => '', 'markup' => null]; }
    }
}

namespace ZoojDarman\ClientPortal {
    if (!function_exists(__NAMESPACE__ . '\\zdp_status_slug')) {
        function zdp_status_slug(string $status): string { return trim(str_replace(' ', '-', $status)); }
    }
    function to_local_format(string $m): string
    {
        $m = normalize_digits(trim($m));
        $d = preg_replace('/\D+/', '', $m) ?? '';
        if ((str_starts_with($m, '+') || str_starts_with($d, '00')) && !str_starts_with(ltrim($d, '0'), '98')) {
            return '+' . ltrim($d, '0');
        }
        while (strlen($d) > 10 && (str_starts_with($d, '98') || str_starts_with($d, '0'))) { $d = str_starts_with($d, '98') ? substr($d, 2) : substr($d, 1); }
        return '0' . $d;
    }
    function is_valid_mobile(string $m): bool { return (bool) preg_match('/^(09\d{9}|\+[1-9]\d{7,14})$/', $m); }
    function get_client_ip(): string { return (string) $GLOBALS['__ip']; }
    function zdp_set_user_mobile(int $u, string $m): void { update_user_meta($u, 'cellphone', $m); update_user_meta($u, 'zdp_mobile', $m); }
    function zdp_find_or_create_user_by_mobile(string $m) { foreach ($GLOBALS['__meta'] as $u => $mm) { if (($mm['cellphone'] ?? '') === $m) { return $u; } } return 99; }

    final class Plugin
    {
        private static ?Plugin $i = null;
        public Security $sec;
        public Booking $b;
        public OTP_Auth $otp;
        public Channel_Gateway $g;
        public static function instance(): Plugin { return self::$i ??= new self(); }
        private function __construct()
        {
            $this->sec = new Security();
            $this->b   = new Booking($this->sec, new Leads());
            $this->otp = new OTP_Auth($this->sec);
            $this->g   = new Channel_Gateway($this->sec, $this->otp);
        }
        public function booking(): Booking { return $this->b; }
        public function channel_gateway(): Channel_Gateway { return $this->g; }
        public function security(): Security { return $this->sec; }
    }
}

namespace {
    use ZoojDarman\ClientPortal\Admin;
    use ZoojDarman\ClientPortal\Anti_Abuse as AA;
    use ZoojDarman\ClientPortal\Booking_State as S;
    use ZoojDarman\ClientPortal\Plugin;

    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "SKIP  (pdo_sqlite not available)\n";
        exit(0);
    }

    global $wpdb;
    $wpdb = new Mini_WPDB();
    harness_create_tables(['bookings', 'packages', 'package_ledger', 'booking_state_log', 'booking_receipts', 'messages']);
    $wpdb->pdo->exec("CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id bigint NOT NULL DEFAULT 0, meta_key varchar(255), meta_value text)");

    $main = file_get_contents(ZDP_PLUGIN_DIR . 'pivand-amn-client-portal.php');
    check('version ≥ 1.23.0 (header = ZDP_VERSION), ZDP_DB_VERSION unchanged 1.0.11 (no schema change)',
        preg_match("/define\\('ZDP_VERSION', '([0-9.]+)'\\)/", $main, $zv) === 1 && version_compare($zv[1], '1.23.0', '>=') && str_contains($main, 'Version: ' . $zv[1]) && str_contains($main, "define('ZDP_DB_VERSION', '1.0.11')"));

    update_option('pam_bale_enabled', 1);
    update_option('pam_bale_token', '1:x');
    update_option('zdp_payment_method', 'manual');
    update_option('admin_email', 'admin@example.test');
    update_option('zdp_sms_body_id', '1234');
    update_option('zdp_services_list', [['id' => 'svc_a', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person']]);
    add_filter('pas_send_sms', function ($r, $mobile, $body, $vars) { $GLOBALS['__sms'][] = $mobile; return $GLOBALS['__sms_ok']; }, 10, 4);

    $zdp = Plugin::instance();
    $sec = $zdp->security();
    $otp = $zdp->otp;
    $gw  = $zdp->channel_gateway();
    $bk  = $zdp->booking();
    S::boot($bk);

    $api = new Fake_Api();
    Pam_Bot::set_api($api);
    $bot = new Pam_Bot($api);

    // پاک‌کردن محدودیت‌های کوتاه (۶۰ ثانیه/۱۰ دقیقه/ربات) بدون دست‌زدن به سقف روزانه و بودجه.
    $clear_short = function () {
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !preg_match('/^_t_(zdp_rl_(otp_mobile_|otp_ip_|otp_email_ip_|otp_email_[0-9a-f]{32}$|otp_channel_|contact_link_|booking_|otp_ft_ip_)|pam_rl_)/', (string) $k), ARRAY_FILTER_USE_KEY);
    };
    $clear_all = function () {
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_') && !str_starts_with((string) $k, '_t_pam_rl_') && $k !== '_t_zdp_sms_budget_log', ARRAY_FILTER_USE_KEY);
    };
    $audits = fn (string $a) => count(array_filter($GLOBALS['__audit'] ?? [], fn ($x) => $x === $a));
    $u = 0;
    $msg = function (string $from, string $text, array $extra = []) use ($bot, $clear_short, &$u) {
        $clear_short();
        $bot->handle_update(['update_id' => ++$u, 'message' => ['chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from], 'text' => $text] + $extra]);
    };
    $cb = function (string $from, string $data) use ($bot, $clear_short, &$u) {
        $clear_short();
        $bot->handle_update(['update_id' => ++$u, 'callback_query' => ['id' => 'c' . (++$u), 'data' => $data, 'from' => ['id' => $from], 'message' => ['chat' => ['id' => $from]]]]);
    };
    $old_token = fn () => AA::mint_form_token(time() - 10);
    $site_sms = function (string $mobile, ?string $ip = null, array $extra = []) use ($otp, $clear_short, $old_token): array {
        $clear_short();
        if ($ip !== null) { $GLOBALS['__ip'] = $ip; }
        $r = $otp->rest_send_otp(new WP_REST_Request($extra + ['mobile' => $mobile, 'zdp_ft' => $old_token(), 'zdp_hp' => '']));
        return $r->get_data();
    };
    $site_email = function (string $email, ?string $ip = null) use ($otp, $clear_short, $old_token): array {
        $clear_short();
        if ($ip !== null) { $GLOBALS['__ip'] = $ip; }
        return $otp->rest_send_otp_email(new WP_REST_Request(['email' => $email, 'zdp_ft' => $old_token(), 'zdp_hp' => '']))->get_data();
    };

    // ───── A. اتصال با دکمه‌ی ارسال شماره ─────
    update_user_meta(50, 'cellphone', '09121110050');
    update_user_meta(60, 'cellphone', '09121110060');
    $GLOBALS['__usercaps'][60] = ['edit_posts' => true];

    $msg('900', '📅 رزرو نوبت');
    $ask = $api->last_to('900');
    check('A: ask_phone recommends the contact button («بدون پیامک وصل می‌شوید») and keeps request_contact',
        str_contains($ask['text'], 'با دکمه‌ی ارسال شماره، بدون پیامک وصل می‌شوید') && !empty($ask['markup']['keyboard'][0][0]['request_contact'])
        && (Pam_Store::$sessions['bale']['900']['step'] ?? '') === 'await_phone');

    $sms0 = count($GLOBALS['__sms']);
    $msg('900', '', ['contact' => ['phone_number' => '+989121110050', 'user_id' => 111]]);
    check('A: contact with another user_id → refused, not linked, no SMS',
        Pam_Store::linked_user('bale', '900') === 0 && str_contains($api->last_to('900')['text'], 'شماره‌ی خودتان') && count($GLOBALS['__sms']) === $sms0);

    $msg('900', '', ['contact' => ['phone_number' => '+989121110050', 'user_id' => 900]]);
    check('A: own contact (user_id = from_id) links directly to the existing account', Pam_Store::linked_user('bale', '900') === 50 && (Pam_Store::$links['900']['mobile'] ?? '') === '09121110050');
    check('A: own contact sends no SMS and no OTP transient', count($GLOBALS['__sms']) === $sms0 && get_transient('zdp_otp_09121110050') === false);
    check('A: audit bot_link_contact', $audits('bot_link_contact') === 1);
    check('A: after contact link → continues to booking (service picker)', (Pam_Store::$sessions['bale']['900']['step'] ?? '') === 'pick_service');
    $texts = array_column(array_filter($api->sent, fn ($m) => $m['chat'] === '900'), 'text');
    check('A: confirmation says linked without SMS', (bool) array_filter($texts, fn ($t) => str_contains($t, 'بدون پیامک به حساب شما')));

    // شماره‌ای که حساب ندارد → ساخت حساب مراجع
    $msg('901', '📅 رزرو نوبت');
    $msg('901', '', ['contact' => ['phone_number' => '989121110077', 'user_id' => 901]]);
    check('A: own contact for a new number creates the client account and links', Pam_Store::linked_user('bale', '901') === 77 && (get_user_meta(77, 'cellphone') === '09121110077'));

    // contact بدون user_id → مسیر کد پیامکی
    $clear_all();
    $msg('902', '📅 رزرو نوبت');
    $msg('902', '', ['contact' => ['phone_number' => '09121110088']]);
    check('A: contact without user_id → SMS OTP path (await_otp, one SMS)', (Pam_Store::$sessions['bale']['902']['step'] ?? '') === 'await_otp' && end($GLOBALS['__sms']) === '09121110088' && Pam_Store::linked_user('bale', '902') === 0);

    // شماره‌ی تایپ‌شده → مسیر کد پیامکی
    $msg('903', '📅 رزرو نوبت');
    $msg('903', '09121110089');
    check('A: typed number → SMS OTP path', (Pam_Store::$sessions['bale']['903']['step'] ?? '') === 'await_otp' && end($GLOBALS['__sms']) === '09121110089');

    // شماره‌ی غیرایرانی با دکمه → پیام مسیر پیامکی (شماره‌ی ایرانی لازم است)، بدون اتصال
    $sms1 = count($GLOBALS['__sms']);
    $msg('904', '📅 رزرو نوبت');
    $msg('904', '', ['contact' => ['phone_number' => '+447700900123', 'user_id' => 904]]);
    check('A: non-Iranian own contact → falls back to SMS path message, not linked, no SMS',
        Pam_Store::linked_user('bale', '904') === 0 && str_contains($api->last_to('904')['text'], 'شماره موبایل ایرانی') && count($GLOBALS['__sms']) === $sms1);

    // حساب کارکنان
    $msg('905', '📅 رزرو نوبت');
    $msg('905', '', ['contact' => ['phone_number' => '09121110060', 'user_id' => 905]]);
    check('A: staff account refused on the contact path (same as OTP path)', Pam_Store::linked_user('bale', '905') === 0 && str_contains($api->last_to('905')['text'], 'قابل اتصال به ربات نیست') && $audits('channel_link_refused_staff') === 1);
    $r = $gw->link_verified_contact('09121110060', 'bale:x');
    check('A: gateway link_verified_contact refuses staff directly too', empty($r['success']) && empty($r['fallback']));

    // ───── B. سقف روزانه ─────
    $clear_all();
    $GLOBALS['__sms'] = [];
    $ok = 0;
    for ($i = 0; $i < 5; $i++) { $d = $site_sms('09125550001', '10.1.0.1'); $ok += $d['success'] ? 1 : 0; }
    $sixth = $site_sms('09125550001', '10.1.0.2');
    check('B: site — 5 OTP SMS per mobile per day allowed', $ok === 5 && count($GLOBALS['__sms']) === 5);
    check('B: site — 6th for same mobile refused (Persian message, switch to email)', !$sixth['success'] && str_contains($sixth['data']['message'], 'امروز بیش از حد مجاز') && ($sixth['data']['switch_channel'] ?? '') === 'email' && count($GLOBALS['__sms']) === 5);
    check('B: daily cap audited', $audits('otp_daily_cap_hit') >= 1);
    check('B: refused IP-day not consumed by a mobile-cap refusal', $sec->current_attempts(AA::key_day_ip('10.1.0.2')) === 0);

    $ok = 0;
    for ($i = 0; $i < 20; $i++) { $d = $site_sms(sprintf('091266600%02d', $i), '10.2.0.1'); $ok += $d['success'] ? 1 : 0; }
    $ip21 = $site_sms('09126660099', '10.2.0.1');
    check('B: site — 20 per IP per day allowed', $ok === 20);
    check('B: site — 21st from same IP refused (IP message)', !$ip21['success'] && str_contains($ip21['data']['message'], 'اتصال اینترنتی'));
    check('B: IP refusal does not consume the mobile day counter', $sec->current_attempts(AA::key_day_mobile('09126660099')) === 0);

    // شکست ارسال پیامک → سهم روزانه پس داده می‌شود
    $GLOBALS['__sms_ok'] = false;
    $f = $site_sms('09125550002', '10.3.0.1');
    $GLOBALS['__sms_ok'] = true;
    check('B: failed SMS releases the daily units (mobile + IP)', !$f['success'] && $sec->current_attempts(AA::key_day_mobile('09125550002')) === 0 && $sec->current_attempts(AA::key_day_ip('10.3.0.1')) === 0);

    // سایت + بله: کلید مشترک موبایل
    for ($i = 0; $i < 3; $i++) { $site_sms('09125550003', '10.4.0.' . $i); }
    $clear_short();
    $b1 = $gw->send_otp('09125550003', 'bale:a1'); $clear_short();
    $b2 = $gw->send_otp('09125550003', 'bale:a2'); $clear_short();
    $b3 = $gw->send_otp('09125550003', 'bale:a3'); $clear_short();
    $s6 = $site_sms('09125550003', '10.4.0.9');
    check('B: shared mobile key — 3 site + 2 bot allowed', $b1['success'] && $b2['success']);
    check('B: shared mobile key — 6th (bot) refused with contact-button hint', !$b3['success'] && str_contains($b3['message'], 'ارسال شماره موبایل') && str_contains($b3['message'], 'سقف روزانه'));
    check('B: shared mobile key — site also refused after bot used the rest', !$s6['success'] && str_contains($s6['data']['message'], 'امروز بیش از حد مجاز'));
    $msg('906', '📅 رزرو نوبت');
    $msg('906', '09125550003');
    check('B: bot conversation shows the daily-cap message', str_contains($api->last_to('906')['text'], 'سقف روزانه') && (Pam_Store::$sessions['bale']['906']['step'] ?? '') === 'await_phone');
    $msg('906', '', ['contact' => ['phone_number' => '09125550003', 'user_id' => 906]]);
    check('B: contact button still links when the daily SMS cap is hit', Pam_Store::linked_user('bale', '906') > 0);

    // ایمیل جدا
    $eok = 0;
    for ($i = 0; $i < 5; $i++) { $eok += $site_email('a@example.com', '10.5.0.1')['success'] ? 1 : 0; }
    $e6 = $site_email('a@example.com', '10.5.0.1');
    check('B: email — 5 per address per day, 6th refused', $eok === 5 && !$e6['success'] && str_contains($e6['data']['message'], 'این ایمیل'));
    $sms_after_email = $site_sms('09125550004', '10.5.0.1');
    check('B: email and SMS counters are separate (same IP still gets SMS)', $sms_after_email['success'] && $sec->current_attempts(AA::key_day_ip('10.5.0.1')) === 1);

    // تنظیمات
    update_option(AA::OPT_DAY_MOBILE, 0);
    $ok = 0;
    for ($i = 0; $i < 7; $i++) { $ok += $site_sms('09125550005', '10.6.0.' . $i)['success'] ? 1 : 0; }
    check('B: mobile cap 0 = off', $ok === 7);
    update_option(AA::OPT_DAY_MOBILE, 5);
    check('B: sanitize — Persian digits, invalid keeps current, clamp to max',
        AA::sanitize_setting(AA::OPT_DAY_MOBILE, '۳', 5) === 3 && AA::sanitize_setting(AA::OPT_DAY_MOBILE, 'abc', 5) === 5 && AA::sanitize_setting(AA::OPT_SMS_BUDGET, '999999', 100) === 5000 && AA::sanitize_setting(AA::OPT_DAY_IP, '0', 20) === 0);
    check('B: defaults 5 / 20 / 100 / 2 / 7 / 7', AA::NUMERIC[AA::OPT_DAY_MOBILE]['default'] === 5 && AA::NUMERIC[AA::OPT_DAY_IP]['default'] === 20 && AA::NUMERIC[AA::OPT_SMS_BUDGET]['default'] === 100
        && AA::NUMERIC[AA::OPT_NOSHOW_THRESHOLD]['default'] === 2 && AA::NUMERIC[AA::OPT_NOSHOW_WINDOW]['default'] === 7 && AA::NUMERIC[AA::OPT_NOSHOW_BLOCK]['default'] === 7);

    // ───── C. بودجه‌ی ساعتی ─────
    $clear_all();
    update_option(AA::OPT_SMS_BUDGET, 3);
    $GLOBALS['__sms'] = [];
    $GLOBALS['__mails'] = [];
    Pam_Staff::$broadcasts = [];
    $c1 = $site_sms('09127770001', '10.7.0.1');
    $c2 = $gw->send_otp('09127770002', 'bale:b1'); $clear_short();
    $c3 = $site_sms('09127770003', '10.7.0.3');
    check('C: budget — 3 SMS (site + bot) allowed and counted together', $c1['success'] && $c2['success'] && $c3['success'] && AA::budget_used() === 3);
    $c4 = $site_sms('09127770004', '10.7.0.4');
    check('C: site — over budget refused politely, suggests email', !$c4['success'] && str_contains($c4['data']['message'], 'موقتاً محدود') && ($c4['data']['switch_channel'] ?? '') === 'email' && count($GLOBALS['__sms']) === 3);
    check('C: over-budget refusal does not consume daily counters', $sec->current_attempts(AA::key_day_mobile('09127770004')) === 0 && $sec->current_attempts(AA::key_day_ip('10.7.0.4')) === 0);
    check('C: alert sent once — admin email + staff broadcast «⚠️ سقف ارسال پیامک ساعتی پر شد…»',
        count(Pam_Staff::$broadcasts) === 1 && str_starts_with(Pam_Staff::$broadcasts[0], '⚠️ سقف ارسال پیامک ساعتی پر شد') && count(array_filter($GLOBALS['__mails'], fn ($s) => str_contains($s, 'سقف ساعتی پیامک'))) === 1);
    $c5 = $gw->send_otp('09127770005', 'bale:b2'); $clear_short();
    $c6 = $site_sms('09127770006', '10.7.0.6');
    check('C: bot — over budget refused, suggests the contact button', !$c5['success'] && str_contains($c5['message'], 'ارسال شماره موبایل') && str_contains($c5['message'], 'بدون پیامک'));
    check('C: no second alert within the hour (still 1), every refusal audited', count(Pam_Staff::$broadcasts) === 1 && count($GLOBALS['__mails']) === 1 && $audits('sms_budget_exceeded') >= 3 && $audits('sms_budget_alert_sent') === 1);
    $msg('907', '📅 رزرو نوبت');
    $msg('907', '', ['contact' => ['phone_number' => '09127770007', 'user_id' => 907]]);
    check('C: contact-button path unaffected by the exhausted budget', Pam_Store::linked_user('bale', '907') > 0 && count($GLOBALS['__sms']) === 3);
    $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => $k !== '_t_zdp_rl_sms_budget_alert', ARRAY_FILTER_USE_KEY); // ساعت بعد
    $site_sms('09127770008', '10.7.0.8');
    check('C: next hour — alert can fire again', count(Pam_Staff::$broadcasts) === 2);
    check('C: rolling hour — entries older than 60 min drop out', AA::budget_used(time() + 3601) === 0 && AA::budget_reserve(time() + 3601) !== null);
    // شکست ارسال، سهم بودجه را پس می‌دهد؛ ۰ = خاموش
    $clear_all();
    $GLOBALS['__sms_ok'] = false;
    $site_sms('09127770009', '10.7.1.1');
    $GLOBALS['__sms_ok'] = true;
    check('C: failed SMS releases its budget slot', AA::budget_used() === 0);
    update_option(AA::OPT_SMS_BUDGET, 0);
    $ok = 0;
    for ($i = 0; $i < 5; $i++) { $ok += $site_sms('0912777011' . $i, '10.7.2.' . $i)['success'] ? 1 : 0; }
    check('C: budget 0 = off', $ok === 5);
    update_option(AA::OPT_SMS_BUDGET, 100);

    // ───── D. فرم سایت: فیلد تله و زمان ─────
    $clear_all();
    $t0 = 1767000000;
    $tok = AA::mint_form_token($t0);
    check('D: token accepted after ≥3 s', AA::check_form($tok, '', $t0 + 5) === null);
    check('D: submitted <3 s after render → too_fast', AA::check_form($tok, '', $t0 + 1) === 'too_fast');
    check('D: token older than 2 h → token_expired', AA::check_form($tok, '', $t0 + 7201) === 'token_expired');
    check('D: tampered signature / forged timestamp → token_invalid',
        AA::check_form(substr($tok, 0, -1) . (substr($tok, -1) === 'a' ? 'b' : 'a'), '', $t0 + 5) === 'token_invalid' && AA::check_form(($t0 - 100) . substr($tok, strpos($tok, '.')), '', $t0 + 5) === 'token_invalid');
    check('D: missing token → token_missing; filled honeypot → honeypot', AA::check_form('', '', $t0) === 'token_missing' && AA::check_form($tok, 'http://spam', $t0 + 5) === 'honeypot');

    $GLOBALS['__sms'] = [];
    $hp = $otp->rest_send_otp(new WP_REST_Request(['mobile' => '09128880001', 'zdp_ft' => $old_token(), 'zdp_hp' => 'bot']))->get_data();
    check('D: REST send-otp with honeypot → generic refusal, refresh hint, no SMS, audited', !$hp['success'] && str_contains($hp['data']['message'], 'چند ثانیه صبر کنید') && !empty($hp['data']['refresh_form_token']) && $GLOBALS['__sms'] === [] && $audits('otp_form_rejected') >= 1);
    $fast = $otp->rest_send_otp(new WP_REST_Request(['mobile' => '09128880001', 'zdp_ft' => AA::mint_form_token(), 'zdp_hp' => '']))->get_data();
    check('D: REST send-otp right after render → refused (same generic message)', !$fast['success'] && $fast['data']['message'] === $hp['data']['message'] && $GLOBALS['__sms'] === []);
    $none = $otp->rest_send_otp(new WP_REST_Request(['mobile' => '09128880001']))->get_data();
    $mail_none = $otp->rest_send_otp_email(new WP_REST_Request(['email' => 'b@example.com']))->get_data();
    check('D: no token (stale cached form) → refused on both SMS and email forms', !$none['success'] && !$mail_none['success'] && !empty($none['data']['refresh_form_token']));
    $GLOBALS['__routes'] = [];
    $otp->register_rest_routes();
    $ft_route = $GLOBALS['__routes']['zdp/v1/otp-form-token'] ?? [];
    check('D: cache-safe fallback route GET zdp/v1/otp-form-token is public', ($ft_route['methods'] ?? '') === 'GET' && ($ft_route['permission_callback'] ?? '') === '__return_true');
    $fresh = $otp->rest_form_token(new WP_REST_Request())->get_data();
    check('D: fallback route returns a valid signed token', !empty($fresh['success']) && AA::check_form((string) $fresh['data']['token'], '', time() + 4) === null);
    $good = $site_sms('09128880001', '10.8.0.1');
    check('D: legitimate request (token ≥3 s old, empty honeypot) → SMS sent', $good['success'] && $GLOBALS['__sms'] === ['09128880001']);
    update_option(AA::OPT_FORM_GUARD, 0);
    $clear_short();
    $off = $otp->rest_send_otp(new WP_REST_Request(['mobile' => '09128880002']))->get_data();
    check('D: guard switched off in settings → no token needed', $off['success']);
    update_option(AA::OPT_FORM_GUARD, 1);
    $msg('908', '📅 رزرو نوبت');
    $msg('908', '09128880003');
    check('D: bot OTP is not subject to the site form guard', (Pam_Store::$sessions['bale']['908']['step'] ?? '') === 'await_otp');
    $panel_src = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-client-panel.php');
    $js        = file_get_contents(ZDP_PLUGIN_DIR . 'assets/js/panel.js');
    check('D: login form (served by no-store panel-state) carries the signed token + hidden honeypot',
        str_contains($panel_src, 'data-zdp-form-token="<?php echo esc_attr(Anti_Abuse::mint_form_token()); ?>"') && str_contains($panel_src, 'name="<?php echo esc_attr(Anti_Abuse::HONEYPOT_PARAM); ?>"') && str_contains($panel_src, 'tabindex="-1"'));
    check('D: panel.js sends zdp_ft/zdp_hp and refetches from otp-form-token when missing/stale',
        str_contains($js, "payload.zdp_ft = formToken") && str_contains($js, "payload.zdp_hp") && str_contains($js, "getRest('otp-form-token', true)") && str_contains($js, 'refresh_form_token'));

    // ───── E. بستن رزرو آنلاین بعد از نوبت‌های پرداخت‌نشده ─────
    $clear_all();
    $tz = new DateTimeZone('Asia/Tehran');
    $grid_open = function (string $time, int $skip = 0) use ($bk, $tz) {
        foreach ($bk->get_booking_grid(14, 'in_person')['days'] as $d) {
            if (($d['slots'][$time] ?? '') === 'open' && $d['date'] > (new DateTimeImmutable('now', $tz))->modify('+2 days')->format('Y-m-d')) {
                if ($skip-- > 0) { continue; }
                return $d['date'];
            }
        }
        return '';
    };
    $expired = function (int $user, int $ago_seconds, string $receipt = '') use ($wpdb): int {
        $wpdb->insert('wp_zdp_bookings', ['user_id' => $user, 'service_name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'booking_date' => '2026-01-01', 'booking_time' => '10:00',
            'status' => 'ناموفق', 'created_at' => gmdate('Y-m-d H:i:s', time() - $ago_seconds - 1800), 'hold_expired_at' => gmdate('Y-m-d H:i:s', time() - $ago_seconds), 'receipt_path' => $receipt]);
        return (int) $wpdb->insert_id;
    };
    update_user_meta(42, 'zdp_full_name', 'سارا احمدی');
    update_user_meta(42, 'cellphone', '09120000042');
    $wpdb->insert('wp_usermeta', ['user_id' => 42, 'meta_key' => 'cellphone', 'meta_value' => '09120000042']);

    $expired(42, 3 * 86400);
    check('E: one expiry → not blocked', AA::booking_block(42) === null);
    $expired(42, 86400);
    $blk = AA::booking_block(42);
    $want_until = strtotime(gmdate('Y-m-d H:i:s', time() - 86400) . ' UTC') + 7 * 86400;
    check('E: two expiries within 7 days → blocked until second expiry + 7 days', $blk !== null && abs($blk['until'] - $want_until) <= 2);
    $D = $grid_open('10:00');
    $r = $bk->create_booking_internal(42, ['service_id' => 'svc_a', 'booking_date' => $D, 'booking_time' => '10:00', 'full_name' => 'سارا احمدی']);
    $jal = AA::jalali_date($want_until);
    check('E: site/panel payable booking refused with the exact Persian message + Jalali date',
        empty($r['success']) && !empty($r['data']['booking_blocked'])
        && $r['data']['message'] === 'به‌دلیل دو نوبت پرداخت‌نشده‌ی اخیر، تا تاریخ ' . $jal . ' رزرو آنلاین برای شما بسته است. لطفاً با پذیرش تماس بگیرید.'
        && preg_match('/^[۰-۹]+ (فروردین|اردیبهشت|خرداد|تیر|مرداد|شهریور|مهر|آبان|آذر|دی|بهمن|اسفند) [۰-۹]{4}$/u', $jal) === 1);
    check('E: refusal audited, no booking row created', $audits('booking_refused_noshow_block') >= 1 && (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_zdp_bookings WHERE user_id = 42 AND status <> 'ناموفق'") === 0);

    // بله
    Pam_Store::link('bale', '909', '909', 42, '09120000042');
    Pam_Store::save_session('bale', '909', 'confirm', ['service_id' => 'svc_a', 'date' => $D, 'time' => '10:00', 'full_name' => 'سارا احمدی']);
    $cb('909', 'ok');
    check('E: bot booking refused with the same message, session reset to menu', str_contains($api->last_to('909')['text'], 'رزرو آنلاین برای شما بسته است') && (Pam_Store::$sessions['bale']['909']['step'] ?? '') === '' && isset($api->last_to('909')['markup']['keyboard']));

    // همان موبایل، حساب دیگر
    update_user_meta(44, 'cellphone', '09120000042');
    $wpdb->insert('wp_usermeta', ['user_id' => 44, 'meta_key' => 'cellphone', 'meta_value' => '09120000042']);
    check('E: another account with the same mobile is blocked too', AA::booking_block(44) !== null);

    // معافیت‌ها: اعتبار بسته و ثبت دستی
    add_filter('zdp_find_usable_package', fn ($v, $u, $s) => ['id' => 7], 10, 3);
    add_filter('zdp_consume_package_credit', fn ($v, $p, $u) => 501, 10, 3);
    $clear_short();
    $rc = $bk->create_booking_internal(42, ['service_id' => 'svc_a', 'booking_date' => $D, 'booking_time' => '10:00', 'full_name' => 'سارا احمدی', 'use_credit' => 1]);
    check('E: package-credit booking is not blocked', !empty($rc['success']) && !empty($rc['data']['credit_used']));
    $D2 = $grid_open('11:00');
    $rm = $bk->create_manual_booking(['full_name' => 'سارا احمدی', 'mobile' => '09120000042', 'booking_date' => $D2, 'booking_time' => '11:00', 'session_type' => array_key_first(\ZoojDarman\ClientPortal\Booking::SESSION_TYPES), 'booking_source' => 'phone']);
    check('E: reception/admin manual booking is not blocked', !empty($rm['success']));

    // نوبت با رسید شمرده نمی‌شود؛ بیرون از بازه شمرده نمی‌شود
    $expired(45, 2 * 86400);
    $expired(45, 86400, 'zdp-receipts/2026/12/r.jpg');
    check('E: expired booking that has a (late) receipt does not count', AA::booking_block(45) === null);
    $expired(46, 12 * 86400);
    $expired(46, 2 * 86400);
    check('E: two expiries more than 7 days apart → not blocked', AA::booking_block(46) === null);

    // برداشتن محدودیت از پیشخوان (پذیرش)
    $admin = (new ReflectionClass(Admin::class))->newInstanceWithoutConstructor();
    $GLOBALS['__caps'] = [];
    $_POST = ['user_id' => 42, 'zdp_lift_block_nonce' => 'n:zdp_lift_booking_block_42'];
    $died = false;
    try { $admin->handle_lift_booking_block(); } catch (Test_Die $e) { $died = true; } catch (Test_Redirect $e) {}
    check('E: lift refused without reception/admin capability', $died && AA::booking_block(42) !== null);
    $GLOBALS['__caps'] = ['zdp_manage_bookings' => true];
    $GLOBALS['__uid'] = 7;
    $redir = '';
    try { $admin->handle_lift_booking_block(); } catch (Test_Redirect $e) { $redir = $e->getMessage(); }
    check('E: reception lifts the block (zdp_booking_block_lifted_at), redirect to bookings', str_contains($redir, 'tab=bookings') && get_user_meta(42, AA::META_LIFTED) !== '' && AA::booking_block(42) === null && AA::booking_block(44) === null && $audits('booking_block_lifted') === 1);
    $_POST = ['user_id' => 42, 'zdp_lift_block_nonce' => 'bad'];
    $died = false;
    try { $admin->handle_lift_booking_block(); } catch (Test_Die $e) { $died = true; } catch (Test_Redirect $e) {}
    check('E: lift requires its nonce', $died);
    $GLOBALS['__caps'] = [];
    $GLOBALS['__uid'] = 0;
    $_POST = [];
    $clear_short();
    $D3 = $grid_open('12:00');
    $ra = $bk->create_booking_internal(42, ['service_id' => 'svc_a', 'booking_date' => $D3, 'booking_time' => '12:00', 'full_name' => 'سارا احمدی']);
    check('E: after lift, online payable booking works again', !empty($ra['success']));

    // انقضاهای تازه بعد از برداشتن دوباره حساب می‌شوند
    $GLOBALS['__meta'][42][AA::META_LIFTED] = gmdate('Y-m-d H:i:s', time() - 3600);
    $GLOBALS['__meta'][44][AA::META_LIFTED] = gmdate('Y-m-d H:i:s', time() - 3600);
    $expired(42, 1800);
    $expired(42, 600);
    check('E: new expiries after a lift trigger the block again', AA::booking_block(42) !== null);

    // تنظیمات
    update_option(AA::OPT_NOSHOW_THRESHOLD, 0);
    check('E: threshold 0 = off', AA::booking_block(42) === null);
    update_option(AA::OPT_NOSHOW_THRESHOLD, 3);
    check('E: threshold 3 → two recent expiries no longer enough', AA::booking_block(42) === null);
    $expired(42, 300);
    check('E: threshold 3 → third expiry blocks; message says «سه»', AA::booking_block(42) !== null && str_contains(AA::block_message(time()), 'به‌دلیل سه نوبت'));
    update_option(AA::OPT_NOSHOW_THRESHOLD, 2);
    update_option(AA::OPT_NOSHOW_BLOCK, 0);
    check('E: block days 0 = off', AA::booking_block(42) === null);
    update_option(AA::OPT_NOSHOW_BLOCK, 7);

    // پیشخوان و ساختار
    $admin_src = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-admin.php');
    check('E: bookings list shows the block + lift button; settings in manage_options block',
        str_contains($admin_src, '🚫 رزرو آنلاین بسته تا') && str_contains($admin_src, "admin_post_zdp_lift_booking_block") && preg_match('/if \(current_user_can\(\'manage_options\'\)\) : \?>.*?محافظت در برابر سوءاستفاده.*?<\?php endif; \?>/s', $admin_src) === 1);
    $inst = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-installer.php');
    check('no schema change: installer has no anti-abuse columns', !str_contains($inst, 'noshow') && !str_contains($inst, 'booking_block'));

    echo "\nanti-abuse-tests: {$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
