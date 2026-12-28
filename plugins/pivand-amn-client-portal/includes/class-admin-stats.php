<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۲۰.۰ — اندپوینت آماری فقط‌مدیر برای داشبورد بیرونی (پنل Hark «داشبورد پیوند امن»).
 *
 * GET /wp-json/zdp/v1/admin/stats
 * دسترسی: manage_options یا zdp_manage_bookings (پذیرش). با Application Password
 * (Basic auth) یا کوکی + nonce وردپرس کار می‌کند. مهمان → 401، کاربر بدون قابلیت → 403.
 *
 * اصل طراحی: هیچ داده‌ی شخصی در خروجی نیست — نه نام، نه موبایل، نه ایمیل، نه کد ملی،
 * نه متن پیام، نه مسیر/تصویر رسید، نه chat_id/payer_id بله، نه توکن یا آدرس Webhook.
 * فقط شمارش، جمع مبلغ (تومان)، شناسه‌ی عددی نوبت، تاریخ/ساعت جلسه و برچسب خدمت.
 *
 * همه‌ی تجمیع‌ها در PHP انجام می‌شود (نه توابع مخصوص MySQL) تا با SQLite آزمون هم
 * اجرا شود؛ حجم داده‌ی کلینیک کوچک است و هر بلوک با محدوده‌ی تاریخ فیلتر می‌شود.
 * زمان‌ها: created_at جدول‌ها UTC است؛ مرز «امروز» بر اساس Asia/Tehran (wp_timezone).
 */
final class Admin_Stats
{
    public const ROUTE = '/admin/stats';

    /** حداکثر ردیف در فهرست‌ها (برای پاسخ سبک). */
    private const LIST_LIMIT = 60;

    /**
     * مهلت پرداخت پیش‌فرض (هم‌راستا با Payment_Hold::DEFAULT_MINUTES). ۱.۲۱.۰: مقدار
     * واقعی از تنظیم zdp_payment_hold_minutes خوانده می‌شود (unpaid_expire_minutes)؛ اگر
     * مهلت خاموش باشد همین ۳۰ دقیقه‌ی قدیمی برای شمارش ردیف‌های بی‌مهلت می‌ماند.
     */
    private const UNPAID_EXPIRE_MINUTES = 30;

    private static function unpaid_expire_minutes(): int
    {
        $m = Payment_Hold::minutes();

        return $m > 0 ? $m : self::UNPAID_EXPIRE_MINUTES;
    }

    private const WEBHOOK_TRANSIENT = 'zdp_stats_bale_webhook';

    /** وضعیت‌های نوبت که «جلسه‌ی فعال/پیش‌رو» حساب نمی‌شوند. */
    private const INACTIVE_STATES = [Booking_State::CANCELLED, Booking_State::FAILED];

    private ?Booking $booking;

    /** @var callable|null fn(): ?array — نتیجه‌ی getWebhookInfo؛ در آزمون جایگزین می‌شود. */
    private $webhook_probe;

    public function __construct(?Booking $booking = null, ?callable $webhook_probe = null, bool $register = true)
    {
        $this->booking       = $booking;
        $this->webhook_probe = $webhook_probe;
        if ($register) {
            add_action('rest_api_init', [$this, 'register_routes']);
        }
    }

    public function register_routes(): void
    {
        register_rest_route('zdp/v1', self::ROUTE, [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_stats'],
            'permission_callback' => [$this, 'permission_check'],
        ]);
    }

    public static function user_can_view(): bool
    {
        return current_user_can('manage_options') || current_user_can(Reception_Role::CAP);
    }

    public function permission_check($request = null): bool|\WP_Error
    {
        if (self::user_can_view()) {
            return true;
        }

        return new \WP_Error(
            'zdp_stats_forbidden',
            'دسترسی به آمار فقط برای مدیر یا پذیرش مجاز است.',
            ['status' => is_user_logged_in() ? 403 : 401]
        );
    }

    public function rest_stats($request = null): \WP_REST_Response
    {
        Cache_Guard::no_store();
        $with_webhook = true;
        if ($request instanceof \WP_REST_Request && (string) $request->get_param('webhook') === '0') {
            $with_webhook = false;
        }

        return new \WP_REST_Response($this->build(null, $with_webhook), 200);
    }

