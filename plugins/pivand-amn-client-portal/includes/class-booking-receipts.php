<?php

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۱۷.۰ — چند رسید برای پرداخت هر نوبت (کارت‌به‌کارت).
 *
 * قبلاً هر نوبت فقط یک ستون receipt_path داشت و رسید تازه جای قبلی را
 * می‌گرفت. حالا هر رسید یک ردیف در zdp_booking_receipts است با وضعیت
 * pending / accepted / rejected / void، دلیل رد، بررسی‌کننده و زمان. ستون
 * receipt_path همچنان به آخرین رسیدِ در انتظار اشاره می‌کند تا کدهای قبلی
 * (پنل، ربات، دکمه‌ی «تایید واریز») بدون تغییر کار کنند؛ با رد شدن همه‌ی
 * رسیدهای در انتظار خالی می‌شود تا مراجع دوباره فرم آپلود را ببیند. هیچ
 * فایلی حذف نمی‌شود (شواهد مالی).
 */
final class Booking_Receipts
{
    public const PENDING  = 'pending';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const VOID     = 'void';

    public const LABELS = [
        self::PENDING  => 'در انتظار بررسی',
        self::ACCEPTED => 'پذیرفته شد',
        self::REJECTED => 'رد شد',
        self::VOID     => 'بی‌اثر',
    ];

    private static function table(): string
    {
        return Installer::table('booking_receipts');
    }

