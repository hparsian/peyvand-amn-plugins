<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * پل اپراتور — REST API برای کار با سایت از بیرون.
 *
 * هدف: یک اپراتور بیرونی (مثلاً دستیار کدنویس) با یک «Application Password»
 * وردپرس به همین سایت وصل شود و همان کارهایی را انجام دهد که از پیشخوان
 * انجام می‌شود: خواندن وضعیت، فهرست و ویرایش نوشته‌ها، دیدن و اعمال اصلاح‌های
 * اپراتور، شروع اسکن، تازه‌سازی Search Console و پیشنهاد لینک داخلی.
 *
 * قواعد امنیتی (عمدی و غیرقابل تنظیم):
 *  - احراز هویت فقط با Application Password خود وردپرس؛ هیچ کلید اختصاصی در
 *    کد یا دیتابیس ذخیره نمی‌شود. با حذف آن رمز از پروفایل، دسترسی قطع می‌شود.
 *  - فقط کاربری با کاپابیلیتی manage_options.
 *  - تا وقتی «پل اپراتور» در تنظیمات روشن نشود، هیچ مسیری ثبت نمی‌شود.
 *  - فقط HTTPS.
 *  - هیچ اجرای کد دلخواه، نصب افزونه یا تغییر کاربر/تنظیمات حساس وجود ندارد.
 *  - هر نوشتن با GSO_Logger ثبت می‌شود (کاربر، مسیر، شناسهٔ شیء).
 */
class GSO_Bridge {

	const NS = 'gso/v1';

