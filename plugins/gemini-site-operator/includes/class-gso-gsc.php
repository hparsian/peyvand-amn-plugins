<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * اتصال خواندنی به Google Search Console با همان Service Account افزونه.
 *
 * - عملکرد واقعی هر صفحه (کلیک، نمایش، CTR، رتبه) از Search Analytics API.
 * - وضعیت واقعی ایندکس هر آدرس از URL Inspection API.
 * - اولویت‌بندی اصلاح‌ها بر پایهٔ ترافیک واقعی، برای کمپین خودکار.
 *
 * هیچ نوشتنی روی Search Console انجام نمی‌شود؛ فقط دامنهٔ webmasters.readonly.
 */
class GSO_Gsc {

	const SCOPE        = 'https://www.googleapis.com/auth/webmasters.readonly';
	const TOKEN        = 'gso_gsc_token';
	const METRICS      = 'gso_gsc_metrics';
	const INDEX        = 'gso_gsc_index';
	const HOOK         = 'gso_gsc_tick';
	const API          = 'https://searchconsole.googleapis.com';
	const METRICS_TTL  = 6 * HOUR_IN_SECONDS;
	const INSPECT_TTL  = DAY_IN_SECONDS;
	const MAX_ROWS     = 2000;
	const MAX_INSPECTED = 400;

	/**
	 * کش درون‌درخواستی عملکرد تا در یک اجرای کمپین چندبار از آپشن خوانده نشود.
	 *
	 * @var array|null
	 */
	private static $memo = null;

