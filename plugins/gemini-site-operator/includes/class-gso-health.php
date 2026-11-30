<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * پایش سلامت زمان‌بندی افزونه.
 *
 * - هر کران، پیش از اجرا، یک «ضربان» با زمان و تعداد اجرا ثبت می‌کند.
 * - فاصله‌های غیرعادی (توقف چندساعتهٔ کران) یک‌بار در لاگ هشدار ثبت می‌شود تا
 *   حتی پس از بهبود وضعیت هم رد آن باقی بماند.
 * - صفحهٔ «سلامت سیستم» و اعلان پیشخوان از همین داده استفاده می‌کنند تا
 *   خودکارسازی بی‌صدا از کار نیفتد.
 */
class GSO_Health {

	const OPTION       = 'gso_health';
	const CHECK        = 'gso_health_tick';
	const ALERT_OPTION = 'gso_health_alert_at';
	const ALERT_WINDOW = 6 * HOUR_IN_SECONDS;

	/**
	 * کران‌های تحت پایش.
	 *
	 * @return array
	 */
	public static function watches(): array {
		return array(
			'gso_queue_tick'    => array(
				'label'    => 'کران صف اصلاح',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'grace'    => 15 * MINUTE_IN_SECONDS,
			),
			'gso_scan_tick'     => array(
				'label'    => 'کران اسکن',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'grace'    => 15 * MINUTE_IN_SECONDS,
			),
			'gso_watch_tick'    => array(
				'label'    => 'کران پایش تغییرات',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'grace'    => 15 * MINUTE_IN_SECONDS,
			),
			'gso_campaign_tick' => array(
				'label'    => 'کران کمپین ۳۰ روزه',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'grace'    => 20 * MINUTE_IN_SECONDS,
			),
			'gso_index_tick'    => array(
				'label'    => 'کران معرفی به گوگل',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'grace'    => 20 * MINUTE_IN_SECONDS,
			),
			'gso_schedule_scan' => array(
				'label'    => 'اسکن دوره‌ای',
				'interval' => DAY_IN_SECONDS,
				'grace'    => DAY_IN_SECONDS,
			),
			'gso_gsc_tick'      => array(
				'label'    => 'تازه‌سازی Search Console',
				'interval' => DAY_IN_SECONDS,
				'grace'    => DAY_IN_SECONDS,
			),
			self::CHECK         => array(
				'label'    => 'پایش سلامت زمان‌بندی',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'grace'    => 15 * MINUTE_IN_SECONDS,
			),
		);
	}

