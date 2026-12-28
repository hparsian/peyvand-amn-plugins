<?php

declare(strict_types=1);

use ZoojDarman\ClientPortal\Booking;
use ZoojDarman\ClientPortal\Booking_Receipts;
use ZoojDarman\ClientPortal\Booking_State;
use ZoojDarman\ClientPortal\Plugin as ZdpPlugin;
use ZoojDarman\ClientPortal\Receipt_Access;
use ZoojDarman\ClientPortal\Reception_Role;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۲۲.۰ — هشدارهای پذیرش در بازوی بله.
 *
 * - کارکنان (zdp_manage_bookings یا manage_options، از جمله نقش «پذیرش») از
 *   پروفایل خودشان یا صفحه‌ی «ربات بله پیوند امن» یک لینک یک‌بارمصرف ۱۵ دقیقه‌ای
 *   (ble.ir/<bot>?start=staff_<token>) می‌گیرند و گفتگوی بله‌شان «گفتگوی پذیرش» می‌شود.
 *   توکن فقط به‌صورت هش در transient نگه داشته می‌شود و هرگز لاگ نمی‌شود.
 * - اتصال پذیرش در همان جدول pam_channel_links با کانال «bale_staff» است (بدون جدول تازه)؛
 *   اتصال مراجع (کانال bale) جداست و حساب کارکنان همچنان به‌عنوان مراجع وصل نمی‌شود.
 * - هشدارها: نوبت تازه، رسید تازه (عکس رسید با sendPhoto از ذخیره‌ی خصوصی)، پرداخت کیف پول
 *   بله، درخواست/رسید خرید بسته، پیام تازه‌ی مراجع، جابه‌جایی نوبت. در متن هشدار جز نام خدمت
 *   هیچ جزئیات درمانی و جز نام کوچک هیچ اطلاعات هویتی نمی‌آید؛ متن پیام مراجع هم نمی‌آید.
 * - دکمه‌های «✅ تأیید» / «❌ رد» همان مسیرهای پیشخوان را می‌روند (Booking_Receipts::accept/reject،
 *   Booking_State::reception_approve، Packages::activate/reject_pending)؛ هر فشار دوباره
 *   قابلیت کاربر و وضعیت فعلی را در سرور بررسی می‌کند و تاریخچه با منبع reception و actor_id
 *   همان کارمند ثبت می‌شود.
 *
 * ۱.۲۲.۱:
 * - هشدار پیام تازه دکمه‌ی «✉️ نمایش و پاسخ» (sm:<id>) دارد. فشار آن (با بررسی دوباره‌ی قابلیت)
 *   نام کوچک و متن پیام را فقط در همان گفتگوی پذیرش نشان می‌دهد و پاسخ را می‌خواهد (دست‌کم ۲ حرف،
 *   «انصراف» لغو). پاسخ از همان Messages::reply پیشخوان ثبت می‌شود (صندوق پنل + یک‌بار به بله‌ی
 *   مراجع با پیشوند «پاسخ پذیرش:» از هوک zdp_message_replied) و replied_by همان کارمند است.
 *   وضعیت «منتظر پاسخ» در ذخیره‌ی گفتگو با کلید کانال جدا (bale_staff) و انقضای ۳۰ دقیقه است.
 * - هشدار نوبت پرداخت‌نشده‌ی بی‌رسید دیگر دکمه‌ی تأیید/رد ندارد؛ به‌جای آن «⏳ منتظر واریز — مهلت تا …».
 */
final class Pam_Staff
{
    public const CHANNEL      = 'bale_staff';
    /** ۱.۲۴.۰ — گفتگوی پذیرش در تلگرام (همان جدول pam_channel_links). */
    public const TELEGRAM_CHANNEL = 'telegram_staff';
    public const START_PREFIX = 'staff_';
    public const TOKEN_TTL    = 900;
    private const TOKEN_KEY   = 'pam_stf_';
    /** ۱.۲۲.۱ — مرحله‌ی «منتظر متن پاسخ» در ذخیره‌ی گفتگو (کانال self::CHANNEL). */
    public const REPLY_STEP   = 'staff_msg_reply';
    public const REPLY_TTL    = 1800;
    public const REPLY_MIN    = 2;
    private const CANCEL_WORDS = ['/cancel', 'انصراف', '❌ انصراف'];

    /** @var array<string, Pam_Bale_Api|null> API هر کانال ربات ('bale' / 'telegram') */
    private static array $apis = [];

    /** برای آزمون‌ها (کانال بله). */
    public static function set_api(?Pam_Bale_Api $api): void
    {
        self::$apis[Pam_Bot::CHANNEL] = $api;
    }

    /** ۱.۲۴.۰ — برای آزمون‌ها (هر کانال). */
    public static function set_channel_api(string $bot_channel, ?Pam_Bale_Api $api): void
    {
        self::$apis[$bot_channel] = $api;
    }

    private static function api(): Pam_Bale_Api
    {
        return self::api_for(Pam_Bot::CHANNEL);
    }

    private static function api_for(string $bot_channel): Pam_Bale_Api
    {
        if (isset(self::$apis[$bot_channel])) {
            return self::$apis[$bot_channel];
        }
        if ($bot_channel === Pam_Bot::CHANNEL) {
            return self::$apis[$bot_channel] = new Pam_Bale_Api();
        }

        return Pam_Bot::channel_api($bot_channel);
    }

    /** ۱.۲۴.۰ — کلید کانال پذیرش برای کانال ربات: bale → bale_staff، telegram → telegram_staff. */
    public static function staff_channel(string $bot_channel): string
    {
        return $bot_channel === Pam_Bot::TELEGRAM ? self::TELEGRAM_CHANNEL : self::CHANNEL;
    }

    public static function boot(): void
    {
        add_action('show_user_profile', [self::class, 'render_profile_box']);
        add_action('admin_post_pam_staff_link', [self::class, 'handle_issue']);
        add_action('admin_post_pam_staff_revoke', [self::class, 'handle_revoke']);

        add_action('zdp_booking_created', [self::class, 'on_booking_created'], 30, 2);
        add_action('zdp_booking_receipt_recorded', [self::class, 'on_receipt_recorded'], 30, 4);
        add_action('pam_wallet_payment_recorded', [self::class, 'on_wallet_paid'], 30, 3);
        add_action('zdp_package_purchase_requested', [self::class, 'on_package_requested'], 30, 2);
        add_action('zdp_package_receipt_uploaded', [self::class, 'on_package_receipt'], 30, 2);
        add_action('zdp_client_message_received', [self::class, 'on_client_message'], 30, 3);
        add_action('zdp_booking_rescheduled', [self::class, 'on_rescheduled'], 30, 5);
    }

