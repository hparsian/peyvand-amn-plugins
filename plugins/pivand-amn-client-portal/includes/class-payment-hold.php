<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۲۱.۰ — مهلت پرداخت (payment hold) برای نوبت‌های پرداخت‌نشده.
 *
 * مشکل: نوبت کارت‌به‌کارت («در انتظار تایید واریز») هیچ‌وقت منقضی نمی‌شد؛ اگر
 * مراجع واریز نمی‌کرد، همان بازه برای همیشه قفل می‌ماند. حالا هر نوبتِ نیازمند
 * پرداخت (کارت‌به‌کارت یا درگاه) هنگام ساخت یک ستون hold_expires_at (UTC)
 * می‌گیرد = اکنون + zdp_payment_hold_minutes (پیش‌فرض ۳۰، ۰ = خاموش).
 *
 * - اشغال بازه: نوبتِ پرداخت‌نشده‌ای که مهلتش گذشته، حتی پیش از اجرای کرون،
 *   «آزاد» حساب می‌شود (occupied_clause).
 * - ارسال رسید / پرداخت موفق: hold_expires_at خالی می‌شود (بازه تا تصمیم پذیرش می‌ماند).
 * - رد آخرین رسید در انتظار: مهلت تازه.
 * - کرون ۵ دقیقه‌ای: انقضای شرطی و idempotent + یادآوری یک‌باره ~۱۰ دقیقه مانده.
 * - رسید دیرهنگام: اگر بازه هنوز آزاد باشد نوبت برمی‌گردد، وگرنه رسید ذخیره و
 *   پذیرش برای برگشت وجه/زمان دیگر باخبر می‌شود.
 *
 * ردیف‌های قدیمی (پیش از ۱.۲۱.۰) hold_expires_at = NULL دارند و رفتارشان عوض نمی‌شود.
 */
final class Payment_Hold
{
    public const OPTION_MINUTES  = 'zdp_payment_hold_minutes';
    public const DEFAULT_MINUTES = 30;
    public const MIN_MINUTES     = 5;
    public const MAX_MINUTES     = 1440;

    public const OPTION_CAP  = 'zdp_max_unpaid_bookings_per_client';
    public const DEFAULT_CAP = 1;
    public const MAX_CAP     = 20;

    /** وضعیت‌های status قدیمی که «پرداخت‌نشده» هستند و مهلت دارند. */
    public const UNPAID_STATUSES = ['در انتظار تایید واریز', 'در انتظار پرداخت'];

    public const STATUS_CARD    = 'در انتظار تایید واریز';
    public const STATUS_GATEWAY = 'در انتظار پرداخت';
    public const STATUS_FAILED  = 'ناموفق';

    /** یادآوری وقتی حدوداً این‌قدر دقیقه مانده است. */
    public const REMINDER_MINUTES = 10;

    /** قاعده‌ی قدیمی زرین‌پال برای ردیف‌های بدون مهلت (هم‌ارز Booking::PENDING_PAYMENT_EXPIRE_MINUTES). */
    public const LEGACY_GATEWAY_EXPIRE_MINUTES = 30;

    public const CRON_HOOK     = 'zdp_expire_payment_holds';
    public const CRON_SCHEDULE = 'zdp_every_five_minutes';

    /** رسید دیرهنگام تا این مدت بعد از انقضا پذیرفته می‌شود (ساعت). */
    public const LATE_RECEIPT_WINDOW_HOURS = 48;

    public const BTN_BOOK = '📅 رزرو نوبت';

    // ───────────────────────────── تنظیمات ─────────────────────────────

    public static function minutes(): int
    {
        $raw = get_option(self::OPTION_MINUTES, self::DEFAULT_MINUTES);

        return self::sanitize_minutes($raw, self::DEFAULT_MINUTES);
    }

    public static function enabled(): bool
    {
        return self::minutes() > 0;
    }

    /** ۰ = خاموش؛ در غیر این صورت ۵..۱۴۴۰. مقدار خالی/نامعتبر → مقدار فعلی. */
    public static function sanitize_minutes($raw, int $current): int
    {
        $s = trim(normalize_digits((string) $raw));
        if ($s === '' || !preg_match('/^\d+$/', $s)) {
            return $current;
        }
        $n = (int) $s;
        if ($n === 0) {
            return 0;
        }

        return max(self::MIN_MINUTES, min(self::MAX_MINUTES, $n));
    }

