<?php
/**
 * قالب حداقلی برای صفحه‌ی پنل مراجعان و صفحاتی که شورت‌کد نظرسنجی مستقل
 * دارند — بدون هدر/فوتر قالب فعال سایت. فقط wp_head()/wp_footer() نگه
 * داشته شده تا استایل/اسکریپت‌های enqueue‌شده (این افزونه و افزونه‌های
 * دیگر) و هوک‌های وابسته به آن‌ها همچنان درست کار کنند.
 *
 * انتخاب می‌شود از طریق فیلتر template_include در
 * Plugin::maybe_use_blank_template().
 */

if (!defined('ABSPATH')) {
    exit;
}

?><!DOCTYPE html>
<html <?php language_attributes(); ?> style="color-scheme: light;">
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php
/* این قالب فقط برای پنل/نظرسنجی مستقل استفاده می‌شود، پس بر خلاف
   Plugin::print_color_scheme_meta() (که مشروط است تا روی کل سایت
   تحمیل نشود) اینجا همیشه و بدون شرط چاپ می‌شود — دفاع اول در برابر
   دارک‌مود اجباری، پیش از این‌که حتی panel.css لود شود. */
?>
<?php $zdp_is_guide = class_exists('\ZoojDarman\ClientPortal\Plugin') && \ZoojDarman\ClientPortal\Plugin::is_guide_page(); ?>
<meta name="color-scheme" content="light">
<style>html,body{background:<?php echo $zdp_is_guide ? '#F7F1E8' : '#ffffff'; ?>;color-scheme:light;margin:0;}</style>
<title><?php echo esc_html(wp_get_document_title()); ?></title>
<?php wp_head(); ?>
<?php if ($zdp_is_guide) : ?>
<link rel="stylesheet" href="<?php echo esc_url(ZDP_PLUGIN_URL . 'assets/css/guide.css?ver=' . ZDP_VERSION); ?>">
<?php endif; ?>
</head>
<body <?php body_class($zdp_is_guide ? 'zdp-panel-blank zdp-guide-standalone' : 'zdp-panel-blank'); ?> style="background:<?php echo $zdp_is_guide ? '#F7F1E8' : '#ffffff'; ?>;">
<?php
ob_start();
while (have_posts()) :
    the_post();
    the_content();
endwhile;
$zdp_blank_content = (string) ob_get_clean();
if (class_exists('\ZoojDarman\ClientPortal\Plugin')) {
    $zdp_blank_content = \ZoojDarman\ClientPortal\Plugin::strip_guide_html($zdp_blank_content);
}
echo $zdp_blank_content;
?>
<?php wp_footer(); ?>
</body>
</html>
