<?php
/**
 * آزمون پروفایل و خوش‌آمد بازوی بله (client-portal 1.19.0) بدون وردپرس:
 * payload همگام‌سازی (طول‌ها، فرمان‌ها)، تصویر مربعی JPG، پیام خوش‌آمد با عکس و
 * دکمه، فرمان‌های تازه، نوبت منتظر پرداخت بعد از خوش‌آمد، رسید پرداخت و
 * نشت‌نکردن توکن در خطا/لاگ/بدنه‌ی درخواست.
 * اجرا: php tests/bale-bot-profile-tests.php
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);

    const SECRET_TOKEN = '987654321:AAbbCCddEEffGGhhIIjjKKllMMnnOOpp_-qq';

    $GLOBALS['opts']    = ['pam_bale_enabled' => 1, 'pam_bale_token' => SECRET_TOKEN];
    $GLOBALS['trans']   = [];
    $GLOBALS['umeta']   = [];
    $GLOBALS['http']    = [];
    $GLOBALS['http_response'] = null;
    $GLOBALS['files']   = [];
    $GLOBALS['theme']   = [];

    function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
    function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
    function delete_option($k) { unset($GLOBALS['opts'][$k]); return true; }
    function get_transient($k) { return $GLOBALS['trans'][$k] ?? false; }
    function set_transient($k, $v, $t = 0) { $GLOBALS['trans'][$k] = $v; return true; }
    function get_user_meta($u, $k, $s = false) { return $GLOBALS['umeta'][$u][$k] ?? ''; }
    function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
    function sanitize_key($s) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $s)); }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }
    function do_action(...$a) { $GLOBALS['actions'][] = $a; }
    function wp_salt($s = 'auth') { return 'salt'; }
    function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    function get_theme_mod($k, $d = false) { return $GLOBALS['theme'][$k] ?? $d; }
    function get_attached_file($id) { return $GLOBALS['files'][$id] ?? ''; }
    function is_wp_error($x) { return $x instanceof WP_Error; }
    final class WP_Error { public function get_error_code() { return 'http_request_failed'; } }
    function wp_remote_post($url, $args) { $GLOBALS['http'][] = ['url' => $url, 'args' => $args]; return $GLOBALS['http_response'] ?? ['body' => '{"ok":true,"result":true}', 'code' => 200]; }
    function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
    function wp_remote_retrieve_response_code($r) { return $r['code'] ?? 0; }

    final class Pam_Store
    {
        public static array $sessions = [];
        public static array $links = [];
        public static function get_session(string $c, string $chat): array { return self::$sessions[$chat] ?? ['step' => '', 'data' => []]; }
        public static function save_session(string $c, string $chat, string $step, array $data): void { self::$sessions[$chat] = ['step' => $step, 'data' => $data]; }
        public static function linked_user(string $c, string $ext): int { return self::$links[$ext]['user_id'] ?? 0; }
        public static function link(string $c, string $ext, string $chat, int $u, string $m): void { self::$links[$ext] = ['user_id' => $u, 'chat' => $chat]; }
        public static function unlink(string $c, string $ext): void { unset(self::$links[$ext]); }
        public static function chats_for_user(string $c, int $u): array { return []; }
    }

    $base = __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/';
    require $base . 'class-pam-bale-api.php';
    require $base . 'class-pam-bot-profile.php';

    final class Fake_Api extends Pam_Bale_Api
    {
        public array $calls = [];
        public array $multipart = [];
        public array $sent = [];
        public bool $photo_fail = false;
        public bool $fail_all = false;
        public function call_detailed(string $method, array $params = []): array
        {
            $this->calls[] = [$method, $params];
            if ($this->fail_all || ($method === 'sendPhoto' && $this->photo_fail)) {
                return ['ok' => false, 'result' => null, 'error' => '400 Bad Request'];
            }
            return ['ok' => true, 'result' => $method === 'getMe' ? ['username' => 'peyvandamn_bot', 'first_name' => 'x'] : ['ok' => true], 'error' => ''];
        }
        public function call_multipart(string $method, array $fields, array $files): array
        {
            $this->multipart[] = [$method, $fields, $files];
            if ($method === 'sendPhoto' && $this->photo_fail) {
                return ['ok' => false, 'result' => null, 'error' => 'x'];
            }
            return ['ok' => true, 'result' => $method === 'sendPhoto' ? ['photo' => [['file_id' => 'small'], ['file_id' => 'FILE-BIG']]] : ['value' => true], 'error' => ''];
        }
        public function send(string $chat_id, string $text, ?array $markup = null): void { $this->sent[] = ['chat' => $chat_id, 'text' => $text, 'markup' => $markup]; }
        public function answer_callback(string $id, string $t = ''): void {}
        public function last(): array { return end($this->sent) ?: []; }
        public function count(string $m): int { return count(array_filter($this->calls, fn ($c) => $c[0] === $m)) + count(array_filter($this->multipart, fn ($c) => $c[0] === $m)); }
    }
}

namespace ZoojDarman\ClientPortal {
    final class Jalali
    {
        public static function to_jalali(int $y, int $m, int $d): array { return [1405, 10, 8]; }
        public static function weekday_name(int $w): string { return ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'][$w]; }
        public static function month_name(int $m): string { return 'دی'; }
    }
    final class Packages
    {
        public static function offers(): array { return [['total' => 5, 'free' => 1], ['total' => 10, 'free' => 2]]; }
        public static function enabled(): bool { return true; }
        public static function remaining_of(object $p): int { return 4; }
        public function get_packages_for_user(int $u): array { return [(object) ['status' => 'active', 'service_name' => 'زوج‌درمانی حضوری', 'sessions_total' => 5]]; }
    }
    final class Fake_Booking
    {
        public array $bookings = [];
        public function get_services(): array { return [['id' => 'svc1', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person']]; }
        public function get_pending_manual_payment_booking(int $u): ?object { foreach ($this->bookings as $b) { if ($b->user_id === $u && $b->status === 'در انتظار تایید واریز') { return $b; } } return null; }
        public function get_bookings_for_user(int $u): array { return array_values(array_filter($this->bookings, fn ($b) => $b->user_id === $u)); }
    }
    final class Plugin
    {
        private static ?Plugin $i = null;
        public Fake_Booking $b;
        public static function instance(): Plugin { return self::$i ??= new self(); }
        private function __construct() { $this->b = new Fake_Booking(); }
        public function booking(): Fake_Booking { return $this->b; }
        public function packages(): Packages { return new Packages(); }
    }
}

namespace {
    require $base . 'class-pam-bot.php';
    require $base . 'class-pam-wallet-store.php';
    require $base . 'class-pam-wallet.php';

    $pass = 0;
    $fail = 0;
    function check(string $name, bool $ok): void
    {
        global $pass, $fail;
        if ($ok) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
    }
    function msg(string $text, int $from = 900): array { static $u = 0; return ['update_id' => ++$u, 'message' => ['chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from], 'text' => $text]]; }
    function cb(string $data, int $from = 900): array { static $u = 1000; return ['update_id' => ++$u, 'callback_query' => ['id' => 'c' . $u, 'data' => $data, 'from' => ['id' => $from], 'message' => ['chat' => ['id' => $from]]]]; }
    function all_text(Fake_Api $api): string { return implode("\n", array_map(fn ($m) => $m['text'], $api->sent)); }

    // ── payload همگام‌سازی ─────────────────────────────────────────
    $p = Pam_Bot_Profile::payloads();
    check('setMyName default', $p['setMyName']['name'] === 'کلینیک زوج‌درمانی پیوند امن');
    check('name 1..64', mb_strlen($p['setMyName']['name']) >= 1 && mb_strlen($p['setMyName']['name']) <= 64);
    check('short description ≤120', mb_strlen($p['setMyShortDescription']['short_description']) <= 120 && str_contains($p['setMyShortDescription']['short_description'], 'peyvandamn.ir'));
    check('short description has phone', str_contains($p['setMyShortDescription']['short_description'], '۰۲۱-۴۴۶۰۰۹۸۰'));
    check('description ≤512', mb_strlen($p['setMyDescription']['description']) <= 512);
    check('description confidentiality line', str_contains($p['setMyDescription']['description'], 'اطلاعات شما محرمانه می‌ماند و فقط در اختیار کلینیک است.'));
    foreach (['رزرو نوبت', 'نوبت‌هایتان', 'بسته‌ی جلسات', 'کیف پول بله', 'کارت‌به‌کارت', 'پذیرش'] as $w) {
        check("description mentions $w", str_contains($p['setMyDescription']['description'], $w));
    }
    $cmds = array_column($p['setMyCommands']['commands'], 'command');
    check('commands list', $cmds === ['start', 'book', 'mybookings', 'packages', 'contact', 'help']);
    $okShape = true;
    foreach ($p['setMyCommands']['commands'] as $c) {
        $okShape = $okShape && preg_match('/^[a-z0-9_]{1,32}$/', $c['command']) && mb_strlen($c['description']) >= 1 && mb_strlen($c['description']) <= 256;
    }
    check('commands shape', $okShape);
    $descs = array_column($p['setMyCommands']['commands'], 'description', 'command');
    check('command descriptions', $descs['book'] === 'رزرو نوبت' && $descs['mybookings'] === 'نوبت‌های من' && $descs['packages'] === 'بسته‌های جلسات' && $descs['contact'] === 'تماس با پذیرش' && $descs['help'] === 'راهنما');
    $all = json_encode([$p, Pam_Bot_Profile::caption()], JSON_UNESCAPED_UNICODE);
    check('no دکتر / بهترین / license in profile texts', !str_contains($all, 'دکتر') && !str_contains($all, 'بهترین') && !str_contains($all, '۱۴۱۴۰۸۳') && !str_contains($all, 'پروانه'));

    check('parse_commands', Pam_Bot_Profile::parse_commands("/book - رزرو\nBAD LINE\nhelp: راهنما") === [['command' => 'book', 'description' => 'رزرو'], ['command' => 'help', 'description' => 'راهنما']]);
    check('validate ok defaults', Pam_Bot_Profile::validate(Pam_Bot_Profile::DEFAULT_NAME, Pam_Bot_Profile::DEFAULT_SHORT, Pam_Bot_Profile::DEFAULT_DESC, '', Pam_Bot_Profile::DEFAULT_CAPTION) === []);
    check('validate long name', count(Pam_Bot_Profile::validate(str_repeat('ا', 65), '', '', '', '')) === 1);
    check('validate long short', count(Pam_Bot_Profile::validate('x', str_repeat('ا', 121), '', '', '')) === 1);
    check('validate long desc', count(Pam_Bot_Profile::validate('x', '', str_repeat('ا', 513), '', '')) === 1);
    check('validate bad commands', count(Pam_Bot_Profile::validate('x', '', '', 'Not Valid', '')) === 1);
    $GLOBALS['opts']['pam_bale_profile_name'] = 'نام سفارشی';
    check('custom name option used', Pam_Bot_Profile::payloads()['setMyName']['name'] === 'نام سفارشی');
    unset($GLOBALS['opts']['pam_bale_profile_name']);

    // ── تصویر مربعی ─────────────────────────────────────────────────
    $tmp = sys_get_temp_dir() . '/pam-logo-test.png';
    $im  = imagecreatetruecolor(300, 150);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagefilledrectangle($im, 100, 40, 200, 110, imagecolorallocate($im, 30, 120, 90));
    imagepng($im, $tmp);
    $GLOBALS['files'][1137] = $tmp;
    $GLOBALS['theme']['custom_logo'] = 1137;
    $sq = Pam_Bot_Profile::square_jpeg(1137);
    // ۱.۲۴.۲ (L4): GD بدون JPEG → null بی‌خطا (نه Fatal)؛ بررسی تصویر فقط وقتی imagejpeg هست.
    $HAS_JPEG = function_exists('imagejpeg');
    if ($HAS_JPEG) {
        $info = $sq ? getimagesizefromstring($sq[1]) : false;
        check('logo → square 640 JPEG', $info && $info[0] === 640 && $info[1] === 640 && $info['mime'] === 'image/jpeg');
        $px = imagecreatefromstring($sq[1]);
        $c  = imagecolorsforindex($px, imagecolorat($px, 5, 5));
        check('transparent padding flattened to white', $c['red'] > 240 && $c['green'] > 240 && $c['blue'] > 240);
    } else {
        check('no GD JPEG: square_jpeg returns null without fatal (1.24.2)', $sq === null);
    }
    check('profile photo default = logo when no site icon', Pam_Bot_Profile::profile_attachment_id() === 1137);
    $GLOBALS['opts']['site_icon'] = 55;
    check('profile photo prefers site icon', Pam_Bot_Profile::profile_attachment_id() === 55);
    unset($GLOBALS['opts']['site_icon']);
    check('missing attachment → null', Pam_Bot_Profile::square_jpeg(999) === null);

    // ── sync ────────────────────────────────────────────────────────
    $api = new Fake_Api();
    $res = Pam_Bot_Profile::sync($api);
    check('sync calls methods in order', array_column($api->calls, 0) === ['setMyName', 'setMyShortDescription', 'setMyDescription', 'setMyCommands']);
    check('sync result per method', array_keys($res) === ['setMyName', 'setMyShortDescription', 'setMyDescription', 'setMyCommands', 'setMyProfilePhoto'] && (!$HAS_JPEG || !in_array(false, array_column($res, 'ok'), true)));
    if ($HAS_JPEG) {
        [$m, $fields, $upl] = $api->multipart[0];
        check('profile photo multipart', $m === 'setMyProfilePhoto' && json_decode($fields['photo'], true) === ['type' => 'static', 'photo' => 'attach://avatar'] && isset($upl["avatar"]) && $upl["avatar"][2] === 'image/jpeg');
    } else {
        check('no GD JPEG: profile photo reported as failed, sync does not crash', ($res['setMyProfilePhoto']['ok'] ?? true) === false && $api->multipart === []);
    }
    check('sync results stored', ($GLOBALS['opts'][Pam_Bot_Profile::OPTION_RESULTS]['results']['setMyName']['ok'] ?? false) === true);
    $GLOBALS['files'] = [];
    $res = Pam_Bot_Profile::sync(new Fake_Api());
    check('missing logo reported, others still run', $res['setMyProfilePhoto']['ok'] === false && $res['setMyName']['ok'] === true);
    $GLOBALS['files'][1137] = $tmp;
    $read = Pam_Bot_Profile::read_current(new Fake_Api());
    check('read_current getMe', $read['getMe']['ok'] && str_contains($read['getMe']['value'], '@peyvandamn_bot'));

    // ── نشت توکن ────────────────────────────────────────────────────
    $log = sys_get_temp_dir() . '/pam-err-' . getmypid() . '.log';
    @unlink($log);
    ini_set('error_log', $log);
    $real = new Pam_Bale_Api();
    $GLOBALS['http_response'] = ['body' => json_encode(['ok' => false, 'error_code' => 400, 'description' => 'bad url https://tapi.bale.ai/bot' . SECRET_TOKEN . '/setMyName']), 'code' => 400];
    $r = $real->call_detailed('setMyName', ['name' => 'x']);
    check('error returned', $r['ok'] === false && str_contains($r['error'], '400'));
    check('error redacted', !str_contains($r['error'], SECRET_TOKEN) && !str_contains($r['error'], 'AAbbCC'));
    $GLOBALS['http_response'] = null;
    $r = $real->call_multipart('setMyProfilePhoto', ['photo' => '{"type":"static","photo":"attach://avatar"}'], ['avatar' => ['a.jpg', 'JPEGBYTES', 'image/jpeg']]);
    $last = end($GLOBALS['http']);
    check('multipart ok', $r['ok'] === true && str_contains($last['args']['headers']['Content-Type'], 'multipart/form-data; boundary='));
    check('multipart body has file and field', str_contains($last['args']['body'], 'name="avatar"; filename="a.jpg"') && str_contains($last['args']['body'], 'attach://avatar'));
    $real->call_detailed('getMyName');
    check('empty params sent as JSON object {}', end($GLOBALS['http'])['args']['body'] === '{}');
    $bodies = implode('', array_map(fn ($h) => (string) $h['args']['body'], $GLOBALS['http']));
    check('token never in request bodies', !str_contains($bodies, SECRET_TOKEN));
    $GLOBALS['http_response'] = ['body' => json_encode(['ok' => false, 'description' => 'token ' . SECRET_TOKEN]), 'code' => 401];
    $sync = Pam_Bot_Profile::sync($real);
    $GLOBALS['http_response'] = null;
    check('sync errors redacted', !str_contains(json_encode($sync), SECRET_TOKEN) && !str_contains(json_encode($GLOBALS['opts'][Pam_Bot_Profile::OPTION_RESULTS]), SECRET_TOKEN));
    check('error log has no token', !is_file($log) || !str_contains((string) file_get_contents($log), SECRET_TOKEN));
    @unlink($log);
    $admin = (string) file_get_contents($base . 'class-pam-admin.php');
    $leak  = false;
    foreach (explode("\n", $admin) as $line) {
        if (str_contains($line, 'echo') && (str_contains($line, '::token(') || str_contains($line, 'pam_bale_token\''))) { $leak = true; }
    }
    check('admin never echoes bot token', !$leak);
    check('admin has profile section and sync button', str_contains($admin, 'پروفایل بازو') && str_contains($admin, 'همگام‌سازی پروفایل بازو'));

    // ── /start: خوش‌آمد با عکس و دکمه ────────────────────────────────
    $api = new Fake_Api();
    $bot = new Pam_Bot($api);
    $bot->handle_update(msg('/start'));
    [$m, $fields, $upl] = $api->multipart[0] ?? ['', [], []];
    check('welcome photo uploaded', $m === 'sendPhoto' && ($upl["photo"][2] ?? "") === "image/jpeg" && $fields['chat_id'] === '900');
    $cap = (string) ($fields['caption'] ?? '');
    check('caption names clinic and Mahnaz (site wording)', str_contains($cap, 'کلینیک پیوند امن، زیر نظر مهناز خوینی، روان‌شناس و زوج‌درمانگر'));
    check('caption no دکتر/بهترین', !str_contains($cap, 'دکتر') && !str_contains($cap, 'بهترین'));
    $kb = json_decode((string) ($fields['reply_markup'] ?? ''), true)['inline_keyboard'] ?? [];
    $texts = [];
    $byText = [];
    foreach ($kb as $row) { foreach ($row as $b) { $texts[] = $b['text']; $byText[$b['text']] = $b; } }
    check('welcome keyboard buttons', $texts === ['📅 رزرو نوبت', '🗓 نوبت‌های من', '🎁 بسته‌های جلسات', '📞 تماس با پذیرش', '🌐 سایت']);
    check('site button url', ($byText['🌐 سایت']['url'] ?? '') === 'https://peyvandamn.ir/');
    check('book button → in-bot flow', ($byText['📅 رزرو نوبت']['callback_data'] ?? '') === 'm:book');
    check('menu keyboard after welcome', isset($api->last()['markup']['keyboard']));
    check('file_id cached', ($GLOBALS['opts'][Pam_Bot_Profile::OPTION_PHOTO_CACHE]['file_id'] ?? '') === 'FILE-BIG');
    check('no pending line for unlinked', !str_contains(all_text($api), 'نوبت در انتظار پرداخت'));

    $bot->handle_update(msg('/start'));
    $photoCall = array_values(array_filter($api->calls, fn ($c) => $c[0] === 'sendPhoto'));
    check('second /start reuses file_id', count($api->multipart) === 1 && ($photoCall[0][1]['photo'] ?? '') === 'FILE-BIG' && isset($photoCall[0][1]['reply_markup']['inline_keyboard']));

    $api2 = new Fake_Api();
    $api2->photo_fail = true;
    delete_option(Pam_Bot_Profile::OPTION_PHOTO_CACHE);
    (new Pam_Bot($api2))->handle_update(msg('/start'));
    $first = $api2->sent[0] ?? [];
    check('photo failure → text welcome with buttons', str_contains($first['text'] ?? '', 'زیر نظر مهناز خوینی') && isset($first['markup']['inline_keyboard']));

    // ── فرمان‌ها و دکمه‌ها ─────────────────────────────────────────────
    $api = new Fake_Api();
    $bot = new Pam_Bot($api);
    $bot->handle_update(msg('/contact'));
    check('/contact phone + address + hours', str_contains($api->last()['text'], '۰۲۱-۴۴۶۰۰۹۸۰') && str_contains($api->last()['text'], 'پونک') && str_contains($api->last()['text'], 'شنبه تا چهارشنبه'));
    check('/contact has message-reception button', ($api->last()['markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'm:msg');
    $bot->handle_update(msg('/packages'));
    check('/packages offers + checkout link', str_contains($api->last()['text'], 'بسته ۵ جلسه‌ای (۱ جلسه هدیه)') && ($api->last()['markup']['inline_keyboard'][0][0]['url'] ?? '') === 'https://peyvandamn.ir/checkout/');
    $bot->handle_update(msg('/help'));
    check('/help lists commands', str_contains($api->last()['text'], '/book') && str_contains($api->last()['text'], '/mybookings'));
    $bot->handle_update(msg('/book'));
    check('/book unlinked → phone', Pam_Store::$sessions['900']['step'] === 'await_phone');
    $bot->handle_update(msg('/menu'));
    $bot->handle_update(msg('/mybookings@peyvandamn_bot'));
    check('/mybookings@bot unlinked → phone (track)', Pam_Store::$sessions['900']['step'] === 'await_phone' && Pam_Store::$sessions['900']['data']['after'] === 'track');
    $bot->handle_update(msg('/menu'));
    $bot->handle_update(cb('m:contact'));
    check('m:contact callback works unlinked', str_contains($api->last()['text'], '۰۲۱-۴۴۶۰۰۹۸۰'));
    $bot->handle_update(cb('m:pkg'));
    check('m:pkg callback', str_contains($api->last()['text'], 'بسته‌های جلسات'));
    $bot->handle_update(cb('m:book'));
    check('m:book unlinked → phone', Pam_Store::$sessions['900']['step'] === 'await_phone');
    $bot->handle_update(msg('/menu'));
    $bot->handle_update(cb('m:my'));
    check('m:my unlinked → phone', Pam_Store::$sessions['900']['data']['after'] === 'track');
    $bot->handle_update(msg('/menu'));
    $bot->handle_update(cb('m:receipt'));
    check('m:receipt unlinked → phone', Pam_Store::$sessions['900']['data']['after'] === 'receipt');

    // ── مراجع متصل با نوبت منتظر پرداخت ─────────────────────────────
    Pam_Store::link('bale', '901', '901', 42, '09120000000');
    \ZoojDarman\ClientPortal\Plugin::instance()->b->bookings[16] = (object) ['id' => 16, 'user_id' => 42, 'status' => 'در انتظار تایید واریز', 'receipt_path' => '', 'booking_date' => '2026-12-29', 'booking_time' => '14:00:00', 'price' => '2500000', 'service_name' => 'زوج‌درمانی حضوری'];
    $api = new Fake_Api();
    $bot = new Pam_Bot($api);
    $bot->handle_update(msg('/start', 901));
    $idxWelcome = null; $idxPending = null;
    foreach ($api->sent as $i => $s) {
        if ($idxPending === null && str_starts_with($s['text'], 'نوبت در انتظار پرداخت شما:')) { $idxPending = $i; }
    }
    check('pending booking shown after welcome', $idxPending !== null && count($api->multipart) + count(array_filter($api->calls, fn ($c) => $c[0] === 'sendPhoto')) === 1 && $idxPending === count($api->sent) - 1);
    $pt = $api->sent[$idxPending]['text'] ?? '';
    check('pending details', str_contains($pt, 'زوج‌درمانی حضوری') && str_contains($pt, '۲٬۵۰۰٬۰۰۰ تومان') && str_contains($pt, '۱۴:۰۰') && str_contains($pt, '۱۶'));
    check('pending has receipt button', in_array('m:receipt', array_column(array_merge(...$api->sent[$idxPending]['markup']['inline_keyboard']), 'callback_data'), true));
    $bot->handle_update(msg('/packages', 901));
    check('/packages shows own active package', str_contains($api->last()['text'], 'باقی‌مانده: ۴ جلسه'));
    $bot->handle_update(msg('❌ انصراف', 901));
    check('cancel stays text-only, no pending', str_contains($api->last()['text'], 'لغو شد'));

    // ── رسید پرداخت موفق ───────────────────────────────────────────
    $t = Pam_Wallet::receipt_text(['kind' => 'booking', 'ref_id' => 16], ['label' => 'زوج‌درمانی حضوری', 'booking_date' => '2026-12-29', 'booking_time' => '14:00:00'], 25000000, 'BW-TRK-1', new Fake_Api());
    check('receipt: amount', str_contains($t, 'مبلغ: ۲٬۵۰۰٬۰۰۰ تومان'));
    check('receipt: booking', str_contains($t, 'نوبت: زوج‌درمانی حضوری') && str_contains($t, 'شماره نوبت: ۱۶'));
    check('receipt: tracking + waiting reception', str_contains($t, 'شماره پیگیری: BW-TRK-1') && str_contains($t, 'منتظر تأیید پذیرش'));
    $t = Pam_Wallet::receipt_text(['kind' => 'package', 'ref_id' => 5], ['description' => 'بسته 5 جلسه‌ای زوج‌درمانی (شماره 5)'], 72000000, 'BW-X', null);
    check('receipt: package', str_contains($t, 'بسته: بسته 5 جلسه‌ای') && str_contains($t, '۷٬۲۰۰٬۰۰۰ تومان') && str_contains($t, 'منتظر تأیید پذیرش'));

    @unlink($tmp);
    echo "\nbale-bot-profile-tests: $pass passed, $fail failed\n";
    exit($fail > 0 ? 1 : 0);
}
