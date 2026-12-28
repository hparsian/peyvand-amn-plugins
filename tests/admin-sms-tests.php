<?php
/**
 * آزمون مستقل client-portal 1.23.1: پیامک مدیر (zdp_admin_mobile) فقط با شواهد پرداخت و فقط جایگزین بله.
 * - ساخت نوبت کارت‌به‌کارت دیگر پیامک مدیر ندارد.
 * - رسید (Booking::save_receipt → Booking_Receipts::record) و پرداخت کیف پول بله: پیامک فقط اگر هشدار پذیرش بله
 *   به هیچ گفتگویی نرسید (بدون گفتگوی پذیرش، بله خاموش، یا broadcast = 0).
 * - حداکثر یک پیامک برای هر نوبت در ۱۰ دقیقه (transient). بسته‌ها و مسیر اعتبار بسته/زرین‌پال بی‌تغییر.
 * اجرا: php tests/admin-sms-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
    $GLOBALS['__usercaps'] = [];
    $GLOBALS['__caps']     = [];
    $GLOBALS['__uploads']  = sys_get_temp_dir() . '/pam-admin-sms-' . bin2hex(random_bytes(4));
    @mkdir($GLOBALS['__uploads'], 0777, true);

    final class Test_Die extends \Exception {}
    final class Test_Redirect extends \Exception {}

    function user_can($u, $cap) { return !empty($GLOBALS['__usercaps'][(int) $u][$cap]); }
    function wp_set_current_user($u) { $GLOBALS['__uid'] = (int) $u; return (object) ['ID' => (int) $u]; }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }
    function wp_upload_dir() { return ['basedir' => $GLOBALS['__uploads'], 'baseurl' => 'https://peyvandamn.ir/wp-content/uploads']; }
    function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
    function trailingslashit($s) { return rtrim((string) $s, '/\\') . '/'; }
    function wp_die($m = '', $c = 0) { throw new Test_Die((string) $m); }
    function wp_nonce_field($action, $name = '_wpnonce', $ref = true, $echo = true) { $f = '<input type="hidden" name="' . $name . '" value="n:' . $action . '">'; if ($echo) { echo $f; } return $f; }
    function check_admin_referer($action, $name = '_wpnonce') { if (($_POST[$name] ?? $_GET[$name] ?? '') !== 'n:' . $action) { wp_die('nonce'); } return 1; }
    function wp_safe_redirect($url, $status = 302) { throw new Test_Redirect((string) $url); }
    function wp_get_referer() { return 'https://example.test/wp-admin/admin.php?page=zdp-admin&tab=messages'; }

    // ذخیره‌ی حافظه‌ای گفتگو (به تفکیک کانال) و اتصال مراجع (Pam_Store واقعی SQL مخصوص MySQL دارد).
    final class Pam_Store
    {
        public static array $sessions = [];
        public static array $links = [];
        public static function get_session(string $c, string $chat): array { return self::$sessions[$c][$chat] ?? ['step' => '', 'data' => []]; }
        public static function save_session(string $c, string $chat, string $step, array $data): void { self::$sessions[$c][$chat] = ['step' => $step, 'data' => $data]; }
        public static function linked_user(string $c, string $ext): int { return self::$links[$ext]['user_id'] ?? 0; }
        public static function link(string $c, string $ext, string $chat, int $u, string $m): void { self::$links[$ext] = ['user_id' => $u, 'chat' => $chat]; }
        public static function unlink(string $c, string $ext): void { unset(self::$links[$ext]); }
        public static function chats_for_user(string $c, int $u): array { $o = []; foreach (self::$links as $l) { if ($l['user_id'] === $u) { $o[] = $l['chat']; } } return $o; }
    }

    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bale-api.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet-store.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bot.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-staff.php';

    final class Fake_Api extends Pam_Bale_Api
    {
        public array $sent = [];
        public array $photos = [];
        public string $file = '';
        public function call(string $method, array $params = []): ?array { return []; }
        public function send(string $chat_id, string $text, ?array $markup = null): void { $this->sent[] = ['chat' => (string) $chat_id, 'text' => $text, 'markup' => $markup]; }
        public function send_photo(string $chat_id, string $bytes, string $caption = '', ?array $markup = null, string $mime = 'image/jpeg'): bool { $this->photos[] = ['chat' => (string) $chat_id, 'bytes' => strlen($bytes), 'mime' => $mime, 'caption' => $caption, 'markup' => $markup]; return true; }
        public function answer_callback(string $id, string $t = ''): void {}
        public function download(string $file_id): string { return $this->file; }
        public function to(string $chat): array { return array_values(array_filter($this->sent, fn ($m) => $m['chat'] === $chat)); }
        public function last_to(string $chat): array { $a = $this->to($chat); return $a ? $a[count($a) - 1] : ['text' => '', 'markup' => null]; }
    }
}

namespace ZoojDarman\ClientPortal {
    if (!function_exists(__NAMESPACE__ . '\\zdp_status_slug')) {
        function zdp_status_slug(string $status): string { return trim(str_replace(' ', '-', $status)); }
    }

    final class Fake_Gateway
    {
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
            $out = Plugin::instance()->booking()->save_receipt($b, $rel, 'bale');
            return ['success' => true, 'message' => 'ok', 'outcome' => $out];
        }
        public function mark_booking_source(int $b, string $s): void { global $wpdb; $wpdb->update(Installer::table('bookings'), ['booking_source' => $s], ['id' => $b]); }
        public function send_message_to_reception(int $u, string $t, string $c): bool
        {
            global $wpdb;
            $wpdb->insert(Installer::table('messages'), ['user_id' => $u, 'message_text' => '[' . $c . '] ' . $t, 'status' => 'خوانده نشده', 'created_at' => now_utc()]);
            do_action('zdp_client_message_received', (int) $wpdb->insert_id, $u, $c);
            return true;
        }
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
    use ZoojDarman\ClientPortal\Booking_Receipts as R;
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
    $wpdb->pdo->exec("INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (42, 'zdp_mobile', '09120000042')");

    $main = file_get_contents(ZDP_PLUGIN_DIR . 'pivand-amn-client-portal.php');
    check('version ≥ 1.23.1 (header = ZDP_VERSION)', preg_match("/define\\('ZDP_VERSION', '([0-9.]+)'\\)/", $main, $zv) === 1 && version_compare($zv[1], '1.23.1', '>=') && str_contains($main, 'Version: ' . $zv[1]));

    // ───── تنظیمات ─────
    update_option('pam_bale_enabled', 1);
    update_option('pam_bale_token', '1:x');
    update_option('zdp_payment_method', 'manual');
    update_option('admin_email', 'admin@example.test');
    update_option('zdp_services_list', [
        ['id' => 'svc_a', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person'],
    ]);
    update_option('zdp_manual_payment_cards', [['id' => 'c1', 'bank_name' => 'ملی', 'card_number' => '6037991798255760', 'holder_name' => 'مهناز خوینی']]);
    // 7 پذیرش، 8 مدیر، 9 بدون دسترسی؛ مراجعان 42 (بله 900) و 43 (بدون بله).
    $GLOBALS['__usercaps'] = [7 => ['zdp_manage_bookings' => true], 8 => ['manage_options' => true]];
    update_user_meta(42, 'zdp_full_name', 'سارا احمدی');
    update_user_meta(43, 'zdp_full_name', 'علی رضایی');

    $zdp = Plugin::instance();
    $bk  = $zdp->booking();
    $ms  = $zdp->messages();
    S::boot($bk);
    add_action('zdp_booking_status_changed', ['Pam_Bot', 'on_booking_status_changed'], 20, 3);
    add_action('zdp_message_replied', ['Pam_Bot', 'on_message_replied'], 20, 3);
    $replied_hooks = 0;
    add_action('zdp_message_replied', function () use (&$replied_hooks) { $replied_hooks++; }, 99, 3);
    Pam_Staff::boot();

    $api = new Fake_Api();
    Pam_Bot::set_api($api);
    Pam_Staff::set_api($api);
    $bot = new Pam_Bot($api);

    $clear_rl = function () {
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_') && !str_starts_with((string) $k, '_t_pam_rl_'), ARRAY_FILTER_USE_KEY);
    };
    $u = 0;
    $msg = function (string $from, string $text, array $extra = []) use ($bot, $clear_rl, &$u) {
        $clear_rl();
        $bot->handle_update(['update_id' => ++$u, 'message' => ['chat' => ['id' => $from, 'type' => 'private'], 'from' => ['id' => $from], 'text' => $text] + $extra]);
    };
    $cb = function (string $from, string $data) use ($bot, $clear_rl, &$u) {
        $clear_rl();
        $bot->handle_update(['update_id' => ++$u, 'callback_query' => ['id' => 'c' . (++$u), 'data' => $data, 'from' => ['id' => $from], 'message' => ['chat' => ['id' => $from]]]]);
    };

    // ───── پیامک ─────
    update_option('zdp_sms_admin_body_id', '777');
    update_option('zdp_admin_mobile', '09199990000');
    $GLOBALS['__sms'] = [];
    add_filter('pas_send_sms', function ($r, $mobile, $body, $vars) { $GLOBALS['__sms'][] = ['to' => (string) $mobile, 'body' => (string) $body, 'vars' => $vars]; return true; }, 10, 4);
    $admin_sms = fn () => array_values(array_filter($GLOBALS['__sms'], fn ($s) => $s['to'] === '09199990000'));
    $reset = function () { $GLOBALS['__sms'] = []; };
    $clear_dedupe = function () { $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_admin_sms_pay_'), ARRAY_FILTER_USE_KEY); };
    $date = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->modify('+5 days')->format('Y-m-d');
    $slot = 9;
    $new_unpaid = function (int $user = 43) use ($wpdb, $date, &$slot): int {
        $wpdb->insert('wp_zdp_bookings', ['user_id' => $user, 'service_name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'booking_date' => $date, 'booking_time' => sprintf('%02d:00', ++$slot), 'status' => 'در انتظار تایید واریز', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $id = (int) $wpdb->insert_id;
        S::sync_from_legacy($id, 'test');
        return $id;
    };
    $receipt = fn (int $b, string $ch = 'site') => $bk->save_receipt($b, 'zdp-receipts/2026/12/receipt-' . $b . '-' . bin2hex(random_bytes(3)) . '.jpg', $ch);
    check('setup: no staff chat linked', Pam_Staff::staff_chats() === []);

    // ═════ ۱. ساخت نوبت کارت‌به‌کارت → بدون پیامک ═════
    $tz = new DateTimeZone('Asia/Tehran');
    $D = '';
    foreach ($bk->get_booking_grid(14, 'in_person')['days'] as $d) {
        if (($d['slots']['10:00'] ?? '') === 'open' && $d['date'] > (new DateTimeImmutable('now', $tz))->modify('+2 days')->format('Y-m-d')) { $D = $d['date']; break; }
    }
    $reset();
    $rb = $bk->create_booking_internal(42, ['service_id' => 'svc_a', 'booking_date' => $D, 'booking_time' => '10:00', 'full_name' => 'سارا احمدی']);
    $A  = (int) ($rb['data']['booking_id'] ?? 0);
    check('1: manual (card-to-card) booking created', $A > 0 && $bk->get_booking($A)->status === 'در انتظار تایید واریز');
    check('1: NO admin SMS at manual booking creation', $admin_sms() === []);

    // ═════ ۲. رسید بدون گفتگوی پذیرش → پیامک (متن/الگو بی‌تغییر) ═════
    $receipt($A);
    $s = $admin_sms();
    check('2: receipt with no staff chat → exactly one admin SMS', count($s) === 1);
    check('2: SMS pattern/vars unchanged (body id, SERVICE, PRICE, DATE, TIME)', $s && $s[0]['body'] === '777' && array_keys((array) $s[0]['vars']) === ['SERVICE', 'PRICE', 'DATE', 'TIME']
        && $s[0]['vars']['SERVICE'] === 'مشاوره فردی حضوری' && $s[0]['vars']['PRICE'] === '1800000' && $s[0]['vars']['TIME'] === '10:00');
    check('2: fallback audited', in_array('admin_sms_payment_fallback', $GLOBALS['__audit'] ?? [], true));

    // ═════ ۶. dedupe ═════
    $receipt($A, 'bale');
    check('6: second receipt for same booking within 10 min → no second SMS', count($admin_sms()) === 1);
    $clear_dedupe();
    $receipt($A);
    check('6: after the 10-min window (transient gone) → SMS again', count($admin_sms()) === 2);
    $reset();
    $X = $new_unpaid();
    $receipt($X);
    check('6: dedupe is per booking (other booking still gets its SMS)', count($admin_sms()) === 1);

    // ═════ ۳. با گفتگوی پذیرش متصل و تحویل‌شده → بدون پیامک ═════
    $msg('700', '/start staff_' . Pam_Staff::issue_token(7));
    check('setup: reception (7) staff chat linked', Pam_Staff::staff_user('700') === 7 && count(Pam_Staff::staff_chats()) === 1);
    $reset();
    $api->photos = []; $api->sent = [];
    $B = $new_unpaid();
    $receipt($B);
    $got700 = array_filter(array_merge($api->photos, $api->sent), fn ($m) => $m['chat'] === '700' && str_contains((string) ($m['caption'] ?? $m['text'] ?? ''), 'رسید تازه'));
    check('3: Bale staff receipt alert delivered', count($got700) === 1 && Pam_Staff::delivered('receipt', $B) === 1);
    check('3: receipt with delivered staff alert → NO admin SMS', $admin_sms() === []);

    // ═════ ۴. broadcast = 0 → پیامک جایگزین ═════
    $reset();
    $GLOBALS['__usercaps'][7] = [];                 // کارمند دسترسی‌اش را از دست داد → staff_chats خالی
    $C = $new_unpaid();
    $receipt($C);
    check('4: linked chat but no eligible staff (broadcast 0) → admin SMS', Pam_Staff::delivered('receipt', $C) === 0 && count($admin_sms()) === 1);
    $GLOBALS['__usercaps'][7] = ['zdp_manage_bookings' => true];
    $reset();
    update_option('pam_bale_enabled', 0);           // بله خاموش
    $C2 = $new_unpaid();
    $receipt($C2);
    check('4: Bale disabled → admin SMS', count($admin_sms()) === 1);
    update_option('pam_bale_enabled', 1);

    // ═════ ۵. کیف پول بله ═════
    $reset();
    $W = $new_unpaid();
    do_action('pam_wallet_payment_recorded', 'booking', $W, 1800000);
    check('5: wallet payment with delivered staff alert → NO admin SMS', Pam_Staff::delivered('wallet', $W) === 1 && $admin_sms() === []);
    $GLOBALS['__usercaps'][7] = [];
    $W2 = $new_unpaid();
    do_action('pam_wallet_payment_recorded', 'booking', $W2, 1800000);
    check('5: wallet payment, broadcast 0 → admin SMS', count($admin_sms()) === 1 && $admin_sms()[0]['vars']['SERVICE'] === 'مشاوره فردی حضوری');
    do_action('pam_wallet_payment_recorded', 'booking', $W2, 1800000);
    check('5: wallet dedupe (same booking within 10 min)', count($admin_sms()) === 1);
    $reset();
    $wpdb->insert('wp_zdp_packages', ['user_id' => 43, 'service_id' => 'svc_a', 'service_name' => 'مشاوره فردی حضوری', 'sessions_total' => 5, 'amount' => 8000000, 'status' => 'pending_receipt', 'created_at' => gmdate('Y-m-d H:i:s')]);
    do_action('pam_wallet_payment_recorded', 'package', (int) $wpdb->insert_id, 8000000);
    check('5: package wallet payment → no booking admin SMS (packages unchanged)', $admin_sms() === []);
    $GLOBALS['__usercaps'][7] = ['zdp_manage_bookings' => true];

    // ═════ ۷. مسیرهای بی‌تغییر ═════
    $src = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-booking.php');
    check('7: package-credit and gateway-verified paths still SMS the admin', substr_count($src, '$this->notify_admin_new_booking(') === 3
        && str_contains($src, "\$this->notify_admin_new_booking(\$service_name, '0', \$date, \$time);")
        && str_contains($src, '$this->notify_admin_new_booking($booking->service_name, $booking->price, $booking->booking_date, $booking->booking_time);'));

    exec('rm -rf ' . escapeshellarg($GLOBALS['__uploads']));
    echo "\nadmin-sms-tests: {$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