    public static function get(int $receipt_id): ?object
    {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $receipt_id));

        return $r ?: null;
    }

    /** @return array<int, object> */
    public static function for_booking(int $booking_id): array
    {
        global $wpdb;

        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE booking_id = %d ORDER BY id ASC',
            $booking_id
        ));
    }

    /**
     * @param int[] $ids
     * @return array<int, array<int, object>>
     */
    public static function for_bookings(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        global $wpdb;
        $out = [];
        foreach ((array) $wpdb->get_results('SELECT * FROM ' . self::table() . ' WHERE booking_id IN (' . implode(',', $ids) . ') ORDER BY id ASC') as $r) {
            $out[(int) $r->booking_id][] = $r;
        }

        return $out;
    }

    /** آخرین رسید ردشده‌ی نوبت، اگر بعد از آن رسید در انتظاری نیامده باشد. */
    public static function latest_rejection(int $booking_id): ?object
    {
        $list = self::for_booking($booking_id);
        $last = $list ? end($list) : null;

        return ($last && $last->status === self::REJECTED) ? $last : null;
    }

    /** برای نگاشت status «در انتظار تایید واریز»: pending | rejected | null (بدون ردیف). */
    public static function hint_for(int $booking_id): ?string
    {
        global $wpdb;
        $t = self::table();
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE booking_id = %d AND status = %s", $booking_id, self::PENDING)) > 0) {
            return 'pending';
        }
        $last = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM $t WHERE booking_id = %d ORDER BY id DESC LIMIT 1", $booking_id));
        if ($last === self::REJECTED) {
            return 'rejected';
        }

        return $last === '' ? null : 'none';
    }

    /** صدا زده از Booking::save_receipt (هر دو مسیر پنل و ربات). */
    public static function record(int $booking_id, int $user_id, string $relative_path, string $channel = 'site'): int
    {
        global $wpdb;
        $wpdb->insert(self::table(), [
            'booking_id'  => $booking_id,
            'user_id'     => $user_id,
            'file_path'   => mb_substr($relative_path, 0, 255),
            'channel'     => mb_substr(sanitize_key($channel), 0, 20),
            'status'      => self::PENDING,
            'created_at'  => now_utc(),
        ]);
        $id = (int) $wpdb->insert_id;

        Booking_State::apply($booking_id, [
            'booking_state' => Booking_State::AWAITING_RECEPTION,
            'payment_state' => Booking_State::PAY_RECEIPT_SUBMITTED,
        ], 'رسید واریز ارسال شد (' . $channel . ')', ['force' => true]);
        do_action('zdp_booking_receipt_recorded', $id, $booking_id, $user_id, false);

        return $id;
    }

    /**
     * ۱.۲۱.۰ — رسید دیرهنگام برای نوبتی که با پایان مهلت پرداخت «ناموفق» ماند
     * (بازه دیگر آزاد نبود): رسید (شواهد مالی) ثبت می‌شود تا پذیرش برای
     * برگشت وجه/زمان دیگر بررسی کند، ولی حالت نوبت عوض نمی‌شود.
     */
    public static function record_late(int $booking_id, int $user_id, string $relative_path, string $channel = 'site'): int
    {
        global $wpdb;
        $wpdb->insert(self::table(), [
            'booking_id'  => $booking_id,
            'user_id'     => $user_id,
            'file_path'   => mb_substr($relative_path, 0, 255),
            'channel'     => mb_substr(sanitize_key($channel), 0, 20),
            'status'      => self::PENDING,
            'created_at'  => now_utc(),
        ]);
        $id = (int) $wpdb->insert_id;
        audit_log('booking_late_receipt_stored', ['booking_id' => $booking_id]);
        do_action('zdp_booking_receipt_recorded', $id, $booking_id, $user_id, true);

        return $id;
    }

    /**
     * رد یک رسید با دلیل (الزامی). اگر رسید در انتظار دیگری نماند، نوبت به
     * «منتظر پرداخت / رسید رد شد» برمی‌گردد، receipt_path خالی می‌شود و مراجع
     * در پنل و (اگر متصل است) در بله باخبر می‌شود.
     *
     * @return array{success: bool, message: string}
     */
    public static function reject(int $receipt_id, string $reason): array
    {
        $reason = trim(sanitize_textarea_field($reason));
        if (mb_strlen($reason) < 3) {
            return ['success' => false, 'message' => 'دلیل رد رسید را بنویسید (دست‌کم ۳ حرف).'];
        }
        global $wpdb;
        $r = self::get($receipt_id);
        if (!$r || $r->status !== self::PENDING) {
            return ['success' => false, 'message' => 'این رسید در انتظار بررسی نیست.'];
        }
        $n = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET status = %s, rejection_reason = %s, reviewed_by = %d, reviewed_at = %s WHERE id = %d AND status = %s',
            self::REJECTED,
            mb_substr($reason, 0, 500),
            get_current_user_id(),
            now_utc(),
            $receipt_id,
            self::PENDING
        ));
        if ((int) $n !== 1) {
            return ['success' => false, 'message' => 'این رسید هم‌زمان بررسی شد.'];
        }
        $booking_id = (int) $r->booking_id;
        audit_log('booking_receipt_rejected', ['booking_id' => $booking_id, 'receipt_id' => $receipt_id]);

        $still = self::latest_pending($booking_id);
        $bt    = Installer::table('bookings');
        $hold  = null;
        if ($still) {
            $wpdb->update($bt, ['receipt_path' => (string) $still->file_path], ['id' => $booking_id], ['%s'], ['%d']);
        } else {
            $wpdb->query($wpdb->prepare("UPDATE $bt SET receipt_path = '', receipt_uploaded_at = NULL WHERE id = %d", $booking_id));
            $status = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM $bt WHERE id = %d", $booking_id));
            if ($status === Payment_Hold::STATUS_CARD) {
                Booking_State::apply($booking_id, [
                    'booking_state' => Booking_State::PENDING_PAYMENT,
                    'payment_state' => Booking_State::PAY_RECEIPT_REJECTED,
                ], 'رسید رد شد: ' . $reason);
                // ۱.۲۱.۰: مهلت پرداخت تازه برای ارسال رسید درست.
                $hold = Payment_Hold::reset_after_rejection($booking_id);
            }
        }

        self::notify_client((int) $r->user_id, $booking_id, $reason, $hold !== null ? Payment_Hold::creation_text($hold) : '');

        return ['success' => true, 'message' => 'رسید رد شد و به مراجع اطلاع داده شد.'];
    }

    /**
     * پذیرش رسیدهای در انتظار نوبت (پرداخت روشن شد). اگر $confirm، همان‌جا
     * تأیید نهایی پذیرش هم انجام می‌شود (رفتار دکمه‌ی یک‌کلیکی قبلی).
     *
     * @return array{success: bool, message: string}
     */
    public static function accept(int $receipt_id, bool $confirm = true): array
    {
        $r = self::get($receipt_id);
        if (!$r || $r->status !== self::PENDING) {
            return ['success' => false, 'message' => 'این رسید در انتظار بررسی نیست.'];
        }
        $booking_id = (int) $r->booking_id;
        self::accept_pending_for_booking($booking_id);
        Booking_State::apply($booking_id, ['payment_state' => Booking_State::PAY_PAID], 'واریز تأیید شد');
        if (!$confirm) {
            return ['success' => true, 'message' => 'واریز تأیید شد؛ نوبت منتظر تأیید نهایی پذیرش است.'];
        }

        return Booking_State::reception_approve($booking_id, 'تأیید واریز');
    }

    /** همه‌ی رسیدهای در انتظار نوبت را «پذیرفته» علامت می‌زند (idempotent). */
    public static function accept_pending_for_booking(int $booking_id): int
    {
        global $wpdb;
        $n = (int) $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET status = %s, reviewed_by = %d, reviewed_at = %s WHERE booking_id = %d AND status = %s',
            self::ACCEPTED,
            get_current_user_id(),
            now_utc(),
            $booking_id,
            self::PENDING
        ));
        if ($n > 0) {
            audit_log('booking_receipts_accepted', ['booking_id' => $booking_id, 'count' => $n]);
        }

        return $n;
    }

    /** ۱.۲۲.۰ — آخرین رسیدِ در انتظار بررسی یک نوبت (برای دکمه‌های هشدار پذیرش در بله). */
    public static function pending_for_booking(int $booking_id): ?object
    {
        return self::latest_pending($booking_id);
    }

    private static function latest_pending(int $booking_id): ?object
    {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE booking_id = %d AND status = %s ORDER BY id DESC LIMIT 1',
            $booking_id,
            self::PENDING
        ));

        return $r ?: null;
    }

    /** اعلان رد رسید: صندوق پیام پنل + ربات بله (اگر گفتگو متصل است). */
    public static function notify_client(int $user_id, int $booking_id, string $reason, string $deadline_text = ''): void
    {
        global $wpdb;
        $text = 'رسید واریز نوبت شماره ' . $booking_id . ' توسط پذیرش رد شد. لطفاً رسید درست را از تب «نوبت‌ها» دوباره ارسال کنید.'
            . ($deadline_text !== '' ? ' ' . $deadline_text : '');
        $wpdb->insert(Installer::table('messages'), [
            'user_id'      => $user_id,
            'message_text' => '[پذیرش] ' . $text,
            'admin_reply'  => 'دلیل: ' . $reason,
            'status'       => 'پاسخ داده شده',
            'created_at'   => now_utc(),
        ]);
        if (class_exists('Pam_Bot') && method_exists('Pam_Bot', 'notify_user')) {
            \Pam_Bot::notify_user($user_id, '⚠️ ' . $text . "\nدلیل: " . $reason);
        }
        do_action('zdp_booking_receipt_rejected', $booking_id, $user_id, $reason);
    }

    /** پرکردن اولیه: رسید موجود روی یک نوبت قدیمی، یک ردیف می‌گیرد. */
    public static function backfill_row(object $row): void
    {
        if (empty($row->receipt_path)) {
            return;
        }
        global $wpdb;
        $exists = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . self::table() . ' WHERE booking_id = %d', (int) $row->id));
        if ($exists > 0) {
            return;
        }
        $status = match ((string) $row->status) {
            'در انتظار تایید واریز' => self::PENDING,
            'تایید شده', 'فعال', 'انجام شده', 'عدم حضور' => self::ACCEPTED,
            default => self::VOID,
        };
        $wpdb->insert(self::table(), [
            'booking_id' => (int) $row->id,
            'user_id'    => (int) $row->user_id,
            'file_path'  => (string) $row->receipt_path,
            'channel'    => 'legacy',
            'status'     => $status,
            'created_at' => !empty($row->receipt_uploaded_at) ? (string) $row->receipt_uploaded_at : now_utc(),
        ]);
    }
}
