<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۱۶.۰ — درگاه کانال‌های پیام‌رسان به هسته‌ی پنل مراجعان.
 *
 * ربات‌ها (بله، بعداً تلگرام) هیچ منطق رزرو/پرداخت/هویت جداگانه ندارند؛ فقط
 * این متدها و متدهای عمومی Booking را صدا می‌زنند:
 *  - OTP پیامکی با همان الگوی پیامک سایت (zdp_sms_body_id) و همان transient
 *    کد، تا کد ارسال‌شده از سایت و ربات یکی باشد.
 *  - پیدا/ساخت حساب مراجع با همان OTP_Auth::find_or_create_user (بدون ورود
 *    مرورگری و بدون کوکی).
 *  - ذخیره‌ی رسید ارسالی از کانال در همان پوشه و همان ستون نوبت.
 */
final class Channel_Gateway
{
    private Security $security;
    private OTP_Auth $otp_auth;

    public function __construct(Security $security, OTP_Auth $otp_auth)
    {
        $this->security = $security;
        $this->otp_auth = $otp_auth;
    }

    /** @return array{success: bool, message: string, mobile?: string} */
    public function send_otp(string $mobile, string $channel_key): array
    {
        $mobile = to_local_format($mobile);
        if (!preg_match('/^09[0-9]{9}$/', $mobile)) {
            return ['success' => false, 'message' => 'لطفاً یک شماره موبایل ایرانی معتبر (مثل ۰۹۱۲۱۲۳۴۵۶۷) وارد کنید.'];
        }
        if (!$this->security->allow('otp_channel_' . md5($channel_key), 3, 600)) {
            return ['success' => false, 'message' => 'تعداد درخواست کد زیاد بوده. لطفاً ده دقیقه دیگر دوباره تلاش کنید.'];
        }
        if (!$this->security->allow('otp_mobile_' . $mobile, 1, 60)) {
            return ['success' => false, 'message' => 'برای ارسال دوباره‌ی کد یک دقیقه صبر کنید.'];
        }

        // ۱.۲۳.۰ — سقف روزانه‌ی هر موبایل (همان کلید سایت، پس جمع سایت + بله) و بودجه‌ی ساعتی پیامک.
        $day_key = Anti_Abuse::key_day_mobile($mobile);
        if (Anti_Abuse::daily_reserve($this->security, $day_key) !== null) {
            audit_log('otp_daily_cap_hit', ['mobile' => $mobile, 'scope' => 'mobile', 'channel' => 'bot']);

            return ['success' => false, 'message' => 'سقف روزانه‌ی کد پیامکی برای این شماره پر شده است. با دکمه‌ی «📱 ارسال شماره موبایل» شماره‌ی خودتان را بفرستید تا بدون پیامک وصل شوید، یا فردا دوباره تلاش کنید.'];
        }
        $budget = Anti_Abuse::budget_reserve();
        if ($budget === null) {
            Anti_Abuse::daily_release($this->security, $day_key);
            Anti_Abuse::budget_exceeded($this->security, 'bot');

            return ['success' => false, 'message' => 'ارسال پیامک در این لحظه موقتاً محدود شده است. لطفاً با دکمه‌ی «📱 ارسال شماره موبایل» شماره‌ی خودتان را بفرستید تا بدون پیامک وصل شوید.'];
        }

        try {
            $code = (string) random_int(10000, 99999);
        } catch (\Exception $e) {
            $code = (string) wp_rand(10000, 99999);
        }

        $sent = $this->otp_auth->send_sms_pattern($mobile, (string) get_option('zdp_sms_body_id', ''), $code);
        if (!$sent) {
            $this->security->reset('otp_mobile_' . $mobile);
            Anti_Abuse::daily_release($this->security, $day_key);
            Anti_Abuse::budget_release($budget);

            return ['success' => false, 'message' => 'ارسال پیامک ناموفق بود. لطفاً کمی بعد دوباره تلاش کنید یا با پذیرش تماس بگیرید.'];
        }

        set_transient('zdp_otp_' . $mobile, $code, 300);
        set_transient('zdp_otp_attempts_' . $mobile, 0, 300);
        audit_log('otp_sent_channel', ['mobile' => $mobile, 'channel' => $channel_key === '' ? '' : substr($channel_key, 0, 12)]);

        return ['success' => true, 'message' => 'کد تأیید پیامک شد.', 'mobile' => $mobile];
    }

