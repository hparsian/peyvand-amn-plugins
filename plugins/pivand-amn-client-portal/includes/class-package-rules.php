<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * قواعد خالص (بدون وردپرس/دیتابیس) بسته‌های جلسات — جدا نگه داشته شده تا
 * بدون محیط وردپرس قابل‌آزمون باشد (tests/packages-tests.php).
 *
 * تعریف بسته: «total» جلسه دریافت می‌شود که «free» تای آن هدیه است؛ یعنی
 * مراجع هزینه‌ی (total − free) جلسه را با همان قیمت تک‌جلسه‌ی خدمت می‌پردازد.
 * پیش‌فرض طبق تصمیم کارفرما (۱۴۰۵/۱۰/۰۶): ۵ جلسه = ۴ پرداخت + ۱ هدیه،
 * ۱۰ جلسه = ۸ پرداخت + ۲ هدیه.
 */
final class Package_Rules
{
    /** محدوده‌ی استفاده: فقط همان خدمت (همان نوع جلسه + همان حالت حضوری/آنلاین/تلفنی). */
    public const SCOPE_SERVICE = 'service';

    /** محدوده‌ی استفاده: هر خدمتی که قیمت تک‌جلسه‌اش برابر یا کمتر از قیمت واحد بسته است. */
    public const SCOPE_PRICE_CAP = 'price_cap';

    /** @return array<int, array{total:int, free:int}> */
    public static function default_offers(): array
    {
        return [
            ['total' => 5, 'free' => 1],
            ['total' => 10, 'free' => 2],
        ];
    }

    /**
     * پاک‌سازی فهرست پیشنهادها (از تنظیمات پیشخوان). ردیف نامعتبر حذف
     * می‌شود؛ اگر هیچ ردیف معتبری نماند، فهرست خالی برمی‌گردد (یعنی خرید
     * بسته عملاً غیرفعال است) — عمداً به پیش‌فرض برنمی‌گردد تا ادمین بتواند
     * آگاهانه همه را حذف کند.
     *
     * @param mixed $raw
     * @return array<int, array{total:int, free:int}>
     */
    public static function sanitize_offers($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out  = [];
        $seen = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $total = (int) ($row['total'] ?? 0);
            $free  = (int) ($row['free'] ?? 0);
            if ($total < 2 || $total > 50 || $free < 0 || $free >= $total) {
                continue;
            }
            if (isset($seen[$total])) {
                continue;
            }
            $seen[$total] = true;
            $out[]        = ['total' => $total, 'free' => $free];
            if (count($out) >= 6) {
                break;
            }
        }

        usort($out, static fn ($a, $b) => $a['total'] <=> $b['total']);

        return $out;
    }

    /** @param array{total:int, free:int} $offer */
    public static function paid_sessions(array $offer): int
    {
        return max(0, (int) $offer['total'] - (int) $offer['free']);
    }

    /**
     * مبلغ بسته به تومان = تعداد جلسات پرداختی × قیمت تک‌جلسه‌ی همان خدمت.
     * قیمت از همان منبعی می‌آید که رزرو تک‌جلسه می‌خواند (zdp_services_list).
     *
     * @param array{total:int, free:int} $offer
     */
    public static function package_amount(int $unit_price, array $offer): int
    {
        if ($unit_price <= 0) {
            return 0;
        }

        return $unit_price * self::paid_sessions($offer);
    }

    /** فقط ارقام قیمت (ارقام فارسی/عربی و جداکننده تحمل می‌شود). */
    public static function price_to_int($price): int
    {
        $s = (string) $price;
        $s = strtr($s, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $digits = preg_replace('/\D+/', '', $s);

        return $digits === '' ? 0 : (int) $digits;
    }

    /** @param array<int, array{total:int, free:int}> $offers */
    public static function find_offer(array $offers, int $total): ?array
    {
        foreach ($offers as $o) {
            if ((int) $o['total'] === $total) {
                return $o;
            }
        }

        return null;
    }

    /**
     * آیا اعتبار یک بسته برای این خدمت قابل‌استفاده است؟
     *
     * @param array<string, mixed> $service ردیف خدمت از zdp_services_list
     */
    public static function service_matches(string $pkg_service_id, int $pkg_unit_price, array $service, string $scope): bool
    {
        $sid = (string) ($service['id'] ?? '');
        if ($sid === '') {
            return false;
        }
        if ($sid === $pkg_service_id) {
            return true;
        }
        if ($scope !== self::SCOPE_PRICE_CAP) {
            return false;
        }
        $price = self::price_to_int($service['price'] ?? '');

        return $price > 0 && $pkg_unit_price > 0 && $price <= $pkg_unit_price;
    }

    public static function remaining(int $total, int $bonus, int $used): int
    {
        return max(0, $total + $bonus - $used);
    }

    /**
     * انقضا: $expires_at به UTC ('Y-m-d H:i:s') یا خالی/null یعنی بدون انقضا.
     */
    public static function is_expired(?string $expires_at, string $now_utc): bool
    {
        if ($expires_at === null || $expires_at === '' || str_starts_with($expires_at, '0000') || str_starts_with($expires_at, '1970')) {
            return false;
        }

        return $expires_at <= $now_utc;
    }

    /** محاسبه‌ی تاریخ انقضا (UTC) از زمان فعال‌سازی؛ ۰ روز یعنی بدون انقضا (null). */
    public static function expiry_from(string $activated_utc, int $days): ?string
    {
        if ($days <= 0) {
            return null;
        }
        $ts = strtotime($activated_utc . ' UTC');
        if ($ts === false) {
            return null;
        }

        return gmdate('Y-m-d H:i:s', $ts + $days * 86400);
    }

    /**
     * قانون بازگشت اعتبار هنگام لغو: اگر از «الان» تا شروع جلسه دست‌کم
     * $hours ساعت مانده باشد، اعتبار برمی‌گردد. هر دو زمان به وقت محلی سایت.
     */
    public static function refund_allowed(string $session_local, string $now_local, int $hours): bool
    {
        $s = strtotime($session_local . ' UTC');
        $n = strtotime($now_local . ' UTC');
        if ($s === false || $n === false) {
            return false;
        }

        return ($s - $n) >= max(0, $hours) * 3600;
    }

    /** برچسب فارسی وضعیت. */
    public static function status_label(string $status, int $remaining = 1, bool $expired = false): string
    {
        if ($status === 'active') {
            if ($expired) {
                return 'منقضی شده';
            }
            return $remaining > 0 ? 'فعال' : 'تمام شده';
        }

        return [
            'pending_payment' => 'در انتظار پرداخت',
            'pending_receipt' => 'در انتظار تایید واریز',
            'rejected'        => 'رد شده',
            'failed'          => 'ناموفق',
            'cancelled'       => 'لغو شده',
        ][$status] ?? $status;
    }

    /** نام قابل‌نمایش بسته، مثلاً «بسته‌ی ۵ جلسه‌ای (۴ جلسه پرداخت + ۱ جلسه هدیه)». */
    public static function offer_label(array $offer): string
    {
        $total = (int) $offer['total'];
        $free  = (int) $offer['free'];
        $paid  = self::paid_sessions($offer);
        $label = sprintf('بسته‌ی %s جلسه‌ای', self::fa_num($total));
        if ($free > 0) {
            $label .= sprintf(' (%s جلسه پرداخت + %s جلسه هدیه)', self::fa_num($paid), self::fa_num($free));
        }

        return $label;
    }

    public static function fa_num($n): string
    {
        return strtr((string) $n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }
}
