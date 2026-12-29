<?php

declare(strict_types=1);

use ZoojDarman\ClientPortal\Plugin as ZdpPlugin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * منطق گفتگوی ربات، مشترک بین کانال‌ها (بله، و از ۱.۲۴.۰ تلگرام از طریق رله). همه‌ی داده‌ها از پنل مراجعان خوانده و
 * در همان ثبت می‌شوند: خدمات و قیمت (zdp_services_list)، زمان‌های خالی
 * (Booking::get_booking_grid)، ثبت نوبت (Booking::create_booking_internal با
 * قفل هم‌زمانی و قیمت سمت سرور)، کارت‌ها (zdp_manual_payment_cards)، رسید
 * (Channel_Gateway). ربات هیچ اطلاعات درمانی نمی‌خواند و وانمود نمی‌کند انسان است.
 */
class Pam_Bot
{
    public const CHANNEL = 'bale';

    private const BTN_BOOK     = '📅 رزرو نوبت';
    private const BTN_PRICES   = '💳 تعرفه‌ها';
    private const BTN_RECEIPT  = '🧾 ارسال رسید واریز';
    private const BTN_TRACK    = '🔎 پیگیری نوبت';
    private const BTN_SERVICES = '🩺 خدمات کلینیک';
    private const BTN_CONTACT  = '☎️ پیام به پذیرش';
    private const BTN_ADDRESS  = '📍 آدرس و تماس';
    private const BTN_HELP     = '❓ راهنما';
    private const BTN_CANCEL   = '❌ انصراف';
    private const BTN_PHONE    = '📱 ارسال شماره موبایل';

    /** ۱.۲۴.۱ — دکمه‌ی inline «انصراف» (با شکلک، مثل بقیه‌ی دکمه‌ها). */
    private const BTN_X = '✖️ انصراف';

    /** ۱.۲۴.۱ — جداکننده‌ی خلاصه‌ها. */
    private const SEP = '— — —';

    /** ۱.۲۴.۱ — سقف نویسه‌ی متن دکمه‌های inline (تا روی گوشی بریده نشوند). */
    public const BTN_MAX = 28;

    /** ۱.۲۴.۲ — مرحله‌هایی که ورودی متنی آزاد می‌گیرند (انصراف/ورودی غیرمتنی جدا رسیدگی می‌شود). */
    private const TEXT_STEPS = ['await_phone', 'await_otp', 'await_name', 'await_message', 'await_survey_comment'];

    /** ۱.۲۴.۲ — حداکثر طول متن پیام بله/تلگرام (۴۰۹۶)؛ تقسیم در Pam_Bale_Api::send. */
    public const TEXT_MAX = 4096;

    /** متن دکمه‌های منوی پایین؛ در مرحله‌های متنی (نظر بعد از جلسه) به‌جای متن آزاد پذیرفته می‌شوند. */
    private const MENU_TEXTS = [self::BTN_BOOK, self::BTN_PRICES, self::BTN_RECEIPT, self::BTN_TRACK, self::BTN_SERVICES, self::BTN_CONTACT, self::BTN_ADDRESS, self::BTN_HELP];

    /** ۱.۲۴.۰ — کانال تلگرام (همان جریان، اتصال‌ها/جلسه‌های جدا در Pam_Store). */
    public const TELEGRAM = 'telegram';

    private Pam_Bale_Api $api;

    /** ۱.۲۴.۰ — کلید کانال این نمونه ('bale' یا 'telegram')؛ همه‌ی Pam_Store با همین کلید. */
    private string $channel;

    /**
     * ۱.۲۲.۰ — API مشترک برای اعلان‌های ایستا (notify_user، یادآوری، نظرسنجی)؛ در آزمون‌ها تزریق می‌شود.
     * ۱.۲۴.۰ — به تفکیک کانال.
     *
     * @var array<string, Pam_Bale_Api|null>
     */
    private static array $shared_apis = [];

    public static function set_api(?Pam_Bale_Api $api): void
    {
        self::$shared_apis[self::CHANNEL] = $api;
    }

    /** ۱.۲۴.۰ — تزریق API یک کانال (آزمون‌ها). */
    public static function set_channel_api(string $channel, ?Pam_Bale_Api $api): void
    {
        self::$shared_apis[$channel] = $api;
    }

    /** ۱.۲۴.۰ — API مشترک کانال (تزریق‌شده یا پیش‌فرض). */
    public static function channel_api(string $channel): Pam_Bale_Api
    {
        $api = self::$shared_apis[$channel] ?? null;
        if ($api !== null) {
            return $api;
        }

        return $channel === self::TELEGRAM && class_exists('Pam_Telegram_Api') ? new Pam_Telegram_Api() : new Pam_Bale_Api();
    }

    /** ۱.۲۴.۰ — کانال روشن است؟ بله: توکن + تیک (مثل قبل)؛ تلگرام: توکن + رله + تیک. */
    public static function channel_enabled(string $channel): bool
    {
        if ($channel === self::TELEGRAM) {
            return class_exists('Pam_Telegram_Api') && Pam_Telegram_Api::enabled();
        }

        return Pam_Bale_Api::token() !== '' && (bool) get_option('pam_bale_enabled');
    }

    /** @return string[] کانال‌های مراجعِ روشن، به ترتیب بله ← تلگرام. */
    public static function enabled_channels(): array
    {
        return array_values(array_filter([self::CHANNEL, self::TELEGRAM], [self::class, 'channel_enabled']));
    }

    /** @var Pam_Wallet|null کیف پول بله (۱.۱۸.۰)؛ در آزمون‌ها تزریق می‌شود. فقط کانال بله. */
    private ?object $wallet;

    public function __construct(?Pam_Bale_Api $api = null, ?object $wallet = null, ?string $channel = null)
    {
        $this->api     = $api ?? new Pam_Bale_Api();
        $this->channel = $channel ?? $this->api->channel();
        $this->wallet  = $this->channel === self::CHANNEL ? $wallet : null;
    }

    /** ۱.۲۴.۰ — برای اعلان‌های ایستا و Pam_Staff. */
    public static function for_channel(string $channel): self
    {
        return new self(self::channel_api($channel), null, $channel);
    }

    public function channel(): string
    {
        return $this->channel;
    }

    /** کیف پول بله فقط در کانال بله؛ در تلگرام همیشه null (فقط کارت‌به‌کارت + رسید). */
    private function wallet(): ?object
    {
        if ($this->channel !== self::CHANNEL) {
            return null;
        }
        if ($this->wallet === null && class_exists('Pam_Wallet') && class_exists('Pam_Wallet_Store')) {
            $this->wallet = new Pam_Wallet($this->api, new Pam_Wallet_Store());
        }

        return $this->wallet;
    }

    /** دکمه‌ی «پرداخت با کیف پول بله» نشان داده شود؟ فقط بله و فقط وقتی کیف پول روشن است. */
    private function wallet_buttons(): bool
    {
        return $this->channel === self::CHANNEL && class_exists('Pam_Wallet') && Pam_Wallet::enabled();
    }

    // ── ورودی ───────────────────────────────────────────────────────────

