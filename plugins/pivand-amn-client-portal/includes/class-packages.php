<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

use ZoojDarman\ClientPortal\Gateways\Zarinpal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * بسته‌های جلسات (طرح همدلی): خرید بسته‌ی چندجلسه‌ای با جلسه‌ی هدیه، دفتر
 * اعتبار هر مراجع و مصرف اعتبار هنگام رزرو.
 *
 * اصول:
 * - قیمت هرگز از کلاینت پذیرفته نمی‌شود؛ مبلغ = جلسات پرداختی × قیمت تک‌جلسه‌ی
 *   همان خدمت از zdp_services_list (همان منبع رزرو تک‌جلسه).
 * - پرداخت از همان روشی که رزرو تک‌جلسه استفاده می‌کند (zdp_payment_method):
 *   زرین‌پال یا کارت‌به‌کارت با رسید و تایید ادمین. اعتبار فقط بعد از تایید
 *   پرداخت (verify درگاه یا تایید دستی ادمین) فعال می‌شود.
 * - هر تغییر اعتبار یک ردیف در zdp_package_ledger دارد (حسابرسی).
 * - هیچ ردیفی از جدول نوبت‌ها یا پرونده‌ی مراجع تغییر ساختاری نمی‌کند؛ پیوند
 *   نوبت ↔ بسته فقط در دفتر اعتبار (ستون booking_id) نگه داشته می‌شود.
 * - ارتباط با Booking فقط از طریق فیلتر/اکشن (قرارداد معماری این افزونه).
 */
final class Packages
{
    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_PENDING_RECEIPT = 'pending_receipt';
    public const STATUS_ACTIVE          = 'active';
    public const STATUS_REJECTED        = 'rejected';
    public const STATUS_FAILED          = 'failed';
    public const STATUS_CANCELLED       = 'cancelled';

    /** وضعیت‌های نوبت که «غیرفعال» حساب می‌شوند (همان قرارداد Booking). */
    private const INACTIVE_BOOKING_STATUSES = ['لغو شده', 'ناموفق'];

    private const PENDING_PAYMENT_EXPIRE_MINUTES = 30;
    private const RECEIPT_ALLOWED_MIME = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png'];
    private const RECEIPT_MAX_BYTES    = 5 * 1024 * 1024;

    /** آپشن‌ها و پیش‌فرض‌های خنثی (شرایطی که کارفرما هنوز تصمیم نگرفته). */
    public const OPTION_DEFAULTS = [
        'zdp_pkg_enabled'      => 1,
        'zdp_pkg_expiry_days'  => 365,        // یک سال از فعال‌سازی/تایید پرداخت (۰ = بدون انقضا)
        'zdp_pkg_scope'        => Package_Rules::SCOPE_SERVICE, // فقط همان خدمت و همان حالت
        'zdp_pkg_transferable' => 0,          // غیرقابل‌انتقال
        'zdp_pkg_refund_hours' => 24,         // همان قانون ۲۴ ساعته‌ی جابه‌جایی/لغو
    ];

    private Security $security;
    private Booking $booking;
    private Zarinpal $gateway;

    public function __construct(Security $security, Booking $booking)
    {
        $this->security = $security;
        $this->booking  = $booking;
        $this->gateway  = new Zarinpal();

        // سمت مراجع
        add_action('wp_ajax_zdp_buy_package', [$this, 'ajax_buy_package']);
        add_action('wp_ajax_zdp_upload_package_receipt', [$this, 'ajax_upload_receipt']);
        add_action('init', [$this, 'handle_zarinpal_callback']);

        // پل با Booking
        add_filter('zdp_find_usable_package', [$this, 'filter_find_usable_package'], 10, 3);
        add_filter('zdp_consume_package_credit', [$this, 'filter_consume_credit'], 10, 3);
        add_action('zdp_package_credit_attach_booking', [$this, 'attach_booking'], 10, 2);
        add_action('zdp_package_credit_restore', [$this, 'action_restore_credit'], 10, 3);
        add_filter('zdp_booking_grid_extra', [$this, 'filter_grid_extra'], 10, 2);
        add_filter('zdp_booking_widget_payment_options', [$this, 'render_widget_payment_options'], 10, 2);
        add_filter('zdp_booking_status_change_error', [$this, 'filter_status_change_error'], 10, 4);
        add_action('zdp_booking_status_change_failed', [$this, 'on_status_change_failed'], 10, 3);
        add_action('zdp_booking_status_changed', [$this, 'on_booking_status_changed'], 10, 3);
        add_action('zdp_booking_deleted', [$this, 'on_booking_deleted'], 10, 1);
        add_filter('zdp_panel_packages_section', [$this, 'render_panel_section'], 10, 2);

        // پیشخوان
        add_action('zdp_admin_render_packages_tab', [$this, 'render_admin_tab']);
        foreach (['approve', 'reject', 'cancel', 'adjust', 'transfer', 'create_manual', 'save_settings'] as $a) {
            add_action('admin_post_zdp_pkg_' . $a, [$this, 'handle_admin_' . $a]);
        }

        // کش صفحات عمومی: قیمت بسته‌ها داخل HTML ویجت رزرو چاپ می‌شود.
        foreach (['zdp_pkg_offers', 'zdp_pkg_enabled'] as $opt) {
            add_action('update_option_' . $opt, [Cache_Guard::class, 'purge_pages']);
            add_action('add_option_' . $opt, [Cache_Guard::class, 'purge_pages']);
        }

        add_action('zdp_expire_stale_pending_packages', [$this, 'expire_stale_pending']);
        if (!wp_next_scheduled('zdp_expire_stale_pending_packages')) {
            wp_schedule_event(time(), 'hourly', 'zdp_expire_stale_pending_packages');
        }
    }

    // ───────────────────────────── تنظیمات ─────────────────────────────

    /** @return mixed */
    public static function opt(string $key)
    {
        return get_option($key, self::OPTION_DEFAULTS[$key] ?? null);
    }

    public static function enabled(): bool
    {
        return (int) self::opt('zdp_pkg_enabled') === 1 && !empty(self::offers());
    }

    /** @return array<int, array{total:int, free:int}> */
    public static function offers(): array
    {
        $raw = get_option('zdp_pkg_offers', null);
        if ($raw === null || $raw === false) {
            return Package_Rules::default_offers();
        }

        return Package_Rules::sanitize_offers($raw);
    }

    public static function scope(): string
    {
        $s = (string) self::opt('zdp_pkg_scope');

        return $s === Package_Rules::SCOPE_PRICE_CAP ? Package_Rules::SCOPE_PRICE_CAP : Package_Rules::SCOPE_SERVICE;
    }

    private function find_service(string $service_id): ?array
    {
        foreach ($this->booking->get_services() as $s) {
            if (is_array($s) && (string) ($s['id'] ?? '') === $service_id) {
                return $s;
            }
        }

        return null;
    }

    /**
     * جدول قیمت بسته‌ها برای همه‌ی خدمات: [service_id => [total => amount]].
     *
     * @return array<string, array<int, int>>
     */
    private function price_table(): array
    {
        $out = [];
        foreach ($this->booking->get_services() as $s) {
            if (!is_array($s) || empty($s['id'])) {
                continue;
            }
            $unit = Package_Rules::price_to_int($s['price'] ?? '');
            if ($unit <= 0) {
                continue;
            }
            foreach (self::offers() as $o) {
                $out[(string) $s['id']][(int) $o['total']] = Package_Rules::package_amount($unit, $o);
            }
        }

        return $out;
    }

    // ───────────────────────────── داده ─────────────────────────────

    public function get_package(int $id): ?object
    {
        global $wpdb;
        $t   = Installer::table('packages');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d", $id));

        return $row ?: null;
    }