    /** @return array{success: bool, message: string, user_id?: int} */
    public function verify_otp(string $mobile, string $code): array
    {
        $mobile = to_local_format($mobile);
        $code   = normalize_digits(trim($code));
        $stored = get_transient('zdp_otp_' . $mobile);

        if ($stored === false) {
            return ['success' => false, 'message' => 'کد منقضی شده است. دوباره درخواست کد بدهید.'];
        }

        $attempts = (int) get_transient('zdp_otp_attempts_' . $mobile);
        if ($attempts >= 5) {
            delete_transient('zdp_otp_' . $mobile);

            return ['success' => false, 'message' => 'تعداد تلاش‌ها زیاد بود. دوباره درخواست کد بدهید.'];
        }

        if (!hash_equals((string) $stored, $code)) {
            set_transient('zdp_otp_attempts_' . $mobile, $attempts + 1, 300);

            return ['success' => false, 'message' => 'کد واردشده درست نیست.'];
        }

        delete_transient('zdp_otp_' . $mobile);
        delete_transient('zdp_otp_attempts_' . $mobile);

        $account = $this->client_account($mobile);
        if (!$account['success']) {
            return $account;
        }

        audit_log('otp_verified_channel', ['user_id' => (int) $account['user_id']]);

        return ['success' => true, 'message' => 'شماره تأیید شد.', 'user_id' => (int) $account['user_id']];
    }

    /**
     * ۱.۲۳.۰ — اتصال بدون پیامک: مراجع شماره‌ی «خودش» را با دکمه‌ی request_contact بله
     * فرستاده (Pam_Bot بررسی کرده contact.user_id وجود دارد و برابر from_id است؛ یعنی
     * بله مالکیت شماره را تضمین می‌کند). فقط شماره‌ی ایرانی 09xxxxxxxxx؛ برای بقیه
     * 'fallback' برمی‌گردد تا ربات مسیر کد پیامکی را برود. هیچ پیامکی و هیچ بودجه‌ای مصرف نمی‌شود.
     *
     * @return array{success: bool, message: string, user_id?: int, mobile?: string, fallback?: bool}
     */
    public function link_verified_contact(string $phone, string $channel_key): array
    {
        $mobile = to_local_format($phone);
        if (!preg_match('/^09[0-9]{9}$/', $mobile)) {
            return ['success' => false, 'fallback' => true, 'message' => ''];
        }
        if (!$this->security->allow('contact_link_' . md5($channel_key), 10, 600)) {
            return ['success' => false, 'message' => 'تعداد درخواست‌ها زیاد بوده. لطفاً ده دقیقه دیگر دوباره تلاش کنید.'];
        }

        $account = $this->client_account($mobile);
        if (!$account['success']) {
            return $account;
        }

        audit_log('bot_link_contact', ['user_id' => (int) $account['user_id'], 'mobile' => $mobile, 'channel' => substr($channel_key, 0, 12)]);

        return ['success' => true, 'message' => 'شماره تأیید شد.', 'user_id' => (int) $account['user_id'], 'mobile' => $mobile];
    }

    /**
     * پیدا/ساخت حساب مراجع با همان OTP_Auth::find_or_create_user؛ حساب کارکنان هرگز
     * از طریق ربات به یک گفتگو متصل نمی‌شود (مشترک بین مسیر کد پیامکی و دکمه‌ی شماره).
     *
     * @return array{success: bool, message: string, user_id?: int}
     */
    private function client_account(string $mobile): array
    {
        $user_id = $this->otp_auth->find_or_create_user($mobile);
        if (is_wp_error($user_id)) {
            return ['success' => false, 'message' => 'ساخت حساب ممکن نشد. لطفاً با پذیرش تماس بگیرید.'];
        }

        $user = get_user_by('id', (int) $user_id);
        if ($user && Reception_Role::is_staff_user($user)) {
            audit_log('channel_link_refused_staff', ['user_id' => (int) $user_id]);

            return ['success' => false, 'message' => 'این شماره قابل اتصال به ربات نیست.'];
        }

        return ['success' => true, 'message' => '', 'user_id' => (int) $user_id];
    }