	/**
	 * ثبت هوک‌ها.
	 */
	public static function init(): void {
		foreach ( array_keys( self::watches() ) as $hook ) {
			add_action(
				$hook,
				static function () use ( $hook ) {
					GSO_Health::beat( $hook );
				},
				1
			);
		}
		add_action( self::CHECK, array( __CLASS__, 'check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	/**
	 * داده خام پایش.
	 *
	 * @return array
	 */
	private static function data(): array {
		$data = get_option( self::OPTION, array() );
		$data = is_array( $data ) ? $data : array();
		return wp_parse_args(
			$data,
			array(
				'beats'     => array(),
				'late'      => 0,
				'late_last' => array(),
			)
		);
	}

	/**
	 * ذخیره داده پایش.
	 *
	 * @param array $data داده.
	 */
	private static function save( array $data ): void {
		update_option( self::OPTION, $data, false );
	}

	/**
	 * ثبت ضربان یک کران.
	 *
	 * @param string $hook    نام هوک.
	 * @param array  $context داده تکمیلی.
	 */
	public static function beat( string $hook, array $context = array() ): void {
		$hook = sanitize_key( $hook );
		if ( '' === $hook ) {
			return;
		}

		$now  = time();
		$data = self::data();
		$meta = self::watches()[ $hook ] ?? array(
			'label'    => $hook,
			'interval' => 5 * MINUTE_IN_SECONDS,
		);
		$prev = (int) ( $data['beats'][ $hook ]['last'] ?? 0 );
		$gap  = $prev > 0 ? $now - $prev : 0;

		$data['beats'][ $hook ] = array(
			'last' => $now,
			'runs' => (int) ( $data['beats'][ $hook ]['runs'] ?? 0 ) + 1,
		);

		// فاصلهٔ بیش از ۴ بازه یعنی حداقل یک چرخهٔ کامل از دست رفته است.
		if ( $gap > max( 30 * MINUTE_IN_SECONDS, (int) $meta['interval'] * 4 ) ) {
			++$data['late'];
			$data['late_last'] = array(
				'hook' => $hook,
				'gap'  => $gap,
				'at'   => $now,
			);
			GSO_Logger::log(
				'warning',
				'health.cron_gap',
				sprintf( 'اجرای «%s» با %s تأخیر انجام شد؛ احتمال توقف یا کندی کران وجود دارد.', $meta['label'], human_time_diff( $prev, $now ) ),
				array( 'hook' => $hook, 'gap' => $gap, 'context' => $context )
			);
		}

		self::save( $data );
	}

	/**
	 * کران‌هایی که در وضعیت فعلی باید زنده باشند.
	 *
	 * @return array
	 */
	public static function expected(): array {
		$hooks = array( 'gso_queue_tick', 'gso_scan_tick', 'gso_watch_tick', self::CHECK );

		if ( class_exists( 'GSO_Campaign' ) && GSO_Campaign::is_running() ) {
			$hooks[] = 'gso_campaign_tick';
		}
		if ( class_exists( 'GSO_Indexer' ) && GSO_Indexer::enabled() ) {
			$hooks[] = 'gso_index_tick';
		}
		if ( class_exists( 'GSO_Gsc' ) && GSO_Gsc::enabled() ) {
			$hooks[] = 'gso_gsc_tick';
		}
		if ( 'off' !== (string) GSO_Settings::get( 'scan_interval', 'daily' ) ) {
			$hooks[] = 'gso_schedule_scan';
		}

		return array_values( array_unique( $hooks ) );
	}

	/**
	 * آیا WP-Cron در wp-config خاموش شده است؟
	 *
	 * @return bool
	 */
	public static function cron_blocked(): bool {
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	}

	/**
	 * وضعیت هر کران + خلاصه.
	 *
	 * @return array
	 */
	public static function status(): array {
		$data     = self::data();
		$expected = self::expected();
		$now      = time();
		$rows     = array();
		$problems = array();
		$has_warn = false;
		$has_fail = false;

		foreach ( self::watches() as $hook => $meta ) {
			$last      = (int) ( $data['beats'][ $hook ]['last'] ?? 0 );
			$runs      = (int) ( $data['beats'][ $hook ]['runs'] ?? 0 );
			$next      = wp_next_scheduled( $hook );
			$needed    = in_array( $hook, $expected, true );
			$age       = $last > 0 ? $now - $last : 0;
			$max_age   = (int) $meta['interval'] + (int) $meta['grace'];
			$state     = 'idle';
			$message   = 'در وضعیت فعلی لازم نیست.';

			if ( $needed ) {
				if ( ! $next ) {
					$state   = 'fail';
					$message = 'زمان‌بندی در WP-Cron وجود ندارد.';
				} elseif ( $age > $max_age * 3 ) {
					$state   = 'fail';
					$message = 'بیش از سه بازه است اجرا نشده.';
				} elseif ( $age > $max_age ) {
					$state   = 'warn';
					$message = 'از موعد اجرا گذشته است.';
				} else {
					$state   = 'ok';
					$message = 'طبق برنامه اجرا می‌شود.';
				}
			}

			if ( 'fail' === $state ) {
				$has_fail = true;
				$problems[] = $meta['label'] . ': ' . $message;
			} elseif ( 'warn' === $state ) {
				$has_warn = true;
				$problems[] = $meta['label'] . ': ' . $message;
			}

			$rows[] = array(
				'hook'       => $hook,
				'label'      => $meta['label'],
				'expected'   => $needed,
				'state'      => $state,
				'message'    => $message,
				'last'       => $last,
				'last_human' => $last > 0 ? human_time_diff( $last, $now ) . ' پیش' : 'هرگز',
				'next'       => (int) $next,
				'next_human' => $next ? human_time_diff( $now, (int) $next ) . ' دیگر' : '—',
				'runs'       => $runs,
			);
		}

		return array(
			'state'       => $has_fail ? 'fail' : ( $has_warn ? 'warn' : 'ok' ),
			'rows'        => $rows,
			'problems'    => $problems,
			'late'        => (int) $data['late'],
			'late_last'   => (array) $data['late_last'],
			'cron_blocked' => self::cron_blocked(),
			'checked_at'  => $now,
		);
	}

	/**
	 * بررسی دوره‌ای و ثبت هشدار (حداکثر یک‌بار در هر ۶ ساعت).
	 */
	public static function check(): void {
		$status = self::status();
		if ( 'fail' !== $status['state'] ) {
			return;
		}

		$last_alert = (int) get_option( self::ALERT_OPTION, 0 );
		if ( $last_alert > 0 && ( time() - $last_alert ) < self::ALERT_WINDOW ) {
			return;
		}

		update_option( self::ALERT_OPTION, time(), false );
		GSO_Logger::log(
			'error',
			'health.cron_failed',
			'زمان‌بندی خودکار افزونه درست اجرا نمی‌شود: ' . implode( ' | ', $status['problems'] ),
			array( 'cron_blocked' => $status['cron_blocked'] )
		);
	}

	/**
	 * اعلان پیشخوان فقط وقتی زمان‌بندی واقعاً از کار افتاده باشد.
	 */
	public static function admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'GSO_Admin' ) ) {
			return;
		}

		$status = self::status();
		if ( 'fail' !== $status['state'] ) {
			return;
		}

		$url = GSO_Admin::page_url( 'gso-doctor' );
		printf(
			'<div class="notice notice-error"><p><strong>Gemini Site Operator:</strong> %s <a href="%s">%s</a></p></div>',
			esc_html( 'زمان‌بندی خودکار مختل شده و کمپین/اصلاح‌ها پیش نمی‌روند. ' . implode( '؛ ', $status['problems'] ) ),
			esc_url( $url ),
			esc_html( 'بررسی و ترمیم زمان‌بندی' )
		);
	}

	/**
	 * پاک‌سازی کامل داده پایش.
	 */
	public static function reset(): void {
		delete_option( self::OPTION );
		delete_option( self::ALERT_OPTION );
		delete_transient( 'gso_doctor_summary' );
	}
}
