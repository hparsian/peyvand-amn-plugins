<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * خروجی صفحات پیشخوان.
 */
trait GSO_Admin_Pages {

	/**
	 * بررسی دسترسی صفحه.
	 */
	private static function guard(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'دسترسی به این صفحه مجاز نیست.', 'gemini-site-operator' ) );
		}
	}

	/**
	 * نشان سطح بحران.
	 *
	 * @param string $severity سطح.
	 * @return string
	 */
	private static function severity_badge( string $severity ): string {
		$map = array(
			'critical' => array( 'بحرانی', 'gso-badge-critical' ),
			'high'     => array( 'مهم', 'gso-badge-high' ),
			'medium'   => array( 'متوسط', 'gso-badge-medium' ),
			'low'      => array( 'بهینه‌سازی', 'gso-badge-low' ),
		);
		$item = $map[ $severity ] ?? array( $severity, 'gso-badge-low' );
		return '<span class="gso-badge ' . esc_attr( $item[1] ) . '">' . esc_html( $item[0] ) . '</span>';
	}

	/**
	 * برچسب وضعیت صف.
	 *
	 * @param string $status وضعیت.
	 * @return string
	 */
	private static function queue_status_label( string $status ): string {
		$map = array(
			'idle'         => 'آماده',
			'running'      => 'در حال اجرا',
			'paused'       => 'متوقف‌شده',
			'paused_quota' => 'متوقف — سهمیه تمام شده',
			'cancelled'    => 'لغوشده',
		);
		return $map[ $status ] ?? $status;
	}

	/**
	 * برچسب وضعیت ایراد.
	 *
	 * @param string $status وضعیت.
	 * @return string
	 */
	private static function status_badge( string $status ): string {
		$map = array(
			'open'     => array( 'باز', 'gso-status-open' ),
			'proposed' => array( 'پیشنهاد آماده', 'gso-status-proposed' ),
			'fixed'    => array( 'اصلاح‌شده', 'gso-status-fixed' ),
			'ignored'  => array( 'نادیده', 'gso-status-ignored' ),
			'failed'   => array( 'ناموفق', 'gso-status-failed' ),
		);
		$item = $map[ $status ] ?? array( $status, '' );
		return '<span class="gso-status ' . esc_attr( $item[1] ) . '">' . esc_html( $item[0] ) . '</span>';
	}

	/* ------------------------------------------------------------------ */
	/* داشبورد                                                            */
	/* ------------------------------------------------------------------ */

	public static function render_dashboard(): void {
		self::guard();

		$stats   = GSO_Issues::stats();
		$score   = GSO_Issues::health_score( $stats );
		$scan    = GSO_Auditor::state();
		$queue   = GSO_Queue::counts();
		$logs    = GSO_Logger::recent( 8 );
		$snaps   = GSO_Snapshot::recent( 5 );
		$last    = (int) get_option( 'gso_last_scan', 0 );
		$has_key = '' !== GSO_Settings::api_key();
		?>
		<div class="wrap gso-wrap">
			<h1 class="gso-title"><span class="dashicons dashicons-superhero-alt"></span> اپراتور هوشمند سایت</h1>
			<?php self::print_notice(); ?>
			<?php self::render_update_card(); ?>
			<?php self::render_campaign_banner(); ?>
			<?php self::render_health_banner(); ?>

			<?php if ( ! $has_key ) : ?>
				<div class="notice notice-warning">
					<p>برای فعال‌شدن ابزارهای هوش مصنوعی، کلید Gemini API را در <a href="<?php echo esc_url( self::page_url( 'gso-settings' ) ); ?>">تنظیمات</a> وارد کنید. اسکن ساختاری بدون کلید هم کار می‌کند.</p>
				</div>
			<?php endif; ?>

			<div class="gso-grid gso-grid-4">
				<div class="gso-card gso-score-card">
					<div class="gso-score" style="--score: <?php echo esc_attr( (string) $score ); ?>">
						<span><?php echo esc_html( (string) $score ); ?></span>
					</div>
					<h2>امتیاز سلامت سایت</h2>
					<p class="gso-muted">بر پایه <?php echo esc_html( (string) $stats['total'] ); ?> ایراد ثبت‌شده</p>
				</div>
				<div class="gso-card">
					<h2>نواقص باز</h2>
					<ul class="gso-stat-list">
						<li><span class="gso-dot gso-dot-critical"></span> بحرانی <strong><?php echo esc_html( (string) $stats['critical'] ); ?></strong></li>
						<li><span class="gso-dot gso-dot-high"></span> مهم <strong><?php echo esc_html( (string) $stats['high'] ); ?></strong></li>
						<li><span class="gso-dot gso-dot-medium"></span> متوسط <strong><?php echo esc_html( (string) $stats['medium'] ); ?></strong></li>
						<li><span class="gso-dot gso-dot-low"></span> بهینه‌سازی <strong><?php echo esc_html( (string) $stats['low'] ); ?></strong></li>
						<li class="gso-muted">اصلاح‌شده تا امروز: <?php echo esc_html( (string) $stats['fixed'] ); ?></li>
					</ul>
				</div>
				<div class="gso-card">
					<h2>وضعیت اسکن</h2>
					<?php if ( ! empty( $scan['active'] ) ) : ?>
						<p><span class="gso-live-dot"></span> در حال اسکن — مرحله <strong class="gso-scan-phase"><?php echo esc_html( $scan['phase'] ); ?></strong></p>
						<div class="gso-progress" data-total="<?php echo esc_attr( (string) $scan['total'] ); ?>"><span style="width:<?php echo esc_attr( (string) GSO_Auditor::progress( $scan ) ); ?>%"></span></div>
						<p class="gso-muted">
							<span class="gso-scan-processed"><?php echo esc_html( (string) $scan['processed'] ); ?></span> از
							<span class="gso-scan-total"><?php echo esc_html( (string) $scan['total'] ); ?></span> مورد —
							سرعت <span class="gso-scan-speed"><?php echo esc_html( (string) GSO_Auditor::progress_info( $scan )['speed'] ); ?></span> آیتم/دقیقه —
							خطا <span class="gso-scan-errors"><?php echo esc_html( (string) $scan['errors'] ); ?></span> —
							پایان تقریبی <span class="gso-scan-eta"><?php echo esc_html( (string) GSO_Auditor::progress_info( $scan )['eta_minutes'] ); ?></span> دقیقه
						</p>
					<?php else : ?>
						<p>اسکن فعال نیست.</p>
						<p class="gso-muted">آخرین اسکن: <?php echo $last ? esc_html( human_time_diff( $last, time() ) . ' پیش' ) : 'هنوز اجرا نشده'; ?> — <span class="gso-scan-processed"><?php echo esc_html( (string) $scan['processed'] ); ?></span> مورد بررسی‌شده در آخرین اجرا</p>
					<?php endif; ?>
					<p class="gso-muted gso-scan-lastlog">آخرین رویداد: <?php echo esc_html( $logs ? $logs[0]->message : '—' ); ?></p>
					<div class="gso-actions">
						<button type="button" class="button button-primary" data-gso-task="scan_start">شروع اسکن کل سایت</button>
						<button type="button" class="button" data-gso-task="scan_stop">توقف</button>
					</div>
				</div>
				<?php
				$qstate = GSO_Queue::state();
				$rate   = GSO_Limiter::status();
				?>
				<div class="gso-card">
					<h2>صف و نظارت</h2>
					<p>وضعیت صف: <strong class="gso-queue-status" data-status="<?php echo esc_attr( $qstate['status'] ); ?>"><?php echo esc_html( self::queue_status_label( (string) $qstate['status'] ) ); ?></strong></p>
					<?php if ( ! empty( $qstate['resume_at'] ) ) : ?>
						<p class="gso-muted gso-queue-resume">از سرگیری خودکار: <?php echo esc_html( human_time_diff( time(), (int) $qstate['resume_at'] ) ); ?> دیگر</p>
					<?php endif; ?>
					<ul class="gso-stat-list">
						<li>در انتظار <strong class="gso-q-pending"><?php echo esc_html( (string) $queue['pending'] ); ?></strong></li>
						<li>در حال اجرا <strong class="gso-q-running"><?php echo esc_html( (string) $queue['running'] ); ?></strong></li>
						<li>ناموفق <strong class="gso-q-failed"><?php echo esc_html( (string) $queue['failed'] ); ?></strong></li>
						<li>کنارگذاشته <strong class="gso-q-skipped"><?php echo esc_html( (string) $queue['skipped'] ); ?></strong></li>
					</ul>
					<p class="gso-muted">سهمیه امروز: <span class="gso-daily-used"><?php echo esc_html( (string) $rate['daily_used'] ); ?></span>/<span class="gso-daily-limit"><?php echo esc_html( (string) ( $rate['daily_limit'] > 0 ? $rate['daily_limit'] : '∞' ) ); ?></span> درخواست — دقیقه جاری: <?php echo esc_html( (string) $rate['minute_used'] ); ?>/<?php echo esc_html( (string) $rate['minute_limit'] ); ?></p>
					<?php if ( ! empty( $rate['backoff_until'] ) ) : ?>
						<p class="gso-muted gso-backoff">Backoff سطح <?php echo esc_html( (string) $rate['backoff_level'] ); ?> — تلاش بعدی <?php echo esc_html( human_time_diff( time(), (int) $rate['backoff_until'] ) ); ?> دیگر</p>
					<?php endif; ?>
					<p class="gso-muted">مصرف توکن این ماه: <?php echo esc_html( number_format_i18n( GSO_Gemini::monthly_usage() ) ); ?></p>
					<div class="gso-actions">
						<button type="button" class="button" data-gso-task="queue_run">اجرای صف</button>
						<button type="button" class="button" data-gso-task="queue_pause">توقف موقت</button>
						<button type="button" class="button" data-gso-task="queue_resume">ادامه</button>
						<button type="button" class="button gso-danger" data-gso-task="queue_cancel" data-gso-confirm="اقلام در انتظار کنار گذاشته شوند؟">لغو صف</button>
						<button type="button" class="button" data-gso-task="queue_retry">تلاش مجدد ناموفق‌ها</button>
						<button type="button" class="button" data-gso-task="test_api">تست اتصال Gemini</button>
					</div>
				</div>
			</div>

			<div class="gso-grid gso-grid-2">
				<div class="gso-card">
					<h2>گزارش آخرین عملیات</h2>
					<table class="widefat striped gso-table">
						<thead><tr><th>زمان</th><th>رویداد</th><th>پیام</th></tr></thead>
						<tbody>
						<?php if ( empty( $logs ) ) : ?>
							<tr><td colspan="3" class="gso-muted">هنوز رویدادی ثبت نشده است.</td></tr>
						<?php else : ?>
							<?php foreach ( $logs as $log ) : ?>
								<tr>
									<td class="gso-nowrap"><?php echo esc_html( $log->created_at ); ?></td>
									<td><code><?php echo esc_html( $log->action ); ?></code></td>
									<td><?php echo esc_html( $log->message ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
						</tbody>
					</table>
					<p><a href="<?php echo esc_url( self::page_url( 'gso-logs' ) ); ?>">گزارش کامل</a></p>
				</div>
				<div class="gso-card">
					<h2>آخرین نسخه‌های پشتیبان</h2>
					<table class="widefat striped gso-table">
						<thead><tr><th>#</th><th>برچسب</th><th>تاریخ</th><th>بازگشت</th></tr></thead>
						<tbody>
						<?php if ( empty( $snaps ) ) : ?>
							<tr><td colspan="4" class="gso-muted">نسخه‌ای ثبت نشده است.</td></tr>
						<?php else : ?>
							<?php foreach ( $snaps as $snap ) : ?>
								<tr>
									<td><?php echo esc_html( (string) $snap->id ); ?></td>
									<td><?php echo esc_html( $snap->label ); ?></td>
									<td class="gso-nowrap"><?php echo esc_html( $snap->created_at ); ?></td>
									<td>
										<?php if ( empty( $snap->restored_at ) || '0000-00-00 00:00:00' === $snap->restored_at ) : ?>
											<button type="button" class="button button-small gso-danger" data-gso-task="rollback" data-snapshot="<?php echo esc_attr( (string) $snap->id ); ?>">بازگردانی</button>
										<?php else : ?>
											<span class="gso-muted">بازگردانی‌شده</span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* صف اصلاح                                                           */
	/* ------------------------------------------------------------------ */

	public static function render_queue(): void {
		self::guard();

		$severity    = isset( $_GET['severity'] ) ? sanitize_key( wp_unslash( $_GET['severity'] ) ) : '';
		$status      = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'open_all';
		$object_type = isset( $_GET['object_type'] ) ? sanitize_key( wp_unslash( $_GET['object_type'] ) ) : '';
		$search      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged       = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$per_page    = 20;

		$args = array(
			'status'      => $status,
			'severity'    => $severity,
			'object_type' => $object_type,
			'search'      => $search,
			'limit'       => $per_page,
			'offset'      => ( $paged - 1 ) * $per_page,
		);

		$issues = GSO_Issues::query( $args );
		$total  = GSO_Issues::count( $args );
		$pages  = max( 1, (int) ceil( $total / $per_page ) );
		?>
		<div class="wrap gso-wrap">
			<h1 class="gso-title">صف اصلاح و ویرایشگر اپراتور</h1>
			<?php self::print_notice(); ?>

			<form method="get" class="gso-filters">
				<input type="hidden" name="page" value="gso-queue">
				<select name="severity">
					<option value="">همه سطوح</option>
					<option value="critical" <?php selected( $severity, 'critical' ); ?>>بحرانی</option>
					<option value="high" <?php selected( $severity, 'high' ); ?>>مهم</option>
					<option value="medium" <?php selected( $severity, 'medium' ); ?>>متوسط</option>
					<option value="low" <?php selected( $severity, 'low' ); ?>>بهینه‌سازی</option>
				</select>
				<select name="status">
					<option value="open_all" <?php selected( $status, 'open_all' ); ?>>باز و پیشنهادی</option>
					<option value="open" <?php selected( $status, 'open' ); ?>>فقط باز</option>
					<option value="proposed" <?php selected( $status, 'proposed' ); ?>>پیشنهاد آماده</option>
					<option value="fixed" <?php selected( $status, 'fixed' ); ?>>اصلاح‌شده</option>
					<option value="ignored" <?php selected( $status, 'ignored' ); ?>>نادیده‌گرفته‌شده</option>
					<option value="failed" <?php selected( $status, 'failed' ); ?>>ناموفق</option>
				</select>
				<select name="object_type">
					<option value="">همه انواع</option>
					<?php foreach ( GSO_Settings::watched_post_types() as $type ) : ?>
						<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $object_type, $type ); ?>><?php echo esc_html( $type ); ?></option>
					<?php endforeach; ?>
					<option value="attachment" <?php selected( $object_type, 'attachment' ); ?>>attachment</option>
					<option value="term" <?php selected( $object_type, 'term' ); ?>>term</option>
					<option value="menu" <?php selected( $object_type, 'menu' ); ?>>menu</option>
					<option value="site" <?php selected( $object_type, 'site' ); ?>>site</option>
				</select>
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="جست‌وجو در عنوان/توضیح">
				<button type="submit" class="button">فیلتر</button>
			</form>

			<div class="gso-bulkbar">
				<label><input type="checkbox" id="gso-select-all"> انتخاب همه در این صفحه</label>
				<button type="button" class="button button-primary" data-gso-task="bulk_fix">اصلاح دسته‌ای انتخاب‌شده‌ها</button>
				<button type="button" class="button" data-gso-task="bulk_enqueue">افزودن انتخاب‌شده‌ها به صف</button>
				<button type="button" class="button" data-gso-task="bulk_filter" data-severity="<?php echo esc_attr( $severity ); ?>" data-status="<?php echo esc_attr( $status ); ?>">افزودن نتایج فیلتر به صف</button>
				<span class="gso-muted">تعداد: <?php echo esc_html( (string) $total ); ?></span>
			</div>

			<table class="widefat striped gso-table gso-queue-table">
				<thead>
					<tr>
						<th class="gso-col-check"></th>
						<th>سطح</th>
						<th>ایراد و مورد</th>
						<th>نوع</th>
						<th>وضعیت</th>
						<th>عملیات</th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $issues ) ) : ?>
					<tr><td colspan="6" class="gso-empty">موردی با این فیلترها پیدا نشد. اسکن را از داشبورد اجرا کنید.</td></tr>
				<?php else : ?>
					<?php foreach ( $issues as $issue ) : ?>
						<tr id="gso-issue-<?php echo esc_attr( (string) $issue->id ); ?>">
							<td><input type="checkbox" class="gso-issue-check" value="<?php echo esc_attr( (string) $issue->id ); ?>"></td>
							<td><?php echo self::severity_badge( $issue->severity ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
							<td>
								<strong><?php echo esc_html( $issue->title ); ?></strong>
								<div class="gso-desc"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( $issue->description ), 30 ) ); ?></div>
								<?php $edit = GSO_Issues::edit_link( (string) $issue->object_type, (int) $issue->object_id ); ?>
								<?php if ( $edit ) : ?>
									<a href="<?php echo esc_url( $edit ); ?>" target="_blank" rel="noopener noreferrer">ویرایش مورد ↗</a>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( GSO_Issues::issue_label( (string) $issue->issue_type ) ); ?></td>
							<td><?php echo self::status_badge( (string) $issue->status ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
							<td class="gso-row-actions">
								<button type="button" class="button button-small" data-gso-task="fix_preview" data-issue="<?php echo esc_attr( (string) $issue->id ); ?>">مقایسه قبل/بعد</button>
								<?php if ( 'fixed' !== $issue->status ) : ?>
									<button type="button" class="button button-small" data-gso-task="fix_prepare" data-issue="<?php echo esc_attr( (string) $issue->id ); ?>">پیشنهاد هوشمند</button>
									<button type="button" class="button button-small button-primary" data-gso-task="fix_apply" data-issue="<?php echo esc_attr( (string) $issue->id ); ?>">اعمال</button>
									<button type="button" class="button button-small" data-gso-task="issue_ignore" data-issue="<?php echo esc_attr( (string) $issue->id ); ?>">نادیده بگیر</button>
								<?php else : ?>
									<button type="button" class="button button-small" data-gso-task="issue_reopen" data-issue="<?php echo esc_attr( (string) $issue->id ); ?>">بازگشایی</button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%' ),
								'format'    => '',
								'current'   => $paged,
								'total'     => $pages,
								'prev_text' => '‹',
								'next_text' => '›',
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>

			<?php self::render_queue_status(); ?>
		</div>
		<?php self::render_modal(); ?>
		<?php
	}

	/**
	 * جدول اقلام صف.
	 */
	private static function render_queue_status(): void {
		$items  = GSO_Queue::recent( 15 );
		$state  = GSO_Queue::state();
		$counts = GSO_Queue::counts();
		$rate   = GSO_Limiter::status();
		?>
		<div class="gso-card gso-queue-control">
			<h2>کنترل صف پس‌زمینه</h2>
			<p>
				وضعیت: <strong class="gso-queue-status" data-status="<?php echo esc_attr( (string) $state['status'] ); ?>"><?php echo esc_html( self::queue_status_label( (string) $state['status'] ) ); ?></strong>
				<?php if ( ! empty( $state['resume_at'] ) ) : ?>
					<span class="gso-muted">— از سرگیری خودکار: <?php echo esc_html( human_time_diff( time(), (int) $state['resume_at'] ) ); ?> دیگر</span>
				<?php endif; ?>
			</p>
			<p class="gso-muted">
				در انتظار <?php echo esc_html( (string) $counts['pending'] ); ?> —
				در حال اجرا <?php echo esc_html( (string) $counts['running'] ); ?> —
				ناموفق <?php echo esc_html( (string) $counts['failed'] ); ?> —
				سهمیه امروز <?php echo esc_html( (string) $rate['daily_used'] ); ?>/<?php echo esc_html( (string) ( $rate['daily_limit'] > 0 ? $rate['daily_limit'] : '∞' ) ); ?>
			</p>
			<div class="gso-actions">
				<button type="button" class="button" data-gso-task="queue_run">اجرای صف</button>
				<button type="button" class="button" data-gso-task="queue_pause">توقف موقت</button>
				<button type="button" class="button" data-gso-task="queue_resume">ادامه</button>
				<button type="button" class="button gso-danger" data-gso-task="queue_cancel" data-gso-confirm="اقلام در انتظار کنار گذاشته شوند؟">لغو صف</button>
				<button type="button" class="button" data-gso-task="queue_retry">تلاش مجدد ناموفق‌ها</button>
			</div>
		</div>
		<h2 class="gso-section-title">آخرین اقلام صف</h2>
		<table class="widefat striped gso-table">
			<thead><tr><th>#</th><th>ایراد</th><th>نوع اجرا</th><th>وضعیت</th><th>تلاش</th><th>پیام</th></tr></thead>
			<tbody>
			<?php if ( empty( $items ) ) : ?>
				<tr><td colspan="6" class="gso-muted">صف خالی است.</td></tr>
			<?php else : ?>
				<?php foreach ( $items as $item ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $item->id ); ?></td>
						<td><?php echo esc_html( (string) ( $item->issue_title ?? ( '#' . $item->issue_id ) ) ); ?></td>
						<td><?php echo esc_html( 'auto' === $item->action ? 'خودکار' : 'دستی' ); ?></td>
						<td><?php echo esc_html( $item->status ); ?></td>
						<td><?php echo esc_html( (string) $item->attempts ); ?></td>
						<td><?php echo esc_html( (string) $item->message ); ?>
							<?php if ( in_array( $item->status, array( 'failed', 'skipped' ), true ) ) : ?>
								<button type="button" class="button button-small" data-gso-task="queue_retry_item" data-queue="<?php echo esc_attr( (string) $item->id ); ?>">تلاش مجدد</button>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* ابزارها                                                            */
	/* ------------------------------------------------------------------ */

	public static function render_tools(): void {
		self::guard();

		$rewrite = get_transient( 'gso_rewrite_' . get_current_user_id() );
		$links   = get_transient( 'gso_links_' . get_current_user_id() );
		$css     = (string) get_option( 'gso_custom_css', '' );
		?>
		<div class="wrap gso-wrap">
			<h1 class="gso-title">ابزارهای تولید و ویرایش اپراتور</h1>
			<?php self::print_notice(); ?>

			<div class="gso-grid gso-grid-2">
				<div class="gso-card">
					<h2>تولید محتوای تازه</h2>
					<form method="post">
						<?php wp_nonce_field( 'gso_tool_generate' ); ?>
						<input type="hidden" name="gso_action" value="tool_generate">
						<p><label>موضوع<br><input type="text" class="widefat" name="topic" required></label></p>
						<p class="gso-inline">
							<label>نوع
								<select name="post_type">
									<?php foreach ( GSO_Settings::watched_post_types() as $type ) : ?>
										<option value="<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $type ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<label>وضعیت
								<select name="status">
									<option value="draft">پیش‌نویس</option>
									<option value="pending">در انتظار بازبینی</option>
									<option value="publish">انتشار</option>
								</select>
							</label>
							<label>طول تقریبی (کلمه)
								<input type="number" name="length" value="900" min="300" max="4000" step="100">
							</label>
						</p>
						<p><label>لحن<br><input type="text" class="widefat" name="tone" value="حرفه‌ای، روشن و کاربردی"></label></p>
						<p><label>کلیدواژه‌های هدف<br><input type="text" class="widefat" name="keywords"></label></p>
						<p><label>دستورهای ویژه<br><textarea class="widefat" name="instructions" rows="3"></textarea></label></p>
						<p><button type="submit" class="button button-primary">تولید محتوا</button> <span class="gso-muted">با مدل عمیق انجام می‌شود.</span></p>
					</form>
				</div>

				<div class="gso-card">
					<h2>بازنویسی صفحه موجود</h2>
					<form method="post">
						<?php wp_nonce_field( 'gso_rewrite_prepare' ); ?>
						<input type="hidden" name="gso_action" value="rewrite_prepare">
						<p><label>شناسه نوشته/برگه<br><input type="number" class="small-text" name="post_id" min="1" required></label></p>
						<p><label>تمرکز
							<select name="focus">
								<option value="all">همه‌جانبه</option>
								<option value="seo">سئو</option>
								<option value="readability">خوانایی</option>
								<option value="expand">غنی‌سازی</option>
							</select>
						</label></p>
						<p><label>دستور اپراتور<br><textarea class="widefat" name="instructions" rows="3" placeholder="مثلاً: لحن رسمی‌تر، افزودن بخش پرسش‌های متداول"></textarea></label></p>
						<p><button type="submit" class="button button-primary">تولید پیش‌نمایش بازنویسی</button></p>
					</form>

					<?php if ( is_array( $rewrite ) && ! empty( $rewrite['proposal'] ) ) : ?>
						<hr>
						<h3>پیش‌نمایش بازنویسی «<?php echo esc_html( get_the_title( (int) $rewrite['post_id'] ) ); ?>»</h3>
						<p><strong>عنوان پیشنهادی:</strong> <?php echo esc_html( $rewrite['proposal']['title'] ); ?></p>
						<textarea class="widefat gso-code" rows="10" readonly><?php echo esc_textarea( $rewrite['proposal']['content'] ); ?></textarea>
						<form method="post" class="gso-mt">
							<?php wp_nonce_field( 'gso_rewrite_apply' ); ?>
							<input type="hidden" name="gso_action" value="rewrite_apply">
							<button type="submit" class="button button-primary">اعمال بازنویسی (با Snapshot)</button>
						</form>
					<?php endif; ?>
				</div>

				<div class="gso-card">
					<h2>متای سئو برای یک صفحه</h2>
					<form method="post">
						<?php wp_nonce_field( 'gso_tool_meta' ); ?>
						<input type="hidden" name="gso_action" value="tool_meta">
						<p><label>شناسه نوشته<br><input type="number" class="small-text" name="post_id" min="1" required></label></p>
						<p><button type="submit" class="button">تولید و ذخیره متا</button> <span class="gso-muted">قبل از تغییر Snapshot ثبت می‌شود.</span></p>
					</form>

					<hr>
					<h2>Alt تصاویر</h2>
					<form method="post">
						<?php wp_nonce_field( 'gso_tool_alts' ); ?>
						<input type="hidden" name="gso_action" value="tool_alts">
						<p><label>حداکثر تعداد <input type="number" class="small-text" name="limit" value="5" min="1" max="10"></label></p>
						<p><button type="submit" class="button">تولید Alt برای تصاویر بدون متن جایگزین</button></p>
					</form>
				</div>

				<div class="gso-card">
					<h2>لینک‌سازی داخلی هوشمند</h2>
					<form method="post">
						<?php wp_nonce_field( 'gso_tool_links' ); ?>
						<input type="hidden" name="gso_action" value="tool_links">
						<p><label>شناسه نوشته مبدأ<br><input type="number" class="small-text" name="post_id" min="1" required></label></p>
						<p><button type="submit" class="button">پیشنهاد لینک داخلی</button></p>
					</form>
					<?php if ( is_array( $links ) && ! empty( $links['links'] ) ) : ?>
						<h3>پیشنهادها</h3>
						<ul class="gso-link-list">
							<?php foreach ( $links['links'] as $link ) : ?>
								<li><a href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $link['anchor'] ); ?></a> — <?php echo esc_html( $link['reason'] ); ?></li>
							<?php endforeach; ?>
						</ul>
						<textarea class="widefat gso-code" rows="4" readonly onclick="this.select()"><?php echo esc_textarea( $links['html'] ); ?></textarea>
					<?php endif; ?>

					<hr>
					<h2>تحلیل هوشمند یک صفحه</h2>
					<form method="post" data-gso-ajax-form="ai_review">
						<?php wp_nonce_field( 'gso_ai_review' ); ?>
						<p><label>شناسه نوشته<br><input type="number" class="small-text" name="post_id" min="1" required></label></p>
						<p><button type="submit" class="button">بررسی با Gemini</button></p>
					</form>
					<div class="gso-ajax-result"></div>
				</div>

				<div class="gso-card">
					<h2>CSS سفارشی</h2>
					<?php if ( ! GSO_Settings::get( 'css_snippets' ) ) : ?>
						<p class="gso-warning">ابتدا «فعال‌سازی ویرایش CSS» را در تنظیمات روشن کنید.</p>
					<?php else : ?>
						<form method="post">
							<?php wp_nonce_field( 'gso_css_save' ); ?>
							<input type="hidden" name="gso_action" value="css_save">
							<textarea class="widefat gso-code" name="css" rows="10"><?php echo esc_textarea( $css ); ?></textarea>
							<p><button type="submit" class="button button-primary">ذخیره CSS (با Snapshot)</button></p>
						</form>
						<hr>
						<form method="post">
							<?php wp_nonce_field( 'gso_css_ai' ); ?>
							<input type="hidden" name="gso_action" value="css_ai">
							<p><label>تولید با هوش مصنوعی<br><textarea class="widefat" name="instruction" rows="3" placeholder="مثلاً: فاصله پاراگراف‌ها را بیشتر و دکمه‌ها را گردتر کن"></textarea></label></p>
							<p><button type="submit" class="button">تولید و اعمال CSS</button></p>
						</form>
						<p class="gso-warning">هشدار: تغییر CSS می‌تواند ظاهر سایت را بشکند. نسخه قبلی در Snapshot ذخیره می‌شود.</p>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* تنظیمات                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 *کارت «نسخه و به‌روزرسانی» — نسخهٔ نصب‌شده در برابر آخرین نسخهٔ مخزن.
	 *
	 * پیش‌تر تنها راه آپدیت، صفحهٔ «به‌روزرسانی‌های» وردپرس بود و اگر ترنزینت
	 * آن کش می‌شد یا فیلتر تزریق اجرا نمی‌شد، هیچ گزینه‌ای برای آپدیت دیده
	 * نمی‌شد. این کارت همان مسیر رسمی نصب را از داخل خود افزونه هم باز می‌کند.
	 */
	public static function render_update_card(): void {
		$current = GSO_Updater::installed_version();
		$release = GSO_Updater::latest_release();
		$latest  = is_array( $release ) ? (string) ( $release['version'] ?? '' ) : '';
		$newer   = '' !== $latest && version_compare( $latest, $current, '>' );
		?>
		<div class="gso-card" style="margin-bottom:16px">
			<h2>نسخه و به‌روزرسانی</h2>
			<p>
				نسخهٔ نصب‌شده: <strong dir="ltr"><?php echo esc_html( $current ); ?></strong>
				<?php if ( '' !== $latest ) : ?>
					— آخرین نسخهٔ مخزن: <strong dir="ltr"><?php echo esc_html( $latest ); ?></strong>
				<?php else : ?>
					— آخرین نسخهٔ مخزن خوانده نشد.
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-inline-end:8px">
				<input type="hidden" name="gso_action" value="updates_check">
				<?php wp_nonce_field( 'gso_updates_check' ); ?>
				<button class="button" type="submit">بررسی به‌روزرسانی</button>
			</form>
			<?php if ( $newer ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('افزونه از بستهٔ مخزن GitHub به‌روزرسانی شود؟');">
					<input type="hidden" name="gso_action" value="updates_apply">
					<?php wp_nonce_field( 'gso_updates_apply' ); ?>
					<button class="button button-primary" type="submit">به‌روزرسانی به نسخهٔ <?php echo esc_html( $latest ); ?></button>
				</form>
			<?php endif; ?>
			<p class="description">آپدیت با آپ‌گریدر رسمی وردپرس و از بستهٔ <code dir="ltr">dist/</code> مخزن GitHub انجام می‌شود؛ همان نسخه در «پیشخوان ← به‌روزرسانی‌ها» هم دیده می‌شود.</p>
		</div>
		<?php
	}

	public static function render_settings(): void {
		self::guard();
		$settings = GSO_Settings::all();
		$masked   = GSO_Settings::masked_key();
		$public   = get_post_types( array( 'public' => true ), 'objects' );
		$gsc_sum  = GSO_Gsc::summary();
		?>
		<div class="wrap gso-wrap">
			<h1 class="gso-title">تنظیمات Gemini Site Operator</h1>
			<?php self::print_notice(); ?>
			<?php self::render_update_card(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'gso_settings_group' ); ?>
				<div class="gso-grid gso-grid-2">
					<div class="gso-card">
						<h2>اتصال Gemini</h2>
						<table class="form-table">
							<tr>
								<th><label for="gso-api-key">کلید Gemini API</label></th>
								<td>
									<input type="password" id="gso-api-key" class="regular-text" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[api_key]" value="<?php echo esc_attr( $masked ); ?>" autocomplete="off">
									<p class="description">کلید فقط رمزنگاری‌شده در دیتابیس ذخیره و هرگز در فرانت‌اند نمایش داده نمی‌شود. برای پاک‌کردن، تیک زیر را بزنید.</p>
									<label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[clear_api_key]" value="1"> حذف کلید ذخیره‌شده</label>
								</td>
							</tr>
							<tr>
								<th><label for="gso-bulk-model">مدل اسکن/حجمی</label></th>
								<td><input type="text" id="gso-bulk-model" class="regular-text" dir="ltr" list="gso-model-presets" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[bulk_model]" value="<?php echo esc_attr( (string) $settings['bulk_model'] ); ?>">
									<p class="description">پیشنهاد: <code>gemini-3.8-flash</code> (یا <code>gemini-3.1-flash-lite</code>) — برای متا، Alt و کارهای حجیم.</p></td>
							</tr>
							<tr>
								<th><label for="gso-deep-model">مدل عمیق/کدنویسی</label></th>
								<td><input type="text" id="gso-deep-model" class="regular-text" dir="ltr" list="gso-model-presets" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[deep_model]" value="<?php echo esc_attr( (string) $settings['deep_model'] ); ?>">
									<p class="description">پیشنهاد: <code>gemini-4-hydrogen</code> (یا <code>gemini-3.8-flash</code>) — برای بازنویسی محتوا و تولید کد/CSS.</p>
									<datalist id="gso-model-presets">
										<option value="gemini-3.8-flash">
										<option value="gemini-4-hydrogen">
										<option value="gemini-4-neon">
										<option value="gemini-3.1-flash-lite">
									</datalist>
								</td>
							</tr>
							<tr>
								<th><label for="gso-api-base-url">آدرس پایه API / پروکسی (اختیاری)</label></th>
								<td>
									<input type="url" id="gso-api-base-url" class="regular-text" dir="ltr" placeholder="https://generativelanguage.googleapis.com" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[api_base_url]" value="<?php echo esc_attr( (string) ( $settings['api_base_url'] ?? '' ) ); ?>">
									<p class="description">در صورت محدودیت یا کندی شبکهٔ هاست به سرور گوگل (خطای cURL timeout 28)، می‌توانید نشانی پروکسی/Cloudflare Worker خود را وارد کنید؛ در حالت عادی خالی بگذارید.</p>
								</td>
							</tr>
							<tr>
								<th>اتصال شبکه (IPv4)</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[force_ipv4]" value="1" <?php checked( ! empty( $settings['force_ipv4'] ) ); ?>> اجبار استفاده از IPv4 در تماس با Gemini (رفع کندی/تایم‌اوت روی هاست‌هایی با IPv6 معیوب)</label></td>
							</tr>
							<tr>
								<th>پرامپت سیستم</th>
								<td><textarea class="large-text" rows="4" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[system_prompt]"><?php echo esc_textarea( (string) $settings['system_prompt'] ); ?></textarea></td>
							</tr>
							<tr>
								<th>دمای پاسخ</th>
								<td><input type="number" step="0.1" min="0" max="1" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[temperature]" value="<?php echo esc_attr( (string) $settings['temperature'] ); ?>"></td>
							</tr>
						</table>
						<p><button type="button" class="button" data-gso-task="test_api">تست اتصال</button></p>
						<p class="description">تست اتصال از کلید <strong>ذخیره‌شده</strong> استفاده می‌کند؛ ابتدا «ذخیره تنظیمات» را بزنید و سپس تست کنید.</p>
					</div>

					<div class="gso-card">
						<h2>اجرا و محدودیت‌ها</h2>
						<table class="form-table">
							<tr>
								<th>سطح خودکارسازی</th>
								<td>
									<label><input type="radio" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[automation_level]" value="report_only" <?php checked( $settings['automation_level'], 'report_only' ); ?>> فقط گزارش‌دهی</label><br>
									<label><input type="radio" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[automation_level]" value="safe_auto" <?php checked( $settings['automation_level'], 'safe_auto' ); ?>> اصلاح خودکار موارد کم‌ریسک (Alt، متا)</label><br>
									<label><input type="radio" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[automation_level]" value="review_required" <?php checked( $settings['automation_level'], 'review_required' ); ?>> پیشنهاد خودکار + تأیید دستی تغییرات محتوایی/کدی</label><br>
									<label><input type="radio" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[automation_level]" value="full_auto" <?php checked( $settings['automation_level'], 'full_auto' ); ?>> <strong>کامل خودکار</strong> — همهٔ اصلاح‌ها بدون تأیید، با Snapshot و راستی‌آزمایی چندمرحله‌ای کمپین</label>
									<p class="description">با شروع «کمپین ۳۰ روزه» این سطح به‌طور خودکار فعال می‌شود.</p>
								</td>
							</tr>
							<tr>
								<th>حالت سایه (پیش‌نمایش بدون تغییر)</th>
								<td>
									<label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[shadow_mode]" value="1" <?php checked( ! empty( $settings['shadow_mode'] ) ); ?>> اسکن و برنامه‌ریزی کن، اما هیچ اصلاحی اعمال نکن و چیزی به گوگل نفرست</label>
									<p class="description">برای دیدن این‌که کمپین چه کارهایی انجام می‌داد، بدون ریسک تغییر واقعی. اصلاح دستی از صفحهٔ صف همچنان کار می‌کند.</p>
								</td>
							</tr>
							<tr>
								<th>اسکن دوره‌ای</th>
								<td>
									<select name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[scan_interval]">
										<option value="off" <?php selected( $settings['scan_interval'], 'off' ); ?>>خاموش</option>
										<option value="hourly" <?php selected( $settings['scan_interval'], 'hourly' ); ?>>ساعتی</option>
										<option value="daily" <?php selected( $settings['scan_interval'], 'daily' ); ?>>روزانه</option>
										<option value="weekly" <?php selected( $settings['scan_interval'], 'weekly' ); ?>>هفتگی</option>
									</select>
								</td>
							</tr>
							<tr>
								<th>سقف درخواست در دقیقه</th>
								<td><input type="number" min="1" max="60" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[rate_limit_per_min]" value="<?php echo esc_attr( (string) $settings['rate_limit_per_min'] ); ?>"></td>
							</tr>
							<tr>
								<th>فاصله درخواست‌ها (میلی‌ثانیه)</th>
								<td><input type="number" min="0" max="10000" step="100" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[request_delay_ms]" value="<?php echo esc_attr( (string) $settings['request_delay_ms'] ); ?>"></td>
							</tr>
							<tr>
								<th>اندازه دسته اسکن</th>
								<td><input type="number" min="1" max="50" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[batch_size]" value="<?php echo esc_attr( (string) $settings['batch_size'] ); ?>">
									<p class="description">تعداد آیتم در هر تیک کران؛ برای هاست‌های ضعیف کم کنید.</p></td>
							</tr>
							<tr>
								<th>حداکثر درخواست هر اجرای صف (دستی)</th>
								<td><input type="number" min="1" max="50" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[max_requests_run]" value="<?php echo esc_attr( (string) $settings['max_requests_run'] ); ?>"></td>
							</tr>
							<tr>
								<th>اندازه دسته صف (کارهای سنگین)</th>
								<td><input type="number" min="1" max="10" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[queue_batch_size]" value="<?php echo esc_attr( (string) $settings['queue_batch_size'] ); ?>">
									<p class="description">تعداد اصلاح/تولید محتوا در هر چرخه پس‌زمینه؛ برای هاست ضعیف ۱ تا ۳.</p></td>
							</tr>
							<tr>
								<th>بودجه زمانی هر دسته (ثانیه)</th>
								<td>
									<label>اسکن <input type="number" class="small-text" min="5" max="120" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[scan_time_budget]" value="<?php echo esc_attr( (string) $settings['scan_time_budget'] ); ?>"></label>
									<label>صف <input type="number" class="small-text" min="5" max="240" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[queue_time_budget]" value="<?php echo esc_attr( (string) $settings['queue_time_budget'] ); ?>"></label>
									<p class="description">پس از پایان بودجه، دسته تمیز بسته می‌شود و ادامه در چرخه بعد اجرا می‌شود.</p>
								</td>
							</tr>
							<tr>
								<th>سقف درخواست روزانه</th>
								<td><input type="number" min="0" max="100000" step="10" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[daily_request_limit]" value="<?php echo esc_attr( (string) $settings['daily_request_limit'] ); ?>">
									<p class="description">۰ = بی‌نهایت. با پر شدن سقف، صف به‌طور خودکار تا ریست روز متوقف می‌شود.</p></td>
							</tr>
							<tr>
								<th>حداکثر تأخیر Backoff (ثانیه)</th>
								<td><input type="number" min="30" max="3600" step="10" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[backoff_max_seconds]" value="<?php echo esc_attr( (string) $settings['backoff_max_seconds'] ); ?>">
									<p class="description">در خطای 429/5xx، تأخیر نمایی ۲→۴→۸ ثانیه (با Jitter) تا این سقف افزایش می‌یابد.</p></td>
							</tr>
							<tr>
								<th>سوئیچ خودکار مدل</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[auto_model_switch]" value="1" <?php checked( ! empty( $settings['auto_model_switch'] ) ); ?>> در خطای ۴۲۹/۵۰۳/۴۰۴ یک‌بار با مدل دیگر تلاش کن</label></td>
							</tr>
							<tr>
								<th>Timeout هر درخواست (ثانیه)</th>
								<td><input type="number" min="20" max="120" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[request_timeout]" value="<?php echo esc_attr( (string) $settings['request_timeout'] ); ?>">
									<p class="description">پیشنهاد: ۴۵ تا ۶۰ ثانیه. هرگز از بودجه زمانی دسته بیشتر نمی‌شود.</p></td>
							</tr>
							<tr>
								<th>حداکثر توکن خروجی</th>
								<td><input type="number" min="256" max="8192" step="128" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[max_output_tokens]" value="<?php echo esc_attr( (string) $settings['max_output_tokens'] ); ?>"></td>
							</tr>
						</table>
					</div>

					<div class="gso-card">
						<h2>محدوده محتوا و آستانه‌ها</h2>
						<table class="form-table">
							<tr>
								<th>انواع محتوا</th>
								<td>
									<?php foreach ( $public as $type ) : ?>
										<label class="gso-chip"><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, (array) $settings['post_types'], true ) ); ?>> <?php echo esc_html( $type->labels->singular_name ); ?> (<?php echo esc_html( $type->name ); ?>)</label>
									<?php endforeach; ?>
								</td>
							</tr>
							<tr>
								<th>پایش ووکامرس</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[include_products]" value="1" <?php checked( ! empty( $settings['include_products'] ) ); ?>> محصولات را هم بررسی کن <?php echo GSO_Settings::has_woocommerce() ? '' : '<span class="gso-muted">(ووکامرس فعال نیست)</span>'; ?></label>
									<p><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[woo_audit_enabled]" value="1" <?php checked( ! empty( $settings['woo_audit_enabled'] ) ); ?>> ممیزی تخصصی محصولات (توضیح، Alt، قیمت، موجودی، دسته/برچسب، ساختار)</label></p>
									<p><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[woo_require_gallery]" value="1" <?php checked( ! empty( $settings['woo_require_gallery'] ) ); ?>> نبود گالری تصویر را هم ایراد بگیر</label></p>
									<p><label>حد کمینه کلمات توضیح کوتاه <input type="number" class="small-text" min="5" max="120" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[woo_short_desc_words]" value="<?php echo esc_attr( (string) $settings['woo_short_desc_words'] ); ?>"></label></p></td>
							</tr>
							<tr>
								<th>بررسی لینک‌ها</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[enable_link_check]" value="1" <?php checked( ! empty( $settings['enable_link_check'] ) ); ?>> لینک‌های شکسته بررسی شوند</label>
									<p><label>حداکثر لینک هر صفحه <input type="number" class="small-text" min="1" max="50" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[link_check_limit]" value="<?php echo esc_attr( (string) $settings['link_check_limit'] ); ?>"></label></p></td>
							</tr>
							<tr>
								<th>تکراری‌ها و لینک داخلی</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[seo_duplicate_check]" value="1" <?php checked( ! empty( $settings['seo_duplicate_check'] ) ); ?>> عنوان/توضیح متا و محتوای تکراری شناسایی شود</label>
									<p><label>کمینه کلمات برای بررسی لینک داخلی <input type="number" class="small-text" min="50" max="3000" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[internal_link_min_words]" value="<?php echo esc_attr( (string) $settings['internal_link_min_words'] ); ?>"></label></p>
									<p class="gso-muted">افزونه سئوی شناسایی‌شده: <?php echo esc_html( GSO_SEO::plugin_label() ); ?></p></td>
							</tr>
							<tr>
								<th>پایش هنگام ذخیره</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[watch_on_save]" value="1" <?php checked( ! empty( $settings['watch_on_save'] ) ); ?>> هر محتوای تازه/ویرایش‌شده در صف کوتاه بررسی شود</label></td>
							</tr>
							<tr>
								<th>آستانه محتوای کم‌حجم</th>
								<td><input type="number" min="50" max="3000" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[thin_content_words]" value="<?php echo esc_attr( (string) $settings['thin_content_words'] ); ?>"> کلمه</td>
							</tr>
							<tr>
								<th>بازه عنوان سئو</th>
								<td><input type="number" class="small-text" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[min_meta_title]" value="<?php echo esc_attr( (string) $settings['min_meta_title'] ); ?>"> تا <input type="number" class="small-text" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[max_meta_title]" value="<?php echo esc_attr( (string) $settings['max_meta_title'] ); ?>"> کاراکتر</td>
							</tr>
							<tr>
								<th>بازه توضیحات متا</th>
								<td><input type="number" class="small-text" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[min_meta_desc]" value="<?php echo esc_attr( (string) $settings['min_meta_desc'] ); ?>"> تا <input type="number" class="small-text" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[max_meta_desc]" value="<?php echo esc_attr( (string) $settings['max_meta_desc'] ); ?>"> کاراکتر</td>
							</tr>
						</table>
					</div>

					<div class="gso-card">
						<h2>کمپین خودکار ۳۰ روزه</h2>
						<table class="form-table">
							<tr>
								<th>وضعیت</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[campaign_enabled]" value="1" <?php checked( ! empty( $settings['campaign_enabled'] ) ); ?>> کمپین فعال باشد</label>
									<p class="description">شروع/توقف واقعی از <a href="<?php echo esc_url( self::page_url( 'gso-campaign' ) ); ?>">صفحهٔ کمپین</a> انجام می‌شود؛ پس از شروع، هیچ اپراتوری لازم نیست.</p></td>
							</tr>
							<tr>
								<th>طول کمپین (روز)</th>
								<td><input type="number" min="7" max="60" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[campaign_days]" value="<?php echo esc_attr( (string) $settings['campaign_days'] ); ?>">
									<p class="description">پس از پایان این بازه، اگر ایراد خودکاری مانده باشد کمپین بدون عجله ادامه می‌دهد تا تمام شود.</p></td>
							</tr>
							<tr>
								<th>سقف اصلاح روزانه</th>
								<td><input type="number" min="1" max="200" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[campaign_daily_fix_limit]" value="<?php echo esc_attr( (string) $settings['campaign_daily_fix_limit'] ); ?>">
									<p class="description">تعداد اصلاحی که در یک روز اعمال می‌شود؛ عدد کوچک‌تر یعنی دقت بیشتر و بار کمتر روی هاست.</p></td>
							</tr>
							<tr>
								<th>مراحل راستی‌آزمایی</th>
								<td><input type="number" min="2" max="5" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[campaign_verify_passes]" value="<?php echo esc_attr( (string) $settings['campaign_verify_passes'] ); ?>">
									<p class="description">هر اصلاح این تعداد بار با ممیزی مجدد بررسی می‌شود؛ موارد حساس (محتوا/اسکیما/Alt محصول) حداقل ۳ بار.</p></td>
							</tr>
							<tr>
								<th>فاصلهٔ اولین بازبینی (دقیقه)</th>
								<td><input type="number" min="1" max="1440" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[campaign_verify_delay]" value="<?php echo esc_attr( (string) $settings['campaign_verify_delay'] ); ?>">
									<p class="description">مراحل بعدی به‌صورت فزاینده دیرتر اجرا می‌شوند تا تغییرات فرصت واقعی‌شدن داشته باشند.</p></td>
							</tr>
							<tr>
								<th>سقف تلاش برای یک ایراد</th>
								<td><input type="number" min="1" max="5" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[campaign_max_fix_attempts]" value="<?php echo esc_attr( (string) $settings['campaign_max_fix_attempts'] ); ?>">
									<p class="description">اگر ایرادی بعد از اصلاح دوباره پیدا شد، با پیشنهاد تازه چند بار دیگر اصلاح می‌شود؛ سپس برای بازبینی کنار گذاشته می‌شود تا حلقهٔ بی‌پایان نسازد.</p></td>
							</tr>
						</table>
					</div>

					<div class="gso-card">
						<h2>معرفی دوباره به گوگل</h2>
						<table class="form-table">
							<tr>
								<th>ارسال به Google Indexing API</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[google_index_enabled]" value="1" <?php checked( ! empty( $settings['google_index_enabled'] ) ); ?>> پس از تأیید هر اصلاح، آدرس همان بخش به گوگل معرفی شود</label>
									<p class="description">آدرس‌ها در صف محلی می‌مانند؛ اگر اعتبارنامه نباشد چیزی از بین نمی‌رود و پس از تنظیم، ارسال می‌شوند.</p>
									<p class="description"><strong>توجه:</strong> طبق مستندات گوگل، Indexing API فقط صفحات دارای <code>JobPosting</code> یا <code>BroadcastEvent</code> را می‌پذیرد؛ برای صفحات معمولی این ارسال ممکن است نادیده گرفته شود. نقشهٔ سایت و لینک داخلی همچنان مسیر اصلی ایندکس‌شدن است. <a href="https://developers.google.com/search/apis/indexing-api/v3/quickstart" target="_blank" rel="noopener">مستندات</a></p></td>
							</tr>
							<tr>
								<th>فایل JSON سرویس‌اکانت</th>
								<td>
									<textarea class="large-text code" rows="5" dir="ltr" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[google_service_json]" placeholder='{"type":"service_account",...}'>
										<?php echo esc_textarea( GSO_Indexer::has_credentials() ? '•••••••• (اعتبارنامه ذخیره شده — برای تغییر، محتوای تازه را جایگزین کنید)' : '' ); ?>
									</textarea>
									<p class="description">در Google Cloud یک Service Account بسازید، Indexing API را فعال و کلید JSON را دانلود کنید؛ سپس ایمیل سرویس‌اکانت را در Search Console به‌عنوان Owner اضافه کنید. فایل رمزنگاری‌شده ذخیره می‌شود و هرگز نمایش داده نمی‌شود.</p>
									<label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[clear_google_service_json]" value="1"> حذف اعتبارنامهٔ ذخیره‌شده</label>
									<?php if ( GSO_Indexer::has_credentials() ) : ?>
										<p class="gso-muted">حساب سرویس: <code dir="ltr"><?php echo esc_html( GSO_Indexer::client_email() ); ?></code></p>
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th>سقف ارسال روزانه</th>
								<td><input type="number" min="1" max="2000" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[google_daily_index_limit]" value="<?php echo esc_attr( (string) $settings['google_daily_index_limit'] ); ?>">
									<p class="description">سهمیهٔ پیش‌فرض Google معمولاً ۲۰۰ آدرس در روز است؛ برای احتیاط کمتر بگذارید.</p></td>
							</tr>
						</table>
					</div>

					<div class="gso-card">
						<h2>Google Search Console</h2>
						<table class="form-table">
							<tr>
								<th>اتصال خواندنی</th>
								<td>
									<label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[gsc_enabled]" value="1" <?php checked( ! empty( $settings['gsc_enabled'] ) ); ?>> عملکرد واقعی صفحات و وضعیت ایندکس آن‌ها خوانده شود</label>
									<p class="description">همان فایل JSON سرویس‌اکانت بخش Indexing استفاده می‌شود و فقط دسترسی خواندنی دارد: clicks، impressions، CTR، position و نتیجهٔ URL Inspection. ایمیل سرویس‌اکانت باید در Search Console → Settings → Users and permissions به‌عنوان Full یا Restricted اضافه شده باشد.</p>
								</td>
							</tr>
							<tr>
								<th>ملک (Property)</th>
								<td>
									<input type="text" class="regular-text" dir="ltr" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[gsc_property]" value="<?php echo esc_attr( (string) ( $settings['gsc_property'] ?? '' ) ); ?>" placeholder="https://example.com/">
									<p class="description">همان آدرسی که در Search Console ثبت شده است؛ برای ملک دامنه‌ای از <code dir="ltr">sc-domain:example.com</code> استفاده کنید. خالی یعنی آدرس خود سایت.</p>
									<?php if ( '' !== $gsc_sum['email'] ) : ?>
										<p class="gso-muted">حساب سرویس: <code dir="ltr"><?php echo esc_html( $gsc_sum['email'] ); ?></code></p>
									<?php endif; ?>
									<p><button type="button" class="button" data-gso-task="gsc_test">تست اتصال و دریافت ملک‌ها</button></p>
								</td>
							</tr>
							<tr>
								<th>بازهٔ گزارش</th>
								<td><input type="number" min="7" max="90" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[gsc_days]" value="<?php echo esc_attr( (string) $settings['gsc_days'] ); ?>"> روز
									<p class="description">دادهٔ نهایی Search Console با چند روز تأخیر می‌رسد؛ بازهٔ پیشنهادی ۲۸ روز است.</p></td>
							</tr>
							<tr>
								<th>اولویت بر پایهٔ ترافیک</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[gsc_priority]" value="1" <?php checked( ! empty( $settings['gsc_priority'] ) ); ?>> در هر سطح شدت، صفحه‌ای که کلیک/نمایش بیشتری دارد زودتر اصلاح شود</label>
									<p class="description">شدت ایراد همیشه اولویت اول است؛ ترافیک واقعی فقط بین ایرادهای هم‌سطح ترتیب می‌دهد.</p></td>
							</tr>
							<tr>
								<th>بازرسی ایندکس روزانه</th>
								<td><input type="number" min="0" max="200" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[gsc_inspect_limit]" value="<?php echo esc_attr( (string) $settings['gsc_inspect_limit'] ); ?>"> صفحه
									<p class="description">هر روز این تعداد صفحه (صفحات دارای ایراد + پرترافیک‌ترین‌ها) با URL Inspection API بررسی می‌شود. ۰ = خاموش. سهمیهٔ گوگل معمولاً ۲۰۰۰ بازرسی در روز است.</p>
									<p><button type="button" class="button" data-gso-task="gsc_refresh">به‌روزرسانی همین حالا</button></p></td>
							</tr>
						</table>
						<?php if ( ! empty( $gsc_sum['fetched'] ) ) : ?>
							<p class="gso-muted">آخرین داده: <?php echo esc_html( human_time_diff( (int) $gsc_sum['fetched'], time() ) . ' پیش' ); ?> — <?php echo esc_html( (string) $gsc_sum['pages'] ); ?> صفحه، <?php echo esc_html( number_format_i18n( (int) $gsc_sum['totals']['clicks'] ) ); ?> کلیک. نتیجه در <a href="<?php echo esc_url( self::page_url( 'gso-campaign' ) ); ?>">صفحهٔ کمپین</a> و <a href="<?php echo esc_url( self::page_url( 'gso-doctor' ) ); ?>">سلامت سیستم</a> نمایش داده می‌شود.</p>
						<?php endif; ?>
					</div>

					<div class="gso-card">
						<h2>پل اپراتور (REST API بیرونی)</h2>
						<table class="form-table">
							<tr>
								<th>فعال‌سازی</th>
								<td>
									<label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[bridge_enabled]" value="1" <?php checked( ! empty( $settings['bridge_enabled'] ) ); ?>> اجازهٔ اتصال اپراتور بیرونی به سایت از طریق REST</label>
									<p class="description">با روشن‌شدن، مسیرهای <code dir="ltr"><?php echo esc_html( rest_url( 'gso/v1/bridge/status' ) ); ?></code> ثبت می‌شوند. احراز هویت فقط با <strong>Application Password</strong> وردپرس است (پروفایل کاربر ← Application Passwords) و فقط کاربری با دسترسی «مدیریت سایت». هیچ کلیدی در افزونه ذخیره نمی‌شود. اگر خاموش باشد هیچ مسیری وجود ندارد.</p>
									<p class="description">کارهای مجاز: خواندن وضعیت، فهرست/ویرایش نوشته‌ها، دیدن و اعمال اصلاح‌ها، شروع اسکن، تازه‌سازی Search Console و پیشنهاد لینک داخلی. هر نوشتن در گزارش اپراتور ثبت می‌شود. برای قطع دسترسی، همان Application Password را در پروفایل حذف کنید.</p>
								</td>
							</tr>
						</table>
					</div>

					<div class="gso-card">
						<h2>امنیت و داده‌ها</h2>
						<table class="form-table">
							<tr>
								<th>ویرایش CSS</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[css_snippets]" value="1" <?php checked( ! empty( $settings['css_snippets'] ) ); ?>> فعال‌سازی ویرایشگر CSS سفارشی (با هشدار و Snapshot)</label></td>
							</tr>
							<tr>
								<th>تحلیل هوشمند خودکار</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[ai_review_enabled]" value="1" <?php checked( ! empty( $settings['ai_review_enabled'] ) ); ?>> اجرای تحلیل Gemini برای صفحات بحرانی هنگام اسکن</label></td>
							</tr>
							<tr>
								<th>حذف داده‌ها هنگام حذف افزونه</th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( GSO_Settings::OPTION ); ?>[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?>> جدول‌ها و تنظیمات حذف شوند</label></td>
							</tr>
						</table>
						<p class="gso-muted">کلید API در دیتابیس رمزنگاری می‌شود (AES-256 با salt وردپرس). در صورت نبود OpenSSL، ذخیره‌سازی به‌صورت متنی با هشدار انجام می‌شود.</p>
					</div>
				</div>
				<?php submit_button( 'ذخیره تنظیمات' ); ?>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* سلامت و آمادگی سیستم                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * برچسب وضعیت یک بررسی یا کران.
	 *
	 * @param string $state وضعیت.
	 * @return string
	 */
	private static function check_badge( string $state ): string {
		$map = array(
			'ok'   => array( 'سالم', 'gso-check-ok' ),
			'info' => array( 'اطلاع', 'gso-check-info' ),
			'warn' => array( 'هشدار', 'gso-check-warn' ),
			'fail' => array( 'ایراد', 'gso-check-fail' ),
			'idle' => array( 'غیرفعال', 'gso-check-info' ),
		);
		$item = $map[ $state ] ?? array( $state, 'gso-check-info' );
		return '<span class="gso-check ' . esc_attr( $item[1] ) . '">' . esc_html( $item[0] ) . '</span>';
	}

	/**
	 * صفحهٔ سلامت و آمادگی سیستم.
	 */
	public static function render_doctor(): void {
		self::guard();

		$fresh   = isset( $_GET['refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- فقط نمایش تازه، بدون تغییر داده.
		$summary = GSO_Doctor::summary( (bool) $fresh );
		$health  = GSO_Health::status();
		?>
		<div class="wrap gso-wrap">
			<h1 class="gso-title"><span class="dashicons dashicons-heart"></span> سلامت و آمادگی سیستم</h1>
			<?php self::print_notice(); ?>

			<div class="gso-grid gso-grid-4">
				<div class="gso-card">
					<h2>وضعیت کلی</h2>
					<p><?php echo self::check_badge( (string) $summary['state'] ); ?></p>
					<p class="gso-muted">آخرین بررسی: <?php echo esc_html( human_time_diff( (int) $summary['time'], time() ) . ' پیش' ); ?></p>
				</div>
				<div class="gso-card">
					<h2>سالم</h2>
					<p class="gso-big-number"><?php echo esc_html( (string) $summary['counts']['ok'] ); ?></p>
				</div>
				<div class="gso-card">
					<h2>هشدار</h2>
					<p class="gso-big-number"><?php echo esc_html( (string) $summary['counts']['warn'] ); ?></p>
				</div>
				<div class="gso-card">
					<h2>ایراد جدی</h2>
					<p class="gso-big-number"><?php echo esc_html( (string) $summary['counts']['fail'] ); ?></p>
				</div>
			</div>

			<div class="gso-actions gso-doctor-actions">
				<button type="button" class="button button-primary" data-gso-task="doctor_run">بررسی مجدد</button>
				<button type="button" class="button" data-gso-task="doctor_repair">ترمیم زمان‌بندی</button>
				<a class="button" href="<?php echo esc_url( self::page_url( 'gso-settings' ) ); ?>">تنظیمات</a>
				<a class="button" href="<?php echo esc_url( self::page_url( 'gso-doctor', array( 'refresh' => 1 ) ) ); ?>">بازخوانی صفحه</a>
			</div>

			<div class="gso-card">
				<h2>پیش‌نیازها و بررسی‌ها</h2>
				<table class="widefat striped gso-table">
					<thead><tr><th>وضعیت</th><th>بررسی</th><th>مقدار</th><th>راه‌حل</th></tr></thead>
					<tbody>
						<?php foreach ( $summary['checks'] as $check ) : ?>
							<tr>
								<td><?php echo self::check_badge( (string) $check['status'] ); ?></td>
								<td><strong><?php echo esc_html( (string) $check['label'] ); ?></strong></td>
								<td><?php echo esc_html( (string) $check['value'] ); ?>
									<?php if ( ! empty( $check['link'] ) ) : ?>
										<br><a href="<?php echo esc_url( (string) $check['link'] ); ?>" target="_blank" rel="noopener">جزئیات</a>
									<?php endif; ?>
								</td>
								<td class="gso-muted"><?php echo esc_html( (string) $check['hint'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="gso-card">
				<h2>ضربان زمان‌بندی‌ها</h2>
				<p class="gso-muted">
					<?php if ( $health['cron_blocked'] ) : ?>
						<strong>DISABLE_WP_CRON فعال است.</strong> بدون کران واقعی سرور، اجرای خودکار فقط با بازدید صفحه انجام می‌شود.
					<?php else : ?>
						WP-Cron فعال است؛ هر کران هنگام اجرا ضربان ثبت می‌کند.
					<?php endif; ?>
					<?php if ( ! empty( $health['late'] ) ) : ?>
						— اجرای با تأخیر ثبت‌شده: <?php echo esc_html( (string) $health['late'] ); ?> بار
					<?php endif; ?>
				</p>
				<table class="widefat striped gso-table">
					<thead><tr><th>وضعیت</th><th>کران</th><th>آخرین اجرا</th><th>اجرای بعدی</th><th>تعداد اجرا</th></tr></thead>
					<tbody>
						<?php foreach ( $health['rows'] as $row ) : ?>
							<tr>
								<td><?php echo self::check_badge( (string) $row['state'] ); ?></td>
								<td><strong><?php echo esc_html( (string) $row['label'] ); ?></strong><br><code dir="ltr"><?php echo esc_html( (string) $row['hook'] ); ?></code></td>
								<td>
									<?php echo esc_html( (string) $row['last_human'] ); ?>
									<?php if ( ! empty( $row['crashed_at'] ) ) : ?>
										<br><span class="gso-muted">نیمه‌کاره متوقف شد (<?php echo esc_html( human_time_diff( (int) $row['crashed_at'] ) . ' پیش' ); ?>)</span>
									<?php elseif ( ! empty( $row['running_since'] ) ) : ?>
										<br><span class="gso-muted">از <?php echo esc_html( human_time_diff( (int) $row['running_since'] ) . ' پیش' ); ?> در حال اجراست و پایان ثبت نشده</span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( (string) $row['next_human'] ); ?></td>
								<td><?php echo esc_html( (string) $row['runs'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* گزارش‌ها                                                           */
	/* ------------------------------------------------------------------ */

	public static function render_logs(): void {
		self::guard();
		$logs  = GSO_Logger::recent( 150 );
		$snaps = GSO_Snapshot::recent( 40 );
		?>
		<div class="wrap gso-wrap">
			<h1 class="gso-title">گزارش عملیات و نسخه‌های پشتیبان</h1>
			<?php self::print_notice(); ?>

			<div class="gso-actions">
				<form method="post" class="gso-inline-form">
					<?php wp_nonce_field( 'gso_clear_logs' ); ?>
					<input type="hidden" name="gso_action" value="clear_logs">
					<button type="submit" class="button" data-gso-confirm="گزارش‌ها پاک شوند؟">پاک‌سازی گزارش‌ها</button>
				</form>
				<form method="post" class="gso-inline-form">
					<?php wp_nonce_field( 'gso_prune' ); ?>
					<input type="hidden" name="gso_action" value="prune">
					<button type="submit" class="button" data-gso-confirm="اقلام قدیمی صف و Snapshot‌ها حذف شوند؟">پاک‌سازی داده‌های قدیمی</button>
				</form>
			</div>

			<div class="gso-card">
				<h2>آخرین رویدادها</h2>
				<table class="widefat striped gso-table">
					<thead><tr><th>زمان</th><th>سطح</th><th>رویداد</th><th>پیام</th><th>جزئیات</th></tr></thead>
					<tbody>
					<?php if ( empty( $logs ) ) : ?>
						<tr><td colspan="5" class="gso-muted">گزارشی وجود ندارد.</td></tr>
					<?php else : ?>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td class="gso-nowrap"><?php echo esc_html( $log->created_at ); ?></td>
								<td><span class="gso-level gso-level-<?php echo esc_attr( $log->level ); ?>"><?php echo esc_html( $log->level ); ?></span></td>
								<td><code><?php echo esc_html( $log->action ); ?></code></td>
								<td><?php echo esc_html( $log->message ); ?></td>
								<td><code class="gso-context"><?php echo esc_html( wp_trim_words( (string) $log->context, 20 ) ); ?></code></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
					</tbody>
				</table>
			</div>

			<div class="gso-card">
				<h2>Snapshot‌ها</h2>
				<table class="widefat striped gso-table">
					<thead><tr><th>#</th><th>مورد</th><th>برچسب</th><th>تاریخ</th><th>وضعیت</th><th>عملیات</th></tr></thead>
					<tbody>
					<?php if ( empty( $snaps ) ) : ?>
						<tr><td colspan="6" class="gso-muted">نسخه‌ای ثبت نشده است.</td></tr>
					<?php else : ?>
						<?php foreach ( $snaps as $snap ) : ?>
							<tr>
								<td><?php echo esc_html( (string) $snap->id ); ?></td>
								<td><?php echo esc_html( GSO_Issues::object_label( (string) $snap->object_type, (int) $snap->object_id ) ); ?></td>
								<td><?php echo esc_html( $snap->label ); ?></td>
								<td class="gso-nowrap"><?php echo esc_html( $snap->created_at ); ?></td>
								<td><?php echo ( empty( $snap->restored_at ) || '0000-00-00 00:00:00' === $snap->restored_at ) ? '<span class="gso-status gso-status-proposed">آماده بازگشت</span>' : '<span class="gso-muted">بازگردانی‌شده</span>'; ?></td>
								<td>
									<?php if ( empty( $snap->restored_at ) || '0000-00-00 00:00:00' === $snap->restored_at ) : ?>
										<button type="button" class="button button-small gso-danger" data-gso-task="rollback" data-snapshot="<?php echo esc_attr( (string) $snap->id ); ?>">بازگردانی</button>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* کمپین ۳۰ روزه و معرفی به گوگل                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * نوار خلاصهٔ کمپین در داشبورد.
	 */
	private static function render_campaign_banner(): void {
		$s    = GSO_Campaign::summary();
		$st   = $s['state'];
		$open = (int) $s['counts']['open_auto'];
		?>
		<div class="gso-campaign-hero">
			<div class="gso-campaign-main">
				<span class="gso-campaign-eyebrow">کمپین خودکار ۳۰ روزه</span>
				<h2><?php echo $s['started'] ? 'روز ' . esc_html( (string) $s['day'] ) . ' از ' . esc_html( (string) $s['days'] ) : 'آمادهٔ شروع'; ?></h2>
				<p class="gso-muted">
					<?php if ( 'running' === $st['status'] ) : ?>
						در حال کار — هر روز یک اسکن کامل، اصلاح اولویت‌محور و راستی‌آزمایی چندمرحله‌ای.
					<?php elseif ( 'completed' === $st['status'] ) : ?>
						تمام شد — هیچ ایراد خودکارِ باقی‌مانده‌ای نیست.
					<?php elseif ( 'paused' === $st['status'] ) : ?>
						موقتاً متوقف شده است.
					<?php else : ?>
						هنوز شروع نشده است؛ با یک کلیک تمام مراحل خودکار می‌شود.
					<?php endif; ?>
				</p>
				<div class="gso-progress"><span style="width:<?php echo esc_attr( (string) ( $s['started'] ? $s['percent'] : 0 ) ); ?>%"></span></div>
				<p class="gso-muted">ایراد خودکار باقی‌مانده: <strong><?php echo esc_html( (string) $open ); ?></strong> — در انتظار تأیید: <strong><?php echo esc_html( (string) $s['counts']['verifying'] ); ?></strong> — ارسال به گوگل: <strong><?php echo esc_html( (string) $s['index']['sent'] ); ?></strong></p>
			</div>
			<div class="gso-campaign-side">
				<div class="gso-campaign-score"><strong><?php echo esc_html( (string) $s['health'] ); ?></strong><span>امتیاز سلامت</span></div>
				<a class="button button-primary" href="<?php echo esc_url( self::page_url( 'gso-campaign' ) ); ?>">صفحهٔ کمپین</a>
			</div>
		</div>
		<?php
	}

	/**
	 * نوار هشدار سلامت زمان‌بندی در داشبورد (فقط وقتی ایراد واقعی وجود دارد).
	 */
	private static function render_health_banner(): void {
		$summary = GSO_Doctor::summary();
		if ( 'ok' === $summary['state'] ) {
			return;
		}

		$fails = (int) $summary['counts']['fail'];
		$warns = (int) $summary['counts']['warn'];
		$url   = self::page_url( 'gso-doctor' );
		?>
		<div class="notice <?php echo $fails > 0 ? 'notice-error' : 'notice-warning'; ?>">
			<p>
				<strong>سلامت سیستم:</strong>
				<?php
				echo esc_html(
					$fails > 0
						? sprintf( '%d ایراد جدی و %d هشدار پیدا شد؛ اجرای خودکار ممکن است متوقف شده باشد.', $fails, $warns )
						: sprintf( '%d هشدار برای بررسی وجود دارد.', $warns )
				);
				?>
				<a href="<?php echo esc_url( $url ); ?>">مشاهدهٔ گزارش سلامت</a>
			</p>
		</div>
		<?php
	}

	/**
	 * برچسب وضعیت واقعی ایندکس از Search Console.
	 *
	 * @param string $verdict وضعیت گوگل.
	 * @return string
	 */
	private static function verdict_badge( string $verdict ): string {
		$map = array(
			'PASS'                => array( 'ایندکس‌شده', 'gso-check-ok' ),
			'PARTIAL'             => array( 'جزئی', 'gso-check-warn' ),
			'FAIL'                => array( 'ایندکس‌نشده', 'gso-check-fail' ),
			'NEUTRAL'             => array( 'خنثی', 'gso-check-info' ),
			'VERDICT_UNSPECIFIED' => array( 'نامشخص', 'gso-check-info' ),
		);
		$item = $map[ $verdict ] ?? array( '' !== $verdict ? $verdict : '—', 'gso-check-info' );
		return '<span class="gso-check ' . esc_attr( $item[1] ) . '">' . esc_html( $item[0] ) . '</span>';
	}

	/**
	 * برچسب وضعیت راستی‌آزمایی.
	 *
	 * @param string $state وضعیت.
	 * @return string
	 */
	private static function verify_badge( string $state ): string {
		$map = array(
			'pending'      => array( 'در انتظار بازبینی', 'gso-status-proposed' ),
			'retrying'     => array( 'اصلاح مجدد', 'gso-status-open' ),
			'confirmed'    => array( 'تأییدشده', 'gso-status-fixed' ),
			'needs_review' => array( 'نیازمند بازبینی', 'gso-status-failed' ),
		);
		$item = $map[ $state ] ?? array( '—', '' );
		return '<span class="gso-status ' . esc_attr( $item[1] ) . '">' . esc_html( $item[0] ) . '</span>';
	}

	/**
	 * صفحهٔ کمپین خودکار و وضعیت Google Indexing.
	 */
	public static function render_campaign(): void {
		self::guard();

		$s         = GSO_Campaign::summary();
		$st        = $s['state'];
		$pending   = GSO_Campaign::pending_verifications( 30 );
		$indexed   = GSO_Indexer::recent( 30 );
		$gsc       = GSO_Gsc::summary();
		$timeline  = array_reverse( (array) $st['day_log'] );
		$status    = (string) $st['status'];
		?>
		<div class="wrap gso-wrap">
			<h1 class="gso-title"><span class="dashicons dashicons-update-alt"></span> کمپین خودکار ۳۰ روزه</h1>
			<?php self::print_notice(); ?>

			<?php if ( (bool) GSO_Settings::get( 'shadow_mode', false ) ) : ?>
				<div class="notice notice-info">
					<p><strong>حالت سایه فعال است.</strong> کمپین اسکن و برنامه‌ریزی را انجام می‌دهد اما هیچ محتوایی را تغییر نمی‌دهد و چیزی به گوگل ارسال نمی‌کند. برای اجرای واقعی، آن را در <a href="<?php echo esc_url( self::page_url( 'gso-settings' ) ); ?>">تنظیمات</a> خاموش کنید.</p>
				</div>
			<?php endif; ?>

			<div class="gso-grid gso-grid-4">
				<div class="gso-card gso-campaign-status">
					<h2>وضعیت کمپین</h2>
					<p><strong><?php echo esc_html( (string) ( $st['enabled'] ? ( 'completed' === $status ? 'کامل‌شده' : ( 'paused' === $status ? 'متوقف موقت' : ( 'running' === $status ? 'در حال اجرا' : $status ) ) ) : 'خاموش' ) ); ?></strong></p>
					<p class="gso-muted"><?php echo $s['started'] ? 'روز ' . esc_html( (string) $s['day'] ) . ' از ' . esc_html( (string) $s['days'] ) : 'هنوز شروع نشده'; ?></p>
					<div class="gso-progress"><span style="width:<?php echo esc_attr( (string) ( $s['started'] ? $s['percent'] : 0 ) ); ?>%"></span></div>
					<div class="gso-actions">
						<?php if ( 'running' !== $status ) : ?>
							<button type="button" class="button button-primary" data-gso-task="campaign_start"><?php echo 'paused' === $status ? 'ادامهٔ کمپین' : 'شروع کمپین'; ?></button>
						<?php endif; ?>
						<?php if ( 'running' === $status ) : ?>
							<button type="button" class="button" data-gso-task="campaign_run">اجرای یک چرخهٔ الان</button>
							<button type="button" class="button" data-gso-task="campaign_pause">توقف موقت</button>
						<?php endif; ?>
						<?php if ( ! empty( $st['enabled'] ) ) : ?>
							<button type="button" class="button gso-danger" data-gso-task="campaign_stop" data-gso-confirm="کمپین کاملاً خاموش شود؟ موارد تأییدشده از دست نمی‌روند.">خاموش کردن</button>
						<?php endif; ?>
					</div>
					<p class="gso-muted">پس از شروع، هیچ اپراتوری لازم نیست: اسکن، اصلاح، بازبینی و معرفی به گوگل خودکار انجام می‌شود.</p>
				</div>

				<div class="gso-card">
					<h2>امروز</h2>
					<ul class="gso-stat-list">
						<li>اصلاح امروز <strong><?php echo esc_html( (string) $s['fix_today'] ); ?>/<?php echo esc_html( (string) $s['fix_limit'] ); ?></strong></li>
						<li>تأیید امروز <strong><?php echo esc_html( (string) $s['verify_today'] ); ?></strong></li>
						<li>ارسال به گوگل امروز <strong><?php echo esc_html( (string) $s['index_today'] ); ?>/<?php echo esc_html( (string) $s['index_limit'] ); ?></strong></li>
						<li>اسکن امروز <strong><?php echo $s['scanned_today'] ? 'انجام شد' : 'در انتظار'; ?></strong></li>
					</ul>
					<p class="gso-muted">امتیاز سلامت: <strong><?php echo esc_html( (string) $s['health'] ); ?></strong> — ایراد خودکار باز: <strong><?php echo esc_html( (string) $s['counts']['open_auto'] ); ?></strong></p>
				</div>

				<div class="gso-card">
					<h2>راستی‌آزمایی</h2>
					<ul class="gso-stat-list">
						<li>در انتظار تأیید <strong><?php echo esc_html( (string) $s['counts']['verifying'] ); ?></strong></li>
						<li>تأییدشده <strong><?php echo esc_html( (string) $s['counts']['confirmed'] ); ?></strong></li>
						<li>نیازمند بازبینی <strong><?php echo esc_html( (string) $s['counts']['needs_review'] ); ?></strong></li>
						<li>اصلاح‌های قدیمی در نوبت بازبینی <strong><?php echo esc_html( (string) $s['counts']['legacy_fixed'] ); ?></strong></li>
						<li>موارد دستی/داده‌ای <strong><?php echo esc_html( (string) $s['counts']['open_manual'] ); ?></strong></li>
					</ul>
					<p class="gso-muted">هر اصلاح <?php echo esc_html( (string) $s['verify_passes'] ); ?> بار (موارد حساس ۳ بار) با فاصلهٔ زمانی بازبینی می‌شود.</p>
				</div>

				<div class="gso-card">
					<h2>معرفی به گوگل</h2>
					<?php if ( ! $s['index_enabled'] ) : ?>
						<p class="gso-warning">ارسال به گوگل خاموش است؛ در <a href="<?php echo esc_url( self::page_url( 'gso-settings' ) ); ?>">تنظیمات</a> روشن کنید. آدرس‌ها در صف می‌مانند و گم نمی‌شوند.</p>
					<?php elseif ( ! $s['index_ready'] ) : ?>
						<p class="gso-warning">اعتبارنامهٔ Service Account تنظیم نشده است؛ در تنظیمات فایل JSON را وارد کنید.</p>
					<?php else : ?>
						<p class="gso-muted">حساب سرویس: <code dir="ltr"><?php echo esc_html( $s['index_email'] ); ?></code></p>
					<?php endif; ?>
					<ul class="gso-stat-list">
						<li>در انتظار ارسال <strong><?php echo esc_html( (string) $s['index']['pending'] ); ?></strong></li>
						<li>ارسال موفق <strong><?php echo esc_html( (string) $s['index']['sent'] ); ?></strong></li>
						<li>ناموفق <strong><?php echo esc_html( (string) $s['index']['failed'] ); ?></strong></li>
					</ul>
					<div class="gso-actions">
						<button type="button" class="button" data-gso-task="index_test">تست اتصال گوگل</button>
						<button type="button" class="button" data-gso-task="index_run">ارسال موارد در انتظار</button>
						<button type="button" class="button" data-gso-task="index_retry">تلاش مجدد ناموفق‌ها</button>
					</div>
				</div>
			</div>

			<div class="gso-card gso-gsc-card">
				<h2>Google Search Console — ترافیک واقعی و وضعیت ایندکس</h2>
				<?php if ( ! $gsc['enabled'] ) : ?>
					<p class="gso-warning">اتصال Search Console خاموش است. با روشن‌کردن آن در <a href="<?php echo esc_url( self::page_url( 'gso-settings' ) ); ?>">تنظیمات</a>، عملکرد واقعی هر صفحه (کلیک، نمایش، رتبه) و وضعیت ایندکس خوانده می‌شود و در هر سطح شدت، صفحات پرترافیک زودتر اصلاح می‌شوند.</p>
				<?php elseif ( ! $gsc['ready'] ) : ?>
					<p class="gso-warning">برای استفاده، همان فایل JSON سرویس‌اکانت را در تنظیمات وارد کنید و ایمیل آن را در Search Console به‌عنوان کاربر Full یا Restricted اضافه کنید.</p>
				<?php else : ?>
					<p class="gso-muted">ملک: <code dir="ltr"><?php echo esc_html( $gsc['property'] ); ?></code>
						<?php if ( '' !== $gsc['start'] ) : ?>— بازهٔ <?php echo esc_html( $gsc['start'] ); ?> تا <?php echo esc_html( $gsc['end'] ); ?><?php endif; ?>
						— آخرین به‌روزرسانی: <?php echo esc_html( $gsc['fetched'] > 0 ? human_time_diff( $gsc['fetched'], time() ) . ' پیش' : 'هنوز انجام نشده' ); ?>
					</p>
					<?php if ( '' !== $gsc['error'] ) : ?>
						<p class="gso-warning">خطای دریافت: <?php echo esc_html( $gsc['error'] ); ?></p>
					<?php endif; ?>

					<div class="gso-grid gso-grid-2">
						<div>
							<ul class="gso-stat-list">
								<li>کلیک <strong><?php echo esc_html( number_format_i18n( (int) $gsc['totals']['clicks'] ) ); ?></strong></li>
								<li>نمایش <strong><?php echo esc_html( number_format_i18n( (int) $gsc['totals']['impressions'] ) ); ?></strong></li>
								<li>CTR میانگین <strong><?php echo esc_html( (string) $gsc['totals']['ctr'] ); ?>%</strong></li>
								<li>صفحات با داده <strong><?php echo esc_html( (string) $gsc['pages'] ); ?></strong></li>
								<li>اولویت بر پایهٔ ترافیک <strong><?php echo $gsc['priority'] ? 'فعال' : 'غیرفعال'; ?></strong></li>
							</ul>
							<?php if ( ! empty( $gsc['top'] ) ) : ?>
								<table class="widefat striped gso-table">
									<thead><tr><th>پرترافیک‌ترین صفحه</th><th>کلیک</th><th>نمایش</th><th>رتبه</th></tr></thead>
									<tbody>
									<?php foreach ( $gsc['top'] as $page ) : ?>
										<tr>
											<td class="gso-url-cell" dir="ltr"><code><?php echo esc_html( (string) $page['url'] ); ?></code></td>
											<td><?php echo esc_html( number_format_i18n( (int) $page['clicks'] ) ); ?></td>
											<td><?php echo esc_html( number_format_i18n( (int) $page['impressions'] ) ); ?></td>
											<td><?php echo esc_html( (string) $page['position'] ); ?></td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
							<?php endif; ?>
						</div>
						<div>
							<p><strong>وضعیت واقعی ایندکس (URL Inspection)</strong></p>
							<ul class="gso-stat-list">
								<li>ایندکس‌شده (PASS) <strong><?php echo esc_html( (string) $gsc['index']['counts']['PASS'] ); ?></strong></li>
								<li>جزئی (PARTIAL) <strong><?php echo esc_html( (string) $gsc['index']['counts']['PARTIAL'] ); ?></strong></li>
								<li>ایندکس‌نشده (FAIL) <strong><?php echo esc_html( (string) $gsc['index']['counts']['FAIL'] ); ?></strong></li>
								<li>نامشخص <strong><?php echo esc_html( (string) ( (int) $gsc['index']['counts']['NEUTRAL'] + (int) $gsc['index']['counts']['VERDICT_UNSPECIFIED'] ) ); ?></strong></li>
							</ul>
							<?php if ( ! empty( $gsc['index']['rows'] ) ) : ?>
								<table class="widefat striped gso-table">
									<thead><tr><th>آدرس</th><th>وضعیت</th><th>پوشش</th><th>آخرین خزش</th></tr></thead>
									<tbody>
									<?php foreach ( array_slice( $gsc['index']['rows'], 0, 10, true ) as $row ) : ?>
										<tr>
											<td class="gso-url-cell" dir="ltr"><code><?php echo esc_html( (string) $row['url'] ); ?></code></td>
											<td><?php echo self::verdict_badge( (string) $row['verdict'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escaped internally. ?></td>
											<td class="gso-muted"><?php echo esc_html( '' !== (string) $row['coverage'] ? (string) $row['coverage'] : '—' ); ?></td>
											<td class="gso-nowrap"><?php echo esc_html( '' !== (string) $row['last_crawl'] ? (string) $row['last_crawl'] : '—' ); ?></td>
										</tr>
									<?php endforeach; ?>
									</tbody>
								</table>
							<?php else : ?>
								<p class="gso-muted">هنوز بازرسی ایندکسی انجام نشده؛ با «به‌روزرسانی داده» صفحات دارای ایراد و پرترافیک بازرسی می‌شوند.</p>
							<?php endif; ?>
						</div>
					</div>
				<?php endif; ?>
				<div class="gso-actions">
					<button type="button" class="button" data-gso-task="gsc_test">تست اتصال Search Console</button>
					<button type="button" class="button" data-gso-task="gsc_refresh">به‌روزرسانی داده</button>
				</div>
			</div>

			<div class="gso-grid gso-grid-2">
				<div class="gso-card">
					<h2>موارد در انتظار راستی‌آزمایی</h2>
					<table class="widefat striped gso-table">
						<thead><tr><th>مورد</th><th>ایراد</th><th>سطح</th><th>تلاش</th><th>سررسید</th><th>وضعیت</th></tr></thead>
						<tbody>
						<?php if ( empty( $pending ) ) : ?>
							<tr><td colspan="6" class="gso-muted">موردی در صف راستی‌آزمایی نیست.</td></tr>
						<?php else : ?>
							<?php foreach ( $pending as $row ) : ?>
								<tr>
									<td><?php echo esc_html( GSO_Issues::object_label( (string) $row->object_type, (int) $row->object_id ) ); ?></td>
									<td><?php echo esc_html( GSO_Issues::issue_label( (string) $row->issue_type ) ); ?></td>
									<td><?php echo self::severity_badge( (string) $row->severity ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escaped internally. ?></td>
									<td><?php echo esc_html( (int) $row->verify_attempts . '/' . max( 2, (int) $row->verify_required ) ); ?></td>
									<td class="gso-nowrap"><?php echo esc_html( (string) ( $row->verify_due_at ?: '—' ) ); ?></td>
									<td><?php echo self::verify_badge( (string) $row->verify_state ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge escaped internally. ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
						</tbody>
					</table>
				</div>

				<div class="gso-card">
					<h2>آخرین ارسال‌ها به گوگل</h2>
					<table class="widefat striped gso-table">
						<thead><tr><th>آدرس</th><th>وضعیت</th><th>تلاش</th><th>پیام</th></tr></thead>
						<tbody>
						<?php if ( empty( $indexed ) ) : ?>
							<tr><td colspan="4" class="gso-muted">هنوز آدرسی برای معرفی ثبت نشده است.</td></tr>
						<?php else : ?>
							<?php foreach ( $indexed as $row ) : ?>
								<tr>
									<td class="gso-url-cell" dir="ltr"><code><?php echo esc_html( (string) $row->url ); ?></code></td>
									<td><?php echo esc_html( (string) $row->status ); ?></td>
									<td><?php echo esc_html( (string) $row->attempts ); ?></td>
									<td class="gso-muted"><?php echo esc_html( (string) $row->message ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>

			<div class="gso-card">
				<h2>دفتر کمپین</h2>
				<?php if ( empty( $timeline ) ) : ?>
					<p class="gso-muted">هنوز رویدادی ثبت نشده است.</p>
				<?php else : ?>
					<ul class="gso-timeline">
						<?php foreach ( array_slice( $timeline, 0, 40 ) as $entry ) : ?>
							<li>
								<span class="gso-timeline-day">روز <?php echo esc_html( (string) ( $entry['day'] ?? '' ) ); ?></span>
								<span class="gso-timeline-text"><?php echo esc_html( (string) ( $entry['text'] ?? '' ) ); ?></span>
								<span class="gso-muted gso-nowrap"><?php echo esc_html( (string) ( $entry['date'] ?? '' ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<p class="gso-muted">موارد نیازمند داده یا تصمیم انسانی (مثل قیمت و موجودی محصول) هرگز حدس زده نمی‌شوند؛ فقط گزارش می‌شوند.</p>
			</div>
		</div>
		<?php
	}

	/**
	 * مودال پیش‌نمایش قبل/بعد.
	 */
	private static function render_modal(): void {
		?>
		<div id="gso-modal" class="gso-modal" hidden>
			<div class="gso-modal-box" role="dialog" aria-modal="true" aria-labelledby="gso-modal-title">
				<button type="button" class="gso-modal-close" aria-label="بستن">×</button>
				<h2 id="gso-modal-title">پیش‌نمایش تغییر</h2>
				<div class="gso-modal-body"></div>
				<div class="gso-modal-actions"></div>
			</div>
		</div>
		<?php
	}
}