    /**
     * ذخیره‌ی فایل رسید رسیده از کانال برای نوبتِ «در انتظار تایید واریز» همان کاربر.
     *
     * @return array{success: bool, message: string}
     */
    public function store_booking_receipt(int $user_id, int $booking_id, string $bytes, string $channel): array
    {
        $booking = Plugin::instance()->booking()->get_booking($booking_id);
        if (!$booking || (int) $booking->user_id !== $user_id) {
            return ['success' => false, 'message' => 'نوبت پیدا نشد.'];
        }
        // ۱.۲۱.۰: رسید دیرهنگام برای نوبتِ منقضی‌شده با مهلت پرداخت هم پذیرفته می‌شود.
        if (!Payment_Hold::accepts_receipt($booking)) {
            return ['success' => false, 'message' => 'این نوبت منتظر رسید واریز نیست.'];
        }
        if ($bytes === '' || strlen($bytes) > 5 * 1024 * 1024) {
            return ['success' => false, 'message' => 'حجم فایل باید کمتر از ۵ مگابایت باشد.'];
        }

        $info = @getimagesizefromstring($bytes);
        $ext  = null;
        if (is_array($info)) {
            if (($info[2] ?? 0) === IMAGETYPE_JPEG) {
                $ext = 'jpg';
            } elseif (($info[2] ?? 0) === IMAGETYPE_PNG) {
                $ext = 'png';
            }
        }
        if ($ext === null) {
            return ['success' => false, 'message' => 'فقط عکس رسید (jpg یا png) پذیرفته می‌شود.'];
        }

        $upload = wp_upload_dir();
        $sub    = '/' . Receipt_Access::DIR . '/' . gmdate('Y/m');
        $dir    = $upload['basedir'] . $sub;
        if (!wp_mkdir_p($dir)) {
            return ['success' => false, 'message' => 'ذخیره‌ی رسید ممکن نشد. لطفاً دوباره تلاش کنید.'];
        }

        $name = 'receipt-' . $booking_id . '-' . wp_generate_password(12, false, false) . '.' . $ext;
        if (file_put_contents($dir . '/' . $name, $bytes) === false) {
            return ['success' => false, 'message' => 'ذخیره‌ی رسید ممکن نشد. لطفاً دوباره تلاش کنید.'];
        }
        Receipt_Access::protect_directory();

        if (!empty($booking->receipt_path)) {
            audit_log('booking_receipt_replaced', ['booking_id' => $booking_id, 'previous_path' => (string) $booking->receipt_path]);
        }

        $outcome = Plugin::instance()->booking()->save_receipt($booking_id, ltrim($sub . '/' . $name, '/'), $channel === 'بله' ? 'bale' : $channel);
        audit_log('booking_receipt_via_channel', ['booking_id' => $booking_id, 'channel' => $channel]);

        $admin_email = get_option('admin_email');
        // رسید دیرهنگامِ بی‌بازه ایمیل جداگانه‌ی خودش را در save_receipt دارد.
        if ($admin_email && $outcome !== 'late_slot_taken') {
            wp_mail(
                $admin_email,
                'رسید واریز جدید (' . $channel . ')',
                sprintf("برای نوبت شماره %d رسید واریز از %s رسید. برای بررسی به پیشخوان ← پنل مراجعان ← نوبت‌ها بروید.", $booking_id, $channel)
            );
        }

        return ['success' => true, 'message' => 'رسید ذخیره شد.', 'outcome' => (string) $outcome];
    }

    /** ثبت پیام مراجع برای پذیرش در همان صندوق پیام‌های پنل. */
    public function send_message_to_reception(int $user_id, string $text, string $channel): bool
    {
        global $wpdb;
        $text = sanitize_textarea_field($text);
        if (mb_strlen($text) < 3) {
            return false;
        }
        $ok = $wpdb->insert(Installer::table('messages'), [
            'user_id'      => $user_id,
            'message_text' => '[' . $channel . '] ' . $text,
            'status'       => 'خوانده نشده',
            'created_at'   => now_utc(),
        ]);
        if ($ok !== false) {
            audit_log('message_sent_by_client_channel', ['user_id' => $user_id, 'channel' => $channel]);
            do_action('zdp_client_message_received', (int) $wpdb->insert_id, $user_id, $channel);
        }

        return $ok !== false;
    }

    /** علامت منبع رزرو روی ستون موجود booking_source (بدون تغییر ساختار جدول). */
    public function mark_booking_source(int $booking_id, string $source): void
    {
        global $wpdb;
        $wpdb->update(Installer::table('bookings'), ['booking_source' => sanitize_key($source)], ['id' => $booking_id], ['%s'], ['%d']);
    }
}