    public static function cap(): int
    {
        return self::sanitize_cap(get_option(self::OPTION_CAP, self::DEFAULT_CAP), self::DEFAULT_CAP);
    }

    /** ۰ = خاموش؛ ۱..۲۰. مقدار خالی/نامعتبر → مقدار فعلی. */
    public static function sanitize_cap($raw, int $current): int
    {
        $s = trim(normalize_digits((string) $raw));
        if ($s === '' || !preg_match('/^\d+$/', $s)) {
            return $current;
        }

        return max(0, min(self::MAX_CAP, (int) $s));
    }

    // ───────────────────────────── زمان ─────────────────────────────

    public static function now_ts(): int
    {
        return time();
    }

    public static function utc(int $ts): string
    {
        return gmdate('Y-m-d H:i:s', $ts);
    }

    /** مهلت تازه (UTC) یا null اگر خاموش است. */
    public static function new_expiry(): ?string
    {
        $m = self::minutes();

        return $m > 0 ? self::utc(self::now_ts() + $m * 60) : null;
    }

    private static function bookings_table(): string
    {
        return Installer::table('bookings');
    }

    private static function receipts_table(): string
    {
        return Installer::table('booking_receipts');
    }

    private static function unpaid_in(): string
    {
        return "('" . implode("', '", self::UNPAID_STATUSES) . "')";
    }

    // ───────────────────────────── اشغال بازه ─────────────────────────────

    /**
     * شرط SQL «این ردیف بازه را اشغال کرده». جایگزین
     * status NOT IN ('ناموفق','لغو شده') در همه‌ی کوئری‌های اشغال.
     */
    public static function occupied_clause(string $alias = ''): string
    {
        global $wpdb;
        $p    = $alias !== '' ? $alias . '.' : '';
        $base = "{$p}status NOT IN ('ناموفق', 'لغو شده')";
        if (!self::enabled()) {
            return $base;
        }

        return $base . $wpdb->prepare(
            " AND NOT ({$p}status IN " . self::unpaid_in() . " AND {$p}hold_expires_at IS NOT NULL AND {$p}hold_expires_at < %s)",
            self::utc(self::now_ts())
        );
    }

    /** آیا مهلت پرداخت این ردیفِ پرداخت‌نشده گذشته است (حتی اگر کرون هنوز اجرا نشده)؟ */
    public static function is_expired_row(object $b): bool
    {
        return self::enabled()
            && in_array((string) ($b->status ?? ''), self::UNPAID_STATUSES, true)
            && !empty($b->hold_expires_at)
            && (string) $b->hold_expires_at < self::utc(self::now_ts());
    }

    /** نوبتی که با پایان مهلت پرداخت «ناموفق» شد. */
    public static function is_hold_expired_failure(object $b): bool
    {
        return (string) ($b->status ?? '') === self::STATUS_FAILED && !empty($b->hold_expired_at);
    }

    /** رسید برای این نوبت پذیرفته می‌شود؟ (منتظر رسید، یا منقضی‌شده با مهلت در بازه‌ی رسید دیرهنگام) */
    public static function accepts_receipt(object $b): bool
    {
        if ((string) ($b->status ?? '') === self::STATUS_CARD) {
            return true;
        }
        if (!self::is_hold_expired_failure($b)) {
            return false;
        }

        return (string) $b->hold_expired_at >= self::utc(self::now_ts() - self::LATE_RECEIPT_WINDOW_HOURS * 3600);
    }

    // ───────────────────────────── سقف نوبت پرداخت‌نشده ─────────────────────────────

