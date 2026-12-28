<?php

declare(strict_types=1);

use ZoojDarman\ClientPortal\Plugin as ZdpPlugin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * منطق گفتگوی ربات (فعلاً کانال بله). همه‌ی داده‌ها از پنل مراجعان خوانده و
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

    private Pam_Bale_Api $api;

    /** @var Pam_Wallet|null کیف پول بله (۱.۱۸.۰)؛ در آزمون‌ها تزریق می‌شود. */
    private ?object $wallet;

    public function __construct(?Pam_Bale_Api $api = null, ?object $wallet = null)
    {
        $this->api    = $api ?? new Pam_Bale_Api();
        $this->wallet = $wallet;
    }

    private function wallet(): ?object
    {
        if ($this->wallet === null && class_exists('Pam_Wallet') && class_exists('Pam_Wallet_Store')) {
            $this->wallet = new Pam_Wallet($this->api, new Pam_Wallet_Store());
        }

        return $this->wallet;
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
        $session = Pam_Store::get_session(self::CHANNEL, $chat_id);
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
        if ($text === '/start' || str_starts_with($text, '/start ') || $text === self::BTN_CANCEL || $text === '/menu') {
            if (str_starts_with($text, '/start ')) {
                $data['start_param'] = sanitize_key(substr($text, 7));
            }
            $this->reset($chat_id, $data['start_param'] ?? null);
            $this->send_welcome($chat_id, $text === self::BTN_CANCEL, $text === '/menu');
            if ($text !== self::BTN_CANCEL) {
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
            Pam_Store::unlink(self::CHANNEL, $from_id);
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

        $session = Pam_Store::get_session(self::CHANNEL, $chat_id);
        $data    = $session['data'];
        $user_id = Pam_Store::linked_user(self::CHANNEL, $from_id);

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
        if ($user_id <= 0) {
            $this->ask_phone($chat_id, $data, 'book');

            return;
        }

        switch ($kind) {
            case 'wpay': // پرداخت نوبت با کیف پول بله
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
                Pam_Store::save_session(self::CHANNEL, $chat_id, 'pick_day', $data);
                $this->send_day_picker($chat_id, $service);

                return;
            case 'd': // انتخاب روز
                $service = $this->find_service((string) ($data['service_id'] ?? ''));
                if (!$service || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $this->begin_booking($chat_id, $from_id, $data);

                    return;
                }
                $data['date'] = $value;
                Pam_Store::save_session(self::CHANNEL, $chat_id, 'pick_time', $data);
                $this->send_time_picker($chat_id, $service, $value);

                return;
            case 't': // انتخاب ساعت
                if (!preg_match('/^\d{2}:\d{2}$/', $value) || empty($data['service_id']) || empty($data['date'])) {
                    $this->begin_booking($chat_id, $from_id, $data);

                    return;
                }
                $data['time'] = $value;
                $full_name    = (string) get_user_meta($user_id, 'zdp_full_name', true);
                if (mb_strlen($full_name) < 2) {
                    Pam_Store::save_session(self::CHANNEL, $chat_id, 'await_name', $data);
                    $this->api->send($chat_id, 'نام و نام‌خانوادگی خود را بنویسید:', $this->cancel_keyboard());

                    return;
                }
                $data['full_name'] = $full_name;
                Pam_Store::save_session(self::CHANNEL, $chat_id, 'confirm', $data);
                $this->send_summary($chat_id, $data);

                return;
            case 'ok': // تأیید نهایی
                $this->create_booking($chat_id, $user_id, $data);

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
        Pam_Store::save_session(self::CHANNEL, $chat_id, 'await_phone', $data);
        $this->api->send(
            $chat_id,
            "برای رزرو و پیگیری نوبت، یک‌بار شماره موبایل خود را تأیید کنید.\nدکمه‌ی «" . self::BTN_PHONE . "» را بزنید یا شماره را بنویسید (مثل ۰۹۱۲۱۲۳۴۵۶۷). یک کد پیامکی برایتان می‌آید.",
            [
                'keyboard'          => [[['text' => self::BTN_PHONE, 'request_contact' => true]], [['text' => self::BTN_CANCEL]]],
                'resize_keyboard'   => true,
                'one_time_keyboard' => true,
            ]
        );
    }

    private function handle_contact(string $chat_id, string $from_id, array $contact, array $data): void
    {
        $owner = (string) ($contact['user_id'] ?? '');
        if ($owner !== '' && $owner !== $from_id) {
            $this->api->send($chat_id, 'لطفاً شماره‌ی خودتان را بفرستید، نه شماره‌ی شخص دیگری.');

            return;
        }
        $this->start_otp($chat_id, (string) ($contact['phone_number'] ?? ''), $data);
    }

    private function start_otp(string $chat_id, string $mobile, array $data): void
    {
        $result = ZdpPlugin::instance()->channel_gateway()->send_otp($mobile, self::CHANNEL . ':' . $chat_id);
        if (!$result['success']) {
            $this->api->send($chat_id, $result['message']);

            return;
        }
        $data['mobile'] = (string) $result['mobile'];
        Pam_Store::save_session(self::CHANNEL, $chat_id, 'await_otp', $data);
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

        Pam_Store::link(self::CHANNEL, $from_id, $chat_id, (int) $result['user_id'], $mobile);
        $after = (string) ($data['after'] ?? 'book');
        unset($data['mobile'], $data['after']);
        Pam_Store::save_session(self::CHANNEL, $chat_id, '', $data);
        $this->api->send($chat_id, '✅ شماره تأیید شد و این گفتگو به حساب شما در سایت پیوند امن وصل شد.', $this->main_menu());

        if ($after === 'track') {
            $this->send_tracking($chat_id, $from_id, $data);
        } elseif ($after === 'receipt') {
            $this->ask_receipt($chat_id, $from_id, $data);
        } elseif ($after === 'message') {
            $this->ask_reception_message($chat_id, $from_id, $data);
        } else {
            $this->begin_booking($chat_id, $from_id, $data);
        }
    }

    // ── رزرو ───────────────────────────────────────────────────────────

    private function begin_booking(string $chat_id, string $from_id, array $data): void
    {
        if (Pam_Store::linked_user(self::CHANNEL, $from_id) <= 0) {
            $this->ask_phone($chat_id, $data, 'book');

            return;
        }
        unset($data['service_id'], $data['date'], $data['time']);
        Pam_Store::save_session(self::CHANNEL, $chat_id, 'pick_service', $data);
        $this->send_service_picker($chat_id);
    }

    private function send_service_picker(string $chat_id): void
    {
        $rows = [];
        foreach ($this->services() as $s) {
            $rows[] = [['text' => $s['name'] . ' — ' . $this->money((string) $s['price']), 'callback_data' => 's:' . $s['id']]];
        }
        if (!$rows) {
            $this->api->send($chat_id, 'فعلاً خدمتی برای رزرو آنلاین تعریف نشده. لطفاً با پذیرش تماس بگیرید.', $this->main_menu());

            return;
        }
        $rows[] = [['text' => 'انصراف', 'callback_data' => 'x']];
        $this->api->send($chat_id, "مرحله ۱ از ۴ — نوع جلسه را انتخاب کنید:\n(جلسه فردی ۴۵ دقیقه، جلسه مشترک ۹۰ دقیقه)", ['inline_keyboard' => $rows]);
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
        $rows[] = [['text' => '↩️ تغییر نوع جلسه', 'callback_data' => 'back'], ['text' => 'انصراف', 'callback_data' => 'x']];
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
        $rows[] = [['text' => '↩️ تغییر روز', 'callback_data' => 's:' . $service['id']], ['text' => 'انصراف', 'callback_data' => 'x']];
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
        Pam_Store::save_session(self::CHANNEL, $chat_id, 'confirm', $data);
        $this->api->send($chat_id, 'ممنون.', $this->main_menu());
        $this->send_summary($chat_id, $data);
    }

    private function send_summary(string $chat_id, array $data): void
    {
        $service = $this->find_service((string) ($data['service_id'] ?? ''));
        if (!$service) {
            $this->send_service_picker($chat_id);

            return;
        }
        $text = "مرحله ۴ از ۴ — خلاصه‌ی درخواست:\n"
            . '• خدمت: ' . $service['name'] . "\n"
            . '• روز: ' . $this->jalali((string) $data['date']) . "\n"
            . '• ساعت: ' . $this->fa_digits((string) $data['time']) . "\n"
            . '• مبلغ: ' . $this->money((string) $service['price']) . "\n"
            . '• به نام: ' . $data['full_name'] . "\n\n"
            . 'با تأیید، درخواست نوبت ثبت می‌شود. نوبت بعد از بررسی پرداخت و تأیید نهایی پذیرش قطعی می‌شود.';
        $this->api->send($chat_id, $text, ['inline_keyboard' => [
            [['text' => '✅ تأیید و ثبت درخواست', 'callback_data' => 'ok:1']],
            [['text' => '↩️ تغییر', 'callback_data' => 'back'], ['text' => 'انصراف', 'callback_data' => 'x']],
        ]]);
    }

    private function create_booking(string $chat_id, int $user_id, array $data): void
    {
        if (empty($data['service_id']) || empty($data['date']) || empty($data['time']) || empty($data['full_name'])) {
            $this->api->send($chat_id, 'اطلاعات درخواست کامل نیست. لطفاً دوباره از «' . self::BTN_BOOK . '» شروع کنید.', $this->main_menu());

            return;
        }

        $booking = ZdpPlugin::instance()->booking();
        $result  = $booking->create_booking_internal($user_id, [
            'service_id'   => (string) $data['service_id'],
            'booking_date' => (string) $data['date'],
            'booking_time' => (string) $data['time'],
            'full_name'    => (string) $data['full_name'],
        ]);

        if (empty($result['success'])) {
            $this->api->send($chat_id, (string) ($result['data']['message'] ?? 'ثبت نوبت ناموفق بود.'));
            $service = $this->find_service((string) $data['service_id']);
            if ($service) {
                Pam_Store::save_session(self::CHANNEL, $chat_id, 'pick_day', ['service_id' => $service['id']] + $this->keep($data));
                $this->send_day_picker($chat_id, $service);
            }

            return;
        }

        $booking_id = (int) ($result['data']['booking_id'] ?? 0);
        if ($booking_id > 0) {
            ZdpPlugin::instance()->channel_gateway()->mark_booking_source($booking_id, self::CHANNEL);
        }
        do_action('pam_booking_created_via_channel', $booking_id, self::CHANNEL, $data['start_param'] ?? '');

        if (!empty($result['data']['manual_payment'])) {
            $keep = $this->keep($data);
            $keep['receipt_booking'] = $booking_id;
            Pam_Store::save_session(self::CHANNEL, $chat_id, 'await_receipt', $keep);
            $service = $this->find_service((string) $data['service_id']);
            $this->api->send($chat_id, "✅ درخواست نوبت شما ثبت شد (شماره " . $this->fa_digits((string) $booking_id) . ").\n\n"
                . 'مبلغ ' . $this->money((string) ($service['price'] ?? '')) . " را به یکی از کارت‌های زیر واریز کنید:\n\n"
                . $this->cards_text((array) ($result['data']['cards'] ?? []))
                . "\n\nسپس همین‌جا عکس رسید را بفرستید. بعد از بررسی رسید و تأیید نهایی پذیرش، نتیجه از همین ربات به شما اعلام می‌شود."
                . (!empty($result['data']['hold_text']) ? "\n\n⏳ " . (string) $result['data']['hold_text'] : ''), $this->main_menu());
            if ($booking_id > 0 && class_exists('Pam_Wallet') && Pam_Wallet::enabled()) {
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
            $this->api->send($chat_id, "✅ درخواست ثبت شد. برای پرداخت روی دکمه بزنید:", ['inline_keyboard' => [[['text' => 'پرداخت آنلاین', 'url' => (string) $result['data']['redirect']]]]]);

            return;
        }

        $this->reset($chat_id, $data['start_param'] ?? null);
        $this->api->send($chat_id, '✅ ' . (string) ($result['data']['message'] ?? 'درخواست نوبت ثبت شد.'), $this->main_menu());
    }

    // ── رسید ───────────────────────────────────────────────────────────

    private function ask_receipt(string $chat_id, string $from_id, array $data): void
    {
        $user_id = Pam_Store::linked_user(self::CHANNEL, $from_id);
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
                Pam_Store::save_session(self::CHANNEL, $chat_id, 'await_receipt', $keep);
                $this->api->send($chat_id, 'مهلت پرداخت نوبت ' . $this->jalali((string) $late->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $late->booking_time, 0, 5))
                    . ' تمام شده است. اگر مبلغ را واریز کرده‌اید، عکس رسید را همین‌جا بفرستید تا پذیرش بررسی کند؛ وگرنه برای نوبت تازه «' . self::BTN_BOOK . '» را بزنید.', $this->main_menu());

                return;
            }
            $this->api->send($chat_id, 'نوبتی منتظر رسید واریز ندارید. برای ثبت نوبت «' . self::BTN_BOOK . '» را بزنید.', $this->main_menu());

            return;
        }
        $keep = $this->keep($data);
        $keep['receipt_booking'] = (int) $pending->id;
        Pam_Store::save_session(self::CHANNEL, $chat_id, 'await_receipt', $keep);
        $cards = get_option('zdp_manual_payment_cards', []);
        $this->api->send($chat_id, 'برای نوبت ' . $this->jalali((string) $pending->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $pending->booking_time, 0, 5))
            . ' مبلغ ' . $this->money((string) $pending->price) . " را به یکی از کارت‌های زیر واریز کنید و عکس رسید را همین‌جا بفرستید:\n\n" . $this->cards_text(is_array($cards) ? $cards : []), $this->main_menu());
    }

    private function handle_receipt_file(string $chat_id, string $from_id, string $file_id, array $data): void
    {
        $user_id = Pam_Store::linked_user(self::CHANNEL, $from_id);
        if ($user_id <= 0) {
            $this->ask_phone($chat_id, $data, 'receipt');

            return;
        }
        $booking_id = (int) ($data['receipt_booking'] ?? 0);
        if ($booking_id <= 0) {
            $pending    = ZdpPlugin::instance()->booking()->get_pending_manual_payment_booking($user_id);
            $pending    = $pending ?: $this->late_receipt_booking($user_id);
            $booking_id = $pending ? (int) $pending->id : 0;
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
        $result = ZdpPlugin::instance()->channel_gateway()->store_booking_receipt($user_id, $booking_id, $bytes, self::CHANNEL);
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
        $user_id = Pam_Store::linked_user(self::CHANNEL, $from_id);
        if ($user_id <= 0) {
            $this->ask_phone($chat_id, $data, 'track');

            return;
        }
        $rows = array_slice((array) ZdpPlugin::instance()->booking()->get_bookings_for_user($user_id), 0, 5);
        if (!$rows) {
            $this->api->send($chat_id, 'هنوز نوبتی ثبت نکرده‌اید.', $this->main_menu());

            return;
        }
        $lines = ['آخرین نوبت‌های شما:'];
        foreach ($rows as $b) {
            $lines[] = '• ' . $b->service_name . ' — ' . $this->jalali((string) $b->booking_date) . ' ساعت ' . $this->fa_digits(substr((string) $b->booking_time, 0, 5))
                . "\n  وضعیت: " . $this->status_text($b);
        }
        $this->api->send($chat_id, implode("\n", $lines), $this->main_menu());
    }

    private function ask_reception_message(string $chat_id, string $from_id, array $data): void
    {
        if (Pam_Store::linked_user(self::CHANNEL, $from_id) <= 0) {
            $this->ask_phone($chat_id, $data, 'message');

            return;
        }
        Pam_Store::save_session(self::CHANNEL, $chat_id, 'await_message', $this->keep($data));
        $this->api->send($chat_id, "پیام خود را برای پذیرش بنویسید. پاسخ را همکاران پذیرش در ساعات کاری می‌دهند.\nلطفاً جزئیات درمانی را اینجا ننویسید.", $this->cancel_keyboard());
    }

    private function receive_reception_message(string $chat_id, string $from_id, string $text): void
    {
        $user_id = Pam_Store::linked_user(self::CHANNEL, $from_id);
        if ($user_id <= 0 || !ZdpPlugin::instance()->channel_gateway()->send_message_to_reception($user_id, $text, 'بله')) {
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
    public static function notify_user(int $user_id, string $text): int
    {
        if ($user_id <= 0 || Pam_Bale_Api::token() === '' || !get_option('pam_bale_enabled')) {
            return 0;
        }
        $chats = Pam_Store::chats_for_user(self::CHANNEL, $user_id);
        if (!$chats) {
            return 0;
        }
        $bot = new self();
        foreach ($chats as $chat_id) {
            $bot->api->send($chat_id, $text);
        }

        return count($chats);
    }

    public static function on_booking_status_changed(int $booking_id, string $old_status, string $new_status): void
    {
        if ($old_status === $new_status || Pam_Bale_Api::token() === '' || !get_option('pam_bale_enabled')) {
            return;
        }
        $booking = ZdpPlugin::instance()->booking()->get_booking($booking_id);
        if (!$booking) {
            return;
        }
        // ۱.۲۱.۰: پایان مهلت پرداخت پیام اختصاصی خودش را دارد (Payment_Hold)؛ متن عمومی «ناموفق» دوباره نرود.
        if ($new_status === 'ناموفق' && !empty($booking->hold_expired_at)) {
            return;
        }
        $chats = Pam_Store::chats_for_user(self::CHANNEL, (int) $booking->user_id);
        if (!$chats) {
            return;
        }
        $bot  = new self();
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
        foreach ($chats as $chat_id) {
            $bot->api->send($chat_id, $map[$new_status]);
        }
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
        $caption = class_exists('Pam_Bot_Profile') ? Pam_Bot_Profile::caption() : $this->default_caption();
        $markup  = $this->welcome_keyboard();
        $sent    = !$text_only && class_exists('Pam_Bot_Profile') && Pam_Bot_Profile::send_welcome_photo($this->api, $chat_id, $caption, $markup);
        if (!$sent) {
            $this->api->send($chat_id, $caption, $markup);
        }
        $this->api->send($chat_id, 'منوی بازو پایین صفحه است؛ هر زمان /start یا /menu را بزنید.', $this->main_menu());
    }

    private function default_caption(): string
    {
        return "سلام، به بازوی کلینیک پیوند امن خوش آمدید 🌿\nکلینیک پیوند امن، زیر نظر مهناز خوینی، روان‌شناس و زوج‌درمانگر\n🔒 اطلاعات شما محرمانه می‌ماند و فقط در اختیار کلینیک است.";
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
        $user_id = Pam_Store::linked_user(self::CHANNEL, $from_id);
        if ($user_id <= 0) {
            return;
        }
        $booking = ZdpPlugin::instance()->booking();
        $pending = method_exists($booking, 'get_pending_manual_payment_booking') ? $booking->get_pending_manual_payment_booking($user_id) : null;
        if (!$pending || !empty($pending->receipt_path)) {
            return;
        }
        $rows = [];
        if (class_exists('Pam_Wallet') && Pam_Wallet::enabled()) {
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
            [['text' => '✉️ پیام به پذیرش در همین بازو', 'callback_data' => 'm:msg']],
            [['text' => '🌐 صفحه تماس در سایت', 'url' => home_url('/contact-us/')]],
        ]]);
    }

    private function send_packages(string $chat_id, string $from_id): void
    {
        $lines = ['🎁 بسته‌های جلسات پیوند امن'];
        $offers = class_exists('\\ZoojDarman\\ClientPortal\\Packages') ? \ZoojDarman\ClientPortal\Packages::offers() : [];
        $enabled = class_exists('\\ZoojDarman\\ClientPortal\\Packages') ? \ZoojDarman\ClientPortal\Packages::enabled() : false;
        if ($enabled && $offers) {
            foreach ($offers as $o) {
                $free    = (int) ($o['free'] ?? 0);
                $lines[] = '• بسته ' . $this->fa_digits((string) (int) $o['total']) . ' جلسه‌ای' . ($free > 0 ? ' (' . $this->fa_digits((string) $free) . ' جلسه هدیه)' : '');
            }
            $lines[] = 'بسته برای همان نوع جلسه خریده می‌شود و بعد از تأیید پرداخت توسط پذیرش فعال می‌شود.';
        } else {
            $lines[] = 'برای اطلاع از بسته‌های فعلی با پذیرش تماس بگیرید: ' . $this->reception_phone();
        }

        $user_id = Pam_Store::linked_user(self::CHANNEL, $from_id);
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
        $this->api->send($chat_id, implode("\n", $lines), ['inline_keyboard' => [
            [['text' => '🛒 خرید بسته در سایت', 'url' => home_url('/checkout/')]],
            [['text' => '👤 پنل مراجعان', 'url' => home_url('/panel/')]],
        ]]);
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
        return "راهنما:\n• «" . self::BTN_BOOK . "»: انتخاب نوع جلسه، روز و ساعت از تقویم سایت.\n• بعد از ثبت، مبلغ را کارت‌به‌کارت کنید و عکس رسید را همین‌جا بفرستید.\n• نوبت بعد از بررسی رسید و تأیید نهایی پذیرش قطعی می‌شود و نتیجه همین‌جا اعلام می‌شود.\n• «" . self::BTN_TRACK . "»: وضعیت نوبت‌ها.\n• فرمان‌ها: /book رزرو، /mybookings نوبت‌های من، /packages بسته‌ها، /contact تماس با پذیرش.\n• /unlink: قطع اتصال این گفتگو از حساب شما.\n• «" . self::BTN_CANCEL . "» یا /menu: بازگشت به منو.";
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
        Pam_Store::save_session(self::CHANNEL, $chat_id, '', $start_param ? ['start_param' => $start_param] : []);
    }

    private function keep(array $data): array
    {
        return isset($data['start_param']) ? ['start_param' => $data['start_param']] : [];
    }

    private function rate_ok(string $chat_id): bool
    {
        $key   = 'pam_rl_' . md5(self::CHANNEL . $chat_id);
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
