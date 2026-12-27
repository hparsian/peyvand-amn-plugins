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
        $token = self::token();
        if ($token === '') {
            return null;
        }
        $response = wp_remote_post(self::BASE . $token . '/' . $method, [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($params),
        ]);
        if (is_wp_error($response)) {
            error_log('PAM Bale ' . $method . ' transport error: ' . $response->get_error_code());

            return null;
        }
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['ok'])) {
            $desc = is_array($body) ? (string) ($body['description'] ?? '') : '';
            error_log('PAM Bale ' . $method . ' failed: ' . substr($desc, 0, 200));

            return null;
        }
        $result = $body['result'] ?? [];

        return is_array($result) ? $result : ['value' => $result];
    }

    public function send(string $chat_id, string $text, ?array $markup = null): void
    {
        $params = ['chat_id' => $chat_id, 'text' => $text];
        if ($markup !== null) {
            $params['reply_markup'] = $markup;
        }
        $this->call('sendMessage', $params);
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
        $response = wp_remote_get(self::FILE_BASE . self::token() . '/' . ltrim((string) $file['file_path'], '/'), [
            'timeout'             => 20,
            'limit_response_size' => 5 * 1024 * 1024 + 1,
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return '';
        }

        return (string) wp_remote_retrieve_body($response);
    }
}
