<?php
/**
 * آزمون مستقل client-portal 1.22.1:
 * A) پذیرش (zdp_reception) تب «پیام‌ها» را می‌بیند و پاسخ می‌دهد ولی به تنظیمات و تب‌های مدیریتی نمی‌رسد.
 * B) دکمه‌ی «✉️ نمایش و پاسخ» زیر هشدار پیام تازه در گفتگوی پذیرش بله: بررسی دوباره‌ی قابلیت، نمایش متن فقط
 *    در همان گفتگو، پاسخ از همان مسیر پیشخوان (Messages::reply)، یک‌بار تحویل به بله‌ی مراجع، انقضا/انصراف.
 * C) هشدار نوبت پرداخت‌نشده بدون دکمه و با خط «⏳ منتظر واریز — مهلت تا …»؛ دکمه‌ها روی رسید/کیف پول/بسته می‌مانند.
 * هسته‌ی واقعی (Booking، Booking_State، Booking_Receipts، Packages، Messages، Admin) روی SQLite؛
 * فقط API بله و ذخیره‌ی گفتگو/اتصال مراجع بدل حافظه‌ای‌اند (ذخیره‌ی گفتگو به تفکیک کانال).
 * اجرا: php tests/reception-messages-bale-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
    $GLOBALS['__usercaps'] = [];
    $GLOBALS['__caps']     = [];
    $GLOBALS['__uploads']  = sys_get_temp_dir() . '/pam-rcpt-msg-' . bin2hex(random_bytes(4));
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
    use ZoojDarman\ClientPortal\Admin;
    use ZoojDarman\ClientPortal\Booking_State as S;
    use ZoojDarman\ClientPortal\Booking_Receipts as R;
    use ZoojDarman\ClientPortal\Messages;
    use ZoojDarman\ClientPortal\Plugin;
    use ZoojDarman\ClientPortal\Reception_Role as Role;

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

    // ───── ۰. نسخه و ساختار ─────
    $main = file_get_contents(ZDP_PLUGIN_DIR . 'pivand-amn-client-portal.php');
    check('version ≥ 1.22.1 (header = ZDP_VERSION) and ZDP_DB_VERSION ≥ 1.0.11', preg_match("/define\\('ZDP_VERSION', '([0-9.]+)'\\)/", $main, $zv) === 1 && version_compare($zv[1], '1.22.1', '>=') && str_contains($main, 'Version: ' . $zv[1])
        && preg_match("/define\\('ZDP_DB_VERSION', '([0-9.]+)'\\)/", $main, $dv) === 1 && version_compare($dv[1], '1.0.11', '>='));
    $mcols = array_column($wpdb->pdo->query('PRAGMA table_info(wp_zdp_messages)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    check('messages table has additive replied_by / replied_at', in_array('replied_by', $mcols, true) && in_array('replied_at', $mcols, true));
    $installer = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-installer.php');
    check('installer DDL: replied_by defaulted, replied_at nullable, no backfill UPDATE',
        str_contains($installer, 'replied_by bigint(20) unsigned NOT NULL DEFAULT 0') && str_contains($installer, 'replied_at datetime NULL DEFAULT NULL') && !preg_match('/UPDATE[^;]*replied_/i', $installer));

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
    $cbs = function (?array $markup): array {
        $o = [];
        foreach ((array) ($markup['inline_keyboard'] ?? []) as $row) { foreach ($row as $b) { if (isset($b['callback_data'])) { $o[] = (string) $b['callback_data']; } } }
        return $o;
    };
    $mrow = fn (int $id) => $wpdb->get_row("SELECT * FROM wp_zdp_messages WHERE id = $id");
    $new_message = function (int $user, string $text, string $channel = 'site') use ($wpdb): int {
        $wpdb->insert('wp_zdp_messages', ['user_id' => $user, 'message_text' => $text, 'status' => 'خوانده نشده', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $id = (int) $wpdb->insert_id;
        do_action('zdp_client_message_received', $id, $user, $channel);
        return $id;
    };
    $staff_step = fn (string $chat) => Pam_Store::$sessions[Pam_Staff::CHANNEL][$chat]['step'] ?? '';

    Pam_Store::link('bale', '900', '900', 42, '09120000042');
    $msg('700', '/start staff_' . Pam_Staff::issue_token(7));
    $msg('800', '/start staff_' . Pam_Staff::issue_token(8));
    check('setup: reception (7) and admin (8) staff chats linked', Pam_Staff::staff_user('700') === 7 && Pam_Staff::staff_user('800') === 8);

    // ═════ A. دسترسی پذیرش به تب پیام‌ها ═════
    check('A: reception TABS = bookings, messages, packages', Role::TABS === ['bookings', 'messages', 'packages']);
    $forbidden = ['settings', 'services', 'surveys', 'leads', 'intake', 'security_log', 'legacy_cleanup'];
    check('A: no admin-only tab in reception TABS', !array_intersect($forbidden, Role::TABS));

    $GLOBALS['__uid']  = 7;
    $GLOBALS['__caps'] = ['zdp_manage_bookings' => true];
    check('A: reception-only user detected', Role::is_reception_only());
    check('A: allowed_tab keeps messages for reception', Role::allowed_tab('messages') === 'messages');
    check('A: every admin-only tab falls back to bookings for reception', !array_filter($forbidden, fn ($t) => Role::allowed_tab($t) !== 'bookings'));
    $GLOBALS['__caps'] = ['manage_options' => true, 'zdp_manage_bookings' => true];
    check('A: admins still reach settings', Role::allowed_tab('settings') === 'settings' && Role::allowed_tab('security_log') === 'security_log');
    check('A: render_dashboard uses allowed_tab', str_contains(file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-admin.php'), 'Reception_Role::allowed_tab('));

    $m1 = $new_message(42, 'سلام، برای جلسه‌ی هفته‌ی بعد سؤال دارم');
    $admin = (new ReflectionClass(Admin::class))->newInstanceWithoutConstructor();
    $prop  = new ReflectionProperty(Admin::class, 'messages');
    $prop->setAccessible(true);
    $prop->setValue($admin, $ms);

    $GLOBALS['__caps'] = ['zdp_manage_bookings' => true];
    $_GET = ['page' => 'zdp-admin', 'tab' => 'messages'];
    ob_start();
    $err = '';
    try { $admin->render_dashboard(); } catch (\Throwable $e) { $err = $e->getMessage(); }
    $html = (string) ob_get_clean();
    check('A: reception renders the messages tab', $err === '' && str_contains($html, 'سلام، برای جلسه‌ی هفته‌ی بعد سؤال دارم') && str_contains($html, '09120000042'));
    check('A: messages tab shows reply form with per-message nonce', str_contains($html, 'value="zdp_admin_reply"') && str_contains($html, 'value="n:zdp_reply_action_' . $m1 . '"'));
    check('A: reception nav shows پیام‌ها and no admin-only tabs', str_contains($html, 'tab=messages') && !array_filter($forbidden, fn ($t) => str_contains($html, 'tab=' . $t . '"')));
    check('A: no message-delete control exists for anyone', !str_contains($html, 'delete_message') && !str_contains(file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-messages.php'), 'admin_post_zdp_delete_message'));

    // پاسخ از فرم پیشخوان با نقش پذیرش
    $api->sent = [];
    $_POST = ['action' => 'zdp_admin_reply', 'msg_id' => (string) $m1, 'zdp_reply_nonce' => 'n:zdp_reply_action_' . $m1, 'admin_reply_text' => 'سلام سارا جان، بله'];
    $redir = '';
    try { $ms->handle_admin_reply(); } catch (Test_Redirect $e) { $redir = $e->getMessage(); }
    $r1 = $mrow($m1);
    check('A: reception reply via admin form saved (PRG redirect)', $r1->admin_reply === 'سلام سارا جان، بله' && $r1->status === 'پاسخ داده شده' && str_contains($redir, 'reply_sent'));
    check('A: reply logged with reception actor (replied_by 7, replied_at set)', (int) $r1->replied_by === 7 && (string) $r1->replied_at !== '');
    check('A: admin-form reply delivered once to client Bale with prefix', count($api->to('900')) === 1 && $api->last_to('900')['text'] === "پاسخ پذیرش:\nسلام سارا جان، بله");
    $_POST['zdp_reply_nonce'] = 'n:zdp_reply_action_999';
    $died = false;
    try { $ms->handle_admin_reply(); } catch (Test_Die $e) { $died = true; } catch (Test_Redirect $e) {}
    check('A: wrong nonce refused', $died);

    $GLOBALS['__uid']  = 9;
    $GLOBALS['__caps'] = ['read' => true];
    $_POST = ['action' => 'zdp_admin_reply', 'msg_id' => (string) $m1, 'zdp_reply_nonce' => 'n:zdp_reply_action_' . $m1, 'admin_reply_text' => 'نفوذ'];
    $died = false;
    try { $ms->handle_admin_reply(); } catch (Test_Die $e) { $died = true; } catch (Test_Redirect $e) {}
    check('A: user without zdp_manage_bookings cannot reply', $died && $mrow($m1)->admin_reply === 'سلام سارا جان، بله');

    $GLOBALS['__uid']  = 7;
    $GLOBALS['__caps'] = ['zdp_manage_bookings' => true];
    $blocked = 0;
    foreach (['handle_save_settings', 'handle_save_business_hours', 'handle_clear_security_log', 'handle_drop_legacy_tables', 'handle_delete_survey', 'handle_set_survey_approved'] as $h) {
        $_POST = []; $_GET = [];
        try { $admin->$h(); } catch (Test_Die $e) { $blocked++; } catch (Test_Redirect $e) {} catch (\Throwable $e) {}
    }
    check('A: reception still blocked from settings / hours / security log / legacy cleanup / surveys', $blocked === 6);
    $GLOBALS['__uid']  = 0;
    $GLOBALS['__caps'] = [];
    $_POST = []; $_GET = [];

    // ═════ B. «✉️ نمایش و پاسخ» در بله ═════
    $api->sent = [];
    $m2 = $new_message(42, 'درباره‌ی مشکل خواب و اضطرابم سؤال دارم', 'bale');
    $al = $api->last_to('700');
    check('B: new-message alert has «✉️ نمایش و پاسخ» button sm:<id>', $cbs($al['markup']) === ['sm:' . $m2] && ($al['markup']['inline_keyboard'][0][0]['text'] ?? '') === '✉️ نمایش و پاسخ');
    check('B: broadcast alert still never contains the message text or surname', !str_contains($al['text'], 'اضطراب') && !str_contains($api->last_to('800')['text'], 'اضطراب') && !str_contains($al['text'], 'احمدی'));
    check('B: alert keeps the admin link (now reachable by reception)', str_contains($al['text'], 'tab=messages'));

    $api->sent = [];
    $cb('900', 'sm:' . $m2);
    check('B: client pressing sm: refused, text not shown', str_contains($api->last_to('900')['text'], 'فقط برای گفتگوی پذیرش') && !array_filter($api->sent, fn ($m) => str_contains($m['text'], 'اضطراب')));
    $cb('702', 'sm:' . $m2);
    check('B: unlinked chat pressing sm: refused', !array_filter($api->sent, fn ($m) => str_contains($m['text'], 'اضطراب')));

    $GLOBALS['__usercaps'][7] = [];
    $cb('700', 'sm:' . $m2);
    check('B: capability re-checked on press (removed cap → refused, nothing shown)', str_contains($api->last_to('700')['text'], 'فقط برای گفتگوی پذیرش') && $staff_step('700') === '' && !array_filter($api->sent, fn ($m) => str_contains($m['text'], 'اضطراب')));
    $GLOBALS['__usercaps'][7] = ['zdp_manage_bookings' => true];

    $api->sent = [];
    $cb('700', 'sm:' . $m2);
    $shown = $api->last_to('700')['text'];
    check('B: press shows first name + message text and asks for reply', str_contains($shown, 'سارا') && !str_contains($shown, 'احمدی') && str_contains($shown, 'درباره‌ی مشکل خواب و اضطرابم سؤال دارم') && str_contains($shown, 'انصراف'));
    check('B: message text shown only in the pressing staff chat', count(array_filter($api->sent, fn ($m) => str_contains($m['text'], 'اضطراب'))) === 1 && !$api->to('800') && !$api->to('900'));
    $sess = Pam_Store::$sessions[Pam_Staff::CHANNEL]['700'] ?? [];
    check('B: pending reply kept in staff channel key (bale_staff), not the client bot key', ($sess['step'] ?? '') === Pam_Staff::REPLY_STEP && (int) ($sess['data']['id'] ?? 0) === $m2
        && (Pam_Store::$sessions[Pam_Bot::CHANNEL]['700']['step'] ?? '') === '' && Pam_Staff::CHANNEL === 'bale_staff');
    check('B: pending reply expires after 30 minutes', Pam_Staff::REPLY_TTL === 1800 && abs((int) $sess['data']['exp'] - (time() + 1800)) <= 5);

    $msg('700', 'a');
    check('B: reply < 2 chars re-asked, nothing saved', $staff_step('700') === Pam_Staff::REPLY_STEP && (string) $mrow($m2)->admin_reply === '' && str_contains($api->last_to('700')['text'], 'دست‌کم ۲ حرف'));
    $msg('700', 'انصراف');
    check('B: «انصراف» cancels, nothing saved or sent', $staff_step('700') === '' && (string) $mrow($m2)->admin_reply === '' && !$api->to('900') && str_contains($api->last_to('700')['text'], 'لغو'));
    $msg('700', 'یک متن معمولی');
    check('B: after cancel, plain text just gets staff help (no reply saved)', (string) $mrow($m2)->admin_reply === '' && str_contains($api->last_to('700')['text'], 'گفتگوی پذیرش'));

    $cb('700', 'sm:' . $m2);
    Pam_Store::$sessions[Pam_Staff::CHANNEL]['700']['data']['exp'] = time() - 1;
    $msg('700', 'پاسخ دیرهنگام');
    check('B: expired pending reply not saved, staff told', (string) $mrow($m2)->admin_reply === '' && $staff_step('700') === '' && str_contains($api->last_to('700')['text'], 'مهلت') && !$api->to('900'));

    check('B: reply_message re-checks capability server-side', !Pam_Staff::reply_message(9, $m2, 'پاسخ')['ok'] && (string) $mrow($m2)->admin_reply === '');
    check('B: reply_message for unknown message refused', !Pam_Staff::reply_message(7, 999999, 'پاسخ')['ok']);

    // پاسخ معتبر
    $cb('700', 'sm:' . $m2);
    $api->sent    = [];
    $hooks_before = $replied_hooks;
    $GLOBALS['__uid'] = 0;
    $msg('700', 'سلام، فردا ساعت ۵ تماس می‌گیریم');
    $r2 = $mrow($m2);
    check('B: reply saved through Messages::reply (admin path): text + status', $r2->admin_reply === 'سلام، فردا ساعت ۵ تماس می‌گیریم' && $r2->status === 'پاسخ داده شده');
    check('B: reply logged with staff actor (replied_by 7)', (int) $r2->replied_by === 7 && (string) $r2->replied_at !== '');
    check('B: zdp_message_replied fired exactly once', $replied_hooks - $hooks_before === 1);
    check('B: delivered once to client Bale with «پاسخ پذیرش:» prefix', count($api->to('900')) === 1 && $api->last_to('900')['text'] === "پاسخ پذیرش:\nسلام، فردا ساعت ۵ تماس می‌گیریم");
    $inbox = $ms->get_messages_for_user(42);
    check('B: reply visible in client panel inbox', (bool) array_filter($inbox, fn ($m) => (int) $m->id === $m2 && $m->admin_reply === 'سلام، فردا ساعت ۵ تماس می‌گیریم'));
    check('B: staff chats told who replied (no message text)', str_contains($api->last_to('700')['text'], 'توسط کاربر 7') && str_contains($api->last_to('800')['text'], 'پاسخ پیام شماره') && !str_contains($api->last_to('800')['text'], 'اضطراب'));
    check('B: pending state cleared + current user restored', $staff_step('700') === '' && get_current_user_id() === 0);
    check('B: audit log records Bale reply', in_array('bale_staff_message_replied', $GLOBALS['__audit'] ?? [], true) && in_array('message_replied', $GLOBALS['__audit'] ?? [], true));

    // پاسخ‌داده‌شده: چه کسی/کی + امکان پاسخ دوباره مثل پیشخوان
    $api->sent = [];
    $cb('800', 'sm:' . $m2);
    $again = $api->last_to('800')['text'];
    check('B: answered message shows who/when + current reply', str_contains($again, 'قبلاً پاسخ داده شده') && str_contains($again, 'پاسخ توسط کاربر 7') && str_contains($again, 'سلام، فردا ساعت ۵ تماس می‌گیریم'));
    check('B: another reply still allowed (admin UI allows re-reply)', $staff_step('800') === Pam_Staff::REPLY_STEP);
    $msg('800', 'سلام، فردا ساعت ۵ تماس می‌گیریم');
    check('B: identical re-reply not re-delivered to client Bale', !$api->to('900') && (int) $mrow($m2)->replied_by === 8);
    $cb('800', 'sm:' . $m2);
    $msg('800', 'اصلاح: ساعت ۶');
    check('B: new re-reply replaces reply and is delivered once', $mrow($m2)->admin_reply === 'اصلاح: ساعت ۶' && count($api->to('900')) === 1 && $api->last_to('900')['text'] === "پاسخ پذیرش:\nاصلاح: ساعت ۶");

    // تعارض با «رد» در انتظار: فقط یک کار در انتظار
    Pam_Store::save_session(Pam_Bot::CHANNEL, '700', 'staff_reject', ['k' => 'b', 'id' => 1]);
    $cb('700', 'sm:' . $m2);
    check('B: opening a reply clears a pending reject', (Pam_Store::$sessions[Pam_Bot::CHANNEL]['700']['step'] ?? '') === '' && $staff_step('700') === Pam_Staff::REPLY_STEP);
    $msg('700', '/cancel');
    check('B: /cancel also cancels pending reply', $staff_step('700') === '');
    $cb('700', 'sm:999999');
    check('B: unknown message id → «پیام پیدا نشد»', str_contains($api->last_to('700')['text'], 'پیام پیدا نشد') && $staff_step('700') === '');
    $cb('700', 'sm:' . $m2);
    $msg('700', '/unlink');
    check('B: /unlink clears pending reply too', $staff_step('700') === '' && Pam_Staff::linked_staff('700') === 0);
    $msg('700', '/start staff_' . Pam_Staff::issue_token(7));

    // ═════ C. هشدار نوبت پرداخت‌نشده ═════
    $tz = new DateTimeZone('Asia/Tehran');
    $grid_open = function (string $time) use ($bk, $tz) {
        foreach ($bk->get_booking_grid(14, 'in_person')['days'] as $d) {
            if (($d['slots'][$time] ?? '') === 'open' && $d['date'] > (new DateTimeImmutable('now', $tz))->modify('+2 days')->format('Y-m-d')) { return $d['date']; }
        }
        return '';
    };
    $api->sent = [];
    $D  = $grid_open('10:00');
    $rb = $bk->create_booking_internal(42, ['service_id' => 'svc_a', 'booking_date' => $D, 'booking_time' => '10:00', 'full_name' => 'سارا احمدی']);
    $A  = (int) ($rb['data']['booking_id'] ?? 0);
    $ba = $bk->get_booking($A);
    $al = $api->last_to('700');
    check('C: unpaid card-to-card booking created with hold', $A > 0 && $ba->status === 'در انتظار تایید واریز' && (string) $ba->hold_expires_at !== '');
    check('C: unpaid new-booking alert has NO buttons', $al['markup'] === null && $cbs($al['markup']) === [] && str_contains($al['text'], '🆕 نوبت تازه'));
    $hhmm = strtr((new DateTimeImmutable((string) $ba->hold_expires_at, new DateTimeZone('UTC')))->setTimezone($tz)->format('H:i'), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    check('C: deadline line «⏳ منتظر واریز — مهلت تا HH:MM» in Tehran time, Persian digits', str_contains($al['text'], '⏳ منتظر واریز — مهلت تا ') && str_contains($al['text'], $hhmm) && !preg_match('/\d{2}:\d{2}/', $al['text']));
    $nohold = (object) ['id' => $A, 'hold_expires_at' => null];
    check('C: no hold → line without time', Pam_Staff::awaiting_payment_line($nohold) === '⏳ منتظر واریز');
    $next = (object) ['id' => $A, 'hold_expires_at' => (new DateTimeImmutable('now', $tz))->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
    check('C: hold on another day names the Jalali day too', (bool) preg_match('/مهلت تا [۰-۹]+ \S+ [۰-۹]{2}:[۰-۹]{2}$/u', Pam_Staff::awaiting_payment_line($next)));

    // رسید → دکمه‌ها می‌مانند
    Pam_Store::link('bale', '900', '900', 42, '09120000042');
    $api->file = hex2bin('FFD8FFE000104A46494600010100000100010000FFC0001108000100010301110002110103110100FFD9');
    $msg('900', '', ['photo' => [['file_id' => 'big']]]);
    $ph700 = array_values(array_filter($api->photos, fn ($p) => $p['chat'] === '700'));
    $ph = $ph700 ? $ph700[count($ph700) - 1] : null;
    check('C: receipt alert keeps ✅/❌ buttons', $ph && $ph['chat'] === '700' && $cbs($ph['markup']) === ['sa:b:' . $A, 'sr:b:' . $A]);
    check('C: unpaid-with-receipt is not «unpaid without receipt»', !Pam_Staff::is_unpaid_without_receipt($bk->get_booking($A)));

    // منتظر تأیید پذیرش (مثلاً بعد از کیف پول) → دکمه
    $wpdb->insert('wp_zdp_bookings', ['user_id' => 43, 'service_name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'booking_date' => $grid_open('12:00'), 'booking_time' => '12:00', 'status' => 'در انتظار تایید واریز', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $W = (int) $wpdb->insert_id;
    S::sync_from_legacy($W, 'test');
    $wpdb->update('wp_zdp_bookings', ['booking_state' => S::AWAITING_RECEPTION, 'payment_state' => S::PAY_PAID, 'status' => 'در انتظار تایید پذیرش'], ['id' => $W]);
    Pam_Staff::on_booking_created($W, 43);
    check('C: awaiting-reception (paid) new-booking alert keeps ✅/❌ buttons', $cbs($api->last_to('700')['markup']) === ['sa:b:' . $W, 'sr:b:' . $W] && !str_contains($api->last_to('700')['text'], 'منتظر واریز'));
    Pam_Staff::on_wallet_paid('booking', $W, 1800000);
    check('C: wallet-paid alert keeps approve button', $cbs($api->last_to('700')['markup']) === ['sa:b:' . $W]);

    // درخواست خرید بسته → دکمه
    $wpdb->insert('wp_zdp_packages', ['user_id' => 43, 'service_id' => 'svc_a', 'service_name' => 'مشاوره فردی حضوری', 'sessions_total' => 5, 'amount' => 8000000, 'status' => 'pending_receipt', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $PK = (int) $wpdb->insert_id;
    Pam_Staff::on_package_requested($PK, 43);
    check('C: package request alert keeps ✅/❌ buttons', $cbs($api->last_to('700')['markup']) === ['sa:p:' . $PK, 'sr:p:' . $PK]);

    // ───── قید ۶۴ بایت ─────
    $all = [];
    foreach (array_merge($api->sent, $api->photos) as $m) { $all = array_merge($all, $cbs($m['markup'] ?? null)); }
    $all[] = 'sm:' . PHP_INT_MAX;
    check('every callback_data ≤ 64 bytes (incl. sm:<max id>)', !array_filter($all, fn ($c) => strlen($c) > 64));

    exec('rm -rf ' . escapeshellarg($GLOBALS['__uploads']));
    echo "\nreception-messages-bale-tests: {$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