	/**
	 * ثبت مسیرها.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * آیا پل روشن است؟
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) GSO_Settings::get( 'bridge_enabled', false );
	}

	/**
	 * ثبت مسیرهای REST.
	 */
	public static function routes(): void {
		if ( ! self::enabled() ) {
			return;
		}

		$read  = array( __CLASS__, 'authorize' );
		$write = array( __CLASS__, 'authorize' );

		register_rest_route(
			self::NS,
			'/bridge/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => $read,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/posts',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'posts_index' ),
					'permission_callback' => $read,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'post_create' ),
					'permission_callback' => $write,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/posts/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'post_get' ),
					'permission_callback' => $read,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'post_update' ),
					'permission_callback' => $write,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/posts/(?P<id>\d+)/links',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'post_links' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/issues',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'issues_index' ),
				'permission_callback' => $read,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/issues/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'issue_preview' ),
				'permission_callback' => $read,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/issues/(?P<id>\d+)/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'issue_apply' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/scan',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'scan_state' ),
					'permission_callback' => $read,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'scan_start' ),
					'permission_callback' => $write,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/scan/tick',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'scan_tick' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/gsc',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'gsc_cached' ),
					'permission_callback' => $read,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'gsc_refresh' ),
					'permission_callback' => $write,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/log',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'log_index' ),
				'permission_callback' => $read,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/queue',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'queue_index' ),
					'permission_callback' => $read,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'queue_resume' ),
					'permission_callback' => $write,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/queue/run',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'queue_run' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/gemini/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'gemini_test' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/cache/purge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'cache_purge' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/posts/(?P<id>\d+)/robots',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'post_robots' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/terms',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'terms_index' ),
				'permission_callback' => $read,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/terms/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'term_update' ),
				'permission_callback' => $write,
			)
		);

		register_rest_route(
			self::NS,
			'/bridge/redirects',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'redirects_index' ),
					'permission_callback' => $read,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'redirects_save' ),
					'permission_callback' => $write,
				),
			)
		);
	}

	/**
	 * دروازهٔ دسترسی.
	 *
	 * @return true|WP_Error
	 */
	public static function authorize() {
		if ( ! self::enabled() ) {
			return new WP_Error( 'gso_bridge_off', 'پل اپراتور در تنظیمات افزونه روشن نیست.', array( 'status' => 403 ) );
		}

		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'gso_bridge_auth', 'برای این مسیر باید با Application Password یک کاربر مدیر وارد شوید.', array( 'status' => 401 ) );
		}

		if ( ! is_ssl() && 0 !== stripos( (string) home_url(), 'https://' ) ) {
			return new WP_Error( 'gso_bridge_https', 'پل اپراتور فقط روی HTTPS کار می‌کند.', array( 'status' => 403 ) );
		}

		return true;
	}

	/* ─── خواندن ──────────────────────────────────────────────────────── */

	/**
	 * وضعیت کلی سایت و افزونه‌ها.
	 *
	 * @return array
	 */
	public static function status(): array {
		$metrics = GSO_Gsc::cached_metrics();
		$scan    = GSO_Auditor::progress_info();
		$queue   = array(
			'state'  => GSO_Queue::state(),
			'counts' => GSO_Queue::counts(),
		);

		return array(
			'site'    => array(
				'name'      => (string) get_bloginfo( 'name' ),
				'home'      => (string) home_url( '/' ),
				'wp'        => (string) get_bloginfo( 'version' ),
				'php'       => PHP_VERSION,
				'ssl'       => is_ssl(),
				'timezone'  => (string) wp_timezone_string(),
				'gso'       => defined( 'GSO_VERSION' ) ? GSO_VERSION : '',
				'plugins'   => self::active_plugins(),
			),
			'issues'  => GSO_Issues::stats(),
			'scan'    => $scan,
			'queue'   => $queue,
			'gsc'     => array(
				'enabled'     => GSO_Gsc::enabled(),
				'property'    => GSO_Gsc::property(),
				'fetched'     => (int) ( $metrics['fetched'] ?? 0 ),
				'start'       => (string) ( $metrics['start'] ?? '' ),
				'end'         => (string) ( $metrics['end'] ?? '' ),
				'totals'      => (array) ( $metrics['totals'] ?? array() ),
				'pages'       => count( (array) ( $metrics['rows'] ?? array() ) ),
				'error'       => (string) ( $metrics['error'] ?? '' ),
			),
			'logs'    => GSO_Logger::count(),
		);
	}

	/**
	 * فهرست نوشته‌ها/صفحه‌ها.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array
	 */
	public static function posts_index( WP_REST_Request $request ): array {
		$types = self::allowed_post_types();
		$type  = sanitize_key( (string) $request->get_param( 'type' ) );
		if ( '' === $type || ! in_array( $type, $types, true ) ) {
			$type = array_values( array_intersect( array( 'post', 'page' ), $types ) );
			$type = $type ? $type : $types;
		}

		$status = sanitize_key( (string) ( $request->get_param( 'status' ) ?: 'any' ) );
		if ( ! in_array( $status, array( 'any', 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) {
			$status = 'any';
		}

		$query = new WP_Query(
			array(
				'post_type'           => $type,
				'post_status'         => $status,
				's'                   => sanitize_text_field( (string) ( $request->get_param( 'search' ) ?: '' ) ),
				'posts_per_page'      => max( 1, min( 50, absint( $request->get_param( 'per_page' ) ?: 20 ) ) ),
				'paged'               => max( 1, absint( $request->get_param( 'page' ) ?: 1 ) ),
				'orderby'             => 'modified',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => false,
			)
		);

		$out = array();
		foreach ( $query->posts as $post ) {
			$out[] = self::post_summary( $post );
		}

		return array(
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
			'items' => $out,
		);
	}

	/**
	 * یک نوشتهٔ کامل.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function post_get( WP_REST_Request $request ) {
		$post = get_post( absint( $request['id'] ) );
		if ( ! $post ) {
			return new WP_Error( 'gso_bridge_post_missing', 'نوشته پیدا نشد.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'read_post', $post->ID ) ) {
			return new WP_Error( 'gso_bridge_cap', 'دسترسی به این نوشته ندارید.', array( 'status' => 403 ) );
		}

		$data               = self::post_summary( $post );
		$data['content']    = (string) $post->post_content;
		$data['excerpt']    = (string) $post->post_excerpt;
		$data['meta_title'] = GSO_SEO::get_title( $post->ID );
		$data['meta_desc']  = GSO_SEO::get_description( $post->ID );
		$data['has_schema'] = GSO_SEO::has_schema( $post->ID );
		$data['issues']     = self::issues_for_object( $post->ID );

		return $data;
	}

	/**
	 * ایرادهای باز یک نوشته را کوتاه برمی‌گرداند.
	 *
	 * @param int $post_id شناسه.
	 * @return array
	 */
	private static function issues_for_object( int $post_id ): array {
		$rows = GSO_Issues::query(
			array(
				'object_type' => 'post',
				'object_id'   => $post_id,
				'status'      => 'open_all',
				'limit'       => 50,
			)
		);

		return array_map( array( __CLASS__, 'map_issue' ), $rows );
	}

	/**
	 * فهرست ایرادها.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array
	 */
	public static function issues_index( WP_REST_Request $request ): array {
		$status = sanitize_key( (string) ( $request->get_param( 'status' ) ?: 'open_all' ) );
		$args   = array(
			'status'      => $status,
			'severity'    => sanitize_key( (string) ( $request->get_param( 'severity' ) ?: '' ) ),
			'issue_type'  => sanitize_key( (string) ( $request->get_param( 'issue_type' ) ?: '' ) ),
			'object_type' => sanitize_key( (string) ( $request->get_param( 'object_type' ) ?: '' ) ),
			'object_id'   => absint( $request->get_param( 'object_id' ) ?: 0 ),
			'search'      => sanitize_text_field( (string) ( $request->get_param( 'search' ) ?: '' ) ),
			'limit'       => max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 25 ) ) ),
			'offset'      => max( 0, absint( $request->get_param( 'offset' ) ?: 0 ) ),
			'orderby'     => 'priority',
		);

		$rows = GSO_Issues::query( $args );

		return array(
			'items' => array_map( array( __CLASS__, 'map_issue' ), $rows ),
			'count' => GSO_Issues::count( $args ),
			'stats' => GSO_Issues::stats(),
		);
	}

	/**
	 * پیش‌نمایش اصلاح یک ایراد.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function issue_preview( WP_REST_Request $request ) {
		$id     = absint( $request['id'] );
		$issue  = GSO_Issues::get( $id );
		if ( ! $issue ) {
			return new WP_Error( 'gso_bridge_issue_missing', 'ایراد پیدا نشد.', array( 'status' => 404 ) );
		}
		$preview = GSO_Fixer::preview( $id );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		return array(
			'issue'   => self::map_issue( $issue ),
			'preview' => $preview,
		);
	}

	/**
	 * وضعیت اسکن.
	 *
	 * @return array
	 */
	public static function scan_state(): array {
		return array(
			'state'    => GSO_Auditor::state(),
			'progress' => GSO_Auditor::progress_info(),
		);
	}

	/**
	 * دادهٔ ذخیره‌شدهٔ Search Console (بدون تماس شبکه‌ای).
	 *
	 * @return array
	 */
	public static function gsc_cached(): array {
		$metrics = GSO_Gsc::cached_metrics();

		$pages = array();
		foreach ( array_slice( array_values( (array) ( $metrics['rows'] ?? array() ) ), 0, 50 ) as $row ) {
			$pages[] = array(
				'url'         => (string) ( $row['url'] ?? '' ),
				'clicks'      => (int) ( $row['clicks'] ?? 0 ),
				'impressions' => (int) ( $row['impressions'] ?? 0 ),
				'ctr'         => (float) ( $row['ctr'] ?? 0 ),
				'position'    => (float) ( $row['position'] ?? 0 ),
			);
		}

		return array(
			'enabled'  => GSO_Gsc::enabled(),
			'property' => GSO_Gsc::property(),
			'fetched'  => (int) ( $metrics['fetched'] ?? 0 ),
			'start'    => (string) ( $metrics['start'] ?? '' ),
			'end'      => (string) ( $metrics['end'] ?? '' ),
			'totals'   => (array) ( $metrics['totals'] ?? array() ),
			'error'    => (string) ( $metrics['error'] ?? '' ),
			'pages'    => $pages,
			'index'    => GSO_Gsc::index_summary(),
		);
	}

	/**
	 * آخرین رخدادهای لاگ.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array
	 */
	public static function log_index( WP_REST_Request $request ): array {
		$rows = GSO_Logger::recent( max( 1, min( 100, absint( $request->get_param( 'limit' ) ?: 30 ) ) ) );

		return array( 'items' => array_map( array( __CLASS__, 'map_log' ), (array) $rows ) );
	}

	/* ─── نوشتن ───────────────────────────────────────────────────────── */

	/**
	 * ساخت نوشتهٔ تازه (پیش‌فرض: پیش‌نویس).
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function post_create( WP_REST_Request $request ) {
		$types = self::allowed_post_types();
		$type  = sanitize_key( (string) ( $request->get_param( 'type' ) ?: 'post' ) );
		if ( ! in_array( $type, $types, true ) ) {
			return new WP_Error( 'gso_bridge_type', 'نوع این نوشته مجاز نیست.', array( 'status' => 400 ) );
		}

		$title = sanitize_text_field( (string) $request->get_param( 'title' ) );
		if ( '' === $title ) {
			return new WP_Error( 'gso_bridge_title', 'عنوان الزامی است.', array( 'status' => 400 ) );
		}

		$status = self::safe_status( (string) $request->get_param( 'status' ), 'draft' );
		$args   = array(
			'post_type'    => $type,
			'post_status'  => $status,
			'post_title'   => $title,
			'post_content' => wp_kses_post( (string) ( $request->get_param( 'content' ) ?: '' ) ),
			'post_excerpt' => sanitize_textarea_field( (string) ( $request->get_param( 'excerpt' ) ?: '' ) ),
		);

		$post_id = wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		self::apply_meta( (int) $post_id, $request );
		self::record( 'bridge.post_create', sprintf( 'ساخت #%d از پل اپراتور', (int) $post_id ), array( 'post_id' => (int) $post_id, 'status' => $status ) );

		$post = get_post( (int) $post_id );

		return array(
			'id'     => (int) $post_id,
			'status' => $status,
			'link'   => $post ? (string) get_permalink( $post ) : '',
			'edit'   => (string) get_edit_post_link( (int) $post_id, 'raw' ),
		);
	}

	/**
	 * ویرایش نوشته: عنوان، محتوا، خلاصه، وضعیت، عنوان و توضیح متا.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function post_update( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$post    = get_post( $post_id );

		if ( ! $post ) {
			return new WP_Error( 'gso_bridge_post_missing', 'نوشته پیدا نشد.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'gso_bridge_cap', 'اجازهٔ ویرایش این نوشته را ندارید.', array( 'status' => 403 ) );
		}

		$args = array( 'ID' => $post_id );

		if ( null !== $request->get_param( 'title' ) ) {
			$args['post_title'] = sanitize_text_field( (string) $request->get_param( 'title' ) );
		}
		if ( null !== $request->get_param( 'content' ) ) {
			$args['post_content'] = wp_kses_post( (string) $request->get_param( 'content' ) );
		}
		if ( null !== $request->get_param( 'excerpt' ) ) {
			$args['post_excerpt'] = sanitize_textarea_field( (string) $request->get_param( 'excerpt' ) );
		}
		if ( null !== $request->get_param( 'status' ) ) {
			$args['post_status'] = self::safe_status( (string) $request->get_param( 'status' ), (string) $post->post_status );
		}

		if ( count( $args ) > 1 ) {
			$result = wp_update_post( wp_slash( $args ), true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		self::apply_meta( $post_id, $request );
		self::record( 'bridge.post_update', sprintf( 'ویرایش #%d از پل اپراتور', $post_id ), array( 'post_id' => $post_id, 'fields' => array_keys( $args ) ) );

		$fresh = get_post( $post_id );

		return array(
			'id'      => $post_id,
			'status'  => $fresh ? (string) $fresh->post_status : '',
			'link'    => $fresh ? (string) get_permalink( $fresh ) : '',
			'modified'=> $fresh ? (string) $fresh->post_modified_gmt : '',
		);
	}

	/**
	 * شروع اسکن کل سایت.
	 *
	 * @return array
	 */
	public static function scan_start(): array {
		$state = GSO_Auditor::start();
		if ( ! empty( $state['active'] ) ) {
			$state = GSO_Auditor::tick();
		}
		self::record( 'bridge.scan_start', 'اسکن کل سایت از پل اپراتور آغاز شد.', array( 'active' => ! empty( $state['active'] ) ) );

		return array( 'state' => $state );
	}

	/**
	 * اجرای تیک‌های اسکن از بیرون (برای وقتی که WP-Cron بسته است).
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array
	 */
	public static function scan_tick( WP_REST_Request $request ): array {
		$budget = max( 5, min( 20, absint( $request->get_param( 'seconds' ) ?: 20 ) ) );
		$state  = GSO_Auditor::state();
		if ( empty( $state['active'] ) ) {
			return array(
				'ticks'    => 0,
				'message'  => 'اسکن فعال نیست.',
				'state'    => $state,
				'progress' => GSO_Auditor::progress_info( $state ),
				'stats'    => GSO_Issues::stats(),
			);
		}

		$deadline = time() + $budget;
		$ticks    = 0;
		while ( time() < $deadline ) {
			$state = GSO_Auditor::tick();
			++$ticks;
			if ( empty( $state['active'] ) ) {
				break;
			}
		}

		self::record(
			'bridge.scan_tick',
			sprintf( '%d تیک اسکن از پل اپراتور اجرا شد.', $ticks ),
			array( 'ticks' => $ticks, 'processed' => (int) $state['processed'], 'active' => ! empty( $state['active'] ) )
		);

		return array(
			'ticks'    => $ticks,
			'state'    => $state,
			'progress' => GSO_Auditor::progress_info( $state ),
			'stats'    => GSO_Issues::stats(),
		);
	}

	/**
	 * تازه‌سازی Search Console.
	 *
	 * @return array|WP_Error
	 */
	public static function gsc_refresh() {
		if ( ! GSO_Gsc::enabled() ) {
			return new WP_Error( 'gso_bridge_gsc_off', 'اتصال Search Console روشن نیست یا اعتبارنامه ندارد.', array( 'status' => 400 ) );
		}

		$result = GSO_Gsc::refresh( true );
		self::record( 'bridge.gsc_refresh', 'تازه‌سازی Search Console از پل اپراتور.', $result );

		return $result;
	}

	/**
	 * اعمال اصلاح یک ایراد (با Snapshot و قابل بازگشت).
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function issue_apply( WP_REST_Request $request ) {
		$id     = absint( $request['id'] );
		$result = GSO_Fixer::apply( $id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::record( 'bridge.issue_apply', sprintf( 'اصلاح #%d از پل اپراتور اعمال شد.', $id ), (array) $result );

		return $result;
	}

	/**
	 * پیشنهاد لینک داخلی برای یک نوشته.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function post_links( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'gso_bridge_post_missing', 'نوشته پیدا نشد.', array( 'status' => 404 ) );
		}

		$links = GSO_Generator::internal_links( $post_id );
		if ( is_wp_error( $links ) ) {
			return $links;
		}

		self::record( 'bridge.links', sprintf( 'پیشنهاد لینک داخلی برای #%d', $post_id ), array( 'post_id' => $post_id, 'count' => count( (array) ( $links['links'] ?? array() ) ) ) );

		return $links;
	}

	/**
	 * وضعیت صف اصلاح.
	 *
	 * @return array
	 */
	public static function queue_index(): array {
		return array(
			'state'  => GSO_Queue::state(),
			'counts' => GSO_Queue::counts(),
			'rate'   => GSO_Limiter::status(),
			'key'    => array(
				'saved'   => '' !== GSO_Settings::api_key(),
				'problem' => GSO_Settings::api_key_problem(),
			),
		);
	}

	/**
	 * آزادکردن صف از حالت مکث.
	 *
	 * @return array
	 */
	public static function queue_resume(): array {
		$state = GSO_Queue::resume();
		self::record(
			'bridge.queue_resume',
			'صف اصلاح از پل اپراتور آزاد شد.',
			array( 'status' => (string) ( $state['status'] ?? '' ) )
		);

		return array(
			'message' => 'صف آزاد شد. برای اجرا مسیر queue/run را صدا بزنید.',
			'state'   => $state,
			'counts'  => GSO_Queue::counts(),
		);
	}

	/**
	 * اجرای یک دستهٔ صف.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array
	 */
	public static function queue_run( WP_REST_Request $request ): array {
		$max    = max( 0, min( 50, absint( $request->get_param( 'max' ) ?: 0 ) ) );
		$report = GSO_Queue::process( $max );

		self::record(
			'bridge.queue_run',
			'اجرای دستهٔ صف از پل اپراتور.',
			array(
				'max'       => $max,
				'processed' => (int) ( $report['processed'] ?? 0 ),
				'applied'   => (int) ( $report['applied'] ?? 0 ),
				'proposed'  => (int) ( $report['proposed'] ?? 0 ),
				'failed'    => (int) ( $report['failed'] ?? 0 ),
				'locked'    => ! empty( $report['locked'] ),
			)
		);

		return array(
			'report' => $report,
			'state'  => GSO_Queue::state(),
			'counts' => GSO_Queue::counts(),
			'rate'   => GSO_Limiter::status(),
		);
	}

	/**
	 * آزمایش کلید Gemini از راه پل.
	 *
	 * @return array|WP_Error
	 */
	public static function gemini_test() {
		$result = GSO_Gemini::test_connection();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::record( 'bridge.gemini_test', 'آزمایش اتصال Gemini از پل اپراتور.', array( 'model' => (string) ( $result['model'] ?? '' ) ) );

		return array(
			'model'   => (string) ( $result['model'] ?? '' ),
			'message' => (string) ( $result['message'] ?? '' ),
		);
	}

	/**
	 * پاک‌کردن کش صفحه (WP Rocket) و کش سئو.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array
	 */
	public static function cache_purge( WP_REST_Request $request ): array {
		$done  = array();
		$flush = (bool) filter_var( (string) $request->get_param( 'object_cache' ), FILTER_VALIDATE_BOOLEAN );

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$done[] = 'wp_rocket';
		} elseif ( has_action( 'after_rocket_clean_domain' ) || has_action( 'rocket_clean_domain' ) ) {
			do_action( 'rocket_clean_domain' );
			$done[] = 'wp_rocket_hook';
		}

		if ( function_exists( 'wp_cache_flush' ) && $flush ) {
			wp_cache_flush();
			$done[] = 'object_cache';
		}

		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			do_action( 'rank_math/sitemap/invalidate' );
			$done[] = 'rank_math';
		}

		self::record( 'bridge.cache_purge', 'پاک‌سازی کش از پل اپراتور.', array( 'done' => $done ) );

		if ( empty( $done ) ) {
			return array(
				'message' => 'افزونهٔ کشی روی سایت فعال نیست؛ کاری لازم نبود.',
				'done'    => $done,
			);
		}

		return array(
			'message' => 'کش پاک شد.',
			'done'    => $done,
		);
	}

	/**
	 * روشن/خاموش‌کردن noindex یک نوشته.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function post_robots( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'gso_bridge_post_missing', 'نوشته پیدا نشد.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'gso_bridge_cap', 'اجازهٔ ویرایش این نوشته را ندارید.', array( 'status' => 403 ) );
		}

		$raw = $request->get_param( 'noindex' );
		if ( null === $raw || '' === $raw ) {
			return new WP_Error( 'gso_bridge_robots', 'پارامتر noindex لازم است (true یا false).', array( 'status' => 400 ) );
		}
		$noindex = (bool) filter_var( (string) $raw, FILTER_VALIDATE_BOOLEAN );

		// Rank Math.
		$robots  = get_post_meta( $post_id, 'rank_math_robots', true );
		$robots  = is_array( $robots ) ? $robots : array();
		$robots  = array_values( array_filter( array_map( 'strval', $robots ) ) );
		$robots  = array_values( array_diff( $robots, array( 'index', 'noindex' ) ) );
		if ( $noindex ) {
			$robots[] = 'noindex';
		} else {
			$robots[] = 'index';
		}
		update_post_meta( $post_id, 'rank_math_robots', array_values( array_unique( $robots ) ) );

		// Yoast و AIOSEO (اگر نصب باشند).
		update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', $noindex ? '1' : '0' );
		update_post_meta( $post_id, '_aioseo_robots_noindex', $noindex ? '1' : '0' );

		self::record(
			'bridge.robots',
			sprintf( 'noindex برای #%d %s شد.', $post_id, $noindex ? 'روشن' : 'خاموش' ),
			array( 'post_id' => $post_id, 'noindex' => $noindex )
		);

		return array(
			'id'      => $post_id,
			'noindex' => $noindex,
			'robots'  => array_values( array_unique( $robots ) ),
		);
	}

	/**
	 * فهرست دسته‌ها/تاکسونومی‌ها با توضیح متای فعلی.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array
	 */
	public static function terms_index( WP_REST_Request $request ): array {
		$taxonomy = sanitize_key( (string) ( $request->get_param( 'taxonomy' ) ?: 'category' ) );
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array( 'taxonomy' => $taxonomy, 'terms' => array() );
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => 500,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) ) {
			return array( 'taxonomy' => $taxonomy, 'terms' => array() );
		}

		$out = array();
		foreach ( $terms as $term ) {
			$link  = get_term_link( $term );
			$out[] = array(
				'id'               => (int) $term->term_id,
				'name'             => (string) $term->name,
				'slug'             => (string) $term->slug,
				'count'            => (int) $term->count,
				'link'             => is_wp_error( $link ) ? '' : (string) $link,
				'meta_description' => trim( (string) get_term_meta( $term->term_id, GSO_SEO::FALLBACK_DESC, true ) ),
				'term_description' => trim( wp_strip_all_tags( (string) $term->description ) ),
			);
		}

		return array( 'taxonomy' => $taxonomy, 'terms' => $out );
	}

	/**
	 * نوشتن توضیح متای یک دسته (بدون تغییر متن دیده‌شدهٔ صفحه).
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function term_update( WP_REST_Request $request ) {
		$term_id = absint( $request['id'] );
		$term    = get_term( $term_id );

		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'gso_bridge_term_missing', 'دسته پیدا نشد.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'manage_categories' ) ) {
			return new WP_Error( 'gso_bridge_cap', 'اجازهٔ ویرایش دسته را ندارید.', array( 'status' => 403 ) );
		}

		$desc = $request->get_param( 'meta_description' );
		if ( null === $desc ) {
			return new WP_Error( 'gso_bridge_term_meta', 'پارامتر meta_description لازم است.', array( 'status' => 400 ) );
		}

		$desc = trim( sanitize_textarea_field( (string) $desc ) );
		update_term_meta( $term_id, GSO_SEO::write_key( 'desc' ), $desc );
		update_term_meta( $term_id, GSO_SEO::FALLBACK_DESC, $desc );

		self::record( 'bridge.term_update', sprintf( 'توضیح متای دسته #%d نوشته شد.', $term_id ), array( 'term_id' => $term_id ) );

		$link = get_term_link( $term );

		return array(
			'id'               => $term_id,
			'meta_description' => $desc,
			'link'             => is_wp_error( $link ) ? '' : (string) $link,
		);
	}

	/**
	 * فهرست تغییرمسیرها.
	 *
	 * @return array
	 */
	public static function redirects_index(): array {
		return array( 'redirects' => GSO_Redirects::all() );
	}

	/**
	 * افزودن، جایگزینی یا حذف یک تغییرمسیر.
	 *
	 * @param WP_REST_Request $request درخواست.
	 * @return array|WP_Error
	 */
	public static function redirects_save( WP_REST_Request $request ) {
		$from = (string) $request->get_param( 'from' );
		$to   = (string) $request->get_param( 'to' );

		if ( '' === trim( $from ) ) {
			return new WP_Error( 'gso_bridge_redirect', 'پارامتر from لازم است.', array( 'status' => 400 ) );
		}

		if ( (bool) filter_var( (string) $request->get_param( 'remove' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$ok = GSO_Redirects::remove( $from );
			self::record( 'bridge.redirect_remove', sprintf( 'تغییرمسیر %s حذف شد.', $from ), array( 'from' => $from, 'ok' => $ok ) );
			return array( 'removed' => $ok, 'redirects' => GSO_Redirects::all() );
		}

		if ( '' === trim( $to ) ) {
			return new WP_Error( 'gso_bridge_redirect', 'هدف تغییرمسیر خالی است.', array( 'status' => 400 ) );
		}

		$path = GSO_Redirects::set( $from, $to );
		self::record( 'bridge.redirect', sprintf( 'تغییرمسیر ۳۰۱ از %s به %s.', $path, $to ), array( 'from' => $path, 'to' => $to ) );

		return array(
			'from'      => $path,
			'to'        => $to,
			'code'      => 301,
			'redirects' => GSO_Redirects::all(),
		);
	}

	/* ─── ابزارهای درونی ───────────────────────────────────────────────── */

	/**
	 * نوشتن عنوان/توضیح متا اگر در درخواست آمده باشد.
	 *
	 * @param int             $post_id شناسه.
	 * @param WP_REST_Request $request درخواست.
	 */
	private static function apply_meta( int $post_id, WP_REST_Request $request ): void {
		if ( null !== $request->get_param( 'meta_title' ) ) {
			GSO_SEO::set_title( $post_id, (string) $request->get_param( 'meta_title' ) );
		}
		if ( null !== $request->get_param( 'meta_description' ) ) {
			GSO_SEO::set_description( $post_id, (string) $request->get_param( 'meta_description' ) );
		}
	}

	/**
	 * ثبت رخداد پل در لاگ اپراتور.
	 *
	 * @param string $action  نام رخداد.
	 * @param string $message پیام.
	 * @param array  $context داده.
	 */
	private static function record( string $action, string $message, array $context = array() ): void {
		$context['user_id'] = get_current_user_id();
		$context['via']     = 'rest_bridge';
		GSO_Logger::log( 'info', $action, $message, $context );
	}

	/**
	 * یک وضعیت مجاز.
	 *
	 * @param string $status   ورودی.
	 * @param string $fallback پیش‌فرض.
	 * @return string
	 */
	private static function safe_status( string $status, string $fallback ): string {
		$status = sanitize_key( $status );
		$allowed = array( 'draft', 'pending', 'publish', 'private', 'future' );

		return in_array( $status, $allowed, true ) ? $status : $fallback;
	}

	/**
	 * انواع نوشتهٔ مجاز برای این پل.
	 *
	 * @return array<int,string>
	 */
	private static function allowed_post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );

		return array_values( array_diff( array_keys( $types ), array( 'attachment' ) ) );
	}

	/**
	 * خلاصهٔ نمایشی یک نوشته.
	 *
	 * @param WP_Post $post نوشته.
	 * @return array
	 */
	private static function post_summary( WP_Post $post ): array {
		return array(
			'id'         => (int) $post->ID,
			'type'       => (string) $post->post_type,
			'status'     => (string) $post->post_status,
			'title'      => (string) get_the_title( $post ),
			'slug'       => (string) $post->post_name,
			'link'       => (string) get_permalink( $post ),
			'modified'   => (string) $post->post_modified_gmt,
			'meta_title' => GSO_SEO::get_title( $post->ID ),
			'meta_desc'  => GSO_SEO::get_description( $post->ID ),
			'words'      => GSO_Auditor::word_count( (string) $post->post_content ),
		);
	}

	/**
	 * نگاشت یک ایراد به آرایهٔ امن.
	 *
	 * @param object $issue ردیف جدول.
	 * @return array
	 */
	private static function map_issue( $issue ): array {
		$type = (string) ( $issue->object_type ?? 'post' );
		$id   = (int) ( $issue->object_id ?? 0 );

		return array(
			'id'          => (int) ( $issue->id ?? 0 ),
			'object_type' => $type,
			'object_id'   => $id,
			'url'         => GSO_Indexer::object_url( $type, $id ),
			'issue_type'  => (string) ( $issue->issue_type ?? '' ),
			'label'       => GSO_Issues::issue_label( (string) ( $issue->issue_type ?? '' ) ),
			'severity'    => (string) ( $issue->severity ?? '' ),
			'status'      => (string) ( $issue->status ?? '' ),
			'title'       => (string) ( $issue->title ?? '' ),
			'description' => (string) ( $issue->description ?? '' ),
			'suggestion'  => (string) ( $issue->suggestion ?? '' ),
			'fix_type'    => (string) ( $issue->fix_type ?? '' ),
			'created'     => (string) ( $issue->detected_at ?? '' ),
			'updated'     => (string) ( $issue->updated_at ?? '' ),
		);
	}

	/**
	 * نگاشت یک ردیف لاگ.
	 *
	 * @param object $row ردیف.
	 * @return array
	 */
	private static function map_log( $row ): array {
		return array(
			'id'      => (int) ( $row->id ?? 0 ),
			'time'    => (string) ( $row->created_at ?? '' ),
			'level'   => (string) ( $row->level ?? '' ),
			'action'  => (string) ( $row->action ?? '' ),
			'message' => (string) ( $row->message ?? '' ),
		);
	}

	/**
	 * فهرست افزونه‌های فعال با نسخه.
	 *
	 * @return array
	 */
	private static function active_plugins(): array {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$out = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			$path = WP_PLUGIN_DIR . '/' . $plugin;
			if ( ! file_exists( $path ) ) {
				continue;
			}
			$data = get_plugin_data( $path, false, false );
			$out[] = array(
				'file'    => (string) $plugin,
				'name'    => (string) ( $data['Name'] ?? $plugin ),
				'version' => (string) ( $data['Version'] ?? '' ),
			);
		}

		return $out;
	}
}
