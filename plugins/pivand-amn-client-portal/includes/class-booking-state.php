<?php

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۱۷.۰ — ماشین حالت تدریجی نوبت (فاز ۲).
 *
 * دو ستون افزایشی روی همان جدول نوبت‌ها:
 *  - booking_state: مرحله‌ی نوبت (منتظر پرداخت، منتظر تأیید پذیرش، تأییدشده، …)
 *  - payment_state: وضعیت پرداخت (پرداخت‌نشده، رسید ارسال شد، رسید رد شد، پرداخت‌شده، اعتبار بسته، …)
 *
 * ستون قدیمی status دست‌نخورده و همچنان مرجع همه‌ی کدهای قبلی است (قفل بازه،
 * پنل، ربات، پیامک، بسته‌ها). هر تغییر status با sync_from_legacy() به دو ستون
 * تازه نگاشت می‌شود و هر تغییر در جدول zdp_booking_state_log (چه کسی، کی، چرا)
 * ثبت می‌شود. انتقال‌های صریح از apply() با جدول انتقال‌های مجاز کنترل می‌شوند؛
 * نگاشت از status قدیمی با force انجام می‌شود (status مرجع است) و در تاریخچه
 * با منبع legacy علامت می‌خورد.
 *
 * قانون کسب‌وکار: پرداخت ≠ تأیید. بعد از پرداخت درگاه یا ارسال رسید، نوبت
 * «منتظر تأیید پذیرش» است و تأیید نهایی با پذیرش است. هم‌پوشانی جلسه‌های
 * ۴۵/۹۰ دقیقه را پذیرش دستی مدیریت می‌کند؛ اینجا منطقی برایش نیست.
 */
final class Booking_State
{
    // booking_state
    public const PENDING_PAYMENT    = 'pending_payment';
    public const AWAITING_RECEPTION = 'awaiting_reception';
    public const CONFIRMED          = 'confirmed';
    public const COMPLETED          = 'completed';
    public const NO_SHOW            = 'no_show';
    public const CANCELLED          = 'cancelled';
    public const FAILED             = 'failed';

    // payment_state
    public const PAY_NONE              = 'none';
    public const PAY_UNPAID            = 'unpaid';
    public const PAY_PENDING_GATEWAY   = 'pending_gateway';
    public const PAY_RECEIPT_SUBMITTED = 'receipt_submitted';
    public const PAY_RECEIPT_REJECTED  = 'receipt_rejected';
    public const PAY_PAID              = 'paid';
    public const PAY_PACKAGE_CREDIT    = 'package_credit';
    public const PAY_FAILED            = 'failed';

    /** status قدیمی که نوبتِ «پرداخت‌شده، منتظر تأیید پذیرش» درگاه با آن نگه داشته می‌شود. */
    public const LEGACY_AWAITING_RECEPTION = 'در انتظار بررسی';

    public const BOOKING_LABELS = [
        self::PENDING_PAYMENT    => 'منتظر پرداخت',
        self::AWAITING_RECEPTION => 'منتظر تأیید پذیرش',
        self::CONFIRMED          => 'تأییدشده',
        self::COMPLETED          => 'برگزار شد',
        self::NO_SHOW            => 'عدم حضور',
        self::CANCELLED          => 'لغوشده',
        self::FAILED             => 'ناموفق',
    ];

    public const PAYMENT_LABELS = [
        self::PAY_NONE              => 'بدون پرداخت آنلاین',
        self::PAY_UNPAID            => 'پرداخت‌نشده',
        self::PAY_PENDING_GATEWAY   => 'در درگاه پرداخت',
        self::PAY_RECEIPT_SUBMITTED => 'رسید ارسال شد',
        self::PAY_RECEIPT_REJECTED  => 'رسید رد شد',
        self::PAY_PAID              => 'پرداخت‌شده',
        self::PAY_PACKAGE_CREDIT    => 'اعتبار بسته',
        self::PAY_FAILED            => 'پرداخت ناموفق',
    ];

