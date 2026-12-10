<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * پاک‌سازی خروجی head: حذف تگ تکراری meta description.
 *
 * بعضی افزونه‌ها یا کدهای قالب، تگ توضیحات متا را دوباره از متن نوشته می‌سازند.
 * دو تگ description در یک صفحه باعث می‌شود گوگل توضیح دلخواه ما را نادیده بگیرد.
 * این کلاس فقط خروجی wp_head را در حافظه می‌گیرد و تگ‌های تکراری را حذف می‌کند.
 * اولین تگ (خروجی افزونهٔ سئو) می‌ماند.
 */
class GSO_Head {

	/**
	 * سطح بافر هنگام شروع.
	 *
	 * @var int|null
	 */
	private static $level = null;

	/**
	 * شمار تگ حذف‌شده در همین درخواست.
	 *
	 * @var int
	 */
	private static $removed = 0;

	/**
	 * ثبت هوک‌ها.
	 */
	public static function init(): void {
		if ( is_admin() ) {
			return;
		}
		add_action( 'wp_head', array( __CLASS__, 'start' ), 0 );
		add_action( 'wp_head', array( __CLASS__, 'finish' ), PHP_INT_MAX );
	}

	/**
	 * آیا این پاک‌سازی روشن است؟
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) apply_filters( 'gso_dedupe_meta_description', true );
	}

	/**
	 * آغاز بافر خروجی head.
	 */
	public static function start(): void {
		if ( ! self::enabled() || null !== self::$level ) {
			return;
		}
		self::$level = ob_get_level();
		ob_start();
	}

	/**
	 * پایان بافر و چاپ خروجی پاک‌شده.
	 */
	public static function finish(): void {
		if ( null === self::$level ) {
			return;
		}

		$level       = self::$level;
		self::$level = null;

		if ( ob_get_level() <= $level ) {
			return;
		}

		$html = (string) ob_get_clean();
		$html = self::dedupe( $html );

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- خروجی همان head وردپرس است.
	}

	/**
	 * حذف تگ‌های تکراری meta description و نگه‌داشتن اولین تگ.
	 *
	 * @param string $html خروجی head.
	 * @return string
	 */
	public static function dedupe( string $html ): string {
		$pattern = '#<meta\b[^>]*\bname\s*=\s*(["\'])description\1[^>]*>#i';

		if ( ! preg_match_all( $pattern, $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		if ( count( $matches[0] ) < 2 ) {
			return $html;
		}

		// از انتها حذف می‌کنیم تا مکان تگ‌های قبلی جابه‌جا نشود.
		$tags = array_reverse( array_slice( $matches[0], 1 ) );
		foreach ( $tags as $tag ) {
			$html    = substr_replace( $html, '', (int) $tag[1], strlen( (string) $tag[0] ) );
			++self::$removed;
		}

		return $html;
	}

	/**
	 * شمار تگ‌های حذف‌شده در این درخواست.
	 *
	 * @return int
	 */
	public static function removed_count(): int {
		return self::$removed;
	}
}