    public static function count_active_unpaid_holds(int $user_id): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::bookings_table()
            . ' WHERE user_id = %d AND status IN ' . self::unpaid_in() . ' AND hold_expires_at IS NOT NULL AND hold_expires_at >= %s',
            $user_id,
            self::utc(self::now_ts())
        ));
    }

    /** پیام خطا اگر سقف پر است؛ وگرنه null. */
    public static function cap_error(int $user_id): ?string
    {
        $cap = self::cap();
        if ($cap <= 0 || !self::enabled()) {
            return null;
        }
        $n = self::count_active_unpaid_holds($user_id);
        if ($n < $cap) {
            return null;
        }
        audit_log('booking_refused_unpaid_cap', ['user_id' => $user_id, 'count' => $n, 'cap' => $cap]);

        return $cap === 1
            ? 'شما یک نوبت پرداخت‌نشده دارید. لطفاً ابتدا هزینه‌ی همان نوبت را واریز کنید و عکس رسید را بفرستید (یا صبر کنید تا مهلت پرداختش تمام شود)، سپس نوبت تازه بگیرید.'
            : 'شما ' . self::fa_digits((string) $n) . ' نوبت پرداخت‌نشده دارید و بیش از این مجاز نیست. لطفاً ابتدا هزینه‌ی آن نوبت‌ها را واریز کنید و رسید را بفرستید (یا صبر کنید تا مهلتشان تمام شود)، سپس نوبت تازه بگیرید.';
    }

    // ───────────────────────────── رسید / پرداخت ─────────────────────────────

    /** رسید رسید یا پرداخت موفق شد: مهلت برداشته می‌شود (بازه تا تصمیم پذیرش می‌ماند). */
    public static function clear(int $booking_id): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::bookings_table() . ' SET hold_expires_at = NULL WHERE id = %d AND hold_expires_at IS NOT NULL',
            $booking_id
        ));
    }

    /**
     * رسید برای نوبتِ هنوز پرداخت‌نشده‌ای رسید که مهلتش گذشته ولی کرون هنوز آن را
     * منقضی نکرده: داخل قفل بازه مهلت برداشته می‌شود. false یعنی در این فاصله
     * نوبت منقضی شده (مسیر رسید دیرهنگام).
     */
    public static function clear_expired_under_lock(object $b): bool
    {
        global $wpdb;
        $lock = self::lock_name((string) $b->booking_date, (string) $b->booking_time);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return false;
        }
        try {
            $n = (int) $wpdb->query($wpdb->prepare(
                'UPDATE ' . self::bookings_table() . ' SET hold_expires_at = NULL WHERE id = %d AND status IN ' . self::unpaid_in(),
                (int) $b->id
            ));
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }

        return $n === 1;
    }

    /** رد آخرین رسید در انتظار: مهلت تازه (فقط برای نوبتِ کارت‌به‌کارتِ هنوز پرداخت‌نشده). */
    public static function reset_after_rejection(int $booking_id): ?string
    {
        $hold = self::new_expiry();
        if ($hold === null) {
            return null;
        }
        global $wpdb;
        $n = (int) $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::bookings_table() . ' SET hold_expires_at = %s, hold_reminder_sent_at = NULL WHERE id = %d AND status = %s',
            $hold,
            $booking_id,
            self::STATUS_CARD
        ));
        if ($n !== 1) {
            return null;
        }
        audit_log('booking_payment_hold_reset', ['booking_id' => $booking_id]);

        return $hold;
    }

    public static function lock_name(string $date, string $time): string
    {
        // دقیقاً همان نام قفل Booking::create_booking_internal.
        return 'zdp_slot_' . md5($date . '_' . $time);
    }

    /**
     * رسید دیرهنگام برای نوبتی که با پایان مهلت «ناموفق» شده. داخل قفل بازه:
     * اگر بازه آزاد است نوبت به «در انتظار تایید واریز» برمی‌گردد؛ وگرنه ناموفق می‌ماند.
     *
     * @return string revived | slot_taken
     */
    public static function handle_late_receipt(object $b): string
    {
        global $wpdb;
        $t  = self::bookings_table();
        $id = (int) $b->id;

        // نوبتی که زمانش گذشته را نمی‌شود برگرداند.
        $slot_local = substr((string) $b->booking_date, 0, 10) . ' ' . substr((string) $b->booking_time, 0, 5);
        $now_local  = (new \DateTimeImmutable('@' . self::now_ts()))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i');
        if ($slot_local <= $now_local) {
            audit_log('booking_late_receipt_slot_taken', ['booking_id' => $id, 'reason' => 'past']);

            return 'slot_taken';
        }

        $lock = self::lock_name((string) $b->booking_date, (string) $b->booking_time);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            audit_log('booking_late_receipt_slot_taken', ['booking_id' => $id, 'reason' => 'lock']);

            return 'slot_taken';
        }
        $revived = false;
        try {
            $others = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $t WHERE booking_date = %s AND booking_time = %s AND id <> %d AND " . self::occupied_clause(),
                (string) $b->booking_date,
                (string) $b->booking_time,
                $id
            ));
            if ($others === 0) {
                $revived = (int) $wpdb->query($wpdb->prepare(
                    "UPDATE $t SET status = %s, hold_expires_at = NULL, hold_expired_at = NULL WHERE id = %d AND status = %s AND hold_expired_at IS NOT NULL",
                    self::STATUS_CARD,
                    $id,
                    self::STATUS_FAILED
                )) === 1;
            }
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }

        if ($revived) {
            audit_log('booking_late_receipt_revived', ['booking_id' => $id]);
            Booking_State::sync_from_legacy($id, 'رسید دیرهنگام رسید و بازه هنوز آزاد بود', 'client');

            return 'revived';
        }
        audit_log('booking_late_receipt_slot_taken', ['booking_id' => $id, 'reason' => 'taken']);

        return 'slot_taken';
    }

    /** رسید دیرهنگام ولی بازه پر: پیام به مراجع (پنل) + ایمیل به مدیر. */
    public static function notify_late_receipt_slot_taken(object $b): string
    {
        $text = 'رسید واریز نوبت ' . self::booking_when($b) . ' دریافت و ثبت شد، اما مهلت پرداخت این نوبت پیش‌تر تمام شده بود و این زمان دیگر آزاد نیست. همکاران پذیرش برای بازگرداندن وجه یا تعیین زمان دیگر با شما تماس می‌گیرند.';
        self::inbox((int) $b->user_id, $text);
        $admin_email = get_option('admin_email');
        if ($admin_email) {
            wp_mail(
                $admin_email,
                'رسید دیرهنگام برای نوبت منقضی‌شده — برگشت وجه یا زمان دیگر',
                sprintf(
                    "برای نوبت شماره %d رسید واریز بعد از پایان مهلت پرداخت رسید و آن بازه‌ی زمانی دیگر آزاد نیست. نوبت «ناموفق» ماند و رسید ذخیره شد.\nلطفاً با مراجع برای بازگرداندن وجه یا تعیین زمان دیگر هماهنگ کنید (پیشخوان ← پنل مراجعان ← نوبت‌ها).",
                    (int) $b->id
                )
            );
        }

        return $text;
    }

    // ───────────────────────────── انقضا ─────────────────────────────

    /**
     * انقضای شرطی یک نوبت (idempotent): فقط اگر هنوز پرداخت‌نشده، مهلتش گذشته و
     * رسید در انتظاری ندارد. true فقط برای همان یک فراخوانی که ردیف را تغییر داد.
     */
    public static function expire_one(int $booking_id, string $source = 'cron'): bool
    {
        if (!self::enabled()) {
            return false;
        }
        global $wpdb;
        $t   = self::bookings_table();
        $r   = self::receipts_table();
        $now = self::utc(self::now_ts());
        $n   = (int) $wpdb->query($wpdb->prepare(
            "UPDATE $t SET status = %s, hold_expired_at = %s
             WHERE id = %d AND status IN " . self::unpaid_in() . "
               AND hold_expires_at IS NOT NULL AND hold_expires_at < %s
               AND NOT EXISTS (SELECT 1 FROM $r WHERE booking_id = %d AND status = 'pending')",
            self::STATUS_FAILED,
            $now,
            $booking_id,
            $now,
            $booking_id
        ));
        if ($n !== 1) {
            return false;
        }
        Booking_State::sync_from_legacy($booking_id, 'مهلت پرداخت تمام شد', $source);
        audit_log('booking_payment_hold_expired', ['booking_id' => $booking_id, 'source' => $source]);

        return true;
    }

    /** پیش از درج نوبت تازه (داخل قفل): نوبت‌های منقضیِ همان بازه منقضی می‌شوند. @return int[] */
    public static function expire_due_in_slot(string $date, string $time): array
    {
        if (!self::enabled()) {
            return [];
        }
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM ' . self::bookings_table() . ' WHERE booking_date = %s AND booking_time = %s AND status IN ' . self::unpaid_in()
            . ' AND hold_expires_at IS NOT NULL AND hold_expires_at < %s',
            $date,
            $time,
            self::utc(self::now_ts())
        ));
        $done = [];
        foreach ((array) $ids as $id) {
            if (self::expire_one((int) $id, 'system')) {
                $done[] = (int) $id;
            }
        }

        return $done;
    }

    /**
     * اجرای کرون (هر ۵ دقیقه؛ هوک ساعتی قدیمی هم همین را صدا می‌زند).
     *
     * @return array{expired: int[], reminded: int[], legacy_expired: int[]}
     */
    public static function run(): array
    {
        $out = ['expired' => [], 'reminded' => [], 'legacy_expired' => []];
        global $wpdb;
        $t   = self::bookings_table();
        $now = self::utc(self::now_ts());

        if (self::enabled()) {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM $t WHERE status IN " . self::unpaid_in() . ' AND hold_expires_at IS NOT NULL AND hold_expires_at < %s ORDER BY id ASC LIMIT 500',
                $now
            ));
            foreach ((array) $ids as $id) {
                if (self::expire_one((int) $id, 'cron')) {
                    $out['expired'][] = (int) $id;
                    self::notify_expired((int) $id);
                }
            }
            $out['reminded'] = self::send_reminders();
        }

        $out['legacy_expired'] = self::expire_legacy_gateway();

        return $out;
    }

    /**
     * رفتار قدیمی زرین‌پال (پیش از ۱.۲۱.۰): «در انتظار پرداخت» بیش از ۳۰ دقیقه
     * از created_at → ناموفق، بی‌پیام. فقط برای ردیف‌های بدون مهلت (یا وقتی
     * مهلت خاموش است) تا هیچ ردیفی دوبار پردازش نشود.
     *
     * @return int[]
     */
    public static function expire_legacy_gateway(): array
    {
        global $wpdb;
        $t      = self::bookings_table();
        $cutoff = self::utc(self::now_ts() - self::LEGACY_GATEWAY_EXPIRE_MINUTES * 60);
        $scope  = self::enabled() ? ' AND hold_expires_at IS NULL' : '';
        $ids    = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $t WHERE status = %s AND created_at < %s" . $scope,
            self::STATUS_GATEWAY,
            $cutoff
        ));
        $done = [];
        foreach ((array) $ids as $id) {
            $n = (int) $wpdb->query($wpdb->prepare(
                "UPDATE $t SET status = %s WHERE id = %d AND status = %s AND created_at < %s" . $scope,
                self::STATUS_FAILED,
                (int) $id,
                self::STATUS_GATEWAY,
                $cutoff
            ));
            if ($n === 1) {
                audit_log('booking_pending_payment_expired', ['booking_id' => (int) $id]);
                Booking_State::sync_from_legacy((int) $id, 'مهلت پرداخت تمام شد', 'cron');
                $done[] = (int) $id;
            }
        }

        return $done;
    }

    /** یادآوری یک‌باره وقتی ≤ ۱۰ دقیقه مانده (پرچم hold_reminder_sent_at). @return int[] */
    public static function send_reminders(): array
    {
        // با مهلت‌های خیلی کوتاه، یادآوری تقریباً هم‌زمان با پیام ثبت می‌رسید.
        if (self::minutes() <= self::REMINDER_MINUTES + 5) {
            return [];
        }
        global $wpdb;
        $t     = self::bookings_table();
        $r     = self::receipts_table();
        $now   = self::utc(self::now_ts());
        $until = self::utc(self::now_ts() + self::REMINDER_MINUTES * 60);
        $rows  = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id FROM $t b WHERE b.status IN " . self::unpaid_in() . "
               AND b.hold_expires_at IS NOT NULL AND b.hold_expires_at >= %s AND b.hold_expires_at <= %s
               AND b.hold_reminder_sent_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM $r x WHERE x.booking_id = b.id AND x.status = 'pending')
             ORDER BY b.id ASC LIMIT 500",
            $now,
            $until
        ));
        $sent = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $n  = (int) $wpdb->query($wpdb->prepare(
                "UPDATE $t SET hold_reminder_sent_at = %s WHERE id = %d AND hold_reminder_sent_at IS NULL",
                $now,
                $id
            ));
            if ($n !== 1) {
                continue;
            }
            $b = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $id));
            if ($b) {
                self::notify((int) $b->user_id, self::reminder_text($b), '⏰ ');
                audit_log('booking_payment_hold_reminder_sent', ['booking_id' => $id]);
                $sent[] = $id;
            }
        }

        return $sent;
    }

    public static function notify_expired(int $booking_id): void
    {
        global $wpdb;
        $b = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::bookings_table() . ' WHERE id = %d', $booking_id));
        if ($b) {
            self::notify((int) $b->user_id, self::expired_text($b), '⌛️ ');
        }
    }

    // ───────────────────────────── اعلان ─────────────────────────────

    /** همان سازوکار «پرداخت دریافت شد»/«رسید رد شد»: صندوق پیام پنل + بله (اگر متصل). */
    public static function notify(int $user_id, string $text, string $icon = ''): void
    {
        self::inbox($user_id, $text);
        if (class_exists('Pam_Bot') && method_exists('Pam_Bot', 'notify_user')) {
            \Pam_Bot::notify_user($user_id, $icon . $text);
        }
    }

    private static function inbox(int $user_id, string $text): void
    {
        if ($user_id <= 0) {
            return;
        }
        global $wpdb;
        $wpdb->insert(Installer::table('messages'), [
            'user_id'      => $user_id,
            'message_text' => '[پذیرش] ' . $text,
            'admin_reply'  => null,
            'status'       => 'پاسخ داده شده',
            'created_at'   => now_utc(),
        ]);
    }

    // ───────────────────────────── متن‌ها ─────────────────────────────

    public static function fa_digits(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    /** «ساعت ۲۱:۰۵» (به وقت تهران)؛ اگر روز دیگری باشد «۹ دی ساعت ۰۰:۱۰». */
    public static function deadline_label(string $hold_utc): string
    {
        $tz   = new \DateTimeZone('Asia/Tehran');
        $d    = (new \DateTimeImmutable($hold_utc, new \DateTimeZone('UTC')))->setTimezone($tz);
        $now  = (new \DateTimeImmutable('@' . self::now_ts()))->setTimezone($tz);
        $time = 'ساعت ' . self::fa_digits($d->format('H:i'));
        if ($d->format('Y-m-d') === $now->format('Y-m-d')) {
            return $time;
        }
        [, $jm, $jd] = Jalali::to_jalali((int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j'));

        return self::fa_digits((string) $jd) . ' ' . Jalali::month_name((int) $jm) . ' ' . $time;
    }

    /** متن مهلت هنگام ثبت نوبت کارت‌به‌کارت. */
    public static function creation_text(string $hold_utc): string
    {
        return 'تا ' . self::deadline_label($hold_utc) . ' واریز کنید و عکس رسید را بفرستید؛ بعد از آن زمان این نوبت آزاد می‌شود.';
    }

    public static function booking_when(object $b): string
    {
        $date = substr((string) ($b->booking_date ?? ''), 0, 10);
        $time = self::fa_digits(substr((string) ($b->booking_time ?? ''), 0, 5));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            [, $jm, $jd] = Jalali::to_jalali((int) $m[1], (int) $m[2], (int) $m[3]);
            $w           = (int) gmdate('w', (int) strtotime($date . ' 12:00:00 UTC'));

            return Jalali::weekday_name($w) . ' ' . self::fa_digits((string) $jd) . ' ' . Jalali::month_name((int) $jm) . ' ساعت ' . $time;
        }

        return self::fa_digits($date) . ' ساعت ' . $time;
    }

    public static function reminder_text(object $b): string
    {
        $deadline = self::deadline_label((string) $b->hold_expires_at);
        if ((string) $b->status === self::STATUS_GATEWAY) {
            return 'یادآوری: برای پرداخت نوبت ' . self::booking_when($b) . ' تا ' . $deadline . ' فرصت دارید؛ بعد از آن زمان این نوبت آزاد می‌شود.';
        }

        return 'یادآوری: برای واریز و ارسال عکس رسید نوبت ' . self::booking_when($b) . ' تا ' . $deadline . ' فرصت دارید؛ بعد از آن زمان این نوبت آزاد می‌شود.';
    }

    public static function expired_text(object $b): string
    {
        return 'مهلت پرداخت نوبت ' . self::booking_when($b) . ' تمام شد و زمان آزاد شد. برای رزرو دوباره «' . self::BTN_BOOK . '» را بزنید.';
    }

    /** برای فهرست نوبت‌های پیشخوان: «۲۴ دقیقه مانده (تا ساعت ۲۱:۰۵)» یا «مهلت پرداخت تمام شد». */
    public static function admin_label(object $b): string
    {
        if (self::is_hold_expired_failure($b)) {
            return 'مهلت پرداخت تمام شد';
        }
        if (!in_array((string) ($b->status ?? ''), self::UNPAID_STATUSES, true) || empty($b->hold_expires_at)) {
            return '';
        }
        $left = strtotime((string) $b->hold_expires_at . ' UTC') - self::now_ts();
        if ($left <= 0 || !self::enabled()) {
            return self::enabled() ? 'مهلت پرداخت تمام شد' : '';
        }
        $min = (int) ceil($left / 60);

        return self::fa_digits((string) $min) . ' دقیقه تا پایان مهلت پرداخت (' . self::deadline_label((string) $b->hold_expires_at) . ')';
    }
}
