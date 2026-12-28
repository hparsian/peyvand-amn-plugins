<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۲۳.۰ — محافظت در برابر سوءاستفاده (بدون کپچای بیرونی و بدون تغییر ساختار جدول):
 *  - سقف روزانه‌ی کد ورود برای هر موبایل/ایمیل و هر IP (سایت) و هر موبایل (بله، کلید مشترک با سایت).
 *  - بودجه‌ی سراسری پیامک کد در یک ساعت غلتان (سایت + بله) با هشدار حداکثر یک‌بار در ساعت.
 *  - توکن زمان‌دار امضاشده + فیلد تله (honeypot) روی فرم درخواست کد سایت.
 *  - بستن موقت رزرو آنلاین پرداختی بعد از چند نوبت پرداخت‌نشده‌ی منقضی (hold_expired_at).
 *
 * همه‌ی شمارنده‌ها روی Security::allow (GET_LOCK) سوار است؛ داده‌ی تازه فقط option،
 * transient و user meta (zdp_booking_block_lifted_at) است.
 */
final class Anti_Abuse
{
    // ───────────────────────────── تنظیمات ─────────────────────────────
    public const OPT_DAY_MOBILE       = 'zdp_otp_daily_per_mobile';
    public const OPT_DAY_IP           = 'zdp_otp_daily_per_ip';
    public const OPT_SMS_BUDGET       = 'zdp_sms_hourly_budget';
    public const OPT_FORM_GUARD       = 'zdp_otp_form_guard';
    public const OPT_NOSHOW_THRESHOLD = 'zdp_noshow_threshold';
    public const OPT_NOSHOW_WINDOW    = 'zdp_noshow_window_days';
    public const OPT_NOSHOW_BLOCK     = 'zdp_noshow_block_days';

    /** پیش‌فرض و سقف هر تنظیم عددی (۰ = خاموش). */
    public const NUMERIC = [
        self::OPT_DAY_MOBILE       => ['default' => 5, 'max' => 100],
        self::OPT_DAY_IP           => ['default' => 20, 'max' => 1000],
        self::OPT_SMS_BUDGET       => ['default' => 100, 'max' => 5000],
        self::OPT_NOSHOW_THRESHOLD => ['default' => 2, 'max' => 10],
        self::OPT_NOSHOW_WINDOW    => ['default' => 7, 'max' => 90],
        self::OPT_NOSHOW_BLOCK     => ['default' => 7, 'max' => 90],
    ];

    public const META_LIFTED = 'zdp_booking_block_lifted_at';

    public const DAY  = 86400;
    public const HOUR = 3600;

    /** فرم درخواست کد: حداقل فاصله‌ی ارسال از رندر و حداکثر عمر توکن (ثانیه). */
    public const FORM_MIN_SECONDS = 3;
    public const FORM_MAX_AGE     = 7200;
    public const FORM_TOKEN_PARAM = 'zdp_ft';
    public const HONEYPOT_PARAM   = 'zdp_hp';

    private const BUDGET_LOG_KEY = 'zdp_sms_budget_log';
    private const BUDGET_LOCK    = 'zdp_sms_budget_lock';

    public static function setting(string $opt): int
    {
        $conf = self::NUMERIC[$opt] ?? ['default' => 0, 'max' => 0];

        return self::sanitize_setting($opt, get_option($opt, $conf['default']), (int) $conf['default']);
    }

    /** عدد صحیح ۰..سقف؛ مقدار خالی/نامعتبر → $current. */
    public static function sanitize_setting(string $opt, $raw, int $current): int
    {
        $conf = self::NUMERIC[$opt] ?? ['default' => 0, 'max' => 0];
        $s    = trim(normalize_digits((string) $raw));
        if ($s === '' || !preg_match('/^\d+$/', $s)) {
            return $current;
        }

        return max(0, min((int) $conf['max'], (int) $s));
    }

    public static function form_guard_enabled(): bool
    {
        return (bool) get_option(self::OPT_FORM_GUARD, true);
    }

