<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * پل ممیزی اکوسیستم — ارسال رخدادهای امنیتی به کنسول ممیزی داشبورد یکپارچه.
 *
 * چرا این کلاس؟
 * هر افزونه لاگ محلی خودش را دارد (pas_cf_audit_log، psy_logs، pas_sms_log،
 * zdp_audit_log)، ولی این لاگ‌ها جزیره‌اند: درمانگر برای دیدن «چه کسی پرونده
 * را دید، چه کسی کد دومرحله‌ای را اشتباه زد، کدام پیامک شکست خورد» باید چهار
 * صفحه‌ی مختلف را بگردد. این کلاس یک نقطه‌ی مشترک است: رخدادهای انتخابی هر
 * افزونه را به endpoint ممیزی داشبورد POST می‌کند.
 *
 * قواعد امنیتی (هم‌راستا با کنسول داشبورد):
 *  - هیچ متن یادداشت، پاسخ آزمون، رمز، توکن یا کلید فرستاده نمی‌شود؛ فقط
 *    شناسه، نوع رخداد، نتیجه و شرح کوتاهِ بدون داده‌ی بالینی.
 *  - شماره‌ی موبایل هرگز خام فرستاده نمی‌شود؛ فقط ماسک‌شده.
 *  - رخداد بدون endpoint + secret پیکربندی‌شده ارسال نمی‌شود (fail-closed).
 *  - درخواست غیرمسدودکننده (blocking=false) است تا هرگز صفحه‌ی مراجع را
 *    کند نکند؛ شکست ارسال، رخداد را از لاگ محلیِ همان افزونه حذف نمی‌کند.
 *
 * پیکربندی (هر کدام، اول ثابت wp-config.php و بعد آپشن):
 *   define('PAS_AUDIT_ENDPOINT', 'https://dashboard.example.com/api/audit/events');
 *   define('PAS_AUDIT_SECRET', 'همان مقدار AUDIT_INGEST_SECRET داشبورد');
 *
 * فیلترها:
 *   pas_audit_endpoint / pas_audit_secret — بازنویسی مقصد و کلید
 *   pas_audit_should_send($send, $plugin, $action) — خاموش‌کردن موقت
 *   pas_audit_event($payload, $plugin, $action) — تغییر بدنه پیش از ارسال
 */
final class Pas_Core_Audit_Bridge
{
    public const OPTION_ENDPOINT  = 'pas_core_audit_endpoint';
    public const OPTION_SECRET    = 'pas_core_audit_secret';
    public const THROTTLE_SECONDS = 10;

    /**
     * شناسه‌های مجاز افزونه — همان مقادیری که کنسول ممیزی داشبورد می‌شناسد.
     *
     * @var string[]
     */
    private const KNOWN_PLUGINS = [
        'pivand-amn-core',
        'pivand-amn-case-file',
        'pivand-amn-client-portal',
        'pivand-amn-quiz-enterprise',
        'pivand-amn-sms-bridge',
        'pivand-amn-2fa',
        'peyvand-amn-unified-dashboard',
    ];

    /**
     * throttle درون‌درخواستی برای رخدادهای تکراری (مثلاً خطای یکسان در یک حلقه).
     *
     * @var array<string,bool>
     */
    private static $sent = [];

    public static function endpoint(): string
    {
        $url = defined('PAS_AUDIT_ENDPOINT')
            ? (string) PAS_AUDIT_ENDPOINT
            : (string) get_option(self::OPTION_ENDPOINT, '');

        return trim((string) apply_filters('pas_audit_endpoint', trim($url)));
    }

    public static function secret(): string
    {
        $secret = defined('PAS_AUDIT_SECRET')
            ? (string) PAS_AUDIT_SECRET
            : (string) get_option(self::OPTION_SECRET, '');

        return trim((string) apply_filters('pas_audit_secret', trim($secret)));
    }

