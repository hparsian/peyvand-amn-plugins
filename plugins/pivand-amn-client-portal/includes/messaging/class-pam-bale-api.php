<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * کلاینت حداقلی Bot API بله (tapi.bale.ai، سازگار با الگوی Telegram Bot API).
 * توکن از ثابت PAM_BALE_TOKEN در wp-config.php یا تنظیمات افزونه خوانده می‌شود
 * و هرگز در لاگ یا پیام خطا نوشته نمی‌شود.
 */
class Pam_Bale_Api
{
    private const BASE = 'https://tapi.bale.ai/bot';
    private const FILE_BASE = 'https://tapi.bale.ai/file/bot';

    /** ۱.۲۴.۰ — کلید کانال این API (برای Pam_Store/Pam_Bot)؛ زیرکلاس تلگرام 'telegram' برمی‌گرداند. */
    public function channel(): string
    {
        return 'bale';
    }

    /** ۱.۲۴.۰ — برچسب فارسی کانال برای پیام‌ها و ستون‌های منبع. */
    public function label(): string
    {
        return 'بله';
    }

    /** ۱.۲۴.۰ — ربات این کانال روشن و توکن دارد (همان شرط قبلی notify_user/Pam_Staff). */
    public static function enabled(): bool
    {
        return self::token() !== '' && (bool) get_option('pam_bale_enabled');
    }

    /** ۱.۲۴.۰ — آدرس کامل متد؛ زیرکلاس تلگرام از رله می‌سازد. '' = غیرقابل‌استفاده. */
    protected function method_url(string $method): string
    {
        return self::BASE . self::token() . '/' . $method;
    }

    /** ۱.۲۴.۰ — آدرس دانلود فایل با file_path. */
    public function file_url(string $file_path): string
    {
        return self::FILE_BASE . self::token() . '/' . ltrim($file_path, '/');
    }

    /** ۱.۲۴.۰ — توکنِ همین کانال (برای redact نمونه‌ای). */
    protected function own_token(): string
    {
        return self::token();
    }

    /** ۱.۲۴.۰ — پاک‌کردن توکنِ همین کانال (و هر الگوی شبیه توکن) از متن. */
    public function redact_own(string $text): string
    {
        $token = $this->own_token();
        if ($token !== '') {
            $text = str_replace($token, '••••', $text);
        }

        return self::redact($text);
    }

    public static function token(): string
    {
        if (defined('PAM_BALE_TOKEN') && is_string(PAM_BALE_TOKEN) && PAM_BALE_TOKEN !== '') {
            return PAM_BALE_TOKEN;
        }

        return (string) get_option('pam_bale_token', '');
    }

    /** @return array<string, mixed>|null نتیجه (result) یا null در خطا */
    public function call(string $method, array $params = []): ?array
    {
        $r = $this->call_detailed($method, $params);

        return $r['ok'] ? $r['result'] : null;
    }

    /**
     * مثل call() ولی با پیام خطای قابل نمایش (بدون توکن) برای پیشخوان.
     *
     * @return array{ok:bool, result:?array, error:string}
     */
    public function call_detailed(string $method, array $params = []): array
    {
        $url = $this->own_token() !== '' ? $this->method_url($method) : '';
        if ($url === '') {
            return ['ok' => false, 'result' => null, 'error' => 'توکن یا آدرس ربات تنظیم نشده است.'];
        }

        return $this->finish($method, wp_remote_post($url, [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            // بدون پارامتر: «{}» نه «[]» — بله برای getMyName/getMyDescription/... به «[]» خطای malformed می‌دهد.
            'body'    => $params === [] ? '{}' : wp_json_encode($params),
        ]));
    }

    /**
     * ارسال multipart/form-data (آپلود فایل، مثل setMyProfilePhoto یا sendPhoto).
     *
     * @param array<string, string> $fields
     * @param array<string, array{0:string,1:string,2:string}> $files نام فیلد => [نام فایل، بایت‌ها، MIME]
     * @return array{ok:bool, result:?array, error:string}
     */
    public function call_multipart(string $method, array $fields, array $files): array
    {
        $url = $this->own_token() !== '' ? $this->method_url($method) : '';
        if ($url === '') {
            return ['ok' => false, 'result' => null, 'error' => 'توکن یا آدرس ربات تنظیم نشده است.'];
        }
        $boundary = 'pam' . bin2hex(random_bytes(12));

        return $this->finish($method, wp_remote_post($url, [
            'timeout' => 30,
            'headers' => ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
            'body'    => self::multipart_body($boundary, $fields, $files),
        ]));
    }

