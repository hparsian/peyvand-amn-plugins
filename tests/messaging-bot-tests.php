<?php
/**
 * آزمون جریان گفتگوی ربات بله (client-portal/includes/messaging) بدون وردپرس:
 * API بله، ذخیره‌ساز و هسته‌ی پنل مراجعان با بدل‌های حافظه‌ای جایگزین می‌شوند.
 * اجرا: php tests/messaging-bot-tests.php
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);

    $GLOBALS['opts']  = ['pam_bale_enabled' => 1, 'pam_bale_token' => '1:x'];
    $GLOBALS['trans'] = [];
    $GLOBALS['umeta'] = [];

    function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
    function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
    function get_transient($k) { return $GLOBALS['trans'][$k] ?? false; }
    function set_transient($k, $v, $t = 0) { $GLOBALS['trans'][$k] = $v; return true; }
    function get_user_meta($u, $k, $s = false) { return $GLOBALS['umeta'][$u][$k] ?? ''; }
    function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
    function sanitize_key($s) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $s)); }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }
    function do_action(...$a) { $GLOBALS['actions'][] = $a; }

    // ذخیره‌ساز حافظه‌ای به‌جای Pam_Store واقعی (که به $wpdb نیاز دارد)
    final class Pam_Store
    {
        public static array $sessions = [];
        public static array $links = [];
        public static function get_session(string $c, string $chat): array { return self::$sessions[$chat] ?? ['step' => '', 'data' => []]; }
        public static function save_session(string $c, string $chat, string $step, array $data): void { self::$sessions[$chat] = ['step' => $step, 'data' => $data]; }
        public static function linked_user(string $c, string $ext): int { return self::$links[$ext]['user_id'] ?? 0; }
        public static function link(string $c, string $ext, string $chat, int $u, string $m): void { self::$links[$ext] = ['user_id' => $u, 'chat' => $chat]; }
        public static function unlink(string $c, string $ext): void { unset(self::$links[$ext]); }
        public static function chats_for_user(string $c, int $u): array { $o = []; foreach (self::$links as $l) { if ($l['user_id'] === $u) { $o[] = $l['chat']; } } return $o; }
    }

    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-bale-api.php';

    final class Fake_Api extends Pam_Bale_Api
    {
        public array $sent = [];
        public string $file = '';
        public function call(string $method, array $params = []): ?array { return []; }
        public function send(string $chat_id, string $text, ?array $markup = null): void { $this->sent[] = ['chat' => $chat_id, 'text' => $text, 'markup' => $markup]; }
        public function answer_callback(string $id, string $t = ''): void {}
        public function download(string $file_id): string { return $this->file; }
        public function last(): array { return end($this->sent) ?: []; }
    }
}

namespace ZoojDarman\ClientPortal {
    final class Jalali
    {
        public static function to_jalali(int $y, int $m, int $d): array { return [1405, 10, 8]; }
        public static function weekday_name(int $w): string { return ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'][$w]; }
        public static function month_name(int $m): string { return 'دی'; }
    }

    final class Fake_Booking
    {
        public array $created = [];
        public array $bookings = [];
        public function get_services(): array
        {
            return [
                ['id' => 'svc1', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person'],
                ['id' => 'svc2', 'name' => 'مشاوره مشترک آنلاین', 'price' => '2000000', 'type' => 'phone'],
            ];
        }
        public function get_booking_grid(int $days = 14, string $type = 'both'): array
        {
            return ['slot_times' => ['11:00', '12:00'], 'days' => [
                ['date' => '2026-12-29', 'weekday' => 'سه‌شنبه', 'jalali_day' => 8, 'jalali_month' => 'دی', 'closed' => false, 'slots' => ['11:00' => 'taken', '12:00' => 'open']],
                ['date' => '2026-12-30', 'weekday' => 'چهارشنبه', 'jalali_day' => 9, 'jalali_month' => 'دی', 'closed' => true, 'slots' => ['11:00' => 'closed', '12:00' => 'closed']],
            ]];
        }
        public function create_booking_internal(int $user_id, array $data): array
        {
            $this->created[] = [$user_id, $data];
            $id = 77;
            $this->bookings[$id] = (object) ['id' => $id, 'user_id' => $user_id, 'status' => 'در انتظار تایید واریز', 'receipt_path' => '', 'booking_date' => $data['booking_date'], 'booking_time' => $data['booking_time'] . ':00', 'price' => '1800000', 'service_name' => 'مشاوره فردی حضوری'];

            return ['success' => true, 'data' => ['manual_payment' => true, 'booking_id' => $id, 'cards' => [
                ['bank_name' => 'ملی', 'card_number' => '6037991798255760', 'holder_name' => 'مهناز خوینی'],
                ['bank_name' => 'رسالت', 'card_number' => '5041721222434780', 'holder_name' => 'مهناز خوینی'],
            ]]];
        }
        public function get_booking(int $id): ?object { return $this->bookings[$id] ?? null; }
        public function get_pending_manual_payment_booking(int $u): ?object { foreach ($this->bookings as $b) { if ($b->user_id === $u && $b->status === 'در انتظار تایید واریز') { return $b; } } return null; }
        public function get_bookings_for_user(int $u): array { return array_values(array_filter($this->bookings, fn ($b) => $b->user_id === $u)); }
    }

    final class Fake_Gateway
    {
        public array $otp = [];
        public array $receipts = [];
        public array $sources = [];
        public array $messages = [];
        public function send_otp(string $m, string $k): array { if (!preg_match('/^(\+98|0)?9\d{9}$/', preg_replace('/\D/', '', $m) ? $m : '')) { return ['success' => false, 'message' => 'invalid']; } $m = '0' . substr(preg_replace('/\D/', '', $m), -10); $this->otp[$m] = '12345'; return ['success' => true, 'message' => 'ok', 'mobile' => $m]; }
        public function verify_otp(string $m, string $c): array { return ($this->otp[$m] ?? '') === $c ? ['success' => true, 'message' => 'ok', 'user_id' => 42] : ['success' => false, 'message' => 'کد واردشده درست نیست.']; }
        public function store_booking_receipt(int $u, int $b, string $bytes, string $ch): array { $this->receipts[] = [$u, $b, strlen($bytes)]; Plugin::instance()->booking()->bookings[$b]->receipt_path = 'x.jpg'; return ['success' => true, 'message' => 'ok']; }
        public function mark_booking_source(int $b, string $s): void { $this->sources[$b] = $s; }
        public function send_message_to_reception(int $u, string $t, string $c): bool { if (mb_strlen($t) < 3) { return false; } $this->messages[] = [$u, $t]; return true; }
    }

    final class Plugin
    {
        private static ?Plugin $i = null;
        public Fake_Booking $b;
        public Fake_Gateway $g;
        public static function instance(): Plugin { return self::$i ??= new self(); }
        private function __construct() { $this->b = new Fake_Booking(); $this->g = new Fake_Gateway(); }
        public function booking(): Fake_Booking { return $this->b; }
        public function channel_gateway(): Fake_Gateway { return $this->g; }
    }
}

namespace {
    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-bot.php';

    $pass = 0;
    $fail = 0;
    function check(string $name, bool $ok): void
    {
        global $pass, $fail;
        if ($ok) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
    }
    function msg(string $text, array $extra = []): array { static $u = 0; return ['update_id' => ++$u, 'message' => ['chat' => ['id' => 500, 'type' => 'private'], 'from' => ['id' => 900], 'text' => $text] + $extra]; }
    function cb(string $data): array { static $u = 1000; return ['update_id' => ++$u, 'callback_query' => ['id' => 'c' . $u, 'data' => $data, 'from' => ['id' => 900], 'message' => ['chat' => ['id' => 500]]]]; }

    $api = new Fake_Api();
    $bot = new Pam_Bot($api);
    $zdp = \ZoojDarman\ClientPortal\Plugin::instance();

    $bot->handle_update(msg('/start camp_instagram'));
    $welcome = $api->sent[count($api->sent) - 2];
    check('welcome sent with menu', str_contains($welcome['text'], 'پیوند امن') && isset($welcome['markup']['inline_keyboard']) && isset($api->last()['markup']['keyboard']));
    check('start param kept', (Pam_Store::$sessions['500']['data']['start_param'] ?? '') === 'camp_instagram');

    $bot->handle_update(msg('💳 تعرفه‌ها'));
    check('prices list both services', str_contains($api->last()['text'], '۱٬۸۰۰٬۰۰۰ تومان') && str_contains($api->last()['text'], 'مشاوره مشترک آنلاین'));

    $bot->handle_update(msg('📅 رزرو نوبت'));
    check('booking asks phone when unlinked', Pam_Store::$sessions['500']['step'] === 'await_phone' && !empty($api->last()['markup']['keyboard'][0][0]['request_contact']));

    $bot->handle_update(msg('', ['contact' => ['phone_number' => '989121234567', 'user_id' => 111]]));
    check('foreign contact rejected', str_contains($api->last()['text'], 'شماره‌ی خودتان'));

    // ۱.۲۳.۰: contact با user_id برابر فرستنده بدون پیامک وصل می‌شود (tests/anti-abuse-tests.php)؛
    // contact بی‌user_id همچنان مسیر کد پیامکی را می‌رود.
    $bot->handle_update(msg('', ['contact' => ['phone_number' => '+989121234567']]));
    check('contact without user_id → otp step', Pam_Store::$sessions['500']['step'] === 'await_otp');

    $bot->handle_update(msg('99999'));
    check('wrong otp rejected', str_contains($api->last()['text'], 'درست نیست') && Pam_Store::linked_user('bale', '900') === 0);

    $bot->handle_update(msg('12345'));
    check('otp links chat', Pam_Store::linked_user('bale', '900') === 42);
    check('after link → service picker', Pam_Store::$sessions['500']['step'] === 'pick_service' && str_contains($api->last()['text'], 'مرحله ۱'));
    check('start param survives linking', (Pam_Store::$sessions['500']['data']['start_param'] ?? '') === 'camp_instagram');

    $bot->handle_update(cb('s:nope'));
    check('unknown service re-asks', str_contains($api->sent[count($api->sent) - 2]['text'], 'فعال نیست'));

    $bot->handle_update(cb('s:svc1'));
    $kb = $api->last()['markup']['inline_keyboard'] ?? [];
    check('day picker shows only open days', ($kb[0][0]['callback_data'] ?? '') === 'd:2026-12-29' && count($kb) === 2);

    $bot->handle_update(cb('d:2026-12-29'));
    $kb = $api->last()['markup']['inline_keyboard'] ?? [];
    check('time picker shows only open slots', ($kb[0][0]['callback_data'] ?? '') === 't:12:00' && count($kb[0]) === 1);

    $bot->handle_update(cb('t:12:00'));
    check('asks name when missing', Pam_Store::$sessions['500']['step'] === 'await_name');

    $bot->handle_update(msg('آسل رضایی'));
    check('summary shown', Pam_Store::$sessions['500']['step'] === 'confirm' && str_contains($api->last()['text'], 'خلاصه') && str_contains($api->last()['text'], 'تأیید نهایی پذیرش'));

    $bot->handle_update(cb('ok:1'));
    check('booking created via core', ($zdp->b->created[0][1]['service_id'] ?? '') === 'svc1' && $zdp->b->created[0][0] === 42 && $zdp->b->created[0][1]['booking_time'] === '12:00');
    check('booking source = bale', ($zdp->g->sources[77] ?? '') === 'bale');
    check('cards shown with owner', str_contains($api->last()['text'], '6037-9917-9825-5760') && str_contains($api->last()['text'], 'به نام مهناز خوینی'));
    check('awaiting receipt', Pam_Store::$sessions['500']['step'] === 'await_receipt' && Pam_Store::$sessions['500']['data']['receipt_booking'] === 77);
    check('campaign passed to action', ($GLOBALS['actions'][0][3] ?? '') === 'camp_instagram');

    $api->file = '';
    $bot->handle_update(msg('', ['photo' => [['file_id' => 'small'], ['file_id' => 'big']]]));
    check('failed download handled', str_contains($api->last()['text'], 'دریافت فایل ممکن نشد'));

    $api->file = str_repeat('x', 100);
    $bot->handle_update(msg('', ['photo' => [['file_id' => 'small'], ['file_id' => 'big']]]));
    check('receipt stored for booking', ($zdp->g->receipts[0] ?? []) === [42, 77, 100]);
    check('receipt ack', str_contains($api->last()['text'], 'رسید دریافت شد'));

    $bot->handle_update(msg('🔎 پیگیری نوبت'));
    check('tracking shows review state', str_contains($api->last()['text'], 'در انتظار بررسی پذیرش'));

    $bot->handle_update(msg('☎️ پیام به پذیرش'));
    $bot->handle_update(msg('سلام، امکان تغییر ساعت هست؟'));
    check('reception message saved', ($zdp->g->messages[0][0] ?? 0) === 42);

    $bot->handle_update(['update_id' => 5, 'message' => ['chat' => ['id' => -1, 'type' => 'group'], 'from' => ['id' => 1], 'text' => '/start']]);
    check('group chats ignored', $api->last()['chat'] !== '-1');

    $zdp->b->bookings[77]->status = 'تایید شده';
    $before = count($api->sent);
    // اعلان تغییر وضعیت از new self() استفاده می‌کند؛ اینجا فقط اجرا بدون خطا و پیدا کردن چت بررسی می‌شود.
    check('status notify finds chat', Pam_Store::chats_for_user('bale', 42) === ['500']);

    $bot->handle_update(msg('/unlink'));
    check('unlink works', Pam_Store::linked_user('bale', '900') === 0);
    // ۱.۱۷.۰: اعلان آزاد (رد رسید / دریافت پرداخت) فقط به گفتگوهای متصل.
    check('notify_user: no linked chat → nothing sent', Pam_Bot::notify_user(42, 'x') === 0 && Pam_Bot::notify_user(0, 'x') === 0);

    echo "\n$pass passed, $fail failed\n";
    exit($fail > 0 ? 1 : 0);
}
