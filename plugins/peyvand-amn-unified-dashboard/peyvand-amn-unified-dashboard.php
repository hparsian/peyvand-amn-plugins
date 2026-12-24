<?php
/**
 * Plugin Name: Peyvand Amn Unified Therapist Dashboard
 * Plugin URI: https://peyvandamn.ir
 * Description: داشبورد یکپارچه درمانگر برای اکوسیستم پیوند امن. خواندن و نوشتن فقط از APIهای تأییدشده‌ی افزونه‌های موجود انجام می‌شود و هیچ جدول اختصاصی افزونه‌های دیگر مستقیماً پرس‌وجو نمی‌شود.
 * Version: 2.12.6
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Hadi Parsaeian
 * Author URI: mailto:h.parsian1986@gmail.com
 * Text Domain: peyvand-amn-dashboard
 * Domain Path: /languages
 * License: GPLv2 or later
 */

defined( 'ABSPATH' ) || exit;

define( 'PAS_DASHBOARD_VERSION', '2.12.6' );

/**
 * تاریخ میلادی محلی سایت، مصون از فیلتر Persian Calendar (داشبورد).
 * از pa_core_gdate() هسته استفاده می‌کند؛ اگر هسته قدیمی یا غیرفعال باشد،
 * همان محاسبه را محلی انجام می‌دهد. فقط برای مصرف ماشینی (DB، API، کلید)؛
 * برای نمایش به انسان wp_date() بماند تا نمایش شمسی حفظ شود.
 */
if ( ! function_exists( 'pas_dashboard_gdate' ) ) {
	function pas_dashboard_gdate( string $format, ?int $timestamp = null ): string {
		if ( function_exists( 'pa_core_gdate' ) ) {
			return pa_core_gdate( $format, $timestamp );
		}
		$ts = null === $timestamp ? time() : $timestamp;
		return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() )->format( $format );
	}
}
define( 'PAS_DASHBOARD_FILE', __FILE__ );
define( 'PAS_DASHBOARD_DIR', plugin_dir_path( __FILE__ ) );
define( 'PAS_DASHBOARD_URL', plugin_dir_url( __FILE__ ) );

/** صفحه‌ی داشبورد (slug) */
define( 'PAS_DASHBOARD_SLUG', 'pas-unified-dashboard' );
/** کپابیلیتی اختصاصی ورود به داشبورد (به administrator داده می‌شود) */
define( 'PAS_DASHBOARD_CAP', 'pas_dashboard_access' );
/** کپابیلیتی مدیریت نوبت‌ها (ثبت/ویرایش/وضعیت/حذف/یادآور) */
define( 'PAS_DASHBOARD_CAP_APPOINTMENTS', 'pas_dashboard_manage_appointments' );
/** کپابیلیتی دعوت/نتیجه/گزارش آزمون */
define( 'PAS_DASHBOARD_CAP_ASSESSMENTS', 'pas_dashboard_manage_assessments' );
/** کپابیلیتی پاسخ به پیام مراجعان */
define( 'PAS_DASHBOARD_CAP_MESSAGES', 'pas_dashboard_send_messages' );
/** کپابیلیتی پیگیری لید و مدیریت نظرسنجی */
define( 'PAS_DASHBOARD_CAP_FOLLOWUP', 'pas_dashboard_manage_followup' );
/** کپابیلیتی مدیریت یکپارچگی‌ها: تست ایمیل و تلاش دوبارهٔ صف SMTP */
define( 'PAS_DASHBOARD_CAP_ECOSYSTEM', 'pas_dashboard_manage_ecosystem' );
/**
 * کپابیلیتی نقش «پذیرش» (پیشخوان): دامنهٔ تماس نوبت/پیام در سطح کلینیک،
 * بدون هیچ دسترسی بالینی. این کپابیلیتی فقط دامنهٔ نوبت و پیام را باز می‌کند
 * و پرونده، یادداشت و گزارش را هرگز باز نمی‌کند.
 */
define( 'PAS_DASHBOARD_CAP_FRONTDESK', 'pas_dashboard_frontdesk' );
/** نام آپشن تنظیمات داشبورد */
define( 'PAS_DASHBOARD_OPTION', 'pas_dashboard_settings' );
/** نسخه‌ی شمای جداول اختصاصی داشبورد */
define( 'PAS_DASHBOARD_DB_VERSION', '1.0.0' );
/** حداکثر ردیف در هر صفحه‌ی لیست */
define( 'PAS_DASHBOARD_MAX_PER_PAGE', 100 );

require_once PAS_DASHBOARD_DIR . 'includes/class-dashboard-loader.php';

register_activation_hook( __FILE__, array( 'PAS_Dashboard_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PAS_Dashboard_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'PAS_Dashboard_Plugin', 'instance' ), 20 );
