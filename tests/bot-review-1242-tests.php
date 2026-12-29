<?php
/**
 * آزمون رفع یافته‌های بازبینی ربات (client-portal 1.24.2)، بله و تلگرام:
 * M1 کیف پول بعد از رسید  M2 اعتبار بسته در رزرو ربات  L1 دکمه‌ی تأیید کهنه
 * L2 /cancel و ورودی غیرمتنی  L3 پیام‌های بلندتر از ۴۰۹۶  L4 خوش‌آمد بدون GD JPEG
 * L5 یادآوری پشت‌سرهم برای نوبت دیر تأییدشده.
 * هسته‌ی واقعی (Booking، Booking_State، Booking_Receipts، Packages، Survey، Messages) روی SQLite؛
 * فقط API پیام‌رسان، ذخیره‌ی گفتگو/اتصال و درگاه کانال بدل حافظه‌ای‌اند.
 * اجرا: php tests/bot-review-1242-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
    $GLOBALS['__usercaps'] = [];
    $GLOBALS['__uploads']  = sys_get_temp_dir() . '/pam-1242-' . bin2hex(random_bytes(4));
    @mkdir($GLOBALS['__uploads'], 0777, true);

    function user_can($u, $cap) { return !empty($GLOBALS['__usercaps'][(int) $u][$cap]); }
    function wp_set_current_user($u) { $GLOBALS['__uid'] = (int) $u; return (object) ['ID' => (int) $u]; }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }
    function wp_upload_dir() { return ['basedir' => $GLOBALS['__uploads'], 'baseurl' => 'https://peyvandamn.ir/wp-content/uploads']; }
    function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
    function trailingslashit($s) { return rtrim((string) $s, '/\\') . '/'; }
    function wp_salt($s = 'auth') { return 'salt'; }
    function get_theme_mod($k, $d = false) { return $d; }
    function get_attached_file($id) { return ''; }

    final class Pam_Store
    {
        public static array $sessions = [];
        public static array $links = [];
        public static function get_session(string $c, string $chat): array { return self::$sessions[$chat] ?? ['step' => '', 'data' => []]; }
        public static function save_session(string $c, string $chat, string $step, array $data): void { self::$sessions[$chat] = ['step' => $step, 'data' => $data]; }
        public static function linked_user(string $c, string $ext): int { return (self::$links[$ext]['ch'] ?? $c) === $c ? (self::$links[$ext]['user_id'] ?? 0) : 0; }
        public static function link(string $c, string $ext, string $chat, int $u, string $m): void { self::$links[$ext] = ['user_id' => $u, 'chat' => $chat, 'ch' => $c]; }
        public static function unlink(string $c, string $ext): void { unset(self::$links[$ext]); }
        public static function chats_for_user(string $c, int $u): array { $o = []; foreach (self::$links as $l) { if ($l['user_id'] === $u && $l['ch'] === $c) { $o[] = $l['chat']; } } return $o; }
    }

    $M = ZDP_PLUGIN_DIR . 'includes/messaging/';
    require $M . 'class-pam-bale-api.php';
    require $M . 'class-pam-telegram-api.php';
    require $M . 'class-pam-wallet-store.php';
    require $M . 'class-pam-wallet.php';
    require $M . 'class-pam-bot.php';
    require $M . 'class-pam-bot-profile.php';
    require $M . 'class-pam-staff.php';
    require $M . 'class-pam-reminders.php';

    trait Records
    {
        public array $sent = [];
        public array $calls = [];
        public array $photos = [];
        public string $file = '';
        public function call(string $method, array $params = []): ?array { $this->calls[] = [$method, $params]; return ['message_id' => 1]; }
        public function send(string $chat_id, string $text, ?array $markup = null): void { $this->sent[] = ['chat' => (string) $chat_id, 'text' => $text, 'markup' => $markup]; }
        public function send_photo(string $chat_id, string $bytes, string $caption = '', ?array $markup = null, string $mime = 'image/jpeg'): bool { $this->photos[] = ['chat' => (string) $chat_id, 'caption' => $caption, 'markup' => $markup]; return true; }
        public function answer_callback(string $id, string $t = ''): void {}
        public function download(string $file_id): string { return $this->file; }
        public function to(string $chat): array { return array_values(array_filter($this->sent, fn ($m) => $m['chat'] === $chat)); }
        public function last_to(string $chat): array { $a = $this->to($chat); return $a ? $a[count($a) - 1] : ['text' => '', 'markup' => null]; }
        public function methods(string $m): array { return array_values(array_filter($this->calls, fn ($c) => $c[0] === $m)); }
    }
    final class Fake_Api extends Pam_Bale_Api { use Records; }
    final class Fake_Tg extends Pam_Telegram_Api { use Records; }

    /** فقط call بدل است؛ send واقعیِ Pam_Bale_Api (تقسیم پیام بلند) اجرا می‌شود. */
    final class Raw_Api extends Pam_Bale_Api
    {
        public array $calls = [];
        public function call(string $method, array $params = []): ?array { $this->calls[] = [$method, $params]; return []; }
    }

    /** هر تماس عکس خطای مرگبار شبیه «imagejpeg() undefined» می‌دهد (GD بدون JPEG). */
    final class Throwing_Api extends Pam_Bale_Api
    {
        use Records;
        public function call_detailed(string $method, array $params = []): array { throw new \Error('Call to undefined function imagejpeg()'); }
        public function call_multipart(string $method, array $fields, array $files): array { throw new \Error('Call to undefined function imagejpeg()'); }
    }
}