    /** ۱.۲۴.۰: دست‌کم یکی از کانال‌ها (بله یا تلگرام) روشن است. */
    public static function enabled(): bool
    {
        return Pam_Bot::enabled_channels() !== [];
    }

    /** فقط کارکنانی که نوبت‌ها را مدیریت می‌کنند (پذیرش یا مدیر). */
    public static function can_receive(int $user_id): bool
    {
        return $user_id > 0 && (user_can($user_id, Reception_Role::CAP) || user_can($user_id, 'manage_options'));
    }

    private static function log(string $action, array $ctx = []): void
    {
        if (function_exists('ZoojDarman\\ClientPortal\\audit_log')) {
            \ZoojDarman\ClientPortal\audit_log($action, $ctx);
        }
    }

    // ───────────────────────────── توکن اتصال ─────────────────────────────

    /** توکن یک‌بارمصرف ۱۵ دقیقه‌ای؛ فقط هش آن ذخیره می‌شود. '' اگر کاربر کارمند نیست. */
    public static function issue_token(int $user_id): string
    {
        if (!self::can_receive($user_id)) {
            return '';
        }
        $token = bin2hex(random_bytes(16));
        set_transient(self::TOKEN_KEY . hash('sha256', $token), ['uid' => $user_id, 'exp' => time() + self::TOKEN_TTL], self::TOKEN_TTL);
        self::log('bale_staff_link_code_issued', ['user_id' => $user_id]);

        return $token;
    }

    /** مصرف توکن (همیشه حذف می‌شود، حتی اگر منقضی باشد). شناسه‌ی کارمند یا ۰. */
    public static function consume_token(string $token): int
    {
        $token = strtolower(trim($token));
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return 0;
        }
        $key = self::TOKEN_KEY . hash('sha256', $token);
        $v   = get_transient($key);
        if (!is_array($v)) {
            return 0;
        }
        delete_transient($key);
        if ((int) ($v['exp'] ?? 0) < time()) {
            return 0;
        }
        $uid = (int) ($v['uid'] ?? 0);

