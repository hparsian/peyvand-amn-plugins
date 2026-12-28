<?php
/**
 * آزمون مستقل ارتقای بازوی بله (client-portal 1.22.0):
 * ۱) اتصال گفتگوی پذیرش با توکن یک‌بارمصرف/۱۵ دقیقه‌ای، بررسی قابلیت، هشدارها و دکمه‌های تأیید/رد (idempotent)
 * ۲) جابه‌جایی نوبت توسط مراجع (۲۴ ساعت، یک‌بار، فقط بازه‌ی آزاد، بدون لغو)
 * ۳) یادآوری ۲۴ و ۲ ساعته‌ی یک‌باره + انتخاب برنامه‌ی جلسه‌ی آنلاین
 * ۴) نظرسنجی بعد از «انجام شده» در همان جدول نظرسنجی
 * ۵) خرید بسته در بازو (کارت‌به‌کارت + رسید خصوصی)
 * ۶) پاسخ پذیرش به بله  ۷) سقف نوبت پرداخت‌نشده با دکمه‌های پرداخت
 * هسته‌ی واقعی (Booking، Booking_State، Booking_Receipts، Packages، Survey، Messages) روی SQLite؛
 * فقط API بله، ذخیره‌ی گفتگو/اتصال مراجع و درگاه کانال بدل حافظه‌ای‌اند.
 * اجرا: php tests/bale-bot-upgrades-tests.php
 */

declare(strict_types=1);

namespace {
    require __DIR__ . '/lib/client-portal-harness.php';

    if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
    $GLOBALS['__usercaps'] = [];
    $GLOBALS['__uploads']  = sys_get_temp_dir() . '/pam-upgrades-' . bin2hex(random_bytes(4));
    @mkdir($GLOBALS['__uploads'], 0777, true);

