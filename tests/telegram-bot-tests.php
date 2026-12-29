<?php
/**
 * آزمون مستقل client-portal 1.24.0: ربات تلگرام از طریق رله، همان جریان Pam_Bot بله.
 * - ساخت آدرس رله (توکن فقط در مسیر، هرگز در لاگ/پیام خطا)، خاموش با رله/توکن خالی.
 * - Webhook: secret مسیر + سرآیند X-Telegram-Bot-Api-Secret-Token (hash_equals)، حذف تکرار update_id با کانال telegram.
 * - رزرو کامل با دکمه‌ی ارسال شماره (بدون پیامک) با منبع «ربات تلگرام»، بدون دکمه‌ی کیف پول بله.
 * - دانلود عکس رسید از {relay}/tg/file/bot<TOKEN>/<file_path>.
 * - اتصال گفتگوی پذیرش تلگرام (telegram_staff) و هشدار به هر دو کانال؛ یادآوری/پاسخ پذیرش به هر دو کانال.
 * هسته‌ی واقعی (Booking، Channel_Gateway، Pam_Staff، Pam_Reminders، Pam_Webhook) روی SQLite؛ فقط HTTP،
 * ذخیره‌ی گفتگو/اتصال مراجع (Pam_Store با تفکیک کانال) و پیامک بدل حافظه‌ای‌اند.
 * ۱.۲۴.۱: واژه‌ی «ربات» (نه «بازو») و بدون کیف پول در خروجی تلگرام، دکمه‌های کوتاه بسته (≤ ۳۲ نویسه)،
 * پروفایل تلگرام (نام/توضیح‌ها/فقط /start و /menu)، عکس خوش‌آمد پیش‌فرض داخل افزونه با کش file_id جدا.
 * اجرا: php tests/telegram-bot-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
    $GLOBALS['__usercaps'] = [];
    $GLOBALS['__ip']       = '10.0.0.1';
    $GLOBALS['__sms']      = [];
    $GLOBALS['__http']     = [];
    $GLOBALS['__routes']   = [];
    $GLOBALS['__next_uid'] = 77;
    $GLOBALS['__uploads']  = sys_get_temp_dir() . '/pam-telegram-' . bin2hex(random_bytes(4));
    @mkdir($GLOBALS['__uploads'], 0777, true);
    $GLOBALS['__errlog'] = $GLOBALS['__uploads'] . '/php-error.log';
    ini_set('log_errors', '1');
    ini_set('error_log', $GLOBALS['__errlog']);

    function user_can($u, $cap) { return !empty($GLOBALS['__usercaps'][(int) $u][$cap]); }
    function wp_set_current_user($u) { $GLOBALS['__uid'] = (int) $u; return (object) ['ID' => (int) $u]; }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }
    function rest_url($p = '') { return 'https://peyvandamn.ir/wp-json/' . ltrim($p, '/'); }
    function wp_upload_dir() { return ['basedir' => $GLOBALS['__uploads'], 'baseurl' => 'https://peyvandamn.ir/wp-content/uploads']; }
    function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
    function trailingslashit($s) { return rtrim((string) $s, '/\\') . '/'; }
    function register_rest_route($ns, $route, $args) { $GLOBALS['__routes'][$ns . $route] = $args; return true; }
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

    // HTTP بدل: هر درخواست ثبت می‌شود؛ پاسخ از روی متد.
    function wp_remote_post($url, $args = []) {
        $GLOBALS['__http'][] = ['POST', (string) $url, (string) ($args['body'] ?? '')];
        $method = substr((string) $url, strrpos((string) $url, '/') + 1);
        $res = $GLOBALS['__http_res'][$method] ?? ['ok' => true, 'result' => true];
        return ['body' => json_encode($res), 'response' => ['code' => 200]];
    }
    function wp_remote_get($url, $args = []) {
        $GLOBALS['__http'][] = ['GET', (string) $url, ''];
        return ['body' => $GLOBALS['__file_bytes'] ?? '', 'response' => ['code' => 200]];
    }
    function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
    function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? 0; }

    final class WP_User
    {
        public int $ID;
        public function __construct($id) { $this->ID = (int) $id; }
        public function has_cap($c) { return !empty($GLOBALS['__usercaps'][$this->ID][$c]); }
        public function set_role($r) {}
    }
    final class WP_REST_Request
    {
        public function __construct(private array $p = [], private array $h = [], private string $body = '') {}
        public function get_param($k) { return $this->p[$k] ?? null; }
        public function get_header($k) { $k = strtolower(str_replace('-', '_', $k)); return $this->h[$k] ?? null; }
        public function get_body() { return $this->body; }
    }
    final class WP_REST_Response
    {
        public function __construct(public $data = null, public int $status = 200) {}
        public function get_data() { return $this->data; }
    }

    // ذخیره‌ی حافظه‌ای گفتگو/اتصال مراجع، با تفکیک کامل کانال (Pam_Store واقعی SQL مخصوص MySQL دارد).
    final class Pam_Store
    {
        public static array $sessions = [];
        public static array $links = [];
        public static array $events = [];
        public static function get_session(string $c, string $chat): array { return self::$sessions[$c][$chat] ?? ['step' => '', 'data' => []]; }
        public static function save_session(string $c, string $chat, string $step, array $data): void { self::$sessions[$c][$chat] = ['step' => $step, 'data' => $data]; }
        public static function linked_user(string $c, string $ext): int { return self::$links[$c][$ext]['user_id'] ?? 0; }
        public static function link(string $c, string $ext, string $chat, int $u, string $m): void { self::$links[$c][$ext] = ['user_id' => $u, 'chat' => $chat, 'mobile' => $m]; }
        public static function unlink(string $c, string $ext): void { unset(self::$links[$c][$ext]); }
        public static function chats_for_user(string $c, int $u): array { $o = []; foreach (self::$links[$c] ?? [] as $l) { if ($l['user_id'] === $u) { $o[] = $l['chat']; } } return $o; }
        public static function claim_update(string $c, string $id): bool { if (isset(self::$events[$c][$id])) { return false; } self::$events[$c][$id] = true; return true; }
        public static function prune_events(): void {}
    }

    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bale-api.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-telegram-api.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet-store.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bot.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bot-profile.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-staff.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-reminders.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-webhook.php';

    /** پیام‌ها ثبت می‌شوند؛ call/download واقعی‌اند (از wp_remote_* بدل می‌گذرند). */
    trait Records_Sends
    {
        public array $sent = [];
        public array $photos = [];
        public function send(string $chat_id, string $text, ?array $markup = null): void { $this->sent[] = ['chat' => (string) $chat_id, 'text' => $text, 'markup' => $markup]; }
        public function send_photo(string $chat_id, string $bytes, string $caption = '', ?array $markup = null, string $mime = 'image/jpeg'): bool { $this->photos[] = ['chat' => (string) $chat_id, 'caption' => $caption, 'markup' => $markup]; return true; }
        public function answer_callback(string $id, string $t = ''): void {}
        public function to(string $chat): array { return array_values(array_filter($this->sent, fn ($m) => $m['chat'] === $chat)); }
        public function last_to(string $chat): array { $a = $this->to($chat); return $a ? $a[count($a) - 1] : ['text' => '', 'markup' => null]; }
    }
    final class Fake_Tg extends Pam_Telegram_Api { use Records_Sends; }
    final class Fake_Bale extends Pam_Bale_Api { use Records_Sends; public function download(string $f): string { return ''; } }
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
        public Packages $p;
        public Survey $s;
        public Messages $m;
        public static function instance(): Plugin { return self::$i ??= new self(); }
        private function __construct()
        {
            $this->sec = new Security();
            $this->b   = new Booking($this->sec, new Leads());
            $this->otp = new OTP_Auth($this->sec);
            $this->g   = new Channel_Gateway($this->sec, $this->otp);
            $this->p   = new Packages($this->sec, $this->b);
            $this->s   = new Survey($this->sec);
            $this->m   = new Messages($this->sec);
        }
        public function booking(): Booking { return $this->b; }
        public function channel_gateway(): Channel_Gateway { return $this->g; }
        public function security(): Security { return $this->sec; }
        public function packages(): Packages { return $this->p; }
        public function survey(): Survey { return $this->s; }
        public function messages(): Messages { return $this->m; }
    }
}