        return self::can_receive($uid) ? $uid : 0;
    }

    public static function bot_username(): string
    {
        return class_exists('Pam_Wallet') ? Pam_Wallet::bot_username() : 'peyvandamn_bot';
    }

    public static function deep_link(string $token, string $bot_channel = 'bale'): string
    {
        if ($bot_channel === Pam_Bot::TELEGRAM) {
            $user = preg_replace('/[^A-Za-z0-9_]/', '', (string) get_option('pam_telegram_bot_username', ''));

            return $user === '' ? '' : 'https://t.me/' . rawurlencode($user) . '?start=' . self::START_PREFIX . $token;
        }

        return 'https://ble.ir/' . rawurlencode(self::bot_username()) . '?start=' . self::START_PREFIX . $token;
    }

    // ───────────────────────────── ذخیره‌ی اتصال ─────────────────────────────

    private static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'pam_channel_links';
    }

    public static function link(string $external_id, string $chat_id, int $user_id, string $channel = self::CHANNEL): void
    {
        global $wpdb;
        $t   = self::table();
        $now = gmdate('Y-m-d H:i:s');
        $id  = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE channel = %s AND external_id = %s", $channel, $external_id));
        $row = ['chat_id' => $chat_id, 'user_id' => $user_id, 'mobile' => '', 'verified_at' => $now, 'revoked_at' => null];
        if ($id > 0) {
            $wpdb->update($t, $row, ['id' => $id]);
        } else {
            $wpdb->insert($t, $row + ['channel' => $channel, 'external_id' => $external_id, 'created_at' => $now]);
        }
        self::log($channel === self::TELEGRAM_CHANNEL ? 'telegram_staff_chat_linked' : 'bale_staff_chat_linked', ['user_id' => $user_id]);
    }

    public static function unlink(string $external_id, string $channel = self::CHANNEL): bool
    {
        global $wpdb;
        $t = self::table();
        $n = (int) $wpdb->query($wpdb->prepare(
            "UPDATE $t SET revoked_at = %s WHERE channel = %s AND external_id = %s AND revoked_at IS NULL",
            gmdate('Y-m-d H:i:s'),
            $channel,
            $external_id
        ));

        return $n > 0;
    }

    public static function revoke_user(int $user_id): int
    {
        global $wpdb;
        $t = self::table();

        // ۱.۲۴.۰: اتصال‌های پذیرش هر دو کانال (بله و تلگرام).
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE $t SET revoked_at = %s WHERE channel IN (%s, %s) AND user_id = %d AND revoked_at IS NULL",
            gmdate('Y-m-d H:i:s'),
            self::CHANNEL,
            self::TELEGRAM_CHANNEL,
            $user_id
        ));
    }

    /** کارمندِ متصل به این حساب بله (بدون بررسی قابلیت). */
    public static function linked_staff(string $external_id, string $channel = self::CHANNEL): int
    {
        global $wpdb;
        $t = self::table();

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM $t WHERE channel = %s AND external_id = %s AND revoked_at IS NULL AND verified_at IS NOT NULL",
            $channel,
            $external_id
        ));
    }

    /** کارمندِ متصل که هنوز قابلیت دارد؛ وگرنه ۰. */
    public static function staff_user(string $external_id, string $channel = self::CHANNEL): int
    {
        $uid = self::linked_staff($external_id, $channel);

        return self::can_receive($uid) ? $uid : 0;
    }

    /** @return array<int, array{chat_id:string, user_id:int, verified_at:string}> اتصال‌های فعال */
    public static function links(string $channel = self::CHANNEL): array
    {
        global $wpdb;
        $t    = self::table();
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT chat_id, user_id, verified_at FROM $t WHERE channel = %s AND revoked_at IS NULL AND verified_at IS NOT NULL ORDER BY id ASC",
            $channel
        ));

        return array_map(static fn ($r) => ['chat_id' => (string) $r->chat_id, 'user_id' => (int) $r->user_id, 'verified_at' => (string) $r->verified_at], $rows);
    }

    /** گفتگوهای پذیرش که هشدار می‌گیرند (قابلیت هنگام ارسال دوباره بررسی می‌شود). */
    public static function staff_chats(string $channel = self::CHANNEL): array
    {
        return array_values(array_filter(self::links($channel), static fn ($l) => self::can_receive($l['user_id'])));
    }

    // ───────────────────────────── گفتگوی پذیرش ─────────────────────────────

    /**
     * پیام متنی از گفتگوی خصوصی؛ true اگر مربوط به پذیرش بود (لینک staff_ یا گفتگوی پذیرش).
     * گفتگوی پذیرش هرگز وارد جریان مراجع (رزرو، رسید، …) نمی‌شود.
     */
    public static function handle_message(Pam_Bale_Api $api, string $chat_id, string $from_id, string $text): bool
    {
        $bc = $api->channel();
        $sc = self::staff_channel($bc);
        if (str_starts_with($text, '/start ' . self::START_PREFIX)) {
            self::handle_link($api, $chat_id, $from_id, substr($text, 7 + strlen(self::START_PREFIX)));

            return true;
        }
        $staff = self::linked_staff($from_id, $sc);
        if ($staff <= 0) {
            return false;
        }
        if (!self::can_receive($staff)) {
            self::unlink($from_id, $sc);
            Pam_Store::save_session($bc, $chat_id, '', []);
            self::clear_reply($chat_id, $sc);
            $api->send($chat_id, 'دسترسی پذیرش این حساب برداشته شده است و اتصال این گفتگو قطع شد.');

            return true;
        }
        if ($text === '/unlink') {
            self::unlink($from_id, $sc);
            Pam_Store::save_session($bc, $chat_id, '', []);
            self::clear_reply($chat_id, $sc);
            self::log($bc === Pam_Bot::TELEGRAM ? 'telegram_staff_chat_unlinked' : 'bale_staff_chat_unlinked', ['user_id' => $staff]);
            $api->send($chat_id, 'اتصال این گفتگو به‌عنوان گفتگوی پذیرش قطع شد و دیگر هشداری نمی‌گیرد.');

            return true;
        }
        $session = Pam_Store::get_session($bc, $chat_id);
        if ($session['step'] === 'staff_reject') {
            if (in_array($text, self::CANCEL_WORDS, true)) {
                Pam_Store::save_session($bc, $chat_id, '', []);
                $api->send($chat_id, 'رد لغو شد؛ چیزی تغییر نکرد.');

                return true;
            }
            self::finish_reject($api, $chat_id, $staff, (array) $session['data'], $text);

            return true;
        }
        $pending = Pam_Store::get_session($sc, $chat_id);
        if ($pending['step'] === self::REPLY_STEP) {
            $data = (array) $pending['data'];
            if ((int) ($data['exp'] ?? 0) < time()) {
                self::clear_reply($chat_id, $sc);
                $api->send($chat_id, 'مهلت ۳۰ دقیقه‌ای نوشتن پاسخ تمام شد و چیزی ثبت نشد. برای پاسخ دوباره «✉️ نمایش و پاسخ» را بزنید.');

                return true;
            }
            if (in_array($text, self::CANCEL_WORDS, true)) {
                self::clear_reply($chat_id, $sc);
                $api->send($chat_id, 'پاسخ لغو شد؛ چیزی برای مراجع فرستاده نشد.');

                return true;
            }
            self::finish_reply($api, $chat_id, $staff, (int) ($data['id'] ?? 0), $text);

            return true;
        }
        $api->send($chat_id, self::help_text($api->channel()));

        return true;
    }

    /** ۱.۲۴.۱ — در تلگرام بدون اشاره به کیف پول بله. */
    public static function help_text(string $bot_channel = 'bale'): string
    {
        return "این گفتگو «گفتگوی پذیرش» کلینیک است.\n"
            . '• هشدار نوبت تازه، رسید، ' . ($bot_channel === Pam_Bot::TELEGRAM ? 'پرداخت' : 'پرداخت کیف پول') . "، خرید بسته، جابه‌جایی نوبت و پیام تازه‌ی مراجع اینجا می‌آید.\n"
            . "• «✅ تأیید» و «❌ رد» زیر هر هشدار همان کار پیشخوان را انجام می‌دهند.\n"
            . "• «✉️ نمایش و پاسخ» زیر هشدار پیام: متن پیام را همین‌جا می‌بینید و پاسخ‌تان مثل پاسخ پیشخوان برای مراجع می‌رود.\n"
            . "• /unlink: قطع اتصال این گفتگو.";
    }

    private static function handle_link(Pam_Bale_Api $api, string $chat_id, string $from_id, string $token): void
    {
        $bc = $api->channel();
        if (Pam_Store::linked_user($bc, $from_id) > 0) {
            $api->send($chat_id, 'این حساب ' . $api->label() . ' به‌عنوان مراجع متصل است. برای اتصال گفتگوی پذیرش، از یک حساب ' . $api->label() . '‌ی دیگر استفاده کنید یا اول /unlink را بزنید.');

            return;
        }
        $uid = self::consume_token($token);
        if ($uid <= 0) {
            self::log('bale_staff_link_refused', []);
            $api->send($chat_id, 'لینک اتصال پذیرش نامعتبر، مصرف‌شده یا منقضی است. از پروفایل خود در پیشخوان لینک تازه بگیرید.');

            return;
        }
        self::link($from_id, $chat_id, $uid, self::staff_channel($bc));
        Pam_Store::save_session($bc, $chat_id, '', []);
        $api->send($chat_id, "✅ این گفتگو به‌عنوان گفتگوی پذیرش متصل شد.\n\n" . self::help_text($api->channel()));
    }

    /** دکمه‌های sa:/sr: (تأیید/رد) و sm: (۱.۲۲.۱، نمایش و پاسخ پیام) از هشدارها. */
    public static function handle_callback(Pam_Bale_Api $api, string $chat_id, string $from_id, string $kind, string $value): void
    {
        $bc    = $api->channel();
        $sc    = self::staff_channel($bc);
        $staff = self::staff_user($from_id, $sc);
        if ($staff <= 0) {
            $api->send($chat_id, 'این دکمه فقط برای گفتگوی پذیرشِ متصل است.');

            return;
        }
        if ($kind === 'sm') {
            self::show_message($api, $chat_id, $staff, (int) $value);

            return;
        }
        [$what, $id] = array_pad(explode(':', $value, 2), 2, '');
        $id = (int) $id;
        if (!in_array($what, ['b', 'p'], true) || $id <= 0) {
            return;
        }
        if ($kind === 'sa') {
            $r = $what === 'b' ? self::approve_booking($staff, $id) : self::approve_package($staff, $id);
            self::report($api, $chat_id, $staff, $r);

            return;
        }
        $block = $what === 'b' ? self::booking_reject_block($id) : self::package_reject_block($id);
        if ($block !== '') {
            $api->send($chat_id, $block);

            return;
        }
        self::clear_reply($chat_id, $sc); // یک کار در انتظار در هر لحظه
        Pam_Store::save_session($bc, $chat_id, 'staff_reject', ['k' => $what, 'id' => $id]);
        $api->send($chat_id, ($what === 'b' ? 'رد رسید نوبت شماره ' : 'رد بسته‌ی شماره ') . self::fa((string) $id)
            . "\nدلیل رد را بنویسید (دست‌کم ۳ حرف؛ برای مراجع فرستاده می‌شود). برای انصراف /cancel");
    }

    private static function finish_reject(Pam_Bale_Api $api, string $chat_id, int $staff, array $data, string $text): void
    {
        $reason = trim(sanitize_textarea_field($text));
        if (mb_strlen($reason) < 3) {
            $api->send($chat_id, 'دلیل رد را بنویسید (دست‌کم ۳ حرف). برای انصراف /cancel');

            return;
        }
        Pam_Store::save_session($api->channel(), $chat_id, '', []);
        $id = (int) ($data['id'] ?? 0);
        $r  = ($data['k'] ?? '') === 'p' ? self::reject_package($staff, $id, $reason) : self::reject_booking($staff, $id, $reason);
        self::report($api, $chat_id, $staff, $r);
    }

    // ───────────────────────────── ۱.۲۲.۱: نمایش و پاسخ پیام ─────────────────────────────

    private static function clear_reply(string $chat_id, string $sc = self::CHANNEL): void
    {
        $cur = Pam_Store::get_session($sc, $chat_id);
        if ($cur['step'] !== '' || $cur['data'] !== []) {
            Pam_Store::save_session($sc, $chat_id, '', []);
        }
    }

    private static function messages(): ?object
    {
        $plugin = ZdpPlugin::instance();

        return method_exists($plugin, 'messages') ? $plugin->messages() : null;
    }

    /** پیام مراجع (نام کوچک + متن) فقط در همین گفتگوی پذیرش؛ بعد متن پاسخ را می‌خواهد. */
    private static function show_message(Pam_Bale_Api $api, string $chat_id, int $staff, int $msg_id): void
    {
        $ms = self::messages();
        $m  = ($ms && $msg_id > 0) ? $ms->get_message($msg_id) : null;
        if (!$m) {
            $api->send($chat_id, 'پیام پیدا نشد.');

            return;
        }
        $lines = ['✉️ پیام شماره ' . self::fa((string) $msg_id) . ' از ' . self::first_name((int) $m->user_id) . ':', (string) $m->message_text];
        if (trim((string) ($m->admin_reply ?? '')) !== '') {
            $meta    = \ZoojDarman\ClientPortal\Messages::reply_meta_label($m);
            $lines[] = '';
            $lines[] = '↩️ این پیام قبلاً پاسخ داده شده' . ($meta !== '' ? ' (' . $meta . ')' : '') . ':';
            $lines[] = (string) $m->admin_reply;
            $lines[] = 'پاسخ تازه جای پاسخ فعلی را می‌گیرد (مثل پیشخوان).';
        }
        $lines[] = '';
        $lines[] = 'پاسخ خود را بنویسید (دست‌کم ' . self::fa((string) self::REPLY_MIN) . ' حرف؛ برای مراجع در پنل و گفتگوهای متصلش فرستاده می‌شود). برای انصراف «انصراف» را بفرستید. مهلت: ۳۰ دقیقه.';
        Pam_Store::save_session($api->channel(), $chat_id, '', []); // ردِ در انتظار کنار گذاشته می‌شود
        Pam_Store::save_session(self::staff_channel($api->channel()), $chat_id, self::REPLY_STEP, ['id' => $msg_id, 'exp' => time() + self::REPLY_TTL]);
        self::log('bale_staff_message_viewed', ['user_id' => $staff, 'msg_id' => $msg_id]);
        $api->send($chat_id, implode("\n", $lines));
    }

    private static function finish_reply(Pam_Bale_Api $api, string $chat_id, int $staff, int $msg_id, string $text): void
    {
        $reply = trim(sanitize_textarea_field($text));
        if (mb_strlen($reply) < self::REPLY_MIN) {
            $api->send($chat_id, 'پاسخ را بنویسید (دست‌کم ' . self::fa((string) self::REPLY_MIN) . ' حرف). برای انصراف «انصراف».');

            return;
        }
        self::clear_reply($chat_id, self::staff_channel($api->channel()));
        self::report($api, $chat_id, $staff, self::reply_message($staff, $msg_id, $reply));
    }

    /**
     * پاسخ به پیام مراجع از بله به نام همان کارمند، از همان مسیر پیشخوان (Messages::reply).
     *
     * @return array{ok:bool, message:string}
     */
    public static function reply_message(int $staff, int $msg_id, string $reply): array
    {
        if (!self::can_receive($staff)) {
            return self::done(false, 'دسترسی پذیرش برای این حساب وجود ندارد.');
        }
        $ms = self::messages();
        if (!$ms || $msg_id <= 0 || !$ms->get_message($msg_id)) {
            return self::done(false, 'پیام پیدا نشد.');
        }
        $prev = get_current_user_id();
        wp_set_current_user($staff);
        try {
            $ok = (bool) $ms->reply($msg_id, $reply);
        } finally {
            wp_set_current_user($prev);
        }
        if (!$ok) {
            return self::done(false, 'ثبت پاسخ انجام نشد.');
        }
        self::log('bale_staff_message_replied', ['user_id' => $staff, 'msg_id' => $msg_id]);

        return self::done(true, '✅ پاسخ پیام شماره ' . self::fa((string) $msg_id) . ' ثبت و برای مراجع فرستاده شد.');
    }

    /** @param array{ok:bool, message:string} $r */
    private static function report(Pam_Bale_Api $api, string $chat_id, int $staff, array $r): void
    {
        if (empty($r['ok'])) {
            $api->send($chat_id, (string) $r['message']);

            return;
        }
        $who  = function_exists('get_userdata') && get_userdata($staff) ? (string) get_userdata($staff)->display_name : 'پذیرش';
        $text = (string) $r['message'] . ' (توسط ' . $who . ')';
        $sent = false;
        // ۱.۲۴.۰: نتیجه به گفتگوهای پذیرش همه‌ی کانال‌های روشن می‌رود (همان گفتگو حتماً).
        $bc = $api->channel();
        foreach (Pam_Bot::enabled_channels() as $channel) {
            $capi = $channel === $bc ? $api : self::api_for($channel);
            foreach (self::staff_chats(self::staff_channel($channel)) as $l) {
                $capi->send($l['chat_id'], $text);
                $sent = $sent || ($channel === $bc && $l['chat_id'] === $chat_id);
            }
        }
        if (!$sent) {
            $api->send($chat_id, $text);
        }
    }

    // ───────────────────────────── اقدام‌ها ─────────────────────────────

    /** @return array{ok:bool, message:string} */
    private static function done(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => $message];
    }

    /** اجرای اقدام به نام همان کارمند (actor_id) و با منبع reception؛ قابلیت دوباره بررسی می‌شود. */
    private static function as_staff(int $staff, string $reason, callable $fn): array
    {
        if (!self::can_receive($staff)) {
            return self::done(false, 'دسترسی پذیرش برای این حساب وجود ندارد.');
        }
        $prev = get_current_user_id();
        wp_set_current_user($staff);
        try {
            return Booking_State::with_context($reason, 'reception', $fn);
        } finally {
            wp_set_current_user($prev);
        }
    }

    public static function approve_booking(int $staff, int $id): array
    {
        return self::as_staff($staff, 'تأیید پذیرش از بله', static function () use ($id): array {
            if (!ZdpPlugin::instance()->booking()->get_booking($id)) {
                return self::done(false, 'نوبت پیدا نشد.');
            }
            $label   = 'نوبت شماره ' . self::fa((string) $id);
            $pending = Booking_Receipts::pending_for_booking($id);
            if ($pending) {
                $r = Booking_Receipts::accept((int) $pending->id, true);

                return self::done(!empty($r['success']), !empty($r['success']) ? '✅ واریز ' . $label . ' پذیرفته و نوبت تأیید شد.' : (string) $r['message']);
            }
            $cur = Booking_State::get($id);
            if (($cur['booking_state'] ?? '') === Booking_State::AWAITING_RECEPTION) {
                $r = Booking_State::reception_approve($id, 'از بله');

                return self::done(!empty($r['success']), !empty($r['success']) ? '✅ ' . $label . ' تأیید نهایی شد.' : (string) $r['message']);
            }
            if (($cur['booking_state'] ?? '') === Booking_State::PENDING_PAYMENT) {
                return self::done(false, $label . ' هنوز پرداخت نشده و رسیدی برای بررسی ندارد؛ تأیید بعد از پرداخت یا رسید ممکن است.');
            }

            return self::done(false, 'این مورد قبلاً رسیدگی شده است (' . $label . ': ' . Booking_State::booking_label($cur['booking_state'] ?? '') . ').');
        });
    }

    /** '' اگر رد ممکن است؛ وگرنه پیام. */
    private static function booking_reject_block(int $id): string
    {
        if (!ZdpPlugin::instance()->booking()->get_booking($id)) {
            return 'نوبت پیدا نشد.';
        }
        if (Booking_Receipts::pending_for_booking($id)) {
            return '';
        }
        $cur = Booking_State::get($id);
        if (($cur['booking_state'] ?? '') === Booking_State::PENDING_PAYMENT) {
            return 'این نوبت رسید در انتظار بررسی ندارد. برای لغو نوبت از پیشخوان اقدام کنید.';
        }

        return 'این مورد قبلاً رسیدگی شده است (' . Booking_State::booking_label($cur['booking_state'] ?? '') . ').';
    }

    public static function reject_booking(int $staff, int $id, string $reason): array
    {
        return self::as_staff($staff, 'رد رسید از بله: ' . mb_substr($reason, 0, 200), static function () use ($id, $reason): array {
            $pending = Booking_Receipts::pending_for_booking($id);
            if (!$pending) {
                return self::done(false, 'این مورد قبلاً رسیدگی شده است؛ رسیدی در انتظار بررسی نیست.');
            }
            $r = Booking_Receipts::reject((int) $pending->id, $reason);

            return self::done(!empty($r['success']), !empty($r['success']) ? '❌ رسید نوبت شماره ' . self::fa((string) $id) . ' رد شد و به مراجع اطلاع داده شد.' : (string) $r['message']);
        });
    }

    private static function packages(): ?object
    {
        $plugin = ZdpPlugin::instance();

        return method_exists($plugin, 'packages') ? $plugin->packages() : null;
    }

    public static function approve_package(int $staff, int $id): array
    {
        return self::as_staff($staff, 'تأیید بسته از بله', static function () use ($id): array {
            $pk  = self::packages();
            $pkg = $pk ? $pk->get_package($id) : null;
            if (!$pkg) {
                return self::done(false, 'بسته پیدا نشد.');
            }
            if (!in_array((string) $pkg->status, ['pending_receipt', 'pending_payment'], true)) {
                return self::done(false, 'این مورد قبلاً رسیدگی شده است (بسته‌ی شماره ' . self::fa((string) $id) . ').');
            }
            if ((string) $pkg->receipt_path === '' && !str_starts_with((string) $pkg->authority, 'BW:')) {
                return self::done(false, 'برای این بسته هنوز رسید یا پرداختی ثبت نشده است.');
            }
            if (!$pk->activate($id, '', 'reception')) {
                return self::done(false, 'این مورد قبلاً رسیدگی شده است (بسته‌ی شماره ' . self::fa((string) $id) . ').');
            }
            if (class_exists('Pam_Bot')) {
                Pam_Bot::notify_user((int) $pkg->user_id, '✅ بسته‌ی ' . self::fa((string) (int) $pkg->sessions_total) . ' جلسه‌ای «' . (string) $pkg->service_name . '» تأیید و فعال شد. حالا می‌توانید با اعتبار بسته نوبت بگیرید.');
            }

            return self::done(true, '✅ بسته‌ی شماره ' . self::fa((string) $id) . ' تأیید و فعال شد.');
        });
    }

    private static function package_reject_block(int $id): string
    {
        $pk  = self::packages();
        $pkg = $pk ? $pk->get_package($id) : null;
        if (!$pkg) {
            return 'بسته پیدا نشد.';
        }

        return in_array((string) $pkg->status, ['pending_receipt', 'pending_payment'], true) ? '' : 'این مورد قبلاً رسیدگی شده است.';
    }

    public static function reject_package(int $staff, int $id, string $reason): array
    {
        return self::as_staff($staff, 'رد بسته از بله', static function () use ($id, $reason): array {
            $pk  = self::packages();
            $pkg = $pk ? $pk->get_package($id) : null;
            if (!$pkg || !$pk->reject_pending($id)) {
                return self::done(false, 'این مورد قبلاً رسیدگی شده است.');
            }
            if (class_exists('Pam_Bot')) {
                Pam_Bot::notify_user((int) $pkg->user_id, '⚠️ درخواست خرید بسته‌ی «' . (string) $pkg->service_name . '» توسط پذیرش رد شد.' . "\nدلیل: " . $reason);
            }

            return self::done(true, '❌ بسته‌ی شماره ' . self::fa((string) $id) . ' رد شد و به مراجع اطلاع داده شد.');
        });
    }

    // ───────────────────────────── هشدارها ─────────────────────────────

    /** @return int تعداد گفتگوهای پذیرش که هشدار گرفتند */
    public static function broadcast(string $text, ?array $markup = null, string $photo = '', string $mime = 'image/jpeg'): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $n = 0;
        // ۱.۲۴.۰: گفتگوهای پذیرش بله و تلگرام (هر کانال روشن).
        foreach (Pam_Bot::enabled_channels() as $channel) {
            $api = self::api_for($channel);
            foreach (self::staff_chats(self::staff_channel($channel)) as $l) {
                $ok = $photo !== '' && $api->send_photo($l['chat_id'], $photo, $text, $markup, $mime);
                if (!$ok) {
                    $api->send($l['chat_id'], $text, $markup);
                }
                $n++;
            }
        }

        return $n;
    }

    private static function buttons(string $what, int $id, bool $reject = true): array
    {
        $row = [['text' => '✅ تأیید', 'callback_data' => 'sa:' . $what . ':' . $id]];
        if ($reject) {
            $row[] = ['text' => '❌ رد', 'callback_data' => 'sr:' . $what . ':' . $id];
        }

        return ['inline_keyboard' => [$row]];
    }

    public static function fa(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', ',' => '٬']);
    }

    /** فقط نام کوچک مراجع (حریم خصوصی). */
    public static function first_name(int $user_id): string
    {
        $full  = trim((string) get_user_meta($user_id, 'zdp_full_name', true));
        $parts = $full !== '' ? preg_split('/\s+/u', $full) : [];
        $first = is_array($parts) && isset($parts[0]) ? (string) $parts[0] : '';

        return $first !== '' ? $first : 'مراجع';
    }

    private static function money(int $toman): string
    {
        return self::fa(number_format($toman)) . ' تومان';
    }

    private static function bot(): Pam_Bot
    {
        return new Pam_Bot(self::api());
    }

    /** خلاصه‌ی نوبت برای پذیرش: خدمت، زمان شمسی، منبع، مبلغ، نام کوچک — بدون جزئیات درمانی. */
    public static function booking_summary(object $b): string
    {
        $bot    = self::bot();
        $source = (string) ($b->booking_source ?? 'site');
        $price  = (int) preg_replace('/\D+/', '', (string) ($b->price ?? '0'));
        $lines  = [
            '• خدمت: ' . (string) $b->service_name,
            '• زمان: ' . $bot->jalali((string) $b->booking_date) . ' ساعت ' . $bot->fa_digits(substr((string) $b->booking_time, 0, 5)),
            '• منبع: ' . (Booking::ALL_SOURCES[$source] ?? $source),
            '• مبلغ: ' . ($price > 0 ? self::money($price) : 'بدون پرداخت (اعتبار بسته/ثبت دستی)'),
            '• مراجع: ' . self::first_name((int) $b->user_id),
            '• شماره نوبت: ' . self::fa((string) (int) $b->id),
        ];
        $app = (string) ($b->online_app ?? '');
        if ($app !== '' && isset(Booking::ONLINE_APPS[$app])) {
            $lines[] = '• تماس آنلاین با: ' . Booking::ONLINE_APPS[$app];
        }

        return implode("\n", $lines);
    }

    private static function package_summary(object $p): string
    {
        return implode("\n", [
            '• بسته: ' . self::fa((string) (int) $p->sessions_total) . ' جلسه‌ای — ' . (string) $p->service_name,
            '• مبلغ: ' . self::money((int) $p->amount),
            '• مراجع: ' . self::first_name((int) $p->user_id),
            '• شماره بسته: ' . self::fa((string) (int) $p->id),
        ]);
    }

    private static function booking(int $id): ?object
    {
        return ZdpPlugin::instance()->booking()->get_booking($id);
    }

    public static function on_booking_created(int $booking_id, int $user_id = 0): void
    {
        $b = self::enabled() ? self::booking($booking_id) : null;
        if (!$b) {
            return;
        }
        $state  = (string) ($b->booking_state ?? '');
        $text   = "🆕 نوبت تازه\n" . self::booking_summary($b) . "\n• وضعیت: " . Booking_State::booking_label($state);
        // ۱.۲۲.۱: نوبت پرداخت‌نشده‌ی بی‌رسید چیزی برای تأیید/رد ندارد؛ فقط مهلت واریز نشان داده می‌شود.
        if (self::is_unpaid_without_receipt($b)) {
            self::broadcast($text . "\n" . self::awaiting_payment_line($b));

            return;
        }
        $markup = in_array($state, [Booking_State::PENDING_PAYMENT, Booking_State::AWAITING_RECEPTION], true) ? self::buttons('b', $booking_id) : null;
        self::broadcast($text, $markup);
    }

    /** نوبت «در انتظار تایید واریز» / «در انتظار پرداخت» که هنوز رسیدی برای بررسی ندارد. */
    public static function is_unpaid_without_receipt(object $b): bool
    {
        $unpaid = (string) ($b->booking_state ?? '') === Booking_State::PENDING_PAYMENT
            || in_array((string) ($b->status ?? ''), ['در انتظار تایید واریز', 'در انتظار پرداخت'], true);

        return $unpaid && (string) ($b->receipt_path ?? '') === '' && !Booking_Receipts::pending_for_booking((int) $b->id);
    }

    /** «⏳ منتظر واریز — مهلت تا ۲۱:۰۵» (وقت تهران)؛ بدون ساعت اگر نوبت مهلت ندارد. */
    public static function awaiting_payment_line(object $b): string
    {
        $hold = (string) ($b->hold_expires_at ?? '');
        $line = '⏳ منتظر واریز';
        if ($hold === '' || strtotime($hold . ' UTC') === false) {
            return $line;
        }
        $tz  = new DateTimeZone('Asia/Tehran');
        $d   = (new DateTimeImmutable($hold, new DateTimeZone('UTC')))->setTimezone($tz);
        $now = new DateTimeImmutable('now', $tz);
        $day = '';
        if ($d->format('Y-m-d') !== $now->format('Y-m-d')) {
            // مهلت‌های بلند (تا ۲۴ ساعت) ممکن است به روز بعد برسند.
            [, $jm, $jd] = \ZoojDarman\ClientPortal\Jalali::to_jalali((int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j'));
            $day = self::fa((string) $jd) . ' ' . \ZoojDarman\ClientPortal\Jalali::month_name((int) $jm) . ' ';
        }

        return $line . ' — مهلت تا ' . $day . self::fa($d->format('H:i'));
    }

    /** @var array<string,int> ۱.۲۳.۱: تعداد گفتگوهای پذیرش که آخرین هشدار هر رویداد را گرفتند (برای پیامک جایگزین مدیر). */
    private static array $delivered = [];

    /** تعداد تحویل آخرین هشدار رویداد ('receipt' | 'wallet') برای این نوبت در همین درخواست؛ ۰ = تحویل نشد. */
    public static function delivered(string $event, int $booking_id): int
    {
        return self::$delivered[$event . ':' . $booking_id] ?? 0;
    }

    public static function on_receipt_recorded(int $receipt_id, int $booking_id, int $user_id = 0, bool $late = false): void
    {
        self::$delivered['receipt:' . $booking_id] = 0;
        $b = self::enabled() ? self::booking($booking_id) : null;
        if (!$b) {
            return;
        }
        $r = Booking_Receipts::get($receipt_id);
        [$bytes, $mime] = self::private_receipt_bytes($r ? (string) $r->file_path : '');
        $head = $late
            ? "🧾 رسید دیرهنگام (مهلت پرداخت گذشته و بازه پر شده؛ برگشت وجه یا زمان دیگر را پیگیری کنید)\n"
            : "🧾 رسید تازه برای بررسی\n";
        self::$delivered['receipt:' . $booking_id] = self::broadcast($head . self::booking_summary($b), $late ? null : self::buttons('b', $booking_id), $bytes, $mime);
    }

    public static function on_wallet_paid(string $kind, int $ref_id, int $toman = 0): void
    {
        if ($kind !== 'package') {
            self::$delivered['wallet:' . $ref_id] = 0;
        }
        if (!self::enabled()) {
            return;
        }
        if ($kind === 'package') {
            $pk  = self::packages();
            $pkg = $pk ? $pk->get_package($ref_id) : null;
            if ($pkg) {
                self::broadcast("👛 پرداخت کیف پول بله برای بسته\n" . self::package_summary($pkg) . "\nبرای فعال‌سازی تأیید کنید.", self::buttons('p', $ref_id, false));
            }

            return;
        }
        $b = self::booking($ref_id);
        if ($b) {
            self::$delivered['wallet:' . $ref_id] = self::broadcast("👛 پرداخت کیف پول بله\n" . self::booking_summary($b) . ($toman > 0 ? "\n• مبلغ پرداختی: " . self::money($toman) : '') . "\nمنتظر تأیید نهایی پذیرش.", self::buttons('b', $ref_id, false));
        }
    }

    public static function on_package_requested(int $package_id, int $user_id = 0): void
    {
        $pk  = self::enabled() ? self::packages() : null;
        $pkg = $pk ? $pk->get_package($package_id) : null;
        if ($pkg) {
            self::broadcast("🎁 درخواست خرید بسته (کارت‌به‌کارت)\n" . self::package_summary($pkg) . "\nمنتظر رسید واریز مراجع.", self::buttons('p', $package_id));
        }
    }

    public static function on_package_receipt(int $package_id, string $channel = 'site'): void
    {
        $pk  = self::enabled() ? self::packages() : null;
        $pkg = $pk ? $pk->get_package($package_id) : null;
        if (!$pkg) {
            return;
        }
        [$bytes, $mime] = self::private_receipt_bytes((string) $pkg->receipt_path);
        self::broadcast("🧾 رسید خرید بسته\n" . self::package_summary($pkg), self::buttons('p', $package_id), $bytes, $mime);
    }

    /**
     * متن پیام مراجع در هشدار همگانی عمداً نمی‌آید (ممکن است جزئیات درمانی داشته باشد)؛
     * ۱.۲۲.۱: دکمه‌ی «نمایش و پاسخ» آن را فقط در گفتگوی کارمندی که دکمه را زده نشان می‌دهد.
     */
    public static function on_client_message(int $msg_id, int $user_id, string $channel = 'site'): void
    {
        if (!self::enabled() || $user_id <= 0) {
            return;
        }
        $via    = in_array($channel, ['بله', 'bale'], true) ? 'بازوی بله' : (in_array($channel, ['تلگرام', 'telegram'], true) ? 'ربات تلگرام' : 'پنل سایت');
        $markup = $msg_id > 0 ? ['inline_keyboard' => [[['text' => '✉️ نمایش و پاسخ', 'callback_data' => 'sm:' . $msg_id]]]] : null;
        self::broadcast('✉️ پیام تازه از ' . self::first_name($user_id) . ' (' . $via . ")\nبرای خواندن و پاسخ: دکمه‌ی زیر، یا پیشخوان ← پنل مراجعان ← پیام‌ها\n" . admin_url('admin.php?page=zdp-admin&tab=messages'), $markup);
    }

    public static function on_rescheduled(int $booking_id, string $old_date, string $old_time, string $new_date, string $new_time): void
    {
        $b = self::enabled() ? self::booking($booking_id) : null;
        if (!$b) {
            return;
        }
        $bot = self::bot();
        self::broadcast("🔁 جابه‌جایی نوبت توسط مراجع\n• از: " . $bot->jalali($old_date) . ' ساعت ' . $bot->fa_digits(substr($old_time, 0, 5))
            . "\n• به: " . $bot->jalali($new_date) . ' ساعت ' . $bot->fa_digits(substr($new_time, 0, 5)) . "\n" . self::booking_summary($b));
    }

    /**
     * بایت‌های تصویر رسید فقط از پوشه‌ی خصوصی zdp-receipts (realpath محدود)؛ هیچ آدرس عمومی ساخته نمی‌شود.
     *
     * @return array{0:string, 1:string} [bytes, mime] یا ['', '']
     */
    public static function private_receipt_bytes(string $relative): array
    {
        if ($relative === '' || !function_exists('wp_upload_dir')) {
            return ['', ''];
        }
        $basedir = rtrim((string) wp_upload_dir()['basedir'], '/\\');
        $root    = realpath($basedir . '/' . Receipt_Access::DIR);
        $file    = realpath($basedir . '/' . ltrim($relative, '/\\'));
        if (!$root || !$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file) || filesize($file) > 5 * 1024 * 1024) {
            return ['', ''];
        }
        $bytes = (string) file_get_contents($file);
        $info  = @getimagesizefromstring($bytes);
        $type  = is_array($info) ? (int) ($info[2] ?? 0) : 0;
        if ($type === IMAGETYPE_JPEG) {
            return [$bytes, 'image/jpeg'];
        }
        if ($type === IMAGETYPE_PNG) {
            return [$bytes, 'image/png'];
        }

        return ['', ''];
    }

    // ───────────────────────────── پیشخوان ─────────────────────────────

    /** باکس «هشدارهای پذیرش در بله» در پروفایل خودِ کارمند. */
    public static function render_profile_box($user): void
    {
        if (!is_object($user) || (int) $user->ID !== get_current_user_id() || !self::can_receive((int) $user->ID)) {
            return;
        }
        $mine = array_values(array_filter(array_merge(self::links(), self::links(self::TELEGRAM_CHANNEL)), static fn ($l) => $l['user_id'] === (int) $user->ID));
        ?>
        <h2 id="pam-staff">هشدارهای پذیرش در بله</h2>
        <table class="form-table" role="presentation"><tr><th>اتصال بله</th><td>
            <p><?php echo $mine ? esc_html(self::fa((string) count($mine)) . ' گفتگوی بله/تلگرام به حساب شما متصل است و هشدار نوبت، رسید، پرداخت، بسته و پیام می‌گیرد.') : 'هنوز گفتگوی بله‌ای به حساب شما متصل نیست.'; ?></p>
            <?php self::render_buttons((int) $user->ID, (bool) $mine); ?>
        </td></tr></table>
        <?php
    }

    /** بخش «گفتگوهای پذیرش» در صفحه‌ی تنظیمات ربات (فقط مدیر). */
    public static function render_admin_section(): void
    {
        $links = array_merge(
            array_map(static fn ($l) => $l + ['via' => 'بله'], self::links()),
            array_map(static fn ($l) => $l + ['via' => 'تلگرام'], self::links(self::TELEGRAM_CHANNEL))
        );
        ?>
        <h2>هشدارهای پذیرش در بله</h2>
        <p class="description">هر کارمند (نقش پذیرش یا مدیر) از «پروفایل» خودش یک لینک یک‌بارمصرف ۱۵ دقیقه‌ای می‌گیرد و گفتگوی بله‌اش را متصل می‌کند. متن هشدارها جز نام خدمت و نام کوچک مراجع اطلاعاتی ندارد.</p>
        <?php if ($links) : ?>
            <table class="widefat striped" style="max-width:640px"><thead><tr><th>کارمند</th><th>اتصال (UTC)</th><th></th></tr></thead><tbody>
            <?php foreach ($links as $l) : $u = get_userdata($l['user_id']); ?>
                <tr>
                    <td><?php echo esc_html(($u ? (string) $u->display_name : ('#' . $l['user_id'])) . ' — ' . $l['via']); ?><?php echo self::can_receive($l['user_id']) ? '' : ' <em>(بدون دسترسی — هشدار نمی‌گیرد)</em>'; ?></td>
                    <td dir="ltr"><?php echo esc_html($l['verified_at']); ?></td>
                    <td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="pam_staff_revoke">
                        <input type="hidden" name="user_id" value="<?php echo (int) $l['user_id']; ?>">
                        <?php wp_nonce_field('pam_staff_revoke'); ?>
                        <?php submit_button('قطع اتصال', 'secondary small', 'submit', false); ?>
                    </form></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php else : ?>
            <p>هنوز گفتگوی پذیرشی متصل نیست.</p>
        <?php endif; ?>
        <?php self::render_buttons(get_current_user_id(), false); ?>
        <?php
    }

    private static function render_buttons(int $user_id, bool $show_revoke): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-left:8px">
            <input type="hidden" name="action" value="pam_staff_link">
            <?php wp_nonce_field('pam_staff_link'); ?>
            <?php submit_button('ساخت لینک یک‌بارمصرف اتصال (۱۵ دقیقه)', 'secondary', 'submit', false); ?>
        </form>
        <?php if ($show_revoke) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block">
                <input type="hidden" name="action" value="pam_staff_revoke">
                <input type="hidden" name="user_id" value="<?php echo (int) $user_id; ?>">
                <?php wp_nonce_field('pam_staff_revoke'); ?>
                <?php submit_button('قطع همه‌ی اتصال‌های من', 'secondary', 'submit', false); ?>
            </form>
        <?php endif;
    }

    /** لینک فقط همین یک‌بار در پاسخ همین درخواست نمایش داده می‌شود؛ هیچ‌جا ذخیره یا لاگ نمی‌شود. */
    public static function handle_issue(): void
    {
        $uid = get_current_user_id();
        if (!self::can_receive($uid)) {
            wp_die(esc_html('شما مجاز به دسترسی به این بخش نیستید.'), 403);
        }
        check_admin_referer('pam_staff_link');
        $token = self::issue_token($uid);
        $link  = self::deep_link($token);
        $tg    = Pam_Bot::channel_enabled(Pam_Bot::TELEGRAM) ? self::deep_link($token, Pam_Bot::TELEGRAM) : '';
        if (function_exists('nocache_headers')) {
            nocache_headers();
        }
        $back = esc_url(wp_get_referer() ?: admin_url('profile.php#pam-staff'));
        wp_die(
            '<div dir="rtl"><h1>اتصال گفتگوی پذیرش در بله</h1>'
            . '<p>این لینک را روی گوشی‌ای که بله دارد باز کنید (یک‌بارمصرف، تا ۱۵ دقیقه):</p>'
            . '<p><a href="' . esc_url($link) . '" dir="ltr">' . esc_html($link) . '</a></p>'
            . ($tg !== '' ? '<p>یا در تلگرام (همان لینک یک‌بارمصرف؛ فقط یکی از دو را استفاده کنید):</p><p><a href="' . esc_url($tg) . '" dir="ltr">' . esc_html($tg) . '</a></p>' : '')
            . '<p>یا در بازو این پیام را بفرستید: <code dir="ltr">/start ' . esc_html(self::START_PREFIX . $token) . '</code></p>'
            . '<p>این لینک را برای کس دیگری نفرستید. این صفحه را بعد از استفاده ببندید.</p>'
            . '<p><a href="' . $back . '">بازگشت</a></p></div>',
            'اتصال بله پذیرش',
            ['response' => 200]
        );
    }

    public static function handle_revoke(): void
    {
        $me = get_current_user_id();
        if ($me <= 0) {
            wp_die(esc_html('شما مجاز به دسترسی به این بخش نیستید.'), 403);
        }
        check_admin_referer('pam_staff_revoke');
        $target = (int) ($_POST['user_id'] ?? 0);
        if ($target <= 0) {
            $target = $me;
        }
        if ($target !== $me && !current_user_can('manage_options')) {
            wp_die(esc_html('شما مجاز به دسترسی به این بخش نیستید.'), 403);
        }
        self::revoke_user($target);
        self::log('bale_staff_chat_revoked', ['user_id' => $target, 'by' => $me]);
        wp_safe_redirect(wp_get_referer() ?: admin_url('profile.php#pam-staff'));
        exit;
    }
}