    /** انتقال‌های مجاز booking_state از مسیر صریح apply(). */
    public const BOOKING_TRANSITIONS = [
        self::PENDING_PAYMENT    => [self::AWAITING_RECEPTION, self::CONFIRMED, self::FAILED, self::CANCELLED],
        self::AWAITING_RECEPTION => [self::CONFIRMED, self::PENDING_PAYMENT, self::CANCELLED, self::FAILED],
        self::CONFIRMED          => [self::COMPLETED, self::NO_SHOW, self::CANCELLED, self::AWAITING_RECEPTION],
        self::COMPLETED          => [self::CONFIRMED, self::NO_SHOW],
        self::NO_SHOW            => [self::CONFIRMED, self::COMPLETED],
        self::CANCELLED          => [self::PENDING_PAYMENT, self::AWAITING_RECEPTION, self::CONFIRMED],
        self::FAILED             => [self::PENDING_PAYMENT, self::AWAITING_RECEPTION, self::CANCELLED],
    ];

    /** انتقال‌های مجاز payment_state از مسیر صریح apply(). */
    public const PAYMENT_TRANSITIONS = [
        self::PAY_NONE              => [self::PAY_UNPAID, self::PAY_PENDING_GATEWAY, self::PAY_PAID, self::PAY_PACKAGE_CREDIT],
        self::PAY_UNPAID            => [self::PAY_PENDING_GATEWAY, self::PAY_RECEIPT_SUBMITTED, self::PAY_PAID, self::PAY_PACKAGE_CREDIT, self::PAY_FAILED, self::PAY_NONE],
        self::PAY_PENDING_GATEWAY   => [self::PAY_PAID, self::PAY_FAILED, self::PAY_UNPAID],
        self::PAY_RECEIPT_SUBMITTED => [self::PAY_PAID, self::PAY_RECEIPT_REJECTED],
        self::PAY_RECEIPT_REJECTED  => [self::PAY_RECEIPT_SUBMITTED, self::PAY_PAID, self::PAY_UNPAID],
        self::PAY_PAID              => [],
        self::PAY_PACKAGE_CREDIT    => [],
        self::PAY_FAILED            => [self::PAY_PENDING_GATEWAY, self::PAY_UNPAID, self::PAY_RECEIPT_SUBMITTED, self::PAY_PAID],
    ];

    /** دلیل/منبعی که فراخواننده برای تغییر status بعدی تعیین کرده (مثلاً «تأیید نهایی پذیرش»). */
    private static ?array $context = null;

    private static ?Booking $booking = null;

    public static function boot(Booking $booking): void
    {
        self::$booking = $booking;
        // اولویت ۵: پیش از Packages (۱۰) و ربات بله (۲۰).
        add_action('zdp_booking_status_changed', [self::class, 'on_legacy_status_changed'], 5, 3);
    }

    // ───────────────────────────── تنظیمات ─────────────────────────────

    /** «پرداخت ≠ تأیید» برای پرداخت درگاه (پیش‌فرض روشن). */
    public static function reception_gate_enabled(): bool
    {
        return (int) get_option('zdp_reception_gate', 1) === 1;
    }

    // ───────────────────────────── خواندن ─────────────────────────────

    public static function booking_label(?string $state): string
    {
        return self::BOOKING_LABELS[(string) $state] ?? '—';
    }

    public static function payment_label(?string $state): string
    {
        return self::PAYMENT_LABELS[(string) $state] ?? '—';
    }

