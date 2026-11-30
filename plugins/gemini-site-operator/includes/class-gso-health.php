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
	const REPAIR_LOCK  = 'gso_health_repair';

	/**
	 * کران‌هایی که همین حالا (در همین درخواست) در حال اجرا هستند.
	 *
	 * @var array<string,int>
	 */
	private static $running = array();

	/**
	 * @var bool
	 */
	private static $shutdown_ready = false;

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
					GSO_Health::start_tick( $hook );
				},
				1
			);
			// اولویت ۹۹۹۹ به‌عنوان «پایان» ثبت می‌شود تا اگر اجرا وسط کار بمیرد،
			// «شروع بدون پایان» در وضعیت سلامت دیده شود.
			add_action(
				$hook,
				static function () use ( $hook ) {
					GSO_Health::end_tick( $hook );
				},
				9999
			);
		}
		add_action( self::CHECK, array( __CLASS__, 'check' ) );
		add_action( 'init', array( __CLASS__, 'maybe_repair' ), 20 );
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
	 * @param bool   $running آیا این یک اجرای واقعی است که پایانش هم ثبت می‌شود؟
	 */
	public static function beat( string $hook, array $context = array(), bool $running = false ): void {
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
		$old  = (array) ( $data['beats'][ $hook ] ?? array() );

		$data['beats'][ $hook ] = array(
			'last'          => $now,
			'runs'          => (int) ( $old['runs'] ?? 0 ) + 1,
			'running_since' => $running ? $now : (int) ( $old['running_since'] ?? 0 ),
			'done'          => (int) ( $old['done'] ?? 0 ),
		);
		if ( ! empty( $old['crashed'] ) ) {
			$data['beats'][ $hook ]['crashed'] = (array) $old['crashed'];
		}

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
	 * آغاز اجرای یک کران: ضربان + علامت «در حال اجرا» در همین درخواست.
	 *
	 * @param string $hook نام هوک.
	 */
	public static function start_tick( string $hook ): void {
		self::register_shutdown();
		self::$running[ sanitize_key( $hook ) ] = time();
		self::beat( $hook, array(), true );
	}

	/**
	 * پایان موفق اجرای یک کران.
	 *
	 * @param string $hook نام هوک.
	 */
	public static function end_tick( string $hook ): void {
		$hook = sanitize_key( $hook );
		unset( self::$running[ $hook ] );

		$data = self::data();
		if ( empty( $data['beats'][ $hook ]['running_since'] ) ) {
			return;
		}

		$started                                   = (int) $data['beats'][ $hook ]['running_since'];
		$data['beats'][ $hook ]['running_since']   = 0;
		$data['beats'][ $hook ]['done']            = time();
		$data['beats'][ $hook ]['duration']        = max( 0, time() - $started );
		unset( $data['beats'][ $hook ]['crashed'] );
		self::save( $data );
	}

	/**
	 * آیا همین درخواست در حال اجرای این کران است؟
	 *
	 * @param string $hook نام هوک.
	 * @return bool
	 */
	public static function is_running( string $hook ): bool {
		return ! empty( self::$running[ sanitize_key( $hook ) ] );
	}

	/**
	 * ثبت هندلر پایان برای گرفتن Fatal/تایم‌اوت.
	 */
	private static function register_shutdown(): void {
		if ( self::$shutdown_ready ) {
			return;
		}
		self::$shutdown_ready = true;
		register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
	}

	/**
	 * اگر درخواست با خطای مرگبار یا تایم‌اوت تمام شد، «شروع بدون پایان» را ثبت کن.
	 *
	 * در حالت عادی اجرا، end_tick علامت را پاک می‌کند و این متد کاری نمی‌کند.
	 */
	public static function on_shutdown(): void {
		if ( empty( self::$running ) ) {
			return;
		}

		$error = error_get_last();
		$fatal = $error && in_array(
			(int) $error['type'],
			array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ),
			true
		);
		$message = '';
		if ( $fatal ) {
			// پیام خطا در PHP 8 معمولاً Stack trace هم دارد؛ فقط خط اول و کوتاه لازم است.
			$raw = (string) preg_replace( '/\s+/', ' ', (string) $error['message'] );
			$cut = strpos( $raw, 'Stack trace:' );
			$raw = false !== $cut ? substr( $raw, 0, $cut ) : $raw;
			$raw = (string) preg_replace( '/ in \S+(?::\d+| on line \d+)\s*$/', '', $raw );
			$message = trim( mb_substr( $raw, 0, 200 ) );
			$message = sprintf( '%s (%s:%d)', $message, basename( (string) $error['file'] ), (int) $error['line'] );
		}

		$data = self::data();
		foreach ( self::$running as $hook => $started ) {
			$data['beats'][ $hook ]['crashed'] = array(
				'at'      => time(),
				'since'   => (int) $started,
				'fatal'   => (bool) $fatal,
				'message' => $message,
			);
			$data['beats'][ $hook ]['running_since'] = 0;
		}
		self::save( $data );

		if ( ! class_exists( 'GSO_Logger' ) ) {
			return;
		}
		foreach ( self::$running as $hook => $started ) {
			$meta  = self::watches()[ $hook ] ?? array( 'label' => $hook );
			$label = $meta['label'];
			GSO_Logger::log(
				'error',
				'health.cron_crashed',
				sprintf(
					'اجرای «%s» نیمه‌کاره متوقف شد%s؛ خودکارسازی ممکن است تا اجرای بعدی متوقف بماند.',
					$label,
					$fatal ? ' با خطای مرگبار: ' . $message : ' (بدون خطای ثبت‌شده؛ احتمال تایم‌اوت یا قطع درخواست)'
				),
				array( 'hook' => $hook, 'started' => (int) $started, 'fatal' => (bool) $fatal )
			);
		}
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
	 * زمان اجرای بعدی یک کران؛ در WP-Cron یا صف Action Scheduler.
	 *
	 * رویدادهای تک‌بارهٔ کمپین و صف، وقتی Action Scheduler نصب باشد، در جدول‌های
	 * خودش ثبت می‌شوند و در WP-Cron دیده نمی‌شوند؛ نادیده‌گرفتن این مورد باعث
	 * گزارش اشتباه «زمان‌بندی وجود ندارد» برای کمپین در حال اجرا می‌شد.
	 *
	 * @param string $hook نام هوک.
	 * @return int صفر اگر هیچ زمان‌بندی‌ای وجود نداشته باشد.
	 */
	public static function next_run( string $hook ): int {
		$next = wp_next_scheduled( $hook );
		if ( $next ) {
			return (int) $next;
		}
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( $hook, array(), 'gemini-site-operator' );
			if ( $next ) {
				return (int) $next;
			}
		}
		return 0;
	}

	/**
	 * ترمیم خودکار زمان‌بندی‌های ازدست‌رفته (حداکثر یک‌بار در هر ۱۰ دقیقه).
	 *
	 * کران‌ها فقط هنگام فعال‌سازی، ارتقای نسخه یا دکمهٔ «ترمیم زمان‌بندی» ثبت
	 * می‌شدند؛ اگر رکورد WP-Cron پاک می‌شد (پاک‌سازی کران توسط افزونهٔ دیگر،
	 * ناهم‌خوانی نسخه یا شکست نوشتن)، هیچ چیز آن را برنمی‌گرداند و خودکارسازی
	 * بی‌صدا متوقف می‌ماند. این متد در هر بارگذاری صفحه بررسی می‌کند و در صورت
	 * نبودِ هر کرانِ لازم، همهٔ زمان‌بندی‌ها را دوباره ثبت می‌کند.
	 */
	public static function maybe_repair(): void {
		if ( get_transient( self::REPAIR_LOCK ) ) {
			return;
		}
		set_transient( self::REPAIR_LOCK, 1, 10 * MINUTE_IN_SECONDS );

		$missing = array();
		foreach ( self::expected() as $hook ) {
			if ( 0 === self::next_run( $hook ) ) {
				$missing[] = $hook;
			}
		}
		if ( empty( $missing ) ) {
			return;
		}

		GSO_Install::schedule_events();
		GSO_Doctor::forget();

		$restored = array();
		foreach ( $missing as $hook ) {
			if ( self::next_run( $hook ) > 0 ) {
				$restored[] = $hook;
			}
		}

		GSO_Logger::log(
			$restored === $missing ? 'warning' : 'error',
			'health.cron_repaired',
			sprintf(
				'زمان‌بندی ثبت‌نشده دوباره زمان‌بندی شد: %s.',
				implode( ', ', $restored ? $restored : $missing )
			),
			array( 'missing' => $missing, 'restored' => $restored )
		);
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
			$beat          = (array) ( $data['beats'][ $hook ] ?? array() );
			$last          = (int) ( $beat['last'] ?? 0 );
			$runs          = (int) ( $beat['runs'] ?? 0 );
			$running_since = (int) ( $beat['running_since'] ?? 0 );
			$crashed       = (array) ( $beat['crashed'] ?? array() );
			$crashed_at    = (int) ( $crashed['at'] ?? 0 );
			$next          = self::next_run( $hook );
			$needed        = in_array( $hook, $expected, true );
			$age           = $last > 0 ? $now - $last : 0;
			$max_age       = (int) $meta['interval'] + (int) $meta['grace'];
			$stuck_after   = max( 10 * MINUTE_IN_SECONDS, (int) $meta['interval'] * 2 );
			$state         = 'idle';
			$message       = 'در وضعیت فعلی لازم نیست.';

			if ( $needed ) {
				if ( $crashed_at > 0 ) {
					$state   = 'fail';
					$message = sprintf(
						'اجرای قبلی شروع شد ولی تمام نشد (%s). خودکارسازی تا اجرای بعدی نیمه‌کاره می‌ماند.',
						! empty( $crashed['message'] ) ? (string) $crashed['message'] : 'خطای مرگبار یا تایم‌اوت بدون پیام'
					);
				} elseif ( $running_since > 0 && ( $now - $running_since ) > $stuck_after ) {
					$state   = 'fail';
					$message = sprintf(
						'اجرایی که %s پیش آغاز شد هنوز پایان ثبت نکرده است (قفل‌شدن یا تایم‌اوت).',
						human_time_diff( $running_since, $now )
					);
				} elseif ( ! $next ) {
					$state   = 'fail';
					$message = 'زمان‌بندی خودکار برای این کران ثبت نشده است.';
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
				'hook'            => $hook,
				'label'           => $meta['label'],
				'expected'        => $needed,
				'state'           => $state,
				'message'         => $message,
				'last'            => $last,
				'last_human'      => $last > 0 ? human_time_diff( $last, $now ) . ' پیش' : 'هرگز',
				'next'            => (int) $next,
				'next_human'      => $next ? human_time_diff( $now, (int) $next ) . ' دیگر' : '—',
				'runs'            => $runs,
				'crashed_at'      => $crashed_at,
				'crashed_message' => (string) ( $crashed['message'] ?? '' ),
				'running_since'   => $running_since > 0 && ( $now - $running_since ) > $stuck_after ? $running_since : 0,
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
		delete_transient( self::REPAIR_LOCK );
		delete_transient( 'gso_doctor_summary' );
	}
}