    public static function fa(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    // ───────────────────────────── سقف روزانه‌ی کد ─────────────────────────────

    public static function key_day_mobile(string $mobile): string
    {
        return 'otp_day_mobile_' . $mobile; // مشترک سایت و بله
    }

    public static function key_day_ip(string $ip): string
    {
        return 'otp_day_ip_' . md5($ip);
    }

    public static function key_day_email(string $email): string
    {
        return 'otp_day_email_' . md5($email);
    }

    public static function key_day_email_ip(string $ip): string
    {
        return 'otp_day_email_ip_' . md5($ip);
    }

    /**
     * یک واحد از سقف روزانه را رزرو می‌کند. اگر رد شود، دلیل ('subject_day' یا 'ip_day')
     * برمی‌گردد و چیزی مصرف‌شده باقی نمی‌ماند. $ip_key خالی = بدون سقف IP (بله).
     */
    public static function daily_reserve(Security $sec, string $subject_key, string $ip_key = ''): ?string
    {
        $m = self::setting(self::OPT_DAY_MOBILE);
        if ($m > 0 && !$sec->allow($subject_key, $m, self::DAY)) {
            return 'subject_day';
        }
        $i = self::setting(self::OPT_DAY_IP);
        if ($ip_key !== '' && $i > 0 && !$sec->allow($ip_key, $i, self::DAY)) {
            if ($m > 0) {
                $sec->release($subject_key);
            }

            return 'ip_day';
        }

        return null;
    }

    /** ارسال انجام نشد: رزرو روزانه پس داده می‌شود. */
    public static function daily_release(Security $sec, string $subject_key, string $ip_key = ''): void
    {
        if (self::setting(self::OPT_DAY_MOBILE) > 0) {
            $sec->release($subject_key);
        }
        if ($ip_key !== '' && self::setting(self::OPT_DAY_IP) > 0) {
            $sec->release($ip_key);
        }
    }

    // ───────────────────────────── بودجه‌ی ساعتی پیامک ─────────────────────────────

    /** @return int[] */
    private static function budget_log(int $now): array
    {
        $raw = get_transient(self::BUDGET_LOG_KEY);
        $log = is_array($raw) ? array_map('intval', $raw) : [];

        return array_values(array_filter($log, static fn (int $t) => $t > $now - self::HOUR && $t <= $now + 60));
    }

    /** شمار پیامک‌های کدِ ارسال‌شده در ۶۰ دقیقه‌ی گذشته (سایت + بله). */
    public static function budget_used(?int $now = null): int
    {
        return count(self::budget_log($now ?? time()));
    }

    /**
     * یک پیامک از بودجه‌ی ساعت غلتان رزرو می‌کند. null = بودجه پر است (رد)؛
     * عدد = برچسب رزرو برای budget_release (۰ وقتی بودجه خاموش است).
     */
    public static function budget_reserve(?int $now = null): ?int
    {
        $limit = self::setting(self::OPT_SMS_BUDGET);
        if ($limit <= 0) {
            return 0;
        }
        global $wpdb;
        $now = $now ?? time();
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', self::BUDGET_LOCK)) !== 1) {
            // قفل نشد: بودجه نباید همه‌ی ورودها را ببندد؛ بقیه‌ی محدودیت‌ها همچنان برقرارند.
            audit_log('sms_budget_lock_failed');

            return 0;
        }
        try {
            $log = self::budget_log($now);
            if (count($log) >= $limit) {
                return null;
            }
            $log[] = $now;
            set_transient(self::BUDGET_LOG_KEY, $log, self::HOUR + 60);

            return $now;
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::BUDGET_LOCK));
        }
    }

    /** پیامک رزروشده ارسال نشد: همان یک مورد از دفتر برداشته می‌شود. */
    public static function budget_release(int $stamp): void
    {
        if ($stamp <= 0) {
            return;
        }
        global $wpdb;
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', self::BUDGET_LOCK)) !== 1) {
            return;
        }
        $raw = get_transient(self::BUDGET_LOG_KEY);
        $log = is_array($raw) ? array_map('intval', $raw) : [];
        $at  = array_search($stamp, $log, true);
        if ($at !== false) {
            unset($log[$at]);
            set_transient(self::BUDGET_LOG_KEY, array_values($log), self::HOUR + 60);
        }
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::BUDGET_LOCK));
    }

    /**
     * بودجه پر شد: Audit برای هر رد، و هشدار (ایمیل مدیر + گفتگوهای پذیرش بله)
     * حداکثر یک‌بار در هر ساعت.
     */
    public static function budget_exceeded(Security $sec, string $channel): void
    {
        $limit = self::setting(self::OPT_SMS_BUDGET);
        audit_log('sms_budget_exceeded', ['channel' => $channel, 'limit' => $limit]);
        if (!$sec->allow('sms_budget_alert', 1, self::HOUR)) {
            return;
        }
        $text = '⚠️ سقف ارسال پیامک ساعتی پر شد (' . self::fa((string) $limit) . ' پیامک کد در ۶۰ دقیقه‌ی گذشته). '
            . 'تا خالی شدن سهمیه، کد پیامکی تازه فرستاده نمی‌شود؛ ورود با ایمیل در سایت و اتصال بله با دکمه‌ی ارسال شماره کار می‌کند. '
            . 'اگر این حجم طبیعی نیست، «لاگ امنیتی» پیشخوان را بررسی کنید.';
        $admin = (string) get_option('admin_email', '');
        if ($admin !== '') {
            wp_mail($admin, 'هشدار: سقف ساعتی پیامک کد ورود پر شد', $text);
        }
        if (class_exists('\Pam_Staff')) {
            \Pam_Staff::broadcast($text);
        }
        audit_log('sms_budget_alert_sent', ['channel' => $channel]);
    }

    // ───────────────────────────── فرم درخواست کد (سایت) ─────────────────────────────

    private static function form_sig(int $ts): string
    {
        return substr(hash_hmac('sha256', 'zdp_otp_form|' . $ts, wp_salt('nonce')), 0, 32);
    }

    /** توکن «زمان رندر فرم» امضاشده با wp_salt؛ به IP/کاربر بسته نیست (شبکه‌ی موبایل IP عوض می‌کند). */
    public static function mint_form_token(?int $now = null): string
    {
        $ts = $now ?? time();

        return $ts . '.' . self::form_sig($ts);
    }

    /**
     * null = پذیرفته؛ وگرنه دلیل: honeypot | token_missing | token_invalid | too_fast | token_expired.
     */
    public static function check_form(string $token, string $honeypot, ?int $now = null): ?string
    {
        if (!self::form_guard_enabled()) {
            return null;
        }
        if (trim($honeypot) !== '') {
            return 'honeypot';
        }
        $token = trim($token);
        if ($token === '') {
            return 'token_missing';
        }
        if (!preg_match('/^(\d{9,11})\.([a-f0-9]{32})$/', $token, $m) || !hash_equals(self::form_sig((int) $m[1]), $m[2])) {
            return 'token_invalid';
        }
        $age = ($now ?? time()) - (int) $m[1];
        if ($age < self::FORM_MIN_SECONDS) {
            return 'too_fast';
        }
        if ($age > self::FORM_MAX_AGE) {
            return 'token_expired';
        }

        return null;
    }

    /** پاسخ عمومی (بدون افشای دلیل) + Audit با دلیل. */
    public static function form_rejection(string $reason, string $channel): array
    {
        audit_log('otp_form_rejected', ['reason' => $reason, 'channel' => $channel, 'ip' => md5(get_client_ip())]);

        return [
            'success' => false,
            'data'    => [
                'message'            => 'درخواست شما پذیرفته نشد. لطفاً چند ثانیه صبر کنید و دوباره «دریافت کد تایید» را بزنید.',
                'refresh_form_token' => true,
            ],
        ];
    }

    // ───────────────────────────── بستن رزرو آنلاین (نوبت پرداخت‌نشده) ─────────────────────────────

    /** شماره‌ی موبایل کاربر از همان متاهای zdp_get_user_mobile (cellphone، بعد zdp_mobile). */
    private static function user_mobile(int $user_id): string
    {
        $m = (string) get_user_meta($user_id, 'cellphone', true);

        return $m !== '' ? $m : (string) get_user_meta($user_id, 'zdp_mobile', true);
    }

    /** خود کاربر + هر حساب دیگری با همان موبایل. @return int[] */
    public static function related_user_ids(int $user_id): array
    {
        global $wpdb;
        $ids    = [$user_id];
        $mobile = self::user_mobile($user_id);
        if ($mobile !== '') {
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key IN ('cellphone', 'zdp_mobile') AND meta_value = %s",
                $mobile
            ));
            foreach ((array) $rows as $r) {
                $ids[] = (int) $r;
            }
        }

        return array_values(array_unique(array_filter($ids, static fn (int $i) => $i > 0)));
    }

    private static function utc_ts(string $mysql): int
    {
        $t = strtotime($mysql . ' UTC');

        return $t === false ? 0 : $t;
    }

    /**
     * وضعیت بستن رزرو آنلاین. null = آزاد. نوبتی که بعد از انقضا رسید (حتی دیرهنگام)
     * دارد شمرده نمی‌شود. انقضاهای پیش از «برداشتن محدودیت» توسط پذیرش نادیده گرفته می‌شوند.
     *
     * @return array{until:int, count:int}|null
     */
    public static function booking_block(int $user_id, ?int $now = null): ?array
    {
        $threshold = self::setting(self::OPT_NOSHOW_THRESHOLD);
        $window    = self::setting(self::OPT_NOSHOW_WINDOW);
        $block     = self::setting(self::OPT_NOSHOW_BLOCK);
        if ($user_id <= 0 || $threshold <= 0 || $window <= 0 || $block <= 0) {
            return null;
        }
        global $wpdb;
        $now   = $now ?? time();
        $ids   = self::related_user_ids($user_id);
        $since = gmdate('Y-m-d H:i:s', $now - ($window + $block) * self::DAY);
        $b     = Installer::table('bookings');
        $r     = Installer::table('booking_receipts');
        $rows  = $wpdb->get_col($wpdb->prepare(
            "SELECT b.hold_expired_at FROM $b b
             WHERE b.user_id IN (" . implode(',', array_map('intval', $ids)) . ")
               AND b.status = %s AND b.hold_expired_at IS NOT NULL AND b.hold_expired_at >= %s
               AND (b.receipt_path IS NULL OR b.receipt_path = '')
               AND NOT EXISTS (SELECT 1 FROM $r r WHERE r.booking_id = b.id)
             ORDER BY b.hold_expired_at ASC",
            Payment_Hold::STATUS_FAILED,
            $since
        ));

        $lifted = (string) get_user_meta($user_id, self::META_LIFTED, true);
        $lifted_ts = $lifted !== '' ? self::utc_ts($lifted) : 0;
        $ts = [];
        foreach ((array) $rows as $row) {
            $t = self::utc_ts((string) $row);
            if ($t > 0 && $t > $lifted_ts && $t <= $now) {
                $ts[] = $t;
            }
        }
        $until = 0;
        for ($j = $threshold - 1, $n = count($ts); $j < $n; $j++) {
            if ($ts[$j] - $ts[$j - $threshold + 1] <= $window * self::DAY) {
                $until = max($until, $ts[$j] + $block * self::DAY);
            }
        }

        return $until > $now ? ['until' => $until, 'count' => count($ts)] : null;
    }

    /** تاریخ شمسی (وقت تهران) با رقم فارسی، مثل «۱۵ دی ۱۴۰۵». */
    public static function jalali_date(int $ts): string
    {
        $local = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d');

        return self::fa(Jalali::gregorian_to_jalali_string($local));
    }

    public static function block_message(int $until): string
    {
        $words = [2 => 'دو', 3 => 'سه', 4 => 'چهار', 5 => 'پنج', 6 => 'شش', 7 => 'هفت', 8 => 'هشت', 9 => 'نه', 10 => 'ده'];
        $th    = self::setting(self::OPT_NOSHOW_THRESHOLD);
        $count = $words[$th] ?? self::fa((string) $th);

        return 'به‌دلیل ' . $count . ' نوبت پرداخت‌نشده‌ی اخیر، تا تاریخ ' . self::jalali_date($until)
            . ' رزرو آنلاین برای شما بسته است. لطفاً با پذیرش تماس بگیرید.';
    }

    /** پیام رد برای ساخت نوبت پرداختی آنلاین (سایت، پنل، بله)؛ null یعنی مجاز. */
    public static function booking_block_error(int $user_id): ?string
    {
        $blk = self::booking_block($user_id);
        if ($blk === null) {
            return null;
        }
        audit_log('booking_refused_noshow_block', ['user_id' => $user_id, 'until' => gmdate('Y-m-d H:i:s', $blk['until'])]);

        return self::block_message($blk['until']);
    }

    /** پذیرش/مدیر محدودیت را برمی‌دارد: انقضاهای تا همین لحظه دیگر شمرده نمی‌شوند. */
    public static function lift_booking_block(int $user_id, int $actor_id): void
    {
        $at = gmdate('Y-m-d H:i:s');
        foreach (self::related_user_ids($user_id) as $uid) {
            update_user_meta($uid, self::META_LIFTED, $at); // حساب‌های هم‌موبایل هم آزاد شوند
        }
        audit_log('booking_block_lifted', ['user_id' => $user_id, 'actor_id' => $actor_id]);
    }
}
