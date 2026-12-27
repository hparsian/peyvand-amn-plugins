<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * اتصال کیف پول بله به پنل مراجعان و چک‌اوت (۱.۱۸.۰). فقط وقتی کیف پول
 * فعال است چیزی اضافه می‌کند؛ مسیر کارت‌به‌کارت و رسید دست نمی‌خورد.
 */
final class Pam_Wallet_Web
{
    public static function boot(): void
    {
        add_filter('zdp_manual_payment_response', [self::class, 'filter_booking_response'], 10, 3);
        add_action('zdp_pending_manual_payment_extra', [self::class, 'render_booking_button'], 10, 2);
        add_action('zdp_package_pending_payment_extra', [self::class, 'render_package_button'], 10, 2);
        add_action('pam_wallet_admin_notice', [self::class, 'mail_admin']);
    }

    private static function wallet(): Pam_Wallet
    {
        return new Pam_Wallet(new Pam_Bale_Api(), new Pam_Wallet_Store());
    }

    /** پاسخ AJAX رزرو کارت‌به‌کارت (پنل و ویجت چک‌اوت) → bale_wallet_url. */
    public static function filter_booking_response($data, int $booking_id, int $user_id)
    {
        if (!is_array($data) || !Pam_Wallet::enabled()) {
            return $data;
        }
        $url = self::wallet()->link_for(Pam_Wallet::KIND_BOOKING, $booking_id, $user_id);
        if ($url !== '') {
            $data['bale_wallet_url'] = $url;
        }

        return $data;
    }

    public static function render_booking_button($booking, int $user_id): void
    {
        if (!is_object($booking) || !Pam_Wallet::enabled()) {
            return;
        }
        self::button(self::wallet()->link_for(Pam_Wallet::KIND_BOOKING, (int) $booking->id, $user_id));
    }

    public static function render_package_button($package, int $user_id): void
    {
        if (!is_object($package) || !Pam_Wallet::enabled()) {
            return;
        }
        self::button(self::wallet()->link_for(Pam_Wallet::KIND_PACKAGE, (int) $package->id, $user_id));
    }

    private static function button(string $url): void
    {
        if ($url === '') {
            return;
        }
        ?>
        <div class="zdp-bale-wallet-box">
            <p><strong>یا پرداخت با کیف پول بله:</strong> با زدن دکمه، ربات پیوند امن در بله باز می‌شود و صورتحساب را می‌فرستد. بعد از پرداخت، پذیرش تأیید نهایی را انجام می‌دهد.</p>
            <a class="zdp-btn-primary zdp-bale-wallet-btn" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener noreferrer">👛 پرداخت با کیف پول بله</a>
            <?php if (Pam_Wallet::test_mode()) : ?>
                <p class="zdp-pkg-meta">حالت آزمایشی فعال است؛ پولی جابه‌جا نمی‌شود.</p>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function mail_admin(string $subject): void
    {
        $to = (string) get_option('admin_email');
        if ($to !== '' && function_exists('wp_mail')) {
            wp_mail($to, '[پیوند امن] ' . $subject, $subject . "\n\n" . admin_url('admin.php?page=zdp-admin&tab=bookings'));
        }
    }
}
