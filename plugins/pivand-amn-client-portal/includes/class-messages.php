<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

final class Messages
{
    private Security $security;

    public function __construct(Security $security)
    {
        $this->security = $security;

        add_action('wp_ajax_zdp_send_message', [$this, 'handle_send_message']);
        add_action('wp_ajax_nopriv_zdp_send_message', [$this, 'handle_send_message']);
        add_action('admin_post_zdp_admin_reply', [$this, 'handle_admin_reply']);
    }

    public function handle_send_message(): void
    {
        $this->security->verify_ajax_nonce();

        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'ابتدا وارد پنل شوید.']);
        }

        $user_id = get_current_user_id();
        $text    = isset($_POST['message_text']) ? sanitize_textarea_field(wp_unslash($_POST['message_text'])) : '';

        if (mb_strlen(trim($text)) < 3) {
            wp_send_json_error(['message' => 'متن پیام خیلی کوتاه است.']);
        }

        if (!$this->security->allow('message_' . $user_id, 10, 3600)) {
            wp_send_json_error(['message' => 'تعداد پیام‌های ارسالی شما در این ساعت زیاد بوده. کمی صبر کنید.']);
        }

        global $wpdb;
        $inserted = $wpdb->insert(Installer::table('messages'), [
            'user_id'      => $user_id,
            'message_text' => $text,
            'status'       => 'خوانده نشده',
            'created_at'   => now_utc(),
        ], ['%d', '%s', '%s', '%s']);

        if ($inserted === false) {
            // قبلاً نتیجه‌ی insert اصلاً چک نمی‌شد؛ اگر واقعاً شکست می‌خورد
            // (خطای دیتابیس)، کاربر پیام موفقیت می‌دید ولی هیچ رکوردی ذخیره
            // نشده بود و پیام برای همیشه گم می‌شد. همان الگوی اصلاح‌شده در
            // Survey::handle_submit اینجا هم اعمال شد.
            error_log('ZDP Message insert failed: ' . $wpdb->last_error);
            wp_send_json_error(['message' => 'خطایی در ارسال پیام رخ داد. لطفاً دوباره تلاش کنید.']);
        }

        audit_log('message_sent_by_client', ['user_id' => $user_id, 'msg_id' => (int) $wpdb->insert_id]);
        do_action('zdp_client_message_received', (int) $wpdb->insert_id, $user_id, 'site');
        wp_send_json_success(['message' => 'پیام شما ارسال شد.']);
    }

    /**
     * پاسخ ادمین از طریق admin-post.php با nonce اختصاصیِ هر پیام و الگوی
     * PRG (redirect بعد از POST) تا رفرش صفحه‌ی ادمین باعث ارسال دوباره‌ی
     * فرم و پاسخ تکراری نشود — دقیقاً همان باگ resubmission که در
     * pivand-amn-panel رفع شد.
     */
    public function handle_admin_reply(): void
    {
        // ۱.۲۲.۱: پذیرش (zdp_manage_bookings) هم تب پیام‌ها را می‌بیند و پاسخ می‌دهد؛
        // مدیران از طریق Reception_Role::grant_to_managers همین قابلیت را دارند.
        Reception_Role::require_can();

        $msg_id = isset($_POST['msg_id']) ? (int) $_POST['msg_id'] : 0;
        check_admin_referer('zdp_reply_action_' . $msg_id, 'zdp_reply_nonce');

        $reply = isset($_POST['admin_reply_text']) ? sanitize_textarea_field(wp_unslash($_POST['admin_reply_text'])) : '';

		$this->reply($msg_id, $reply);

		wp_safe_redirect(add_query_arg('zdp_notice', 'reply_sent', wp_get_referer() ?: admin_url('admin.php?page=zdp-admin')));
        exit;
    }

    /**
	 * پاسخ به پیام مراجع — قرارداد عمومی برای داشبورد یکپارچه.
	 * همان منطق قبلی handler، بدون redirect و بدون بررسی nonce (که در لایهٔ
	 * فراخواننده انجام می‌شود). صفر ردیف یعنی پیام وجود ندارد.
	 */
	public function reply(int $msg_id, string $reply): bool
	{
		$reply = trim(sanitize_textarea_field($reply));

		if ($msg_id <= 0 || $reply === '') {
			return false;
		}

		global $wpdb;
		// ۱.۲۲.۰: متن قبلی برای تشخیص «پاسخ تازه» (ارسال دوباره‌ی همان متن به بله نمی‌رود).
		$previous = $wpdb->get_row($wpdb->prepare(
			'SELECT user_id, admin_reply FROM ' . Installer::table('messages') . ' WHERE id = %d',
			$msg_id
		));
		// ۱.۲۲.۱: چه کسی و کی پاسخ داد (پیشخوان، داشبورد یکپارچه یا دکمه‌ی پذیرش در بله).
		$actor   = (int) get_current_user_id();
		$updated = $wpdb->update(
			Installer::table('messages'),
			['admin_reply' => $reply, 'status' => 'پاسخ داده شده', 'replied_by' => $actor, 'replied_at' => now_utc()],
			['id' => $msg_id],
			['%s', '%s', '%d', '%s'],
			['%d']
		);

		if ((int) $updated > 0) {
			audit_log('message_replied', ['msg_id' => $msg_id, 'actor_id' => $actor]);
			// ۱.۲۲.۰: پاسخ تازه (نه ارسال دوباره‌ی همان متن) به گفتگوهای بله‌ی متصل مراجع هم می‌رود.
			if ($previous && (string) $previous->admin_reply !== $reply) {
				do_action('zdp_message_replied', $msg_id, (int) $previous->user_id, $reply);
			}
			return true;
		}

		/* پاسخ یکسان، affected rows صفر می‌دهد؛ وجود پیام کافی است. */
		$exists = (int) $wpdb->get_var($wpdb->prepare(
			'SELECT id FROM ' . Installer::table('messages') . ' WHERE id = %d',
			$msg_id
		));

		if ($exists > 0) {
			audit_log('message_replied', ['msg_id' => $msg_id, 'actor_id' => $actor]);
			return true;
		}

		return false;
	}

	/**
	 * ۱.۲۲.۱ — «پاسخ توسط … در …» (به وقت تهران)؛ '' اگر پاسخ‌دهنده ثبت نشده
	 * (پاسخ‌های پیش از ۱.۲۲.۱).
	 */
	public static function reply_meta_label(object $m): string
	{
		$by = (int) ($m->replied_by ?? 0);
		$at = (string) ($m->replied_at ?? '');
		if ($by <= 0 && $at === '') {
			return '';
		}
		$user = $by > 0 && function_exists('get_userdata') ? get_userdata($by) : null;
		$who  = $user ? (string) $user->display_name : 'پذیرش';
		$out  = 'پاسخ توسط ' . $who;
		if ($at !== '' && strtotime($at . ' UTC') !== false) {
			$d = (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Tehran'));
			[, $jm, $jd] = Jalali::to_jalali((int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j'));
			$out .= ' — ' . Payment_Hold::fa_digits((string) $jd) . ' ' . Jalali::month_name((int) $jm) . ' ساعت ' . Payment_Hold::fa_digits($d->format('H:i'));
		}

		return $out;
	}

	public function get_messages_for_user(int $user_id): array
    {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Installer::table('messages') . ' WHERE user_id = %d ORDER BY created_at DESC',
            $user_id
        ));
    }

    /**
     * یک پیام به‌همراه شمارهٔ موبایل صاحبش — قرارداد عمومی برای داشبورد
     * یکپارچه تا پیش از ثبت پاسخ، دامنهٔ پروندهٔ مراجع را بررسی کند.
     */
    public function get_message(int $msg_id): ?object
    {
        if ($msg_id <= 0) {
            return null;
        }

        global $wpdb;
        $table = Installer::table('messages');
        $usermeta = $wpdb->usermeta;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT m.*, COALESCE(um_c.meta_value, um_z.meta_value) AS mobile
             FROM $table m
             LEFT JOIN $usermeta um_c ON um_c.user_id = m.user_id AND um_c.meta_key = 'cellphone'
             LEFT JOIN $usermeta um_z ON um_z.user_id = m.user_id AND um_z.meta_key = 'zdp_mobile'
             WHERE m.id = %d",
            $msg_id
        ));

        return $row ?: null;
    }

    public function get_all_messages(int $limit = 100): array
    {
        global $wpdb;
        $table = Installer::table('messages');
        $usermeta = $wpdb->usermeta;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT m.*, COALESCE(um_c.meta_value, um_z.meta_value) AS mobile
             FROM $table m
             LEFT JOIN $usermeta um_c ON um_c.user_id = m.user_id AND um_c.meta_key = 'cellphone'
             LEFT JOIN $usermeta um_z ON um_z.user_id = m.user_id AND um_z.meta_key = 'zdp_mobile'
             ORDER BY m.created_at DESC LIMIT %d",
            $limit
        ));
    }
}
