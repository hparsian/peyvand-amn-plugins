<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * صفحهٔ آمادگی و سلامت سیستم — یک نگاه به همهٔ پیش‌نیازهای اجرای خودکار.
 *
 * هر بررسی یکی از چهار وضعیت را می‌گیرد: ok، info، warn، fail؛ و برای هر مورد
 * راه‌حل کوتاه فارسی نمایش داده می‌شود تا ایراد بی‌صدا نماند.
 */
class GSO_Doctor {

	const CACHE = 'gso_doctor_summary';

	/**
	 * خلاصهٔ بررسی‌ها با کش کوتاه.
	 *
	 * @param bool $fresh نادیده‌گرفتن کش.
	 * @return array
	 */
	public static function summary( bool $fresh = false ): array {
		if ( ! $fresh ) {
			$cached = get_transient( self::CACHE );
			if ( is_array( $cached ) && ! empty( $cached['checks'] ) ) {
				return $cached;
			}
		}

		$checks = self::checks();
		$counts = array(
			'ok'   => 0,
			'info' => 0,
			'warn' => 0,
			'fail' => 0,
		);
		foreach ( $checks as $check ) {
			$status = (string) ( $check['status'] ?? 'info' );
			if ( isset( $counts[ $status ] ) ) {
				++$counts[ $status ];
			}
		}

		$summary = array(
			'state'  => $counts['fail'] > 0 ? 'fail' : ( $counts['warn'] > 0 ? 'warn' : 'ok' ),
			'counts' => $counts,
			'checks' => $checks,
			'time'   => time(),
		);

		set_transient( self::CACHE, $summary, 5 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * پاک‌کردن کش بررسی‌ها.
	 */
	public static function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * زمان‌بندی مجدد همهٔ کران‌ها و بررسی تازه.
	 *
	 * @return array
	 */
	public static function repair(): array {
		GSO_Install::schedule_events();
		self::forget();
		return self::summary( true );
	}

	/**
	 * ساخت یک مورد بررسی.
	 *
	 * @param string $id     شناسه.
	 * @param string $label  نام.
	 * @param string $status ok|info|warn|fail.
	 * @param string $value  مقدار نمایشی.
	 * @param string $hint   راه‌حل.
	 * @param string $link   پیوند اختیاری.
	 * @return array
	 */
	private static function item( string $id, string $label, string $status, string $value, string $hint = '', string $link = '' ): array {
		return array(
			'id'     => $id,
			'label'  => $label,
			'status' => in_array( $status, array( 'ok', 'info', 'warn', 'fail' ), true ) ? $status : 'info',
			'value'  => $value,
			'hint'   => $hint,
			'link'   => $link,
		);
	}

	/**
	 * همهٔ بررسی‌ها.
	 *
	 * @return array
	 */
	public static function checks(): array {
		$checks = array();
		$health = GSO_Health::status();

		// ۱) نسخهٔ PHP.
		$php_ok = version_compare( PHP_VERSION, '8.1', '>=' );
		$checks[] = self::item(
			'php',
			'نسخهٔ PHP',
			$php_ok ? ( version_compare( PHP_VERSION, '8.3', '>=' ) ? 'ok' : 'info' ) : 'fail',
			PHP_VERSION,
			$php_ok ? 'حداقل موردنیاز ۸.۱ است.' : 'افزونه به PHP 8.1 یا بالاتر نیاز دارد؛ از هاست بخواهید نسخه را ارتقا دهد.'
		);

		// ۲) نسخهٔ وردپرس.
		$wp_version = (string) get_bloginfo( 'version' );
		$wp_ok      = version_compare( $wp_version, '6.6', '>=' );
		$checks[]   = self::item(
			'wp',
			'نسخهٔ وردپرس',
			$wp_ok ? 'ok' : 'fail',
			$wp_version,
			$wp_ok ? '' : 'وردپرس ۶.۶ یا بالاتر لازم است.'
		);

		// ۳) OpenSSL برای رمزنگاری اعتبارنامه و امضای JWT گوگل.
		$openssl = extension_loaded( 'openssl' ) && function_exists( 'openssl_sign' ) && function_exists( 'openssl_encrypt' );
		$checks[] = self::item(
			'openssl',
			'افزونهٔ OpenSSL',
			$openssl ? 'ok' : 'fail',
			$openssl ? 'فعال' : 'غیرفعال',
			$openssl ? '' : 'بدون OpenSSL، کلید API و اعتبارنامهٔ گوگل امن ذخیره نمی‌شوند و ارسال به گوگل ممکن نیست.'
		);

		// ۴) HTTPS.
		$https    = is_ssl() || 0 === strpos( strtolower( (string) home_url() ), 'https://' );
		$checks[] = self::item(
			'https',
			'اتصال امن (HTTPS)',
			$https ? 'ok' : 'warn',
			$https ? 'فعال' : 'غیرفعال',
			$https ? '' : 'برای امنیت کلیدها و اعتبارنامه‌ها، HTTPS را فعال کنید.'
		);

		// ۵) وضعیت WP-Cron.
		$checks[] = self::item(
			'cron_disabled',
			'WP-Cron',
			GSO_Health::cron_blocked() ? 'warn' : 'ok',
			GSO_Health::cron_blocked() ? 'DISABLE_WP_CRON فعال است' : 'فعال',
			GSO_Health::cron_blocked()
				? 'کران فقط با بازدید صفحه یا کران واقعی سرور اجرا می‌شود؛ یک cron سروری برای wp-cron.php هر ۵ دقیقه تنظیم کنید.'
				: ''
		);

		// ۶) سلامت کران‌ها.
		$cron_fail  = 'fail' === $health['state'];
		$cron_warn  = 'warn' === $health['state'];
		$cron_hint  = $cron_fail || $cron_warn
			? 'کران‌های ازدست‌رفته هر ۱۰ دقیقه خودکار ثبت می‌شوند؛ برای ترمیم فوری «ترمیم زمان‌بندی» را بزنید. اگر تکرار شد، کران سرور یا DISABLE_WP_CRON را بررسی کنید.'
			: '';
		$checks[] = self::item(
			'cron_health',
			'اجرای زمان‌بندی‌شده',
			$cron_fail ? 'fail' : ( $cron_warn ? 'warn' : 'ok' ),
			$cron_fail || $cron_warn ? implode( '؛ ', $health['problems'] ) : 'همهٔ کران‌های لازم زنده‌اند',
			$cron_hint
		);

		// ۷) جدول‌ها و ستون‌های دیتابیس.
		$db             = self::db_status();
		$checks[]       = self::item(
			'db',
			'جدول‌های دیتابیس',
			$db['ok'] ? 'ok' : 'fail',
			$db['value'],
			$db['ok'] ? '' : 'افزونه را یک‌بار غیرفعال و فعال کنید تا جدول‌ها با dbDelta ساخته شوند.'
		);

		// ۸) کلید Gemini.
		$has_key  = '' !== GSO_Settings::api_key();
		$problem  = GSO_Settings::api_key_problem();
		$broken   = '' !== $problem && 'empty' !== $problem;
		$checks[] = self::item(
			'api_key',
			'کلید Gemini API',
			$broken ? 'fail' : ( $has_key ? 'ok' : 'warn' ),
			$broken ? 'ذخیره شده اما قابل استفاده نیست' : ( $has_key ? 'ذخیره شده (' . GSO_Settings::masked_key() . ')' : 'تنظیم نشده' ),
			$broken
				? 'کلید ذخیره‌شده رمزگشایی نمی‌شود یا شکل معتبری ندارد؛ در تنظیمات پاک و دوباره وارد کنید. تا آن زمان اقلام هوش مصنوعی در صف نگه داشته می‌شوند.'
				: ( $has_key ? '' : 'بدون کلید، بررسی‌های ساختاری کار می‌کنند اما تولید متا/محتوا/Alt انجام نمی‌شود.' ),
			GSO_Admin::page_url( 'gso-settings' )
		);

		// ۹) سطح خودکارسازی و حالت سایه.
		$shadow   = (bool) GSO_Settings::get( 'shadow_mode', false );
		$level    = (string) GSO_Settings::get( 'automation_level', 'review_required' );
		$checks[] = self::item(
			'automation',
			'سطح خودکارسازی',
			$shadow ? 'info' : ( 'full_auto' === $level ? 'ok' : 'info' ),
			( $shadow ? 'حالت سایه فعال — هیچ تغییری اعمال نمی‌شود؛ ' : '' ) . 'سطح: ' . $level,
			$shadow ? 'برای اجرای واقعی، حالت سایه را در تنظیمات خاموش کنید.' : ''
		);

		// ۱۰) وضعیت کمپین.
		$campaign_state = GSO_Campaign::state();
		$campaign_on    = (bool) GSO_Settings::get( 'campaign_enabled', false );
		$campaign_run   = ! empty( $campaign_state['enabled'] );
		$campaign_label = $campaign_run
			? sprintf( 'روز %d از %d — %s', max( 1, (int) $campaign_state['day'] ), max( 1, (int) $campaign_state['days'] ), (string) $campaign_state['status'] )
			: 'شروع نشده';
		$campaign_check = 'info';
		$campaign_hint  = '';
		if ( $campaign_on && ! $campaign_run ) {
			$campaign_check = 'warn';
			$campaign_hint  = 'کمپین در تنظیمات فعال است اما هنوز شروع نشده؛ از صفحهٔ کمپین آن را آغاز کنید.';
		} elseif ( $campaign_run && 'running' === (string) $campaign_state['status'] && ! in_array( 'gso_campaign_tick', GSO_Health::expected(), true ) ) {
			$campaign_check = 'warn';
			$campaign_hint  = 'کمپین در حال اجراست اما کران آن در وضعیت موردانتظار نیست.';
		} elseif ( $campaign_run ) {
			$campaign_check = 'ok';
		}
		$checks[] = self::item(
			'campaign',
			'کمپین خودکار',
			$campaign_check,
			$campaign_label,
			$campaign_hint,
			GSO_Admin::page_url( 'gso-campaign' )
		);

		// ۱۱) معتبر بودن اعتبارنامهٔ گوگل.
		$google_on  = (bool) GSO_Settings::get( 'google_index_enabled', false );
		$google_ok  = GSO_Indexer::has_credentials();
		$google_row = array(
			'status' => 'info',
			'value'  => 'خاموش',
			'hint'   => 'برای معرفی دوبارهٔ بخش‌های اصلاح‌شده، این گزینه را در تنظیمات روشن کنید.',
		);
		if ( $google_on ) {
			$google_row = $google_ok
				? array(
					'status' => 'ok',
					'value'  => 'فعال — ' . GSO_Indexer::client_email(),
					'hint'   => '',
				)
				: array(
					'status' => 'fail',
					'value'  => 'فعال اما اعتبارنامه ندارد',
					'hint'   => 'فایل JSON سرویس‌اکانت را در تنظیمات وارد کنید؛ آدرس‌ها تا آن زمان در صف می‌مانند.',
				);
		}
		$checks[] = self::item( 'google_credentials', 'اعتبارنامهٔ Google Indexing', $google_row['status'], $google_row['value'], $google_row['hint'], GSO_Admin::page_url( 'gso-settings' ) );

		// ۱۲) محدودیت رسمی Indexing API — جلوگیری از انتظار نادرست.
		$checks[] = self::item(
			'google_scope',
			'دامنهٔ Google Indexing API',
			$google_on ? 'warn' : 'info',
			'فقط JobPosting و BroadcastEvent (VideoObject)',
			'مستندات گوگل ارسال آدرس‌های معمولی را پشتیبانی نمی‌کند؛ برای صفحات عادی، نقشهٔ سایت و لینک داخلی مؤثرتر است و این افزونه آدرس را با احتیاط و سهمیهٔ محدود ارسال می‌کند.',
			'https://developers.google.com/search/apis/indexing-api/v3/quickstart'
		);

		// ۱۳) صف معرفی.
		$index        = GSO_Indexer::counts();
		$index_pend   = (int) $index['pending'];
		$checks[]     = self::item(
			'index_queue',
			'صف معرفی به گوگل',
			$index_pend > 500 ? 'warn' : 'info',
			sprintf( '%d در انتظار، %d ارسال‌شده، %d ناموفق — امروز %d/%d', $index_pend, (int) $index['sent'], (int) $index['failed'], GSO_Indexer::sent_today(), GSO_Indexer::daily_limit() ),
			$index_pend > 500 ? 'صف بزرگ است؛ سهمیهٔ روزانه یا روشن‌بودن ارسال را بررسی کنید.' : ''
		);

		// ۱۴) حافظهٔ PHP.
		$memory_raw = defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : ini_get( 'memory_limit' );
		$memory     = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) $memory_raw ) : 0;
		$low_memory = $memory > 0 && $memory < 128 * 1024 * 1024;
		$checks[]   = self::item(
			'memory',
			'حافظهٔ PHP',
			$low_memory ? 'warn' : 'ok',
			(string) $memory_raw,
			$low_memory ? 'برای اسکن و بازنویسی محتوای بزرگ، حداقل ۱۲۸ مگابایت توصیه می‌شود.' : ''
		);

		// ۱۴) اتصال Search Console.
		$gsc_sum   = GSO_Gsc::summary();
		$gsc_state = 'info';
		$gsc_value = 'خاموش';
		$gsc_hint  = 'برای اولویت‌بندی اصلاح‌ها بر پایهٔ ترافیک واقعی و خواندن وضعیت ایندکس، اتصال را در تنظیمات روشن کنید.';
		if ( $gsc_sum['enabled'] ) {
			if ( ! GSO_Gsc::has_credentials() ) {
				$gsc_state = 'fail';
				$gsc_value = 'روشن اما اعتبارنامه ندارد';
				$gsc_hint  = 'همان فایل JSON سرویس‌اکانت بخش Indexing استفاده می‌شود؛ آن را در تنظیمات وارد کنید.';
			} elseif ( '' === (string) GSO_Settings::get( 'gsc_property', '' ) ) {
				$gsc_state = 'warn';
				$gsc_value = 'ملک ثبت نشده؛ از آدرس سایت استفاده می‌شود';
				$gsc_hint  = 'اگر ملک Search Console با دامنه یا sc-domain ثبت شده است، آن را دقیق در تنظیمات وارد کنید.';
			} else {
				$gsc_state = 'ok';
				$gsc_value = 'روشن — ' . $gsc_sum['property'];
				$gsc_hint  = '';
			}
		}
		$checks[] = self::item( 'gsc_connection', 'اتصال Google Search Console', $gsc_state, $gsc_value, $gsc_hint, GSO_Admin::page_url( 'gso-settings' ) );

		// ۱۵) دادهٔ عملکرد واقعی.
		$gsc_data_state = 'info';
		$gsc_data_value = 'هنوز داده‌ای دریافت نشده';
		$gsc_data_hint  = 'دادهٔ نهایی گوگل با چند روز تأخیر می‌رسد؛ پس از تنظیم اتصال، «به‌وزرسانی داده» را بزنید.';
		if ( '' !== (string) $gsc_sum['error'] ) {
			$gsc_data_state = 'warn';
			$gsc_data_value = 'خطا: ' . (string) $gsc_sum['error'];
			$gsc_data_hint  = 'دسترسی سرویس‌اکانت به ملک و روشن‌بودن Search Console API در Google Cloud را بررسی کنید.';
		} elseif ( (int) $gsc_sum['fetched'] > 0 ) {
			$gsc_data_state = 'ok';
			$gsc_data_value = sprintf(
				'%d صفحه — %s کلیک، %s نمایش (بازهٔ %s تا %s)',
				(int) $gsc_sum['pages'],
				number_format_i18n( (int) $gsc_sum['totals']['clicks'] ),
				number_format_i18n( (int) $gsc_sum['totals']['impressions'] ),
				$gsc_sum['start'],
				$gsc_sum['end']
			);
			$gsc_data_hint = 'آخرین دریافت: ' . human_time_diff( (int) $gsc_sum['fetched'], time() ) . ' پیش. بازرسی ایندکس: ' . (int) $gsc_sum['index']['total'] . ' صفحه.';
		}
		$checks[] = self::item( 'gsc_data', 'دادهٔ عملکرد Search Console', $gsc_data_state, $gsc_data_value, $gsc_data_hint );

		// ۱۶) وضعیت واقعی ایندکس.
		$gsc_index  = $gsc_sum['index'];
		$gsc_counts = (array) $gsc_index['counts'];
		$index_item = self::item(
			'gsc_index',
			'وضعیت ایندکس صفحات (URL Inspection)',
			(int) $gsc_counts['FAIL'] > 0 ? 'warn' : ( (int) $gsc_index['total'] > 0 ? 'ok' : 'info' ),
			(int) $gsc_index['total'] > 0
				? sprintf(
					'بازرسی‌شده %d — ایندکس‌شده %d، جزئی %d، ناموفق %d، نامشخص %d',
					(int) $gsc_index['total'],
					(int) $gsc_counts['PASS'],
					(int) $gsc_counts['PARTIAL'],
					(int) $gsc_counts['FAIL'],
					(int) $gsc_counts['NEUTRAL'] + (int) $gsc_counts['VERDICT_UNSPECIFIED']
				)
				: 'هنوز بازرسی ایندکسی انجام نشده',
			(int) $gsc_counts['FAIL'] > 0
				? 'صفحات FAIL توسط گوگل ایندکس نشده‌اند؛ نقشهٔ سایت، لینک داخلی و رفع خطای خزش را بررسی کنید.'
				: ( (int) $gsc_index['total'] > 0 ? 'وضعیت واقعی ایندکس از Search Console خوانده شده است.' : 'با روشن‌کردن بازرسی روزانه، وضعیت واقعی هر صفحه خوانده می‌شود.' )
		);
		$checks[] = $index_item;

		// ۱۷) امتیاز سلامت محتوا.
		$stats    = GSO_Issues::stats();
		$checks[] = self::item(
			'health_score',
			'امتیاز سلامت سایت',
			'info',
			sprintf( '%d از ۱۰۰ — %d ایراد باز', GSO_Issues::health_score( $stats ), (int) $stats['total'] ),
			''
		);

		return $checks;
	}