namespace ZoojDarman\ClientPortal {
    final class Fake_Gateway
    {
        public int $otp_checks = 0;
        public function store_booking_receipt(int $u, int $b, string $bytes, string $ch): array
        {
            $booking = Plugin::instance()->booking()->get_booking($b);
            if (!$booking || (int) $booking->user_id !== $u || !Payment_Hold::accepts_receipt($booking)) {
                return ['success' => false, 'message' => 'این نوبت منتظر رسید واریز نیست.'];
            }
            $sub = Receipt_Access::DIR . '/' . gmdate('Y/m');
            wp_mkdir_p(wp_upload_dir()['basedir'] . '/' . $sub);
            $rel = $sub . '/receipt-' . $b . '-' . bin2hex(random_bytes(4)) . '.jpg';
            file_put_contents(wp_upload_dir()['basedir'] . '/' . $rel, $bytes);
            $out = Plugin::instance()->booking()->save_receipt($b, $rel, $ch);
            return ['success' => true, 'message' => 'ok', 'outcome' => $out];
        }
        public function mark_booking_source(int $b, string $s): void { global $wpdb; $wpdb->update(Installer::table('bookings'), ['booking_source' => $s], ['id' => $b]); }
        public function send_message_to_reception(int $u, string $t, string $c): bool
        {
            global $wpdb;
            $wpdb->insert(Installer::table('messages'), ['user_id' => $u, 'message_text' => '[' . $c . '] ' . $t, 'status' => 'خوانده نشده', 'created_at' => now_utc()]);
            return true;
        }
        public function send_otp(string $m, string $k): array { return ['success' => true, 'mobile' => '09120000099']; }
        public function verify_otp(string $m, string $code): array { $this->otp_checks++; return ['success' => false, 'message' => 'کد نادرست است.']; }
    }

    final class Plugin
    {
        private static ?Plugin $i = null;
        public Booking $b;
        public Packages $p;
        public Survey $s;
        public Messages $m;
        public Fake_Gateway $g;
        public static function instance(): Plugin { return self::$i ??= new self(); }
        private function __construct()
        {
            $sec     = new Security();
            $this->b = new Booking($sec, new Leads());
            $this->p = new Packages($sec, $this->b);
            $this->s = new Survey($sec);
            $this->m = new Messages($sec);
            $this->g = new Fake_Gateway();
        }
        public function booking(): Booking { return $this->b; }
        public function packages(): Packages { return $this->p; }
        public function survey(): Survey { return $this->s; }
        public function messages(): Messages { return $this->m; }
        public function channel_gateway(): Fake_Gateway { return $this->g; }
    }
}

namespace {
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
    $wpdb->pdo->exec("CREATE TABLE wp_pam_wallet_payments (id INTEGER PRIMARY KEY AUTOINCREMENT, kind varchar(20) NOT NULL DEFAULT '', ref_id bigint NOT NULL DEFAULT 0, user_id bigint NOT NULL DEFAULT 0, pay_token varchar(40) NULL, amount_rial bigint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'pending', test_mode int NOT NULL DEFAULT 0, chat_id varchar(64) NULL, payer_id varchar(64) NULL, charge_id varchar(100) NULL UNIQUE, provider_charge_id varchar(100) NULL, paid_amount bigint NULL, note varchar(255) NULL, created_at datetime NULL, updated_at datetime NULL, paid_at datetime NULL)");

    $main = file_get_contents(ZDP_PLUGIN_DIR . 'pivand-amn-client-portal.php');
    check('version ≥ 1.24.2 (header = ZDP_VERSION)', preg_match("/define\\('ZDP_VERSION', '([0-9.]+)'\\)/", $main, $zv) === 1 && version_compare($zv[1], '1.24.2', '>=') && str_contains($main, 'Version: ' . $zv[1]));
    check('no DB schema change (ZDP_DB_VERSION still 1.0.11)', str_contains($main, "define('ZDP_DB_VERSION', '1.0.11')"));