    public static function is_configured(): bool
    {
        $url     = self::endpoint();
        $scheme  = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));

        return $url !== ''
            && self::secret() !== ''
            && in_array($scheme, ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * ثبت یک رخداد در کنسول ممیزی داشبورد.
     *
     * @param string               $plugin      شناسه‌ی افزونه (از KNOWN_PLUGINS)
     * @param string               $action      نام قراردادی رخداد مثل `2fa.verify`
     * @param string               $entity_type نوع موجودیت مثل case|assessment|security
     * @param int                  $entity_id   شناسه‌ی موجودیت (۰ اگر ندارد)
     * @param string               $status      ok|denied|error
     * @param string               $detail      شرح کوتاه بدون داده‌ی حساس
     * @param array<string,mixed>  $args        actor, actor_role, severity, entity_id, throttle
     */
    public static function record(
        string $plugin,
        string $action,
        string $entity_type = 'system',
        int $entity_id = 0,
        string $status = 'ok',
        string $detail = '',
        array $args = []
    ): bool {
        if (!self::is_configured() || !function_exists('wp_remote_post')) {
            return false;
        }

        if (!in_array($plugin, self::KNOWN_PLUGINS, true)) {
            return false;
        }

        $action = self::token($action, '/[^a-z0-9_.-]/', 64);
        if (strlen($action) < 2) {
            return false;
        }

        if (!apply_filters('pas_audit_should_send', true, $plugin, $action)) {
            return false;
        }

        $entity_type = self::token($entity_type, '/[^a-z0-9_-]/', 32);
        if (strlen($entity_type) < 2) {
            $entity_type = 'system';
        }

        $status = in_array($status, ['ok', 'denied', 'error'], true) ? $status : 'ok';
        $detail = self::detail($detail, $action);

        $actor_role = isset($args['actor_role']) ? (string) $args['actor_role'] : self::infer_actor_role();
        if (!in_array($actor_role, ['therapist', 'client', 'admin', 'system'], true)) {
            $actor_role = self::infer_actor_role();
        }

        $severity = isset($args['severity']) ? (string) $args['severity'] : self::infer_severity($action, $status);
        if (!in_array($severity, ['info', 'notice', 'warning', 'critical'], true)) {
            $severity = self::infer_severity($action, $status);
        }

        $actor = isset($args['actor']) ? (string) $args['actor'] : self::current_actor();
        $actor = mb_substr(self::clean($actor), 0, 80);
        if ($actor === '') {
            $actor = self::current_actor();
        }

        $entity_id = max(0, (int) $entity_id);

        $payload = [
            'plugin'       => $plugin,
            'action'       => $action,
            'entity_type'  => $entity_type,
            'entity_id'    => $entity_id,
            'status'       => $status,
            'actor'        => $actor,
            'actor_role'   => $actor_role,
            'severity'     => $severity,
            'detail'       => $detail,
            'correlation_id' => 'wp-' . substr(md5($plugin . '|' . $action . '|' . microtime(true) . '|' . wp_rand()), 0, 12),
        ];

        /** @var array<string,mixed> $payload */
        $payload = (array) apply_filters('pas_audit_event', $payload, $plugin, $action);

        $throttle = !isset($args['throttle']) || (bool) $args['throttle'];
        $meter    = 'pas_audit_' . md5($plugin . '|' . $action . '|' . $entity_type . '|' . $entity_id . '|' . $status);
        if ($throttle) {
            if (isset(self::$sent[$meter]) || get_transient($meter)) {
                return false;
            }
            set_transient($meter, 1, self::THROTTLE_SECONDS);
            self::$sent[$meter] = true;
        }

        $response = wp_remote_post(self::endpoint(), [
            'timeout'     => 2,
            'blocking'    => false,
            'redirection' => 0,
            'sslverify'   => true,
            'headers'     => [
                'Content-Type'   => 'application/json; charset=utf-8',
                'X-Audit-Secret' => self::secret(),
            ],
            'data_format' => 'body',
            'body'        => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        return !is_wp_error($response);
    }

    /** ماسک شماره‌ی موبایل برای شرح رخداد — هرگز شماره‌ی کامل. */
    public static function mask_mobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile);
        if (!is_string($digits) || strlen($digits) < 7) {
            return '••••';
        }

        return substr($digits, 0, 4) . '••••' . substr($digits, -3);
    }

    private static function current_actor(): string
    {
        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;

        if ($user && !empty($user->display_name)) {
            return (string) $user->display_name;
        }

        return 'سیستم';
    }

    private static function infer_actor_role(): string
    {
        if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
            return 'system';
        }

        return current_user_can('manage_options') ? 'admin' : 'therapist';
    }

    private static function infer_severity(string $action, string $status): string
    {
        if ($status !== 'ok') {
            return 'critical';
        }

        if (preg_match('/delete|revoke|export|restore/', $action)) {
            return 'warning';
        }

        if (preg_match('/create|update|settings|login/', $action)) {
            return 'notice';
        }

        return 'info';
    }

    private static function detail(string $detail, string $action): string
    {
        $detail = mb_substr(self::clean($detail), 0, 220);

        return $detail !== '' ? $detail : ('رخداد ' . $action);
    }

    private static function token(string $value, string $pattern, int $max): string
    {
        $token = (string) preg_replace($pattern, '', strtolower(trim($value)));

        return substr($token, 0, $max);
    }

    private static function clean(string $value): string
    {
        $value = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($value) : strip_tags($value);
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