    // ───────────────────────────── ساخت خروجی ─────────────────────────────

    public function build(?\DateTimeImmutable $now = null, bool $with_webhook = true): array
    {
        $tz        = wp_timezone();
        $now       = ($now ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz);
        $today     = $now->setTime(0, 0, 0);
        $now_ts    = $now->getTimestamp();

        $windows = [
            'today'        => $today->getTimestamp(),
            'last_7_days'  => $now_ts - 7 * 86400,
            'last_30_days' => $now_ts - 30 * 86400,
        ];
        $oldest = min($windows);

        $bookings = $this->rows(
            'SELECT id, service_name, price, booking_date, booking_time, status, booking_state, payment_state, session_type, created_at FROM '
            . Installer::table('bookings') . ' WHERE created_at >= %s',
            [gmdate('Y-m-d H:i:s', $oldest)]
        );
        $packages = $this->rows(
            'SELECT id, amount, status, payment_method, authority, created_at, activated_at, receipt_uploaded_at FROM '
            . Installer::table('packages') . ' WHERE created_at >= %s OR activated_at >= %s',
            [gmdate('Y-m-d H:i:s', $oldest), gmdate('Y-m-d H:i:s', $oldest)]
        );
        $wallet = $this->rows(
            'SELECT id, kind, amount_rial, paid_amount, status, test_mode, created_at, paid_at FROM '
            . $this->prefix() . 'pam_wallet_payments WHERE created_at >= %s OR paid_at >= %s',
            [gmdate('Y-m-d H:i:s', $oldest), gmdate('Y-m-d H:i:s', $oldest)]
        );
        $receipts = $this->rows(
            'SELECT id, status, channel, created_at FROM ' . Installer::table('booking_receipts') . ' WHERE created_at >= %s',
            [gmdate('Y-m-d H:i:s', $oldest)]
        );

        $services = $this->service_index();

        $periods = [];
        foreach ($windows as $key => $from_ts) {
            $periods[$key] = $this->period_block($from_ts, $bookings, $packages, $wallet, $receipts, $services);
        }

        $version = defined('ZDP_VERSION') ? (string) ZDP_VERSION : '';

        return [
            'schema'       => 'zdp.admin.stats/1',
            'generated_at' => [
                'iso'      => $now->format('c'),
                'jalali'   => self::jalali_datetime($now),
                'timezone' => $tz->getName(),
                'unix'     => $now_ts,
            ],
            'currency'     => 'toman',
            'today'        => $periods['today'],
            'last_7_days'  => $periods['last_7_days'],
            'last_30_days' => $periods['last_30_days'],
            'queues'       => $this->queues($now, $services),
            'upcoming'     => $this->upcoming($now, $services),
            'capacity'     => $this->capacity(),
            'bale'         => $this->bale($with_webhook),
            'packages'     => $this->package_credits($now),
            'meta'         => [
                'plugin_version'     => $version,
                'db_version'         => (string) get_option('zdp_db_version', ''),
                'messaging_db'       => (string) get_option('pam_msg_db_version', ''),
                'reception_gate'     => Booking_State::reception_gate_enabled(),
                'payment_method'     => (string) get_option('zdp_payment_method', 'zarinpal') === 'manual' ? 'card_to_card' : 'gateway',
                'state_labels'       => Booking_State::BOOKING_LABELS,
                'definitions'        => [
                    'windows'            => 'today = از ۰۰:۰۰ امروز به وقت تهران؛ last_7_days/last_30_days = ۷/۳۰×۲۴ ساعت گذشته تا اکنون، بر اساس زمان ثبت.',
                    'revenue_confirmed'  => 'نوبت‌های ثبت‌شده در بازه با payment_state=paid و وضعیت تأییدشده/برگزارشده/عدم‌حضور + بسته‌های فعال‌شده در بازه.',
                    'bale_wallet'        => 'فقط پرداخت‌های واقعی (test_mode=0) در جمع مبلغ؛ مبلغ ریال ÷ ۱۰.',
                ],
            ],
        ];
    }

