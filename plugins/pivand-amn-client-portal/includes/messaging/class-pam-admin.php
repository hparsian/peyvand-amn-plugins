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
        add_action('admin_post_pam_wallet_save', [self::class, 'save_wallet']);
        add_action('admin_post_pam_bale_profile', [self::class, 'profile_action']);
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
            <h2>پرداخت با کیف پول بله</h2>
            <?php
            $w_enabled   = (int) get_option('pam_wallet_enabled', 0) === 1;
            $w_test      = Pam_Wallet::test_mode();
            $w_const     = defined('PAM_WALLET_PROVIDER_TOKEN') && PAM_WALLET_PROVIDER_TOKEN !== '';
            $w_has_token = Pam_Wallet::stored_token() !== '';
            ?>
            <p class="description">صورتحساب sendInvoice در گفتگوی بله؛ پول مستقیم به کیف پول مالک بازو می‌رود. کارت‌به‌کارت و رسید بدون تغییر در دسترس می‌ماند. پرداخت موفق، نوبت را «منتظر تأیید پذیرش» می‌کند و بسته فقط با تأیید پذیرش فعال می‌شود.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="pam_wallet_save">
                <?php wp_nonce_field('pam_wallet_save'); ?>
                <table class="form-table">
                    <tr>
                        <th>فعال</th>
                        <td><label><input type="checkbox" name="pam_wallet_enabled" value="1" <?php checked($w_enabled); ?>> گزینه‌ی «پرداخت با کیف پول بله» در پنل، چک‌اوت و ربات نمایش داده شود</label></td>
                    </tr>
                    <tr>
                        <th>حالت آزمایشی</th>
                        <td><label><input type="checkbox" name="pam_wallet_test_mode" value="1" <?php checked($w_test); ?>> از توکن آزمایشی <code><?php echo esc_html(Pam_Wallet::TEST_TOKEN); ?></code> استفاده شود (پولی جابه‌جا نمی‌شود؛ فقط مالک بازو می‌تواند پرداخت کند)</label></td>
                    </tr>
                    <tr>
                        <th>توکن پرداخت کیف پول (provider_token)</th>
                        <td>
                            <?php if ($w_const) : ?>
                                <p>از ثابت <code>PAM_WALLET_PROVIDER_TOKEN</code> در wp-config.php خوانده می‌شود.</p>
                            <?php else : ?>
                                <input type="password" name="pam_wallet_provider_token" class="regular-text" autocomplete="off" placeholder="<?php echo $w_has_token ? 'ذخیره شده — برای تغییر مقدار جدید بگذارید' : 'از @botfather ← کیف پول'; ?>">
                                <?php if ($w_has_token) : ?>
                                    <label style="margin-right:12px"><input type="checkbox" name="pam_wallet_clear_token" value="1"> پاک کردن توکن ذخیره‌شده</label>
                                <?php endif; ?>
                                <p class="description">هرگز نمایش داده نمی‌شود و در لاگ نوشته نمی‌شود. تا وقتی «حالت آزمایشی» روشن است استفاده نمی‌شود.</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>نام کاربری بازو</th>
                        <td><input type="text" name="pam_bale_bot_username" class="regular-text" dir="ltr" value="<?php echo esc_attr(Pam_Wallet::bot_username()); ?>">
                            <p class="description">برای لینک <code dir="ltr">https://ble.ir/<?php echo esc_html(Pam_Wallet::bot_username()); ?>?start=pay_…</code>؛ با «تست اتصال» خودکار به‌روز می‌شود.</p></td>
                    </tr>
                </table>
                <p>وضعیت: <strong><?php echo Pam_Wallet::enabled() ? ($w_test ? 'فعال — آزمایشی' : 'فعال — واقعی') : 'خاموش'; ?></strong></p>
                <?php submit_button('ذخیره‌ی تنظیمات کیف پول'); ?>
            </form>
            <hr>
            <?php self::render_profile(); ?>
            <hr>
            <?php if (class_exists('Pam_Staff')) { Pam_Staff::render_admin_section(); } ?>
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

    /** ۱.۱۹.۰ — «پروفایل بازو»: متن‌ها، تصویر و دکمه‌ی همگام‌سازی. هیچ توکنی چاپ نمی‌شود. */
    private static function render_profile(): void
    {
        $sync = get_option(Pam_Bot_Profile::OPTION_RESULTS, []);
        $read = get_option(Pam_Bot_Profile::OPTION_RESULTS . '_read', []);
        $pid  = Pam_Bot_Profile::profile_attachment_id();
        $wid  = Pam_Bot_Profile::welcome_attachment_id();
        $img  = static function (int $id): string {
            if ($id <= 0 || !function_exists('wp_get_attachment_image_url')) {
                return '—';
            }
            $url = (string) wp_get_attachment_image_url($id, 'thumbnail');

            return $url !== '' ? '<img src="' . esc_url($url) . '" alt="" style="width:48px;height:48px;object-fit:contain;vertical-align:middle;border:1px solid #ddd;background:#fff"> #' . (int) $id : '#' . (int) $id;
        };
        ?>
        <h2 id="pam-bale-profile">پروفایل بازو</h2>
        <p class="description">نام، توضیح کوتاه (صفحه‌ی پروفایل بازو)، متن خوش‌آمد (در گفتگوی خالی پیش از «شروع»)، فرمان‌های منوی «/» و تصویر پروفایل از همین‌جا با API بله تنظیم می‌شوند. متن‌ها را ویرایش و ذخیره کنید، سپس «همگام‌سازی پروفایل بازو» را بزنید.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="pam_bale_profile">
            <?php wp_nonce_field('pam_bale_profile'); ?>
            <table class="form-table">
                <tr>
                    <th>نام بازو <small>(حداکثر <?php echo (int) Pam_Bot_Profile::NAME_MAX; ?>)</small></th>
                    <td><input type="text" name="pam_bale_profile_name" class="regular-text" maxlength="<?php echo (int) Pam_Bot_Profile::NAME_MAX; ?>" value="<?php echo esc_attr(Pam_Bot_Profile::name()); ?>"></td>
                </tr>
                <tr>
                    <th>توضیح کوتاه پروفایل <small>(حداکثر <?php echo (int) Pam_Bot_Profile::SHORT_MAX; ?>)</small></th>
                    <td><input type="text" name="pam_bale_profile_short" class="large-text" maxlength="<?php echo (int) Pam_Bot_Profile::SHORT_MAX; ?>" value="<?php echo esc_attr(Pam_Bot_Profile::short_description()); ?>"></td>
                </tr>
                <tr>
                    <th>متن خوش‌آمد پیش از شروع <small>(حداکثر <?php echo (int) Pam_Bot_Profile::DESC_MAX; ?>)</small></th>
                    <td><textarea name="pam_bale_profile_desc" rows="9" class="large-text" maxlength="<?php echo (int) Pam_Bot_Profile::DESC_MAX; ?>"><?php echo esc_textarea(Pam_Bot_Profile::description()); ?></textarea></td>
                </tr>
                <tr>
                    <th>فرمان‌ها</th>
                    <td><textarea name="pam_bale_profile_commands" rows="6" class="large-text" dir="auto"><?php echo esc_textarea(Pam_Bot_Profile::commands_text(Pam_Bot_Profile::commands())); ?></textarea>
                        <p class="description">هر خط: <code>command - توضیح</code> (فقط a-z، 0-9 و _). ربات به start، book، mybookings، packages، contact، help و menu پاسخ می‌دهد.</p></td>
                </tr>
                <tr>
                    <th>زیرنویس پیام خوش‌آمد (/start)</th>
                    <td><textarea name="pam_bale_welcome_caption" rows="7" class="large-text" maxlength="<?php echo (int) Pam_Bot_Profile::CAPTION_MAX; ?>"><?php echo esc_textarea(Pam_Bot_Profile::caption()); ?></textarea></td>
                </tr>
                <tr>
                    <th>تصویر پروفایل (شناسه پیوست)</th>
                    <td><input type="number" min="0" name="pam_bale_profile_photo_id" value="<?php echo (int) get_option('pam_bale_profile_photo_id', 0); ?>" class="small-text"> فعلی: <?php echo $img($pid); // phpcs:ignore -- escaped above ?>
                        <p class="description">۰ = نشان سایت (Site Icon)، وگرنه لوگوی قالب. به JPG مربعی ۶۴۰×۶۴۰ با زمینه‌ی سفید تبدیل می‌شود.</p></td>
                </tr>
                <tr>
                    <th>عکس پیام خوش‌آمد (شناسه پیوست)</th>
                    <td><input type="number" min="0" name="pam_bale_welcome_photo_id" value="<?php echo (int) get_option('pam_bale_welcome_photo_id', 0); ?>" class="small-text"> فعلی: <?php echo $img($wid); // phpcs:ignore -- escaped above ?>
                        <p class="description">۰ = لوگوی سایت. می‌توانید شناسه‌ی یک تصویر کلینیک از کتابخانه‌ی رسانه را بگذارید.</p></td>
                </tr>
            </table>
            <p>
                <button type="submit" name="do" value="save" class="button">ذخیره‌ی متن‌ها</button>
                <button type="submit" name="do" value="sync" class="button button-primary">همگام‌سازی پروفایل بازو</button>
                <button type="submit" name="do" value="read" class="button">خواندن پروفایل فعلی از بله</button>
            </p>
        </form>
        <?php if (!empty($sync['results']) && is_array($sync['results'])) : ?>
            <h3>نتیجه‌ی آخرین همگام‌سازی <small>(<?php echo esc_html(function_exists('wp_date') ? (string) wp_date('Y-m-d H:i', (int) ($sync['time'] ?? 0)) : ''); ?>)</small></h3>
            <table class="widefat striped" style="max-width:820px"><tbody>
            <?php foreach ($sync['results'] as $method => $r) : ?>
                <tr><td dir="ltr"><code><?php echo esc_html((string) $method); ?></code></td>
                    <td><?php echo !empty($r['ok']) ? '<strong style="color:#008a20">✓ موفق</strong>' : '<strong style="color:#d63638">✗ خطا</strong> ' . esc_html((string) ($r['error'] ?? '')); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
        <?php if (!empty($read['results']) && is_array($read['results'])) : ?>
            <h3>پروفایل فعلی در بله <small>(<?php echo esc_html(function_exists('wp_date') ? (string) wp_date('Y-m-d H:i', (int) ($read['time'] ?? 0)) : ''); ?>)</small></h3>
            <table class="widefat striped" style="max-width:820px"><tbody>
            <?php foreach ($read['results'] as $method => $r) : ?>
                <tr><td dir="ltr"><code><?php echo esc_html((string) $method); ?></code></td>
                    <td style="white-space:pre-wrap"><?php echo !empty($r['ok']) ? esc_html((string) ($r['value'] ?? '')) : '<strong style="color:#d63638">✗</strong> ' . esc_html((string) ($r['error'] ?? '')); ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
        <?php
    }

    public static function profile_action(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی ندارید.', 403);
        }
        check_admin_referer('pam_bale_profile');
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : 'save';
        if ($do === 'read') {
            Pam_Bot_Profile::read_current(new Pam_Bale_Api());
            self::back('پروفایل فعلی از بله خوانده شد.', 'pam-bale-profile');
        }
        $name     = isset($_POST['pam_bale_profile_name']) ? trim(sanitize_text_field(wp_unslash($_POST['pam_bale_profile_name']))) : '';
        $short    = isset($_POST['pam_bale_profile_short']) ? trim(sanitize_text_field(wp_unslash($_POST['pam_bale_profile_short']))) : '';
        $desc     = isset($_POST['pam_bale_profile_desc']) ? trim(sanitize_textarea_field(wp_unslash($_POST['pam_bale_profile_desc']))) : '';
        $commands = isset($_POST['pam_bale_profile_commands']) ? trim(sanitize_textarea_field(wp_unslash($_POST['pam_bale_profile_commands']))) : '';
        $caption  = isset($_POST['pam_bale_welcome_caption']) ? trim(sanitize_textarea_field(wp_unslash($_POST['pam_bale_welcome_caption']))) : '';
        $errors   = Pam_Bot_Profile::validate($name, $short, $desc, $commands, $caption);
        if ($errors) {
            self::back(implode(' ', $errors), 'pam-bale-profile');
        }
        update_option('pam_bale_profile_name', $name, false);
        update_option('pam_bale_profile_short', $short, false);
        update_option('pam_bale_profile_desc', $desc, false);
        update_option('pam_bale_profile_commands', $commands !== '' ? Pam_Bot_Profile::commands_text(Pam_Bot_Profile::parse_commands($commands)) : '', false);
        update_option('pam_bale_welcome_caption', $caption, false);
        update_option('pam_bale_profile_photo_id', isset($_POST['pam_bale_profile_photo_id']) ? absint($_POST['pam_bale_profile_photo_id']) : 0, false);
        $welcome_photo = isset($_POST['pam_bale_welcome_photo_id']) ? absint($_POST['pam_bale_welcome_photo_id']) : 0;
        if ($welcome_photo !== (int) get_option('pam_bale_welcome_photo_id', 0)) {
            delete_option(Pam_Bot_Profile::OPTION_PHOTO_CACHE);
        }
        update_option('pam_bale_welcome_photo_id', $welcome_photo, false);
        if ($do !== 'sync') {
            self::back('متن‌های پروفایل بازو ذخیره شد.', 'pam-bale-profile');
        }
        $results = Pam_Bot_Profile::sync(new Pam_Bale_Api());
        $ok      = count(array_filter($results, static fn ($r) => !empty($r['ok'])));
        self::back('همگام‌سازی پروفایل بازو: ' . $ok . ' از ' . count($results) . ' موفق.', 'pam-bale-profile');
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
            if ($me && !empty($me['username'])) {
                update_option('pam_bale_bot_username', preg_replace('/[^A-Za-z0-9_]/', '', (string) $me['username']), false);
            }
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

    public static function save_wallet(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی ندارید.', 403);
        }
        check_admin_referer('pam_wallet_save');
        $token = isset($_POST['pam_wallet_provider_token']) ? trim((string) wp_unslash($_POST['pam_wallet_provider_token'])) : '';
        if ($token !== '') {
            if (!Pam_Wallet::valid_token_format($token)) {
                self::back('قالب توکن کیف پول درست نیست (بدون فاصله، ۸ تا ۲۵۶ نویسه).');
            }
            update_option('pam_wallet_provider_token', $token, false);
        } elseif (!empty($_POST['pam_wallet_clear_token'])) {
            delete_option('pam_wallet_provider_token');
        }
        $user = isset($_POST['pam_bale_bot_username']) ? preg_replace('/[^A-Za-z0-9_]/', '', ltrim(sanitize_text_field(wp_unslash($_POST['pam_bale_bot_username'])), '@')) : '';
        if ($user !== '') {
            update_option('pam_bale_bot_username', $user, false);
        }
        $test    = empty($_POST['pam_wallet_test_mode']) ? 0 : 1;
        $enabled = empty($_POST['pam_wallet_enabled']) ? 0 : 1;
        update_option('pam_wallet_test_mode', $test, false);
        if ($enabled && !$test && Pam_Wallet::stored_token() === '') {
            update_option('pam_wallet_enabled', 0, false);
            self::back('برای حالت واقعی ابتدا توکن کیف پول را وارد کنید؛ کیف پول خاموش ماند.');
        }
        update_option('pam_wallet_enabled', $enabled, false);
        self::back('تنظیمات کیف پول ذخیره شد.');
    }

    private static function back(string $notice, string $anchor = ''): void
    {
        wp_safe_redirect(add_query_arg('pam_notice', rawurlencode($notice), admin_url('options-general.php?page=pam-bale')) . ($anchor !== '' ? '#' . $anchor : ''));
        exit;
    }
}
