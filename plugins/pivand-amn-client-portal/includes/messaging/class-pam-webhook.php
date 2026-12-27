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