    private function period_block(int $from_ts, array $bookings, array $packages, array $wallet, array $receipts, array $services): array
    {
        $from = gmdate('Y-m-d H:i:s', $from_ts);

        // ── نوبت‌ها ──
        $by_state = [];
        foreach (Booking_State::BOOKING_LABELS as $k => $label) {
            $by_state[$k] = ['label' => $label, 'count' => 0];
        }
        $by_service = [];
        foreach (self::service_combos() as $k => $label) {
            $by_service[$k] = ['label' => $label, 'count' => 0];
        }
        $total = 0;
        $rev_bookings = 0;
        $rev_bookings_count = 0;

        foreach ($bookings as $b) {
            if ((string) $b->created_at < $from) {
                continue;
            }
            $total++;
            $state = self::state_of($b);
            if (!isset($by_state[$state])) {
                $by_state[$state] = ['label' => $state === 'unknown' ? 'نامشخص' : $state, 'count' => 0];
            }
            $by_state[$state]['count']++;
            $cls = $this->classify($b, $services);
            $by_service[$cls['combo']]['count']++;

            $pay = (string) ($b->payment_state ?? '');
            if ($pay === Booking_State::PAY_PAID && in_array($state, [Booking_State::CONFIRMED, Booking_State::COMPLETED, Booking_State::NO_SHOW], true)) {
                $rev_bookings += self::toman($b->price);
                $rev_bookings_count++;
            }
        }

        // ── بسته‌ها ──
        $pk = [
            'approved' => ['label' => 'تأییدشده (فعال)', 'count' => 0, 'sum_toman' => 0],
            'pending'  => ['label' => 'در انتظار پرداخت/تأیید', 'count' => 0, 'sum_toman' => 0],
            'rejected' => ['label' => 'ردشده', 'count' => 0, 'sum_toman' => 0],
            'failed'   => ['label' => 'ناموفق/منقضی', 'count' => 0, 'sum_toman' => 0],
            'cancelled' => ['label' => 'لغوشده', 'count' => 0, 'sum_toman' => 0],
        ];
        $rev_packages = 0;
        $rev_packages_count = 0;
        foreach ($packages as $p) {
            $status = (string) $p->status;
            if ((string) $p->created_at >= $from) {
                $bucket = match ($status) {
                    Packages::STATUS_ACTIVE => 'approved',
                    Packages::STATUS_PENDING_PAYMENT, Packages::STATUS_PENDING_RECEIPT => 'pending',
                    Packages::STATUS_REJECTED => 'rejected',
                    Packages::STATUS_CANCELLED => 'cancelled',
                    default => 'failed',
                };
                $pk[$bucket]['count']++;
                $pk[$bucket]['sum_toman'] += (int) $p->amount;
            }
            if ($status === Packages::STATUS_ACTIVE && !empty($p->activated_at) && (string) $p->activated_at >= $from) {
                $rev_packages += (int) $p->amount;
                $rev_packages_count++;
            }
        }

        // ── کیف پول بله ──
        $bw = [
            'paid'      => ['label' => 'پرداخت‌شده (واقعی)', 'count' => 0, 'sum_toman' => 0],
            'paid_test' => ['label' => 'پرداخت آزمایشی', 'count' => 0, 'sum_toman' => 0],
            'open'      => ['label' => 'صورتحساب باز', 'count' => 0, 'sum_toman' => 0],
            'other'     => ['label' => 'باطل/ناموفق', 'count' => 0, 'sum_toman' => 0],
        ];
        $bw_kind = ['booking' => 0, 'package' => 0];
        foreach ($wallet as $w) {
            $status = (string) $w->status;
            if ($status === 'paid') {
                if (empty($w->paid_at) || (string) $w->paid_at < $from) {
                    continue;
                }
                $rial   = (int) $w->paid_amount > 0 ? (int) $w->paid_amount : (int) $w->amount_rial;
                $bucket = (int) $w->test_mode === 1 ? 'paid_test' : 'paid';
                $bw[$bucket]['count']++;
                $bw[$bucket]['sum_toman'] += intdiv($rial, 10);
                if ($bucket === 'paid' && isset($bw_kind[(string) $w->kind])) {
                    $bw_kind[(string) $w->kind]++;
                }
                continue;
            }
            if ((string) $w->created_at < $from) {
                continue;
            }
            $bucket = in_array($status, ['pending', 'invoiced'], true) ? 'open' : 'other';
            $bw[$bucket]['count']++;
            $bw[$bucket]['sum_toman'] += intdiv((int) $w->amount_rial, 10);
        }

        // ── رسیدهای کارت‌به‌کارت (نوبت) ──
        $rc = [
            'pending'  => ['label' => 'در انتظار بررسی', 'count' => 0],
            'approved' => ['label' => 'تأییدشده', 'count' => 0],
            'rejected' => ['label' => 'ردشده', 'count' => 0],
        ];
        foreach ($receipts as $r) {
            if ((string) $r->created_at < $from) {
                continue;
            }
            $s = (string) $r->status;
            if (!isset($rc[$s])) {
                $rc[$s] = ['label' => $s, 'count' => 0];
            }
            $rc[$s]['count']++;
        }
        $pkg_receipts = 0;
        foreach ($packages as $p) {
            if (!empty($p->receipt_uploaded_at) && (string) $p->receipt_uploaded_at >= $from && !str_starts_with((string) $p->authority, 'BW:')) {
                $pkg_receipts++;
            }
        }

        return [
            'from' => [
                'iso'    => (new \DateTimeImmutable('@' . $from_ts))->setTimezone(wp_timezone())->format('c'),
                'jalali' => self::jalali_datetime((new \DateTimeImmutable('@' . $from_ts))->setTimezone(wp_timezone())),
            ],
            'bookings' => [
                'total'      => $total,
                'by_state'   => $by_state,
                'by_service' => $by_service,
            ],
            'packages' => $pk,
            'bale_wallet' => $bw + ['paid_by_kind' => $bw_kind],
            'card_receipts' => [
                'booking_receipts'  => $rc,
                'package_receipts_uploaded' => $pkg_receipts,
            ],
            'revenue_confirmed_toman' => $rev_bookings + $rev_packages,
            'revenue_breakdown' => [
                'bookings_toman'   => $rev_bookings,
                'bookings_count'   => $rev_bookings_count,
                'packages_toman'   => $rev_packages,
                'packages_count'   => $rev_packages_count,
            ],
        ];
    }