    /** @param array<string, string> $fields @param array<string, array{0:string,1:string,2:string}> $files */
    public static function multipart_body(string $boundary, array $fields, array $files): string
    {
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $name . "\"\r\n\r\n"
                . $value . "\r\n";
        }
        foreach ($files as $name => [$filename, $bytes, $mime]) {
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $filename . "\"\r\n"
                . 'Content-Type: ' . $mime . "\r\n\r\n"
                . $bytes . "\r\n";
        }

        return $body . '--' . $boundary . "--\r\n";
    }

    /** هر رشته‌ای که ممکن است توکن را داشته باشد (پیام خطا) پیش از نمایش/لاگ پاک می‌شود. */
    public static function redact(string $text): string
    {
        $token = self::token();
        if ($token !== '') {
            $text = str_replace($token, '••••', $text);
        }

        return (string) preg_replace('/\d{5,15}:[A-Za-z0-9_-]{20,80}/', '••••', $text);
    }

    /** @param mixed $response @return array{ok:bool, result:?array, error:string} */
    private function finish(string $method, $response): array
    {
        if (is_wp_error($response)) {
            error_log('PAM ' . $this->channel() . ' ' . $method . ' transport error: ' . $this->redact_own((string) $response->get_error_code()));

            return ['ok' => false, 'result' => null, 'error' => 'خطای ارتباط با سرور ' . $this->label() . ' (' . $this->redact_own((string) $response->get_error_code()) . ')'];
        }
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['ok'])) {
            $desc = is_array($body) ? $this->redact_own(substr((string) ($body['description'] ?? ''), 0, 200)) : 'پاسخ نامعتبر';
            $code = is_array($body) ? (int) ($body['error_code'] ?? 0) : (int) wp_remote_retrieve_response_code($response);
            error_log('PAM ' . $this->channel() . ' ' . $method . ' failed: ' . $desc);

            return ['ok' => false, 'result' => null, 'error' => trim(($code > 0 ? $code . ' ' : '') . $desc)];
        }
        $result = $body['result'] ?? [];

        return ['ok' => true, 'result' => is_array($result) ? $result : ['value' => $result], 'error' => ''];
    }

    public function send(string $chat_id, string $text, ?array $markup = null): void
    {
        $params = ['chat_id' => $chat_id, 'text' => $text];
        if ($markup !== null) {
            $params['reply_markup'] = $markup;
        }
        $this->call('sendMessage', $params);
    }

    /**
     * ۱.۲۲.۰ — ارسال عکس (مثلاً رسید برای گفتگوی پذیرش) از بایت‌ها با multipart.
     * بایت‌ها از ذخیره‌ی خصوصی خوانده می‌شوند؛ هیچ آدرس عمومی ساخته نمی‌شود.
     */
    public function send_photo(string $chat_id, string $bytes, string $caption = '', ?array $markup = null, string $mime = 'image/jpeg'): bool
    {
        $fields = ['chat_id' => $chat_id];
        if ($caption !== '') {
            $fields['caption'] = mb_substr($caption, 0, 1000);
        }
        if ($markup !== null) {
            $fields['reply_markup'] = (string) wp_json_encode($markup);
        }
        $name = $mime === 'image/png' ? 'receipt.png' : 'receipt.jpg';

        return $this->call_multipart('sendPhoto', $fields, ['photo' => [$name, $bytes, $mime]])['ok'];
    }

    public function answer_callback(string $callback_id, string $text = ''): void
    {
        $params = ['callback_query_id' => $callback_id];
        if ($text !== '') {
            $params['text'] = $text;
        }
        $this->call('answerCallbackQuery', $params);
    }

    /** دانلود فایل با file_id؛ حداکثر ۵ مگابایت. */
    public function download(string $file_id): string
    {
        $file = $this->call('getFile', ['file_id' => $file_id]);
        if (!$file || empty($file['file_path'])) {
            return '';
        }
        if (isset($file['file_size']) && (int) $file['file_size'] > 5 * 1024 * 1024) {
            return '';
        }
        $url = $this->file_url((string) $file['file_path']);
        if ($url === '') {
            return '';
        }
        $response = wp_remote_get($url, [
            'timeout'             => 20,
            'limit_response_size' => 5 * 1024 * 1024 + 1,
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return '';
        }

        return (string) wp_remote_retrieve_body($response);
    }
}
