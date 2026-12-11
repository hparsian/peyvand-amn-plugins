<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * تغییرمسیرهای ۳۰۱ که اپراتور بیرونی از راه پل می‌سازد.
 *
 * هدف: ادغام صفحه‌های تکراری بدون نیاز به پیشخوان. فهرست در یک گزینه
 * (gso_redirects) نگه داشته می‌شود تا پاک‌کردن افزونه آن را از بین نبرد.
 *
 * قاعده‌ها:
 *  - مقایسهٔ مسیر بدون کوئری و بدون اسلش انتهایی است.
 *  - فقط ۳۰۱.
 *  - پیشخوان، REST و فایل‌های وردپرس باز می‌مانند.
 */
class GSO_Redirects {

	const OPTION = 'gso_redirects';

	/**
	 * راه‌اندازی.
	 *
	 * روی `parse_request` (پیش از تشخیص ۴۰۴) اجرا می‌شود. اگر افزونهٔ سئو
	 * «۴۰۴ را به خانه تغییرمسیر بده» روشن داشته باشد، آن قاعده زودتر از
	 * `template_redirect` همهٔ آدرس‌های قدیمی را به خانه می‌فرستاد و قاعدهٔ
	 * دقیق ما هرگز اجرا نمی‌شد. `template_redirect` به‌عنوان پشتیبان می‌ماند.
	 */
	public static function init(): void {
		add_action( 'parse_request', array( __CLASS__, 'maybe_redirect' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 1 );
	}

	/**
	 * یکدست‌کردن مسیر.
	 *
	 * @param string $path مسیر خام.
	 * @return string
	 */
	public static function normalize( string $path ): string {
		$path = wp_parse_url( $path, PHP_URL_PATH );
		$path = is_string( $path ) ? rawurldecode( $path ) : '';
		$path = '/' . ltrim( $path, '/' );
		$path = preg_replace( '#/+#', '/', $path );
		if ( '/' !== $path ) {
			$path = rtrim( $path, '/' );
		}
		return $path;
	}

	/**
	 * فهرست قاعده‌ها.
	 *
	 * @return array<string,string>
	 */
	public static function all(): array {
		$map = get_option( self::OPTION, array() );
		return is_array( $map ) ? $map : array();
	}

	/**
	 * افزودن یا جایگزینی یک قاعده.
	 *
	 * @param string $from مسیر مبدأ.
	 * @param string $to   آدرس مقصد.
	 * @return string مسیر یکدست‌شدهٔ مبدأ.
	 */
	public static function set( string $from, string $to ): string {
		$from = self::normalize( $from );
		$map  = self::all();

		if ( '' === trim( $to ) ) {
			unset( $map[ $from ] );
		} else {
			$map[ $from ] = esc_url_raw( $to );
		}

		update_option( self::OPTION, $map, false );
		self::purge( $from );

		return $from;
	}

	/**
	 * حذف یک قاعده.
	 *
	 * @param string $from مسیر مبدأ.
	 * @return bool
	 */
	public static function remove( string $from ): bool {
		$from = self::normalize( $from );
		$map  = self::all();
		if ( ! isset( $map[ $from ] ) ) {
			return false;
		}
		unset( $map[ $from ] );
		update_option( self::OPTION, $map, false );
		self::purge( $from );
		return true;
	}

	/**
	 * پاک‌کردن کش صفحه‌ای که تغییرمسیر گرفت.
	 *
	 * @param string $from مسیر مبدأ.
	 */
	private static function purge( string $from ): void {
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( home_url( $from . '/' ) );
		}
	}

	/**
	 * اجرای تغییرمسیر درخواست جاری.
	 */
	public static function maybe_redirect(): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$path = self::normalize( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '' );
		$map  = self::all();

		if ( ! isset( $map[ $path ] ) ) {
			return;
		}

		$target = $map[ $path ];
		if ( self::normalize( $target ) === $path ) {
			return;
		}

		nocache_headers();
		wp_safe_redirect( $target, 301, 'GSO' );
		exit;
	}
}