    private function queues(\DateTimeImmutable $now, array $services): array
    {
        $receipts_pending = (int) $this->scalar('SELECT COUNT(*) FROM ' . Installer::table('booking_receipts') . " WHERE status = 'pending'");
        $pkg_pending      = $this->rows('SELECT id, authority FROM ' . Installer::table('packages') . " WHERE status = 'pending_receipt'");
        $pkg_receipt = 0;
        $pkg_wallet  = 0;
        foreach ($pkg_pending as $p) {
            str_starts_with((string) $p->authority, 'BW:') ? $pkg_wallet++ : $pkg_receipt++;
        }

        $open = $this->rows(
            'SELECT id, service_name, price, booking_date, booking_time, status, booking_state, payment_state, session_type, created_at, hold_expires_at FROM '
            . Installer::table('bookings')
            . " WHERE booking_state IN ('awaiting_reception', 'pending_payment') OR (booking_state IS NULL AND status IN ('در انتظار بررسی', 'در انتظار پرداخت', 'در انتظار تایید واریز')) ORDER BY booking_date ASC, booking_time ASC"
        );

        $cutoff   = gmdate('Y-m-d H:i:s', $now->getTimestamp() - self::unpaid_expire_minutes() * 60);
        $now_utc  = gmdate('Y-m-d H:i:s', $now->getTimestamp());
        $awaiting = [];
        $unpaid   = [];
        foreach ($open as $b) {
            $state = self::state_of($b);
            $item  = [
                'booking_id'    => (int) $b->id,
                'date'          => (string) $b->booking_date,
                'date_jalali'   => Jalali::gregorian_to_jalali_ymd((string) $b->booking_date),
                'time'          => substr((string) $b->booking_time, 0, 5),
                'payment_state' => (string) ($b->payment_state ?? ''),
                'payment_label' => Booking_State::payment_label($b->payment_state ?? ''),
            ];
            if ($state === Booking_State::AWAITING_RECEPTION) {
                $awaiting[] = $item;
            } elseif ($state === Booking_State::PENDING_PAYMENT && (
                !empty($b->hold_expires_at) ? (string) $b->hold_expires_at < $now_utc : (string) $b->created_at < $cutoff
            )) {
                $unpaid[] = $item;
            }
        }

        return [
            'receipts_awaiting_review' => [
                'booking_receipts' => $receipts_pending,
                'package_receipts' => $pkg_receipt,
                'total'            => $receipts_pending + $pkg_receipt,
            ],
            'packages_wallet_paid_awaiting_approval' => $pkg_wallet,
            'awaiting_reception' => [
                'count'    => count($awaiting),
                'bookings' => array_slice($awaiting, 0, self::LIST_LIMIT),
            ],
            'unpaid_expired' => [
                'count'          => count($unpaid),
                'expire_minutes' => self::unpaid_expire_minutes(),
                'bookings'       => array_slice($unpaid, 0, self::LIST_LIMIT),
            ],
        ];
    }