	/**
	 * بررسی وجود جدول‌ها و ستون‌های حیاتی.
	 *
	 * @return array
	 */
	private static function db_status(): array {
		global $wpdb;

		$missing = array();
		foreach ( array( 'issues', 'queue', 'snapshots', 'logs', 'index' ) as $name ) {
			$table = GSO_Install::table( $name );
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $found !== $table ) {
				$missing[] = $name;
			}
		}

		$columns_missing = array();
		if ( empty( $missing ) ) {
			$columns = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', GSO_Install::table( 'issues' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( array( 'verify_state', 'verify_attempts', 'verify_required', 'verify_due_at', 'fix_attempts', 'submitted_at' ) as $column ) {
				if ( ! in_array( $column, $columns, true ) ) {
					$columns_missing[] = $column;
				}
			}
		}

		if ( ! empty( $missing ) ) {
			return array(
				'ok'    => false,
				'value' => 'جدول‌های ناموجود: ' . implode( '، ', $missing ),
			);
		}
		if ( ! empty( $columns_missing ) ) {
			return array(
				'ok'    => false,
				'value' => 'ستون‌های ناموجود در جدول ایرادها: ' . implode( '، ', $columns_missing ),
			);
		}

		return array(
			'ok'    => true,
			'value' => 'همهٔ جدول‌ها و ستون‌ها موجودند (DB ' . (string) get_option( GSO_Install::DB_OPTION, '?' ) . ')',
		);
	}
}
