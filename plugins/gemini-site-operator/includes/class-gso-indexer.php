<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * معرفی دوبارهٔ آدرس‌های اصلاح‌شده به گوگل از طریق Indexing API.
 *
 * - احراز هویت با Service Account و امضای JWT (RS256) بدون هیچ وابستگی Composer.
 * - صف محلی `gso_index` تا اگر کلید تنظیم نشده باشد هیچ آدرسی گم نشود.
 * - سهمیهٔ روزانه، تلاش مجدد نمایی و لاگ کامل پاسخ گوگل.
 */
class GSO_Indexer {

	const TOKEN_TRANSIENT = 'gso_google_token';
	const LOCK            = 'gso_index_lock';
	const HOOK            = 'gso_index_tick';
	const ENDPOINT        = 'https://indexing.googleapis.com/v3/urlNotifications:publish';
	const SCOPE           = 'https://www.googleapis.com/auth/indexing';

	/**
	 * ثبت کران مستقل ارسال، تا معرفی به گوگل به روشن‌بودن کمپین وابسته نباشد.
	 */
	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
	}

	/**
	 * تیک کران ارسال.
	 */
	public static function cron(): void {
		if ( (bool) GSO_Settings::get( 'google_index_enabled', false ) ) {
			self::submit_due( 10 );
		}
	}

	/**
	 * آیا ارسال به گوگل روشن است و اعتبارنامه معتبر داریم؟
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) GSO_Settings::get( 'google_index_enabled', false ) && self::has_credentials();
	}

	/**
	 * نرمال‌سازی کلید خصوصی PEM تا openssl بتواند آن را بخواند.
	 *
	 * هنگام جایگذاری JSON در پیشخوان، خطوط جدید کلید ممکن است به فاصله
	 * یا کاراکتر متنی «\\n» تبدیل شوند. این متد چند راهبرد را امتحان می‌کند
	 * و اولین حالتی را که openssl_pkey_get_private می‌پذیرد برمی‌گرداند.
	 *
	 * @param string $key کلید خام.
	 * @return string
	 */
	private static function normalize_private_key( string $key ): string {
		$key = str_replace( array( "\r\n", "\r" ), "\n", $key );
		$key = str_replace( array( "\\r\\n", "\\r", "\\n" ), "\n", $key );
		$key = trim( $key );

		if ( '' === $key ) {
			return '';
		}
		if ( function_exists( 'openssl_pkey_get_private' ) && openssl_pkey_get_private( $key ) ) {
			return $key;
		}

		// حالت ۱: کلید تک‌خطی که خطوط جدیدش (\n) به حرف 'n' تبدیل شده‌اند.
		// در این حالت 'n'ها جداکنندهٔ خطوط ۶۴-کاراکتری هستند، نه بخشی از base64.
		// پس به‌جای حذف همهٔ 'n'ها، فقط 'n'هایی را که در مرز ۶۴ کاراکتر قرار دارند حذف می‌کنیم.
		if ( false === strpos( $key, "\n" ) ) {
			$repaired = self::repair_n_corrupted_pem( $key );
			if ( '' !== $repaired && function_exists( 'openssl_pkey_get_private' ) && openssl_pkey_get_private( $repaired ) ) {
				return $repaired;
			}
		}

		// حالت ۲: تعمیر مرزهای هدر/پاورقی (-----...-----n → -----...-----\n).
		$variants = array();
		$fixed = preg_replace( '/(-----BEGIN [A-Z ]+PRIVATE KEY-----)n/i', "$1\n", $key );
		$fixed = preg_replace( '/n(-----END [A-Z ]+PRIVATE KEY-----)/i', "\n$1", (string) $fixed );
		$variants[] = $fixed;
		$variants[] = $key;

		foreach ( $variants as $candidate_key ) {
			if ( ! is_string( $candidate_key ) || '' === $candidate_key ) {
				continue;
			}
			if ( function_exists( 'openssl_pkey_get_private' ) && openssl_pkey_get_private( $candidate_key ) ) {
				return $candidate_key;
			}
		}

		// حالت ۳: بازسازی از base64 خام (برای کلیدهای بدون هدر یا با فاصله).
		$candidates = array();
		if ( preg_match( '/-----BEGIN ([A-Z ]+PRIVATE KEY)-----/i', $key, $m ) ) {
			$candidates[] = trim( $m[1] );
		} else {
			$candidates[] = 'PRIVATE KEY';
			$candidates[] = 'RSA PRIVATE KEY';
		}

		foreach ( $candidates as $type ) {
			$body = $key;
			$body = preg_replace( '/-----BEGIN [A-Z ]+PRIVATE KEY-----|-----END [A-Z ]+PRIVATE KEY-----/i', '', $body );
			$body = (string) preg_replace( '/\s+/', '', (string) $body );
			if ( '' === $body ) {
				continue;
			}
			$chunked = chunk_split( $body, 64, "\n" );
			$rebuilt  = "-----BEGIN " . $type . "-----\n" . trim( (string) $chunked ) . "\n-----END " . $type . "-----\n";
			if ( function_exists( 'openssl_pkey_get_private' ) && openssl_pkey_get_private( $rebuilt ) ) {
				return $rebuilt;
			}
		}

		// اگر هیچ‌کدام نشد، بهترین تلاش (تعمیر مرزها) را برگردان.
		return is_string( $fixed ) && '' !== $fixed ? $fixed : $key;
	}

	/**
	 * تعمیر کلیدی که خطوط جدیدش به حرف 'n' تبدیل شده‌اند.
	 *
	 * در کلید خراب، هر خط جدید (\n) به 'n' تبدیل شده و کل کلید یک خط شده است.
	 * جداکنندهٔ خطوط (n) در مرزهای ۶۴-کاراکتری قرار دارد، اما خود base64 هم
	 * ممکن است حاوی 'n' باشد. پس فقط 'n'هایی را که دقیقاً پس از ۶۴ کاراکتر
	 * نگه‌داشته‌شده می‌آیند (جداکننده) حذف می‌کنیم، نه همهٔ 'n'ها.
	 *
	 * @param string $key کلید خام تک‌خطی.
	 * @return string PEM بازسازی‌شده یا '' در صورت شکست.
	 */
	private static function repair_n_corrupted_pem( string $key ): string {
		if ( ! preg_match( '/-----BEGIN (.*?)-----/s', $key, $hm ) ) {
			return '';
		}
		$header = $hm[0];
		if ( ! preg_match( '/-----END (.*?)-----/s', $key, $fm ) ) {
			return '';
		}
		$footer = $fm[0];

		$start = strpos( $key, $header );
		$end   = strpos( $key, $footer );
		if ( false === $start || false === $end || $end <= $start ) {
			return '';
		}
		$start += strlen( $header );
		$between = substr( $key, $start, $end - $start );

		// یک جداکنندهٔ 'n' در ابتدا و انتها (پس از هدر و قبل از پاورقی).
		if ( '' !== $between && 'n' === $between[0] ) {
			$between = substr( $between, 1 );
		}
		if ( '' !== $between && 'n' === substr( $between, -1 ) ) {
			$between = substr( $between, 0, -1 );
		}

		$recon = '';
		$i     = 0;
		$kept  = 0;
		$len   = strlen( $between );
		while ( $i < $len ) {
			if ( 64 === $kept ) {
				if ( $i < $len && 'n' === $between[ $i ] ) {
					$i++;
					$kept = 0;
					continue;
				}
				// جداکنندهٔ مورد انتظار نیست؛ متوقف می‌شویم.
				break;
			}
			$recon .= $between[ $i ];
			$i++;
			$kept++;
		}

		if ( '' === $recon ) {
			return '';
		}

		$lines = array( $header );
		for ( $j = 0; $j < strlen( $recon ); $j += 64 ) {
			$lines[] = substr( $recon, $j, 64 );
		}
		$lines[] = $footer;
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * اعتبارنامهٔ سرویس‌اکانت رمزگشایی‌شده.
	 *
	 * @return array
	 */
	public static function service_account(): array {
		$stored = (string) GSO_Settings::get( 'google_service_json', '' );
		if ( '' === $stored ) {
			return array();
		}
		$plain = GSO_Settings::decrypt( $stored );
		$data  = json_decode( (string) $plain, true );
		if ( ! is_array( $data ) || empty( $data['client_email'] ) || empty( $data['private_key'] ) ) {
			return array();
		}
		// نرمال‌سازی کلید خصوصی: تبدیل \n متنی به خط جدید واقعی، سپس در صورت نیاز
		// بازسازی PEM از base64 خام (برای حالتی که خطوط جدید هنگام جایگذاری از بین رفته‌اند).
		$data['private_key'] = self::normalize_private_key( (string) $data['private_key'] );
		$data['token_uri'] = ! empty( $data['token_uri'] ) ? (string) $data['token_uri'] : 'https://oauth2.googleapis.com/token';
		return $data;
	}

	/**
	 * آیا اعتبارنامه قابل استفاده ذخیره شده است؟
	 *
	 * @return bool
	 */
	public static function has_credentials(): bool {
		return ! empty( self::service_account() );
	}

	/**
	 * ایمیل سرویس‌اکانت برای نمایش در پیشخوان.
	 *
	 * @return string
	 */
	public static function client_email(): string {
		$data = self::service_account();
		return (string) ( $data['client_email'] ?? '' );
	}

	/**
	 * base64url مطابق RFC 7515.
	 *
	 * @param string $raw داده خام.
	 * @return string
	 */
	private static function base64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/**
	 * توکن دسترسی گوگل برای Indexing API (کش ۵۰ دقیقه‌ای).
	 *
	 * @param bool $force دریافت تازه.
	 * @return string|WP_Error
	 */
	public static function access_token( bool $force = false ) {
		return self::service_token( self::SCOPE, self::TOKEN_TRANSIENT, $force );
	}

	/**
	 * توکن دسترسی گوگل برای هر دامنه‌ای (Indexing یا Search Console).
	 *
	 * @param string $scope     دامنهٔ دسترسی.
	 * @param string $cache_key کلید ترنزینت کش.
	 * @param bool   $force     دریافت تازه.
	 * @return string|WP_Error
	 */
	public static function service_token( string $scope, string $cache_key, bool $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$sa = self::service_account();
		if ( empty( $sa ) ) {
			return new WP_Error( 'gso_index_no_key', 'اعتبارنامهٔ Service Account گوگل تنظیم نشده است.' );
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'gso_index_no_openssl', 'افزونهٔ OpenSSL روی سرور فعال نیست و امضای JWT ممکن نیست.' );
		}

		$now    = time();
		$header = wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) );
		$claims = wp_json_encode(
			array(
				'iss'   => (string) $sa['client_email'],
				'scope' => $scope,
				'aud'   => (string) $sa['token_uri'],
				'iat'   => $now,
				'exp'   => $now + 3600,
			)
		);
		$input  = self::base64url( (string) $header ) . '.' . self::base64url( (string) $claims );

		// پاک‌سازی صف خطای OpenSSL از تماس‌های قبلی (خطاهای قدیمی ممکن است گمراه‌کننده باشند).
		while ( false !== openssl_error_string() ) {
			// خالی کردن صف.
		}

		// ابتدا کلید را به‌عنوان کلید خصوصی بارگذاری می‌کنیم تا خطای تجزیهٔ PEM
		// از خطای امضای واقعی جدا شود.
		$pkey = openssl_pkey_get_private( (string) $sa['private_key'] );
		if ( false === $pkey || null === $pkey ) {
			$pkey_err = '';
			while ( false !== ( $e = openssl_error_string() ) ) {
				$pkey_err .= ( '' !== $pkey_err ? ' | ' : '' ) . $e;
			}
			GSO_Logger::log( 'error', 'index.sign', 'openssl_pkey_get_private ناموفق بود.', array( 'openssl_error' => $pkey_err, 'plen' => strlen( (string) $sa['private_key'] ), 'phead' => substr( (string) $sa['private_key'], 0, 80 ) ) );
			$msg = 'کلید خصوصی Service Account خوانده نشد (PEM نامعتبر).';
			if ( '' !== $pkey_err ) {
				$msg .= ' OpenSSL: ' . $pkey_err;
			}
			return new WP_Error( 'gso_index_sign', $msg . ' کلید را دوباره دانلود کنید.' );
		}

		$signature = '';
		$signed    = openssl_sign( $input, $signature, $pkey, OPENSSL_ALGO_SHA256 );
		if ( ! $signed ) {
			$ssl_err = '';
			while ( false !== ( $e = openssl_error_string() ) ) {
				$ssl_err .= ( '' !== $ssl_err ? ' | ' : '' ) . $e;
			}
			GSO_Logger::log( 'error', 'index.sign', 'openssl_sign ناموفق بود.', array( 'openssl_error' => $ssl_err, 'plen' => strlen( (string) $sa['private_key'] ) ) );
			$msg = 'امضای JWT با کلید خصوصی Service Account انجام نشد.';
			if ( '' !== $ssl_err ) {
				$msg .= ' OpenSSL: ' . $ssl_err;
			}
			return new WP_Error( 'gso_index_sign', $msg . ' کلید را دوباره دانلود کنید.' );
		}

		$assertion = $input . '.' . self::base64url( $signature );

		$response = wp_remote_post(
			(string) $sa['token_uri'],
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $assertion,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'gso_index_http', 'تماس با سرویس توکن گوگل ناموفق بود: ' . $response->get_error_message(), array( 'retryable' => true ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$token = is_array( $body ) ? (string) ( $body['access_token'] ?? '' ) : '';

		if ( $code >= 400 || '' === $token ) {
			$message = is_array( $body ) ? (string) ( $body['error_description'] ?? $body['error'] ?? '' ) : '';
			GSO_Logger::log(
				'error',
				'index.token',
				sprintf( 'دریافت توکن گوگل ناموفق بود (HTTP %d).', $code ),
				array( 'response' => $body )
			);
			return new WP_Error(
				'gso_index_token',
				sprintf( 'گوگل توکن نداد (HTTP %d)%s', $code, '' !== $message ? ': ' . $message : '' ),
				array( 'retryable' => in_array( $code, array( 429, 500, 502, 503, 504 ), true ) )
			);
		}

		set_transient( $cache_key, $token, 50 * MINUTE_IN_SECONDS );
		return $token;
	}

	/**
	 * اعلان URL_UPDATED برای یک آدرس.
	 *
	 * @param string $url آدرس کامل.
	 * @return array|WP_Error
	 */
	public static function publish( string $url ) {
		$url = esc_url_raw( trim( $url ) );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return new WP_Error( 'gso_index_bad_url', 'آدرس ارسالی به گوگل معتبر نیست.' );
		}

		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=utf-8',
				),
				'body'    => wp_json_encode(
					array(
						'url'  => $url,
						'type' => 'URL_UPDATED',
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'gso_index_http', 'تماس با Indexing API ناموفق بود: ' . $response->get_error_message(), array( 'retryable' => true ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $body ) ? $body : array( 'ok' => true );
		}

		if ( 401 === $code ) {
			delete_transient( self::TOKEN_TRANSIENT );
		}

		$message = is_array( $body ) ? (string) ( $body['error']['message'] ?? '' ) : wp_strip_all_tags( $raw );
		return new WP_Error(
			'gso_index_api',
			sprintf( 'Indexing API خطای %d داد%s', $code, '' !== $message ? ': ' . $message : '' ),
			array(
				'retryable' => in_array( $code, array( 429, 500, 502, 503, 504 ), true ) || 401 === $code,
				'http'      => $code,
			)
		);
	}

	/**
	 * آدرس عمومی شیء برای معرفی به گوگل.
	 *
	 * @param string $type نوع شیء.
	 * @param int    $id   شناسه.
	 * @return string
	 */
	public static function object_url( string $type, int $id ): string {
		switch ( $type ) {
			case 'term':
				$id  = absint( $id );
				$url = $id > 0 ? get_term_link( $id ) : '';
				return is_string( $url ) ? $url : '';
			case 'attachment':
				$url = get_attachment_link( absint( $id ) );
				return is_string( $url ) ? $url : '';
			case 'site':
				return home_url( '/' );
			case 'menu':
				return '';
			default:
				$url = get_permalink( absint( $id ) );
				return is_string( $url ) ? $url : '';
		}
	}

	/**
	 * افزودن آدرس به صف معرفی (با جلوگیری از تکرار).
	 *
	 * @param string $url      آدرس.
	 * @param array  $context  object_type، object_id، issue_id، reason.
	 * @return bool
	 */
	public static function enqueue( string $url, array $context = array() ): bool {
		global $wpdb;
		$url = esc_url_raw( trim( $url ) );
		if ( '' === $url ) {
			return false;
		}

		// در حالت سایه هیچ تغییری روی سایت انجام نشده؛ پس چیزی برای معرفی نیست.
		if ( (bool) GSO_Settings::get( 'shadow_mode', false ) ) {
			return false;
		}

		$table = GSO_Install::table( 'index' );

		$pending = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE url = %s AND status IN ('pending','running')", $table, $url )
		);
		if ( $pending > 0 ) {
			return false;
		}

		$recent = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE url = %s AND status = 'sent' AND sent_at > %s", $table, $url, gso_gdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) )
		);
		if ( $recent > 0 ) {
			return false;
		}

		$wpdb->insert(
			$table,
			array(
				'url'         => $url,
				'object_type' => sanitize_key( (string) ( $context['object_type'] ?? '' ) ),
				'object_id'   => absint( $context['object_id'] ?? 0 ),
				'issue_id'    => absint( $context['issue_id'] ?? 0 ),
				'reason'      => sanitize_text_field( (string) ( $context['reason'] ?? '' ) ),
				'status'      => 'pending',
				'attempts'    => 0,
				'message'     => '',
				'created_at'  => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( (int) $wpdb->insert_id > 0 ) {
			GSO_Logger::log( 'info', 'index.enqueue', 'آدرس برای معرفی دوباره به گوگل در صف قرار گرفت.', array( 'url' => $url, 'reason' => $context['reason'] ?? '' ) );
			return true;
		}
		return false;
	}

	/**
	 * افزودن شیء اصلاح‌شده به صف معرفی.
	 *
	 * @param string $type     نوع.
	 * @param int    $id       شناسه.
	 * @param int    $issue_id شناسه ایراد.
	 * @param string $reason   دلیل.
	 * @return bool
	 */
	public static function enqueue_object( string $type, int $id, int $issue_id = 0, string $reason = 'fix_confirmed' ): bool {
		$url = self::object_url( $type, $id );
		if ( '' === $url ) {
			return false;
		}
		return self::enqueue(
			$url,
			array(
				'object_type' => $type,
				'object_id'   => $id,
				'issue_id'    => $issue_id,
				'reason'      => $reason,
			)
		);
	}

	/**
	 * سهمیهٔ روزانهٔ ارسال.
	 *
	 * @return int
	 */
	public static function daily_limit(): int {
		$limit = (int) GSO_Settings::get( 'google_daily_index_limit', 150 );
		return max( 1, min( 2000, $limit ) );
	}

	/**
	 * تعداد ارسال موفق امروز.
	 *
	 * @return int
	 */
	public static function sent_today(): int {
		global $wpdb;
		$table = GSO_Install::table( 'index' );
		$start = gso_gdate( 'Y-m-d 00:00:00' );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'sent' AND sent_at >= %s", $table, $start )
		);
	}

	/**
	 * پردازش اقلام در انتظار.
	 *
	 * @param int $limit حداکثر تعداد.
	 * @return array
	 */
	public static function submit_due( int $limit = 20 ): array {
		$report = array(
			'sent'     => 0,
			'failed'   => 0,
			'deferred' => 0,
			'skipped'  => 0,
			'reason'   => '',
			'pending'  => 0,
		);

		if ( (bool) GSO_Settings::get( 'shadow_mode', false ) ) {
			$report['skipped'] = self::counts()['pending'];
			$report['reason']  = 'shadow_mode';
			return $report;
		}
		if ( ! (bool) GSO_Settings::get( 'google_index_enabled', false ) ) {
			$report['skipped'] = self::counts()['pending'];
			$report['reason']  = 'disabled';
			return $report;
		}
		if ( ! self::has_credentials() ) {
			$report['skipped'] = self::counts()['pending'];
			$report['reason']  = 'no_credentials';
			return $report;
		}

		if ( get_transient( self::LOCK ) ) {
			$report['skipped'] = self::counts()['pending'];
			$report['reason']  = 'locked';
			return $report;
		}
		set_transient( self::LOCK, time(), 2 * MINUTE_IN_SECONDS );

		$remaining = self::daily_limit() - self::sent_today();
		if ( $remaining <= 0 ) {
			delete_transient( self::LOCK );
			$report['reason'] = 'daily_limit';
			return $report;
		}

		global $wpdb;
		$table = GSO_Install::table( 'index' );

		// آزادسازی اقلام «running» جا‌مانده از اجرای ناموفق قبلی (مثلاً قطع شدن درخواست).
		$stale = gso_gdate( 'Y-m-d H:i:s', time() - ( 15 * MINUTE_IN_SECONDS ) );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "UPDATE %i SET status = 'pending' WHERE status = 'running' AND ( started_at IS NULL OR started_at < %s )", $table, $stale )
		);

		$limit  = max( 1, min( 50, $limit, $remaining ) );
		$rows   = self::due_rows( $limit );
		$report['deferred'] = max( 0, self::counts()['pending'] - count( $rows ) );

		foreach ( $rows as $row ) {
			$wpdb->update( $table, array( 'status' => 'running', 'started_at' => current_time( 'mysql' ) ), array( 'id' => (int) $row->id ) );
			$result = self::publish( (string) $row->url );
			$attempts = (int) $row->attempts + 1;

			if ( is_wp_error( $result ) ) {
				$data      = $result->get_error_data();
				$retryable = is_array( $data ) && ! empty( $data['retryable'] );
				$final     = ! $retryable || $attempts >= 5;
				$wpdb->update(
					$table,
					array(
						'status'   => $final ? 'failed' : 'pending',
						'attempts' => $attempts,
						'message'  => sanitize_text_field( $result->get_error_message() ),
					),
					array( 'id' => (int) $row->id )
				);
				++$report['failed'];
				GSO_Logger::log( 'warning', 'index.submit', sprintf( 'ارسال %s به گوگل ناموفق بود (تلاش %d).', $row->url, $attempts ), array( 'error' => $result->get_error_message() ) );
				continue;
			}

			$wpdb->update(
				$table,
				array(
					'status'   => 'sent',
					'attempts' => $attempts,
					'message'  => 'URL_UPDATED با موفقیت ثبت شد.',
					'sent_at'  => current_time( 'mysql' ),
				),
				array( 'id' => (int) $row->id )
			);
			++$report['sent'];

			if ( (int) $row->issue_id > 0 ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					GSO_Install::table( 'issues' ),
					array( 'submitted_at' => current_time( 'mysql' ) ),
					array( 'id' => (int) $row->issue_id )
				);
			}
		}

		delete_transient( self::LOCK );

		$report['pending'] = self::counts()['pending'];
		if ( $report['sent'] > 0 || $report['failed'] > 0 ) {
			GSO_Logger::log(
				$report['failed'] > 0 ? 'warning' : 'success',
				'index.batch',
				sprintf( 'معرفی به گوگل: %d موفق، %d ناموفق، %d باقی‌مانده.', $report['sent'], $report['failed'], $report['pending'] ),
				$report
			);
		}

		return $report;
	}

	/**
	 * اقلام در انتظار که نوبت‌شان رسیده است.
	 *
	 * @param int $limit تعداد.
	 * @return array
	 */
	private static function due_rows( int $limit ): array {
		global $wpdb;
		$table = GSO_Install::table( 'index' );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status = 'pending' AND attempts < 5 ORDER BY id ASC LIMIT %d",
				$table,
				max( 1, $limit )
			)
		);
	}

	/**
	 * آمار صف معرفی.
	 *
	 * @return array
	 */
	public static function counts(): array {
		global $wpdb;
		$table = GSO_Install::table( 'index' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out   = array( 'pending' => 0, 'running' => 0, 'sent' => 0, 'failed' => 0, 'total' => 0 );
		foreach ( $rows as $row ) {
			$out[ $row->status ] = (int) $row->c;
			$out['total']       += (int) $row->c;
		}
		return $out;
	}

	/**
	 * آخرین اقلام صف معرفی.
	 *
	 * @param int $limit تعداد.
	 * @return array
	 */
	public static function recent( int $limit = 25 ): array {
		global $wpdb;
		$table = GSO_Install::table( 'index' );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM %i ORDER BY CASE status WHEN 'running' THEN 0 WHEN 'pending' THEN 1 WHEN 'failed' THEN 2 ELSE 3 END, id DESC LIMIT %d",
				$table,
				max( 1, min( 200, $limit ) )
			)
		);
	}

	/**
	 * بازگرداندن اقلام ناموفق به صف.
	 *
	 * @return int
	 */
	public static function retry_failed(): int {
		global $wpdb;
		$table = GSO_Install::table( 'index' );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', attempts = 0 WHERE status = %s", $table, 'failed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * تست اتصال: دریافت توکن و بررسی دسترسی.
	 *
	 * @return array|WP_Error
	 */
	public static function verify() {
		$token = self::access_token( true );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		return array(
			'ok'    => true,
			'email' => self::client_email(),
		);
	}

	/**
	 * پاک‌سازی اقلام قدیمی.
	 *
	 * @param int $days روز.
	 */
	public static function prune( int $days = 45 ): void {
		global $wpdb;
		$table  = GSO_Install::table( 'index' );
		$cutoff = gso_gdate( 'Y-m-d H:i:s', time() - ( max( 1, $days ) * DAY_IN_SECONDS ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status IN ('sent','failed') AND created_at < %s", $table, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
