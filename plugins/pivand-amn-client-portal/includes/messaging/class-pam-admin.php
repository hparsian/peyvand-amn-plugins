<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * تنظیمات ← «ربات بله پیوند امن»: توکن (یا ثابت PAM_BALE_TOKEN)، روشن/خاموش،
 * تست اتصال، ثبت و حذف Webhook. فقط برای manage_options.
 */
final class Pam_Admin
{
    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_pam_bale_save', [self::class, 'save']);
        add_action('admin_post_pam_bale_action', [self::class, 'action']);
    }

    public static function menu(): void
    {
        add_options_page('ربات بله پیوند امن', 'ربات بله پیوند امن', 'manage_options', 'pam-bale', [self::class, 'render']);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $has_const = defined('PAM_BALE_TOKEN') && PAM_BALE_TOKEN !== '';
        $has_token = Pam_Bale_Api::token() !== '';
        $enabled   = (bool) get_option('pam_bale_enabled');
        $notice    = isset($_GET['pam_notice']) ? sanitize_text_field(wp_unslash($_GET['pam_notice'])) : '';
        ?>
        <div class="wrap" dir="rtl">
            <h1>ربات بله پیوند امن</h1>
            <?php if ($notice !== '') : ?>
                <div class="notice notice-info"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="pam_bale_save">
                <?php wp_nonce_field('pam_bale_save'); ?>
                <table class="form-table">
                    <tr>
                        <th>توکن بازو</th>
                        <td>
                            <?php if ($has_const) : ?>
                                <p>از ثابت <code>PAM_BALE_TOKEN</code> در wp-config.php خوانده می‌شود.</p>
                            <?php else : ?>
                                <input type="password" name="pam_bale_token" class="regular-text" autocomplete="off" placeholder="<?php echo $has_token ? 'ذخیره شده — برای تغییر مقدار جدید بگذارید' : '123456789:ABC...'; ?>">
                                <p class="description">توکن هرگز نمایش داده نمی‌شود. ترجیحاً به‌جای اینجا در wp-config.php تعریف کنید: <code>define('PAM_BALE_TOKEN', '...');</code></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>فعال</th>
                        <td><label><input type="checkbox" name="pam_bale_enabled" value="1" <?php checked($enabled); ?>> ربات به پیام‌ها پاسخ بدهد</label></td>
                    </tr>
                </table>
                <?php submit_button('ذخیره'); ?>
            </form>
            <hr>
            <h2>اتصال</h2>
            <p>آدرس Webhook (محرمانه): <code><?php echo esc_html(preg_replace('#/[A-Za-z0-9]{40}$#', '/••••', Pam_Webhook::url())); ?></code></p>
            <?php foreach (['test' => 'تست اتصال (getMe)', 'set' => 'ثبت Webhook', 'info' => 'وضعیت Webhook', 'delete' => 'حذف Webhook'] as $key => $label) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin-left:8px">
                    <input type="hidden" name="action" value="pam_bale_action">
                    <input type="hidden" name="do" value="<?php echo esc_attr($key); ?>">
                    <?php wp_nonce_field('pam_bale_action'); ?>
                    <?php submit_button($label, 'secondary', 'submit', false); ?>
                </form>
            <?php endforeach; ?>
        </div>
        <?php
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی ندارید.', 403);
        }
        check_admin_referer('pam_bale_save');
        $token = isset($_POST['pam_bale_token']) ? trim(sanitize_text_field(wp_unslash($_POST['pam_bale_token']))) : '';
        if ($token !== '') {
            if (!preg_match('/^\d{5,15}:[A-Za-z0-9_-]{20,80}$/', $token)) {
                self::back('قالب توکن درست نیست.');
            }
            update_option('pam_bale_token', $token, false);
        }
        update_option('pam_bale_enabled', empty($_POST['pam_bale_enabled']) ? 0 : 1, false);
        self::back('ذخیره شد.');
    }

    public static function action(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی ندارید.', 403);
        }
        check_admin_referer('pam_bale_action');
        $api = new Pam_Bale_Api();
        $do  = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';

        if ($do === 'test') {
            $me = $api->call('getMe');
            self::back($me ? 'اتصال برقرار است: @' . ($me['username'] ?? '') : 'اتصال ناموفق بود (توکن یا دسترسی سرور به tapi.bale.ai را بررسی کنید).');
        }
        if ($do === 'set') {
            $ok = $api->call('setWebhook', ['url' => Pam_Webhook::url()]);
            self::back($ok !== null ? 'Webhook ثبت شد.' : 'ثبت Webhook ناموفق بود.');
        }
        if ($do === 'info') {
            $info = $api->call('getWebhookInfo');
            if (!$info) {
                self::back('دریافت وضعیت ناموفق بود.');
            }
            $set = !empty($info['url']) ? 'ثبت شده' : 'ثبت نشده';
            self::back('Webhook: ' . $set . ' — پیام‌های در صف: ' . (int) ($info['pending_update_count'] ?? 0) . (empty($info['last_error_message']) ? '' : ' — آخرین خطا: ' . substr((string) $info['last_error_message'], 0, 120)));
        }
        if ($do === 'delete') {
            $ok = $api->call('deleteWebhook');
            self::back($ok !== null ? 'Webhook حذف شد.' : 'حذف Webhook ناموفق بود.');
        }
        self::back('');
    }

    private static function back(string $notice): void
    {
        wp_safe_redirect(add_query_arg('pam_notice', rawurlencode($notice), admin_url('options-general.php?page=pam-bale')));
        exit;
    }
}