    function user_can($u, $cap) { return !empty($GLOBALS['__usercaps'][(int) $u][$cap]); }
    function wp_set_current_user($u) { $GLOBALS['__uid'] = (int) $u; return (object) ['ID' => (int) $u]; }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }
    function wp_upload_dir() { return ['basedir' => $GLOBALS['__uploads'], 'baseurl' => 'https://peyvandamn.ir/wp-content/uploads']; }
    function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
    function trailingslashit($s) { return rtrim((string) $s, '/\\') . '/'; }

    // ذخیره‌ی حافظه‌ای گفتگو و اتصال مراجع (Pam_Store واقعی SQL مخصوص MySQL دارد).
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

    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bale-api.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet-store.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-wallet.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-bot.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-staff.php';
    require ZDP_PLUGIN_DIR . 'includes/messaging/class-pam-reminders.php';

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

    // ───── ۰. ساختار ─────
    $cols = array_column($wpdb->pdo->query('PRAGMA table_info(wp_zdp_bookings)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $want = ['reschedule_count', 'online_app', 'bale_reminder_24h_at', 'bale_reminder_2h_at', 'survey_sent_at', 'survey_done_at'];
    check('bookings has additive 1.22.0 columns', !array_diff($want, $cols));
    $installer = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-installer.php');
    check('installer DDL: new columns nullable/defaulted (additive, no backfill UPDATE)',
        str_contains($installer, "reschedule_count int(11) NOT NULL DEFAULT 0") && str_contains($installer, "online_app varchar(20) NOT NULL DEFAULT ''")
        && str_contains($installer, 'bale_reminder_24h_at datetime NULL DEFAULT NULL') && str_contains($installer, 'survey_done_at datetime NULL DEFAULT NULL')
        && !preg_match('/UPDATE[^;]*(reschedule_count|bale_reminder)/i', $installer));
    $main = file_get_contents(ZDP_PLUGIN_DIR . 'pivand-amn-client-portal.php');
    check('version ≥ 1.22.0 + ZDP_DB_VERSION ≥ 1.0.10', preg_match("/define\\('ZDP_VERSION', '([0-9.]+)'\\)/", $main, $zv) === 1 && version_compare($zv[1], '1.22.0', '>=') && str_contains($main, 'Version: ' . $zv[1])
        && preg_match("/define\\('ZDP_DB_VERSION', '([0-9.]+)'\\)/", $main, $dv) === 1 && version_compare($dv[1], '1.0.10', '>='));
    check('staff accounts still refused as clients (Channel_Gateway unchanged)', str_contains(file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-channel-gateway.php'), "channel_link_refused_staff"));

    // ───── تنظیمات ─────
    update_option('pam_bale_enabled', 1);
    update_option('pam_bale_token', '1:x');
    update_option('zdp_payment_method', 'manual');
    update_option('admin_email', 'admin@example.test');
    update_option('zdp_services_list', [
        ['id' => 'svc_6789abcdef0123.45678901', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person'],
        ['id' => 'svc_on', 'name' => 'مشاوره آنلاین', 'price' => '2000000', 'type' => 'online'],
    ]);
    update_option('zdp_manual_payment_cards', [
        ['id' => 'c1', 'bank_name' => 'ملی', 'card_number' => '6037991798255760', 'holder_name' => 'مهناز خوینی'],
        ['id' => 'c2', 'bank_name' => 'رسالت', 'card_number' => '5041721222434780', 'holder_name' => 'مهناز خوینی'],
    ]);
    $SVC = 'svc_6789abcdef0123.45678901';
    $GLOBALS['__usercaps'] = [7 => ['zdp_manage_bookings' => true], 8 => ['manage_options' => true], 10 => ['zdp_manage_bookings' => true]];
    update_user_meta(42, 'zdp_full_name', 'سارا احمدی');
    update_user_meta(43, 'zdp_full_name', 'علی رضایی');

    $zdp = Plugin::instance();
    $bk  = $zdp->booking();
    S::boot($bk);
    add_action('zdp_booking_status_changed', ['Pam_Bot', 'on_booking_status_changed'], 20, 3);
    add_action('zdp_message_replied', ['Pam_Bot', 'on_message_replied'], 20, 3);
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
    $row = fn (int $id) => $bk->get_booking($id);
    $log = fn (int $id) => $wpdb->get_results("SELECT * FROM wp_zdp_booking_state_log WHERE booking_id = $id ORDER BY id");
    $jpeg = hex2bin('FFD8FFE000104A46494600010100000100010000FFC0001108000100010301110002110103110100FFD9');
    $tz   = new DateTimeZone('Asia/Tehran');
    $day  = fn (int $plus) => (new DateTimeImmutable('now', $tz))->modify("+$plus days")->format('Y-m-d');
    $insert = function (array $f) use ($wpdb) {
        $wpdb->insert('wp_zdp_bookings', $f + ['user_id' => 42, 'service_name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'booking_time' => '15:00', 'status' => 'تایید شده', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $id = (int) $wpdb->insert_id;
        S::sync_from_legacy($id, 'test');
        return $id;
    };

    // کلاینت‌ها: 42 (Bale 900)، 43 (Bale 901). کارمند: 7 (پذیرش)، 8 (مدیر)، 9 (بدون دسترسی).
    Pam_Store::link('bale', '900', '900', 42, '09120000042');
    Pam_Store::link('bale', '901', '901', 43, '09120000043');

    // ───── ۱. توکن اتصال پذیرش ─────
    check('token refused for non-staff user', Pam_Staff::issue_token(9) === '' && Pam_Staff::issue_token(0) === '');
    $tok = Pam_Staff::issue_token(7);
    check('token: 32 hex chars', (bool) preg_match('/^[a-f0-9]{32}$/', $tok));
    check('raw token never stored (only its sha256 key)', !str_contains(serialize($GLOBALS['__opts']), $tok) && get_transient('pam_stf_' . hash('sha256', $tok)) !== false);
    $link = Pam_Staff::deep_link($tok);
    check('deep link ble.ir/<bot>?start=staff_<token> (start param ≤ 64)', str_starts_with($link, 'https://ble.ir/') && str_contains($link, '?start=staff_' . $tok) && strlen('staff_' . $tok) <= 64);

    $msg('900', '/start staff_' . $tok);
    check('client-linked Bale account cannot become staff chat', Pam_Staff::linked_staff('900') === 0 && str_contains($api->last_to('900')['text'], 'مراجع متصل'));
    check('refusal for client account does not burn the token', get_transient('pam_stf_' . hash('sha256', $tok)) !== false);

    $msg('700', '/start staff_' . $tok);
    check('staff chat linked via one-time link', Pam_Staff::staff_user('700') === 7 && str_contains($api->last_to('700')['text'], 'گفتگوی پذیرش متصل شد'));
    $msg('701', '/start staff_' . $tok);
    check('token is single-use', Pam_Staff::linked_staff('701') === 0 && str_contains($api->last_to('701')['text'], 'نامعتبر، مصرف‌شده یا منقضی'));

    $tok2 = Pam_Staff::issue_token(8);
    $GLOBALS['__opts']['_t_pam_stf_' . hash('sha256', $tok2)]['exp'] = time() - 1;
    $msg('702', '/start staff_' . $tok2);
    check('expired token (15 min) refused and deleted', Pam_Staff::linked_staff('702') === 0 && get_transient('pam_stf_' . hash('sha256', $tok2)) === false);
    $msg('702', '/start staff_zzzz');
    check('malformed token refused', Pam_Staff::linked_staff('702') === 0);
    check('TTL is 15 minutes', Pam_Staff::TOKEN_TTL === 900);

    $msg('703', '/start staff_' . Pam_Staff::issue_token(10));
    check('second staff (reception) linked', Pam_Staff::staff_user('703') === 10);
    unset($GLOBALS['__usercaps'][10]);
    check('staff losing capability gets no alerts', array_column(Pam_Staff::staff_chats(), 'chat_id') === ['700']);
    $msg('703', 'سلام');
    check('chat of staff without capability auto-unlinked', Pam_Staff::linked_staff('703') === 0 && str_contains($api->last_to('703')['text'], 'برداشته شده'));
    $GLOBALS['__usercaps'][10] = ['zdp_manage_bookings' => true];
    check('capability check: role cap or manage_options', Pam_Staff::can_receive(7) && Pam_Staff::can_receive(8) && !Pam_Staff::can_receive(9));

    $msg('700', '📅 رزرو نوبت');
    check('staff chat never enters client booking flow', (Pam_Store::$sessions['700']['step'] ?? '') === '' && str_contains($api->last_to('700')['text'], 'گفتگوی پذیرش'));

    // ───── ۲. رزرو از بله → هشدار، رسید → عکس، تأیید/رد ─────
    $grid_open = function (string $type, string $time) use ($bk) {
        foreach ($bk->get_booking_grid(14, $type)['days'] as $d) {
            if (($d['slots'][$time] ?? '') === 'open' && $d['date'] > (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->modify('+2 days')->format('Y-m-d')) { return $d['date']; }
        }
        return '';
    };
    $D = $grid_open('in_person', '10:00');
    $cb('900', 's:' . $SVC);
    $cb('900', 'd:' . $D);
    $cb('900', 't:10:00');
    check('in-person service: no online-app question', Pam_Store::$sessions['900']['step'] === 'confirm');
    $api->sent = [];
    $cb('900', 'ok:1');
    $A = (int) $wpdb->get_var("SELECT MAX(id) FROM wp_zdp_bookings");
    check('bot booking created through core with source bale', $A > 0 && $row($A)->booking_source === 'bale' && $row($A)->status === 'در انتظار تایید واریز');
    $alert = $api->last_to('700');
    check('staff alert: new booking with service, Jalali date/time, source, amount, first name only',
        str_contains($alert['text'], '🆕 نوبت تازه') && str_contains($alert['text'], 'مشاوره فردی حضوری') && str_contains($alert['text'], 'ساعت ۱۰:۰۰')
        && str_contains($alert['text'], 'ربات بله') && str_contains($alert['text'], '۱٬۸۰۰٬۰۰۰ تومان') && str_contains($alert['text'], 'سارا') && !str_contains($alert['text'], 'احمدی')
        && !preg_match('/\d{4}-\d{2}-\d{2}/', $alert['text']));
    check('unpaid new-booking alert: no ✅/❌ buttons, deadline line instead (1.22.1)', $cbs($alert['markup']) === [] && str_contains($alert['text'], '⏳ منتظر واریز — مهلت تا '));
    check('non-staff chats get no staff alert', !array_filter($api->sent, fn ($m) => $m['chat'] !== '700' && $m['chat'] !== '900'));

    $api->file = $jpeg;
    $msg('900', '', ['photo' => [['file_id' => 'big']]]);
    $ph = end($api->photos);
    check('receipt alert sent as private photo (sendPhoto bytes) with caption + buttons',
        $ph && $ph['chat'] === '700' && $ph['bytes'] === strlen($jpeg) && $ph['mime'] === 'image/jpeg' && str_contains($ph['caption'], '🧾 رسید تازه') && $cbs($ph['markup']) === ['sa:b:' . $A, 'sr:b:' . $A]);
    $rc = R::pending_for_booking($A);
    check('receipt stored under private zdp-receipts', $rc && str_starts_with((string) $rc->file_path, 'zdp-receipts/'));
    check('private_receipt_bytes refuses paths outside zdp-receipts', Pam_Staff::private_receipt_bytes('../../etc/passwd') === ['', ''] && Pam_Staff::private_receipt_bytes((string) $rc->file_path)[1] === 'image/jpeg');

    $cb('900', 'sa:b:' . $A);
    check('client pressing staff button refused, booking unchanged', str_contains($api->last_to('900')['text'], 'فقط برای گفتگوی پذیرش') && $row($A)->status === 'در انتظار تایید واریز');

    $GLOBALS['__uid'] = 0;
    $before_log = count($log($A));
    $api->sent  = [];
    $cb('700', 'sa:b:' . $A);
    $ra = $row($A);
    check('staff approve: receipt accepted + booking confirmed (same path as admin)', $ra->status === 'تایید شده' && $ra->booking_state === S::CONFIRMED && $ra->payment_state === S::PAY_PAID && R::get((int) $rc->id)->status === R::ACCEPTED);
    $new_logs = array_slice($log($A), $before_log);
    check('state log: source reception + actor_id of staff', $new_logs && !array_filter($new_logs, fn ($l) => $l->source !== 'reception' || (int) $l->actor_id !== 7));
    check('receipt reviewed_by = staff', (int) R::get((int) $rc->id)->reviewed_by === 7);
    check('current user restored after staff action', get_current_user_id() === 0);
    check('client told booking confirmed', str_contains($api->last_to('900')['text'], 'تأیید شد'));
    check('staff chats told who handled it', str_contains($api->last_to('700')['text'], 'توسط کاربر 7'));
    $n_logs = count($log($A));
    $cb('700', 'sa:b:' . $A);
    check('second approve press: already handled, nothing changes', str_contains($api->last_to('700')['text'], 'قبلاً رسیدگی شده') && count($log($A)) === $n_logs);
    $cb('700', 'sr:b:' . $A);
    check('reject after approve: already handled', str_contains($api->last_to('700')['text'], 'قبلاً رسیدگی شده') && (Pam_Store::$sessions['700']['step'] ?? '') !== 'staff_reject');

    // ردِ رسید از بله (مراجع 43)
    $D2 = $grid_open('in_person', '12:00');
    $r43 = $bk->create_booking_internal(43, ['service_id' => $SVC, 'booking_date' => $D2, 'booking_time' => '12:00', 'full_name' => 'علی رضایی']);
    $B = (int) $r43['data']['booking_id'];
    $cb('700', 'sa:b:' . $B);
    check('approve without payment/receipt refused with explanation', str_contains($api->last_to('700')['text'], 'هنوز پرداخت نشده') && $row($B)->status === 'در انتظار تایید واریز');
    $cb('700', 'sr:b:' . $B);
    check('reject without pending receipt refused', str_contains($api->last_to('700')['text'], 'رسید در انتظار بررسی ندارد'));
    $msg('901', '', ['photo' => [['file_id' => 'x']]]);
    $rcB = R::pending_for_booking($B);
    $cb('700', 'sr:b:' . $B);
    check('reject asks for reason', Pam_Store::$sessions['700']['step'] === 'staff_reject' && str_contains($api->last_to('700')['text'], 'دلیل رد'));
    $msg('700', 'ab');
    check('reason < 3 chars re-asked, nothing rejected', Pam_Store::$sessions['700']['step'] === 'staff_reject' && R::get((int) $rcB->id)->status === R::PENDING);
    $GLOBALS['__usercaps'][7] = [];
    $cb('700', 'sa:b:' . $B);
    check('capability re-checked on every press (removed cap → refused)', str_contains($api->last_to('700')['text'], 'فقط برای گفتگوی پذیرش') && R::get((int) $rcB->id)->status === R::PENDING);
    $GLOBALS['__usercaps'][7] = ['zdp_manage_bookings' => true];
    check('action helpers re-check capability server-side', !Pam_Staff::reject_booking(9, $B, 'دلیل آزمون')['ok'] && !Pam_Staff::approve_booking(9, $B)['ok'] && R::get((int) $rcB->id)->status === R::PENDING);
    $cb('700', 'sr:b:' . $B);
    $msg('700', '/cancel');
    check('/cancel leaves reject step without change', (Pam_Store::$sessions['700']['step'] ?? '') === '' && R::get((int) $rcB->id)->status === R::PENDING);
    $cb('700', 'sr:b:' . $B);
    $lb = count($log($B));
    $msg('700', 'مبلغ ناقص است');
    $rb = $row($B);
    check('reject applies admin rejection path (receipt rejected, back to pending payment)', R::get((int) $rcB->id)->status === R::REJECTED && R::get((int) $rcB->id)->rejection_reason === 'مبلغ ناقص است'
        && $rb->booking_state === S::PENDING_PAYMENT && $rb->payment_state === S::PAY_RECEIPT_REJECTED && (string) $rb->receipt_path === '');
    check('reject log: source reception + actor 7', !array_filter(array_slice($log($B), $lb), fn ($l) => $l->source !== 'reception' || (int) $l->actor_id !== 7));
    check('client gets rejection reason in Bale', str_contains($api->last_to('901')['text'], 'دلیل: مبلغ ناقص است'));
    $cb('700', 'sr:b:' . $B);
    check('second reject press: nothing pending', str_contains($api->last_to('700')['text'], 'رسید در انتظار بررسی ندارد'));

    // هشدارهای دیگر
    Pam_Staff::on_wallet_paid('booking', $B, 1800000);
    check('Bale wallet payment alert (approve only)', str_contains($api->last_to('700')['text'], '👛 پرداخت کیف پول بله') && $cbs($api->last_to('700')['markup']) === ['sa:b:' . $B]);
    $msg('901', '☎️ پیام به پذیرش');
    $msg('901', 'درباره‌ی مشکل خواب و اضطرابم سؤال دارم');
    $al = $api->last_to('700')['text'];
    check('client message alert: first name + channel, never the message text', str_contains($al, '✉️ پیام تازه از علی') && str_contains($al, 'بازوی بله') && !str_contains($al, 'اضطراب') && !str_contains($al, 'رضایی'));

    // ───── ۳. جابه‌جایی نوبت ─────
    $near = (new DateTimeImmutable('now', $tz))->modify('+5 hours');
    $N = $insert(['booking_date' => $near->format('Y-m-d'), 'booking_time' => $near->format('H') . ':00', 'user_id' => 42]);
    $P = $insert(['booking_date' => $day(6), 'booking_time' => '18:00', 'user_id' => 42, 'status' => 'در انتظار تایید واریز']);
    $api->sent = [];
    $msg('900', '🔎 پیگیری نوبت');
    $tr = $api->last_to('900');
    $ids = $cbs($tr['markup']);
    check('«نوبت‌های من»: confirmed booking >24h away shows 🔁 جابه‌جایی', in_array('rs:' . $A, $ids, true));
    check('inside 24h: no button, text says contact reception', !in_array('rs:' . $N, $ids, true) && str_contains($tr['text'], 'کمتر از ۲۴ ساعت به جلسه مانده'));
    check('unpaid booking not reschedulable', !in_array('rs:' . $P, $ids, true));
    check('no cancel button for clients', !array_filter($ids, fn ($c) => str_contains($c, 'cancel') || str_starts_with($c, 'c:')) && !preg_grep('/لغو/u', array_merge(...array_map(fn ($r) => array_column($r, 'text'), (array) ($tr['markup']['inline_keyboard'] ?? [])))));

    $cb('900', 'rs:' . $N);
    check('reschedule inside 24h refused', str_contains($api->last_to('900')['text'], 'کمتر از ۲۴ ساعت') && $row($N)->reschedule_count == 0);
    $old_date = $row($A)->booking_date;
    $cb('900', 'rs:' . $A);
    $days = $cbs($api->last_to('900')['markup']);
    check('day picker from booking grid (rd:)', $days && str_starts_with($days[0], 'rd:'));
    $target = '';
    foreach ($bk->reschedule_open_slots($row($A)) as $d => $times) { if ($d !== $old_date && in_array('11:00', $times, true)) { $target = $d; break; } }
    $cb('900', 'rd:' . $target);
    check('time picker shows only open slots', in_array('rt:11:00', $cbs($api->last_to('900')['markup']), true));
    $cb('900', 'rt:11:00');
    $receipts_before = count(R::for_booking($A));
    $api->sent = [];
    $cb('900', 'rk:1');
    $ra = $row($A);
    check('reschedule applied: new slot, count=1, same price/status/state', $ra->booking_date === $target && substr($ra->booking_time, 0, 5) === '11:00' && (int) $ra->reschedule_count === 1
        && $ra->price === '1800000' && $ra->status === 'تایید شده' && $ra->booking_state === S::CONFIRMED && $ra->payment_state === S::PAY_PAID);
    check('payment/receipts kept', count(R::for_booking($A)) === $receipts_before);
    check('old slot freed', !in_array('10:00', array_map(fn ($t) => substr((string) $t, 0, 5), $bk->get_booked_slots($old_date)), true));
    $lastlog = $log($A)[count($log($A)) - 1];
    check('reschedule logged (source client, actor = client)', $lastlog->source === 'client' && (int) $lastlog->actor_id === 42 && str_contains($lastlog->reason, 'جابه‌جایی'));
    check('reception alerted about reschedule', str_contains($api->last_to('700')['text'], '🔁 جابه‌جایی نوبت توسط مراجع'));
    check('client confirmation', str_contains($api->last_to('900')['text'], 'منتقل شد'));
    $cb('900', 'rs:' . $A);
    check('second reschedule refused (once per booking)', str_contains($api->last_to('900')['text'], 'یک‌بار جابه‌جا شده'));
    $C = $insert(['booking_date' => $day(5), 'booking_time' => '16:00', 'user_id' => 42]);
    $taken = $insert(['booking_date' => $day(5), 'booking_time' => '17:00', 'user_id' => 43]);
    $r = $bk->reschedule_booking($C, 42, $day(5), '17:00');
    check('cannot move into a taken slot', !$r['success'] && str_contains($r['message'], 'آزاد نیست') && (int) $row($C)->reschedule_count === 0);
    check("cannot reschedule someone else's booking", !$bk->reschedule_booking($C, 43, $day(5), '19:00')['success']);
    check('reschedule_booking keeps the slot lock (GET_LOCK)', str_contains(file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-booking.php'), "\$lock_name = 'zdp_slot_' . md5(\$date . '_' . \$time);\n        if ((int) \$wpdb->get_var(\$wpdb->prepare('SELECT GET_LOCK(%s, 5)', \$lock_name)) !== 1)"));

    // ───── ۴. یادآوری ۲۴ و ۲ ساعته ─────
    $at = (new DateTimeImmutable('now', $tz))->modify('+23 hours');
    $R1 = $insert(['booking_date' => $at->format('Y-m-d'), 'booking_time' => $at->format('H:i'), 'user_id' => 42, 'service_name' => 'مشاوره آنلاین', 'online_app' => 'whatsapp']);
    $R2 = $insert(['booking_date' => $at->format('Y-m-d'), 'booking_time' => $at->format('H:i'), 'user_id' => 55]); // بدون گفتگوی متصل
    $R3 = $insert(['booking_date' => $at->format('Y-m-d'), 'booking_time' => $at->format('H:i'), 'user_id' => 42, 'status' => 'در انتظار تایید واریز']);
    $wpdb->update('wp_zdp_bookings', ['bale_reminder_24h_at' => gmdate('Y-m-d H:i:s'), 'bale_reminder_2h_at' => gmdate('Y-m-d H:i:s')], ['id' => $N]);
    $api->sent = [];
    $run = Pam_Reminders::run();
    check('24h reminder sent once to linked client (confirmed only)', in_array($R1, $run['24h'], true) && !in_array($R2, $run['24h'], true) && !in_array($R3, $run['24h'], true) && !in_array($N, $run['24h'], true) && !in_array($R1, $run['2h'], true));
    $rem = $api->last_to('900')['text'];
    check('online reminder says clinic will call on chosen app', str_contains($rem, '⏰ یادآوری') && str_contains($rem, 'از طریق «واتساپ» با شما تماس می‌گیرد'));
    check('unlinked client not reminded and not marked', $row($R2)->bale_reminder_24h_at === null);
    check('unpaid booking not reminded', $row($R3)->bale_reminder_24h_at === null);
    check('second run sends nothing', Pam_Reminders::run() === ['24h' => [], '2h' => []]);
    $later = time() + 22 * 3600 - 60;
    $run2 = Pam_Reminders::run($later);
    check('2h reminder sent once', in_array($R1, $run2['2h'], true) && !in_array($R1, Pam_Reminders::run($later + 60)['2h'], true));
    check('2h reminder text', str_contains($api->last_to('900')['text'], 'حدود ۲ ساعت دیگر'));
    check('SMS reminder column untouched', $row($R1)->reminder_sent_at === null);
    $wpdb->update('wp_zdp_bookings', ['online_app' => ''], ['id' => $R1]);
    check('online session without app: clinic will call', str_contains(Pam_Bot::reminder_text($row($R1), '24h'), 'کلینیک در زمان جلسه با شما تماس می‌گیرد'));
    check('in-person reminder', str_contains(Pam_Bot::reminder_text($row($C), '24h'), 'در کلینیک حاضر باشید'));
    check('reschedule clears Bale reminder stamps', (function () use ($wpdb, $bk, $row, $day, $insert) {
        $id = $insert(['booking_date' => $day(4), 'booking_time' => '13:00', 'user_id' => 43, 'bale_reminder_24h_at' => gmdate('Y-m-d H:i:s')]);
        $open = $bk->reschedule_open_slots($row($id));
        foreach ($open as $d => $ts) { if ($ts) { $bk->reschedule_booking($id, 43, $d, $ts[0]); break; } }
        return $row($id)->bale_reminder_24h_at === null && (int) $row($id)->reschedule_count === 1;
    })());

    // انتخاب برنامه‌ی جلسه‌ی آنلاین در ربات
    $Don = $grid_open('online', '14:00');
    $cb('900', 's:svc_on');
    $cb('900', 'd:' . $Don);
    $cb('900', 't:14:00');
    $q = $api->last_to('900');
    check('online booking asks «جلسه‌ی آنلاین از طریق کدام برنامه؟» with بله/واتساپ', str_contains($q['text'], 'جلسه‌ی آنلاین از طریق کدام برنامه؟') && $cbs($q['markup']) === ['app:bale', 'app:whatsapp', 'x']);
    $cb('900', 'app:telegram');
    check('unknown app rejected', empty(Pam_Store::$sessions['900']['data']['online_app']));
    $cb('900', 's:svc_on');
    $cb('900', 'd:' . $Don);
    $cb('900', 't:14:00');
    $cb('900', 'app:bale');
    check('summary shows chosen app', str_contains($api->last_to('900')['text'], 'تماس جلسه از طریق: بله'));
    $cb('900', 'ok:1');
    $O = (int) $wpdb->get_var("SELECT MAX(id) FROM wp_zdp_bookings WHERE user_id = 42");
    check('online_app stored on booking', $row($O)->online_app === 'bale' && $row($O)->service_name === 'مشاوره آنلاین');
    check('online_app whitelisted in core', (function () use ($bk, $wpdb, $day, $clear_rl) { $clear_rl(); update_option('zdp_max_unpaid_bookings_per_client', 0); $r = $bk->create_booking_internal(77, ['service_id' => 'svc_on', 'booking_date' => $day(9), 'booking_time' => '09:00', 'full_name' => 'x y', 'online_app' => 'skype', 'booking_source' => 'evil']); delete_option('zdp_max_unpaid_bookings_per_client'); $b = $bk->get_booking((int) $r['data']['booking_id']); return $b->online_app === '' && $b->booking_source === 'site'; })());

    // ───── ۷. سقف نوبت پرداخت‌نشده ─────
    $cb('900', 's:' . $SVC);
    $cb('900', 'd:' . $day(8));
    $cb('900', 't:09:00');
    $api->sent = [];
    $cb('900', 'ok:1');
    $cap = $api->last_to('900');
    check('cap refusal shows cap message, not the day picker', str_contains($cap['text'], 'نوبت پرداخت‌نشده') && !str_contains($cap['text'], 'مرحله ۲') && (Pam_Store::$sessions['900']['step'] ?? '') === '');
    check('cap refusal offers pay/receipt for existing unpaid booking', in_array('m:receipt', $cbs($cap['markup']), true) && str_contains($cap['text'], 'مشاوره آنلاین'));
    update_option('pam_wallet_enabled', 1);
    update_option('pam_wallet_test_mode', 1);
    $cb('900', 's:' . $SVC);
    $cb('900', 'd:' . $day(8));
    $cb('900', 't:09:00');
    $cb('900', 'ok:1');
    check('cap refusal offers Bale wallet when enabled', in_array('wpay:' . $O, $cbs($api->last_to('900')['markup']), true));
    delete_option('pam_wallet_enabled');

    // ───── ۵. نظرسنجی بعد از جلسه ─────
    $api->sent = [];
    $bk->update_status($A, 'انجام شده');
    $sv = $api->last_to('900');
    check('completed → survey 1–5 + «📅 رزرو جلسه‌ی بعد»', str_contains($sv['text'], 'از ۱ تا ۵') && $cbs($sv['markup']) === ['sv:' . $A . ':1', 'sv:' . $A . ':2', 'sv:' . $A . ':3', 'sv:' . $A . ':4', 'sv:' . $A . ':5', 'm:book']);
    check('survey_sent_at stamped', $row($A)->survey_sent_at !== null);
    $n = count($api->sent);
    $bk->update_status($A, 'تایید شده');
    $bk->update_status($A, 'انجام شده');
    check('survey sent only once per booking', count(array_filter(array_slice($api->sent, $n), fn ($m) => str_contains($m['text'], 'از ۱ تا ۵'))) === 0);
    $cb('900', 'sv:' . $C . ':5');
    check('survey for non-completed booking rejected', str_contains($api->last_to('900')['text'], 'معتبر نیست'));
    $cb('901', 'sv:' . $A . ':5');
    check("survey for someone else's booking rejected", str_contains($api->last_to('901')['text'], 'معتبر نیست'));
    $cb('900', 'sv:' . $A . ':5');
    $srow = $wpdb->get_row('SELECT * FROM wp_zdp_surveys ORDER BY id DESC LIMIT 1');
    check('rating stored in existing surveys table (نظرسنجی tab)', $srow && (int) $srow->rating === 5 && (int) $srow->approved === 0 && str_contains((string) $srow->extra_answers, 'بله'));
    check('survey stays anonymous (no user/booking column)', !in_array('user_id', array_column($wpdb->pdo->query('PRAGMA table_info(wp_zdp_surveys)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true));
    $msg('900', 'خیلی خوب بود، ممنون');
    check('optional comment saved on same survey row', (string) $wpdb->get_var('SELECT suggestions FROM wp_zdp_surveys WHERE id = ' . (int) $srow->id) === 'خیلی خوب بود، ممنون');
    $cb('900', 'sv:' . $A . ':1');
    check('second rating refused (once)', str_contains($api->last_to('900')['text'], 'قبلاً ثبت شده') && (int) $wpdb->get_var('SELECT COUNT(*) FROM wp_zdp_surveys') === 1);

    // ───── ۶. خرید بسته در بازو ─────
    update_option('zdp_payment_method', 'zarinpal');
    $msg('900', '/packages');
    $pk_ids = $cbs($api->last_to('900')['markup']);
    check('packages list has in-bot buy buttons per service', in_array('pks:' . $SVC, $pk_ids, true));
    $cb('900', 'pks:' . $SVC);
    $offers = $cbs($api->last_to('900')['markup']);
    // ۱.۲۴.۱: مبلغ‌ها و متن کامل در پیام؛ دکمه‌ها کوتاه (≤ ۳۲ نویسه) تا روی گوشی بریده نشوند.
    check('offers listed with amounts (pko:)', $offers && str_starts_with($offers[0], 'pko:') && str_contains($api->last_to('900')['text'], 'تومان')
        && mb_strlen($api->last_to('900')['markup']['inline_keyboard'][0][0]['text']) <= 32 && str_starts_with($api->last_to('900')['markup']['inline_keyboard'][0][0]['text'], '🎁'));
    $total = (int) substr($offers[0], 4);
    $cb('900', 'pko:' . $total);
    check('purchase summary + confirm', in_array('pky:' . $total, $cbs($api->last_to('900')['markup']), true));
    $api->sent = [];
    $cb('900', 'pky:' . $total);
    $pkg = $wpdb->get_row('SELECT * FROM wp_zdp_packages WHERE user_id = 42 ORDER BY id DESC LIMIT 1');
    check('package created via Packages::create_purchase, manual even when site uses gateway', $pkg && $pkg->status === 'pending_receipt' && $pkg->payment_method === 'manual');
    $pm = $api->last_to('900')['text'];
    check('all manual cards shown', str_contains($pm, '6037-9917-9825-5760') && str_contains($pm, '5041-7212-2243-4780'));
    check('awaiting package receipt in session', (int) (Pam_Store::$sessions['900']['data']['receipt_package'] ?? 0) === (int) $pkg->id);
    check('reception alerted about package request', str_contains($api->last_to('700')['text'], '🎁 درخواست خرید بسته') && in_array('sr:p:' . $pkg->id, $cbs($api->last_to('700')['markup']), true));
    $cb('700', 'sa:p:' . $pkg->id);
    check('package approve before receipt refused', str_contains($api->last_to('700')['text'], 'هنوز رسید'));
    $api->file = $jpeg;
    $msg('900', '', ['photo' => [['file_id' => 'p']]]);
    $pkg = $wpdb->get_row('SELECT * FROM wp_zdp_packages WHERE id = ' . (int) $pkg->id);
    check('package receipt stored privately (zdp-receipts/packages) and file exists', str_starts_with((string) $pkg->receipt_path, 'zdp-receipts/packages/') && is_file($GLOBALS['__uploads'] . '/' . $pkg->receipt_path));
    check('client told: pending reception approval', str_contains($api->last_to('900')['text'], 'رسید بسته دریافت شد'));
    $ph = end($api->photos);
    check('package receipt photo alert to reception', $ph['chat'] === '700' && str_contains($ph['caption'], 'رسید خرید بسته') && $cbs($ph['markup']) === ['sa:p:' . $pkg->id, 'sr:p:' . $pkg->id]);
    $cb('900', 'pks:' . $SVC);
    $cb('900', 'pko:' . $total);
    $cb('900', 'pky:' . $total);
    check('second pending package refused by existing purchase logic', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_zdp_packages WHERE user_id = 42") === 1);
    $cb('700', 'sa:p:' . $pkg->id);
    check('reception approves package from Bale (activated)', $wpdb->get_var('SELECT status FROM wp_zdp_packages WHERE id = ' . (int) $pkg->id) === 'active' && str_contains($api->last_to('900')['text'], 'فعال شد'));
    $cb('700', 'sa:p:' . $pkg->id);
    check('second package approve: already handled', str_contains($api->last_to('700')['text'], 'قبلاً رسیدگی شده'));
    $cb('901', 'pks:' . $SVC);
    $cb('901', 'pko:' . $total);
    $cb('901', 'pky:' . $total);
    $pk2 = (int) $wpdb->get_var('SELECT id FROM wp_zdp_packages WHERE user_id = 43');
    $cb('700', 'sr:p:' . $pk2);
    $msg('700', 'کارت اشتباه');
    check('package reject from Bale with reason → rejected + client told', $wpdb->get_var("SELECT status FROM wp_zdp_packages WHERE id = $pk2") === 'rejected' && str_contains($api->last_to('901')['text'], 'دلیل: کارت اشتباه'));
    update_option('zdp_payment_method', 'manual');

    // ───── ۶ب. پاسخ پذیرش ─────
    $wpdb->insert('wp_zdp_messages', ['user_id' => 42, 'message_text' => '[بله] سؤال', 'status' => 'خوانده نشده', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $mid = (int) $wpdb->insert_id;
    $api->sent = [];
    $zdp->messages()->reply($mid, 'سلام، ساعت ۵ خالی است');
    check('admin reply delivered to linked Bale chat with prefix', $api->last_to('900')['text'] === "پاسخ پذیرش:\nسلام، ساعت ۵ خالی است");
    $zdp->messages()->reply($mid, 'سلام، ساعت ۵ خالی است');
    check('identical resubmission not delivered twice', count($api->to('900')) === 1);
    $wpdb->insert('wp_zdp_messages', ['user_id' => 55, 'message_text' => 'x', 'status' => 'خوانده نشده', 'created_at' => gmdate('Y-m-d H:i:s')]);
    $zdp->messages()->reply((int) $wpdb->insert_id, 'پاسخ');
    check('unlinked client: nothing sent to Bale', count($api->sent) === 1);

    // ───── ۸. /unlink پذیرش و قید ۶۴ بایت ─────
    $msg('700', '/unlink');
    check('staff /unlink stops alerts', Pam_Staff::linked_staff('700') === 0 && Pam_Staff::broadcast('x') === 0);
    $all = [];
    foreach (array_merge($api->sent, $api->photos) as $m) { $all = array_merge($all, $cbs($m['markup'] ?? null)); }
    check('every callback_data ≤ 64 bytes', $all && !array_filter($all, fn ($c) => strlen($c) > 64));
    check('no token ever in audit log', !str_contains(serialize($GLOBALS['__audit'] ?? []), $tok));

    exec('rm -rf ' . escapeshellarg($GLOBALS['__uploads']));
    echo "\n{$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