	/**
	 * ثبت کران تازه‌سازی روزانهٔ داده.
	 */
	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
	}

	/**
	 * آیا اتصال از تنظیمات روشن است و پیش‌نیازهایش را دارد؟
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) GSO_Settings::get( 'gsc_enabled', false ) && self::has_credentials() && '' !== self::property();
	}

	/**
	 * آیا اعتبارنامهٔ سرویس‌اکانت موجود است؟ (مشترک با Indexing)
	 *
	 * @return bool
	 */
	public static function has_credentials(): bool {
		return GSO_Indexer::has_credentials();
	}

	/**
	 * ملک Search Console؛ اگر خالی باشد، دامنهٔ خود سایت.
	 *
	 * @return string
	 */
	public static function property(): string {
		$property = trim( (string) GSO_Settings::get( 'gsc_property', '' ) );
		if ( '' === $property ) {
			$property = home_url( '/' );
		}
		return $property;
	}

	/**
	 * بازهٔ گزارش (روز).
	 *
	 * @return int
	 */
	public static function days(): int {
		return max( 7, min( 90, (int) GSO_Settings::get( 'gsc_days', 28 ) ) );
	}

	/**
	 * آیا ترافیک واقعی در اولویت‌بندی اصلاح‌ها اثر بگذارد؟
	 *
	 * @return bool
	 */
	public static function priority_enabled(): bool {
		if ( ! self::enabled() || ! (bool) GSO_Settings::get( 'gsc_priority', true ) ) {
			return false;
		}
		$metrics = self::metrics();
		return ! empty( $metrics['rows'] );
	}

	/**
	 * نرمال‌سازی آدرس برای تطبیق بین permalink و گزارش گوگل.
	 *
	 * @param string $url آدرس.
	 * @return string
	 */
	public static function normalize( string $url ): string {
		$url = strtolower( trim( $url ) );
		$url = (string) preg_replace( '#^https?://#', '', $url );
		$url = (string) preg_replace( '#^www\.#', '', $url );
		$url = (string) preg_replace( '#[?#].*$#', '', $url );
		return rtrim( $url, '/' );
	}

	/**
	 * درخواست به Search Console با توکن Service Account.
	 *
	 * @param string $method متد.
	 * @param string $path   مسیر.
	 * @param array  $body   بدنه.
	 * @return array|WP_Error
	 */
	private static function request( string $method, string $path, array $body = array() ) {
		$token = GSO_Indexer::service_token( self::SCOPE, self::TOKEN );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$args = array(
			'method'  => $method,
			'timeout' => 25,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json; charset=utf-8',
			),
		);
		if ( 'GET' !== $method ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'gso_gsc_http', 'تماس با Search Console ناموفق بود: ' . $response->get_error_message(), array( 'retryable' => true ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		$data = is_array( $data ) ? $data : array();

		if ( $code >= 200 && $code < 300 ) {
			return $data;
		}

		if ( 401 === $code ) {
			delete_transient( self::TOKEN );
		}

		$message = (string) ( $data['error']['message'] ?? wp_strip_all_tags( $raw ) );
		$hint    = '';
		if ( 403 === $code || 401 === $code ) {
			$hint = ' ایمیل سرویس‌اکانت (' . GSO_Indexer::client_email() . ') را در Search Console به‌عنوان کاربر Full یا Restricted اضافه کنید و فعال‌بودن Search Console API را در Google Cloud بررسی کنید.';
		}

		return new WP_Error(
			'gso_gsc_api',
			sprintf( 'Search Console خطای %d داد%s%s', $code, '' !== $message ? ': ' . $message : '', $hint ),
			array(
				'retryable' => in_array( $code, array( 429, 500, 502, 503, 504 ), true ),
				'http'      => $code,
			)
		);
	}

	/**
	 * فهرست ملک‌های در دسترس سرویس‌اکانت.
	 *
	 * @return array|WP_Error
	 */
	public static function sites() {
		$data = self::request( 'GET', '/webmasters/v3/sites' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$sites = array();
		foreach ( (array) ( $data['siteEntry'] ?? array() ) as $entry ) {
			if ( empty( $entry['siteUrl'] ) ) {
				continue;
			}
			$sites[] = array(
				'url'        => (string) $entry['siteUrl'],
				'permission' => (string) ( $entry['permissionLevel'] ?? '' ),
			);
		}

		return $sites;
	}

	/**
	 * تست اتصال و برگرداندن ملک‌ها.
	 *
	 * @return array|WP_Error
	 */
	public static function test() {
		$sites = self::sites();
		if ( is_wp_error( $sites ) ) {
			return $sites;
		}

		return array(
			'email' => GSO_Indexer::client_email(),
			'sites' => $sites,
		);
	}

	/**
	 * انتخاب خودکار ملک متناسب با دامنهٔ سایت.
	 *
	 * @param array $sites فهرست ملک‌ها.
	 * @return string
	 */
	public static function detect_property( array $sites ): string {
		$home  = self::normalize( home_url( '/' ) );
		$best  = '';
		foreach ( $sites as $site ) {
			$url = (string) ( $site['url'] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$candidate = 0 === strpos( $url, 'sc-domain:' ) ? self::normalize( 'https://' . substr( $url, 10 ) . '/' ) : self::normalize( $url );
			if ( $candidate === $home ) {
				return $url;
			}
			if ( '' === $best && ( 0 === strpos( $home, $candidate ) || 0 === strpos( $candidate, $home ) ) ) {
				$best = $url;
			}
		}
		return $best;
	}

	/**
	 * دادهٔ ذخیره‌شدهٔ عملکرد، بدون هیچ تماس شبکه‌ای (برای نمایش صفحات).
	 *
	 * @return array
	 */
	public static function cached_metrics(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$stored = get_option( self::METRICS, array() );
		$stored = is_array( $stored ) ? $stored : array();

		self::$memo = wp_parse_args(
			$stored,
			array(
				'fetched'  => 0,
				'property' => self::property(),
				'start'    => '',
				'end'      => '',
				'rows'     => array(),
				'totals'   => array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0 ),
				'error'    => '',
			)
		);

		return self::$memo;
	}

	/**
	 * عملکرد واقعی صفحات از Search Analytics (با کش شش‌ساعته).
	 *
	 * @param bool $force نادیده‌گرفتن کش.
	 * @return array
	 */
	public static function metrics( bool $force = false ): array {
		$stored = null !== self::$memo ? self::$memo : get_option( self::METRICS, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$empty  = array(
			'fetched'  => 0,
			'property' => self::property(),
			'start'    => '',
			'end'      => '',
			'rows'     => array(),
			'totals'   => array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0 ),
			'error'    => '',
		);

		if ( ! $force && ! empty( $stored['fetched'] ) && ( time() - (int) $stored['fetched'] ) < self::METRICS_TTL && ( $stored['property'] ?? '' ) === self::property() ) {
			return wp_parse_args( $stored, $empty );
		}

		if ( ! self::enabled() ) {
			return $empty;
		}

		$end   = gso_gdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS );
		$start = gso_gdate( 'Y-m-d', time() - ( self::days() + 2 ) * DAY_IN_SECONDS );
		$path  = '/webmasters/v3/sites/' . rawurlencode( self::property() ) . '/searchAnalytics/query';

		$result = self::request(
			'POST',
			$path,
			array(
				'startDate'  => $start,
				'endDate'    => $end,
				'dimensions' => array( 'page' ),
				'rowLimit'   => 25000,
				'dataState'  => 'final',
			)
		);

		if ( is_wp_error( $result ) ) {
			$failed            = $empty;
			$failed['error']   = $result->get_error_message();
			$failed['fetched'] = time();
			update_option( self::METRICS, $failed, false );
			self::$memo        = $failed;
			GSO_Logger::log( 'warning', 'gsc.metrics', 'دریافت عملکرد Search Console ناموفق بود: ' . $result->get_error_message() );
			return $failed;
		}

		$rows   = array();
		$totals = array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0, 'position' => 0 );
		foreach ( (array) ( $result['rows'] ?? array() ) as $row ) {
			$url = (string) ( $row['keys'][0] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$clicks      = (int) ( $row['clicks'] ?? 0 );
			$impressions = (int) ( $row['impressions'] ?? 0 );
			$totals['clicks']      += $clicks;
			$totals['impressions'] += $impressions;

			$rows[ self::normalize( $url ) ] = array(
				'url'         => $url,
				'clicks'      => $clicks,
				'impressions' => $impressions,
				'ctr'         => round( (float) ( $row['ctr'] ?? 0 ) * 100, 2 ),
				'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
				'score'       => round( $clicks + ( $impressions / 20 ), 2 ),
			);
		}

		if ( $totals['impressions'] > 0 ) {
			$totals['ctr'] = round( ( $totals['clicks'] / $totals['impressions'] ) * 100, 2 );
		}

		// فقط صفحات اثرگذار نگه داشته می‌شوند تا حجم آپشن کنترل‌شده بماند.
		uasort(
			$rows,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		$rows = array_slice( $rows, 0, self::MAX_ROWS, true );

		$data = array(
			'fetched'  => time(),
			'property' => self::property(),
			'start'    => $start,
			'end'      => $end,
			'rows'     => $rows,
			'totals'   => $totals,
			'error'    => '',
		);
		update_option( self::METRICS, $data, false );
		self::$memo = $data;

		GSO_Logger::log(
			'info',
			'gsc.metrics',
			sprintf( 'عملکرد Search Console به‌روز شد: %d صفحه، %d کلیک، %d نمایش.', count( $rows ), (int) $totals['clicks'], (int) $totals['impressions'] ),
			array( 'property' => self::property(), 'start' => $start, 'end' => $end )
		);

		return $data;
	}

	/**
	 * امتیاز ترافیک یک آدرس (۰ = بدون داده).
	 *
	 * @param string $url آدرس.
	 * @return float
	 */
	public static function score_url( string $url ): float {
		if ( ! self::priority_enabled() ) {
			return 0.0;
		}
		$metrics = self::metrics();
		$key     = self::normalize( $url );
		return isset( $metrics['rows'][ $key ] ) ? (float) $metrics['rows'][ $key ]['score'] : 0.0;
	}

	/**
	 * امتیاز ترافیک یک شیء سایت.
	 *
	 * @param string $type نوع شیء.
	 * @param int    $id   شناسه.
	 * @return float
	 */
	public static function score_object( string $type, int $id ): float {
		$url = GSO_Indexer::object_url( $type, $id );
		return '' !== $url ? self::score_url( $url ) : 0.0;
	}

	/**
	 * دادهٔ ترافیک یک آدرس برای نمایش.
	 *
	 * @param string $url آدرس.
	 * @return array
	 */
	public static function row_for_url( string $url ): array {
		$metrics = self::metrics();
		return (array) ( $metrics['rows'][ self::normalize( $url ) ] ?? array() );
	}

	/**
	 * پرترافیک‌ترین صفحات.
	 *
	 * @param int $limit تعداد.
	 * @return array
	 */
	public static function top_pages( int $limit = 5 ): array {
		$metrics = self::metrics();
		return array_slice( array_values( (array) $metrics['rows'] ), 0, max( 1, min( 50, $limit ) ) );
	}

	/**
	 * بازرسی وضعیت واقعی ایندکس یک آدرس (کش ۲۴ ساعته).
	 *
	 * @param string $url   آدرس.
	 * @param bool   $force نادیده‌گرفتن کش.
	 * @return array|WP_Error
	 */
	public static function inspect( string $url, bool $force = false ) {
		$url = esc_url_raw( trim( $url ) );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return new WP_Error( 'gso_gsc_bad_url', 'آدرس بازرسی معتبر نیست.' );
		}
		if ( ! self::enabled() ) {
			return new WP_Error( 'gso_gsc_disabled', 'اتصال Search Console روشن نیست.' );
		}

		$cache_key = 'gso_gsc_inspect_' . md5( $url );
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$data = self::request(
			'POST',
			'/v1/urlInspection/index:inspect',
			array(
				'inspectionUrl' => $url,
				'siteUrl'       => self::property(),
				'languageCode'  => 'fa',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$result = (array) ( $data['inspectionResult']['indexStatusResult'] ?? array() );
		$out    = array(
			'url'        => $url,
			'verdict'    => (string) ( $result['verdict'] ?? 'VERDICT_UNSPECIFIED' ),
			'coverage'   => (string) ( $result['coverageState'] ?? '' ),
			'indexing'   => (string) ( $result['indexingState'] ?? '' ),
			'fetch'      => (string) ( $result['pageFetchState'] ?? '' ),
			'robots'     => (string) ( $result['robotsTxtState'] ?? '' ),
			'last_crawl' => (string) ( $result['lastCrawlTime'] ?? '' ),
			'checked'    => time(),
		);

		set_transient( $cache_key, $out, self::INSPECT_TTL );
		return $out;
	}

	/**
	 * نتایج ذخیره‌شدهٔ بازرسی ایندکس.
	 *
	 * @return array
	 */
	public static function index_rows(): array {
		$stored = get_option( self::INDEX, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return (array) ( $stored['rows'] ?? array() );
	}

	/**
	 * خلاصهٔ وضعیت ایندکس صفحات بازرسی‌شده.
	 *
	 * @return array
	 */
	public static function index_summary(): array {
		$rows   = self::index_rows();
		$counts = array(
			'PASS'                => 0,
			'PARTIAL'             => 0,
			'FAIL'                => 0,
			'NEUTRAL'             => 0,
			'VERDICT_UNSPECIFIED' => 0,
		);
		foreach ( $rows as $row ) {
			$verdict = (string) ( $row['verdict'] ?? 'VERDICT_UNSPECIFIED' );
			$counts[ $verdict ] = (int) ( $counts[ $verdict ] ?? 0 ) + 1;
		}

		$stored = get_option( self::INDEX, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'total'   => count( $rows ),
			'counts'  => $counts,
			'rows'    => $rows,
			'checked' => (int) ( $stored['fetched'] ?? 0 ),
		);
	}

	/**
	 * بازرسی گروهی: صفحات دارای ایراد باز + پرترافیک‌ترین صفحات.
	 *
	 * @param int $limit حداکثر بازرسی تازه.
	 * @return array
	 */
	public static function refresh_index( int $limit = 25 ): array {
		global $wpdb;

		$report = array( 'checked' => 0, 'errors' => 0, 'skipped' => 0, 'total' => 0 );
		if ( ! self::enabled() || $limit < 1 ) {
			return $report;
		}

		$urls = array();

		// ۱) صفحاتی که ایراد باز دارند.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT object_type, object_id FROM %i WHERE status IN ('open','proposed') GROUP BY object_type, object_id ORDER BY MAX(id) DESC LIMIT %d",
				GSO_Install::table( 'issues' ),
				200
			)
		);
		foreach ( $rows as $row ) {
			$url = GSO_Indexer::object_url( (string) $row->object_type, (int) $row->object_id );
			if ( '' !== $url ) {
				$urls[ self::normalize( $url ) ] = $url;
			}
		}

		// ۲) پرترافیک‌ترین صفحات.
		foreach ( self::top_pages( 50 ) as $page ) {
			$url = (string) ( $page['url'] ?? '' );
			if ( '' !== $url ) {
				$urls[ self::normalize( $url ) ] = $url;
			}
		}

		$stored  = get_option( self::INDEX, array() );
		$stored  = is_array( $stored ) ? $stored : array();
		$indexed = (array) ( $stored['rows'] ?? array() );
		$now     = time();

		foreach ( $urls as $url ) {
			if ( $report['checked'] >= $limit ) {
				break;
			}
			$key  = self::normalize( $url );
			$prev = (array) ( $indexed[ $key ] ?? array() );
			if ( ! empty( $prev['checked'] ) && ( $now - (int) $prev['checked'] ) < self::INSPECT_TTL ) {
				++$report['skipped'];
				continue;
			}
			// خطای اخیر همین آدرس دوباره تکرار نشود (سهمیه/دسترسی/شبکه).
			if ( false !== get_transient( 'gso_gsc_fail_' . md5( $url ) ) ) {
				++$report['skipped'];
				continue;
			}

			$result = self::inspect( $url );
			if ( is_wp_error( $result ) ) {
				++$report['errors'];
				set_transient( 'gso_gsc_fail_' . md5( $url ), 1, 30 * MINUTE_IN_SECONDS );
				$error_data = $result->get_error_data();
				$error_data = is_array( $error_data ) ? $error_data : array();
				// خطای دسترسی/سهمیه: ادامه دادن فقط خطا تولید می‌کند.
				if ( in_array( (int) ( $error_data['http'] ?? 0 ), array( 401, 403, 429 ), true ) ) {
					break;
				}
				continue;
			}

			$indexed[ $key ] = $result;
			++$report['checked'];
		}

		// نگه‌داشتن تازه‌ترین بازرسی‌ها با سقف ثابت.
		uasort(
			$indexed,
			static function ( $a, $b ) {
				return (int) ( $b['checked'] ?? 0 ) <=> (int) ( $a['checked'] ?? 0 );
			}
		);
		$indexed = array_slice( $indexed, 0, self::MAX_INSPECTED, true );
		$report['total'] = count( $indexed );

		update_option(
			self::INDEX,
			array(
				'fetched' => $now,
				'rows'    => $indexed,
			),
			false
		);

		GSO_Logger::log(
			'info',
			'gsc.inspect',
			sprintf( 'وضعیت ایندکس %d صفحه تازه بررسی شد؛ %d خطا و %d مورد از قبل تازه بود.', (int) $report['checked'], (int) $report['errors'], (int) $report['skipped'] ),
			$report
		);

		return $report;
	}

	/**
	 * تازه‌سازی کامل: عملکرد + بازرسی ایندکس.
	 *
	 * @param bool $force نادیده‌گرفتن کش.
	 * @return array
	 */
	public static function refresh( bool $force = true ): array {
		$metrics = self::metrics( $force );
		$limit   = max( 0, min( 200, (int) GSO_Settings::get( 'gsc_inspect_limit', 25 ) ) );
		$index   = self::refresh_index( $limit );

		return array(
			'metrics' => array(
				'pages'       => count( (array) $metrics['rows'] ),
				'clicks'      => (int) $metrics['totals']['clicks'],
				'impressions' => (int) $metrics['totals']['impressions'],
				'error'       => (string) $metrics['error'],
			),
			'index'   => $index,
		);
	}

	/**
	 * کران روزانه: تازه‌سازی داده و بازرسی پله‌ای صفحات.
	 */
	public static function cron(): void {
		if ( ! self::enabled() ) {
			return;
		}
		self::refresh( true );
	}

	/**
	 * خلاصهٔ آماده برای پیشخوان.
	 *
	 * @return array
	 */
	public static function summary( bool $fetch = false ): array {
		$metrics = $fetch ? self::metrics() : self::cached_metrics();
		$index   = self::index_summary();

		return array(
			'enabled'   => (bool) GSO_Settings::get( 'gsc_enabled', false ),
			'ready'     => self::enabled(),
			'priority'  => self::priority_enabled(),
			'property'  => self::property(),
			'email'     => GSO_Indexer::client_email(),
			'days'      => self::days(),
			'start'     => (string) $metrics['start'],
			'end'       => (string) $metrics['end'],
			'fetched'   => (int) $metrics['fetched'],
			'pages'     => count( (array) $metrics['rows'] ),
			'totals'    => (array) $metrics['totals'],
			'error'     => (string) $metrics['error'],
			'top'       => self::top_pages( 5 ),
			'index'     => $index,
		);
	}
}
