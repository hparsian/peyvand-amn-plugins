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
		$html = self::ensure_archive_description( $html );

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
	 * افزودن توضیح متا به آرشیو دسته/برچسب وقتی هیچ تگی نیست.
	 *
	 * افزونهٔ سئو برای آرشیوی که توضیح ندارد تگی نمی‌سازد. اینجا یکی می‌سازیم.
	 *
	 * @param string $html خروجی head.
	 * @return string
	 */
	public static function ensure_archive_description( string $html ): string {
		if ( ! apply_filters( 'gso_archive_meta_description', true ) ) {
			return $html;
		}

		/**
		 * آیا head تگ description دارد؟
		 *
		 * @var string $html
		 */
		if ( preg_match( '#<meta\b[^>]*\bname\s*=\s*(["\'])description\1#i', $html ) ) {
			return $html;
		}

		$desc = self::archive_description();
		if ( '' === $desc ) {
			return $html;
		}

		$tag = '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";

		if ( false !== stripos( $html, '</head>' ) ) {
			return preg_replace( '#</head>#i', $tag . '</head>', $html, 1 );
		}

		return $html . $tag;
	}

	/**
	 * توضیح متای آرشیو جاری.
	 *
	 * ترتیب: متای ذخیره‌شده، توضیح خود دسته، متن ساخته‌شده.
	 *
	 * @return string
	 */
	private static function archive_description(): string {
		if ( ! is_category() && ! is_tag() && ! is_tax() ) {
			return '';
		}

		$term = get_queried_object();
		if ( ! $term instanceof WP_Term ) {
			return '';
		}

		$stored = trim( (string) get_term_meta( $term->term_id, GSO_SEO::FALLBACK_DESC, true ) );
		if ( '' !== $stored ) {
			return $stored;
		}

		$plugin_key = GSO_SEO::write_key( 'desc' );
		if ( GSO_SEO::FALLBACK_DESC !== $plugin_key ) {
			$stored = trim( (string) get_term_meta( $term->term_id, $plugin_key, true ) );
			if ( '' !== $stored ) {
				return $stored;
			}
		}

		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) term_description( $term ) ) ) );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		if ( $len >= 40 ) {
			if ( $len > 160 ) {
				$text = ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 157 ) : substr( $text, 0, 157 ) ) . '…';
			}
			return $text;
		}

		return sprintf(
			'%s — مشاوره تخصصی آنلاین و تلفنی در کلینیک روان‌شناسی پیوند امن با مهناز خوینی، زوج‌درمانگر. رزرو جلسهٔ محرمانه.',
			(string) $term->name
		);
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