    private function upcoming(\DateTimeImmutable $now, array $services): array
    {
        $today = $now->setTime(0, 0, 0);
        $end   = $today->modify('+6 day');
        $rows  = $this->rows(
            'SELECT id, service_name, price, booking_date, booking_time, status, booking_state, payment_state, session_type, created_at FROM '
            . Installer::table('bookings') . ' WHERE booking_date >= %s AND booking_date <= %s ORDER BY booking_date ASC, booking_time ASC',
            [$today->format('Y-m-d'), $end->format('Y-m-d')]
        );

        $per_day = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $today->modify(sprintf('+%d day', $i));
            $per_day[$d->format('Y-m-d')] = [
                'date'        => $d->format('Y-m-d'),
                'date_jalali' => Jalali::gregorian_to_jalali_ymd($d->format('Y-m-d')),
                'weekday'     => Jalali::weekday_name((int) $d->format('w')),
                'count'       => 0,
            ];
        }

        $sessions = [];
        foreach ($rows as $b) {
            $state = self::state_of($b);
            if (in_array($state, self::INACTIVE_STATES, true)) {
                continue;
            }
            $cls  = $this->classify($b, $services);
            $date = (string) $b->booking_date;
            if (isset($per_day[$date])) {
                $per_day[$date]['count']++;
            }
            $sessions[] = [
                'booking_id'    => (int) $b->id,
                'date'          => $date,
                'date_jalali'   => Jalali::gregorian_to_jalali_ymd($date),
                'weekday'       => Jalali::weekday_name((int) (new \DateTimeImmutable($date, wp_timezone()))->format('w')),
                'time'          => substr((string) $b->booking_time, 0, 5),
                'service_label' => (string) $b->service_name,
                'kind'          => $cls['kind'],
                'mode'          => $cls['mode'],
                'mode_label'    => self::mode_label($cls['mode']),
                'state'         => $state,
                'state_label'   => Booking_State::booking_label($state),
                'payment_state' => (string) ($b->payment_state ?? ''),
            ];
        }

        $today_str = $today->format('Y-m-d');
        $today_list = array_values(array_filter($sessions, static fn ($s) => $s['date'] === $today_str));

