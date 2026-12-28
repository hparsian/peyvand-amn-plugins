<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۲۴.۰ — کلاینت Bot API تلگرام از طریق رله (Cloudflare Worker).
 * میزبان سایت در ایران به api.telegram.org دسترسی ندارد، پس همه‌ی تماس‌ها به رله می‌روند:
 *  - متد:   {relay}/tg/bot<TOKEN>/<method>        (رله به https://api.telegram.org/bot<TOKEN>/<method>)
 *  - فایل:  {relay}/tg/file/bot<TOKEN>/<file_path>
 *  - ورودی: Webhook تلگرام = {relay}/in/<secret> → رله به /wp-json/pamsg/v1/telegram/<secret>
 * همان رابط Pam_Bale_Api (send، send_photo، answer_callback، download، call، …) تا Pam_Bot
 * همان جریان را بدون کپی اجرا کند. توکن (option pam_telegram_token یا ثابت PAM_TELEGRAM_TOKEN)
 * هرگز در لاگ، پیام خطا یا HTML نوشته نمی‌شود. رله یا توکن خالی = خاموش.
 */
class Pam_Telegram_Api extends Pam_Bale_Api
{
    public const CHANNEL = 'telegram';

    public function channel(): string
    {
        return self::CHANNEL;
    }

    public function label(): string
    {
        return 'تلگرام';
    }

    public static function token(): string
    {
        if (defined('PAM_TELEGRAM_TOKEN') && is_string(PAM_TELEGRAM_TOKEN) && PAM_TELEGRAM_TOKEN !== '') {
            return PAM_TELEGRAM_TOKEN;
        }

        return (string) get_option('pam_telegram_token', '');
    }

    /** آدرس پایه‌ی رله (فقط https، بدون «/» پایانی)؛ '' = تنظیم نشده یا نامعتبر. */
    public static function relay(): string
    {
        return self::normalize_relay((string) get_option('pam_telegram_relay_url', ''));
    }

    public static function normalize_relay(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '' || !preg_match('#^https://[A-Za-z0-9.-]+(?::\d{2,5})?(?:/[A-Za-z0-9._~/-]*)?$#', $url)) {
            return '';
        }

        return $url;
    }

    /** روشن فقط وقتی تیک فعال، توکن و رله هر سه هستند. */
    public static function enabled(): bool
    {
        return self::token() !== '' && self::relay() !== '' && (bool) get_option('pam_telegram_enabled');
    }

    protected function own_token(): string
    {
        return self::token();
    }

    protected function method_url(string $method): string
    {
        $relay = self::relay();
        $token = self::token();
        if ($relay === '' || $token === '' || !preg_match('/^[A-Za-z]{2,40}$/', $method)) {
            return '';
        }

        return $relay . '/tg/bot' . $token . '/' . $method;
    }

    public function file_url(string $file_path): string
    {
        $relay = self::relay();
        $token = self::token();
        $path  = ltrim($file_path, '/');
        if ($relay === '' || $token === '' || $path === '' || str_contains($path, '..')) {
            return '';
        }

        return $relay . '/tg/file/bot' . $token . '/' . $path;
    }

    /** Webhook ورودی تلگرام روی رله: {relay}/in/<secret>. */
    public static function webhook_relay_url(string $secret): string
    {
        $relay = self::relay();

        return $relay === '' ? '' : $relay . '/in/' . $secret;
    }
}
