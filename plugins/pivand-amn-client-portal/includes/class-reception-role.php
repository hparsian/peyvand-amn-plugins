<?php

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۱۷.۰ — نقش «پذیرش» (zdp_reception).
 *
 * پذیرش فقط به صفحه‌های نوبت‌ها، رسیدها، بسته‌های جلسات و (از ۱.۲۲.۱) پیام‌های
 * مراجعان (خواندن و پاسخ) نیاز دارد؛ نه به تنظیمات، خدمات/قیمت‌ها، نظرسنجی،
 * فرم‌های ارزیابی، لیدها، لاگ امنیتی، پاک‌سازی جداول قدیمی یا هیچ قابلیت
 * نویسندگی وردپرس. پس نقش فقط دو قابلیت دارد: read و zdp_manage_bookings.
 *
 * هر کسی که zdp_manage_clients یا manage_options دارد (مدیر/درمانگر)، از
 * طریق فیلتر user_has_cap خودکار zdp_manage_bookings را هم دارد؛ پس منوی
 * پیشخوان برای هیچ نقش موجودی پنهان نمی‌شود.
 */
final class Reception_Role
{
    public const ROLE    = 'zdp_reception';
    public const CAP     = 'zdp_manage_bookings';
    public const VERSION = '1';

    /**
     * تب‌هایی از «پیوند امن — زوج‌درمانی» که پذیرش می‌بیند.
     * ۱.۲۲.۱: «messages» اضافه شد چون هشدار پیام تازه در بله به همین تب لینک می‌دهد.
     */
    public const TABS = ['bookings', 'messages', 'packages'];

    public static function boot(): void
    {
        add_filter('user_has_cap', [self::class, 'grant_to_managers'], 10, 1);
        add_action('init', [self::class, 'maybe_install'], 5);
    }

    public static function maybe_install(): void
    {
        if (get_option('zdp_roles_version') === self::VERSION) {
            return;
        }
        self::install();
        update_option('zdp_roles_version', self::VERSION, false);
    }

    /** Idempotent: نقش را با همین دو قابلیت می‌سازد یا اصلاح می‌کند. */
    public static function install(): void
    {
        $role = get_role(self::ROLE);
        if (!$role) {
            add_role(self::ROLE, 'پذیرش', ['read' => true, self::CAP => true]);
        } else {
            $role->add_cap('read');
            $role->add_cap(self::CAP);
        }
        $admin = get_role('administrator');
        if ($admin && !$admin->has_cap(self::CAP)) {
            $admin->add_cap(self::CAP);
        }
    }

    /**
     * @param array<string, bool> $allcaps
     * @return array<string, bool>
     */
    public static function grant_to_managers($allcaps): array
    {
        $allcaps = (array) $allcaps;
        if (!empty($allcaps[Security::CAPABILITY]) || !empty($allcaps['manage_options'])) {
            $allcaps[self::CAP] = true;
        }

        return $allcaps;
    }

    public static function can(): bool
    {
        return current_user_can(self::CAP) || current_user_can(Security::CAPABILITY) || current_user_can('manage_options');
    }

    /** پذیرش بدون دسترسی مدیریتی کامل. */
    public static function is_reception_only(): bool
    {
        return current_user_can(self::CAP) && !current_user_can(Security::CAPABILITY) && !current_user_can('manage_options');
    }

    /** حساب کارکنان (مدیر، نویسنده یا پذیرش) — هرگز به‌عنوان مراجع وصل نمی‌شود. */
    public static function is_staff_user($user): bool
    {
        return $user instanceof \WP_User
            && ($user->has_cap('edit_posts') || $user->has_cap('manage_options') || $user->has_cap(self::CAP) || $user->has_cap(Security::CAPABILITY));
    }

    /** تب درخواستی، یا «bookings» اگر پذیرشِ بدون دسترسی مدیریتی اجازه‌ی آن را ندارد. */
    public static function allowed_tab(string $tab): string
    {
        $tab = $tab !== '' ? $tab : 'bookings';
        if (self::is_reception_only() && !in_array($tab, self::TABS, true)) {
            return 'bookings';
        }

        return $tab;
    }

    public static function require_can(): void
    {
        if (!self::can()) {
            wp_die(esc_html('شما مجاز به دسترسی به این بخش نیستید.'), 403);
        }
    }
}