        return [
            'from_date'   => $today_str,
            'to_date'     => $end->format('Y-m-d'),
            'count'       => count($sessions),
            'per_day'     => array_values($per_day),
            'sessions'    => array_slice($sessions, 0, self::LIST_LIMIT),
            'today'       => [
                'count'    => count($today_list),
                'sessions' => $today_list,
            ],
        ];
    }

    private function capacity(): array
    {
        if (!$this->booking) {
            return ['available' => false];
        }
        try {
            $grid = $this->booking->get_booking_grid(7, 'both');
        } catch (\Throwable $e) {
            return ['available' => false];
        }
        $tot  = ['open' => 0, 'taken' => 0, 'past' => 0, 'closed' => 0];
        $days = [];
        foreach ((array) ($grid['days'] ?? []) as $d) {
            $c = ['open' => 0, 'taken' => 0, 'past' => 0, 'closed' => 0];
            foreach ((array) ($d['slots'] ?? []) as $s) {
                if (isset($c[$s])) {
                    $c[$s]++;
                    $tot[$s]++;
                }
            }
            $days[] = [
                'date'        => (string) ($d['date'] ?? ''),
                'date_jalali' => Jalali::gregorian_to_jalali_ymd((string) ($d['date'] ?? '')),
                'weekday'     => (string) ($d['weekday'] ?? ''),
                'day_closed'  => (bool) ($d['closed'] ?? false),
                'free'        => $c['open'],
                'booked'      => $c['taken'],
                'past'        => $c['past'],
            ];
        }
        $usable = $tot['open'] + $tot['taken'];

        return [
            'available'       => true,
            'days'            => 7,
            'free'            => $tot['open'],
            'booked'          => $tot['taken'],
            'past'            => $tot['past'],
            'closed'          => $tot['closed'],
            'occupancy_pct'   => $usable > 0 ? round($tot['taken'] * 100 / $usable, 1) : 0.0,
            'per_day'         => $days,
        ];
    }

    private function bale(bool $with_webhook): array
    {
        $linked = $this->scalar(
            'SELECT COUNT(*) FROM ' . $this->prefix() . "pam_channel_links WHERE channel = 'bale' AND user_id > 0 AND revoked_at IS NULL"
        );

        $wallet_enabled = class_exists('\Pam_Wallet') ? \Pam_Wallet::enabled() : (bool) get_option('pam_wallet_enabled', 0);
        $test_mode      = class_exists('\Pam_Wallet') ? \Pam_Wallet::test_mode() : ((int) get_option('pam_wallet_test_mode', 1) === 1);

        $out = [
            'bot_enabled'         => (bool) get_option('pam_bale_enabled'),
            'linked_users'        => $linked === null ? null : (int) $linked,
            'wallet_enabled'      => $wallet_enabled,
            'wallet_mode'         => $test_mode ? 'test' : 'real',
            'webhook'             => null,
        ];

        if ($with_webhook) {
            $out['webhook'] = $this->webhook_info();
        }

        return $out;
    }

    /** فقط شمارش صف و بولی‌ها؛ آدرس Webhook (که راز دارد) و توکن هرگز خروجی نمی‌شوند. کش ۱۰ دقیقه. */
    private function webhook_info(): ?array
    {
        $cached = get_transient(self::WEBHOOK_TRANSIENT);
        if (is_array($cached)) {
            return $cached + ['cached' => true];
        }

        $info = null;
        if ($this->webhook_probe) {
            $info = ($this->webhook_probe)();
        } elseif (class_exists('\Pam_Bale_Api') && \Pam_Bale_Api::token() !== '') {
            try {
                $info = (new \Pam_Bale_Api())->call('getWebhookInfo');
            } catch (\Throwable $e) {
                $info = null;
            }
        }
        if (!is_array($info)) {
            return null;
        }

        $safe = [
            'registered'     => !empty($info['url']),
            'pending_count'  => (int) ($info['pending_update_count'] ?? 0),
            'has_last_error' => !empty($info['last_error_message']),
            'checked_at'     => (new \DateTimeImmutable('now', wp_timezone()))->format('c'),
        ];
        set_transient(self::WEBHOOK_TRANSIENT, $safe, 10 * MINUTE_IN_SECONDS);

        return $safe + ['cached' => false];
    }

    private function package_credits(\DateTimeImmutable $now): array
    {
        $now_utc = gmdate('Y-m-d H:i:s', $now->getTimestamp());
        $soon    = gmdate('Y-m-d H:i:s', $now->getTimestamp() + 30 * 86400);
        $rows    = $this->rows(
            'SELECT id, sessions_total, sessions_bonus, sessions_used, expires_at FROM ' . Installer::table('packages')
            . " WHERE status = 'active' AND (expires_at IS NULL OR expires_at > %s)",
            [$now_utc]
        );

        $with_credit = 0;
        $remaining   = 0;
        $expiring    = 0;
        $expiring_sessions = 0;
        foreach ($rows as $p) {
            $left = max(0, (int) $p->sessions_total + (int) $p->sessions_bonus - (int) $p->sessions_used);
            if ($left <= 0) {
                continue;
            }
            $with_credit++;
            $remaining += $left;
            if (!empty($p->expires_at) && (string) $p->expires_at <= $soon) {
                $expiring++;
                $expiring_sessions += $left;
            }
        }

        return [
            'active_with_credit'          => $with_credit,
            'sessions_remaining_total'    => $remaining,
            'expiring_within_30_days'     => $expiring,
            'expiring_sessions_remaining' => $expiring_sessions,
        ];
    }

    // ───────────────────────────── کمکی‌ها ─────────────────────────────

    public static function service_combos(): array
    {
        return [
            'single_in_person' => 'فردی حضوری',
            'single_online'    => 'فردی آنلاین/تلفنی',
            'joint_in_person'  => 'مشترک (زوج) حضوری',
            'joint_online'     => 'مشترک (زوج) آنلاین/تلفنی',
            'single_unknown'   => 'فردی (نوع نامشخص)',
            'joint_unknown'    => 'مشترک (نوع نامشخص)',
        ];
    }

    public static function mode_label(string $mode): string
    {
        return ['in_person' => 'حضوری', 'online' => 'آنلاین/تلفنی'][$mode] ?? 'نامشخص';
    }

    /** نام خدمت → type از فهرست خدمات. */
    private function service_index(): array
    {
        $list = get_option('zdp_services_list', []);
        $idx  = [];
        foreach (is_array($list) ? $list : [] as $s) {
            $name = trim((string) ($s['name'] ?? ''));
            if ($name !== '') {
                $idx[$name] = (string) ($s['type'] ?? '');
            }
        }

        return $idx;
    }

    /** @return array{kind:string, mode:string, combo:string} */
    private function classify(object $b, array $services): array
    {
        $name = (string) ($b->service_name ?? '');
        $kind = preg_match('/مشترک|زوج|زوجین|joint|couple/iu', $name) ? 'joint' : 'single';

        $type = $services[trim($name)] ?? '';
        $mode = match (true) {
            $type === 'in_person' => 'in_person',
            in_array($type, ['online', 'phone'], true) => 'online',
            default => '',
        };
        if ($mode === '') {
            $st = (string) ($b->session_type ?? '');
            if ($st === 'in_person') {
                $mode = 'in_person';
            } elseif (in_array($st, ['online', 'phone'], true)) {
                $mode = 'online';
            } elseif (preg_match('/حضوری/u', $name)) {
                $mode = 'in_person';
            } elseif (preg_match('/آنلاین|تلفنی|online|phone/iu', $name)) {
                $mode = 'online';
            } else {
                $mode = 'unknown';
            }
        }

        return ['kind' => $kind, 'mode' => $mode, 'combo' => $kind . '_' . $mode];
    }

    private static function state_of(object $b): string
    {
        $s = (string) ($b->booking_state ?? '');
        if ($s !== '') {
            return $s;
        }
        $m = Booking_State::map_legacy((string) ($b->status ?? ''), $b);

        return $m[0] ?? 'unknown';
    }

    private static function toman($price): int
    {
        $digits = preg_replace('/\D+/', '', normalize_digits((string) $price));

        return $digits === '' ? 0 : (int) $digits;
    }

    public static function jalali_datetime(\DateTimeImmutable $dt): string
    {
        return Jalali::gregorian_to_jalali_ymd($dt->format('Y-m-d')) . ' ' . $dt->format('H:i');
    }

    private function prefix(): string
    {
        global $wpdb;

        return (string) $wpdb->prefix;
    }

    /** پرس‌وجوی امن: جدول نبود → آرایه‌ی خالی (مثلاً قبل از نصب جدول‌های پیام‌رسان). */
    private function rows(string $sql, array $args = []): array
    {
        global $wpdb;
        $prev = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
        try {
            $q   = $args ? $wpdb->prepare($sql, ...$args) : $sql;
            $res = $wpdb->get_results($q);
        } catch (\Throwable $e) {
            $res = [];
        } finally {
            if ($prev !== null) {
                $wpdb->suppress_errors($prev);
            }
        }

        return is_array($res) ? $res : [];
    }

    private function scalar(string $sql)
    {
        global $wpdb;
        $prev = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
        try {
            $v = $wpdb->get_var($sql);
        } catch (\Throwable $e) {
            $v = null;
        } finally {
            if ($prev !== null) {
                $wpdb->suppress_errors($prev);
            }
        }

        return $v;
    }
}
