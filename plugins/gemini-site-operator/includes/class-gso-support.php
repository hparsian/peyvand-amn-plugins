<?php
defined( 'ABSPATH' ) || exit;

/** Interactive support in the current WP session. No API credentials or new REST routes. */
final class GSO_Support {
	public static function menu(): void {
		add_submenu_page( 'gso-dashboard', 'پشتیبانی سایت', 'پشتیبانی سایت', 'manage_options', 'gso-support', [ self::class, 'render' ] );
	}

	private static function field( string $name ): string {
		return is_string( $_POST[ $name ] ?? null ) ? wp_unslash( $_POST[ $name ] ) : '';
	}

	private static function allowed( int $id ): bool {
		$p = $id > 0 ? get_post( $id ) : null;
		return $p && 'publish' === $p->post_status && '' === $p->post_password
			&& in_array( $p->post_type, [ 'post', 'page' ], true ) && current_user_can( 'edit_post', $id );
	}

	private static function form( string $step, int $id, string $kind, string $signature ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=gso-support' ) ) . '">';
		wp_nonce_field( $signature, 'gso_support_nonce', false );
		foreach ( [ 'step' => $step, 'target' => $id, 'kind' => $kind ] as $name => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}

	private static function state( int $id, string $key ): array {
		return get_post_meta( $id, $key, false );
	}

	private static function signature( array $change ): string {
		return 'gso_support_' . hash( 'sha256', serialize( $change ) );
	}

	private static function edit( int $id, string $kind, string $step ): void {
		if ( ! self::allowed( $id ) || ! in_array( $kind, [ 'title', 'desc' ], true ) ) {
			wp_die( 'فقط نوشته و برگه عمومی قابل ویرایش است.' );
		}
		if ( 'aioseo' === GSO_SEO::plugin() ) {
			echo '<p>برای AIOSEO از ویرایشگر اصلی صفحه استفاده کن.</p>';
			return;
		}
		$key = GSO_SEO::write_key( $kind );
		$before = self::state( $id, $key );
		if ( count( $before ) > 1 || ( $before && ! is_string( $before[0] ) ) ) {
			wp_die( 'مقدار این فیلد به بررسی دستی نیاز دارد.' );
		}
		$history = '_gso_support_last_' . $kind;
		$last = get_post_meta( $id, $history, true );
		$base = [ $id, $kind, $key, $before ];
		$label = 'title' === $kind ? 'عنوان سئو' : 'توضیحات متا';
		echo '<h2>' . esc_html( $label . ' — ' . get_the_title( $id ) ) . '</h2>';
		echo '<p><a href="' . esc_url( get_permalink( $id ) ) . '">بررسی صفحه عمومی</a></p>';
		echo '<p>مقدار ذخیره‌شده</p><blockquote>' . esc_html( $before[0] ?? 'تنظیم نشده' ) . '</blockquote>';
		$can_undo = is_array( $last ) && ( $last['key'] ?? null ) === $key && ( $last['after'] ?? null ) === $before && isset( $last['before'] ) && is_array( $last['before'] );
		if ( 'open' === $step ) {
			self::form( 'preview', $id, $kind, self::signature( $base ) );
			echo '<label>متن پیشنهادی <input required class="large-text" name="proposal" maxlength="300"></label>';
			submit_button( 'پیش‌نمایش' );
			echo '</form>';
			if ( $can_undo ) {
				echo '<p>مقدار قبلی برای بازگشت</p><blockquote>' . esc_html( $last['before'][0] ?? 'تنظیم نشده' ) . '</blockquote>';
				self::form( 'undo', $id, $kind, self::signature( [ 'undo', $base, $last ] ) );
				submit_button( 'بازگرداندن آخرین تغییر این فیلد', 'secondary' );
				echo '</form>';
			}
			return;
		}
		if ( 'undo' === $step && $can_undo ) {
			check_admin_referer( self::signature( [ 'undo', $base, $last ] ), 'gso_support_nonce' );
			$after = $last['before'];
		} elseif ( in_array( $step, [ 'preview', 'apply' ], true ) ) {
			$value = sanitize_text_field( self::field( 'proposal' ) );
			$after = [ $value ];
			$sign = self::signature( [ 'apply', $base, $after ] );
			check_admin_referer( 'preview' === $step ? self::signature( $base ) : $sign, 'gso_support_nonce' );
			if ( '' === $value || GSO_SEO::length( $value ) > 300 || $after === $before ) {
				wp_die( 'یک متن تازه بین ۱ تا ۳۰۰ نویسه وارد کن.' );
			}
			if ( 'preview' === $step ) {
				echo '<h3>پیشنهاد برای انتشار</h3><blockquote>' . esc_html( $value ) . '</blockquote>';
				self::form( 'apply', $id, $kind, $sign );
				echo '<input type="hidden" name="proposal" value="' . esc_attr( $value ) . '">';
				submit_button( 'تأیید و ذخیره در سایت' );
				echo '</form>';
				return;
			}
		} else {
			wp_die( 'وضعیت تغییر کرده. صفحه را دوباره بررسی کن.' );
		}

		if ( 'apply' === $step ) {
			$record = [ 'key' => $key, 'before' => $before, 'after' => $after ];
			update_post_meta( $id, $history, wp_slash( $record ) );
			if ( get_post_meta( $id, $history, true ) !== $record ) {
				wp_die( 'نسخه قبلی ذخیره نشد. عملیات متوقف شد.' );
			}
		}
		if ( self::state( $id, $key ) !== $before ) {
			wp_die( 'مقدار فیلد تغییر کرده. دوباره بررسی کن.' );
		}
		if ( ! $after ) {
			$ok = delete_post_meta( $id, $key, wp_slash( $before[0] ) );
		} elseif ( ! $before ) {
			$ok = add_post_meta( $id, $key, wp_slash( $after[0] ), true );
		} else {
			$ok = update_post_meta( $id, $key, wp_slash( $after[0] ), $before[0] );
		}
		$verified = $ok && self::state( $id, $key ) === $after;
		GSO_Logger::log( $verified ? 'success' : 'error', 'support_' . $step, 'پشتیبانی سایت', [ 'post_id' => $id, 'field' => $kind ] );
		if ( ! $verified ) {
			wp_die( 'ذخیره تأیید نشد. وضعیت صفحه را بررسی کن.' );
		}
		if ( 'undo' === $step ) {
			delete_post_meta( $id, $history, wp_slash( $last ) );
		}
		clean_post_cache( $id );
		echo '<p role="status">مقدار ذخیره شد. خروجی صفحه عمومی را هم بررسی کن.</p>';
		self::form( 'open', 0, '', 'gso_support_open' );
		echo '<input type="hidden" name="page_id" value="' . $id . '"><input type="hidden" name="field" value="' . esc_attr( $kind ) . '">';
		submit_button( 'بررسی دوباره و بازگشت', 'secondary' );
		echo '</form>';
	}

	public static function render(): void {
		if ( ! is_ssl() || ! current_user_can( 'manage_options' ) ) {
			wp_die( 'ورود مدیر از طریق HTTPS لازم است.' );
		}
		echo '<div class="wrap" dir="rtl"><h1>پشتیبانی سایت</h1>';
		echo '<p>این ابزار با نشست فعلی مدیر کار می‌کند. رمز یا کلید API را در گفتگو نفرست. برای قطع دسترسی از وردپرس خارج شو.</p>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=gso-support' ) ) . '">فهرست</a> · <a href="admin.php?page=gso-doctor">سلامت سیستم</a> · <a href="admin.php?page=gso-dashboard">اسکن و اصلاحات</a> · <a href="admin.php?page=gso-logs">گزارش عملیات</a></p>';
		$step = self::field( 'step' );
		if ( $step ) {
			if ( 'open' === $step ) {
				check_admin_referer( 'gso_support_open', 'gso_support_nonce' );
			}
			self::edit( absint( self::field( 'open' === $step ? 'page_id' : 'target' ) ), self::field( 'open' === $step ? 'field' : 'kind' ), $step );
		} else {
			$stats = GSO_Issues::stats();
			printf( '<p>آخرین ممیزی | باز %d · پیشنهاد %d · ناموفق %d</p>', $stats['open'], $stats['proposed'], $stats['failed'] );
			foreach ( GSO_Health::status()['problems'] as $problem ) {
				echo '<p>' . esc_html( $problem ) . '</p>';
			}
			echo '<h2>بررسی نوشته یا برگه عمومی</h2>';
			self::form( 'open', 0, '', 'gso_support_open' );
			echo '<label>شناسه صفحه <input required type="number" min="1" name="page_id"></label>
				<select aria-label="فیلد" name="field"><option value="title">عنوان سئو</option><option value="desc">توضیحات متا</option></select>';
			submit_button( 'بررسی' );
			echo '</form><h2>آخرین نوشته‌ها و برگه‌های عمومی</h2><ul>';
			foreach ( get_posts( [ 'post_type' => [ 'post', 'page' ], 'post_status' => 'publish', 'has_password' => false, 'numberposts' => 20 ] ) as $post ) {
				if ( self::allowed( $post->ID ) ) {
					echo '<li>' . (int) $post->ID . ' — ' . esc_html( $post->post_title ) . '</li>';
				}
			}
			echo '</ul>';
		}
		echo '</div>';
	}
}
