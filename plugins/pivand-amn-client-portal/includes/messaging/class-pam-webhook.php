<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Webhook بله: POST /wp-json/pamsg/v1/bale/{secret}
 * - secret تصادفی ۴۰ کاراکتری در option، مقایسه با hash_equals.
 * - هر update_id فقط یک بار پردازش می‌شود (Pam_Store::claim_update).
 * - همیشه 200 برمی‌گرداند تا بله update را بی‌نهایت تکرار نکند؛ خطاها لاگ می‌شوند.
 *
 * ۱.۲۴.۰ — Webhook تلگرام: POST /wp-json/pamsg/v1/telegram/{secret}
 * - فقط از رله (Cloudflare Worker) می‌رسد: تلگرام → {relay}/in/{secret} → اینجا.
 * - هر دو باید برابر option pam_telegram_webhook_secret باشند (hash_equals): secret مسیر
 *   و سرآیند X-Telegram-Bot-Api-Secret-Token (که setWebhook با secret_token به تلگرام داده).
 * - تکرار update_id با کانال 'telegram' در pam_webhook_events کنار گذاشته می‌شود.
 * - فقط وقتی pam_telegram_enabled روشن و توکن و رله تنظیم است.
 */
final class Pam_Webhook
{
    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
        add_action('pam_prune_events', ['Pam_Store', 'prune_events']);
        if (!wp_next_scheduled('pam_prune_events')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'pam_prune_events');
        }
    }

    public static function routes(): void
    {
        register_rest_route('pamsg/v1', '/bale/(?P<secret>[A-Za-z0-9]{20,80})', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle'],
            'permission_callback' => [self::class, 'check_secret'],
        ]);
        register_rest_route('pamsg/v1', '/telegram/(?P<secret>[A-Za-z0-9]{20,80})', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'handle_telegram'],
            'permission_callback' => [self::class, 'check_telegram'],
        ]);
    }

    /** ۱.۲۴.۰ — secret جدای تلگرام (۴۰ نویسه‌ی حرف/رقم؛ برای مسیر و secret_token مشترک). */
    public static function telegram_secret(): string
    {
        $secret = (string) get_option('pam_telegram_webhook_secret', '');
        if (!preg_match('/^[A-Za-z0-9]{20,80}$/', $secret)) {
            $secret = wp_generate_password(40, false, false);
            update_option('pam_telegram_webhook_secret', $secret, false);
        }

        return $secret;
    }

    /** آدرسی که رله به آن POST می‌کند (برای نمایش پوشیده در پیشخوان). */
    public static function telegram_url(): string
    {
        return rest_url('pamsg/v1/telegram/' . self::telegram_secret());
    }

    public static function check_telegram(\WP_REST_Request $request): bool
    {
        if (!class_exists('Pam_Telegram_Api') || !Pam_Telegram_Api::enabled()) {
            return false;
        }
        $secret = self::telegram_secret();
        $path   = (string) $request->get_param('secret');
        $header = (string) $request->get_header('X-Telegram-Bot-Api-Secret-Token');

        return $path !== '' && $header !== '' && hash_equals($secret, $path) && hash_equals($secret, $header);
    }

    public static function handle_telegram(\WP_REST_Request $request): \WP_REST_Response
    {
        $update = json_decode((string) $request->get_body(), true);
        if (!is_array($update) || !isset($update['update_id'])) {
            return new \WP_REST_Response(['ok' => true], 200);
        }
        if (!Pam_Store::claim_update(Pam_Bot::TELEGRAM, (string) $update['update_id'])) {
            return new \WP_REST_Response(['ok' => true, 'duplicate' => true], 200);
        }
        try {
            Pam_Bot::for_channel(Pam_Bot::TELEGRAM)->handle_update($update);
        } catch (\Throwable $e) {
            error_log('PAM telegram bot error: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        }

        return new \WP_REST_Response(['ok' => true], 200);
    }

    public static function secret(): string
    {
        $secret = (string) get_option('pam_bale_webhook_secret', '');
        if ($secret === '') {
            $secret = wp_generate_password(40, false, false);
            update_option('pam_bale_webhook_secret', $secret, false);
        }

        return $secret;
    }

    public static function url(): string
    {
        return rest_url('pamsg/v1/bale/' . self::secret());
    }

    public static function check_secret(\WP_REST_Request $request): bool
    {
        $given = (string) $request->get_param('secret');

        return $given !== '' && hash_equals(self::secret(), $given) && (bool) get_option('pam_bale_enabled');
    }

    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $update = json_decode((string) $request->get_body(), true);
        if (!is_array($update) || !isset($update['update_id'])) {
            return new \WP_REST_Response(['ok' => true], 200);
        }
        if (!Pam_Store::claim_update(Pam_Bot::CHANNEL, (string) $update['update_id'])) {
            return new \WP_REST_Response(['ok' => true, 'duplicate' => true], 200);
        }
        try {
            (new Pam_Bot())->handle_update($update);
        } catch (\Throwable $e) {
            error_log('PAM bot error: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        }

        return new \WP_REST_Response(['ok' => true], 200);
    }
}
