<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کمپین ۳۰ روزهٔ خودکار: اسکن روزانه، اصلاح اولویت‌محور، راستی‌آزمایی چندمرحله‌ای
 * و معرفی دوبارهٔ هر بخش اصلاح‌شده به گوگل — بدون نیاز به اپراتور.
 *
 * اصول:
 * - عجله ندارد: سهمیهٔ روزانهٔ اصلاح، دسته‌های کوچک و فاصلهٔ زمانی بین مراحل.
 * - هر اصلاح تا «تأیید نهایی» حداقل دو بار (موارد حساس سه بار) بازبینی می‌شود.
 * - موردی که دوباره پیدا شود، چند بار و با پیشنهاد تازه اصلاح می‌شود؛ پس از سقف
 *   تلاش، به‌جای حلقهٔ بی‌پایان برای بازبینی انسانی نشانه‌گذاری می‌شود.
 * - فقط پس از تأیید، آدرس به صف Indexing API گوگل می‌رود.
 */
class GSO_Campaign {

	const STATE    = 'gso_campaign';
	const HOOK     = 'gso_campaign_tick';
	const LOCK     = 'gso_campaign_lock';
	const LOCK_TTL = 900;

	/**
	 * ثبت هوک‌ها.
	 */
	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'tick' ) );
		add_action( 'gso_issue_fixed', array( __CLASS__, 'on_issue_fixed' ), 10, 1 );
	}

	/**
	 * وضعیت کمپین.
	 *
	 * @return array
	 */
	public static function state(): array {
		$state = get_option( self::STATE, array() );
		$state = is_array( $state ) ? $state : array();
		return wp_parse_args(
			$state,
			array(
				'enabled'           => false,
				'status'            => 'idle',
				'started_at'        => 0,
				'completed_at'      => 0,
				'current_date'      => '',
				'day'               => 0,
				'days'              => 30,
				'fixed_total'       => 0,
				'verified_total'    => 0,
				'fixed_today'       => 0,
				'verified_today'    => 0,
				'last_tick'         => 0,
				'last_scan_date'    => '',
				'last_report'       => array(),
				'day_log'           => array(),
				'notes'             => array(),
			)
		);
	}

	/**
	 * ذخیرهٔ وضعیت.
	 *
	 * @param array $state وضعیت.
	 */
	private static function save( array $state ): void {
		update_option( self::STATE, $state, false );
	}

	/**
	 * آیا کمپین در حال اجراست؟
	 *
	 * @return bool
	 */
	public static function is_running(): bool {
		$state = self::state();
		return ! empty( $state['enabled'] ) && 'running' === $state['status'];
	}

	/**
	 * زمان‌بندی تیک بعدی.
	 *
	 * @param int $delay ثانیه.
	 */
	private static function schedule( int $delay = 120 ): void {
		GSO_Queue::schedule_event( self::HOOK, max( 30, $delay ) );
	}

	/**
	 * آغاز کمپین.
	 *
	 * @return array
	 */
	public static function start(): array {
		$state = self::state();

		$state['enabled']        = true;
		$state['status']         = 'running';
		$state['started_at']     = time();
		$state['completed_at']   = 0;
		$state['current_date']   = gso_gdate( 'Y-m-d' );
		$state['day']            = 1;
		$state['days']           = max( 7, min( 60, (int) GSO_Settings::get( 'campaign_days', 30 ) ) );
		$state['fixed_today']    = 0;
		$state['verified_today'] = 0;
		$state['last_tick']      = 0;
		$state['notes']          = array();

		// کمپین یعنی اجرای بدون اپراتور؛ سطح خودکارسازی روی «کامل» تنظیم می‌شود.
		GSO_Settings::update( array( 'automation_level' => 'full_auto', 'campaign_enabled' => true ) );

		self::add_day_log(
			$state,
			1,
			'started',
			sprintf( 'کمپین %d روزه آغاز شد؛ هر روز یک اسکن کامل و اصلاح اولویت‌محور انجام می‌شود.', $state['days'] )
		);
		self::save( $state );

		GSO_Logger::log(
			'info',
			'campaign.start',
			sprintf( 'کمپین خودکار %d روزه آغاز شد.', $state['days'] ),
			array( 'days' => $state['days'] )
		);

		if ( empty( GSO_Auditor::state()['active'] ) ) {
			GSO_Auditor::start();
		}
		self::schedule( 60 );

		return $state;
	}

	/**
	 * توقف موقت.
	 *
	 * @return array
	 */
	public static function pause(): array {
		$state           = self::state();
		$state['status'] = 'paused';
		self::save( $state );
		GSO_Logger::log( 'warning', 'campaign.pause', 'کمپین به‌طور موقت متوقف شد.' );
		return $state;
	}

	/**
	 * ادامه.
	 *
	 * @return array
	 */
	public static function resume(): array {
		$state = self::state();
		if ( empty( $state['enabled'] ) ) {
			return self::start();
		}
		$state['status'] = 'running';
		self::save( $state );
		self::schedule( 60 );
		GSO_Logger::log( 'info', 'campaign.resume', 'کمپین از سر گرفته شد.' );
		return $state;
	}

	/**
	 * پایان کامل و خاموش‌کردن.
	 *
	 * @return array
	 */
	public static function stop(): array {
		$state           = self::state();
		$state['enabled'] = false;
		$state['status']  = 'stopped';
		self::save( $state );
		GSO_Queue::unschedule_event( self::HOOK );
		GSO_Logger::log( 'warning', 'campaign.stop', 'کمپین خاموش شد.' );
		return $state;
	}

	/**
	 * افزودن یک رویداد به دفتر روز.
	 *
	 * @param array  $state وضعیت.
	 * @param int    $day   روز.
	 * @param string $event رویداد.
	 * @param string $text  متن.
	 */
	private static function add_day_log( array &$state, int $day, string $event, string $text ): void {
		$entry = array(
			'day'   => max( 1, $day ),
			'date'  => wp_date( 'Y-m-d H:i' ),
			'event' => sanitize_key( $event ),
			'text'  => sanitize_text_field( $text ),
		);
		$state['day_log'] = is_array( $state['day_log'] ) ? $state['day_log'] : array();
		$state['day_log'][] = $entry;
		if ( count( $state['day_log'] ) > 120 ) {
			$state['day_log'] = array_slice( $state['day_log'], -120 );
		}
	}

	/**
	 * شمارش‌های لازم برای برنامه‌ریزی.
	 *
	 * @return array
	 */
	public static function counts(): array {
		global $wpdb;
		$issues = GSO_Install::table( 'issues' );

		$open_auto = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status IN ('open','proposed') AND fix_type NOT IN ('','manual')",
				$issues
			)
		);
		$open_manual = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status IN ('open','proposed') AND fix_type IN ('','manual')",
				$issues
			)
		);
		$verifying = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE verify_state IN ('pending','retrying') AND status = 'fixed'",
				$issues
			)
		);
		$confirmed = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE verify_state = %s AND status = 'fixed'",
				$issues,
				'confirmed'
			)
		);
		$needs_review = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE verify_state = %s",
				$issues,
				'needs_review'
			)
		);
		$legacy = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status = 'fixed' AND verify_state = ''",
				$issues
			)
		);

		$queue = GSO_Queue::counts();
		$index = GSO_Indexer::counts();

		return array(
			'open_auto'    => $open_auto,
			'open_manual'  => $open_manual,
			'verifying'    => $verifying,
			'confirmed'    => $confirmed,
			'needs_review' => $needs_review,
			'legacy_fixed' => $legacy,
			'queue_pending' => (int) $queue['pending'],
			'index_pending' => (int) $index['pending'],
			'index_failed'  => (int) $index['failed'],
		);
	}

	/**
	 * خلاصهٔ کامل برای پیشخوان.
	 *
	 * @return array
	 */
	public static function summary(): array {
		$state = self::state();
		$counts = self::counts();
		$stats  = GSO_Issues::stats();

		$day   = max( 1, (int) $state['day'] );
		$days  = max( 1, (int) $state['days'] );
		$today = gso_gdate( 'Y-m-d' );
		$last  = (int) get_option( 'gso_last_scan', 0 );

		return array(
			'state'          => $state,
			'started'        => ! empty( $state['enabled'] ),
			'day'            => $day,
			'days'           => $days,
			'percent'        => (int) min( 100, round( ( $day / $days ) * 100 ) ),
			'health'         => GSO_Issues::health_score( $stats ),
			'stats'          => $stats,
			'counts'         => $counts,
			'scanned_today'  => $last > 0 && gso_gdate( 'Y-m-d', $last ) === $today,
			'last_scan'      => $last,
			'queue'          => GSO_Queue::counts(),
			'queue_state'    => GSO_Queue::state(),
			'index'          => GSO_Indexer::counts(),
			'index_enabled'  => (bool) GSO_Settings::get( 'google_index_enabled', false ),
			'index_ready'    => GSO_Indexer::has_credentials(),
			'index_email'    => GSO_Indexer::client_email(),
			'index_today'    => GSO_Indexer::sent_today(),
			'index_limit'    => GSO_Indexer::daily_limit(),
			'fix_today'      => (int) $state['fixed_today'],
			'fix_limit'      => max( 1, (int) GSO_Settings::get( 'campaign_daily_fix_limit', 25 ) ),
			'verify_today'   => (int) $state['verified_today'],
			'verify_passes'  => max( 2, (int) GSO_Settings::get( 'campaign_verify_passes', 2 ) ),
			'verify_delay'   => max( 1, (int) GSO_Settings::get( 'campaign_verify_delay', 15 ) ),
		);
	}

	/**
	 * پس از هر اصلاح موفق: ثبت برای راستی‌آزمایی چندمرحله‌ای.
	 *
	 * @param int $issue_id شناسه ایراد.
	 */
	public static function on_issue_fixed( int $issue_id ): void {
		$campaign = self::state();
		if ( empty( $campaign['enabled'] ) && ! (bool) GSO_Settings::get( 'google_index_enabled', false ) ) {
			return;
		}
		$issue = GSO_Issues::get( $issue_id );
		if ( ! $issue || 'fixed' !== $issue->status ) {
			return;
		}

		$payload = GSO_Issues::payload( $issue );
		$handler = (string) ( $payload['handler'] ?? $issue->fix_type );

		$sensitive = array( 'expand_content', 'add_cta', 'insert_h1', 'structure_product_content', 'insert_internal_links', 'insert_product_links', 'inject_schema', 'set_term_description', 'set_product_alt' );
		$passes    = max( 2, min( 5, (int) GSO_Settings::get( 'campaign_verify_passes', 2 ) ) );
		$required  = in_array( $handler, $sensitive, true ) ? max( 3, $passes ) : $passes;

		$prior     = (string) $issue->verify_state;
		$retrying  = in_array( $prior, array( 'retrying', 'pending' ), true );
		$recurred  = in_array( $prior, array( 'confirmed', 'needs_review' ), true );
		$required  = $retrying || $recurred ? max( 3, $required ) : $required;
		$fix_tries = (int) $issue->fix_attempts;
		$max_fixes = max( 1, min( 5, (int) GSO_Settings::get( 'campaign_max_fix_attempts', 3 ) ) );

		// موردی که قبلاً تأیید شده و در اسکن بعدی دوباره ظاهر شده، «مشکوک» است:
		// چند بار دیگر با دقت اصلاح می‌شود و پس از سقف، برای بازبینی کنار می‌رود.
		if ( $recurred ) {
			++$fix_tries;
			if ( $fix_tries >= $max_fixes ) {
				self::update_issue(
					$issue_id,
					array(
						'status'       => 'failed',
						'verify_state' => 'needs_review',
						'fix_attempts' => $fix_tries,
					)
				);
				GSO_Logger::log(
					'error',
					'campaign.flapping',
					sprintf( 'ایراد #%d پس از تأیید دوباره بازگشت و به سقف تلاش (%d) رسید؛ برای بازبینی انسانی کنار گذاشته شد.', $issue_id, $max_fixes ),
					array( 'issue_id' => $issue_id, 'handler' => $handler )
				);
				return;
			}
		}

		$delay = max( 1, (int) GSO_Settings::get( 'campaign_verify_delay', 15 ) ) * MINUTE_IN_SECONDS;

		self::update_issue(
			$issue_id,
			array(
				'verify_state'    => 'pending',
				'verify_attempts' => 0,
				'verify_required' => $required,
				'fix_attempts'    => $fix_tries,
				'verify_due_at'   => gso_gdate( 'Y-m-d H:i:s', time() + $delay ),
			)
		);

		$state = self::state();
		if ( ! empty( $state['enabled'] ) ) {
			++$state['fixed_today'];
			++$state['fixed_total'];
			self::save( $state );
		}

		GSO_Logger::log(
			'info',
			'campaign.verify_scheduled',
			sprintf( 'اصلاح #%d برای %d مرحله راستی‌آزمایی زمان‌بندی شد.', $issue_id, $required ),
			array( 'issue_id' => $issue_id, 'handler' => $handler, 'required' => $required )
		);
		self::schedule( 60 );
	}

	/**
	 * به‌روزرسانی فیلدهای راستی‌آزمایی یک ایراد.
	 *
	 * @param int   $issue_id شناسه.
	 * @param array $fields   فیلدها.
	 */
	private static function update_issue( int $issue_id, array $fields ): void {
		global $wpdb;
		$data    = array();
		$formats = array();
		foreach ( $fields as $key => $value ) {
			$data[ $key ] = $value;
			$formats[]    = in_array( $key, array( 'verify_attempts', 'verify_required', 'fix_attempts' ), true ) ? '%d' : '%s';
		}
		$wpdb->update( GSO_Install::table( 'issues' ), $data, array( 'id' => $issue_id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * اجرای یک تیک کمپین با قفل یکتا (جلوگیری از اجرای هم‌زمان دو تیک).
	 *
	 * @param bool $force نادیده‌گرفتن فاصلهٔ حداقل.
	 * @return array
	 */
	public static function tick( bool $force = false ): array {
		$state = self::state();
		$token = self::acquire_lock();
		if ( false === $token ) {
			return array(
				'skipped'   => true,
				'reason'    => 'locked',
				'day'       => (int) $state['day'],
				'scan'      => 'idle',
				'verified'  => 0,
				'reopened'  => 0,
				'escalated' => 0,
				'submitted' => 0,
				'enqueued'  => 0,
				'applied'   => 0,
				'open_auto' => 0,
				'shadow'    => 0,
				'status'    => $state['status'],
				'next_tick' => 0,
			);
		}

		try {
			return self::run_tick( $force );
		} finally {
			self::release_lock( $token );
		}
	}

	/**
	 * گرفتن قفل تیک کمپین (TTL پانزده دقیقه، با بازیابی قفل کهنه).
	 *
	 * @return string|false توکن مالکیت یا false.
	 */
	private static function acquire_lock() {
		$now      = time();
		$existing = get_option( self::LOCK );

		if ( is_array( $existing ) && ! empty( $existing['time'] ) && ( $now - (int) $existing['time'] ) < self::LOCK_TTL ) {
			return false;
		}
		if ( false !== $existing ) {
			delete_option( self::LOCK );
		}

		$token = wp_generate_password( 20, false, false );
		if ( ! add_option( self::LOCK, array( 'token' => $token, 'time' => $now ), '', false ) ) {
			return false;
		}

		return $token;
	}

	/**
	 * آزادکردن قفل فقط توسط مالک آن.
	 *
	 * @param string $token توکن.
	 */
	private static function release_lock( string $token ): void {
		$existing = get_option( self::LOCK );
		if ( is_array( $existing ) && ! empty( $existing['token'] ) && hash_equals( (string) $existing['token'], $token ) ) {
			delete_option( self::LOCK );
		}
	}

	/**
	 * بدنهٔ تیک کمپین.
	 *
	 * @param bool $force نادیده‌گرفتن فاصلهٔ حداقل.
	 * @return array
	 */
	private static function run_tick( bool $force = false ): array {
		$state  = self::state();
		$report = array(
			'skipped'    => false,
			'reason'     => '',
			'day'        => (int) $state['day'],
			'scan'       => 'idle',
			'verified'   => 0,
			'reopened'   => 0,
			'escalated'  => 0,
			'submitted'  => 0,
			'enqueued'   => 0,
			'applied'    => 0,
			'open_auto'  => 0,
			'shadow'     => 0,
			'status'     => $state['status'],
			'next_tick'  => 0,
		);

		if ( empty( $state['enabled'] ) || 'running' !== $state['status'] ) {
			$report['skipped'] = true;
			$report['reason']  = empty( $state['enabled'] ) ? 'disabled' : $state['status'];
			return $report;
		}

		$now = time();
		if ( ! $force && $state['last_tick'] > 0 && ( $now - (int) $state['last_tick'] ) < 60 ) {
			$report['skipped'] = true;
			$report['reason']  = 'throttled';
			self::schedule( 120 );
			return $report;
		}

		// گردش روز: شمارنده‌ها صفر و روز بر اساس تاریخ واقعی محاسبه می‌شود.
		$today = gso_gdate( 'Y-m-d' );
		if ( $state['current_date'] !== $today ) {
			$start_ts = (int) $state['started_at'];
			$elapsed  = max( 0, (int) floor( ( strtotime( $today . ' 00:00:00' ) - strtotime( gso_gdate( 'Y-m-d 00:00:00', $start_ts ) ) ) / DAY_IN_SECONDS ) );
			$state['day']            = min( (int) $state['days'], $elapsed + 1 );
			$state['current_date']   = $today;
			$state['fixed_today']    = 0;
			$state['verified_today'] = 0;
			self::add_day_log(
				$state,
				(int) $state['day'],
				'day_start',
				sprintf( 'روز %d از %d آغاز شد.', $state['day'], $state['days'] )
			);
			self::save( $state );
		}

		$state['last_tick'] = $now;
		self::save( $state );

		$shadow = (bool) GSO_Settings::get( 'shadow_mode', false );

		// ۱) راستی‌آزمایی موارد سررسیده (در حالت سایه اصلاحی اعمال نشده که بازبینی شود).
		if ( ! $shadow ) {
			$verify = self::verify_due( 5 );
			$report['verified']  = (int) $verify['confirmed'];
			$report['reopened']  = (int) $verify['reopened'];
			$report['escalated'] = (int) $verify['escalated'];

			// ۲) معرفی موارد تأییدشده به گوگل.
			$index = GSO_Indexer::submit_due( 20 );
			$report['submitted'] = (int) $index['sent'];
		}

		// ۳) وضعیت فعلی.
		$counts = self::counts();
		$report['open_auto'] = (int) $counts['open_auto'];

		// ۴) پایان: هیچ ایراد خودکار، راستی‌آزمایی باز، صف یا ارسال معلقی نمانده
		//    و اسکن کامل امروز انجام شده است.
		$scanned_today = (int) get_option( 'gso_last_scan', 0 ) > 0 && gso_gdate( 'Y-m-d', (int) get_option( 'gso_last_scan', 0 ) ) === $today;
		// اگر ارسال به گوگل خاموش یا بدون اعتبارنامه است، صف معرفی نباید مانع پایان کمپین شود.
		$index_blocking = GSO_Indexer::enabled() ? (int) $counts['index_pending'] : 0;
		// کمپین حداقل تا پایان بازهٔ تعیین‌شده (پیش‌فرض ۳۰ روز) زنده می‌ماند و هر روز
		// اسکن تازه می‌زند؛ پایان زودهنگام فقط وقتی است که بازه هم کامل شده باشد.
		$window_done = (int) $state['day'] >= (int) $state['days'];
		if ( $window_done && 0 === $counts['open_auto'] && 0 === $counts['verifying'] && 0 === (int) $counts['legacy_fixed'] && 0 === $counts['queue_pending'] && 0 === $index_blocking && $scanned_today ) {
			self::complete( $state, $counts );
			$report['status'] = 'completed';
			return $report;
		}

		// ۵) اسکن روزانه: بدون اسکن کامل، هیچ اصلاحی شروع نمی‌شود.
		$scan_state = GSO_Auditor::state();
		if ( ! empty( $scan_state['active'] ) ) {
			$report['scan'] = 'running';
			$state['last_report'] = $report;
			self::save( $state );
			self::schedule( 300 );
			$report['next_tick'] = 300;
			return $report;
		}

		$last_scan = (int) get_option( 'gso_last_scan', 0 );
		if ( $last_scan <= 0 || gso_gdate( 'Y-m-d', $last_scan ) !== $today ) {
			GSO_Auditor::start();
			$state  = self::state();
			self::add_day_log( $state, (int) $state['day'], 'scan_started', 'اسکن کامل روزانه آغاز شد؛ اصلاح‌ها پس از پایان اسکن شروع می‌شوند.' );
			$state['last_report'] = $report;
			self::save( $state );
			$report['scan']      = 'started';
			$report['next_tick'] = 120;
			self::schedule( 120 );
			return $report;
		}

		$report['scan'] = 'ready';

		// حالت سایه: اسکن و برنامه‌ریزی انجام می‌شود اما هیچ محتوایی تغییر نمی‌کند
		// و چیزی هم به گوگل ارسال نمی‌شود؛ فقط گزارش می‌دهد چه کاری انجام می‌شد.
		if ( $shadow ) {
			$state                = self::state();
			$state['last_report'] = $report;
			$state['notes']       = array(
				'shadow'       => true,
				'open_auto'    => (int) $counts['open_auto'],
				'open_manual'  => (int) $counts['open_manual'],
				'needs_review' => (int) $counts['needs_review'],
			);
			self::save( $state );
			$report['shadow']    = (int) $counts['open_auto'];
			$report['reason']    = 'shadow_mode';
			$report['next_tick'] = 1800;
			self::schedule( 1800 );
			GSO_Logger::log(
				'info',
				'campaign.shadow',
				sprintf( 'حالت سایه: %d ایراد خودکار آمادهٔ اصلاح و %d مورد دستی است؛ هیچ تغییری اعمال و هیچ آدرسی ارسال نشد.', (int) $counts['open_auto'], (int) $counts['open_manual'] ),
				$report
			);
			return $report;
		}

		// ۶) اصلاح‌های قدیمی (پیش از شروع کمپین) هم مرحله‌به‌مرحله بازبینی و به گوگل معرفی می‌شوند.
		self::queue_legacy_verifications( 3 );

		// ۷) سهمیهٔ روزانهٔ اصلاح.
		$limit_day = max( 1, (int) GSO_Settings::get( 'campaign_daily_fix_limit', 25 ) );
		$remaining = max( 0, $limit_day - (int) $state['fixed_today'] );
		if ( $remaining <= 0 ) {
			$report['reason'] = 'daily_limit';
			$state['last_report'] = $report;
			self::save( $state );
			self::schedule( 900 );
			$report['next_tick'] = 900;
			return $report;
		}

		// ۸) انتخاب اولویت‌محور و اصلاح در دسته‌های کوچک (بدون عجله).
		$batch = (int) GSO_Settings::get( 'queue_batch_size', 3 );
		$batch = max( 1, min( 5, $batch, $remaining ) );

		$candidates = self::next_issues( $batch * 2 );
		$enqueued   = 0;
		foreach ( $candidates as $issue ) {
			if ( $enqueued >= $batch ) {
				break;
			}
			if ( GSO_Queue::enqueue( (int) $issue->id, 'campaign' ) ) {
				++$enqueued;
			}
		}
		$report['enqueued'] = $enqueued;

		if ( $enqueued > 0 ) {
			$run = GSO_Queue::process( $batch );
			$report['applied'] = (int) $run['applied'];
			$state             = self::state();
			$state['last_report'] = $report;
			self::save( $state );
			GSO_Logger::log(
				'info',
				'campaign.tick',
				sprintf( 'کمپین روز %d: %d اصلاح، %d تأیید، %d بازگشایی، %d ارسال به گوگل.', $state['day'], $run['applied'], $report['verified'], $report['reopened'], $report['submitted'] ),
				$report
			);
			$next = ! empty( $run['remaining'] ) ? 180 : 600;
			self::schedule( $next );
			$report['next_tick'] = $next;
			return $report;
		}

		// هیچ مورد خودکارِ تازه‌ای نمانده است؛ فقط موارد دستی/بازبینی انسانی باقی می‌مانند.
		$state = self::state();
		$state['last_report'] = $report;
		$state['notes']       = array(
			'manual_open'  => (int) $counts['open_manual'],
			'needs_review' => (int) $counts['needs_review'],
		);
		self::save( $state );
		$report['reason'] = 'nothing_to_fix';
		self::schedule( 1800 );
		$report['next_tick'] = 1800;
		return $report;
	}

	/**
	 * پایان کمپین و ثبت گزارش نهایی.
	 *
	 * @param array $state  وضعیت.
	 * @param array $counts شمارش‌ها.
	 */
	private static function complete( array $state, array $counts ): void {
		$state['status']       = 'completed';
		$state['completed_at'] = time();
		self::add_day_log(
			$state,
			(int) $state['day'],
			'completed',
			sprintf(
				'کمپین کامل شد: هیچ ایراد خودکارِ باقی‌مانده‌ای نیست (موارد نیازمند داده/تصمیم انسانی: %d، بازبینی: %d).',
				(int) $counts['open_manual'],
				(int) $counts['needs_review']
			)
		);
		self::save( $state );
		GSO_Queue::unschedule_event( self::HOOK );
		GSO_Logger::log(
			'success',
			'campaign.complete',
			'کمپین خودکار کامل شد؛ همهٔ ایرادهای خودکار اصلاح و تأیید شدند.',
			$counts
		);
	}

	/**
	 * ایرادهای باز خودکار، به ترتیب اولویت.
	 *
	 * @param int $limit تعداد.
	 * @return array
	 */
	private static function next_issues( int $limit ): array {
		global $wpdb;
		$issues = GSO_Install::table( 'issues' );
		$queue  = GSO_Install::table( 'queue' );

		$limit = max( 1, min( 50, $limit ) );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT i.* FROM %i i
				 WHERE i.status IN ('open','proposed')
				   AND i.fix_type NOT IN ('','manual')
				   AND NOT EXISTS ( SELECT 1 FROM %i q WHERE q.issue_id = i.id AND q.status IN ('pending','running') )
				 ORDER BY CASE i.severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END,
				          CASE i.status WHEN 'proposed' THEN 0 ELSE 1 END,
				          i.fix_attempts ASC,
				          i.id ASC
				 LIMIT %d",
				$issues,
				$queue,
				min( 150, max( $limit * 5, 20 ) )
			)
		);

		// اولویت واقعی: در هر سطح شدت، صفحه‌ای که ترافیک بیشتری دارد جلوتر می‌رود.
		if ( GSO_Gsc::priority_enabled() && count( $rows ) > 1 ) {
			$rank = array(
				'critical' => 0,
				'high'     => 1,
				'medium'   => 2,
				'low'      => 3,
			);
			$scores = array();
			foreach ( $rows as $row ) {
				$scores[ (int) $row->id ] = GSO_Gsc::score_object( (string) $row->object_type, (int) $row->object_id );
			}

			usort(
				$rows,
				static function ( $a, $b ) use ( $rank, $scores ) {
					$ra = $rank[ (string) $a->severity ] ?? 3;
					$rb = $rank[ (string) $b->severity ] ?? 3;
					if ( $ra !== $rb ) {
						return $ra <=> $rb;
					}

					$sa = (float) ( $scores[ (int) $a->id ] ?? 0 );
					$sb = (float) ( $scores[ (int) $b->id ] ?? 0 );
					if ( $sa !== $sb ) {
						return $sb <=> $sa;
					}

					return (int) $a->id <=> (int) $b->id;
				}
			);
		}

		return array_slice( $rows, 0, $limit );
	}

	/**
	 * افزودن اصلاح‌های قدیمیِ بدون راستی‌آزمایی به صف بازبینی، به‌صورت پله‌ای.
	 *
	 * @param int $limit تعداد در هر تیک.
	 */
	private static function queue_legacy_verifications( int $limit = 3 ): void {
		global $wpdb;
		$table = GSO_Install::table( 'issues' );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id FROM %i WHERE status = 'fixed' AND verify_state = '' ORDER BY updated_at ASC LIMIT %d",
				$table,
				max( 1, min( 10, $limit ) )
			)
		);
		if ( empty( $rows ) ) {
			return;
		}

		$passes = max( 2, min( 5, (int) GSO_Settings::get( 'campaign_verify_passes', 2 ) ) );
		$delay  = max( 1, (int) GSO_Settings::get( 'campaign_verify_delay', 15 ) ) * MINUTE_IN_SECONDS;
		$due    = gso_gdate( 'Y-m-d H:i:s', time() + $delay );

		foreach ( $rows as $row ) {
			self::update_issue(
				(int) $row->id,
				array(
					'verify_state'    => 'pending',
					'verify_attempts' => 0,
					'verify_required' => $passes,
					'verify_due_at'   => $due,
				)
			);
		}

		GSO_Logger::log(
			'info',
			'campaign.legacy_verify',
			sprintf( '%d اصلاح قدیمی برای راستی‌آزمایی و معرفی دوباره به گوگل زمان‌بندی شد.', count( $rows ) )
		);
	}

	/**
	 * پردازش راستی‌آزمایی‌های سررسیده.
	 *
	 * @param int $limit تعداد.
	 * @return array
	 */
	private static function verify_due( int $limit = 5 ): array {
		global $wpdb;
		$report = array( 'checked' => 0, 'confirmed' => 0, 'reopened' => 0, 'escalated' => 0, 'waiting' => 0 );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE verify_state = 'pending' AND status = 'fixed'
				   AND verify_due_at IS NOT NULL AND verify_due_at <= %s
				 ORDER BY verify_due_at ASC LIMIT %d",
				GSO_Install::table( 'issues' ),
				current_time( 'mysql' ),
				max( 1, min( 20, $limit ) )
			)
		);

		foreach ( $rows as $issue ) {
			++$report['checked'];
			$result = self::verify_issue( $issue );
			if ( isset( $report[ $result ] ) ) {
				++$report[ $result ];
			}
		}

		if ( $report['checked'] > 0 ) {
			$state = self::state();
			$state['verified_today'] += (int) $report['confirmed'];
			$state['verified_total'] += (int) $report['confirmed'];
			self::save( $state );
		}

		return $report;
	}

	/**
	 * یک مرحله راستی‌آزمایی برای یک ایراد.
	 *
	 * @param object $issue ردیف ایراد.
	 * @return string confirmed|reopened|escalated|waiting
	 */
	private static function verify_issue( object $issue ): string {
		$issue_id = (int) $issue->id;

		self::reaudit( $issue );
		$fresh = GSO_Issues::get( $issue_id );
		if ( ! $fresh ) {
			return 'waiting';
		}

		$attempts = (int) $fresh->verify_attempts + 1;

		if ( 'fixed' === $fresh->status ) {
			$required = max( 2, (int) $fresh->verify_required );
			if ( $attempts >= $required ) {
				self::update_issue(
					$issue_id,
					array(
						'verify_state'    => 'confirmed',
						'verify_attempts' => $attempts,
						'verify_due_at'   => null,
					)
				);
				GSO_Indexer::enqueue_object( (string) $fresh->object_type, (int) $fresh->object_id, $issue_id, 'fix_confirmed' );
				GSO_Logger::log(
					'success',
					'campaign.verify_confirmed',
					sprintf( 'اصلاح #%d پس از %d مرحله تأیید شد و برای معرفی دوباره به گوگل در صف قرار گرفت.', $issue_id, $attempts ),
					array( 'issue_id' => $issue_id )
				);
				return 'confirmed';
			}

			$base  = max( 1, (int) GSO_Settings::get( 'campaign_verify_delay', 15 ) ) * MINUTE_IN_SECONDS;
			$delay = $base * max( 1, $attempts );
			self::update_issue(
				$issue_id,
				array(
					'verify_attempts' => $attempts,
					'verify_due_at'   => gso_gdate( 'Y-m-d H:i:s', time() + $delay ),
				)
			);
			return 'waiting';
		}

		// ایراد دوباره پیدا شد: اصلاح پایدار نبوده است.
		$fix_attempts = (int) $fresh->fix_attempts + 1;
		$max_fixes    = max( 1, min( 5, (int) GSO_Settings::get( 'campaign_max_fix_attempts', 3 ) ) );

		if ( $fix_attempts >= $max_fixes ) {
			self::update_issue(
				$issue_id,
				array(
					'status'          => 'failed',
					'verify_state'    => 'needs_review',
					'verify_attempts' => $attempts,
					'fix_attempts'    => $fix_attempts,
					'verify_due_at'   => null,
				)
			);
			GSO_Logger::log(
				'error',
				'campaign.needs_review',
				sprintf( 'ایراد #%d پس از %d تلاش هنوز دیده می‌شود؛ برای بازبینی دقیق کنار گذاشته شد تا حلقهٔ بی‌پایان نسازد.', $issue_id, $fix_attempts ),
				array( 'issue_id' => $issue_id, 'object' => $fresh->object_type . ':' . $fresh->object_id )
			);
			return 'escalated';
		}

		// payload تازه: برای هندلرهای هوش مصنوعی پیشنهاد قبلی دور ریخته می‌شود
		// تا این بار با پرامپت و دمای متفاوت تولید شود.
		$payload = GSO_Issues::payload( $fresh );
		$handler = (string) ( $payload['handler'] ?? $fresh->fix_type );
		$ai      = in_array( $handler, array( 'expand_content', 'add_cta', 'insert_h1', 'structure_product_content', 'insert_internal_links', 'insert_product_links', 'set_term_description', 'set_product_alt' ), true );
		if ( $ai ) {
			GSO_Issues::save_payload( $issue_id, array(), false );
		}
		GSO_Issues::set_status( $issue_id, 'open' );
		self::update_issue(
			$issue_id,
			array(
				'verify_state'    => 'retrying',
				'verify_attempts' => 0,
				'fix_attempts'    => $fix_attempts,
				'verify_due_at'   => null,
			)
		);
		GSO_Queue::enqueue( $issue_id, 'campaign' );
		GSO_Logger::log(
			'warning',
			'campaign.reopened',
			sprintf( 'ایراد #%d پس از اصلاح دوباره ظاهر شد؛ تلاش %d با پیشنهاد تازه آغاز شد.', $issue_id, $fix_attempts ),
			array( 'issue_id' => $issue_id, 'handler' => $handler )
		);
		return 'reopened';
	}

	/**
	 * اجرای مجدد ممیزی روی همان شیء تا نتیجهٔ واقعی سنجیده شود.
	 *
	 * @param object $issue ردیف ایراد.
	 */
	private static function reaudit( object $issue ): void {
		$type = (string) $issue->object_type;
		$id   = (int) $issue->object_id;
		if ( $id < 1 || in_array( $type, array( 'site', 'menu' ), true ) ) {
			return;
		}

		try {
			if ( 'term' === $type ) {
				GSO_Auditor::audit_term( $id );
			} elseif ( 'attachment' === $type ) {
				GSO_Auditor::audit_attachment( $id );
			} elseif ( 'product_variation' === $type && method_exists( 'GSO_Auditor', 'audit_variation' ) ) {
				GSO_Auditor::audit_variation( $id );
			} else {
				GSO_Auditor::audit_post( $id );
			}
		} catch ( Throwable $e ) {
			GSO_Logger::log( 'error', 'campaign.reaudit', 'بازبینی خودکار شیء ناموفق بود: ' . $e->getMessage(), array( 'issue_id' => (int) $issue->id ) );
		}
	}

	/**
	 * اقلام در انتظار راستی‌آزمایی برای نمایش.
	 *
	 * @param int $limit تعداد.
	 * @return array
	 */
	public static function pending_verifications( int $limit = 25 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM %i WHERE verify_state IN ('pending','retrying','needs_review') ORDER BY verify_due_at ASC, id DESC LIMIT %d",
				GSO_Install::table( 'issues' ),
				max( 1, min( 100, $limit ) )
			)
		);
	}
}