namespace {
    use ZoojDarman\ClientPortal\Booking;
    use ZoojDarman\ClientPortal\Booking_State as S;
    use ZoojDarman\ClientPortal\Plugin;

    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "SKIP  (pdo_sqlite not available)\n";
        exit(0);
    }

    global $wpdb;
    $wpdb = new Mini_WPDB();
    harness_create_tables(['bookings', 'packages', 'package_ledger', 'booking_state_log', 'booking_receipts', 'messages', 'surveys']);
    $wpdb->pdo->exec("CREATE TABLE wp_pam_channel_links (id INTEGER PRIMARY KEY AUTOINCREMENT, channel varchar(20) NOT NULL DEFAULT '', external_id varchar(64) NOT NULL DEFAULT '', chat_id varchar(64) NOT NULL DEFAULT '', user_id bigint NOT NULL DEFAULT 0, mobile varchar(20) NOT NULL DEFAULT '', verified_at datetime NULL, revoked_at datetime NULL, created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00', UNIQUE (channel, external_id))");
    $wpdb->pdo->exec("CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id bigint NOT NULL DEFAULT 0, meta_key varchar(255), meta_value text)");

    $TOKEN = '7654321:AAH-telegramSecretTokenValue_0123456789';
    $RELAY = 'https://tg-relay.example.workers.dev';
    $errlog = fn () => is_file($GLOBALS['__errlog']) ? (string) file_get_contents($GLOBALS['__errlog']) : '';
    $cbs = function (?array $markup): array {
        $o = [];
        foreach ((array) ($markup['inline_keyboard'] ?? []) as $row) { foreach ($row as $b) { if (isset($b['callback_data'])) { $o[] = (string) $b['callback_data']; } } }
        return $o;
    };

    // ───── ۰. نسخه، بارگذاری ─────
    $main = file_get_contents(ZDP_PLUGIN_DIR . 'pivand-amn-client-portal.php');
    check('version ≥ 1.24.1 (header = ZDP_VERSION)', preg_match("/define\\('ZDP_VERSION', '([0-9.]+)'\\)/", $main, $zv) === 1 && version_compare($zv[1], '1.24.1', '>=') && str_contains($main, 'Version: ' . $zv[1]));
    check('class-pam-telegram-api.php loaded by main file', str_contains($main, "includes/messaging/class-pam-telegram-api.php"));
    check('ZDP_DB_VERSION unchanged (no schema change)', str_contains($main, "define('ZDP_DB_VERSION', '1.0.11')"));
    check("Booking source «ربات تلگرام» exists", (Booking::ALL_SOURCES['telegram'] ?? '') === 'ربات تلگرام');

    // ───── ۱. خاموش با رله/توکن خالی؛ ساخت آدرس رله ─────
    check('disabled by default (no options)', !Pam_Telegram_Api::enabled() && !Pam_Bot::channel_enabled('telegram'));
    update_option('pam_telegram_token', $TOKEN);
    update_option('pam_telegram_enabled', 1);
    check('token + enabled but empty relay → disabled', !Pam_Telegram_Api::enabled());
    $tg_real = new Pam_Telegram_Api();
    $GLOBALS['__http'] = [];
    $r = $tg_real->call_detailed('getMe');
    check('no relay → no HTTP request at all (api.telegram.org never called directly)', !$r['ok'] && $GLOBALS['__http'] === []);
    update_option('pam_telegram_relay_url', 'http://insecure.example');
    check('http:// relay rejected (https only)', Pam_Telegram_Api::relay() === '' && !Pam_Telegram_Api::enabled());
    update_option('pam_telegram_relay_url', $RELAY . '/');
    check('relay normalized (trailing slash removed)', Pam_Telegram_Api::relay() === $RELAY);
    check('enabled with token + relay + checkbox', Pam_Telegram_Api::enabled() && Pam_Bot::channel_enabled('telegram'));
    update_option('pam_telegram_enabled', 0);
    check('checkbox off → disabled', !Pam_Telegram_Api::enabled());
    update_option('pam_telegram_enabled', 1);
    update_option('pam_telegram_token', '');
    check('empty token → disabled', !Pam_Telegram_Api::enabled());
    update_option('pam_telegram_token', $TOKEN);

    $GLOBALS['__http'] = [];
    $GLOBALS['__http_res']['getMe'] = ['ok' => true, 'result' => ['id' => 7654321, 'username' => 'peyvandamn_tg_bot']];
    $r = $tg_real->call_detailed('getMe');
    check('outbound URL = {relay}/tg/bot<TOKEN>/<method>', $r['ok'] && ($GLOBALS['__http'][0][1] ?? '') === $RELAY . '/tg/bot' . $TOKEN . '/getMe');
    check('never api.telegram.org directly', !str_contains(implode(' ', array_column($GLOBALS['__http'], 1)), 'api.telegram.org'));
    check('channel key / label', $tg_real->channel() === 'telegram' && $tg_real->label() === 'تلگرام' && (new Pam_Bale_Api())->channel() === 'bale');
    check('file URL = {relay}/tg/file/bot<TOKEN>/<path>', $tg_real->file_url('photos/file_1.jpg') === $RELAY . '/tg/file/bot' . $TOKEN . '/photos/file_1.jpg');
    check('file path traversal refused', $tg_real->file_url('../etc/passwd') === '');
    check('webhook relay URL = {relay}/in/<secret>', Pam_Telegram_Api::webhook_relay_url('abc') === $RELAY . '/in/abc');
    $GLOBALS['__http_res']['sendMessage'] = ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized for ' . $RELAY . '/tg/bot' . $TOKEN . '/sendMessage'];
    $r = $tg_real->call_detailed('sendMessage', ['chat_id' => '1', 'text' => 'x']);
    check('error message redacts token', !$r['ok'] && !str_contains($r['error'], $TOKEN) && str_contains($r['error'], '401'));
    check('error_log never contains the token', !str_contains($errlog(), $TOKEN) && str_contains($errlog(), 'PAM telegram sendMessage failed'));
    unset($GLOBALS['__http_res']['sendMessage']);

    // ───── ۲. تنظیمات: تست اتصال، ثبت/وضعیت/حذف Webhook ─────
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-admin.php';
    $GLOBALS['__http'] = [];
    $out = Pam_Admin::run_telegram_action('test', $tg_real);
    check('getMe test stores bot username, message has no token', get_option('pam_telegram_bot_username') === 'peyvandamn_tg_bot' && str_contains($out, '@peyvandamn_tg_bot') && !str_contains($out, $TOKEN));
    $GLOBALS['__http'] = [];
    $out    = Pam_Admin::run_telegram_action('set', $tg_real);
    $secret = (string) get_option('pam_telegram_webhook_secret');
    $set    = json_decode($GLOBALS['__http'][0][2] ?? '{}', true);
    check('webhook secret auto-generated (40 alnum)', (bool) preg_match('/^[A-Za-z0-9]{40}$/', $secret));
    check('setWebhook via relay: url={relay}/in/{secret}, secret_token={secret}, allowed_updates message+callback_query',
        str_ends_with($GLOBALS['__http'][0][1], '/tg/bot' . $TOKEN . '/setWebhook') && ($set['url'] ?? '') === $RELAY . '/in/' . $secret
        && ($set['secret_token'] ?? '') === $secret && ($set['allowed_updates'] ?? []) === ['message', 'callback_query'] && str_contains($out, 'ثبت شد'));
    $GLOBALS['__http_res']['getWebhookInfo'] = ['ok' => true, 'result' => ['url' => $RELAY . '/in/' . $secret, 'pending_update_count' => 2]];
    $out = Pam_Admin::run_telegram_action('info', $tg_real);
    check('webhook info: registered with the right relay URL, secret not shown', str_contains($out, 'آدرس رله درست است') && !str_contains($out, $secret) && !str_contains($out, $TOKEN));
    $GLOBALS['__http'] = [];
    $out = Pam_Admin::run_telegram_action('delete', $tg_real);
    check('deleteWebhook via relay', str_ends_with($GLOBALS['__http'][0][1] ?? '', '/deleteWebhook') && str_contains($out, 'حذف شد'));
    $GLOBALS['__http'] = [];
    $out = Pam_Admin::run_telegram_action('sync', $tg_real);
    $methods = array_map(fn ($h) => substr($h[1], strrpos($h[1], '/') + 1), $GLOBALS['__http']);
    check('profile sync on Telegram: name/descriptions/commands, no setMyProfilePhoto', in_array('setMyCommands', $methods, true) && in_array('setMyDescription', $methods, true) && !in_array('setMyProfilePhoto', $methods, true) && str_contains($out, 'همگام شد'));
    // ۱.۲۴.۱ — همان متن‌هایی که مالک روی ربات تلگرام گذاشته؛ متن‌های بله (حتی سفارشی) به تلگرام نمی‌رسند.
    $body = [];
    foreach ($GLOBALS['__http'] as $h) { $body[substr($h[1], strrpos($h[1], '/') + 1)] = json_decode($h[2], true); }
    check('Telegram sync: setMyName «کلینیک زوج‌درمانی پیوند امن»', ($body['setMyName']['name'] ?? '') === 'کلینیک زوج‌درمانی پیوند امن');
    check('Telegram sync: short description (owner text)', ($body['setMyShortDescription']['short_description'] ?? '') === 'نوبت‌دهی آنلاین کلینیک پیوند امن، زیر نظر مهناز خوینی — زوج‌درمانی، مشاوره فردی و خانواده. peyvandamn.ir');
    $tgdesc = (string) ($body['setMyDescription']['description'] ?? '');
    check('Telegram sync: description = Telegram variant (حضوری/آنلاین/تلفنی، کارت‌به‌کارت و رسید، پیگیری و یادآوری، پذیرش)',
        str_contains($tgdesc, 'ربات رسمی') && str_contains($tgdesc, 'حضوری، آنلاین یا تلفنی') && str_contains($tgdesc, 'کارت‌به‌کارت') && str_contains($tgdesc, 'رسید')
        && str_contains($tgdesc, 'یادآوری') && str_contains($tgdesc, 'پذیرش') && !str_contains($tgdesc, 'بازو') && !str_contains($tgdesc, 'کیف پول') && mb_strlen($tgdesc) <= 512);
    check('Telegram sync: commands only /start «شروع و منوی اصلی» and /menu «نمایش منو»', ($body['setMyCommands']['commands'] ?? null) === [['command' => 'start', 'description' => 'شروع و منوی اصلی'], ['command' => 'menu', 'description' => 'نمایش منو']]);
    update_option('pam_bale_profile_desc', 'متن سفارشی بازوی بله با کیف پول بله');
    update_option('pam_bale_profile_commands', "book - رزرو\nhelp - راهنما");
    $tp = Pam_Bot_Profile::payloads('telegram');
    $bp = Pam_Bot_Profile::payloads('bale');
    check('custom Bale profile texts never leak into Telegram payloads', $tp['setMyDescription']['description'] === Pam_Bot_Profile::TG_DESC && count($tp['setMyCommands']['commands']) === 2
        && $bp['setMyDescription']['description'] === 'متن سفارشی بازوی بله با کیف پول بله' && $bp['setMyCommands']['commands'][0]['command'] === 'book');
    check('Bale default texts unchanged (بازو + کیف پول بله kept on Bale)', str_contains(Pam_Bot_Profile::DEFAULT_DESC, 'بازوی رسمی') && str_contains(Pam_Bot_Profile::DEFAULT_DESC, 'کیف پول بله') && Pam_Bot_Profile::caption('bale') === Pam_Bot_Profile::DEFAULT_CAPTION);
    check('Telegram welcome caption says «ربات»', str_contains(Pam_Bot_Profile::caption('telegram'), 'به ربات کلینیک پیوند امن') && !str_contains(Pam_Bot_Profile::caption('telegram'), 'بازو'));
    delete_option('pam_bale_profile_desc');
    delete_option('pam_bale_profile_commands');

    // ───── ۳. Webhook: secret مسیر + سرآیند، حذف تکرار ─────
    Pam_Webhook::routes();
    check('route /pamsg/v1/telegram/{secret} registered (POST)', isset($GLOBALS['__routes']['pamsg/v1/telegram/(?P<secret>[A-Za-z0-9]{20,80})']) && $GLOBALS['__routes']['pamsg/v1/telegram/(?P<secret>[A-Za-z0-9]{20,80})']['methods'] === 'POST');
    check('Bale route kept', isset($GLOBALS['__routes']['pamsg/v1/bale/(?P<secret>[A-Za-z0-9]{20,80})']));
    $req = fn (string $path, ?string $hdr, string $body = '{}') => new WP_REST_Request(['secret' => $path], $hdr === null ? [] : ['x_telegram_bot_api_secret_token' => $hdr], $body);
    check('path + header both correct → allowed', Pam_Webhook::check_telegram($req($secret, $secret)));
    check('missing header → refused', !Pam_Webhook::check_telegram($req($secret, null)));
    check('wrong header → refused', !Pam_Webhook::check_telegram($req($secret, str_repeat('a', 40))));
    check('wrong path → refused', !Pam_Webhook::check_telegram($req(str_repeat('b', 40), $secret)));
    check('Bale secret does not open Telegram route', !Pam_Webhook::check_telegram($req(Pam_Webhook::secret(), Pam_Webhook::secret())));
    update_option('pam_telegram_enabled', 0);
    check('disabled → refused even with correct secrets', !Pam_Webhook::check_telegram($req($secret, $secret)));
    update_option('pam_telegram_enabled', 1);

    // ───── راه‌اندازی هسته و کانال‌ها ─────
    update_option('pam_bale_enabled', 1);
    update_option('pam_bale_token', '1:x');
    update_option('pam_wallet_enabled', 1);
    update_option('pam_wallet_test_mode', 1);
    update_option('zdp_payment_method', 'manual');
    update_option('admin_email', 'admin@example.test');
    update_option('zdp_sms_body_id', '1234');
    update_option('zdp_services_list', [['id' => 'svc_a', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person']]);
    update_option('zdp_manual_payment_cards', [['id' => 'c1', 'bank_name' => 'ملی', 'card_number' => '6037991798255760', 'holder_name' => 'مهناز خوینی']]);
    add_filter('pas_send_sms', function ($r, $mobile, $body, $vars) { $GLOBALS['__sms'][] = $mobile; return true; }, 10, 4);
    $GLOBALS['__usercaps'] = [7 => ['zdp_manage_bookings' => true], 8 => ['manage_options' => true]];
    update_user_meta(50, 'cellphone', '09121110050');
    update_user_meta(50, 'zdp_full_name', 'سارا احمدی');

    $zdp = Plugin::instance();
    $bk  = $zdp->booking();
    S::boot($bk);
    add_action('zdp_booking_status_changed', ['Pam_Bot', 'on_booking_status_changed'], 20, 3);
    add_action('zdp_message_replied', ['Pam_Bot', 'on_message_replied'], 20, 3);
    Pam_Staff::boot();

    $tg   = new Fake_Tg();
    $bale = new Fake_Bale();
    Pam_Bot::set_api($bale);
    Pam_Bot::set_channel_api('telegram', $tg);
    Pam_Staff::set_api($bale);
    Pam_Staff::set_channel_api('telegram', $tg);
    check('both channels enabled', Pam_Bot::enabled_channels() === ['bale', 'telegram']);
    check('Pam_Wallet enabled for Bale (control)', Pam_Wallet::enabled());

    $clear_rl = function () {
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_') && !str_starts_with((string) $k, '_t_pam_rl_'), ARRAY_FILTER_USE_KEY);
    };
    $u = 5000;
    // همه‌ی update ها از مسیر واقعی Webhook تلگرام (با secret و سرآیند) می‌روند.
    $hook = function (array $update) use ($secret, $req): array {
        $r = $req($secret, $secret, json_encode($update, JSON_UNESCAPED_UNICODE));
        if (!Pam_Webhook::check_telegram($r)) { return ['refused' => true]; }
        return (array) Pam_Webhook::handle_telegram($r)->get_data();
    };
    $msg = function (string $from, string $text, array $extra = []) use ($hook, $clear_rl, &$u) {
        $clear_rl();
        return $hook(['update_id' => ++$u, 'message' => ['chat' => ['id' => (int) $from, 'type' => 'private'], 'from' => ['id' => (int) $from], 'text' => $text] + $extra]);
    };
    $cb = function (string $from, string $data) use ($hook, $clear_rl, &$u) {
        $clear_rl();
        return $hook(['update_id' => ++$u, 'callback_query' => ['id' => 'c' . (++$u), 'data' => $data, 'from' => ['id' => (int) $from], 'message' => ['chat' => ['id' => (int) $from]]]]);
    };

    // dedupe
    $dup = ['update_id' => 4242, 'message' => ['chat' => ['id' => 8001, 'type' => 'private'], 'from' => ['id' => 8001], 'text' => '/start']];
    $first  = $hook($dup);
    $n1     = count($tg->to('8001'));
    $second = $hook($dup);
    check('first update processed (welcome sent)', empty($first['duplicate']) && $n1 >= 1);
    check('duplicate update_id ignored (channel telegram)', !empty($second['duplicate']) && count($tg->to('8001')) === $n1 && isset(Pam_Store::$events['telegram']['4242']));
    check('same update_id on Bale channel is independent', Pam_Store::claim_update('bale', '4242'));
    check('Telegram /start reaches only the Telegram API', $bale->sent === []);

    // ───── ۴. رزرو کامل با دکمه‌ی شماره در تلگرام ─────
    $tz   = new DateTimeZone('Asia/Tehran');
    $date = '';
    foreach ($bk->get_booking_grid(14, 'in_person')['days'] as $d) {
        if (($d['slots']['10:00'] ?? '') === 'open' && $d['date'] > (new DateTimeImmutable('now', $tz))->modify('+2 days')->format('Y-m-d')) { $date = $d['date']; break; }
    }
    check('test grid has an open 10:00 slot', $date !== '');
    $sms0 = count($GLOBALS['__sms']);
    $msg('9001', '📅 رزرو نوبت');
    $ask = $tg->last_to('9001');
    check('unlinked Telegram chat asked for phone with request_contact button', !empty($ask['markup']['keyboard'][0][0]['request_contact']) && Pam_Store::get_session('telegram', '9001')['step'] === 'await_phone');
    $msg('9001', '', ['contact' => ['phone_number' => '+989121110050', 'user_id' => 9001]]);
    check('own contact links SMS-free on channel telegram', Pam_Store::linked_user('telegram', '9001') === 50 && Pam_Store::linked_user('bale', '9001') === 0 && count($GLOBALS['__sms']) === $sms0);
    check('link text names Telegram', (bool) array_filter($tg->to('9001'), fn ($m) => str_contains($m['text'], 'دکمه‌ی تلگرام تأیید شد')));
    check('separate session per channel (telegram)', isset(Pam_Store::$sessions['telegram']['9001']) && !isset(Pam_Store::$sessions['bale']['9001']));
    $cb('9001', 's:svc_a');
    $cb('9001', 'd:' . $date);
    $cb('9001', 't:10:00');
    check('reaches confirm step', Pam_Store::get_session('telegram', '9001')['step'] === 'confirm');
    $cb('9001', 'ok:1');
    $B = (int) $wpdb->get_var('SELECT MAX(id) FROM wp_zdp_bookings');
    $row = $bk->get_booking($B);
    check("booking created with source telegram («ربات تلگرام»)", $B > 0 && $row->booking_source === 'telegram' && Booking::ALL_SOURCES[$row->booking_source] === 'ربات تلگرام' && (int) $row->user_id === 50);
    $all_cbs = [];
    foreach ($tg->to('9001') as $m) { $all_cbs = array_merge($all_cbs, $cbs($m['markup'])); }
    $all_txt = implode("\n", array_column($tg->to('9001'), 'text'));
    check('card-to-card instructions sent', str_contains($all_txt, 'درخواست نوبت شما ثبت شد') && str_contains($all_txt, 'عکس رسید'));
    check('no Bale wallet buttons/text on Telegram', !array_filter($all_cbs, fn ($c) => str_starts_with($c, 'wpay:')) && !str_contains($all_txt, 'کیف پول بله'));
    check('no sendInvoice on Telegram', !array_filter($GLOBALS['__http'], fn ($h) => str_ends_with($h[1], '/sendInvoice')));

    // ───── ۵. کارمند: اتصال گفتگوی پذیرش تلگرام + هشدار به هر دو کانال ─────
    $tok = Pam_Staff::issue_token(7);
    $msg('9001', '/start staff_' . $tok);
    check('client-linked Telegram account cannot become staff chat', Pam_Staff::linked_staff('9001', Pam_Staff::TELEGRAM_CHANNEL) === 0 && str_contains($tg->last_to('9001')['text'], 'حساب تلگرام به‌عنوان مراجع متصل'));
    $msg('7100', '/start staff_' . $tok);
    check('Telegram staff chat linked under channel telegram_staff', Pam_Staff::staff_user('7100', 'telegram_staff') === 7 && Pam_Staff::staff_user('7100') === 0
        && (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_pam_channel_links WHERE channel = 'telegram_staff' AND external_id = '7100'") === 1);
    check('t.me deep link uses Telegram bot username', Pam_Staff::deep_link('x' . str_repeat('0', 31), 'telegram') === 'https://t.me/peyvandamn_tg_bot?start=staff_x' . str_repeat('0', 31));
    Pam_Staff::link('700', '700', 8); // کارمند بله
    $msg('7100', '📅 رزرو نوبت');
    check('Telegram staff chat never enters client flow', Pam_Store::get_session('telegram', '7100')['step'] === '' && str_contains($tg->last_to('7100')['text'], 'گفتگوی پذیرش'));
    $tg->sent = $bale->sent = [];
    $n = Pam_Staff::broadcast('🔔 آزمون هشدار');
    check('broadcast reaches Bale staff and Telegram staff', $n === 2 && $bale->last_to('700')['text'] === '🔔 آزمون هشدار' && $tg->last_to('7100')['text'] === '🔔 آزمون هشدار');

    // رسید عکس از تلگرام → دانلود از رله /tg/file/ و هشدار رسید در هر دو کانال
    $jpeg = hex2bin('FFD8FFE000104A46494600010100000100010000FFC0001108000100010301110002110103110100FFD9');
    $GLOBALS['__file_bytes'] = $jpeg;
    $GLOBALS['__http_res']['getFile'] = ['ok' => true, 'result' => ['file_id' => 'AgAD1', 'file_path' => 'photos/file_7.jpg', 'file_size' => strlen($jpeg)]];
    $GLOBALS['__http'] = [];
    $tg->photos = $bale->photos = [];
    $msg('9001', '', ['photo' => [['file_id' => 'small'], ['file_id' => 'AgAD1']]]);
    $gets = array_values(array_filter($GLOBALS['__http'], fn ($h) => $h[0] === 'GET'));
    check('getFile via relay', (bool) array_filter($GLOBALS['__http'], fn ($h) => $h[1] === $RELAY . '/tg/bot' . $TOKEN . '/getFile' && str_contains($h[2], 'AgAD1')));
    check('receipt downloaded from {relay}/tg/file/bot<TOKEN>/<file_path>', count($gets) === 1 && $gets[0][1] === $RELAY . '/tg/file/bot' . $TOKEN . '/photos/file_7.jpg');
    $row = $bk->get_booking($B);
    check('receipt stored for the booking (channel telegram)', (string) $row->receipt_path !== '' && $wpdb->get_var("SELECT channel FROM wp_zdp_booking_receipts WHERE booking_id = $B") === 'telegram');
    check('client told receipt received', str_contains($tg->last_to('9001')['text'], 'رسید دریافت شد'));
    check('receipt alert (photo) to staff on both channels', count(array_filter($bale->photos, fn ($p) => $p['chat'] === '700')) === 1 && count(array_filter($tg->photos, fn ($p) => $p['chat'] === '7100')) === 1);
    check('token absent from all logs', !str_contains($errlog(), $TOKEN));

    // ───── ۶. اعلان به مراجع در هر دو کانال: پاسخ پذیرش، یادآوری ─────
    Pam_Store::link('bale', '900', '900', 50, '09121110050'); // همان مراجع در بله هم متصل است
    $tg->sent = $bale->sent = [];
    $sent = Pam_Bot::notify_user(50, 'سلام از پذیرش', ['inline_keyboard' => [[['text' => '👛 پرداخت با کیف پول بله', 'callback_data' => 'wpay:1']], [['text' => '🧾', 'callback_data' => 'm:receipt']]]]);
    check('notify_user reaches both linked chats', $sent === 2 && $bale->last_to('900')['text'] === 'سلام از پذیرش' && $tg->last_to('9001')['text'] === 'سلام از پذیرش');
    check('wallet button stripped on Telegram, kept on Bale', $cbs($tg->last_to('9001')['markup']) === ['m:receipt'] && in_array('wpay:1', $cbs($bale->last_to('900')['markup']), true));
    $tg->sent = $bale->sent = [];
    Pam_Bot::on_message_replied(1, 50, 'پاسخ تست');
    check('reception reply → both channels', str_contains($bale->last_to('900')['text'], 'پاسخ تست') && str_contains($tg->last_to('9001')['text'], 'پاسخ تست'));

    $soon = (new DateTimeImmutable('now', $tz))->modify('+5 hours');
    $wpdb->insert('wp_zdp_bookings', ['user_id' => 50, 'service_name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'booking_date' => $soon->format('Y-m-d'), 'booking_time' => $soon->format('H:00'), 'status' => 'تایید شده', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $R = (int) $wpdb->insert_id;
    S::sync_from_legacy($R, 'test');
    $tg->sent = $bale->sent = [];
    $res = Pam_Reminders::run();
    check('24h reminder claimed once', in_array($R, $res['24h'], true));
    check('reminder sent to both Bale and Telegram chats', str_contains($bale->last_to('900')['text'], 'یادآوری') && str_contains($tg->last_to('9001')['text'], 'یادآوری'));
    $res2 = Pam_Reminders::run();
    check('no duplicate reminder', !in_array($R, $res2['24h'], true));

    // تلگرام تنها (بله خاموش) هم کار می‌کند
    update_option('pam_bale_enabled', 0);
    $tg->sent = $bale->sent = [];
    check('Bale off: only telegram channel enabled', Pam_Bot::enabled_channels() === ['telegram']);
    check('Bale off: notify_user still reaches Telegram only', Pam_Bot::notify_user(50, 'فقط تلگرام') === 1 && $bale->sent === [] && $tg->last_to('9001')['text'] === 'فقط تلگرام');
    update_option('pam_bale_enabled', 1);

    // تلگرام خاموش → هیچ پیامی به تلگرام
    update_option('pam_telegram_relay_url', '');
    $tg->sent = $bale->sent = [];
    check('relay emptied → Telegram disabled for notifications', Pam_Bot::notify_user(50, 'فقط بله') === 1 && $tg->sent === [] && $bale->last_to('900')['text'] === 'فقط بله');
    check('relay emptied → staff broadcast only to Bale', Pam_Staff::broadcast('هشدار') === 1 && $tg->sent === []);
    check('relay emptied → webhook refused', !Pam_Webhook::check_telegram($req($secret, $secret)));
    update_option('pam_telegram_relay_url', $RELAY);

    // ───── ۷. ضدسوءاستفاده: محدودیت نرخ برای هر گفتگوی تلگرام ─────
    $tg->sent = [];
    for ($i = 0; $i < 35; $i++) {
        $hook(['update_id' => ++$u, 'message' => ['chat' => ['id' => 8800, 'type' => 'private'], 'from' => ['id' => 8800], 'text' => '❓ راهنما']]);
    }
    check('rate limit (30/min per chat) applies on Telegram', count($tg->to('8800')) === 30 && get_transient('pam_rl_' . md5('telegram8800')) === 30);
    check('rate-limit key is per channel (Bale key untouched)', get_transient('pam_rl_' . md5('bale8800')) === false);

    // ───── ۷ب. ۱.۲۴.۱ — طراحی و واژگان تلگرام ─────
    $btn_texts = function (?array $markup): array {
        $o = [];
        foreach (['inline_keyboard', 'keyboard'] as $k) { foreach ((array) ($markup[$k] ?? []) as $row) { foreach ($row as $b) { $o[] = (string) ($b['text'] ?? ''); } } }
        return $o;
    };
    check('bundled welcome logo exists (640×640 JPEG)', ($inf = @getimagesize(ZDP_PLUGIN_DIR . 'assets/bot/welcome-logo.jpg')) && $inf[0] === 640 && $inf[1] === 640 && $inf['mime'] === 'image/jpeg' && Pam_Bot_Profile::default_welcome_path() !== '');
    delete_option('pam_bale_welcome_photo_cache_telegram');
    delete_option('pam_bale_welcome_photo_cache');
    $GLOBALS['__http_res']['sendPhoto'] = ['ok' => true, 'result' => ['message_id' => 1, 'photo' => [['file_id' => 'TG-SMALL'], ['file_id' => 'TG-BIG']]]];
    $tg->sent = [];
    $GLOBALS['__http'] = [];
    $msg('9300', '/start');
    $photos = array_values(array_filter($GLOBALS['__http'], fn ($h) => str_ends_with($h[1], '/sendPhoto')));
    check('Telegram /start: no image configured → bundled logo uploaded once (multipart) with Telegram caption',
        count($photos) === 1 && str_starts_with($photos[0][1], $RELAY . '/tg/bot') && str_contains($photos[0][2], 'filename="peyvandamn-welcome.jpg"')
        && str_contains($photos[0][2], 'به ربات کلینیک پیوند امن') && str_contains($photos[0][2], 'inline_keyboard'));
    check('Telegram welcome photo file_id cached per channel (Bale cache untouched)', (get_option('pam_bale_welcome_photo_cache_telegram')['file_id'] ?? '') === 'TG-BIG' && get_option('pam_bale_welcome_photo_cache', []) === []);
    $GLOBALS['__http'] = [];
    $msg('9300', '/start');
    $photos = array_values(array_filter($GLOBALS['__http'], fn ($h) => str_ends_with($h[1], '/sendPhoto')));
    check('second Telegram /start reuses cached file_id (no re-upload)', count($photos) === 1 && (json_decode($photos[0][2], true)['photo'] ?? '') === 'TG-BIG');
    check('menu hint says «منوی ربات»', (bool) array_filter($tg->to('9300'), fn ($m) => str_contains($m['text'], 'منوی ربات')));
    $menu = $tg->last_to('9300')['markup'];
    check('reply keyboard: 2 buttons per row', !empty($menu['keyboard']) && !array_filter($menu['keyboard'], fn ($r) => count($r) !== 2));

    // همه‌ی خروجی‌های مراجع در تلگرام: بدون «بازو» و «کیف پول»، دکمه‌ها کوتاه.
    Pam_Store::link('telegram', '9400', '9400', 50, '09121110050');
    $tg->sent = [];
    $GLOBALS['__http'] = [];
    $msg('9400', '/start');
    $msg('9400', '/menu');
    $msg('9400', '❓ راهنما');
    $msg('9400', '📍 آدرس و تماس');
    $msg('9400', '💳 تعرفه‌ها');
    $cb('9400', 'm:contact');
    $msg('9400', '🔎 پیگیری نوبت');
    $msg('9400', '📅 رزرو نوبت');
    $svc_msg = $tg->last_to('9400');
    $cb('9400', 'x');
    $msg('9400', '/packages');
    $pk_list = $tg->last_to('9400');
    $cb('9400', 'pks:svc_a');
    $offers_msg = $tg->last_to('9400');
    $offer_cbs  = array_values(array_filter($cbs($offers_msg['markup']), fn ($c) => str_starts_with($c, 'pko:')));
    if ($offer_cbs) { $cb('9400', $offer_cbs[0]); }
    $pk_summary = $tg->last_to('9400');
    $outs = array_merge(array_column($tg->to('9400'), 'text'), array_map(fn ($h) => $h[2], array_filter($GLOBALS['__http'], fn ($h) => str_ends_with($h[1], '/sendPhoto'))));
    $btns = [];
    foreach ($tg->to('9400') as $m) { $btns = array_merge($btns, $btn_texts($m['markup'])); }
    $all = implode("\n", array_merge($outs, $btns));
    check('Telegram client outputs (welcome, menu, help, contact, prices, tracking, booking, packages): no «بازو»', count($tg->to('9400')) >= 10 && !str_contains($all, 'بازو'));
    check('Telegram client outputs: no «کیف پول»', !str_contains($all, 'کیف پول'));
    check('help on Telegram says «همین ربات»', (bool) array_filter($tg->to('9400'), fn ($m) => str_contains($m['text'], 'در همین ربات')));
    check('package offers shown with short buttons (pko:)', $offer_cbs !== []);
    $offer_btns = array_values(array_filter($btn_texts($offers_msg['markup']), fn ($t) => str_starts_with($t, '🎁')));
    check('package button labels ≤ 32 chars, «🎁 N جلسه · P+F هدیه» style', $offer_btns && !array_filter($offer_btns, fn ($t) => mb_strlen($t) > 32) && !array_filter($offer_btns, fn ($t) => str_contains($t, 'تومان')));
    check('package offer buttons two per row', count($offers_msg['markup']['inline_keyboard'][0]) === min(2, count($offer_btns)));
    check('full package labels + amounts kept in the offers message', str_contains($offers_msg['text'], 'بسته‌ی') && str_contains($offers_msg['text'], 'جلسه‌ای') && str_contains($offers_msg['text'], 'تومان'));
    check('package purchase summary keeps full label + separator', str_contains($pk_summary['text'], 'خلاصه‌ی خرید بسته') && str_contains($pk_summary['text'], '— — —') && str_contains($pk_summary['text'], 'جلسه‌ای'));
    check('service picker: short buttons, prices in text', str_contains($svc_msg['text'], 'مرحله ۱ از ۴') && str_contains($svc_msg['text'], '۱٬۸۰۰٬۰۰۰ تومان') && !array_filter($btn_texts($svc_msg['markup']), fn ($t) => str_contains($t, 'تومان')));
    $long = array_filter($btns, fn ($t) => mb_strlen($t) > 32);
    check('every Telegram inline/reply button ≤ 32 chars, none cut with «…»', $long === [] && !array_filter($btns, fn ($t) => str_ends_with($t, '…')));
    check('inline buttons start with an emoji', !array_filter($btns, fn ($t) => $t !== '' && preg_match('/^[\p{Arabic}A-Za-z0-9]/u', $t)));
    check('amounts/dates in Persian digits in Telegram texts', !preg_match('/\d{1,3},\d{3}/', implode("\n", array_column($tg->to('9400'), 'text'))));

    // دکمه‌ی کوتاه بسته: همان قالب در هر دو کانال.
    $bb = new Pam_Bot($bale, null, 'bale');
    $tb = new Pam_Bot($tg, null, 'telegram');
    $o10 = ['total' => 10, 'free' => 2, 'amount' => 14400000, 'label' => 'بسته‌ی ۱۰ جلسه‌ای (۸ جلسه پرداخت + ۲ جلسه هدیه)'];
    check('offer_button: «🎁 ۱۰ جلسه · ۸+۲ هدیه» on both channels', $tb->offer_button($o10) === '🎁 ۱۰ جلسه · ۸+۲ هدیه' && $bb->offer_button($o10) === '🎁 ۱۰ جلسه · ۸+۲ هدیه' && mb_strlen($tb->offer_button($o10)) <= 32);
    check('offer_button without gift: «🎁 ۵ جلسه»', $tb->offer_button(['total' => 5, 'free' => 0]) === '🎁 ۵ جلسه');
    check('bot_word: Bale «بازو», Telegram «ربات»', $bb->bot_word() === 'بازو' && $tb->bot_word() === 'ربات');
    check('btn() trims long labels to ≤ 28 with «…»', mb_strlen(Pam_Bot::btn('🩺 ' . str_repeat('زوج‌درمانی ', 6))) === 28 && str_ends_with(Pam_Bot::btn('🩺 ' . str_repeat('زوج‌درمانی ', 6)), '…'));
    check('staff help on Telegram: no wallet mention; Bale keeps it', !str_contains(Pam_Staff::help_text('telegram'), 'کیف پول') && str_contains(Pam_Staff::help_text('bale'), 'کیف پول'));

    // ───── ۸. فایل‌ها ─────
    $src = file_get_contents(ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-telegram-api.php') . file_get_contents(ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-admin.php');
    check('admin never echoes the token value', !preg_match('/echo[^;]*Pam_Telegram_Api::token\(\)/', $src) && str_contains($src, 'type="password" name="pam_telegram_token"'));
    check('no direct api.telegram.org URL in code paths', !preg_match('#[\'"]https://api\.telegram\.org#', file_get_contents(ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-telegram-api.php') . file_get_contents(ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bot.php')));

    @array_map('unlink', glob($GLOBALS['__uploads'] . '/*') ?: []);
    echo "\ntelegram-bot-tests: {$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