    /** @return array{booking_state: string, payment_state: string}|null */
    public static function get(int $booking_id): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT booking_state, payment_state FROM ' . Installer::table('bookings') . ' WHERE id = %d',
            $booking_id
        ));
        if (!$row) {
            return null;
        }

        return ['booking_state' => (string) $row->booking_state, 'payment_state' => (string) $row->payment_state];
    }

    /** @return array<int, object> */
    public static function history(int $booking_id): array
    {
        global $wpdb;

        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Installer::table('booking_state_log') . ' WHERE booking_id = %d ORDER BY id ASC',
            $booking_id
        ));
    }

    /**
     * تاریخچه‌ی چند نوبت با یک کوئری (برای جدول پیشخوان).
     *
     * @param int[] $ids
     * @return array<int, array<int, object>>
     */
    public static function history_for(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        global $wpdb;
        $rows = (array) $wpdb->get_results(
            'SELECT * FROM ' . Installer::table('booking_state_log') . ' WHERE booking_id IN (' . implode(',', $ids) . ') ORDER BY id ASC'
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->booking_id][] = $r;
        }

        return $out;
    }

    // ───────────────────────────── نگاشت ─────────────────────────────

    /**
     * نگاشت status قدیمی (+ داده‌های همان ردیف) به دو ستون تازه.
     *
     * @param object $row ردیف نوبت (price, receipt_path, ref_id, authority, booking_state, payment_state)
     * @return array{0: string, 1: string}|null
     */
    public static function map_legacy(string $status, object $row, bool $has_credit = false, ?string $receipt_hint = null): ?array
    {
        $current_pay = (string) ($row->payment_state ?? '');
        $price       = (string) ($row->price ?? '');
        $settled     = $has_credit ? self::PAY_PACKAGE_CREDIT
            : (in_array($current_pay, [self::PAY_PAID, self::PAY_PACKAGE_CREDIT, self::PAY_NONE], true) ? $current_pay
            : (($price === '' || $price === '0') ? self::PAY_NONE : self::PAY_PAID));

        switch ($status) {
            case 'در انتظار پرداخت':
                return [self::PENDING_PAYMENT, self::PAY_PENDING_GATEWAY];
            case 'در انتظار تایید واریز':
                if ($receipt_hint === 'pending' || ($receipt_hint === null && !empty($row->receipt_path))) {
                    return [self::AWAITING_RECEPTION, self::PAY_RECEIPT_SUBMITTED];
                }
                if ($receipt_hint === 'rejected') {
                    return [self::PENDING_PAYMENT, self::PAY_RECEIPT_REJECTED];
                }
                return [self::PENDING_PAYMENT, self::PAY_UNPAID];
            case self::LEGACY_AWAITING_RECEPTION:
                $pay = $has_credit ? self::PAY_PACKAGE_CREDIT
                    : (in_array($current_pay, [self::PAY_PAID, self::PAY_PACKAGE_CREDIT, self::PAY_NONE], true) ? $current_pay
                    : (!empty($row->ref_id) ? self::PAY_PAID : self::PAY_UNPAID));
                return [self::AWAITING_RECEPTION, $pay];
            case 'تایید شده':
            case 'فعال':
                return [self::CONFIRMED, $settled];
            case 'انجام شده':
                return [self::COMPLETED, $settled];
            case 'عدم حضور':
                return [self::NO_SHOW, $settled];
            case 'ناموفق':
                return [self::FAILED, in_array($current_pay, [self::PAY_PAID, self::PAY_PACKAGE_CREDIT], true) ? $current_pay : self::PAY_FAILED];
            case 'لغو شده':
                return [self::CANCELLED, $current_pay !== '' ? $current_pay : $settled];
        }

        return null;
    }

    private static function row(int $booking_id): ?object
    {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Installer::table('bookings') . ' WHERE id = %d', $booking_id));

        return $r ?: null;
    }

    private static function has_credit(int $booking_id): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Installer::table('package_ledger') . ' WHERE booking_id = %d',
            $booking_id
        )) > 0;
    }

    // ───────────────────────────── نوشتن ─────────────────────────────

    /**
     * تغییر صریح حالت با کنترل انتقال‌های مجاز و قفل خوش‌بینانه.
     *
     * @param array{booking_state?: string, payment_state?: string} $to
     * @param array{source?: string, force?: bool, legacy_status?: string} $opts
     */
    public static function apply(int $booking_id, array $to, string $reason, array $opts = []): bool
    {
        global $wpdb;
        $cur = self::get($booking_id);
        if ($cur === null) {
            return false;
        }
        $force  = !empty($opts['force']);
        $source = (string) ($opts['source'] ?? self::current_source());

        $changes = [];
        foreach (['booking_state' => self::BOOKING_TRANSITIONS, 'payment_state' => self::PAYMENT_TRANSITIONS] as $field => $table) {
            if (!isset($to[$field]) || $to[$field] === '' || $to[$field] === $cur[$field]) {
                continue;
            }
            $new = (string) $to[$field];
            if (!array_key_exists($new, $table)) {
                return false; // حالت ناشناخته
            }
            $from = $cur[$field];
            if (!$force && $from !== '' && !in_array($new, $table[$from] ?? [], true)) {
                audit_log('booking_state_transition_refused', ['booking_id' => $booking_id, 'field' => $field, 'from' => $from, 'to' => $new]);
                return false;
            }
            $changes[$field] = [$from, $new];
        }
        if (!$changes) {
            return true;
        }

        $set    = [];
        $params = [];
        foreach ($changes as $field => [, $new]) {
            $set[]    = "$field = %s";
            $params[] = $new;
        }
        $params[] = $booking_id;
        $params[] = $cur['booking_state'];
        $params[] = $cur['payment_state'];
        $affected = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Installer::table('bookings') . ' SET ' . implode(', ', $set)
            . " WHERE id = %d AND COALESCE(booking_state, '') = %s AND COALESCE(payment_state, '') = %s",
            ...$params
        ));
        if ((int) $affected !== 1) {
            return false; // هم‌زمان تغییر کرد
        }

        $ctx = self::$context;
        if ($ctx !== null) {
            $reason = $ctx['reason'] !== '' ? $ctx['reason'] : $reason;
            $source = $ctx['source'] !== '' ? $ctx['source'] : $source;
        }
        foreach ($changes as $field => [$from, $new]) {
            $wpdb->insert(Installer::table('booking_state_log'), [
                'booking_id'    => $booking_id,
                'field'         => $field === 'booking_state' ? 'booking' : 'payment',
                'from_state'    => $from,
                'to_state'      => $new,
                'actor_id'      => get_current_user_id(),
                'source'        => mb_substr($source, 0, 20),
                'reason'        => mb_substr($reason, 0, 250),
                'legacy_status' => mb_substr((string) ($opts['legacy_status'] ?? ''), 0, 50),
                'forced'        => $force ? 1 : 0,
                'created_at'    => now_utc(),
            ]);
        }
        do_action('zdp_booking_state_changed', $booking_id, $changes, $reason);

        return true;
    }

    /** نگاشت status فعلی ردیف به دو ستون تازه (status مرجع است؛ force). */
    public static function sync_from_legacy(int $booking_id, string $reason = '', string $source = ''): void
    {
        $booking = self::row($booking_id);
        if (!$booking) {
            return;
        }
        $map = self::map_legacy((string) $booking->status, $booking, self::has_credit($booking_id), Booking_Receipts::hint_for($booking_id));
        if ($map === null) {
            return;
        }
        self::apply($booking_id, ['booking_state' => $map[0], 'payment_state' => $map[1]], $reason !== '' ? $reason : 'تغییر وضعیت', [
            'force'         => true,
            'source'        => $source !== '' ? $source : self::current_source(),
            'legacy_status' => (string) $booking->status,
        ]);
    }

    public static function on_legacy_status_changed(int $booking_id, string $old_status, string $new_status): void
    {
        if ($old_status === $new_status) {
            return;
        }
        // تأیید نوبت (دستی یا دکمه‌ی یک‌کلیکی «تایید واریز») یعنی رسیدهای در انتظار پذیرفته شدند.
        if (in_array($new_status, ['تایید شده', 'فعال'], true)) {
            Booking_Receipts::accept_pending_for_booking($booking_id);
        }
        self::sync_from_legacy($booking_id, 'تغییر وضعیت از «' . $old_status . '» به «' . $new_status . '»');
    }

    /** اجرای $fn با دلیل/منبع مشخص برای همه‌ی ردیف‌های تاریخچه‌ای که در طول آن ساخته می‌شوند. */
    public static function with_context(string $reason, string $source, callable $fn)
    {
        $prev          = self::$context;
        self::$context = ['reason' => $reason, 'source' => $source];
        try {
            return $fn();
        } finally {
            self::$context = $prev;
        }
    }

    public static function current_source(): string
    {
        // ۱.۲۲.۰: منبعِ تعیین‌شده‌ی بیرونی (مثلاً «reception» برای دکمه‌های هشدار بله) بر حدس نقش کاربر مقدم است.
        if (self::$context !== null && self::$context['source'] !== '') {
            return self::$context['source'];
        }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return 'cron';
        }
        if (!is_user_logged_in()) {
            return 'system';
        }
        if (current_user_can(Security::CAPABILITY) || current_user_can('manage_options')) {
            return 'admin';
        }
        if (current_user_can(Reception_Role::CAP)) {
            return 'reception';
        }

        return 'client';
    }

    /**
     * ۱.۲۲.۰ — یادداشت در تاریخچه بدون تغییر حالت (مثلاً جابه‌جایی زمان توسط مراجع).
     * from_state = to_state = حالت فعلی، تا گزارش‌های انتقال دست نخورند.
     */
    public static function log_note(int $booking_id, string $reason, string $source, int $actor_id = 0): void
    {
        $cur = self::get($booking_id);
        if ($cur === null) {
            return;
        }
        global $wpdb;
        $wpdb->insert(Installer::table('booking_state_log'), [
            'booking_id'    => $booking_id,
            'field'         => 'booking',
            'from_state'    => $cur['booking_state'],
            'to_state'      => $cur['booking_state'],
            'actor_id'      => $actor_id > 0 ? $actor_id : get_current_user_id(),
            'source'        => mb_substr($source, 0, 20),
            'reason'        => mb_substr($reason, 0, 250),
            'legacy_status' => '',
            'forced'        => 0,
            'created_at'    => now_utc(),
        ]);
    }

    // ───────────────────────── تأیید نهایی پذیرش ─────────────────────────

    /**
     * تأیید نهایی پذیرش: فقط برای نوبتِ «منتظر تأیید پذیرش» که پرداختش روشن است
     * (پرداخت‌شده، اعتبار بسته، بدون پرداخت آنلاین، یا رسیدِ در انتظار که با همین
     * تأیید پذیرفته می‌شود). status قدیمی «تایید شده» می‌شود تا پیامک/ربات/کد
     * پیگیری همان مسیر قبلی را بروند.
     *
     * @return array{success: bool, message: string}
     */
    public static function reception_approve(int $booking_id, string $note = ''): array
    {
        $cur = self::get($booking_id);
        if ($cur === null) {
            return ['success' => false, 'message' => 'نوبت پیدا نشد.'];
        }
        if ($cur['booking_state'] !== self::AWAITING_RECEPTION) {
            return ['success' => false, 'message' => 'این نوبت در مرحله‌ی «منتظر تأیید پذیرش» نیست.'];
        }
        if (!in_array($cur['payment_state'], [self::PAY_PAID, self::PAY_PACKAGE_CREDIT, self::PAY_NONE, self::PAY_RECEIPT_SUBMITTED], true)) {
            return ['success' => false, 'message' => 'پرداخت این نوبت هنوز روشن نیست.'];
        }

        $reason = 'تأیید نهایی پذیرش' . ($note !== '' ? ': ' . sanitize_text_field($note) : '');
        $ok     = self::with_context($reason, self::current_source(), static function () use ($booking_id) {
            return self::$booking ? self::$booking->update_status($booking_id, 'تایید شده') : false;
        });
        if (!$ok) {
            $err = self::$booking ? self::$booking->last_status_error() : '';
            return ['success' => false, 'message' => $err !== '' ? $err : 'تأیید نوبت ناموفق بود.'];
        }
        audit_log('booking_reception_approved', ['booking_id' => $booking_id]);

        return ['success' => true, 'message' => 'نوبت تأیید نهایی شد.'];
    }

    // ───────────────────────────── مهاجرت ─────────────────────────────

    /**
     * پرکردن booking_state/payment_state برای ردیف‌های قدیمی از روی status (idempotent،
     * فقط ردیف‌هایی که booking_state ندارند). رسیدهای موجود هم یک ردیف در جدول رسیدها
     * می‌گیرند. تاریخچه برای پرکردن اولیه ثبت نمی‌شود (فقط یک رخداد Audit).
     *
     * @return int تعداد ردیف‌های پرشده
     */
    public static function backfill(int $batch = 500): int
    {
        global $wpdb;
        $t      = Installer::table('bookings');
        $l      = Installer::table('package_ledger');
        $done   = 0;
        $rounds = 0;
        do {
            $rows = (array) $wpdb->get_results($wpdb->prepare(
                "SELECT b.*, (SELECT COUNT(*) FROM $l x WHERE x.booking_id = b.id) AS credit_rows
                 FROM $t b WHERE b.booking_state IS NULL OR b.booking_state = '' ORDER BY b.id ASC LIMIT %d",
                $batch
            ));
            foreach ($rows as $row) {
                $map = self::map_legacy((string) $row->status, $row, (int) $row->credit_rows > 0);
                if ($map === null) {
                    $map = [self::AWAITING_RECEPTION, self::PAY_UNPAID]; // status ناشناخته: پذیرش بررسی کند
                }
                $wpdb->update($t, ['booking_state' => $map[0], 'payment_state' => $map[1]], ['id' => (int) $row->id], ['%s', '%s'], ['%d']);
                Booking_Receipts::backfill_row($row);
                $done++;
            }
            $rounds++;
        } while (count($rows) === $batch && $rounds < 200);

        if ($done > 0) {
            audit_log('booking_state_backfilled', ['rows' => $done]);
        }

        return $done;
    }
}