    update_option('pam_bale_enabled', 1);
    update_option('pam_bale_token', '1:x');
    update_option('zdp_payment_method', 'manual');
    update_option('admin_email', 'admin@example.test');
    update_option('zdp_services_list', [
        ['id' => 'svc_in', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person'],
        ['id' => 'svc_on', 'name' => 'مشاوره آنلاین', 'price' => '2000000', 'type' => 'online'],
    ]);
    update_option('zdp_manual_payment_cards', [['id' => 'c1', 'bank_name' => 'ملی', 'card_number' => '6037991798255760', 'holder_name' => 'مهناز خوینی']]);
    update_option('zdp_max_unpaid_bookings_per_client', 1);
    $SVC = 'svc_in';
    update_user_meta(42, 'zdp_full_name', 'سارا احمدی');
    update_user_meta(43, 'zdp_full_name', 'علی رضایی');
    update_user_meta(44, 'zdp_full_name', 'نگار تلگرامی');

    $zdp = Plugin::instance();
    $bk  = $zdp->booking();
    S::boot($bk);

    $api = new Fake_Api();
    $tg  = new Fake_Tg();
    Pam_Bot::set_api($api);
    Pam_Bot::set_channel_api('telegram', $tg);
    Pam_Staff::set_api($api);
    $bot   = new Pam_Bot($api);
    $tgbot = new Pam_Bot($tg, null, 'telegram');

    $clear_rl = function () {
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_') && !str_starts_with((string) $k, '_t_pam_rl_'), ARRAY_FILTER_USE_KEY);
    };
    $u   = 0;
    $msg = function (string $from, string $text, array $extra = [], ?Pam_Bot $b = null) use ($bot, $clear_rl, &$u) {
        $clear_rl();
        ($b ?? $bot)->handle_update(['update_id' => ++$u, 'message' => ['chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from], 'text' => $text] + $extra]);
    };
    $msgx = function (string $from, array $fields) use ($bot, $clear_rl, &$u) { // پیام بدون text (استیکر، فایل)
        $clear_rl();
        $bot->handle_update(['update_id' => ++$u, 'message' => ['chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from]] + $fields]);
    };
    $cb = function (string $from, string $data, ?Pam_Bot $b = null) use ($bot, $clear_rl, &$u) {
        $clear_rl();
        ($b ?? $bot)->handle_update(['update_id' => ++$u, 'callback_query' => ['id' => 'c' . (++$u), 'data' => $data, 'from' => ['id' => $from], 'message' => ['chat' => ['id' => $from]]]]);
    };
    $cbs = function (?array $markup): array {
        $o = [];
        foreach ((array) ($markup['inline_keyboard'] ?? []) as $row) { foreach ($row as $b) { if (isset($b['callback_data'])) { $o[] = (string) $b['callback_data']; } } }
        return $o;
    };
    $step  = fn (string $chat) => (string) (Pam_Store::$sessions[$chat]['step'] ?? '');
    $row   = fn (int $id) => $bk->get_booking($id);
    $count = fn (int $user) => (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_zdp_bookings WHERE user_id = $user");
    $maxid = fn (int $user) => (int) $wpdb->get_var("SELECT MAX(id) FROM wp_zdp_bookings WHERE user_id = $user");
    $jpeg  = hex2bin('FFD8FFE000104A46494600010100000100010000FFC0001108000100010301110002110103110100FFD9');
    $tz    = new DateTimeZone('Asia/Tehran');
    $day   = fn (int $plus) => (new DateTimeImmutable('now', $tz))->modify("+$plus days")->format('Y-m-d');
    $insert = function (array $f) use ($wpdb) {
        $wpdb->insert('wp_zdp_bookings', $f + ['user_id' => 42, 'service_name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'booking_time' => '15:00', 'status' => 'تایید شده', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $id = (int) $wpdb->insert_id;
        S::sync_from_legacy($id, 'test');
        return $id;
    };
    $slots = []; // [date, time] های آزاد بعد از ۲ روز، هر کدام فقط یک‌بار
    foreach ($bk->get_booking_grid(14, 'in_person')['days'] as $d) {
        if ($d['date'] <= $day(2)) { continue; }
        foreach ((array) $d['slots'] as $t => $st) { if ($st === 'open') { $slots[] = [$d['date'], (string) $t]; } }
    }
    check('setup: enough open in-person slots in grid', count($slots) >= 12);
    $next = function () use (&$slots): array { return array_shift($slots); };
    $to_summary = function (string $chat, ?Pam_Bot $b = null) use ($cb, $next, $SVC): array {
        [$d, $t] = $next();
        $cb($chat, 's:' . $SVC, $b);
        $cb($chat, 'd:' . $d, $b);
        $cb($chat, 't:' . $t, $b);
        return [$d, $t];
    };

    Pam_Store::link('bale', '900', '900', 42, '09120000042');
    Pam_Store::link('bale', '901', '901', 43, '09120000043');
    Pam_Store::link('telegram', 'T950', 'T950', 44, '09120000044');
    Pam_Store::link('bale', '905', '905', 45, '09120000045'); // بدون نام

    // ═════ M1 — کیف پول بله بعد از ارسال رسید ═════
    update_option('pam_wallet_enabled', 1);
    update_option('pam_wallet_test_mode', 1);
    $repo   = new Pam_Wallet_Store();
    $wallet = new Pam_Wallet($api, $repo);
    $to_summary('900');
    $cb('900', 'ok:1');
    $A = $maxid(42);
    check('M1 setup: manual booking created, wallet button offered right after', $row($A)->status === 'در انتظار تایید واریز' && in_array('wpay:' . $A, $cbs($api->last_to('900')['markup']), true));
    check('M1 before receipt: booking payable by wallet', $repo->payable_target(Pam_Wallet::KIND_BOOKING, $A) !== null);
    $early = $wallet->ensure_payment(Pam_Wallet::KIND_BOOKING, $A, 42); // صورتحسابی که پیش از رسید ساخته شده
    check('M1 setup: invoice row created before receipt', is_array($early));
    $api->file = $jpeg;
    $msgx('900', ['photo' => [['file_id' => 'r1']]]);
    check('M1 setup: receipt stored on booking', (string) $row($A)->receipt_path !== '' && \ZoojDarman\ClientPortal\Booking_Receipts::pending_for_booking($A) !== null);
    check('M1: booking with receipt is NOT payable (payable_target null)', $repo->payable_target(Pam_Wallet::KIND_BOOKING, $A) === null);
    check('M1: receipt_submitted() true for booking', $repo->receipt_submitted(Pam_Wallet::KIND_BOOKING, $A));
    check('M1: ensure_payment refuses new invoice', $wallet->ensure_payment(Pam_Wallet::KIND_BOOKING, $A, 42) === null && $wallet->link_for(Pam_Wallet::KIND_BOOKING, $A, 42) === '');
    $api->calls = [];
    $wallet->start_for(Pam_Wallet::KIND_BOOKING, $A, 42, '900');
    check('M1: start_for sends no invoice, explains receipt already sent', !$api->methods('sendInvoice') && str_contains($api->last_to('900')['text'], 'رسید کارت‌به‌کارت فرستاده‌اید'));
    $api->calls = [];
    $cb('900', 'wpay:' . $A);
    check('M1: stale «👛 پرداخت با کیف پول بله» button after receipt → refused, no invoice', !$api->methods('sendInvoice') && str_contains($api->last_to('900')['text'], 'پرداخت دوباره لازم نیست'));
    $inv = $wallet->build_invoice($early, (array) [], '900');
    $api->calls = [];
    $okp = $wallet->handle_pre_checkout(['id' => 'pc1', 'currency' => 'IRR', 'total_amount' => (int) $early['amount_rial'], 'invoice_payload' => $inv['payload']]);
    $ans = $api->methods('answerPreCheckoutQuery')[0][1] ?? [];
    check('M1: invoice issued before the receipt is refused at pre_checkout (no double charge)', $okp === false && ($ans['ok'] ?? true) === false);
    $wpdb->update('wp_zdp_bookings', ['receipt_path' => ''], ['id' => $A]);
    check('M1: pending row in zdp_booking_receipts alone also blocks wallet', $repo->payable_target(Pam_Wallet::KIND_BOOKING, $A) === null && Pam_Bot::booking_has_receipt($row($A)));
    $wpdb->pdo->exec("UPDATE wp_zdp_booking_receipts SET status = 'rejected' WHERE booking_id = $A");
    check('M1: after receipt rejected (no receipt left) wallet is offered again', $repo->payable_target(Pam_Wallet::KIND_BOOKING, $A) !== null && !Pam_Bot::booking_has_receipt($row($A)));
    $wpdb->pdo->exec("UPDATE wp_zdp_booking_receipts SET status = 'pending' WHERE booking_id = $A");
    $wpdb->update('wp_zdp_bookings', ['receipt_path' => 'zdp-receipts/x.jpg'], ['id' => $A]);
    $api->sent = [];
    $msg('900', '/start');
    check('M1: /start does not show «در انتظار پرداخت» + wallet for booking with receipt', !array_filter($api->to('900'), fn ($m) => in_array('wpay:' . $A, $cbs($m['markup']), true)));
    // سقف پرداخت‌نشده با نوبتی که رسید دارد: دکمه‌ی کیف پول نیست، «ارسال رسید دیگر» هست.
    $H = $insert(['booking_date' => $day(7), 'booking_time' => '10:00', 'status' => 'در انتظار تایید واریز', 'user_id' => 46, 'receipt_path' => 'zdp-receipts/y.jpg', 'hold_expires_at' => gmdate('Y-m-d H:i:s', time() + 1200)]);
    $H2 = $insert(['booking_date' => $day(7), 'booking_time' => '11:00', 'status' => 'در انتظار تایید واریز', 'user_id' => 47, 'hold_expires_at' => gmdate('Y-m-d H:i:s', time() + 1200)]);
    Pam_Store::link('bale', '906', '906', 46, '09120000046');
    Pam_Store::link('bale', '907', '907', 47, '09120000047');
    $cap_markup = function (string $chat, int $user) use ($bot, $api) {
        $m = new ReflectionMethod(Pam_Bot::class, 'send_cap_refusal');
        $m->setAccessible(true);
        $m->invoke($bot, $chat, $user, 'سقف');
        return $api->last_to($chat)['markup'];
    };
    $cm = $cbs($cap_markup('906', 46));
    check('M1: cap refusal for booking WITH receipt → no wallet button, «ارسال رسید دیگر» kept', !in_array('wpay:' . $H, $cm, true) && in_array('m:receipt', $cm, true));
    check('M1: cap refusal for booking WITHOUT receipt still offers wallet', in_array('wpay:' . $H2, $cbs($cap_markup('907', 47)), true));
    // بسته
    $wpdb->insert('wp_zdp_packages', ['user_id' => 43, 'service_id' => $SVC, 'service_name' => 'مشاوره فردی حضوری', 'sessions_total' => 10, 'unit_price' => 1800000, 'amount' => 15000000, 'status' => 'pending_receipt', 'payment_method' => 'manual', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $PK = (int) $wpdb->insert_id;
    check('M1 pkg: pending package without receipt payable', $repo->payable_target(Pam_Wallet::KIND_PACKAGE, $PK) !== null);
    $wpdb->update('wp_zdp_packages', ['receipt_path' => 'zdp-receipts/packages/p.jpg'], ['id' => $PK]);
    check('M1 pkg: package with receipt_path NOT payable, no invoice', $repo->payable_target(Pam_Wallet::KIND_PACKAGE, $PK) === null && $wallet->ensure_payment(Pam_Wallet::KIND_PACKAGE, $PK, 43) === null);
    $wallet->start_for(Pam_Wallet::KIND_PACKAGE, $PK, 43, '901');
    check('M1 pkg: start_for explains receipt already sent', str_contains($api->last_to('901')['text'], 'رسید کارت‌به‌کارت فرستاده‌اید'));
    $wpdb->pdo->exec("DELETE FROM wp_zdp_packages WHERE id = $PK");
    delete_option('pam_wallet_enabled');
    $wpdb->pdo->exec("UPDATE wp_zdp_bookings SET status = 'لغو شده' WHERE id IN ($A, $H, $H2)");
    S::sync_from_legacy($A, 'test');

    // ═════ M2 — اعتبار بسته در رزرو ربات ═════
    $wpdb->insert('wp_zdp_packages', ['user_id' => 42, 'service_id' => $SVC, 'service_name' => 'مشاوره فردی حضوری', 'sessions_total' => 3, 'unit_price' => 1800000, 'amount' => 5000000, 'status' => 'active', 'payment_method' => 'manual', 'created_at' => gmdate('Y-m-d H:i:s'), 'activated_at' => gmdate('Y-m-d H:i:s')]);
    $P42 = (int) $wpdb->insert_id;
    // اول یک نوبت پرداخت‌نشده تا سقف پر شود.
    $to_summary('900');
    $sum = $api->last_to('900');
    check('M2: summary shows remaining package credit', str_contains($sum['text'], 'اعتبار بسته‌ی شما: ۳ جلسه باقی‌مانده'));
    check('M2: summary offers «پرداخت با اعتبار بسته» (ok:c) and normal payment (ok:1)', $cbs($sum['markup']) === ['ok:c', 'ok:1', 'back', 'x'] && str_contains(json_encode($sum['markup'], JSON_UNESCAPED_UNICODE), 'پرداخت با اعتبار بسته'));
    $cb('900', 'ok:1');
    $U1 = $maxid(42);
    check('M2: client may still choose normal payment (manual, hold, no credit used)', $row($U1)->status === 'در انتظار تایید واریز' && $row($U1)->hold_expires_at !== null
        && (int) $wpdb->get_var("SELECT sessions_used FROM wp_zdp_packages WHERE id = $P42") === 0);
    [$cd, $ct] = $to_summary('900');
    $api->sent = [];
    $cb('900', 'ok:c');
    $C1 = $maxid(42);
    $c1 = $row($C1);
    check('M2: ok:c books with package credit despite unpaid cap (site use_credit path)', $C1 !== $U1 && $c1->booking_date === $cd && substr((string) $c1->booking_time, 0, 5) === substr($ct, 0, 5));
    check('M2: credit booking: price 0, no hold, confirmed like site flow', (string) $c1->price === '0' && $c1->hold_expires_at === null && $c1->status === 'تایید شده' && $c1->payment_state === S::PAY_PACKAGE_CREDIT);
    check('M2: one session consumed + ledger attached to booking', (int) $wpdb->get_var("SELECT sessions_used FROM wp_zdp_packages WHERE id = $P42") === 1
        && (int) $wpdb->get_var("SELECT booking_id FROM wp_zdp_package_ledger WHERE package_id = $P42 ORDER BY id DESC LIMIT 1") === $C1);
    check('M2: source bale + client told «اعتبار بسته», session reset, no card numbers', $c1->booking_source === 'bale' && str_contains($api->last_to('900')['text'], 'اعتبار بسته') && $step('900') === ''
        && !str_contains($api->last_to('900')['text'], '6037'));
    $to_summary('900');
    $cb('900', 'ok:1');
    check('M2: normal payment still hits unpaid cap (credit path only skips it)', $maxid(42) === $C1 && str_contains($api->last_to('900')['text'], 'نوبت پرداخت‌نشده'));
    $to_summary('901');
    check('M2: client without package sees only the normal confirm button', $cbs($api->last_to('901')['markup']) === ['ok:1', 'back', 'x'] && !str_contains($api->last_to('901')['text'], 'اعتبار بسته'));
    $n43 = $count(43);
    $cb('901', 'ok:c');
    check('M2: forged ok:c without credit → refused by core, nothing booked', $count(43) === $n43 && str_contains(implode("\n", array_column($api->to('901'), 'text')), 'اعتبار بسته‌ی فعالی ندارید'));
    // تلگرام
    $wpdb->insert('wp_zdp_packages', ['user_id' => 44, 'service_id' => $SVC, 'service_name' => 'مشاوره فردی حضوری', 'sessions_total' => 1, 'unit_price' => 1800000, 'amount' => 1800000, 'status' => 'active', 'payment_method' => 'manual', 'created_at' => gmdate('Y-m-d H:i:s'), 'activated_at' => gmdate('Y-m-d H:i:s')]);
    $P44 = (int) $wpdb->insert_id;
    $to_summary('T950', $tgbot);
    check('M2 Telegram: credit offered in summary', in_array('ok:c', $cbs($tg->last_to('T950')['markup']), true) && str_contains($tg->last_to('T950')['text'], '۱ جلسه باقی‌مانده'));
    $cb('T950', 'ok:c', $tgbot);
    $T1 = $maxid(44);
    check('M2 Telegram: booked with credit, source telegram, package used up', $T1 > 0 && $row($T1)->booking_source === 'telegram' && (string) $row($T1)->price === '0'
        && (int) $wpdb->get_var("SELECT sessions_used FROM wp_zdp_packages WHERE id = $P44") === 1);
    $to_summary('T950', $tgbot);
    check('M2 Telegram: used-up package no longer offered', !in_array('ok:c', $cbs($tg->last_to('T950')['markup']), true));
    $cb('T950', 'x', $tgbot);
    check('M2: credit_used branch reachable (no wallet/cards text on Telegram)', !str_contains(implode("\n", array_column($tg->sent, 'text')), 'کیف پول'));

    // ═════ L1 — دکمه‌ی تأیید کهنه ═════
    $wpdb->pdo->exec("UPDATE wp_zdp_bookings SET status = 'لغو شده', hold_expires_at = NULL WHERE user_id IN (42, 43)");
    $to_summary('901');
    $cb('901', 's:' . $SVC); // جریان تازه پیش از تأیید
    check('L1 setup: new flow at pick_day', $step('901') === 'pick_day');
    $n43 = $count(43);
    $cb('901', 'ok:1');
    check('L1: stale ok:1 while not at confirm → «منقضی», nothing booked, menu shown', $count(43) === $n43 && str_contains($api->last_to('901')['text'], 'این دکمه منقضی شده است') && isset($api->last_to('901')['markup']['keyboard']));
    $to_summary('901');
    $cb('901', 'ok:1');
    $cb('901', 'ok:1'); // دوبار زدن
    check('L1: double-tap ok → exactly one booking, receipt step kept', $count(43) === $n43 + 1 && $step('901') === 'await_receipt' && (int) (Pam_Store::$sessions['901']['data']['receipt_booking'] ?? 0) === $maxid(43));
    check('L1: second tap told button expired', str_contains($api->last_to('901')['text'], 'منقضی'));
    $wpdb->pdo->exec("UPDATE wp_zdp_bookings SET status = 'لغو شده', hold_expires_at = NULL WHERE user_id = 43");
    // d: پاک‌کردن ساعت قبلی
    [$d1, $t1] = $to_summary('901');
    $cb('901', 'd:' . $d1);
    check('L1: choosing a day again clears earlier time', !isset(Pam_Store::$sessions['901']['data']['time']) && $step('901') === 'pick_time');
    $cb('901', 'x');
    // rk
    $R = $insert(['booking_date' => $day(6), 'booking_time' => '16:00', 'user_id' => 43]);
    $cb('901', 'rs:' . $R);
    $open = $bk->reschedule_open_slots($row($R));
    $rd   = array_keys($open);
    $cb('901', 'rd:' . $rd[0]);
    $cb('901', 'rt:' . $open[$rd[0]][0]);
    check('L1 setup: at rs_confirm', $step('901') === 'rs_confirm');
    $cb('901', 'rd:' . $rd[1]); // برگشت با دکمه‌ی روز قدیمی
    check('L1: going back to a day clears rs_time', $step('901') === 'rs_time' && !isset(Pam_Store::$sessions['901']['data']['rs_time']));
    $cb('901', 'rk:1');
    check('L1: stale rk:1 outside rs_confirm → «منقضی», booking not moved', str_contains($api->last_to('901')['text'], 'منقضی') && $row($R)->booking_date === $day(6) && (int) $row($R)->reschedule_count === 0);
    $cb('901', 'rs:' . $R);
    $cb('901', 'rd:' . $rd[1]);
    $cb('901', 'rt:' . $open[$rd[1]][0]);
    $cb('901', 'rk:1');
    check('L1: rk:1 from the open summary still works', $row($R)->booking_date === $rd[1] && (int) $row($R)->reschedule_count === 1);

    // ═════ L2 — /cancel و ورودی غیرمتنی ═════
    $nmsg = fn () => (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_zdp_messages');
    $msg('901', '☎️ پیام به پذیرش');
    $n = $nmsg();
    $msg('901', '/cancel');
    check('L2: /cancel at await_message → cancelled, not sent to reception', $nmsg() === $n && $step('901') === '' && str_contains($api->last_to('901')['text'], 'لغو شد'));
    $msg('901', '☎️ پیام به پذیرش');
    $msg('901', 'انصراف');
    check('L2: plain «انصراف» cancels too', $nmsg() === $n && $step('901') === '');
    $msg('901', '☎️ پیام به پذیرش');
    $msg('901', '/cancel@peyvandamn_bot');
    check('L2: /cancel@botname cancels', $nmsg() === $n && $step('901') === '');
    $msg('901', '☎️ پیام به پذیرش');
    $msgx('901', ['sticker' => ['file_id' => 's1']]);
    check('L2: sticker at await_message → short text hint, step kept, nothing sent', $nmsg() === $n && $step('901') === 'await_message' && str_contains($api->last_to('901')['text'], 'به‌صورت متن'));
    $msg('901', 'سلام، ساعت کاری جمعه؟');
    check('L2: real text still reaches reception', $nmsg() === $n + 1 && $step('901') === '');
    // نام
    $to_summary('905');
    check('L2 setup: user without name at await_name', $step('905') === 'await_name');
    $msg('905', '/cancel');
    check('L2: /cancel at await_name → not saved as name', $step('905') === '' && (string) get_user_meta(45, 'zdp_full_name') === '');
    // OTP
    Pam_Store::save_session('bale', '960', 'await_otp', ['mobile' => '09120000099', 'after' => 'book']);
    $zdp->g->otp_checks = 0;
    $msgx('960', ['sticker' => ['file_id' => 's']]);
    $msgx('960', ['document' => ['file_id' => 'd', 'mime_type' => 'application/pdf']]);
    check('L2: sticker/PDF at await_otp → hint, no OTP attempt burned', $zdp->g->otp_checks === 0 && $step('960') === 'await_otp' && str_contains($api->last_to('960')['text'], 'کد ۵ رقمی'));
    $msg('960', '/cancel');
    check('L2: /cancel at await_otp → cancelled, no attempt', $zdp->g->otp_checks === 0 && $step('960') === '');
    Pam_Store::save_session('bale', '960', 'await_otp', ['mobile' => '09120000099', 'after' => 'book']);
    $msg('960', '12345');
    check('L2: a typed code is still verified (one attempt)', $zdp->g->otp_checks === 1);
    // نظرسنجی
    Pam_Store::save_session('bale', '901', 'await_survey_comment', ['survey_id' => 999]);
    $msg('901', '/cancel');
    check('L2: /cancel at survey comment → not saved, step cleared', $step('901') === '' && str_contains($api->last_to('901')['text'], 'لغو شد'));
    // رسید غیرعکس
    $msgx('901', ['document' => ['file_id' => 'pdf', 'mime_type' => 'application/pdf', 'file_name' => 'receipt.pdf']]);
    check('L2: PDF receipt → «فقط عکس jpg یا png» hint', str_contains($api->last_to('901')['text'], 'فقط به‌صورت عکس jpg یا png'));
    Pam_Store::save_session('bale', '901', 'await_receipt', ['receipt_booking' => 1]);
    $msgx('901', ['document' => ['file_id' => 'w', 'mime_type' => 'image/webp']]);
    check('L2: webp receipt at await_receipt → hint, step kept', str_contains($api->last_to('901')['text'], 'jpg یا png') && $step('901') === 'await_receipt');
    check('L2: help mentions /cancel', str_contains((function () use ($bot) { $m = new ReflectionMethod(Pam_Bot::class, 'help_text'); $m->setAccessible(true); return $m->invoke($bot); })(), '/cancel'));
    $msg('901', '/cancel');

    // ═════ L3 — پیام بلندتر از ۴۰۹۶ ═════
    $raw = new Raw_Api();
    $long = '';
    for ($i = 1; $i <= 400; $i++) { $long .= "خط شماره $i از پیام بسیار بلند پذیرش\n"; }
    $raw->send('1', $long, ['inline_keyboard' => [[['text' => 'x', 'callback_data' => 'x']]]]);
    $parts = array_column(array_column($raw->calls, 1), 'text');
    check('L3: long text split into several sendMessage calls', count($parts) >= 2 && count($parts) <= Pam_Bale_Api::MAX_PARTS);
    check('L3: every part ≤ 4096 UTF-16 units', !array_filter($parts, fn ($p) => Pam_Bale_Api::utf16_len($p) > 4096));
    check('L3: markup only on the last part', !isset($raw->calls[0][1]['reply_markup']) && isset($raw->calls[count($raw->calls) - 1][1]['reply_markup']));
    check('L3: split on line boundaries, nothing lost when within max parts', str_replace("\n", '', implode('', $parts)) === str_replace("\n", '', $long));
    $emoji = str_repeat('😀', 3000); // ۶۰۰۰ واحد UTF-16
    $ep    = Pam_Bale_Api::split_text($emoji);
    check('L3: emoji-heavy text measured in UTF-16 (no part over limit, no broken chars)', count($ep) === 2 && !array_filter($ep, fn ($p) => Pam_Bale_Api::utf16_len($p) > 4096 || !mb_check_encoding($p, 'UTF-8')));
    $huge = Pam_Bale_Api::split_text(str_repeat('ا', 30000));
    check('L3: very long text capped at MAX_PARTS with «…»', count($huge) === Pam_Bale_Api::MAX_PARTS && str_ends_with($huge[count($huge) - 1], '…') && Pam_Bale_Api::utf16_len($huge[3]) <= 4096);
    $raw->calls = [];
    $raw->send('1', 'سلام');
    check('L3: short text sent unchanged in one call', count($raw->calls) === 1 && $raw->calls[0][1]['text'] === 'سلام');
    check('L3: Telegram API inherits the split', (new ReflectionMethod(Pam_Telegram_Api::class, 'send'))->getDeclaringClass()->getName() === Pam_Bale_Api::class);
    // پاسخ پذیرش بلند به گفتگوی متصل
    $raw->calls = [];
    Pam_Bot::set_api($raw);
    $wpdb->insert('wp_zdp_messages', ['user_id' => 42, 'message_text' => 'سؤال', 'status' => 'خوانده نشده', 'created_at' => gmdate('Y-m-d H:i:s')]);
    Pam_Bot::on_message_replied((int) $wpdb->insert_id, 42, str_repeat("پاسخ طولانی پذیرش درباره‌ی نوبت و هزینه.\n", 200));
    $rp = array_values(array_filter($raw->calls, fn ($c) => $c[0] === 'sendMessage' && $c[1]['chat_id'] === '900'));
    check('L3: long reception reply delivered in parts, each within limit', count($rp) >= 2 && str_starts_with($rp[0][1]['text'], 'پاسخ پذیرش:') && !array_filter($rp, fn ($c) => Pam_Bale_Api::utf16_len($c[1]['text']) > 4096));
    // نمایش پیام بلند برای پذیرش
    $GLOBALS['__usercaps'][7] = ['zdp_manage_bookings' => true];
    Pam_Staff::set_api($raw);
    $tok = Pam_Staff::issue_token(7);
    $sbot = new Pam_Bot($raw);
    $clear_rl();
    $sbot->handle_update(['update_id' => ++$u, 'message' => ['chat' => ['id' => '700', 'type' => 'private'], 'from' => ['id' => '700'], 'text' => '/start staff_' . $tok]]);
    $wpdb->insert('wp_zdp_messages', ['user_id' => 42, 'message_text' => str_repeat('متن بلند مراجع ', 600), 'admin_reply' => str_repeat('پاسخ قبلی ', 300), 'status' => 'پاسخ داده شده', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $LM = (int) $wpdb->insert_id;
    $raw->calls = [];
    $clear_rl();
    $sbot->handle_update(['update_id' => ++$u, 'callback_query' => ['id' => 'q', 'data' => 'sm:' . $LM, 'from' => ['id' => '700'], 'message' => ['chat' => ['id' => '700']]]]);
    $sp = array_values(array_filter($raw->calls, fn ($c) => $c[0] === 'sendMessage' && $c[1]['chat_id'] === '700'));
    check('L3: staff «show message» with long text arrives in parts within limit', count($sp) >= 2 && !array_filter($sp, fn ($c) => Pam_Bale_Api::utf16_len($c[1]['text']) > 4096) && str_contains(end($sp)[1]['text'], 'پاسخ خود را بنویسید'));
    Pam_Bot::set_api($api);
    Pam_Staff::set_api($api);

    // ═════ L4 — خوش‌آمد بدون GD JPEG ═════
    $thr  = new Throwing_Api();
    $wbot = new Pam_Bot($thr);
    $clear_rl();
    $wbot->handle_update(['update_id' => ++$u, 'message' => ['chat' => ['id' => '970', 'type' => 'private'], 'from' => ['id' => '970'], 'text' => '/start']]);
    $w = $thr->to('970');
    check('L4: photo prep/upload throwing Error → /start still sends caption with buttons + menu', count($w) >= 2 && str_contains($w[0]['text'], 'پیوند امن') && isset($w[0]['markup']['inline_keyboard']) && isset($w[count($w) - 1]['markup']['keyboard']));
    check('L4: square_jpeg_from_bytes never throws on junk', Pam_Bot_Profile::square_jpeg_from_bytes('not an image') === null);
    if (!function_exists('imagejpeg')) {
        check('L4: GD without JPEG → square_jpeg_from_bytes returns null (no fatal)', Pam_Bot_Profile::square_jpeg_from_bytes((string) file_get_contents(ZDP_PLUGIN_DIR . 'assets/bot/welcome-logo.jpg')) === null);
    } else {
        check('L4: GD with JPEG still converts', is_string(Pam_Bot_Profile::square_jpeg_from_bytes((string) file_get_contents(ZDP_PLUGIN_DIR . 'assets/bot/welcome-logo.jpg'))));
    }
    $src = (string) file_get_contents(ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bot-profile.php');
    check('L4: guard checks imagejpeg before use', str_contains($src, "!function_exists('imagejpeg')"));

    // ═════ L5 — یادآوری برای نوبت دیر تأییدشده ═════
    $at = fn (int $min) => (new DateTimeImmutable('now', $tz))->modify("+$min minutes");
    $mk = function (int $min, array $extra = []) use ($at, $insert) { $t = $at($min); return $insert(['booking_date' => $t->format('Y-m-d'), 'booking_time' => $t->format('H:i'), 'user_id' => 42] + $extra); };
    $wpdb->pdo->exec("UPDATE wp_zdp_bookings SET bale_reminder_24h_at = '2000-01-01 00:00:00', bale_reminder_2h_at = '2000-01-01 00:00:00'");
    $L25 = $mk(150);                                                       // ۲.۵ ساعت مانده، تازه تأیید شده
    $L15 = $mk(90);                                                        // ۱.۵ ساعت مانده، تازه تأیید شده
    $N5  = $mk(300);                                                       // ۵ ساعت مانده
    $N15 = $mk(91, ['bale_reminder_24h_at' => gmdate('Y-m-d H:i:s', time() - 80000)]); // روال عادی
    $api->sent = [];
    $run = Pam_Reminders::run();
    check('L5: confirmed 2.5h before → no 24h reminder now', !in_array($L25, $run['24h'], true) && !in_array($L25, $run['2h'], true) && $row($L25)->bale_reminder_24h_at !== null && $row($L25)->bale_reminder_2h_at === null);
    check('L5: confirmed 1.5h before → no reminder at all (both claimed silently)', !in_array($L15, $run['24h'], true) && !in_array($L15, $run['2h'], true) && $row($L15)->bale_reminder_2h_at !== null);
    check('L5: 5h before (beyond window) still gets the 24h reminder', in_array($N5, $run['24h'], true));
    check('L5: normal flow (24h already sent) still gets 2h reminder', in_array($N15, $run['2h'], true));
    $run2 = Pam_Reminders::run(time() + 45 * 60);
    check('L5: the 2.5h booking gets only the 2h reminder later', in_array($L25, $run2['2h'], true) && !in_array($L15, $run2['2h'], true));
    check('L5: never twice', !in_array($L25, Pam_Reminders::run(time() + 50 * 60)['2h'], true));

    exec('rm -rf ' . escapeshellarg($GLOBALS['__uploads']));
    echo "\nbot-review-1242-tests: {$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