    public function handle_update(array $update): void
    {
        // ۱.۱۸.۰ — کیف پول بله: پاسخ pre_checkout باید زیر ۱۰ ثانیه برود؛ بدون محدودیت نرخ.
        if (isset($update['pre_checkout_query']) && is_array($update['pre_checkout_query'])) {
            if ($this->wallet() !== null) {
                $this->wallet()->handle_pre_checkout($update['pre_checkout_query']);
            }

            return;
        }
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $this->handle_callback($update['callback_query']);

            return;
        }
        if (isset($update['message']) && is_array($update['message'])) {
            $this->handle_message($update['message']);
        }
    }

    private function handle_message(array $msg): void
    {
        $chat = $msg['chat'] ?? [];
        // فقط گفتگوی خصوصی؛ ربات در گروه‌ها پاسخ نمی‌دهد.
        if (($chat['type'] ?? 'private') !== 'private') {
            return;
        }
        $chat_id = (string) ($chat['id'] ?? '');
        $from_id = (string) (($msg['from']['id'] ?? '') ?: $chat_id);
        if ($chat_id === '') {
            return;
        }

        // رسید پرداخت موفق کیف پول هرگز نباید با محدودیت نرخ دور ریخته شود.
        if (isset($msg['successful_payment']) && is_array($msg['successful_payment'])) {
            if ($this->wallet() !== null) {
                $this->wallet()->handle_successful_payment($msg);
            }

            return;
        }

        if (!$this->rate_ok($chat_id)) {
            return;
        }

        $text    = trim((string) ($msg['text'] ?? ''));

        // ۱.۲۲.۰ — گفتگوی پذیرش (لینک staff_ یا گفتگوی کارمندِ متصل) هرگز وارد جریان مراجع نمی‌شود.
        if (class_exists('Pam_Staff') && Pam_Staff::handle_message($this->api, $chat_id, $from_id, $text)) {
            return;
        }

        $session = Pam_Store::get_session($this->channel, $chat_id);
        $step    = $session['step'];
        $data    = $session['data'];

        // دستورهای سراسری
        if (str_starts_with($text, '/start ' . 'pay_')) {
            // ۱.۱۹.۰: اول خوش‌آمد (عکس + دکمه‌ها)، بعد «در انتظار پرداخت» و صورتحساب.
            $this->send_welcome($chat_id, false);
            if ($this->wallet() !== null) {
                $token   = substr($text, 7 + 4);
                $summary = method_exists($this->wallet(), 'pending_summary') ? $this->wallet()->pending_summary($token) : '';
                if ($summary !== '') {
                    $this->api->send($chat_id, $summary);
                }
                $this->wallet()->start($chat_id, $token);
            }

            return;
        }
        // ۱.۲۴.۲ — «/cancel» و «انصراف» (بدون شکلک) هم مثل دکمه‌ی «❌ انصراف»: مرحله لغو و منو؛
        // نه به پذیرش می‌رود، نه نام ذخیره می‌شود، نه تلاش کد حساب می‌شود.
        $cancel = self::is_cancel_text($text);
        if ($text === '/start' || str_starts_with($text, '/start ') || $cancel || $text === '/menu') {
            if (str_starts_with($text, '/start ')) {
                $data['start_param'] = sanitize_key(substr($text, 7));
            }
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->send_welcome($chat_id, $cancel, $text === '/menu');
            if (!$cancel) {
                $this->send_pending_after_welcome($chat_id, $from_id);
            }

            return;
        }
        // ۱.۱۹.۰ — فرمان‌های منوی «/» بازو
        switch ($this->command_of($text)) {
            case 'book':
                $this->reset($chat_id, $data['start_param'] ?? null);
                $this->begin_booking($chat_id, $from_id, $this->keep($data));

                return;
            case 'mybookings':
                $this->reset($chat_id, $data['start_param'] ?? null);
                $this->send_tracking($chat_id, $from_id, $this->keep($data));

                return;
            case 'packages':
                $this->reset($chat_id, $data['start_param'] ?? null);
                $this->send_packages($chat_id, $from_id);

                return;
            case 'contact':
                $this->reset($chat_id, $data['start_param'] ?? null);
                $this->send_contact($chat_id);

                return;
            case 'help':
                $this->reset($chat_id, $data['start_param'] ?? null);
                $this->api->send($chat_id, $this->help_text(), $this->main_menu());

                return;
        }
        if ($text === '/unlink') {
            Pam_Store::unlink($this->channel, $from_id);
            $this->reset($chat_id);
            $this->api->send($chat_id, 'اتصال این گفتگو به حساب شما در سایت قطع شد. برای رزرو دوباره شماره را تأیید کنید.', $this->main_menu());

            return;
        }

        // عکس/فایل رسید
        $file_id = $this->extract_image_file_id($msg);
        if ($file_id !== '') {
            $this->handle_receipt_file($chat_id, $from_id, $file_id, $data);

            return;
        }

        // شماره از دکمه‌ی اشتراک
        if (isset($msg['contact']) && is_array($msg['contact'])) {
            $this->handle_contact($chat_id, $from_id, $msg['contact'], $data);

            return;
        }

        // ۱.۲۴.۲ — فایل غیرعکس (pdf/webp/heic…) یا ورودی غیرمتنی (استیکر، صدا…): فقط راهنمای کوتاه؛
        // در مرحله‌ی متنی هیچ تلاشی مصرف نمی‌شود.
        if ($text === '') {
            if (in_array($step, self::TEXT_STEPS, true)) {
                $this->api->send($chat_id, $step === 'await_otp'
                    ? 'لطفاً کد ۵ رقمی را به‌صورت متن بنویسید. برای انصراف /cancel را بفرستید.'
                    : 'لطفاً پاسخ را به‌صورت متن بنویسید. برای انصراف /cancel را بفرستید.');

                return;
            }
            if (!empty($msg['document']) && is_array($msg['document'])) {
                $this->api->send($chat_id, '🧾 رسید را فقط به‌صورت عکس jpg یا png بفرستید (فایل pdf، webp یا heic پذیرفته نمی‌شود). از صفحه‌ی رسید یک عکس صفحه (اسکرین‌شات) بگیرید و همان را بفرستید.', $this->main_menu());

                return;
            }
        }

        switch ($step) {
            case 'await_phone':
                $this->start_otp($chat_id, $text, $data);

                return;
            case 'await_otp':
                $this->verify_otp($chat_id, $from_id, $text, $data);

                return;
            case 'await_name':
                $this->receive_name($chat_id, $from_id, $text, $data);

                return;
            case 'await_message':
                $this->receive_reception_message($chat_id, $from_id, $text);

                return;
            case 'await_survey_comment':
                if (!in_array($text, self::MENU_TEXTS, true)) {
                    $this->receive_survey_comment($chat_id, $text, $data);

                    return;
                }
                $this->reset($chat_id, $data['start_param'] ?? null);
                break;
        }

        switch ($text) {
            case self::BTN_BOOK:
                $this->begin_booking($chat_id, $from_id, $data);

                return;
            case self::BTN_PRICES:
                $this->send_prices($chat_id);

                return;
            case self::BTN_RECEIPT:
                $this->ask_receipt($chat_id, $from_id, $data);

                return;
            case self::BTN_TRACK:
                $this->send_tracking($chat_id, $from_id, $data);

                return;
            case self::BTN_SERVICES:
                $this->send_services($chat_id);

                return;
            case self::BTN_CONTACT:
                $this->ask_reception_message($chat_id, $from_id, $data);

                return;
            case self::BTN_ADDRESS:
                $this->api->send($chat_id, $this->address_text(), $this->main_menu());

                return;
            case self::BTN_HELP:
                $this->api->send($chat_id, $this->help_text(), $this->main_menu());

                return;
        }

        $this->api->send($chat_id, 'لطفاً یکی از گزینه‌های منو را انتخاب کنید.', $this->main_menu());
    }

    private function handle_callback(array $cb): void
    {
        $cb_id   = (string) ($cb['id'] ?? '');
        $payload = (string) ($cb['data'] ?? '');
        $chat_id = (string) ($cb['message']['chat']['id'] ?? '');
        $from_id = (string) (($cb['from']['id'] ?? '') ?: $chat_id);
        if ($cb_id !== '') {
            $this->api->answer_callback($cb_id);
        }
        if ($chat_id === '' || !$this->rate_ok($chat_id)) {
            return;
        }

        $session = Pam_Store::get_session($this->channel, $chat_id);
        $data    = $session['data'];
        $user_id = Pam_Store::linked_user($this->channel, $from_id);

        [$kind, $value] = array_pad(explode(':', $payload, 2), 2, '');

        if ($kind === 'x') {
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->api->send($chat_id, 'لغو شد. هر وقت خواستید از منو دوباره شروع کنید.', $this->main_menu());

            return;
        }
        if ($kind === 'm') { // ۱.۱۹.۰ — دکمه‌های پیام خوش‌آمد
            $keep = $this->keep($data);
            switch ($value) {
                case 'book':
                    $this->begin_booking($chat_id, $from_id, $keep);

                    return;
                case 'my':
                    $this->send_tracking($chat_id, $from_id, $keep);

                    return;
                case 'pkg':
                    $this->send_packages($chat_id, $from_id);

                    return;
                case 'contact':
                    $this->send_contact($chat_id);

                    return;
                case 'msg':
                    $this->ask_reception_message($chat_id, $from_id, $keep);

                    return;
                case 'receipt':
                    $this->ask_receipt($chat_id, $from_id, $keep);

                    return;
            }
            $this->send_welcome($chat_id, false, true);

            return;
        }
        // ۱.۲۲.۰ — دکمه‌های تأیید/رد هشدارهای پذیرش (فقط گفتگوی پذیرشِ متصل).
        // ۱.۲۲.۱ — sm: نمایش و پاسخ پیام مراجع.
        if ($kind === 'sa' || $kind === 'sr' || $kind === 'sm') {
            if (class_exists('Pam_Staff')) {
                Pam_Staff::handle_callback($this->api, $chat_id, $from_id, $kind, $value);
            }

            return;
        }
        if ($user_id <= 0) {
            $this->ask_phone($chat_id, $data, str_starts_with($kind, 'pk') ? 'pkg' : 'book');

            return;
        }

        switch ($kind) {
            case 'wpay': // پرداخت نوبت با کیف پول بله
                // ۱.۲۴.۲: دکمه‌ی کهنه‌ی کیف پول بعد از ارسال رسید → پرداخت دوباره نه.
                $wb = (int) $value > 0 ? ZdpPlugin::instance()->booking()->get_booking((int) $value) : null;
                if ($wb && (int) $wb->user_id === $user_id && self::booking_has_receipt($wb)) {
                    $this->api->send($chat_id, '🧾 برای این نوبت رسید کارت‌به‌کارت فرستاده‌اید و در انتظار بررسی پذیرش است؛ پرداخت دوباره لازم نیست.', $this->main_menu());

                    return;
                }
                if ($this->wallet() !== null) {
                    $this->wallet()->start_for(Pam_Wallet::KIND_BOOKING, (int) $value, $user_id, $chat_id);
                }

                return;
            case 's': // انتخاب خدمت
                $service = $this->find_service($value);
                if (!$service) {
                    $this->api->send($chat_id, 'این خدمت دیگر فعال نیست. لطفاً دوباره انتخاب کنید.');
                    $this->send_service_picker($chat_id);

                    return;
                }
                $data['service_id'] = (string) $service['id'];
                Pam_Store::save_session($this->channel, $chat_id, 'pick_day', $data);
                $this->send_day_picker($chat_id, $service);

                return;
            case 'd': // انتخاب روز
                $service = $this->find_service((string) ($data['service_id'] ?? ''));
                if (!$service || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $this->begin_booking($chat_id, $from_id, $data);

                    return;
                }
                // ۱.۲۴.۲: ساعتِ انتخابِ قبلی با روز تازه نمی‌ماند.
                unset($data['time'], $data['online_app'], $data['full_name']);
                $data['date'] = $value;
                Pam_Store::save_session($this->channel, $chat_id, 'pick_time', $data);
                $this->send_time_picker($chat_id, $service, $value);

                return;
            case 't': // انتخاب ساعت
                if (!preg_match('/^\d{2}:\d{2}$/', $value) || empty($data['service_id']) || empty($data['date'])) {
                    $this->begin_booking($chat_id, $from_id, $data);

                    return;
                }
                $data['time'] = $value;
                unset($data['online_app']);
                $this->continue_after_time($chat_id, $user_id, $data);

                return;
            case 'app': // ۱.۲۲.۰ — برنامه‌ی تماس جلسه‌ی آنلاین
                if (!in_array($value, ['bale', 'whatsapp'], true) || empty($data['service_id']) || empty($data['time'])) {
                    $this->begin_booking($chat_id, $from_id, $data);

                    return;
                }
                $data['online_app'] = $value;
                $this->continue_after_time($chat_id, $user_id, $data);

                return;
            case 'rs': // ۱.۲۲.۰ — جابه‌جایی نوبت
                $this->start_reschedule($chat_id, $user_id, (int) $value, $data);

                return;
            case 'rd':
                $this->reschedule_pick_day($chat_id, $user_id, $value, $data);

                return;
            case 'rt':
                $this->reschedule_pick_time($chat_id, $user_id, $value, $data);

                return;
            case 'rk':
                // ۱.۲۴.۲: فقط از همان خلاصه‌ی جابه‌جایی که الان باز است.
                if ($session['step'] !== 'rs_confirm') {
                    $this->expired_button($chat_id, $data);

                    return;
                }
                $this->reschedule_confirm($chat_id, $user_id, $data);

                return;
            case 'sv': // ۱.۲۲.۰ — نظرسنجی بعد از جلسه
                $this->receive_survey_rating($chat_id, $user_id, $value, $data);

                return;
            case 'svx':
                $this->reset($chat_id, $data['start_param'] ?? null);
                $this->api->send($chat_id, 'ممنون از همراهی‌تان 🌿', $this->main_menu());

                return;
            case 'pks': // ۱.۲۲.۰ — خرید بسته در بازو
                $this->package_pick_service($chat_id, $value, $data);

                return;
            case 'pko':
                $this->package_pick_offer($chat_id, (int) $value, $data);

                return;
            case 'pky':
                $this->package_create($chat_id, $user_id, (int) $value, $data);

                return;
            case 'pkr':
                $this->package_ask_receipt($chat_id, $user_id, (int) $value, $data);

                return;
            case 'ok': // تأیید نهایی (ok:1 پرداخت عادی، ok:c با اعتبار بسته — ۱.۲۴.۲)
                // ۱.۲۴.۲: فقط از خلاصه‌ای که الان باز است؛ دکمه‌ی کهنه روی جلسه‌ی فعلی اثر ندارد.
                if ($session['step'] !== 'confirm') {
                    $this->expired_button($chat_id, $data);

                    return;
                }
                // تا پایان ثبت، فشار دوباره‌ی همین دکمه رد می‌شود.
                Pam_Store::save_session($this->channel, $chat_id, 'creating', $data);
                $this->create_booking($chat_id, $user_id, $data, $value === 'c');

                return;
            case 'back':
                $this->begin_booking($chat_id, $from_id, $data);

                return;
        }
    }

    // ── هویت ───────────────────────────────────────────────────────────

    private function ask_phone(string $chat_id, array $data, string $after): void
    {
        $data['after'] = $after;
        Pam_Store::save_session($this->channel, $chat_id, 'await_phone', $data);
        $this->api->send(
            $chat_id,
            "برای رزرو و پیگیری نوبت، یک‌بار شماره موبایل خود را تأیید کنید.\n✅ با دکمه‌ی ارسال شماره، بدون پیامک وصل می‌شوید: دکمه‌ی «" . self::BTN_PHONE . "» را بزنید.\nیا شماره را بنویسید (مثل ۰۹۱۲۱۲۳۴۵۶۷) تا یک کد پیامکی برایتان بیاید.",
            [
                'keyboard'          => [[['text' => self::BTN_PHONE, 'request_contact' => true]], [['text' => self::BTN_CANCEL]]],
                'resize_keyboard'   => true,
                'one_time_keyboard' => true,
            ]
        );
    }

    /**
     * ۱.۲۳.۰ — شماره‌ی «خود» مراجع از دکمه‌ی request_contact (contact.user_id برابر from_id):
     * بدون پیامک وصل می‌شود (فقط شماره‌ی ایرانی؛ بقیه → مسیر کد پیامکی). contact بی‌user_id
     * (مثلاً فوروارد/کارت مخاطب) → مسیر کد پیامکی؛ شماره‌ی شخص دیگر → رد، مثل قبل.
     */
    private function handle_contact(string $chat_id, string $from_id, array $contact, array $data): void
    {
        $owner = (string) ($contact['user_id'] ?? '');
        $phone = (string) ($contact['phone_number'] ?? '');
        if ($owner !== '' && $owner !== $from_id) {
            $this->api->send($chat_id, 'لطفاً شماره‌ی خودتان را بفرستید، نه شماره‌ی شخص دیگری. می‌توانید شماره‌ی خودتان را بنویسید تا کد پیامکی بیاید.');

            return;
        }
        if ($owner === '') {
            $this->start_otp($chat_id, $phone, $data);

            return;
        }

        $result = ZdpPlugin::instance()->channel_gateway()->link_verified_contact($phone, $this->channel . ':' . $chat_id);
        if (!empty($result['fallback'])) {
            $this->start_otp($chat_id, $phone, $data);

            return;
        }
        if (empty($result['success'])) {
            $this->api->send($chat_id, (string) ($result['message'] ?? 'اتصال ممکن نشد. لطفاً با پذیرش تماس بگیرید.'));

            return;
        }
        $this->complete_link($chat_id, $from_id, (int) $result['user_id'], (string) $result['mobile'], $data, '✅ شماره‌ی شما با دکمه‌ی ' . $this->api->label() . ' تأیید شد و این گفتگو بدون پیامک به حساب شما در سایت پیوند امن وصل شد.');
    }

    private function start_otp(string $chat_id, string $mobile, array $data): void
    {
        $result = ZdpPlugin::instance()->channel_gateway()->send_otp($mobile, $this->channel . ':' . $chat_id);
        if (!$result['success']) {
            $this->api->send($chat_id, $result['message']);

            return;
        }
        $data['mobile'] = (string) $result['mobile'];
        Pam_Store::save_session($this->channel, $chat_id, 'await_otp', $data);
        $this->api->send($chat_id, 'کد ۵ رقمی پیامک‌شده به ' . $this->fa_digits((string) $result['mobile']) . ' را بنویسید:', $this->cancel_keyboard());
    }

    private function verify_otp(string $chat_id, string $from_id, string $code, array $data): void
    {
        $mobile = (string) ($data['mobile'] ?? '');
        if ($mobile === '') {
            $this->ask_phone($chat_id, $data, (string) ($data['after'] ?? 'book'));

            return;
        }
        $result = ZdpPlugin::instance()->channel_gateway()->verify_otp($mobile, $code);
        if (!$result['success']) {
            $this->api->send($chat_id, $result['message']);

            return;
        }

        $this->complete_link($chat_id, $from_id, (int) $result['user_id'], $mobile, $data, '✅ شماره تأیید شد و این گفتگو به حساب شما در سایت پیوند امن وصل شد.');
    }

    /** اتصال گفتگو به حساب و ادامه‌ی همان کاری که مراجع پیش از تأیید شماره خواسته بود. */
    private function complete_link(string $chat_id, string $from_id, int $user_id, string $mobile, array $data, string $text): void
    {
        Pam_Store::link($this->channel, $from_id, $chat_id, $user_id, $mobile);
        $after = (string) ($data['after'] ?? 'book');
        unset($data['mobile'], $data['after']);
        Pam_Store::save_session($this->channel, $chat_id, '', $data);
        $this->api->send($chat_id, $text, $this->main_menu());

        if ($after === 'track') {
            $this->send_tracking($chat_id, $from_id, $data);
        } elseif ($after === 'receipt') {
            $this->ask_receipt($chat_id, $from_id, $data);
        } elseif ($after === 'message') {
            $this->ask_reception_message($chat_id, $from_id, $data);
        } elseif ($after === 'pkg') {
            $this->send_packages($chat_id, $from_id);
        } else {
            $this->begin_booking($chat_id, $from_id, $data);
        }
    }

    // ── رزرو ───────────────────────────────────────────────────────────

    private function begin_booking(string $chat_id, string $from_id, array $data): void
    {
        if (Pam_Store::linked_user($this->channel, $from_id) <= 0) {
            $this->ask_phone($chat_id, $data, 'book');

            return;
        }
        unset($data['service_id'], $data['date'], $data['time']);
        Pam_Store::save_session($this->channel, $chat_id, 'pick_service', $data);
        $this->send_service_picker($chat_id);
    }

    private function send_service_picker(string $chat_id): void
    {
        // ۱.۲۴.۱: دکمه فقط نام کوتاه خدمت؛ مبلغ‌ها در متن پیام (تا دکمه روی گوشی بریده نشود).
        $rows   = [];
        $prices = [];
        foreach ($this->services() as $s) {
            $rows[]   = [['text' => self::btn('🩺 ' . $s['name']), 'callback_data' => 's:' . $s['id']]];
            $prices[] = '• ' . $s['name'] . ': ' . $this->money((string) $s['price']);
        }
        if (!$rows) {
            $this->api->send($chat_id, 'فعلاً خدمتی برای رزرو آنلاین تعریف نشده. لطفاً با پذیرش تماس بگیرید.', $this->main_menu());

            return;
        }
        $rows[] = [['text' => self::BTN_X, 'callback_data' => 'x']];
        $this->api->send($chat_id, "مرحله ۱ از ۴ — نوع جلسه را انتخاب کنید:\n\n" . implode("\n", $prices) . "\n\n(جلسه فردی ۴۵ دقیقه، جلسه مشترک ۹۰ دقیقه)", ['inline_keyboard' => $rows]);
    }

    private function send_day_picker(string $chat_id, array $service): void
    {
        $grid = ZdpPlugin::instance()->booking()->get_booking_grid(14, (string) ($service['type'] ?? 'both'));
        $rows = [];
        $row  = [];
        foreach ($grid['days'] ?? [] as $day) {
            if (!empty($day['closed']) || !in_array('open', (array) ($day['slots'] ?? []), true)) {
                continue;
            }
            $row[] = ['text' => $day['weekday'] . ' ' . $this->fa_digits((string) $day['jalali_day']) . ' ' . $day['jalali_month'], 'callback_data' => 'd:' . $day['date']];
            if (count($row) === 2) {
                $rows[] = $row;
                $row    = [];
            }
        }
        if ($row) {
            $rows[] = $row;
        }
        if (!$rows) {
            $this->api->send($chat_id, 'در دو هفته‌ی آینده زمان خالی برای این نوع جلسه نیست. لطفاً با پذیرش تماس بگیرید: ' . $this->reception_phone(), $this->main_menu());

            return;
        }
        $rows[] = [['text' => '↩️ تغییر نوع جلسه', 'callback_data' => 'back'], ['text' => self::BTN_X, 'callback_data' => 'x']];
        $this->api->send($chat_id, 'مرحله ۲ از ۴ — «' . $service['name'] . "»\nروز را انتخاب کنید:", ['inline_keyboard' => $rows]);
    }

    private function send_time_picker(string $chat_id, array $service, string $date): void
    {
        $grid = ZdpPlugin::instance()->booking()->get_booking_grid(14, (string) ($service['type'] ?? 'both'));
        $times = [];
        $label = '';
        foreach ($grid['days'] ?? [] as $day) {
            if (($day['date'] ?? '') !== $date) {
                continue;
            }
            $label = $day['weekday'] . ' ' . $this->fa_digits((string) $day['jalali_day']) . ' ' . $day['jalali_month'];
            foreach ((array) ($day['slots'] ?? []) as $time => $state) {
                if ($state === 'open') {
                    $times[] = (string) $time;
                }
            }
        }
        if (!$times) {
            $this->api->send($chat_id, 'زمان‌های این روز همین حالا پر شد. لطفاً روز دیگری انتخاب کنید.');
            $this->send_day_picker($chat_id, $service);

            return;
        }
        $rows = [];
        foreach (array_chunk($times, 3) as $chunk) {
            $rows[] = array_map(fn ($t) => ['text' => $this->fa_digits($t), 'callback_data' => 't:' . $t], $chunk);
        }
        $rows[] = [['text' => '↩️ تغییر روز', 'callback_data' => 's:' . $service['id']], ['text' => self::BTN_X, 'callback_data' => 'x']];
        $this->api->send($chat_id, 'مرحله ۳ از ۴ — ' . $label . "\nساعت شروع جلسه را انتخاب کنید:", ['inline_keyboard' => $rows]);
    }

    private function receive_name(string $chat_id, string $from_id, string $text, array $data): void
    {
        $name = sanitize_text_field($text);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $this->api->send($chat_id, 'لطفاً نام و نام‌خانوادگی را درست بنویسید.');

            return;
        }
        $data['full_name'] = $name;
        Pam_Store::save_session($this->channel, $chat_id, 'confirm', $data);
        $this->api->send($chat_id, 'ممنون.', $this->main_menu());
        $this->send_summary($chat_id, Pam_Store::linked_user($this->channel, $from_id), $data);
    }

    /** ۱.۲۲.۰ — بعد از انتخاب ساعت: برنامه‌ی تماس (فقط جلسه‌ی آنلاین) ← نام (اگر نیست) ← خلاصه. */
    private function continue_after_time(string $chat_id, int $user_id, array $data): void
    {
        $service = $this->find_service((string) ($data['service_id'] ?? ''));
        if ($service && $this->is_online_service($service) && empty($data['online_app'])) {
            Pam_Store::save_session($this->channel, $chat_id, 'pick_app', $data);
            $this->api->send($chat_id, 'جلسه‌ی آنلاین از طریق کدام برنامه؟', ['inline_keyboard' => [
                [['text' => '📱 بله', 'callback_data' => 'app:bale'], ['text' => '💬 واتساپ', 'callback_data' => 'app:whatsapp']],
                [['text' => self::BTN_X, 'callback_data' => 'x']],
            ]]);

            return;
        }
        $full_name = (string) get_user_meta($user_id, 'zdp_full_name', true);
        if (mb_strlen($full_name) < 2) {
            Pam_Store::save_session($this->channel, $chat_id, 'await_name', $data);
            $this->api->send($chat_id, 'نام و نام‌خانوادگی خود را بنویسید:', $this->cancel_keyboard());

            return;
        }
        $data['full_name'] = $full_name;
        Pam_Store::save_session($this->channel, $chat_id, 'confirm', $data);
        $this->send_summary($chat_id, $user_id, $data);
    }

    private function is_online_service(array $service): bool
    {
        if (class_exists('\\ZoojDarman\\ClientPortal\\Booking')) {
            return \ZoojDarman\ClientPortal\Booking::is_online_service($service);
        }

        return (string) ($service['type'] ?? '') === 'online';
    }

    private static function app_label(string $app): string
    {
        return ['bale' => 'بله', 'whatsapp' => 'واتساپ'][$app] ?? '';
    }

    private function send_summary(string $chat_id, int $user_id, array $data): void
    {
        $service = $this->find_service((string) ($data['service_id'] ?? ''));
        if (!$service) {
            $this->send_service_picker($chat_id);

            return;
        }
        // ۱.۲۴.۲ — اعتبار بسته‌ی قابل‌استفاده برای همین خدمت (همان منطق پنل سایت با use_credit).
        $credit = $this->usable_credit($user_id, $service);
        $text = "مرحله ۴ از ۴ — خلاصه‌ی درخواست:\n" . self::SEP . "\n"
            . '• خدمت: ' . $service['name'] . "\n"
            . '• روز: ' . $this->jalali((string) $data['date']) . "\n"
            . '• ساعت: ' . $this->fa_digits((string) $data['time']) . "\n"
            . '• مبلغ: ' . $this->money((string) $service['price']) . "\n"
            . ($credit !== null ? '• اعتبار بسته‌ی شما: ' . $this->fa_digits((string) $credit['remaining']) . " جلسه باقی‌مانده\n" : '')
            . (!empty($data['online_app']) ? '• تماس جلسه از طریق: ' . self::app_label((string) $data['online_app']) . "\n" : '')
            . '• به نام: ' . $data['full_name'] . "\n" . self::SEP . "\n"
            . ($credit !== null
                ? "با «پرداخت با اعتبار بسته» یک جلسه از بسته‌تان کم می‌شود و پرداخت تازه‌ای لازم نیست.\nاگر ترجیح می‌دهید جداگانه بپردازید، «پرداخت جداگانه» را بزنید؛ آن نوبت بعد از بررسی پرداخت و تأیید نهایی پذیرش قطعی می‌شود."
                : 'با تأیید، درخواست نوبت ثبت می‌شود. نوبت بعد از بررسی پرداخت و تأیید نهایی پذیرش قطعی می‌شود.');
        $rows = $credit !== null
            ? [
                [['text' => '🎁 پرداخت با اعتبار بسته', 'callback_data' => 'ok:c']],
                [['text' => '💳 پرداخت جداگانه', 'callback_data' => 'ok:1']],
            ]
            : [[['text' => '✅ تأیید و ثبت درخواست', 'callback_data' => 'ok:1']]];
        $rows[] = [['text' => '↩️ تغییر', 'callback_data' => 'back'], ['text' => self::BTN_X, 'callback_data' => 'x']];
        $this->api->send($chat_id, $text, ['inline_keyboard' => $rows]);
    }

    /**
     * ۱.۲۴.۲ — بسته‌ی قابل‌استفاده‌ی مراجع برای این خدمت، از همان فیلتر هسته
     * (zdp_find_usable_package) که پنل سایت با use_credit به‌کار می‌برد.
     *
     * @return array{id:int, remaining:int}|null
     */
    private function usable_credit(int $user_id, array $service): ?array
    {
        if ($user_id <= 0 || !function_exists('apply_filters')) {
            return null;
        }
        $pkg = apply_filters('zdp_find_usable_package', null, $user_id, $service);
        if (!is_array($pkg) || empty($pkg['id'])) {
            return null;
        }

        return ['id' => (int) $pkg['id'], 'remaining' => max(1, (int) ($pkg['remaining'] ?? 1))];
    }

    /** ۱.۲۴.۲ — دکمه‌ی تأییدِ کهنه (خلاصه‌ی قبلی یا جلسه‌ی دیگر): هیچ کاری انجام نمی‌شود. */
    private function expired_button(string $chat_id, array $data): void
    {
        $this->api->send($chat_id, 'این دکمه منقضی شده است. لطفاً از منو دوباره شروع کنید.', $this->main_menu());
    }

    /** ۱.۲۴.۲ — «❌ انصراف»، «انصراف» یا /cancel (با یا بدون @نام‌ربات). */
    public static function is_cancel_text(string $text): bool
    {
        $text = trim($text);

        return $text === self::BTN_CANCEL || $text === 'انصراف' || (bool) preg_match('/^\/cancel(?:@[A-Za-z0-9_]+)?$/', $text);
    }

    private function create_booking(string $chat_id, int $user_id, array $data, bool $use_credit = false): void
    {
        if (empty($data['service_id']) || empty($data['date']) || empty($data['time']) || empty($data['full_name'])) {
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->api->send($chat_id, 'اطلاعات درخواست کامل نیست. لطفاً دوباره از «' . self::BTN_BOOK . '» شروع کنید.', $this->main_menu());

            return;
        }

        $booking = ZdpPlugin::instance()->booking();
        $input   = [
            'service_id'   => (string) $data['service_id'],
            'booking_date' => (string) $data['date'],
            'booking_time' => (string) $data['time'],
            'full_name'    => (string) $data['full_name'],
            'booking_source' => $this->channel,
            'online_app'   => (string) ($data['online_app'] ?? ''),
        ];
        // ۱.۲۴.۲: با اعتبار بسته دقیقاً مسیر سایت (use_credit): بدون مهلت پرداخت، سقف پرداخت‌نشده و جریمه‌ی عدم حضور.
        if ($use_credit) {
            $input['use_credit'] = true;
        }
        $result = $booking->create_booking_internal($user_id, $input);

        if (empty($result['success']) && !empty($result['data']['booking_blocked'])) {
            // ۱.۲۳.۰: رزرو آنلاین به‌خاطر نوبت‌های پرداخت‌نشده‌ی اخیر بسته است؛ انتخاب روز دوباره بی‌معناست.
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->api->send($chat_id, (string) ($result['data']['message'] ?? ''), $this->main_menu());

            return;
        }
        if (empty($result['success']) && !empty($result['data']['unpaid_cap'])) {
            // ۱.۲۲.۰: سقف نوبت پرداخت‌نشده → همان پیام + دکمه‌های پرداخت/رسید نوبت قبلی (نه انتخاب روز دوباره).
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->send_cap_refusal($chat_id, $user_id, (string) ($result['data']['message'] ?? ''));

            return;
        }
        if (empty($result['success'])) {
            $this->api->send($chat_id, (string) ($result['data']['message'] ?? 'ثبت نوبت ناموفق بود.'));
            $service = $this->find_service((string) $data['service_id']);
            if ($service) {
                Pam_Store::save_session($this->channel, $chat_id, 'pick_day', ['service_id' => $service['id']] + $this->keep($data));
                $this->send_day_picker($chat_id, $service);
            } else {
                $this->reset($chat_id, $data['start_param'] ?? null);
            }

            return;
        }

        $booking_id = (int) ($result['data']['booking_id'] ?? 0);
        if ($booking_id > 0) {
            ZdpPlugin::instance()->channel_gateway()->mark_booking_source($booking_id, $this->channel);
        }
        do_action('pam_booking_created_via_channel', $booking_id, $this->channel, $data['start_param'] ?? '');

        if (!empty($result['data']['manual_payment'])) {
            $keep = $this->keep($data);
            $keep['receipt_booking'] = $booking_id;
            Pam_Store::save_session($this->channel, $chat_id, 'await_receipt', $keep);
            $service = $this->find_service((string) $data['service_id']);
            $this->api->send($chat_id, "✅ درخواست نوبت شما ثبت شد (شماره " . $this->fa_digits((string) $booking_id) . ").\n\n"
                . 'مبلغ ' . $this->money((string) ($service['price'] ?? '')) . " را به یکی از کارت‌های زیر واریز کنید:\n\n"
                . $this->cards_text((array) ($result['data']['cards'] ?? []))
                . "\n\nسپس همین‌جا عکس رسید را بفرستید. بعد از بررسی رسید و تأیید نهایی پذیرش، نتیجه از همین ربات به شما اعلام می‌شود."
                . (!empty($result['data']['hold_text']) ? "\n\n⏳ " . (string) $result['data']['hold_text'] : ''), $this->main_menu());
            if ($booking_id > 0 && $this->wallet_buttons()) {
                $this->api->send($chat_id, 'یا بدون کارت‌به‌کارت، مستقیم از کیف پول بله بپردازید:', ['inline_keyboard' => [
                    [['text' => '👛 پرداخت با کیف پول بله', 'callback_data' => 'wpay:' . $booking_id]],
                ]]);
            }

            return;
        }

        if (!empty($result['data']['credit_used'])) {
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->api->send($chat_id, '✅ ' . (string) ($result['data']['message'] ?? 'نوبت با اعتبار بسته ثبت شد.'), $this->main_menu());

            return;
        }

        if (!empty($result['data']['redirect'])) {
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->api->send($chat_id, "✅ درخواست ثبت شد. برای پرداخت روی دکمه بزنید:", ['inline_keyboard' => [[['text' => '💳 پرداخت آنلاین', 'url' => (string) $result['data']['redirect']]]]]);

            return;
        }

        $this->reset($chat_id, $data['start_param'] ?? null);
        $this->api->send($chat_id, '✅ ' . (string) ($result['data']['message'] ?? 'درخواست نوبت ثبت شد.'), $this->main_menu());
    }

    // ── رسید ───────────────────────────────────────────────────────────

    private function ask_receipt(string $chat_id, string $from_id, array $data): void
    {
        $user_id = Pam_Store::linked_user($this->channel, $from_id);
        if ($user_id <= 0) {
            $this->ask_phone($chat_id, $data, 'receipt');

            return;
        }
        $pending = ZdpPlugin::instance()->booking()->get_pending_manual_payment_booking($user_id);
        if (!$pending) {
            // ۱.۲۱.۰: مهلت پرداخت تمام شده ولی مراجع شاید واریز کرده — رسید دیرهنگام پذیرفته می‌شود.
            $late = $this->late_receipt_booking($user_id);
            if ($late) {
                $keep = $this->keep($data);
                $keep['receipt_booking'] = (int) $late->id;
                Pam_Store::save_session($this->channel, $chat_id, 'await_receipt', $keep);
                $this->api->send($chat_id, 'مهلت پرداخت نوبت ' . $this->jalali((string) $late->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $late->booking_time, 0, 5))
                    . ' تمام شده است. اگر مبلغ را واریز کرده‌اید، عکس رسید را همین‌جا بفرستید تا پذیرش بررسی کند؛ وگرنه برای نوبت تازه «' . self::BTN_BOOK . '» را بزنید.', $this->main_menu());

                return;
            }
            $this->api->send($chat_id, 'نوبتی منتظر رسید واریز ندارید. برای ثبت نوبت «' . self::BTN_BOOK . '» را بزنید.', $this->main_menu());

            return;
        }
        $keep = $this->keep($data);
        $keep['receipt_booking'] = (int) $pending->id;
        Pam_Store::save_session($this->channel, $chat_id, 'await_receipt', $keep);
        $cards = get_option('zdp_manual_payment_cards', []);
        $this->api->send($chat_id, 'برای نوبت ' . $this->jalali((string) $pending->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $pending->booking_time, 0, 5))
            . ' مبلغ ' . $this->money((string) $pending->price) . " را به یکی از کارت‌های زیر واریز کنید و عکس رسید را همین‌جا بفرستید:\n\n" . $this->cards_text(is_array($cards) ? $cards : []), $this->main_menu());
    }

    private function handle_receipt_file(string $chat_id, string $from_id, string $file_id, array $data): void
    {
        $user_id = Pam_Store::linked_user($this->channel, $from_id);
        if ($user_id <= 0) {
            $this->ask_phone($chat_id, $data, 'receipt');

            return;
        }
        $booking_id = (int) ($data['receipt_booking'] ?? 0);
        $package_id = (int) ($data['receipt_package'] ?? 0);
        if ($booking_id <= 0 && $package_id <= 0) {
            $pending    = ZdpPlugin::instance()->booking()->get_pending_manual_payment_booking($user_id);
            $pending    = $pending ?: $this->late_receipt_booking($user_id);
            $booking_id = $pending ? (int) $pending->id : 0;
            if ($booking_id <= 0) {
                $pkg        = $this->pending_package_without_receipt($user_id);
                $package_id = $pkg ? (int) $pkg->id : 0;
            }
        }
        if ($package_id > 0 && $booking_id <= 0) {
            $this->handle_package_receipt_file($chat_id, $user_id, $package_id, $file_id, $data);

            return;
        }
        if ($booking_id <= 0) {
            $this->api->send($chat_id, 'نوبتی منتظر رسید واریز پیدا نشد. اگر سؤالی دارید «' . self::BTN_CONTACT . '» را بزنید.', $this->main_menu());

            return;
        }

        $bytes = $this->api->download($file_id);
        if ($bytes === '') {
            $this->api->send($chat_id, 'دریافت فایل ممکن نشد. لطفاً عکس رسید را دوباره بفرستید (حداکثر ۵ مگابایت).');

            return;
        }
        $result = ZdpPlugin::instance()->channel_gateway()->store_booking_receipt($user_id, $booking_id, $bytes, $this->channel);
        if (!$result['success']) {
            $this->api->send($chat_id, $result['message']);

            return;
        }
        $this->reset($chat_id, $data['start_param'] ?? null);
        $outcome = (string) ($result['outcome'] ?? 'normal');
        if ($outcome === 'late_slot_taken') {
            $this->api->send($chat_id, "🧾 رسید شما دریافت و ثبت شد، اما مهلت پرداخت این نوبت تمام شده بود و این زمان دیگر آزاد نیست.\nهمکاران پذیرش برای بازگرداندن وجه یا تعیین زمان دیگر با شما تماس می‌گیرند.", $this->main_menu());

            return;
        }
        $this->api->send($chat_id, ($outcome === 'late_revived' ? "🧾 مهلت پرداخت گذشته بود، اما این زمان هنوز آزاد بود و نوبت برای شما نگه داشته شد.\n" : '')
            . "🧾 رسید دریافت شد و برای بررسی به پذیرش رفت.\nبعد از بررسی رسید و تأیید نهایی نوبت، نتیجه از همین ربات اعلام می‌شود.", $this->main_menu());
    }

    /** ۱.۲۱.۰: نوبتِ منقضی‌شده با مهلت پرداخت که هنوز رسید دیرهنگام می‌پذیرد (اگر هسته پشتیبانی کند). */
    private function late_receipt_booking(int $user_id): ?object
    {
        $booking = ZdpPlugin::instance()->booking();

        return method_exists($booking, 'get_late_receipt_booking') ? $booking->get_late_receipt_booking($user_id) : null;
    }

    private function extract_image_file_id(array $msg): string
    {
        if (!empty($msg['photo']) && is_array($msg['photo'])) {
            $best = end($msg['photo']);

            return is_array($best) ? (string) ($best['file_id'] ?? '') : '';
        }
        if (!empty($msg['document']) && is_array($msg['document'])) {
            $mime = (string) ($msg['document']['mime_type'] ?? '');
            if (in_array($mime, ['image/jpeg', 'image/png'], true)) {
                return (string) ($msg['document']['file_id'] ?? '');
            }
        }

        return '';
    }

    // ── پیگیری و پیام ─────────────────────────────────────────────────

    private function send_tracking(string $chat_id, string $from_id, array $data): void
    {
        $user_id = Pam_Store::linked_user($this->channel, $from_id);
        if ($user_id <= 0) {
            $this->ask_phone($chat_id, $data, 'track');

            return;
        }
        $rows = array_slice((array) ZdpPlugin::instance()->booking()->get_bookings_for_user($user_id), 0, 5);
        if (!$rows) {
            $this->api->send($chat_id, 'هنوز نوبتی ثبت نکرده‌اید.', $this->main_menu());

            return;
        }
        $lines   = ['🗓 آخرین نوبت‌های شما:'];
        $buttons = [];
        $can_rs  = class_exists('\\ZoojDarman\\ClientPortal\\Booking');
        foreach ($rows as $b) {
            $when    = $this->jalali((string) $b->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $b->booking_time, 0, 5));
            $line    = '• ' . $b->service_name . ' — ' . $when . "\n  وضعیت: " . $this->status_text($b);
            // ۱.۲۲.۰: جابه‌جایی یک‌باره تا ۲۴ ساعت پیش از جلسه؛ لغو توسط مراجع وجود ندارد.
            $why = $can_rs ? \ZoojDarman\ClientPortal\Booking::reschedule_eligibility($b) : 'state';
            if ($why === 'ok') {
                $buttons[] = [['text' => self::btn('🔁 جابه‌جایی ' . $this->jalali_day_month((string) $b->booking_date) . '، ' . $this->fa_digits(substr((string) $b->booking_time, 0, 5))), 'callback_data' => 'rs:' . (int) $b->id]];
            } elseif ($why === 'too_late' && \ZoojDarman\ClientPortal\Booking::session_ts($b) > time()) {
                $line .= "\n  کمتر از ۲۴ ساعت به جلسه مانده؛ برای جابه‌جایی با پذیرش تماس بگیرید: " . $this->reception_phone();
            } elseif ($why === 'used' && \ZoojDarman\ClientPortal\Booking::session_ts($b) > time()) {
                $line .= "\n  این نوبت یک‌بار جابه‌جا شده؛ برای تغییر دوباره با پذیرش تماس بگیرید.";
            }
            $lines[] = $line;
        }
        $this->api->send($chat_id, implode("\n", $lines), $buttons ? ['inline_keyboard' => $buttons] : $this->main_menu());
    }

    private function ask_reception_message(string $chat_id, string $from_id, array $data): void
    {
        if (Pam_Store::linked_user($this->channel, $from_id) <= 0) {
            $this->ask_phone($chat_id, $data, 'message');

            return;
        }
        Pam_Store::save_session($this->channel, $chat_id, 'await_message', $this->keep($data));
        $this->api->send($chat_id, "پیام خود را برای پذیرش بنویسید. پاسخ را همکاران پذیرش در ساعات کاری می‌دهند.\nلطفاً جزئیات درمانی را اینجا ننویسید.", $this->cancel_keyboard());
    }

    private function receive_reception_message(string $chat_id, string $from_id, string $text): void
    {
        $user_id = Pam_Store::linked_user($this->channel, $from_id);
        if ($user_id <= 0 || !ZdpPlugin::instance()->channel_gateway()->send_message_to_reception($user_id, $text, $this->api->label())) {
            $this->api->send($chat_id, 'پیام ثبت نشد. لطفاً متن کامل‌تری بنویسید یا با پذیرش تماس بگیرید.');

            return;
        }
        $this->reset($chat_id);
        $this->api->send($chat_id, 'پیام شما برای پذیرش ثبت شد. پاسخ در پنل مراجعان سایت هم دیده می‌شود.', $this->main_menu());
    }

    // ── اعلان تغییر وضعیت نوبت ─────────────────────────────────────

    /**
     * ۱.۱۷.۰: پیام آزاد به همه‌ی گفتگوهای بله‌ی متصل به این مراجع (رد رسید،
     * دریافت پرداخت). اگر ربات خاموش است یا گفتگویی متصل نیست، کاری نمی‌کند.
     *
     * @return int تعداد گفتگوهایی که پیام برایشان فرستاده شد
     */
    public static function notify_user(int $user_id, string $text, ?array $markup = null): int
    {
        if ($user_id <= 0) {
            return 0;
        }
        $n = 0;
        // ۱.۲۴.۰: همه‌ی کانال‌های روشن (بله و تلگرام)، هرکدام فقط گفتگوهای متصلِ خودش.
        foreach (self::enabled_channels() as $channel) {
            $chats = Pam_Store::chats_for_user($channel, $user_id);
            if (!$chats) {
                continue;
            }
            $bot = self::for_channel($channel);
            $m   = $channel === self::CHANNEL ? $markup : self::strip_wallet($markup);
            foreach ($chats as $chat_id) {
                $bot->api->send($chat_id, $text, $m);
            }
            $n += count($chats);
        }

        return $n;
    }

    /** ۱.۲۴.۰ — دکمه‌های کیف پول بله (wpay:) در کانال‌های دیگر حذف می‌شوند. */
    private static function strip_wallet(?array $markup): ?array
    {
        if ($markup === null || !isset($markup['inline_keyboard']) || !is_array($markup['inline_keyboard'])) {
            return $markup;
        }
        $rows = [];
        foreach ($markup['inline_keyboard'] as $row) {
            $row = array_values(array_filter((array) $row, static fn ($b) => !is_array($b) || !str_starts_with((string) ($b['callback_data'] ?? ''), 'wpay:')));
            if ($row) {
                $rows[] = $row;
            }
        }

        return $rows ? ['inline_keyboard' => $rows] + $markup : null;
    }

    public static function on_booking_status_changed(int $booking_id, string $old_status, string $new_status): void
    {
        if ($old_status === $new_status || !self::enabled_channels()) {
            return;
        }
        $booking = ZdpPlugin::instance()->booking()->get_booking($booking_id);
        if (!$booking) {
            return;
        }
        // ۱.۲۲.۰: «انجام شده» → نظرسنجی کوتاه + «رزرو جلسه‌ی بعد» (یک‌بار برای هر نوبت).
        if ($new_status === 'انجام شده') {
            self::send_survey($booking);

            return;
        }
        // ۱.۲۱.۰: پایان مهلت پرداخت پیام اختصاصی خودش را دارد (Payment_Hold)؛ متن عمومی «ناموفق» دوباره نرود.
        if ($new_status === 'ناموفق' && !empty($booking->hold_expired_at)) {
            return;
        }
        $bot  = self::for_channel(self::CHANNEL);
        $when = $bot->jalali((string) $booking->booking_date) . ' ساعت ' . $bot->fa_digits(substr((string) $booking->booking_time, 0, 5));
        $map  = [
            'تایید شده' => '✅ نوبت شما برای ' . $when . ' تأیید شد.',
            'فعال'      => '✅ نوبت شما برای ' . $when . ' تأیید شد.',
            'لغو شده'   => 'نوبت ' . $when . ' لغو شد. برای هماهنگی با پذیرش تماس بگیرید.',
            'ناموفق'    => 'پرداخت نوبت ' . $when . ' تأیید نشد. برای پیگیری «' . self::BTN_CONTACT . '» را بزنید.',
        ];
        if (!isset($map[$new_status])) {
            return;
        }
        foreach (self::enabled_channels() as $channel) {
            $cbot = self::for_channel($channel);
            foreach (Pam_Store::chats_for_user($channel, (int) $booking->user_id) as $chat_id) {
                $cbot->api->send($chat_id, $map[$new_status]);
            }
        }
    }

    // ── ۱.۲۲.۰: سقف نوبت پرداخت‌نشده ─────────────────────────────────

    /** پیام سقف + دکمه‌های پرداخت/ارسال رسید همان نوبت پرداخت‌نشده (به‌جای انتخاب روز دوباره). */
    private function send_cap_refusal(string $chat_id, int $user_id, string $message): void
    {
        $booking = ZdpPlugin::instance()->booking();
        $pending = null;
        // همان نوبتی که سقف را پر کرده: پرداخت‌نشده با مهلت باز (جدیدترین).
        foreach ((array) $booking->get_bookings_for_user($user_id) as $b) {
            if (is_object($b) && in_array((string) $b->status, ['در انتظار تایید واریز', 'در انتظار پرداخت'], true)
                && !empty($b->hold_expires_at) && (string) $b->hold_expires_at >= gmdate('Y-m-d H:i:s')
                && ($pending === null || (int) $b->id > (int) $pending->id)) {
                $pending = $b;
            }
        }
        if ($pending === null && method_exists($booking, 'get_pending_manual_payment_booking')) {
            $pending = $booking->get_pending_manual_payment_booking($user_id);
        }
        $text    = $message !== '' ? $message : 'شما نوبت پرداخت‌نشده دارید. لطفاً ابتدا هزینه‌ی همان نوبت را بپردازید.';
        $rows    = [];
        if ($pending) {
            $text .= "\n\nنوبت پرداخت‌نشده‌ی شما:\n• " . (string) ($pending->service_name ?? 'نوبت مشاوره') . "\n• "
                . $this->jalali((string) $pending->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $pending->booking_time, 0, 5))
                . "\n• مبلغ: " . $this->money((string) $pending->price);
            // ۱.۲۴.۲: نوبتی که رسیدش رسیده با کیف پول پرداخت‌شدنی نیست (پرداخت دوباره).
            if ($this->wallet_buttons() && !self::booking_has_receipt($pending)) {
                $rows[] = [['text' => '👛 پرداخت با کیف پول بله', 'callback_data' => 'wpay:' . (int) $pending->id]];
            }
            $rows[] = [['text' => empty($pending->receipt_path) ? '🧾 کارت‌به‌کارت و ارسال رسید' : '🧾 ارسال رسید دیگر', 'callback_data' => 'm:receipt']];
        }
        $rows[] = [['text' => '🗓 نوبت‌های من', 'callback_data' => 'm:my']];
        $this->api->send($chat_id, $text, ['inline_keyboard' => $rows]);
    }

    /** ۱.۲۴.۲ — رسید کارت‌به‌کارت برای این نوبت ثبت شده (receipt_path یا رسید در انتظار)؟ */
    public static function booking_has_receipt(object $b): bool
    {
        if ((string) ($b->receipt_path ?? '') !== '') {
            return true;
        }

        return class_exists('\\ZoojDarman\\ClientPortal\\Booking_Receipts') && (int) ($b->id ?? 0) > 0
            && \ZoojDarman\ClientPortal\Booking_Receipts::pending_for_booking((int) $b->id) !== null;
    }

    // ── ۱.۲۲.۰: جابه‌جایی نوبت توسط مراجع ─────────────────────────────

    /** نوبتِ خودِ مراجع که هنوز طبق قواعد جابه‌جاشدنی است؛ وگرنه پیام مناسب و null. */
    private function reschedulable(string $chat_id, int $user_id, int $booking_id): ?object
    {
        $booking = ZdpPlugin::instance()->booking();
        $b       = $booking_id > 0 ? $booking->get_booking($booking_id) : null;
        if (!$b || (int) $b->user_id !== $user_id || !class_exists('\\ZoojDarman\\ClientPortal\\Booking')) {
            $this->api->send($chat_id, 'نوبت پیدا نشد.', $this->main_menu());

            return null;
        }
        $why = \ZoojDarman\ClientPortal\Booking::reschedule_eligibility($b);
        if ($why === 'ok') {
            return $b;
        }
        $msg = [
            'too_late' => 'کمتر از ۲۴ ساعت به این جلسه مانده است و جابه‌جایی از ' . $this->bot_word() . ' ممکن نیست. لطفاً با پذیرش تماس بگیرید: ' . $this->reception_phone(),
            'used'     => 'این نوبت یک‌بار جابه‌جا شده است. برای تغییر دوباره با پذیرش تماس بگیرید: ' . $this->reception_phone(),
        ][$why] ?? 'این نوبت قابل جابه‌جایی نیست.';
        $this->api->send($chat_id, $msg, $this->main_menu());

        return null;
    }

    private function start_reschedule(string $chat_id, int $user_id, int $booking_id, array $data): void
    {
        $b = $this->reschedulable($chat_id, $user_id, $booking_id);
        if (!$b) {
            return;
        }
        $open = ZdpPlugin::instance()->booking()->reschedule_open_slots($b);
        $rows = [];
        $row  = [];
        foreach (array_keys($open) as $date) {
            $row[] = ['text' => $this->jalali_short((string) $date), 'callback_data' => 'rd:' . $date];
            if (count($row) === 2) {
                $rows[] = $row;
                $row    = [];
            }
        }
        if ($row) {
            $rows[] = $row;
        }
        if (!$rows) {
            $this->api->send($chat_id, 'در دو هفته‌ی آینده زمان خالی دیگری برای این نوع جلسه نیست. لطفاً با پذیرش تماس بگیرید: ' . $this->reception_phone(), $this->main_menu());

            return;
        }
        $keep               = $this->keep($data);
        $keep['rs_booking'] = (int) $b->id;
        Pam_Store::save_session($this->channel, $chat_id, 'rs_day', $keep);
        $rows[] = [['text' => self::BTN_X, 'callback_data' => 'x']];
        $this->api->send($chat_id, '🔁 جابه‌جایی نوبت «' . (string) $b->service_name . '» — ' . $this->jalali((string) $b->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $b->booking_time, 0, 5))
            . "\nهر نوبت فقط یک‌بار جابه‌جا می‌شود؛ مبلغ و پرداخت همان می‌ماند.\nروز تازه را انتخاب کنید:", ['inline_keyboard' => $rows]);
    }

    private function reschedule_pick_day(string $chat_id, int $user_id, string $date, array $data): void
    {
        $b = $this->reschedulable($chat_id, $user_id, (int) ($data['rs_booking'] ?? 0));
        if (!$b || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return;
        }
        $times = ZdpPlugin::instance()->booking()->reschedule_open_slots($b)[$date] ?? [];
        if (!$times) {
            $this->api->send($chat_id, 'زمان‌های این روز همین حالا پر شد. لطفاً روز دیگری انتخاب کنید.');
            $this->start_reschedule($chat_id, $user_id, (int) $b->id, $data);

            return;
        }
        $data['rs_date'] = $date;
        unset($data['rs_time']); // ۱.۲۴.۲: ساعتِ انتخابِ قبلی با روز تازه نمی‌ماند.
        Pam_Store::save_session($this->channel, $chat_id, 'rs_time', $data);
        $rows = [];
        foreach (array_chunk($times, 3) as $chunk) {
            $rows[] = array_map(fn ($t) => ['text' => $this->fa_digits($t), 'callback_data' => 'rt:' . $t], $chunk);
        }
        $rows[] = [['text' => '↩️ تغییر روز', 'callback_data' => 'rs:' . (int) $b->id], ['text' => self::BTN_X, 'callback_data' => 'x']];
        $this->api->send($chat_id, $this->jalali($date) . "\nساعت تازه را انتخاب کنید:", ['inline_keyboard' => $rows]);
    }

    private function reschedule_pick_time(string $chat_id, int $user_id, string $time, array $data): void
    {
        $b = $this->reschedulable($chat_id, $user_id, (int) ($data['rs_booking'] ?? 0));
        if (!$b || empty($data['rs_date']) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            return;
        }
        $data['rs_time'] = $time;
        Pam_Store::save_session($this->channel, $chat_id, 'rs_confirm', $data);
        $this->api->send($chat_id, "جابه‌جایی نوبت:\n• از: " . $this->jalali((string) $b->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $b->booking_time, 0, 5))
            . "\n• به: " . $this->jalali((string) $data['rs_date']) . ' ساعت ' . $this->fa_digits($time)
            . "\n\nبعد از تأیید، زمان قبلی آزاد می‌شود و این نوبت دیگر از " . $this->bot_word() . ' جابه‌جا نمی‌شود.', ['inline_keyboard' => [
                [['text' => '✅ تأیید جابه‌جایی', 'callback_data' => 'rk:1']],
                [['text' => '↩️ تغییر روز', 'callback_data' => 'rs:' . (int) $b->id], ['text' => self::BTN_X, 'callback_data' => 'x']],
            ]]);
    }

    private function reschedule_confirm(string $chat_id, int $user_id, array $data): void
    {
        $id = (int) ($data['rs_booking'] ?? 0);
        if ($id <= 0 || empty($data['rs_date']) || empty($data['rs_time'])) {
            $this->api->send($chat_id, 'اطلاعات جابه‌جایی کامل نیست. لطفاً از «🗓 نوبت‌های من» دوباره شروع کنید.', $this->main_menu());

            return;
        }
        $r = ZdpPlugin::instance()->booking()->reschedule_booking($id, $user_id, (string) $data['rs_date'], (string) $data['rs_time']);
        $this->reset($chat_id, $data['start_param'] ?? null);
        if (empty($r['success'])) {
            $this->api->send($chat_id, (string) $r['message'], $this->main_menu());

            return;
        }
        $this->api->send($chat_id, '✅ نوبت شما به ' . $this->jalali((string) $data['rs_date']) . ' ساعت ' . $this->fa_digits((string) $data['rs_time']) . ' منتقل شد. پذیرش هم باخبر شد.', $this->main_menu());
    }

    // ── ۱.۲۲.۰: یادآوری جلسه و نظرسنجی بعد از جلسه ───────────────────

    /** متن یادآوری ۲۴ ساعته یا ۲ ساعته؛ برای جلسه‌ی آنلاین می‌گوید کلینیک از کدام برنامه تماس می‌گیرد. */
    public static function reminder_text(object $b, string $which): string
    {
        $bot  = self::for_channel(self::CHANNEL);
        $time = $bot->fa_digits(substr((string) $b->booking_time, 0, 5));
        $text = $which === '2h'
            ? '⏰ جلسه‌ی «' . (string) $b->service_name . '» شما امروز ساعت ' . $time . ' (حدود ۲ ساعت دیگر) برگزار می‌شود.'
            : '⏰ یادآوری: جلسه‌ی «' . (string) $b->service_name . '» شما ' . $bot->jalali((string) $b->booking_date) . ' ساعت ' . $time . ' است.';
        $app     = (string) ($b->online_app ?? '');
        $booking = ZdpPlugin::instance()->booking();
        $remote  = $app !== '' || (method_exists($booking, 'is_remote_booking') && $booking->is_remote_booking($b));
        if ($app !== '' && self::app_label($app) !== '') {
            $text .= "\n📞 کلینیک در زمان جلسه از طریق «" . self::app_label($app) . '» با شما تماس می‌گیرد.';
        } elseif ($remote) {
            $text .= "\n📞 کلینیک در زمان جلسه با شما تماس می‌گیرد.";
        } else {
            $text .= "\n📍 لطفاً چند دقیقه زودتر در کلینیک حاضر باشید.";
        }
        if ($which !== '2h') {
            $text .= "\nبرای هر تغییری با پذیرش تماس بگیرید: " . $bot->reception_phone();
        }

        return $text;
    }

    /** بعد از «انجام شده»: امتیاز ۱ تا ۵ + «رزرو جلسه‌ی بعد»؛ فقط یک‌بار و فقط برای گفتگوهای متصل. */
    public static function send_survey(object $booking): bool
    {
        // ۱.۲۴.۰: گفتگوهای متصل مراجع در همه‌ی کانال‌های روشن (بله و تلگرام).
        $targets = [];
        foreach (self::enabled_channels() as $channel) {
            foreach (Pam_Store::chats_for_user($channel, (int) $booking->user_id) as $chat_id) {
                $targets[] = [$channel, $chat_id];
            }
        }
        $core  = ZdpPlugin::instance()->booking();
        if (!$targets || !method_exists($core, 'claim_once') || !$core->claim_once((int) $booking->id, 'survey_sent_at')) {
            return false;
        }
        $bot   = self::for_channel(self::CHANNEL);
        $stars = [];
        for ($n = 1; $n <= 5; $n++) {
            $stars[] = ['text' => $bot->fa_digits((string) $n) . ' ⭐', 'callback_data' => 'sv:' . (int) $booking->id . ':' . $n];
        }
        $markup = ['inline_keyboard' => [$stars, [['text' => '📅 رزرو جلسه‌ی بعد', 'callback_data' => 'm:book']]]];
        $text   = '🌿 جلسه‌ی «' . (string) $booking->service_name . "» شما برگزار شد. ممنون که به ما اعتماد کردید.\n"
            . 'از ۱ تا ۵ چقدر از این جلسه راضی بودید؟ (نظر شما بی‌نام ثبت می‌شود)';
        foreach ($targets as [$channel, $chat_id]) {
            self::for_channel($channel)->api->send($chat_id, $text, $markup);
        }

        return true;
    }

    private function receive_survey_rating(string $chat_id, int $user_id, string $value, array $data): void
    {
        [$bid, $n] = array_pad(explode(':', $value, 2), 2, '0');
        $bid    = (int) $bid;
        $rating = (int) $n;
        $core   = ZdpPlugin::instance()->booking();
        $b      = $bid > 0 ? $core->get_booking($bid) : null;
        if (!$b || (int) $b->user_id !== $user_id || (string) $b->status !== 'انجام شده' || $rating < 1 || $rating > 5) {
            $this->api->send($chat_id, 'این نظرسنجی معتبر نیست.', $this->main_menu());

            return;
        }
        $plugin = ZdpPlugin::instance();
        if (!method_exists($core, 'claim_once') || !method_exists($plugin, 'survey') || !$core->claim_once($bid, 'survey_done_at')) {
            $this->api->send($chat_id, 'نظر شما برای این جلسه قبلاً ثبت شده است. ممنون 🌿', $this->main_menu());

            return;
        }
        $survey_id = (int) $plugin->survey()->record_bot_feedback($rating, $this->channel);
        $keep      = $this->keep($data);
        if ($survey_id > 0) {
            $keep['survey_id'] = $survey_id;
            Pam_Store::save_session($this->channel, $chat_id, 'await_survey_comment', $keep);
        }
        $this->api->send($chat_id, 'ممنون از امتیاز شما 🌿' . "\nاگر دوست دارید، نظر یا پیشنهادتان را در یک پیام بنویسید (اختیاری؛ لطفاً جزئیات درمانی ننویسید).", ['inline_keyboard' => [
            [['text' => '📅 رزرو جلسه‌ی بعد', 'callback_data' => 'm:book']],
            [['text' => '🙂 نظری ندارم', 'callback_data' => 'svx']],
        ]]);
    }

    private function receive_survey_comment(string $chat_id, string $text, array $data): void
    {
        $plugin = ZdpPlugin::instance();
        if (method_exists($plugin, 'survey')) {
            $plugin->survey()->add_bot_comment((int) ($data['survey_id'] ?? 0), $text);
        }
        $this->reset($chat_id, $data['start_param'] ?? null);
        $this->api->send($chat_id, 'نظر شما ثبت شد. ممنون 🌿', ['inline_keyboard' => [[['text' => '📅 رزرو جلسه‌ی بعد', 'callback_data' => 'm:book']]]]);
    }

    /** ۱.۲۲.۰ — پاسخ پذیرش از پیشخوان به گفتگوهای متصل مراجع (بله و از ۱.۲۴.۰ تلگرام) هم می‌رود. */
    public static function on_message_replied(int $msg_id, int $user_id, string $reply): void
    {
        $reply = trim($reply);
        if ($user_id > 0 && $reply !== '') {
            // ۱.۲۴.۲: متن بلندتر از ۴۰۹۶ نویسه در Pam_Bale_Api::send چندبخشی فرستاده می‌شود.
            self::notify_user($user_id, "پاسخ پذیرش:\n" . $reply);
        }
    }

    // ── ۱.۲۲.۰: خرید بسته در بازو (کارت‌به‌کارت) ───────────────────────

    private function packages_core(): ?object
    {
        $plugin = ZdpPlugin::instance();
        if (!method_exists($plugin, 'packages') || !class_exists('\\ZoojDarman\\ClientPortal\\Packages') || !\ZoojDarman\ClientPortal\Packages::enabled()) {
            return null;
        }
        $pk = $plugin->packages();

        return method_exists($pk, 'offers_for_service') ? $pk : null;
    }

    private function pending_package_without_receipt(int $user_id): ?object
    {
        $plugin = ZdpPlugin::instance();
        if (!method_exists($plugin, 'packages')) {
            return null;
        }
        foreach ((array) $plugin->packages()->get_packages_for_user($user_id) as $p) {
            if (is_object($p) && (string) $p->status === 'pending_receipt' && (string) ($p->receipt_path ?? '') === '' && !str_starts_with((string) ($p->authority ?? ''), 'BW:')) {
                return $p;
            }
        }

        return null;
    }

    private function package_pick_service(string $chat_id, string $service_id, array $data): void
    {
        $pk      = $this->packages_core();
        $service = $this->find_service($service_id);
        $offers  = ($pk && $service) ? $pk->offers_for_service((string) $service['id']) : [];
        if (!$offers) {
            $this->api->send($chat_id, 'برای این خدمت بسته‌ای قابل خرید نیست. با پذیرش تماس بگیرید: ' . $this->reception_phone(), $this->main_menu());

            return;
        }
        $keep                = $this->keep($data);
        $keep['pkg_service'] = (string) $service['id'];
        Pam_Store::save_session($this->channel, $chat_id, 'pkg_pick', $keep);
        // ۱.۲۴.۱: دکمه‌ها کوتاه («🎁 ۱۰ جلسه · ۸+۲ هدیه»)، دو تا در هر ردیف؛ متن کامل و مبلغ در خود پیام.
        $btns  = [];
        $lines = ['🎁 بسته‌های «' . (string) $service['name'] . '»', ''];
        foreach ($offers as $o) {
            $btns[]  = ['text' => $this->offer_button($o), 'callback_data' => 'pko:' . (int) $o['total']];
            $lines[] = '• ' . $o['label'] . "\n   مبلغ: " . $this->money((string) $o['amount']);
        }
        $lines[] = '';
        $lines[] = 'یکی را انتخاب کنید:';
        $rows    = array_chunk($btns, 2);
        $rows[]  = [['text' => self::BTN_X, 'callback_data' => 'x']];
        $this->api->send($chat_id, implode("\n", $lines), ['inline_keyboard' => $rows]);
    }

    private function package_offer(string $service_id, int $total): ?array
    {
        $pk = $this->packages_core();
        foreach ($pk ? $pk->offers_for_service($service_id) : [] as $o) {
            if ((int) $o['total'] === $total) {
                return $o;
            }
        }

        return null;
    }

    private function package_pick_offer(string $chat_id, int $total, array $data): void
    {
        $sid     = (string) ($data['pkg_service'] ?? '');
        $service = $this->find_service($sid);
        $offer   = $service ? $this->package_offer($sid, $total) : null;
        if (!$offer) {
            $this->api->send($chat_id, 'این بسته دیگر در دسترس نیست. لطفاً دوباره از «🎁 بسته‌های جلسات» انتخاب کنید.', $this->main_menu());

            return;
        }
        $this->api->send($chat_id, "🧾 خلاصه‌ی خرید بسته\n" . self::SEP . "\n• " . $offer['label'] . "\n• خدمت: " . (string) $service['name'] . "\n• مبلغ: " . $this->money((string) $offer['amount'])
            . "\n" . self::SEP . "\nپرداخت کارت‌به‌کارت است؛ بعد از ثبت، عکس رسید را همین‌جا بفرستید. بسته بعد از تأیید پذیرش فعال می‌شود.", ['inline_keyboard' => [
                [['text' => '✅ ثبت درخواست خرید', 'callback_data' => 'pky:' . $total]],
                [['text' => self::BTN_X, 'callback_data' => 'x']],
            ]]);
    }

    private function package_create(string $chat_id, int $user_id, int $total, array $data): void
    {
        $sid = (string) ($data['pkg_service'] ?? '');
        $pk  = $this->packages_core();
        if (!$pk || !$this->package_offer($sid, $total)) {
            $this->api->send($chat_id, 'این بسته دیگر در دسترس نیست. لطفاً دوباره از «🎁 بسته‌های جلسات» انتخاب کنید.', $this->main_menu());

            return;
        }
        $r = $pk->create_purchase($user_id, $sid, $total, 'manual');
        if (empty($r['success'])) {
            $pending = $this->pending_package_without_receipt($user_id);
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->api->send($chat_id, (string) ($r['data']['message'] ?? 'ثبت بسته ناموفق بود.'), $pending
                ? ['inline_keyboard' => [[['text' => '🧾 ارسال رسید همان بسته', 'callback_data' => 'pkr:' . (int) $pending->id]]]]
                : $this->main_menu());

            return;
        }
        $this->package_ask_receipt($chat_id, $user_id, (int) ($r['data']['package_id'] ?? 0), $data, true);
    }

    private function package_ask_receipt(string $chat_id, int $user_id, int $package_id, array $data, bool $created = false): void
    {
        $plugin = ZdpPlugin::instance();
        $pkg    = ($package_id > 0 && method_exists($plugin, 'packages')) ? $plugin->packages()->get_package($package_id) : null;
        if (!$pkg || (int) $pkg->user_id !== $user_id || (string) $pkg->status !== 'pending_receipt') {
            $this->api->send($chat_id, 'این بسته منتظر رسید واریز نیست.', $this->main_menu());

            return;
        }
        $keep                    = $this->keep($data);
        $keep['receipt_package'] = (int) $pkg->id;
        Pam_Store::save_session($this->channel, $chat_id, 'await_receipt', $keep);
        $cards = get_option('zdp_manual_payment_cards', []);
        $this->api->send($chat_id, ($created ? '✅ درخواست خرید بسته ثبت شد (شماره ' . $this->fa_digits((string) (int) $pkg->id) . ").\n\n" : '')
            . 'مبلغ ' . $this->money((string) $pkg->amount) . ' برای بسته‌ی ' . $this->fa_digits((string) (int) $pkg->sessions_total) . ' جلسه‌ای «' . (string) $pkg->service_name . "» را به یکی از کارت‌های زیر واریز کنید:\n\n"
            . $this->cards_text(is_array($cards) ? $cards : [])
            . "\n\nسپس همین‌جا عکس رسید را بفرستید. بسته بعد از تأیید پذیرش فعال می‌شود و نتیجه از همین " . $this->bot_word() . ' اعلام می‌شود.', $this->main_menu());
    }

    private function handle_package_receipt_file(string $chat_id, int $user_id, int $package_id, string $file_id, array $data): void
    {
        $plugin = ZdpPlugin::instance();
        if (!method_exists($plugin, 'packages') || !method_exists($plugin->packages(), 'store_receipt_bytes')) {
            $this->api->send($chat_id, 'ارسال رسید بسته از ' . $this->bot_word() . ' فعلاً ممکن نیست. لطفاً از پنل سایت ارسال کنید.', $this->main_menu());

            return;
        }
        $bytes = $this->api->download($file_id);
        if ($bytes === '') {
            $this->api->send($chat_id, 'دریافت فایل ممکن نشد. لطفاً عکس رسید را دوباره بفرستید (حداکثر ۵ مگابایت).');

            return;
        }
        $r = $plugin->packages()->store_receipt_bytes($user_id, $package_id, $bytes, $this->channel);
        if (empty($r['success'])) {
            $this->api->send($chat_id, (string) $r['message']);

            return;
        }
        $this->reset($chat_id, $data['start_param'] ?? null);
        $this->api->send($chat_id, "🧾 رسید بسته دریافت شد و برای بررسی به پذیرش رفت.\nبسته بعد از تأیید پذیرش فعال می‌شود و نتیجه از همین " . $this->bot_word() . ' اعلام می‌شود.', $this->main_menu());
    }

    // ── متن‌ها و کمکی‌ها ───────────────────────────────────────────

    /**
     * ۱.۱۹.۰: خوش‌آمد = عکس (لوگو یا تصویر انتخابی) + زیرنویس + دکمه‌های inline؛
     * بعد یک پیام کوتاه که منوی پایین صفحه را می‌آورد. اگر عکس نرسد، همان متن
     * با دکمه‌ها فرستاده می‌شود. «انصراف» فقط منو را برمی‌گرداند.
     */
    private function send_welcome(string $chat_id, bool $cancelled, bool $text_only = false): void
    {
        if ($cancelled) {
            $this->api->send($chat_id, 'لغو شد. از منو ادامه دهید.', $this->main_menu());

            return;
        }
        $caption = class_exists('Pam_Bot_Profile') ? Pam_Bot_Profile::caption($this->channel) : $this->default_caption();
        $markup  = $this->welcome_keyboard();
        $sent    = false;
        if (!$text_only && class_exists('Pam_Bot_Profile')) {
            // ۱.۲۴.۲: هر خطای آماده‌سازی عکس (مثلاً GD بدون JPEG) خوش‌آمد و منو را از بین نمی‌برد.
            try {
                $sent = Pam_Bot_Profile::send_welcome_photo($this->api, $chat_id, $caption, $markup);
            } catch (\Throwable $e) {
                error_log('PAM welcome photo failed: ' . get_class($e));
                $sent = false;
            }
        }
        if (!$sent) {
            $this->api->send($chat_id, $caption, $markup);
        }
        $this->api->send($chat_id, '👇 منوی ' . $this->bot_word() . " پایین صفحه است.\nهر زمان /start یا /menu را بزنید.", $this->main_menu());
    }

    private function default_caption(): string
    {
        return 'سلام، به ' . ($this->channel === self::CHANNEL ? 'بازوی' : 'ربات') . " کلینیک پیوند امن خوش آمدید 🌿\nکلینیک پیوند امن، زیر نظر مهناز خوینی، روان‌شناس و زوج‌درمانگر\n🔒 اطلاعات شما محرمانه می‌ماند و فقط در اختیار کلینیک است.";
    }

    /** دکمه‌های inline پیام خوش‌آمد. */
    public function welcome_keyboard(): array
    {
        return ['inline_keyboard' => [
            [['text' => '📅 رزرو نوبت', 'callback_data' => 'm:book'], ['text' => '🗓 نوبت‌های من', 'callback_data' => 'm:my']],
            [['text' => '🎁 بسته‌های جلسات', 'callback_data' => 'm:pkg'], ['text' => '📞 تماس با پذیرش', 'callback_data' => 'm:contact']],
            [['text' => '🌐 سایت', 'url' => home_url('/')]],
        ]];
    }

    /** اگر مراجعِ متصل نوبتِ منتظر پرداخت دارد، بعد از خوش‌آمد نشان داده می‌شود. */
    private function send_pending_after_welcome(string $chat_id, string $from_id): void
    {
        $user_id = Pam_Store::linked_user($this->channel, $from_id);
        if ($user_id <= 0) {
            return;
        }
        $booking = ZdpPlugin::instance()->booking();
        $pending = method_exists($booking, 'get_pending_manual_payment_booking') ? $booking->get_pending_manual_payment_booking($user_id) : null;
        if (!$pending || self::booking_has_receipt($pending)) {
            return;
        }
        $rows = [];
        if ($this->wallet_buttons()) {
            $rows[] = [['text' => '👛 پرداخت با کیف پول بله', 'callback_data' => 'wpay:' . (int) $pending->id]];
        }
        $rows[] = [['text' => '🧾 کارت‌به‌کارت و ارسال رسید', 'callback_data' => 'm:receipt']];
        $this->api->send($chat_id, "نوبت در انتظار پرداخت شما:\n"
            . '• ' . (string) ($pending->service_name ?? 'نوبت مشاوره') . "\n"
            . '• ' . $this->jalali((string) $pending->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $pending->booking_time, 0, 5)) . "\n"
            . '• مبلغ: ' . $this->money((string) $pending->price) . "\n"
            . '• شماره نوبت: ' . $this->fa_digits((string) (int) $pending->id), ['inline_keyboard' => $rows]);
    }

    /** «/book» یا «/book@peyvandamn_bot» → book؛ غیر فرمان → ''. */
    private function command_of(string $text): string
    {
        if (!preg_match('/^\/([a-z_]{2,32})(?:@[A-Za-z0-9_]+)?$/', $text, $m)) {
            return '';
        }

        return $m[1];
    }

    private function send_contact(string $chat_id): void
    {
        $this->api->send($chat_id, $this->address_text(), ['inline_keyboard' => [
            [['text' => '✉️ پیام به پذیرش', 'callback_data' => 'm:msg'], ['text' => '🌐 صفحه‌ی تماس', 'url' => home_url('/contact-us/')]],
        ]]);
    }

    private function send_packages(string $chat_id, string $from_id): void
    {
        $lines = ['🎁 بسته‌های جلسات پیوند امن', ''];
        $offers = class_exists('\\ZoojDarman\\ClientPortal\\Packages') ? \ZoojDarman\ClientPortal\Packages::offers() : [];
        $enabled = class_exists('\\ZoojDarman\\ClientPortal\\Packages') ? \ZoojDarman\ClientPortal\Packages::enabled() : false;
        if ($enabled && $offers) {
            foreach ($offers as $o) {
                $free    = (int) ($o['free'] ?? 0);
                $lines[] = '• بسته ' . $this->fa_digits((string) (int) $o['total']) . ' جلسه‌ای' . ($free > 0 ? ' (' . $this->fa_digits((string) $free) . ' جلسه هدیه)' : '');
            }
            $lines[] = "\nبسته برای همان نوع جلسه خریده می‌شود و بعد از تأیید پرداخت توسط پذیرش فعال می‌شود.";
        } else {
            $lines[] = 'برای اطلاع از بسته‌های فعلی با پذیرش تماس بگیرید: ' . $this->reception_phone();
        }

        $user_id = Pam_Store::linked_user($this->channel, $from_id);
        $plugin  = ZdpPlugin::instance();
        if ($user_id > 0 && method_exists($plugin, 'packages')) {
            $mine = [];
            foreach ((array) $plugin->packages()->get_packages_for_user($user_id) as $p) {
                if (!is_object($p) || !in_array((string) $p->status, ['active', 'pending_receipt', 'pending_payment'], true)) {
                    continue;
                }
                $state  = (string) $p->status === 'active'
                    ? 'باقی‌مانده: ' . $this->fa_digits((string) \ZoojDarman\ClientPortal\Packages::remaining_of($p)) . ' جلسه'
                    : 'در انتظار پرداخت/تأیید پذیرش';
                $mine[] = '• ' . (string) $p->service_name . ' — ' . $this->fa_digits((string) (int) $p->sessions_total) . ' جلسه‌ای — ' . $state;
            }
            if ($mine) {
                $lines[] = "\nبسته‌های شما:";
                $lines   = array_merge($lines, array_slice($mine, 0, 5));
            }
        }
        // ۱.۲۲.۰: خرید بسته در همین بازو (کارت‌به‌کارت + رسید)، علاوه بر لینک سایت.
        $rows = [];
        if ($this->packages_core() !== null) {
            foreach ($this->services() as $s) {
                $rows[] = [['text' => self::btn('🛒 بسته‌ی ' . $s['name']), 'callback_data' => 'pks:' . $s['id']]];
            }
            if ($rows) {
                $lines[] = "\nبرای خرید در همین " . $this->bot_word() . '، نوع جلسه را از دکمه‌ها انتخاب کنید.';
            }
            $waiting = $user_id > 0 ? $this->pending_package_without_receipt($user_id) : null;
            if ($waiting) {
                $rows[] = [['text' => '🧾 رسید بسته‌ی در انتظار', 'callback_data' => 'pkr:' . (int) $waiting->id]];
            }
        }
        $rows[] = [['text' => '🛒 خرید در سایت', 'url' => home_url('/checkout/')], ['text' => '👤 پنل مراجعان', 'url' => home_url('/panel/')]];
        $this->api->send($chat_id, implode("\n", $lines), ['inline_keyboard' => $rows]);
    }

    private function send_prices(string $chat_id): void
    {
        $lines = ['تعرفه‌ی جلسات (تومان):'];
        foreach ($this->services() as $s) {
            $lines[] = '• ' . $s['name'] . ': ' . $this->money((string) $s['price']);
        }
        $lines[] = "\nجلسه فردی ۴۵ دقیقه و جلسه مشترک ۹۰ دقیقه است.";
        $lines[] = 'برای لغو یا جابه‌جایی، دست‌کم ۲۴ ساعت قبل به پذیرش اطلاع دهید.';
        $this->api->send($chat_id, implode("\n", $lines), $this->main_menu());
    }

    private function send_services(string $chat_id): void
    {
        $text = (string) get_option('pam_services_text', "خدمات کلینیک پیوند امن (با مهناز خوینی، روان‌شناس و زوج‌درمانگر):\n• مشاوره پیش از ازدواج\n• زوج‌درمانی\n• خانواده‌درمانی\n• درمان و مشاوره خیانت\n• مشاوره طلاق\n• مشاوره فردی\n• جلسات حضوری، آنلاین و تلفنی\n\nجزئیات بیشتر: " . home_url('/online-clinic-services/'));
        $this->api->send($chat_id, $text, $this->main_menu());
    }

    private function address_text(): string
    {
        return (string) get_option('pam_address_text', "📍 تهران، پونک، بلوار عدل شمالی، کوچه کربلایی\n🕘 شنبه تا چهارشنبه ۱۱ تا ۱۹، پنجشنبه ۱۱ تا ۱۵، جمعه تعطیل\n☎️ ۰۲۱-۴۴۶۰۰۹۸۰ و ۰۹۱۹۹۰۸۷۲۶۴\n🌐 " . home_url('/'));
    }

    private function help_text(): string
    {
        return "❓ راهنما\n\n• «" . self::BTN_BOOK . "»: انتخاب نوع جلسه، روز و ساعت از تقویم سایت.\n• بعد از ثبت، مبلغ را کارت‌به‌کارت کنید و عکس رسید را همین‌جا بفرستید.\n• نوبت بعد از بررسی رسید و تأیید نهایی پذیرش قطعی می‌شود و نتیجه همین‌جا اعلام می‌شود.\n• «" . self::BTN_TRACK . "»: وضعیت نوبت‌ها؛ نوبت تأییدشده را تا ۲۴ ساعت پیش از جلسه یک‌بار می‌توانید جابه‌جا کنید (لغو فقط با پذیرش).\n• «🎁 بسته‌های جلسات»: خرید بسته با کارت‌به‌کارت و ارسال رسید در همین " . $this->bot_word() . ".\n• فرمان‌ها: /book رزرو، /mybookings نوبت‌های من، /packages بسته‌ها، /contact تماس با پذیرش.\n• /unlink: قطع اتصال این گفتگو از حساب شما.\n• «" . self::BTN_CANCEL . "»، /cancel یا /menu: لغو مرحله و بازگشت به منو.";
    }

    private function cards_text(array $cards): string
    {
        $lines = [];
        $owner = '';
        foreach ($cards as $c) {
            if (!is_array($c) || empty($c['card_number'])) {
                continue;
            }
            $num     = (string) $c['card_number'];
            $lines[] = '💳 ' . ($c['bank_name'] ?? '') . ': ' . implode('-', str_split($num, 4));
            $owner   = (string) ($c['holder_name'] ?? $owner);
        }
        if (!$lines) {
            return 'شماره کارت از پذیرش بپرسید: ' . $this->reception_phone();
        }
        if ($owner !== '') {
            $lines[] = 'به نام ' . $owner;
        }

        return implode("\n", $lines);
    }

    private function status_text(object $b): string
    {
        $status = (string) $b->status;
        if ($status === 'در انتظار تایید واریز') {
            return empty($b->receipt_path) ? 'منتظر واریز و ارسال رسید' : 'رسید ارسال شد؛ در انتظار بررسی پذیرش';
        }
        $map = [
            'در انتظار پرداخت' => 'منتظر پرداخت',
            'در انتظار بررسی'  => 'پرداخت شد؛ منتظر تأیید نهایی پذیرش',
            'تایید شده'        => 'تأییدشده',
            'فعال'             => 'تأییدشده',
            'انجام شده'        => 'برگزار شد',
            'لغو شده'          => 'لغوشده',
            'ناموفق'           => 'پرداخت ناموفق',
            'عدم حضور'         => 'عدم حضور',
        ];

        return $map[$status] ?? $status;
    }

    /** ۱.۲۴.۱ — «بازو» در بله، «ربات» در تلگرام. */
    public function bot_word(): string
    {
        return $this->channel === self::CHANNEL ? 'بازو' : 'ربات';
    }

    /** ۱.۲۴.۱ — کوتاه‌کردن متن دکمه تا سقف (با «…»). */
    public static function btn(string $text, int $max = self::BTN_MAX): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)) . '…';
    }

    /** ۱.۲۴.۱ — برچسب کوتاه دکمه‌ی بسته: «🎁 ۱۰ جلسه · ۸+۲ هدیه» (متن کامل در پیام). */
    public function offer_button(array $o): string
    {
        $total = (int) ($o['total'] ?? 0);
        $free  = (int) ($o['free'] ?? 0);
        $label = '🎁 ' . $this->fa_digits((string) $total) . ' جلسه';
        if ($free > 0) {
            $label .= ' · ' . $this->fa_digits((string) max(0, $total - $free)) . '+' . $this->fa_digits((string) $free) . ' هدیه';
        }

        return self::btn($label);
    }

    /** ۱.۲۴.۱ — تاریخ کوتاه برای دکمه‌ها: «یکشنبه ۷ دی» (بدون سال). */
    public function jalali_short(string $gregorian): string
    {
        $full  = $this->jalali($gregorian);
        $parts = explode(' ', $full);

        return count($parts) === 4 ? $parts[0] . ' ' . $parts[1] . ' ' . $parts[2] : $full;
    }

    /** ۱.۲۴.۱ — «۱۰ دی» برای دکمه‌های فشرده. */
    public function jalali_day_month(string $gregorian): string
    {
        $parts = explode(' ', $this->jalali($gregorian));

        return count($parts) === 4 ? $parts[1] . ' ' . $parts[2] : implode(' ', $parts);
    }

    private function main_menu(): array
    {
        return [
            'keyboard' => [
                [['text' => self::BTN_BOOK], ['text' => self::BTN_PRICES]],
                [['text' => self::BTN_RECEIPT], ['text' => self::BTN_TRACK]],
                [['text' => self::BTN_SERVICES], ['text' => self::BTN_CONTACT]],
                [['text' => self::BTN_ADDRESS], ['text' => self::BTN_HELP]],
            ],
            'resize_keyboard' => true,
        ];
    }

    private function cancel_keyboard(): array
    {
        return ['keyboard' => [[['text' => self::BTN_CANCEL]]], 'resize_keyboard' => true];
    }

    /** @return array<int, array<string, mixed>> */
    private function services(): array
    {
        $out = [];
        foreach ((array) ZdpPlugin::instance()->booking()->get_services() as $s) {
            if (is_array($s) && !empty($s['id']) && !empty($s['name'])) {
                $out[] = $s;
            }
        }

        return $out;
    }

    private function find_service(string $id): ?array
    {
        foreach ($this->services() as $s) {
            if ((string) $s['id'] === $id) {
                return $s;
            }
        }

        return null;
    }

    private function reset(string $chat_id, ?string $start_param = null): void
    {
        Pam_Store::save_session($this->channel, $chat_id, '', $start_param ? ['start_param' => $start_param] : []);
    }

    private function keep(array $data): array
    {
        return isset($data['start_param']) ? ['start_param' => $data['start_param']] : [];
    }

    private function rate_ok(string $chat_id): bool
    {
        $key   = 'pam_rl_' . md5($this->channel . $chat_id);
        $count = (int) get_transient($key);
        if ($count >= 30) {
            return false;
        }
        set_transient($key, $count + 1, MINUTE_IN_SECONDS);

        return true;
    }

    private function reception_phone(): string
    {
        return '۰۲۱-۴۴۶۰۰۹۸۰';
    }

    public function money(string $toman): string
    {
        $n = (int) preg_replace('/\D+/', '', $toman);

        return $this->fa_digits(number_format($n)) . ' تومان';
    }

    public function fa_digits(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', ',' => '٬']);
    }

    public function jalali(string $gregorian): string
    {
        if (class_exists('\\ZoojDarman\\ClientPortal\\Jalali') && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $gregorian, $m)) {
            [$jy, $jm, $jd] = \ZoojDarman\ClientPortal\Jalali::to_jalali((int) $m[1], (int) $m[2], (int) $m[3]);
            $w              = (int) gmdate('w', (int) strtotime($gregorian . ' 12:00:00 UTC'));
            $weekday = \ZoojDarman\ClientPortal\Jalali::weekday_name($w); // یکشنبه=۰ مثل date('w')

            return $weekday . ' ' . $this->fa_digits((string) $jd) . ' ' . \ZoojDarman\ClientPortal\Jalali::month_name((int) $jm) . ' ' . $this->fa_digits((string) $jy);
        }

        return $this->fa_digits($gregorian);
    }
}