    /** @return object[] */
    public function get_packages_for_user(int $user_id): array
    {
        global $wpdb;
        $t = Installer::table('packages');

        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $t WHERE user_id = %d AND status NOT IN ('failed') ORDER BY id DESC LIMIT 50",
            $user_id
        ));
    }

    public static function remaining_of(object $p): int
    {
        return Package_Rules::remaining((int) $p->sessions_total, (int) $p->sessions_bonus, (int) $p->sessions_used);
    }

    public static function is_usable(object $p): bool
    {
        return $p->status === self::STATUS_ACTIVE
            && self::remaining_of($p) > 0
            && !Package_Rules::is_expired($p->expires_at ?? null, now_utc());
    }

    /**
     * بسته‌های قابل‌استفاده‌ی کاربر برای یک خدمت، به ترتیب اولویت مصرف:
     * همان خدمت اول، بعد نزدیک‌ترین انقضا، بعد قدیمی‌ترین.
     *
     * @return object[]
     */
    public function usable_packages_for_service(int $user_id, array $service): array
    {
        $scope = self::scope();
        $sid   = (string) ($service['id'] ?? '');
        $list  = array_values(array_filter($this->get_packages_for_user($user_id), static function ($p) use ($service, $scope) {
            return self::is_usable($p)
                && Package_Rules::service_matches((string) $p->service_id, (int) $p->unit_price, $service, $scope);
        }));

        usort($list, static function ($a, $b) use ($sid) {
            $ea = (string) $a->service_id === $sid ? 0 : 1;
            $eb = (string) $b->service_id === $sid ? 0 : 1;
            if ($ea !== $eb) {
                return $ea <=> $eb;
            }
            $xa = $a->expires_at ?: '9999';
            $xb = $b->expires_at ?: '9999';
            if ($xa !== $xb) {
                return strcmp((string) $xa, (string) $xb);
            }

            return (int) $a->id <=> (int) $b->id;
        });

        return $list;
    }

    private function ledger(int $package_id, int $user_id, int $delta, string $reason, int $booking_id = 0, string $note = ''): int
    {
        global $wpdb;
        $wpdb->insert(Installer::table('package_ledger'), [
            'package_id' => $package_id,
            'user_id'    => $user_id,
            'booking_id' => $booking_id,
            'delta'      => $delta,
            'reason'     => $reason,
            'note'       => mb_substr($note, 0, 250),
            'actor_id'   => get_current_user_id(),
            'created_at' => now_utc(),
        ], ['%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s']);

        return (int) $wpdb->insert_id;
    }

    /**
     * مصرف اتمیک یک جلسه: UPDATE شرطی (فعال، مانده > ۰، منقضی‌نشده) تا دو
     * رزرو هم‌زمان نتوانند آخرین جلسه را دوبار مصرف کنند.
     *
     * @return int شناسه‌ی ردیف دفتر، یا ۰ اگر مصرف ممکن نبود.
     */
    public function consume(int $package_id, int $user_id, string $reason = 'booking', int $booking_id = 0): int
    {
        global $wpdb;
        $t   = Installer::table('packages');
        $now = now_utc();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE $t SET sessions_used = sessions_used + 1, updated_at = %s
             WHERE id = %d AND user_id = %d AND status = 'active'
               AND sessions_used < sessions_total + sessions_bonus
               AND (expires_at IS NULL OR expires_at > %s)",
            $now,
            $package_id,
            $user_id,
            $now
        ));

        if ((int) $affected !== 1) {
            return 0;
        }

        $lid = $this->ledger($package_id, $user_id, -1, $reason, $booking_id);
        audit_log('package_credit_used', ['package_id' => $package_id, 'user_id' => $user_id, 'booking_id' => $booking_id]);

        return $lid;
    }

    public function restore(int $package_id, string $reason, int $booking_id = 0, string $note = ''): bool
    {
        global $wpdb;
        $t   = Installer::table('packages');
        $pkg = $this->get_package($package_id);
        if (!$pkg) {
            return false;
        }

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE $t SET sessions_used = sessions_used - 1, updated_at = %s WHERE id = %d AND sessions_used > 0",
            now_utc(),
            $package_id
        ));

        if ((int) $affected !== 1) {
            return false;
        }

        $this->ledger($package_id, (int) $pkg->user_id, 1, $reason, $booking_id, $note);
        audit_log('package_credit_restored', ['package_id' => $package_id, 'booking_id' => $booking_id, 'reason' => $reason]);

        return true;
    }

    /**
     * اعتبار فعلی که یک نوبت در دست دارد: [package_id => net] فقط برای
     * بسته‌هایی که net < 0 (یعنی هنوز یک جلسه برای این نوبت کسر شده است).
     *
     * @return array<int, int>
     */
    public function booking_credit(int $booking_id): array
    {
        global $wpdb;
        $t    = Installer::table('package_ledger');
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT package_id, SUM(delta) AS net, COUNT(*) AS n FROM $t WHERE booking_id = %d GROUP BY package_id",
            $booking_id
        ));
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->package_id] = (int) $r->net;
        }

        return $out;
    }

    // ─────────────────────────── پل با Booking ───────────────────────────

    /** @return array<string, mixed>|null */
    public function filter_find_usable_package($default, int $user_id, array $service)
    {
        $list = $this->usable_packages_for_service($user_id, $service);

        return $list ? ['id' => (int) $list[0]->id, 'remaining' => self::remaining_of($list[0])] : null;
    }

    /** @return int ledger id (۰ = ناموفق) */
    public function filter_consume_credit($default, int $package_id, int $user_id): int
    {
        return $this->consume($package_id, $user_id);
    }

    public function attach_booking(int $ledger_id, int $booking_id): void
    {
        global $wpdb;
        if ($ledger_id <= 0 || $booking_id <= 0) {
            return;
        }
        $wpdb->update(Installer::table('package_ledger'), ['booking_id' => $booking_id], ['id' => $ledger_id], ['%d'], ['%d']);
    }

    /** بازگرداندن جلسه وقتی ثبت نوبت بعد از کسر اعتبار شکست خورد. */
    public function action_restore_credit(int $package_id, int $ledger_id, string $reason): void
    {
        $this->restore($package_id, $reason, 0, 'ledger#' . $ledger_id);
    }

    /**
     * اعتبار قابل‌استفاده‌ی کاربرِ لاگین‌شده به تفکیک خدمت، برای پاسخ REST
     * جدول رزرو (بدون کش). مهمان: آرایه‌ی خالی.
     */
    public function filter_grid_extra(array $extra, int $user_id): array
    {
        $credits = [];
        if ($user_id > 0) {
            foreach ($this->booking->get_services() as $s) {
                if (!is_array($s) || empty($s['id'])) {
                    continue;
                }
                $sum = 0;
                foreach ($this->usable_packages_for_service($user_id, $s) as $p) {
                    $sum += self::remaining_of($p);
                }
                if ($sum > 0) {
                    $credits[(string) $s['id']] = $sum;
                }
            }
        }
        $extra['credits'] = (object) $credits;

        return $extra;
    }

    /**
     * تغییر وضعیت نوبت توسط ادمین/درمانگر:
     * - لغو (یا ناموفق) با فاصله‌ی کافی تا جلسه → جلسه به بسته برمی‌گردد.
     * - لغو دیرهنگام → برنمی‌گردد (ادمین می‌تواند دستی تنظیم کند).
     * - برگرداندن لغو → دوباره یک جلسه کسر می‌شود (اگر بسته هنوز مانده دارد).
     */
    public function on_booking_status_changed(int $booking_id, string $old_status, string $new_status): void
    {
        $booking = $this->booking->get_booking($booking_id);
        if ($booking) {
            $this->handle_transition($booking, $old_status, $new_status);
        }
    }

    private function handle_transition(object $booking, string $old_status, string $new_status): void
    {
        $booking_id = (int) $booking->id;
        if ($old_status === $new_status) {
            return;
        }
        $was_inactive = in_array($old_status, self::INACTIVE_BOOKING_STATUSES, true);
        $now_inactive = in_array($new_status, self::INACTIVE_BOOKING_STATUSES, true);
        $credit       = $this->booking_credit($booking_id);
        if (empty($credit)) {
            return; // این نوبت با اعتبار بسته ثبت نشده
        }

        if ($now_inactive && !$was_inactive) {
            $session = $booking->booking_date . ' ' . substr((string) $booking->booking_time, 0, 5) . ':00';
            $hours   = (int) self::opt('zdp_pkg_refund_hours');
            foreach ($credit as $pid => $net) {
                if ($net >= 0) {
                    continue;
                }
                if (Package_Rules::refund_allowed($session, current_time('Y-m-d H:i:s'), $hours)) {
                    $this->restore($pid, 'cancel_refund', $booking_id);
                } else {
                    audit_log('package_credit_kept_late_cancel', ['package_id' => $pid, 'booking_id' => $booking_id]);
                }
            }
            return;
        }

        if ($was_inactive && !$now_inactive) {
            unset($this->preconsumed[$booking_id]); // کسر قبلاً در filter_status_change_error انجام شد
            foreach ($credit as $pid => $net) {
                if ($net < 0) {
                    continue; // هنوز کسر شده است
                }
                $pkg = $this->get_package($pid);
                if (!$pkg || !$this->consume($pid, (int) $pkg->user_id, 'uncancel', $booking_id)) {
                    audit_log('package_credit_uncancel_failed', ['package_id' => $pid, 'booking_id' => $booking_id]);
                }
            }
        }
    }

    /** نوبت‌هایی که اعتبارشان در همین درخواست پیش از نوشتن وضعیت کسر شد. */
    private array $preconsumed = [];

    /**
     * ۱.۱۶.۱ (رفع باگ P1 بازبینی Codex روی ۱.۱۵.۰): برگرداندن نوبتِ لغوشده‌ای
     * که جلسه‌اش به بسته برگشته بود، قبلاً حتی وقتی بسته تمام/منقضی/لغو شده
     * بود موفق می‌شد و نوبت بدون کسر اعتبار دوباره فعال می‌شد (فقط یک لاگ
     * «uncancel_failed» می‌ماند). حالا کسر پیش از نوشتن وضعیت و به‌صورت اتمیک
     * انجام می‌شود؛ اگر ممکن نباشد تغییر وضعیت رد می‌شود.
     *
     * @param string $error خطای فیلترهای قبلی
     */
    public function filter_status_change_error($error, int $booking_id, string $old_status, string $new_status): string
    {
        $error = (string) $error;
        if ($error !== '') {
            return $error;
        }
        $was_inactive = in_array($old_status, self::INACTIVE_BOOKING_STATUSES, true);
        $now_inactive = in_array($new_status, self::INACTIVE_BOOKING_STATUSES, true);
        if (!$was_inactive || $now_inactive) {
            return '';
        }
        $credit = $this->booking_credit($booking_id);
        foreach ($credit as $pid => $net) {
            if ($net < 0) {
                continue; // لغو دیرهنگام بود؛ جلسه هنوز کسر شده است
            }
            $pkg = $this->get_package((int) $pid);
            if (!$pkg || !$this->consume((int) $pid, (int) $pkg->user_id, 'uncancel', $booking_id)) {
                audit_log('package_credit_uncancel_refused', ['package_id' => (int) $pid, 'booking_id' => $booking_id]);
                return 'این نوبت با اعتبار بسته ثبت شده بود و بسته دیگر جلسه‌ی قابل‌استفاده ندارد (تمام، منقضی یا لغو شده). ابتدا اعتبار بسته را تنظیم کنید یا نوبت تازه ثبت کنید.';
            }
            $this->preconsumed[$booking_id][] = (int) $pid;
        }

        return '';
    }

    /** نوشتن وضعیت بعد از کسر پیشین شکست خورد → همان جلسه برگردد. */
    public function on_status_change_failed(int $booking_id, string $old_status, string $new_status): void
    {
        foreach ($this->preconsumed[$booking_id] ?? [] as $pid) {
            $this->restore((int) $pid, 'uncancel_write_failed', $booking_id);
        }
        unset($this->preconsumed[$booking_id]);
    }

    /** حذف نوبت (بعد از حذف موفق): همان قانون لغو، اگر نوبت هنوز اعتبار در دست داشت. */
    public function on_booking_deleted(object $booking): void
    {
        if (in_array((string) $booking->status, self::INACTIVE_BOOKING_STATUSES, true)) {
            return;
        }
        $this->handle_transition($booking, (string) $booking->status, 'لغو شده');
    }

    // ─────────────────────────── خرید (مراجع) ───────────────────────────

    public function ajax_buy_package(): void
    {
        $this->security->verify_ajax_nonce();

        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'برای خرید بسته ابتدا وارد پنل شوید.']);
        }
        if (!self::enabled()) {
            wp_send_json_error(['message' => 'خرید بسته در حال حاضر فعال نیست.']);
        }

        $user_id = get_current_user_id();
        if (!$this->security->allow('pkg_buy_' . $user_id, 5, 300)) {
            wp_send_json_error(['message' => 'تعداد درخواست‌های شما بیش از حد مجاز است. کمی صبر کنید.']);
        }

        $service_id = isset($_POST['service_id']) ? sanitize_text_field(wp_unslash($_POST['service_id'])) : '';
        $total      = isset($_POST['offer_total']) ? (int) $_POST['offer_total'] : 0;
        $result     = $this->create_purchase($user_id, $service_id, $total);

        if ($result['success']) {
            wp_send_json_success($result['data']);
        }
        wp_send_json_error($result['data']);
    }

    /** @return array{success: bool, data: array<string, mixed>} */
    public function create_purchase(int $user_id, string $service_id, int $total, string $force_method = ''): array
    {
        $service = $this->find_service($service_id);
        $offer   = Package_Rules::find_offer(self::offers(), $total);
        if ($service === null || $offer === null) {
            return ['success' => false, 'data' => ['message' => 'بسته‌ی انتخاب‌شده معتبر نیست.']];
        }

        $unit   = Package_Rules::price_to_int($service['price'] ?? '');
        $amount = Package_Rules::package_amount($unit, $offer);
        if ($amount <= 0) {
            return ['success' => false, 'data' => ['message' => 'قیمت این خدمت تعریف نشده است.']];
        }

        global $wpdb;
        $t      = Installer::table('packages');
        $method = get_option('zdp_payment_method', 'zarinpal') === 'manual' ? 'manual' : 'zarinpal';
        // ۱.۲۲.۰: خرید از بازوی بله همیشه کارت‌به‌کارت است (رسید در همان گفتگو).
        if ($force_method === 'manual') {
            $method = 'manual';
        }

        if ($method === 'manual') {
            $pending = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $t WHERE user_id = %d AND status = 'pending_receipt'",
                $user_id
            ));
            if ($pending > 0) {
                return ['success' => false, 'data' => ['message' => 'یک بسته‌ی در انتظار تایید واریز دارید. لطفاً ابتدا رسید آن را در بخش «بسته‌های من» ثبت کنید.']];
            }
        }

        $ok = $wpdb->insert($t, [
            'user_id'        => $user_id,
            'service_id'     => (string) $service['id'],
            'service_name'   => sanitize_text_field((string) ($service['name'] ?? '')),
            'sessions_total' => (int) $offer['total'],
            'sessions_free'  => (int) $offer['free'],
            'sessions_bonus' => 0,
            'sessions_used'  => 0,
            'unit_price'     => $unit,
            'amount'         => $amount,
            'status'         => $method === 'manual' ? self::STATUS_PENDING_RECEIPT : self::STATUS_PENDING_PAYMENT,
            'payment_method' => $method,
            'created_at'     => now_utc(),
            'updated_at'     => now_utc(),
        ], ['%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s']);

        if (!$ok) {
            return ['success' => false, 'data' => ['message' => 'خطا در ثبت بسته. لطفاً دوباره تلاش کنید.']];
        }
        $package_id = (int) $wpdb->insert_id;
        audit_log('package_purchase_started', ['package_id' => $package_id, 'user_id' => $user_id, 'method' => $method]);

        if ($method === 'manual') {
            $this->notify_admin('درخواست خرید بسته (کارت‌به‌کارت)', $package_id);
            do_action('zdp_package_purchase_requested', $package_id, $user_id);

            return ['success' => true, 'data' => [
                'manual_payment' => true,
                'package_id'     => $package_id,
                'redirect'       => add_query_arg('zdp_pkg', 'pending', zdp_panel_url()) . '#zdp-packages',
                'message'        => 'بسته ثبت شد. مبلغ را واریز کنید و رسید را در بخش «بسته‌های من» آپلود کنید؛ بعد از تایید، جلسات بسته فعال می‌شود.',
            ]];
        }

        $payment = $this->gateway->request_payment(
            $amount,
            sprintf('خرید %s — %s', Package_Rules::offer_label($offer), (string) ($service['name'] ?? '')),
            add_query_arg(['zdp_package_callback' => $package_id], zdp_panel_url())
        );

        if (empty($payment['success'])) {
            $wpdb->update($t, ['status' => self::STATUS_FAILED, 'updated_at' => now_utc()], ['id' => $package_id], ['%s', '%s'], ['%d']);

            return ['success' => false, 'data' => ['message' => $payment['message'] ?? 'خطا در اتصال به درگاه پرداخت.']];
        }

        $wpdb->update($t, ['authority' => (string) $payment['authority']], ['id' => $package_id], ['%s'], ['%d']);

        return ['success' => true, 'data' => ['redirect' => $payment['gateway_url']]];
    }

    /** بازگشت از زرین‌پال (الگوی PRG، مثل Booking::handle_zarinpal_callback). */
    public function handle_zarinpal_callback(): void
    {
        if (!isset($_GET['zdp_package_callback'])) {
            return;
        }

        $package_id = (int) $_GET['zdp_package_callback'];
        $authority  = isset($_GET['Authority']) ? sanitize_text_field(wp_unslash($_GET['Authority'])) : '';
        $status     = isset($_GET['Status']) ? sanitize_text_field(wp_unslash($_GET['Status'])) : '';
        $redirect   = zdp_panel_url();

        global $wpdb;
        $t   = Installer::table('packages');
        $pkg = $authority !== '' ? $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id = %d AND authority = %s", $package_id, $authority)) : null;

        // فقط از «در انتظار پرداخت» جلو می‌رود؛ رفرش/تکرار callback اثری ندارد.
        if (!$pkg || $pkg->status !== self::STATUS_PENDING_PAYMENT) {
            $flag = ($pkg && $pkg->status === self::STATUS_ACTIVE) ? 'success' : 'failed';
            wp_safe_redirect(add_query_arg('zdp_pkg', $flag, $redirect) . '#zdp-packages');
            exit;
        }

        if ($status !== 'OK') {
            $wpdb->update($t, ['status' => self::STATUS_FAILED, 'updated_at' => now_utc()], ['id' => $package_id], ['%s', '%s'], ['%d']);
            audit_log('package_payment_cancelled', ['package_id' => $package_id]);
            wp_safe_redirect(add_query_arg('zdp_pkg', 'failed', $redirect) . '#zdp-packages');
            exit;
        }

        $verification = $this->gateway->verify_payment($authority, (int) $pkg->amount);
        if (!empty($verification['success'])) {
            $this->activate($package_id, (string) $verification['ref_id'], 'gateway');
            wp_safe_redirect(add_query_arg('zdp_pkg', 'success', $redirect) . '#zdp-packages');
        } else {
            $wpdb->update($t, ['status' => self::STATUS_FAILED, 'updated_at' => now_utc()], ['id' => $package_id], ['%s', '%s'], ['%d']);
            audit_log('package_payment_verification_failed', ['package_id' => $package_id]);
            wp_safe_redirect(add_query_arg('zdp_pkg', 'failed', $redirect) . '#zdp-packages');
        }
        exit;
    }

    /** فعال‌سازی بعد از تایید پرداخت؛ فقط از وضعیت‌های در انتظار. */
    public function activate(int $package_id, string $ref_id, string $by): bool
    {
        global $wpdb;
        $t   = Installer::table('packages');
        $now = now_utc();
        if ($ref_id === '') {
            $ref_id = 'PK-' . strtoupper(wp_generate_password(6, false, false));
        }
        $expires = Package_Rules::expiry_from($now, (int) self::opt('zdp_pkg_expiry_days'));

        if ($expires === null) {
            $sql = $wpdb->prepare(
                "UPDATE $t SET status = 'active', ref_id = %s, activated_at = %s, updated_at = %s, expires_at = NULL
                 WHERE id = %d AND status IN ('pending_payment', 'pending_receipt')",
                $ref_id, $now, $now, $package_id
            );
        } else {
            $sql = $wpdb->prepare(
                "UPDATE $t SET status = 'active', ref_id = %s, activated_at = %s, updated_at = %s, expires_at = %s
                 WHERE id = %d AND status IN ('pending_payment', 'pending_receipt')",
                $ref_id, $now, $now, $expires, $package_id
            );
        }
        $affected = $wpdb->query($sql);

        if ((int) $affected !== 1) {
            return false;
        }

        $pkg = $this->get_package($package_id);
        if ($pkg) {
            $this->ledger($package_id, (int) $pkg->user_id, (int) $pkg->sessions_total, 'purchase', 0, $by . ' ' . $ref_id);
            if ($by === 'gateway') {
                $this->notify_admin('خرید بسته (پرداخت آنلاین موفق)', $package_id);
            }
        }
        audit_log('package_activated', ['package_id' => $package_id, 'by' => $by]);

        return true;
    }

    /** بسته‌های زرین‌پالی که مراجع هرگز از درگاه برنگشت → ناموفق. */
    public function expire_stale_pending(): void
    {
        global $wpdb;
        $t      = Installer::table('packages');
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::PENDING_PAYMENT_EXPIRE_MINUTES * 60);
        $wpdb->query($wpdb->prepare(
            "UPDATE $t SET status = 'failed', updated_at = %s WHERE status = 'pending_payment' AND created_at < %s",
            now_utc(),
            $cutoff
        ));
    }

    public function ajax_upload_receipt(): void
    {
        $this->security->verify_ajax_nonce();
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'برای آپلود رسید ابتدا وارد پنل شوید.']);
        }

        $user_id    = get_current_user_id();
        $package_id = isset($_POST['package_id']) ? (int) $_POST['package_id'] : 0;
        if (!$this->security->allow('pkg_receipt_' . $user_id, 10, 600)) {
            wp_send_json_error(['message' => 'تعداد تلاش‌های شما بیش از حد مجاز است. کمی صبر کنید.']);
        }

        $pkg = $package_id ? $this->get_package($package_id) : null;
        if (!$pkg || (int) $pkg->user_id !== $user_id) {
            wp_send_json_error(['message' => 'بسته‌ی مورد نظر یافت نشد.']);
        }
        if ($pkg->status !== self::STATUS_PENDING_RECEIPT) {
            wp_send_json_error(['message' => 'این بسته در انتظار تایید واریز نیست.']);
        }
        if (empty($_FILES['receipt']) || !is_array($_FILES['receipt'])) {
            wp_send_json_error(['message' => 'فایلی انتخاب نشده است.']);
        }

        $file = $_FILES['receipt'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            wp_send_json_error(['message' => 'خطا در دریافت فایل. لطفاً دوباره تلاش کنید.']);
        }
        if ((int) ($file['size'] ?? 0) > self::RECEIPT_MAX_BYTES) {
            wp_send_json_error(['message' => 'حجم فایل بیش از حد مجاز (۵ مگابایت) است.']);
        }
        $checked = wp_check_filetype_and_ext((string) $file['tmp_name'], (string) $file['name'], self::RECEIPT_ALLOWED_MIME);
        if (empty($checked['ext']) || empty($checked['type'])) {
            wp_send_json_error(['message' => 'فقط فایل تصویری (jpg یا png) پذیرفته می‌شود.']);
        }
        if (@getimagesize((string) $file['tmp_name']) === false) {
            wp_send_json_error(['message' => 'فایل ارسالی یک تصویر معتبر نیست.']);
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $dir_filter = static function (array $dirs): array {
            $dirs['subdir'] = '/zdp-receipts/packages' . $dirs['subdir'];
            $dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
            $dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];

            return $dirs;
        };
        add_filter('upload_dir', $dir_filter);
        $file['name'] = 'pkg-receipt-' . $package_id . '-' . wp_generate_password(12, false, false) . '.' . $checked['ext'];
        $moved        = wp_handle_upload($file, ['test_form' => false, 'mimes' => self::RECEIPT_ALLOWED_MIME]);
        remove_filter('upload_dir', $dir_filter);

        if (empty($moved['file']) || !empty($moved['error'])) {
            wp_send_json_error(['message' => 'ذخیره‌ی فایل ناموفق بود. لطفاً دوباره تلاش کنید.']);
        }

        $basedir = wp_upload_dir()['basedir'];
        // ۱.۱۵.۱ — رسید قبلی حذف نمی‌شود (شواهد مالی)؛ فقط در Audit ثبت می‌شود.
        if (!empty($pkg->receipt_path)) {
            audit_log('package_receipt_replaced', ['package_id' => $package_id, 'previous_path' => (string) $pkg->receipt_path]);
        }
        Receipt_Access::protect_directory();
        $receipt_dir = dirname((string) $moved['file']);
        if (!is_file($receipt_dir . '/index.php')) {
            @file_put_contents($receipt_dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
        $relative = ltrim(str_replace($basedir, '', (string) $moved['file']), '/\\');

        global $wpdb;
        $wpdb->update(
            Installer::table('packages'),
            ['receipt_path' => $relative, 'receipt_uploaded_at' => now_utc(), 'updated_at' => now_utc()],
            ['id' => $package_id],
            ['%s', '%s', '%s'],
            ['%d']
        );
        audit_log('package_receipt_uploaded', ['package_id' => $package_id]);
        $this->notify_admin('رسید واریز بسته آپلود شد', $package_id);
        do_action('zdp_package_receipt_uploaded', $package_id, 'site');

        wp_send_json_success(['message' => 'رسید با موفقیت آپلود شد و در انتظار تایید ادمین است.']);
    }

    /**
     * ۱.۲۲.۰ — رسید بسته که از بازوی بله رسیده (بایت‌های تصویر): همان پوشه‌ی خصوصی
     * zdp-receipts/packages، همان بررسی نوع/حجم، همان Audit و ایمیل مدیر مسیر سایت.
     *
     * @return array{success: bool, message: string}
     */
    public function store_receipt_bytes(int $user_id, int $package_id, string $bytes, string $channel = 'bale'): array
    {
        $pkg = $package_id > 0 ? $this->get_package($package_id) : null;
        if (!$pkg || (int) $pkg->user_id !== $user_id) {
            return ['success' => false, 'message' => 'بسته‌ی مورد نظر یافت نشد.'];
        }
        if ($pkg->status !== self::STATUS_PENDING_RECEIPT) {
            return ['success' => false, 'message' => 'این بسته در انتظار تایید واریز نیست.'];
        }
        if ($bytes === '' || strlen($bytes) > self::RECEIPT_MAX_BYTES) {
            return ['success' => false, 'message' => 'حجم فایل باید کمتر از ۵ مگابایت باشد.'];
        }
        $info = @getimagesizefromstring($bytes);
        $type = is_array($info) ? (int) ($info[2] ?? 0) : 0;
        $ext  = $type === IMAGETYPE_JPEG ? 'jpg' : ($type === IMAGETYPE_PNG ? 'png' : '');
        if ($ext === '') {
            return ['success' => false, 'message' => 'فقط عکس رسید (jpg یا png) پذیرفته می‌شود.'];
        }

        $sub = '/' . Receipt_Access::DIR . '/packages/' . gmdate('Y/m');
        $dir = wp_upload_dir()['basedir'] . $sub;
        if (!wp_mkdir_p($dir)) {
            return ['success' => false, 'message' => 'ذخیره‌ی رسید ممکن نشد. لطفاً دوباره تلاش کنید.'];
        }
        $name = 'pkg-receipt-' . $package_id . '-' . wp_generate_password(12, false, false) . '.' . $ext;
        if (file_put_contents($dir . '/' . $name, $bytes) === false) {
            return ['success' => false, 'message' => 'ذخیره‌ی رسید ممکن نشد. لطفاً دوباره تلاش کنید.'];
        }
        Receipt_Access::protect_directory();
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
        if (!empty($pkg->receipt_path)) {
            audit_log('package_receipt_replaced', ['package_id' => $package_id, 'previous_path' => (string) $pkg->receipt_path]);
        }

        global $wpdb;
        $wpdb->update(
            Installer::table('packages'),
            ['receipt_path' => ltrim($sub . '/' . $name, '/'), 'receipt_uploaded_at' => now_utc(), 'updated_at' => now_utc()],
            ['id' => $package_id],
            ['%s', '%s', '%s'],
            ['%d']
        );
        audit_log('package_receipt_uploaded', ['package_id' => $package_id, 'channel' => sanitize_key($channel)]);
        $this->notify_admin('رسید واریز بسته آپلود شد', $package_id);
        do_action('zdp_package_receipt_uploaded', $package_id, sanitize_key($channel));

        return ['success' => true, 'message' => 'رسید ذخیره شد.'];
    }

    /** ۱.۲۲.۰ — رد بسته‌ی در انتظار (همان UPDATE شرطی دکمه‌ی «رد» تب بسته‌ها). */
    public function reject_pending(int $package_id): bool
    {
        global $wpdb;
        $n = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Installer::table('packages') . " SET status = 'rejected', updated_at = %s WHERE id = %d AND status IN ('pending_payment', 'pending_receipt')",
            now_utc(),
            $package_id
        ));
        audit_log('package_rejected', ['package_id' => $package_id]);

        return (int) $n === 1;
    }

    /**
     * ۱.۲۲.۰ — پیشنهادهای قابل خرید یک خدمت با مبلغ واقعی (همان جدول قیمت خرید سایت).
     *
     * @return array<int, array{total:int, free:int, amount:int, label:string}>
     */
    public function offers_for_service(string $service_id): array
    {
        $prices = $this->price_table()[$service_id] ?? [];
        $out    = [];
        foreach (self::offers() as $o) {
            $total = (int) $o['total'];
            if (isset($prices[$total]) && $prices[$total] > 0) {
                $out[] = ['total' => $total, 'free' => (int) $o['free'], 'amount' => (int) $prices[$total], 'label' => Package_Rules::offer_label($o)];
            }
        }

        return $out;
    }

    public static function receipt_url(object $pkg): string
    {
        if (empty($pkg->receipt_path)) {
            return '';
        }

        return Receipt_Access::url('package', (int) $pkg->id);
    }

    private function notify_admin(string $subject, int $package_id): void
    {
        $email = (string) get_option('admin_email');
        if ($email === '') {
            return;
        }
        $pkg = $this->get_package($package_id);
        if (!$pkg) {
            return;
        }
        wp_mail(
            $email,
            'پیوند امن — ' . $subject,
            sprintf(
                "%s\nبسته #%d — %s — %d جلسه\nمبلغ: %s تومان\nروش پرداخت: %s\nبررسی: %s",
                $subject,
                $package_id,
                (string) $pkg->service_name,
                (int) $pkg->sessions_total,
                number_format((float) $pkg->amount),
                $pkg->payment_method === 'manual' ? 'کارت‌به‌کارت' : 'درگاه آنلاین',
                admin_url('admin.php?page=zdp-admin&tab=packages')
            )
        );
    }

    // ─────────────────────────── نمای مراجع ───────────────────────────

    /**
     * انتخاب «نحوه‌ی پرداخت» داخل ویجت رزرو (هم /checkout/ و هم پنل).
     * این HTML ممکن است کش شود، پس هیچ داده‌ی شخصی ندارد؛ اعتبار کاربر بعداً
     * از پاسخ بدون‌کش REST (credits) با JS اعمال می‌شود.
     */
    public function render_widget_payment_options(string $html, array $services): string
    {
        // ۱.۱۶.۱ (رفع باگ P2 بازبینی Codex): خاموش‌کردن «فروش بسته» نباید
        // استفاده از اعتبارِ بسته‌های خریداری‌شده را هم از ویجت حذف کند. گزینه‌ی
        // «استفاده از اعتبار بسته» همیشه چاپ می‌شود (تا JS از پاسخ بدون‌کش
        // credits نمایشش دهد)؛ فقط «خرید بسته» به فعال‌بودن فروش وابسته است.
        $sales  = self::enabled();
        $prices = $sales ? $this->price_table() : [];
        if (empty($prices)) {
            $sales = false;
        }
        $offers = $sales ? self::offers() : [];
        $uid    = function_exists('wp_unique_id') ? wp_unique_id('zdp-paymode-') : 'zdp-paymode-' . wp_rand(1000, 9999);

        ob_start();
        ?>
        <div class="zdp-bw-paymode<?php echo $sales ? '' : ' zdp-bw-paymode--credit-only'; ?>" data-prices="<?php echo esc_attr((string) wp_json_encode($prices)); ?>"<?php echo $sales ? '' : ' data-credit-only="1" hidden'; ?>>
            <span class="zdp-bw-paymode-label">نحوه‌ی پرداخت</span>
            <div class="zdp-bw-paymode-options" role="radiogroup" aria-label="نحوه‌ی پرداخت">
                <label class="zdp-bw-paymode-opt zdp-bw-paymode-opt--credit" hidden>
                    <input type="radio" name="<?php echo esc_attr($uid); ?>" value="credit">
                    <span>استفاده از اعتبار بسته <small class="zdp-bw-credit-left"></small></span>
                </label>
                <label class="zdp-bw-paymode-opt">
                    <input type="radio" name="<?php echo esc_attr($uid); ?>" value="single" checked>
                    <span>پرداخت تک‌جلسه</span>
                </label>
                <?php if ($sales) : ?>
                <label class="zdp-bw-paymode-opt">
                    <input type="radio" name="<?php echo esc_attr($uid); ?>" value="package">
                    <span>خرید بسته با جلسه‌ی هدیه</span>
                </label>
                <?php endif; ?>
            </div>
            <?php if ($sales) : ?>
            <div class="zdp-bw-pkg-offers" hidden>
                <?php foreach ($offers as $i => $o) : ?>
                    <label class="zdp-pkg-offer">
                        <input type="radio" name="<?php echo esc_attr($uid); ?>-offer" value="<?php echo (int) $o['total']; ?>" <?php checked($i, 0); ?>>
                        <span class="zdp-pkg-offer-body">
                            <strong><?php echo esc_html(Package_Rules::offer_label($o)); ?></strong>
                            <span class="zdp-pkg-offer-price" data-total="<?php echo (int) $o['total']; ?>"></span>
                        </span>
                    </label>
                <?php endforeach; ?>
                <p class="zdp-pkg-offer-note">مبلغ بسته = تعداد جلسات پرداختی × قیمت هر جلسه‌ی همین خدمت. جلسات بسته بعد از تایید پرداخت فعال می‌شود و هنگام رزرو، به‌جای پرداخت از آن کم می‌شود.</p>
                <button type="button" class="zdp-btn-primary zdp-bw-pkg-buy">
                    <span class="zdp-btn-label">خرید بسته</span>
                    <span class="zdp-btn-spinner" aria-hidden="true"></span>
                </button>
                <p class="zdp-bw-pkg-result" role="status" aria-live="polite"></p>
            </div>
            <?php endif; ?>
        </div>
        <?php
        return $html . (string) ob_get_clean();
    }

    /** بخش «بسته‌های من» داخل تب نوبت‌های پنل. */
    public function render_panel_section(string $html, int $user_id): string
    {
        if ($user_id <= 0) {
            return $html;
        }
        $packages = $this->get_packages_for_user($user_id);
        if (empty($packages) && !self::enabled()) {
            return $html;
        }

        $flag  = isset($_GET['zdp_pkg']) ? sanitize_key((string) $_GET['zdp_pkg']) : '';
        $cards = get_option('zdp_manual_payment_cards', []);

        ob_start();
        ?>
        <section class="zdp-card zdp-packages" id="zdp-packages">
            <h3><span class="zdp-icon-inline"><?php echo zdp_icon('appointments', 18); ?></span> بسته‌های من</h3>
            <?php if ($flag === 'success') : ?>
                <p class="zdp-success zdp-pkg-flash" role="status">پرداخت بسته با موفقیت انجام شد و جلسات آن فعال است.</p>
            <?php elseif ($flag === 'failed') : ?>
                <p class="zdp-error zdp-pkg-flash" role="alert">پرداخت بسته انجام نشد. در صورت کسر وجه، با پشتیبانی تماس بگیرید.</p>
            <?php endif; ?>

            <?php if (empty($packages)) : ?>
                <p class="zdp-pkg-empty">هنوز بسته‌ای ندارید. با خرید بسته‌ی چندجلسه‌ای، جلسه‌ی هدیه دریافت می‌کنید؛ از بخش «نحوه‌ی پرداخت» در فرم رزرو بالا، گزینه‌ی «خرید بسته» را انتخاب کنید.</p>
            <?php else : ?>
                <ul class="zdp-pkg-list">
                    <?php foreach ($packages as $p) :
                        $remaining = self::remaining_of($p);
                        $capacity  = max(1, (int) $p->sessions_total + (int) $p->sessions_bonus);
                        $expired   = $p->status === self::STATUS_ACTIVE && Package_Rules::is_expired($p->expires_at ?? null, now_utc());
                        $label     = Package_Rules::status_label((string) $p->status, $remaining, $expired);
                        $pct       = (int) round(100 * min($capacity, (int) $p->sessions_used) / $capacity);
                        ?>
                        <li class="zdp-pkg-item zdp-pkg-item--<?php echo esc_attr((string) $p->status); ?>">
                            <div class="zdp-pkg-head">
                                <strong><?php echo esc_html((string) $p->service_name); ?></strong>
                                <span class="zdp-status zdp-pkg-status"><?php echo esc_html($label); ?></span>
                            </div>
                            <div class="zdp-pkg-meta">
                                <?php echo esc_html(Package_Rules::offer_label(['total' => (int) $p->sessions_total, 'free' => (int) $p->sessions_free])); ?>
                                — <?php echo esc_html(Booking::format_price($p->amount)); ?> تومان
                            </div>
                            <?php if ($p->status === self::STATUS_ACTIVE) : ?>
                                <div class="zdp-pkg-count">
                                    <span>باقی‌مانده: <b><?php echo esc_html(Package_Rules::fa_num($remaining)); ?></b> از <?php echo esc_html(Package_Rules::fa_num($capacity)); ?> جلسه</span>
                                    <span>استفاده‌شده: <?php echo esc_html(Package_Rules::fa_num((int) $p->sessions_used)); ?></span>
                                </div>
                                <div class="zdp-pkg-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo (int) $capacity; ?>" aria-valuenow="<?php echo (int) $p->sessions_used; ?>"><i style="width:<?php echo (int) $pct; ?>%"></i></div>
                                <?php if (!empty($p->expires_at)) : ?>
                                    <div class="zdp-pkg-meta">اعتبار تا: <?php echo esc_html(Jalali::gregorian_to_jalali_string(get_date_from_gmt((string) $p->expires_at, 'Y-m-d'))); ?></div>
                                <?php endif; ?>
                            <?php elseif ($p->status === self::STATUS_PENDING_RECEIPT && str_starts_with((string) $p->authority, 'BW:')) : ?>
                                <p class="zdp-pkg-receipt-ok"><span class="zdp-icon-inline"><?php echo zdp_icon('check', 16); ?></span> مبلغ <strong><?php echo esc_html(Booking::format_price($p->amount)); ?> تومان</strong> با کیف پول بله پرداخت شد و در انتظار تأیید پذیرش است. بعد از تأیید، جلسات بسته فعال می‌شود.</p>
                            <?php elseif ($p->status === self::STATUS_PENDING_RECEIPT) : ?>
                                <p>مبلغ <strong><?php echo esc_html(Booking::format_price($p->amount)); ?> تومان</strong> را به یکی از کارت‌های زیر واریز کرده و تصویر رسید را آپلود کنید. بعد از تایید ادمین، جلسات بسته فعال می‌شود.</p>
                                <?php if (!empty($cards)) : ?>
                                    <ul class="zdp-card-list">
                                        <?php foreach ((array) $cards as $card) : ?>
                                            <li>
                                                <strong dir="ltr"><?php echo esc_html($card['card_number'] ?? ''); ?></strong>
                                                <span><?php echo esc_html(($card['bank_name'] ?? '') . ' — ' . ($card['holder_name'] ?? '')); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php do_action('zdp_package_pending_payment_extra', $p, $user_id); ?>
                                <?php if (!empty($p->receipt_path)) : ?>
                                    <p class="zdp-pkg-receipt-ok"><span class="zdp-icon-inline"><?php echo zdp_icon('check', 16); ?></span> رسید ارسال شد و در انتظار بررسی است. <a href="<?php echo esc_url(self::receipt_url($p)); ?>" target="_blank" rel="noopener noreferrer">مشاهده‌ی رسید</a></p>
                                <?php endif; ?>
                                <form class="zdp-pkg-receipt-form" enctype="multipart/form-data" data-package-id="<?php echo (int) $p->id; ?>">
                                    <label>تصویر رسید واریز (jpg یا png)
                                        <input type="file" name="receipt" accept="image/png,image/jpeg" required>
                                    </label>
                                    <button type="submit" class="zdp-btn-primary">
                                        <span class="zdp-btn-label"><?php echo empty($p->receipt_path) ? 'آپلود رسید' : 'آپلود رسید جدید'; ?></span>
                                        <span class="zdp-btn-spinner" aria-hidden="true"></span>
                                    </button>
                                    <p class="zdp-pkg-receipt-result" role="status"></p>
                                </form>
                            <?php endif; ?>
                            <div class="zdp-pkg-meta zdp-pkg-date">تاریخ ثبت: <?php echo esc_html(Jalali::gregorian_to_jalali_string(get_date_from_gmt((string) $p->created_at, 'Y-m-d'))); ?><?php if (!empty($p->ref_id)) : ?> — کد پیگیری: <span dir="ltr"><?php echo esc_html((string) $p->ref_id); ?></span><?php endif; ?></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php
        return $html . (string) ob_get_clean();
    }

    // ─────────────────────────── پیشخوان ───────────────────────────

    /** ۱.۱۷.۰: پذیرش هم بسته‌ها را مدیریت می‌کند (تایید/رد/تنظیم/ثبت)؛ تنظیمات فقط مدیر. */
    private function assert_can_manage(): void
    {
        Reception_Role::require_can();
    }

    private function assert_can_manage_settings(): void
    {
        if (!current_user_can(Security::CAPABILITY) && !current_user_can('manage_options')) {
            wp_die('دسترسی غیرمجاز', 403);
        }
    }

    private function back(string $notice): void
    {
        wp_safe_redirect(admin_url('admin.php?page=zdp-admin&tab=packages&zdp_pkg_notice=' . rawurlencode($notice)));
        exit;
    }

    private function posted_package(string $action): object
    {
        $this->assert_can_manage();
        $id = (int) ($_POST['package_id'] ?? 0);
        check_admin_referer('zdp_pkg_' . $action . '_' . $id, 'zdp_pkg_nonce');
        $pkg = $id ? $this->get_package($id) : null;
        if (!$pkg) {
            $this->back('not_found');
        }

        return $pkg;
    }

    public function handle_admin_approve(): void
    {
        $pkg = $this->posted_package('approve');
        $this->back($this->activate((int) $pkg->id, '', 'admin') ? 'approved' : 'invalid_state');
    }

    public function handle_admin_reject(): void
    {
        $pkg = $this->posted_package('reject');
        $this->back($this->reject_pending((int) $pkg->id) ? 'rejected' : 'invalid_state');
    }

    public function handle_admin_cancel(): void
    {
        $pkg  = $this->posted_package('cancel');
        $note = sanitize_text_field(wp_unslash((string) ($_POST['note'] ?? '')));
        global $wpdb;
        $n = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Installer::table('packages') . " SET status = 'cancelled', updated_at = %s WHERE id = %d AND status = 'active'",
            now_utc(),
            (int) $pkg->id
        ));
        if ((int) $n === 1) {
            $this->ledger((int) $pkg->id, (int) $pkg->user_id, 0, 'cancel', 0, $note);
            audit_log('package_cancelled', ['package_id' => (int) $pkg->id]);
        }
        $this->back((int) $n === 1 ? 'cancelled' : 'invalid_state');
    }

    /** تنظیم دستی اعتبار: +n جلسه اضافه یا −n جلسه کم (ستون sessions_bonus). */
    public function handle_admin_adjust(): void
    {
        $pkg   = $this->posted_package('adjust');
        $delta = (int) normalize_digits(sanitize_text_field(wp_unslash((string) ($_POST['delta'] ?? '0'))));
        $note  = sanitize_text_field(wp_unslash((string) ($_POST['note'] ?? '')));
        if ($delta === 0 || abs($delta) > 50) {
            $this->back('adjust_invalid');
        }
        // نتیجه نباید مانده را منفی کند.
        if (self::remaining_of($pkg) + $delta < 0) {
            $this->back('adjust_negative');
        }
        global $wpdb;
        $n = $wpdb->query($wpdb->prepare(
            'UPDATE ' . Installer::table('packages') . ' SET sessions_bonus = sessions_bonus + %d, updated_at = %s WHERE id = %d AND sessions_total + sessions_bonus + %d >= sessions_used',
            $delta,
            now_utc(),
            (int) $pkg->id,
            $delta
        ));
        if ((int) $n === 1) {
            $this->ledger((int) $pkg->id, (int) $pkg->user_id, $delta, 'admin_adjust', 0, $note);
            audit_log('package_adjusted', ['package_id' => (int) $pkg->id, 'delta' => $delta]);
        }
        $this->back((int) $n === 1 ? 'adjusted' : 'adjust_negative');
    }

    public function handle_admin_transfer(): void
    {
        $pkg = $this->posted_package('transfer');
        if ((int) self::opt('zdp_pkg_transferable') !== 1) {
            $this->back('transfer_disabled');
        }
        $mobile = to_local_format(sanitize_text_field(wp_unslash((string) ($_POST['mobile'] ?? ''))));
        if (!is_valid_mobile($mobile)) {
            $this->back('mobile_invalid');
        }
        $users = get_users(['meta_key' => 'cellphone', 'meta_value' => $mobile, 'number' => 1, 'fields' => ['ID']]);
        if (empty($users)) {
            $users = get_users(['meta_key' => 'zdp_mobile', 'meta_value' => $mobile, 'number' => 1, 'fields' => ['ID']]);
        }
        if (empty($users)) {
            $this->back('client_not_found');
        }
        $to = (int) $users[0]->ID;
        if ($to === (int) $pkg->user_id) {
            $this->back('transfer_same');
        }
        global $wpdb;
        $wpdb->update(Installer::table('packages'), ['user_id' => $to, 'updated_at' => now_utc()], ['id' => (int) $pkg->id], ['%d', '%s'], ['%d']);
        $this->ledger((int) $pkg->id, $to, 0, 'transfer', 0, 'from user ' . (int) $pkg->user_id);
        audit_log('package_transferred', ['package_id' => (int) $pkg->id, 'from' => (int) $pkg->user_id, 'to' => $to]);
        $this->back('transferred');
    }

    /** ثبت بسته‌ای که حضوری/تلفنی در پذیرش فروخته و پرداخت شده است. */
    public function handle_admin_create_manual(): void
    {
        $this->assert_can_manage();
        check_admin_referer('zdp_pkg_create_manual', 'zdp_pkg_nonce');

        $mobile     = to_local_format(sanitize_text_field(wp_unslash((string) ($_POST['mobile'] ?? ''))));
        $full_name  = sanitize_text_field(wp_unslash((string) ($_POST['full_name'] ?? '')));
        $service_id = sanitize_text_field(wp_unslash((string) ($_POST['service_id'] ?? '')));
        $total      = (int) ($_POST['offer_total'] ?? 0);
        $note       = sanitize_text_field(wp_unslash((string) ($_POST['note'] ?? '')));

        if (!is_valid_mobile($mobile)) {
            $this->back('mobile_invalid');
        }
        $service = $this->find_service($service_id);
        $offer   = Package_Rules::find_offer(self::offers(), $total);
        if ($service === null || $offer === null) {
            $this->back('offer_invalid');
        }
        $unit   = Package_Rules::price_to_int($service['price'] ?? '');
        $amount = Package_Rules::package_amount($unit, $offer);
        if ($amount <= 0) {
            $this->back('offer_invalid');
        }

        $user_id = zdp_find_or_create_user_by_mobile($mobile);
        if (is_wp_error($user_id)) {
            $this->back('client_not_found');
        }
        if ($full_name !== '' && (string) get_user_meta($user_id, 'zdp_full_name', true) === '') {
            update_user_meta($user_id, 'zdp_full_name', $full_name);
        }

        global $wpdb;
        $wpdb->insert(Installer::table('packages'), [
            'user_id'        => $user_id,
            'service_id'     => (string) $service['id'],
            'service_name'   => sanitize_text_field((string) ($service['name'] ?? '')),
            'sessions_total' => (int) $offer['total'],
            'sessions_free'  => (int) $offer['free'],
            'sessions_bonus' => 0,
            'sessions_used'  => 0,
            'unit_price'     => $unit,
            'amount'         => $amount,
            'status'         => self::STATUS_PENDING_RECEIPT,
            'payment_method' => 'reception',
            'admin_note'     => $note,
            'created_at'     => now_utc(),
            'updated_at'     => now_utc(),
        ], ['%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s']);
        $id = (int) $wpdb->insert_id;
        if ($id <= 0) {
            $this->back('create_failed');
        }
        // پرداخت در پذیرش انجام شده (همین فرم توسط ادمین ثبت می‌شود) → فعال.
        $this->activate($id, '', 'reception');
        $this->back('created');
    }

    public function handle_admin_save_settings(): void
    {
        $this->assert_can_manage_settings();
        check_admin_referer('zdp_pkg_save_settings', 'zdp_pkg_nonce');

        update_option('zdp_pkg_enabled', empty($_POST['zdp_pkg_enabled']) ? 0 : 1);
        update_option('zdp_pkg_expiry_days', max(0, min(3650, (int) normalize_digits((string) wp_unslash($_POST['zdp_pkg_expiry_days'] ?? '365')))));
        $scope = sanitize_key((string) wp_unslash($_POST['zdp_pkg_scope'] ?? ''));
        update_option('zdp_pkg_scope', $scope === Package_Rules::SCOPE_PRICE_CAP ? Package_Rules::SCOPE_PRICE_CAP : Package_Rules::SCOPE_SERVICE);
        update_option('zdp_pkg_transferable', empty($_POST['zdp_pkg_transferable']) ? 0 : 1);
        update_option('zdp_pkg_refund_hours', max(0, min(720, (int) normalize_digits((string) wp_unslash($_POST['zdp_pkg_refund_hours'] ?? '24')))));

        $rows   = [];
        $totals = (array) ($_POST['offer_total'] ?? []);
        $frees  = (array) ($_POST['offer_free'] ?? []);
        foreach ($totals as $i => $t) {
            $t = trim(normalize_digits((string) wp_unslash($t)));
            if ($t === '') {
                continue;
            }
            $rows[] = ['total' => (int) $t, 'free' => (int) normalize_digits((string) wp_unslash($frees[$i] ?? '0'))];
        }
        update_option('zdp_pkg_offers', Package_Rules::sanitize_offers($rows));
        audit_log('package_settings_saved', []);
        $this->back('settings_saved');
    }

    public function render_admin_tab(): void
    {
        global $wpdb;
        $t      = Installer::table('packages');
        $um     = $wpdb->usermeta;
        $filter = isset($_GET['pkg_status']) ? sanitize_key((string) $_GET['pkg_status']) : '';
        $where  = '';
        $params = [];
        if (in_array($filter, ['pending_payment', 'pending_receipt', 'active', 'rejected', 'failed', 'cancelled'], true)) {
            $where    = 'WHERE p.status = %s';
            $params[] = $filter;
        }
        $params[] = 200;
        $rows     = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT p.*, COALESCE(um_c.meta_value, um_z.meta_value) AS mobile, um_n.meta_value AS full_name
             FROM $t p
             LEFT JOIN $um um_c ON um_c.user_id = p.user_id AND um_c.meta_key = 'cellphone'
             LEFT JOIN $um um_z ON um_z.user_id = p.user_id AND um_z.meta_key = 'zdp_mobile'
             LEFT JOIN $um um_n ON um_n.user_id = p.user_id AND um_n.meta_key = 'zdp_full_name'
             $where ORDER BY (p.status = 'pending_receipt') DESC, p.id DESC LIMIT %d",
            ...$params
        ));

        $notices = [
            'approved'          => ['success', 'پرداخت تایید و بسته فعال شد.'],
            'rejected'          => ['success', 'درخواست بسته رد شد.'],
            'cancelled'         => ['success', 'بسته لغو شد.'],
            'adjusted'          => ['success', 'اعتبار بسته تنظیم شد.'],
            'transferred'       => ['success', 'بسته منتقل شد.'],
            'created'           => ['success', 'بسته‌ی پذیرش ثبت و فعال شد.'],
            'settings_saved'    => ['success', 'تنظیمات بسته‌ها ذخیره شد.'],
            'invalid_state'     => ['error', 'این عملیات در وضعیت فعلی بسته ممکن نیست.'],
            'not_found'         => ['error', 'بسته یافت نشد.'],
            'adjust_invalid'    => ['error', 'مقدار تنظیم نامعتبر است (عدد غیرصفر بین −۵۰ و ۵۰).'],
            'adjust_negative'   => ['error', 'این تنظیم مانده‌ی بسته را منفی می‌کند.'],
            'transfer_disabled' => ['error', 'انتقال بسته در تنظیمات غیرفعال است.'],
            'transfer_same'     => ['error', 'مقصد همان مالک فعلی است.'],
            'mobile_invalid'    => ['error', 'شماره موبایل نامعتبر است.'],
            'client_not_found'  => ['error', 'مراجعی با این شماره یافت نشد.'],
            'offer_invalid'     => ['error', 'خدمت یا بسته‌ی انتخابی معتبر نیست.'],
            'create_failed'     => ['error', 'ثبت بسته ناموفق بود.'],
        ];
        $n = isset($_GET['zdp_pkg_notice']) ? sanitize_key((string) $_GET['zdp_pkg_notice']) : '';
        if (isset($notices[$n])) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($notices[$n][0]), esc_html($notices[$n][1]));
        }

        $services     = $this->booking->get_services();
        $offers       = self::offers();
        $transferable = (int) self::opt('zdp_pkg_transferable') === 1;
        ?>
        <div class="zdp-admin-packages">
            <h2>بسته‌های جلسات</h2>
            <p>
                <?php foreach (['' => 'همه', 'pending_receipt' => 'در انتظار تایید واریز', 'active' => 'فعال', 'pending_payment' => 'در انتظار پرداخت', 'rejected' => 'رد شده', 'cancelled' => 'لغو شده', 'failed' => 'ناموفق'] as $k => $lbl) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=zdp-admin&tab=packages' . ($k !== '' ? '&pkg_status=' . $k : ''))); ?>" class="button <?php echo $filter === $k ? 'button-primary' : ''; ?>"><?php echo esc_html($lbl); ?></a>
                <?php endforeach; ?>
            </p>
            <table class="widefat striped">
                <thead><tr><th>#</th><th>مراجع</th><th>خدمت / بسته</th><th>مبلغ</th><th>روش</th><th>وضعیت</th><th>جلسات</th><th>رسید</th><th>تاریخ</th><th>عملیات</th></tr></thead>
                <tbody>
                <?php if (empty($rows)) : ?>
                    <tr><td colspan="10">بسته‌ای ثبت نشده است.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $p) :
                    $remaining = self::remaining_of($p);
                    $expired   = $p->status === self::STATUS_ACTIVE && Package_Rules::is_expired($p->expires_at ?? null, now_utc());
                    $id        = (int) $p->id;
                    ?>
                    <tr>
                        <td><?php echo $id; ?></td>
                        <td><?php echo esc_html((string) ($p->full_name ?: '—')); ?><br><span dir="ltr"><?php echo esc_html((string) ($p->mobile ? to_local_format((string) $p->mobile) : '')); ?></span></td>
                        <td><?php echo esc_html((string) $p->service_name); ?><br><small><?php echo esc_html(Package_Rules::offer_label(['total' => (int) $p->sessions_total, 'free' => (int) $p->sessions_free])); ?></small></td>
                        <td><?php echo esc_html(Booking::format_price($p->amount)); ?></td>
                        <td><?php echo esc_html(['manual' => 'کارت‌به‌کارت', 'zarinpal' => 'درگاه', 'reception' => 'پذیرش'][$p->payment_method] ?? (string) $p->payment_method); ?></td>
                        <td><?php echo esc_html(Package_Rules::status_label((string) $p->status, $remaining, $expired)); ?><?php if (!empty($p->ref_id)) : ?><br><small dir="ltr"><?php echo esc_html((string) $p->ref_id); ?></small><?php endif; ?></td>
                        <td>مانده <?php echo (int) $remaining; ?> / کل <?php echo (int) $p->sessions_total + (int) $p->sessions_bonus; ?><br><small>استفاده <?php echo (int) $p->sessions_used; ?><?php if ((int) $p->sessions_bonus !== 0) : ?> — تنظیم دستی <?php echo (int) $p->sessions_bonus; ?><?php endif; ?></small><?php if (!empty($p->expires_at)) : ?><br><small>انقضا: <?php echo esc_html(Jalali::gregorian_to_jalali_string(get_date_from_gmt((string) $p->expires_at, 'Y-m-d'))); ?></small><?php endif; ?></td>
                        <td><?php if (!empty($p->receipt_path)) : ?><a href="<?php echo esc_url(self::receipt_url($p)); ?>" target="_blank" rel="noopener noreferrer">مشاهده</a><?php else : ?>—<?php endif; ?></td>
                        <td><?php echo esc_html(Jalali::gregorian_to_jalali_string(get_date_from_gmt((string) $p->created_at, 'Y-m-d'))); ?></td>
                        <td>
                            <?php if (in_array($p->status, [self::STATUS_PENDING_RECEIPT, self::STATUS_PENDING_PAYMENT], true)) : ?>
                                <?php $this->admin_button($id, 'approve', 'تایید پرداخت و فعال‌سازی', 'button-primary', 'پرداخت این بسته را تایید و جلسات را فعال می‌کنید؟'); ?>
                                <?php $this->admin_button($id, 'reject', 'رد', '', 'این درخواست رد شود؟'); ?>
                            <?php elseif ($p->status === self::STATUS_ACTIVE) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:6px">
                                    <input type="hidden" name="action" value="zdp_pkg_adjust">
                                    <input type="hidden" name="package_id" value="<?php echo $id; ?>">
                                    <?php wp_nonce_field('zdp_pkg_adjust_' . $id, 'zdp_pkg_nonce'); ?>
                                    <input type="number" name="delta" min="-50" max="50" step="1" style="width:70px" placeholder="±">
                                    <input type="text" name="note" placeholder="توضیح" style="width:110px">
                                    <button type="submit" class="button">تنظیم اعتبار</button>
                                </form>
                                <?php if ($transferable) : ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:6px">
                                        <input type="hidden" name="action" value="zdp_pkg_transfer">
                                        <input type="hidden" name="package_id" value="<?php echo $id; ?>">
                                        <?php wp_nonce_field('zdp_pkg_transfer_' . $id, 'zdp_pkg_nonce'); ?>
                                        <input type="text" name="mobile" placeholder="موبایل مقصد" dir="ltr" style="width:120px">
                                        <button type="submit" class="button" onclick="return confirm('بسته به این مراجع منتقل شود؟');">انتقال</button>
                                    </form>
                                <?php endif; ?>
                                <?php $this->admin_button($id, 'cancel', 'لغو بسته', 'button-link-delete', 'بسته لغو شود؟ جلسات باقی‌مانده دیگر قابل استفاده نیست.'); ?>
                            <?php else : ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2 style="margin-top:28px">ثبت بسته‌ی فروخته‌شده در پذیرش</h2>
            <p class="description">برای بسته‌ای که حضوری/تلفنی پرداخت شده است. بسته بلافاصله فعال می‌شود و مراجع با همین شماره در پنل، جلسات را می‌بیند.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="zdp_pkg_create_manual">
                <?php wp_nonce_field('zdp_pkg_create_manual', 'zdp_pkg_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr><th><label for="zdp-pkg-m-mobile">موبایل مراجع</label></th><td><input type="text" id="zdp-pkg-m-mobile" name="mobile" dir="ltr" class="regular-text" required></td></tr>
                    <tr><th><label for="zdp-pkg-m-name">نام (اختیاری)</label></th><td><input type="text" id="zdp-pkg-m-name" name="full_name" class="regular-text"></td></tr>
                    <tr><th><label for="zdp-pkg-m-svc">خدمت</label></th><td><select id="zdp-pkg-m-svc" name="service_id">
                        <?php foreach ($services as $s) : if (!is_array($s) || empty($s['id'])) { continue; } ?>
                            <option value="<?php echo esc_attr((string) $s['id']); ?>"><?php echo esc_html((string) $s['name'] . ' — ' . Booking::format_price($s['price'] ?? '') . ' تومان'); ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                    <tr><th><label for="zdp-pkg-m-offer">بسته</label></th><td><select id="zdp-pkg-m-offer" name="offer_total">
                        <?php foreach ($offers as $o) : ?>
                            <option value="<?php echo (int) $o['total']; ?>"><?php echo esc_html(Package_Rules::offer_label($o)); ?></option>
                        <?php endforeach; ?>
                    </select></td></tr>
                    <tr><th><label for="zdp-pkg-m-note">یادداشت</label></th><td><input type="text" id="zdp-pkg-m-note" name="note" class="regular-text" placeholder="مثلاً شماره رسید پذیرش"></td></tr>
                </table>
                <?php submit_button('ثبت و فعال‌سازی بسته', 'secondary'); ?>
            </form>

            <?php if (!Reception_Role::is_reception_only()) : ?>
            <h2 style="margin-top:28px">تنظیمات بسته‌ها</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="zdp_pkg_save_settings">
                <?php wp_nonce_field('zdp_pkg_save_settings', 'zdp_pkg_nonce'); ?>
                <table class="form-table" role="presentation">
                    <tr><th>خرید بسته در سایت</th><td><label><input type="checkbox" name="zdp_pkg_enabled" value="1" <?php checked((int) self::opt('zdp_pkg_enabled'), 1); ?>> فعال</label></td></tr>
                    <tr><th>بسته‌ها</th><td>
                        <p class="description">«کل جلسات» و «جلسات هدیه»؛ مبلغ = (کل − هدیه) × قیمت تک‌جلسه‌ی خدمت. ردیف خالی حذف می‌شود.</p>
                        <?php $rows_ui = array_pad($offers, max(4, count($offers)), ['total' => '', 'free' => '']); ?>
                        <?php foreach ($rows_ui as $o) : ?>
                            <p>کل جلسات <input type="number" name="offer_total[]" min="2" max="50" value="<?php echo esc_attr((string) $o['total']); ?>" style="width:70px">
                               هدیه <input type="number" name="offer_free[]" min="0" max="49" value="<?php echo esc_attr((string) $o['free']); ?>" style="width:70px"></p>
                        <?php endforeach; ?>
                    </td></tr>
                    <tr><th><label for="zdp-pkg-exp">مدت اعتبار (روز)</label></th><td><input type="number" id="zdp-pkg-exp" name="zdp_pkg_expiry_days" min="0" max="3650" value="<?php echo (int) self::opt('zdp_pkg_expiry_days'); ?>" style="width:90px"> <span class="description">پیش‌فرض ۳۶۵ (یک سال از تایید پرداخت)؛ ۰ = بدون انقضا. روی بسته‌های بعد از ذخیره اعمال می‌شود.</span></td></tr>
                    <tr><th>محدوده‌ی استفاده</th><td>
                        <label><input type="radio" name="zdp_pkg_scope" value="service" <?php checked(self::scope(), Package_Rules::SCOPE_SERVICE); ?>> فقط همان خدمت و همان حالت (پیش‌فرض)</label><br>
                        <label><input type="radio" name="zdp_pkg_scope" value="price_cap" <?php checked(self::scope(), Package_Rules::SCOPE_PRICE_CAP); ?>> اجازه‌ی استفاده برای حالت/خدمت دیگر با قیمت برابر یا کمتر</label>
                    </td></tr>
                    <tr><th>انتقال به مراجع دیگر</th><td><label><input type="checkbox" name="zdp_pkg_transferable" value="1" <?php checked((int) self::opt('zdp_pkg_transferable'), 1); ?>> مجاز (فقط توسط ادمین از همین صفحه)</label> <span class="description">پیش‌فرض: غیرمجاز</span></td></tr>
                    <tr><th><label for="zdp-pkg-ref">بازگشت جلسه هنگام لغو</label></th><td>اگر نوبت دست‌کم <input type="number" id="zdp-pkg-ref" name="zdp_pkg_refund_hours" min="0" max="720" value="<?php echo (int) self::opt('zdp_pkg_refund_hours'); ?>" style="width:70px"> ساعت قبل از جلسه لغو شود، جلسه به بسته برمی‌گردد (پیش‌فرض ۲۴). لغو دیرتر: برنمی‌گردد مگر با تنظیم دستی.</td></tr>
                </table>
                <?php submit_button('ذخیره‌ی تنظیمات بسته‌ها'); ?>
            </form>
            <?php endif; ?>
        </div>
        <?php
    }

    private function admin_button(int $id, string $action, string $label, string $class, string $confirm): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin:0 0 4px 4px">
            <input type="hidden" name="action" value="zdp_pkg_<?php echo esc_attr($action); ?>">
            <input type="hidden" name="package_id" value="<?php echo (int) $id; ?>">
            <?php wp_nonce_field('zdp_pkg_' . $action . '_' . $id, 'zdp_pkg_nonce'); ?>
            <button type="submit" class="button <?php echo esc_attr($class); ?>" onclick="return confirm('<?php echo esc_js($confirm); ?>');"><?php echo esc_html($label); ?></button>
        </form>
        <?php
    }
}
