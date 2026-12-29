<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * پروفایل بازوی بله (۱.۱۹.۰): نام، توضیح کوتاه (صفحه‌ی پروفایل)، توضیح خوش‌آمد
 * (گفتگوی خالی پیش از /start)، فهرست فرمان‌ها و تصویر پروفایل؛ همه از سمت
 * سرور با توکن ذخیره‌شده (setMyName، setMyShortDescription، setMyDescription،
 * setMyCommands، setMyProfilePhoto طبق https://docs.bale.ai). توکن هرگز در
 * HTML، JS یا لاگ نوشته نمی‌شود؛ خطاها با Pam_Bale_Api::redact پاک می‌شوند.
 *
 * تصویر: پیوست انتخابی، وگرنه نشان سایت (site_icon) و بعد لوگوی قالب
 * (custom_logo). WEBP/شفاف → JPG مربعی ۶۴۰×۶۴۰ روی زمینه‌ی سفید (GD).
 */
final class Pam_Bot_Profile
{
    public const NAME_MAX  = 64;
    public const SHORT_MAX = 120;
    public const DESC_MAX  = 512;
    public const CAPTION_MAX = 1024;
    public const OPTION_RESULTS = 'pam_bale_profile_results';
    public const OPTION_PHOTO_CACHE = 'pam_bale_welcome_photo_cache';

    public const DEFAULT_NAME  = 'کلینیک زوج‌درمانی پیوند امن';
    public const DEFAULT_SHORT = 'زوج‌درمانی و مشاوره خانواده | رزرو نوبت و پرداخت | peyvandamn.ir | ۰۲۱-۴۴۶۰۰۹۸۰';
    public const DEFAULT_DESC  = "به بازوی رسمی کلینیک پیوند امن (peyvandamn.ir) خوش آمدید.\n"
        . "اینجا می‌توانید:\n"
        . "• رزرو نوبت حضوری یا آنلاین\n"
        . "• نوبت‌هایتان را ببینید و پیگیری کنید\n"
        . "• بسته‌ی جلسات بخرید\n"
        . "• با کیف پول بله یا کارت‌به‌کارت پرداخت کنید\n"
        . "• با پذیرش در ارتباط باشید\n\n"
        . "🔒 اطلاعات شما محرمانه می‌ماند و فقط در اختیار کلینیک است.\n"
        . 'برای شروع «شروع» را بزنید.';
    public const DEFAULT_CAPTION = "سلام، به بازوی کلینیک پیوند امن خوش آمدید 🌿\n"
        . "کلینیک پیوند امن، زیر نظر مهناز خوینی، روان‌شناس و زوج‌درمانگر\n"
        . "زوج‌درمانی، مشاوره خانواده و مشاوره فردی — حضوری در تهران (پونک)، آنلاین و تلفنی.\n\n"
        . "از دکمه‌های زیر نوبت بگیرید، نوبت‌هایتان را ببینید یا با پذیرش در ارتباط باشید.\n"
        . '🔒 اطلاعات شما محرمانه می‌ماند و فقط در اختیار کلینیک است.';

    /**
     * ۱.۲۴.۱ — متن‌های پیش‌فرض تلگرام: «ربات» به‌جای «بازو» و بدون کیف پول بله.
     * همان متن‌هایی که مالک مستقیم با API روی ربات تلگرام گذاشته است.
     */
    public const TG_SHORT = 'نوبت‌دهی آنلاین کلینیک پیوند امن، زیر نظر مهناز خوینی — زوج‌درمانی، مشاوره فردی و خانواده. peyvandamn.ir';
    public const TG_DESC  = "به ربات رسمی کلینیک پیوند امن (peyvandamn.ir) خوش آمدید.\n"
        . "اینجا می‌توانید:\n"
        . "• نوبت حضوری، آنلاین یا تلفنی رزرو کنید\n"
        . "• کارت‌به‌کارت پرداخت کنید و رسید را همین‌جا بفرستید\n"
        . "• نوبت‌هایتان را پیگیری کنید و یادآوری بگیرید\n"
        . "• با پذیرش گفتگو کنید\n\n"
        . "🔒 اطلاعات شما محرمانه می‌ماند و فقط در اختیار کلینیک است.\n"
        . 'برای شروع «شروع» را بزنید.';
    public const TG_CAPTION = "سلام، به ربات کلینیک پیوند امن خوش آمدید 🌿\n"
        . "کلینیک پیوند امن، زیر نظر مهناز خوینی، روان‌شناس و زوج‌درمانگر\n"
        . "زوج‌درمانی، مشاوره خانواده و مشاوره فردی — حضوری در تهران (پونک)، آنلاین و تلفنی.\n\n"
        . "از دکمه‌های زیر نوبت بگیرید، نوبت‌هایتان را ببینید یا با پذیرش در ارتباط باشید.\n"
        . '🔒 اطلاعات شما محرمانه می‌ماند و فقط در اختیار کلینیک است.';

    /** ۱.۲۴.۱ — عکس خوش‌آمد پیش‌فرض داخل افزونه (لوگوی کلینیک روی زمینه‌ی سفید، ۶۴۰×۶۴۰). */
    public const DEFAULT_WELCOME_ASSET = 'assets/bot/welcome-logo.jpg';

    /** فرمان‌های منوی «/» تلگرام: فقط شروع و منو (بقیه همچنان کار می‌کنند ولی در فهرست نیستند). */
    public static function telegram_commands(): array
    {
        return [
            ['command' => 'start', 'description' => 'شروع و منوی اصلی'],
            ['command' => 'menu', 'description' => 'نمایش منو'],
        ];
    }

    private static function is_tg(string $channel): bool
    {
        return $channel === 'telegram';
    }

    /** @return array<int, array{command:string, description:string}> */
    public static function default_commands(): array
    {
        return [
            ['command' => 'start', 'description' => 'شروع و منوی اصلی'],
            ['command' => 'book', 'description' => 'رزرو نوبت'],
            ['command' => 'mybookings', 'description' => 'نوبت‌های من'],
            ['command' => 'packages', 'description' => 'بسته‌های جلسات'],
            ['command' => 'contact', 'description' => 'تماس با پذیرش'],
            ['command' => 'help', 'description' => 'راهنما'],
        ];
    }

    // ───────────────────────────── متن‌ها ─────────────────────────────

    /*
     * ۱.۲۴.۱ — هر متن به تفکیک کانال. بله: optionهای pam_bale_* (پیشخوان) و پیش‌فرض‌های بله.
     * تلگرام: optionهای اختیاری pam_telegram_* و پیش‌فرض‌های TG_*؛ هرگز متن بله (بازو/کیف پول) را نمی‌گیرد.
     */
    public static function name(string $channel = 'bale'): string
    {
        return self::is_tg($channel) ? self::opt('pam_telegram_profile_name', self::DEFAULT_NAME) : self::opt('pam_bale_profile_name', self::DEFAULT_NAME);
    }

    public static function short_description(string $channel = 'bale'): string
    {
        return self::is_tg($channel) ? self::opt('pam_telegram_profile_short', self::TG_SHORT) : self::opt('pam_bale_profile_short', self::DEFAULT_SHORT);
    }

    public static function description(string $channel = 'bale'): string
    {
        return self::is_tg($channel) ? self::opt('pam_telegram_profile_desc', self::TG_DESC) : self::opt('pam_bale_profile_desc', self::DEFAULT_DESC);
    }

    public static function caption(string $channel = 'bale'): string
    {
        return self::is_tg($channel) ? self::opt('pam_telegram_welcome_caption', self::TG_CAPTION) : self::opt('pam_bale_welcome_caption', self::DEFAULT_CAPTION);
    }

    /** @return array<int, array{command:string, description:string}> */
    public static function commands(string $channel = 'bale'): array
    {
        if (self::is_tg($channel)) {
            return self::telegram_commands();
        }
        $raw = get_option('pam_bale_profile_commands', '');
        if (!is_string($raw) || trim($raw) === '') {
            return self::default_commands();
        }
        $parsed = self::parse_commands($raw);

        return $parsed ?: self::default_commands();
    }

    /** «command - توضیح» در هر خط → BotCommand[]؛ خط نامعتبر کنار گذاشته می‌شود. */
    public static function parse_commands(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            if (!preg_match('/^\s*\/?([a-z0-9_]{1,32})\s*[-–—:|]\s*(.+?)\s*$/u', (string) $line, $m)) {
                continue;
            }
            $desc = mb_substr($m[2], 0, 256);
            if (mb_strlen($desc) < 1) {
                continue;
            }
            $out[$m[1]] = ['command' => $m[1], 'description' => $desc];
        }

        return array_values(array_slice($out, 0, 100));
    }

    public static function commands_text(array $commands): string
    {
        return implode("\n", array_map(static fn ($c) => $c['command'] . ' - ' . $c['description'], $commands));
    }

    private static function opt(string $key, string $default): string
    {
        $v = get_option($key, '');

        return is_string($v) && trim($v) !== '' ? $v : $default;
    }

    /**
     * پارامترهای هر متد بله؛ طول‌ها با سقف مستندات/درخواست بریده می‌شوند.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function payloads(string $channel = 'bale'): array
    {
        return [
            'setMyName'             => ['name' => mb_substr(self::name($channel), 0, self::NAME_MAX)],
            'setMyShortDescription' => ['short_description' => mb_substr(self::short_description($channel), 0, self::SHORT_MAX)],
            'setMyDescription'      => ['description' => mb_substr(self::description($channel), 0, self::DESC_MAX)],
            'setMyCommands'         => ['commands' => self::commands($channel)],
        ];
    }

    /** @return string[] پیام‌های خطای اعتبارسنجی (خالی = معتبر) */
    public static function validate(string $name, string $short, string $desc, string $commands_raw, string $caption): array
    {
        $errors = [];
        $len    = mb_strlen(trim($name));
        if ($len < 1 || $len > self::NAME_MAX) {
            $errors[] = 'نام بازو باید ۱ تا ' . self::NAME_MAX . ' نویسه باشد.';
        }
        if (mb_strlen($short) > self::SHORT_MAX) {
            $errors[] = 'توضیح کوتاه حداکثر ' . self::SHORT_MAX . ' نویسه است.';
        }
        if (mb_strlen($desc) > self::DESC_MAX) {
            $errors[] = 'متن خوش‌آمد حداکثر ' . self::DESC_MAX . ' نویسه است.';
        }
        if (mb_strlen($caption) > self::CAPTION_MAX) {
            $errors[] = 'زیرنویس پیام خوش‌آمد حداکثر ' . self::CAPTION_MAX . ' نویسه است.';
        }
        if (trim($commands_raw) !== '' && !self::parse_commands($commands_raw)) {
            $errors[] = 'فهرست فرمان‌ها معتبر نیست (هر خط: command - توضیح؛ فقط a-z، 0-9 و _).';
        }

        return $errors;
    }

    // ───────────────────────────── تصویر ─────────────────────────────

    /** پیوست تصویر پروفایل: انتخابی، وگرنه site_icon، وگرنه custom_logo. */
    public static function profile_attachment_id(): int
    {
        $id = (int) get_option('pam_bale_profile_photo_id', 0);
        if ($id > 0) {
            return $id;
        }
        $id = (int) get_option('site_icon', 0);
        if ($id > 0) {
            return $id;
        }

        return function_exists('get_theme_mod') ? (int) get_theme_mod('custom_logo', 0) : 0;
    }

    /** پیوست عکس پیام خوش‌آمد: انتخابی، وگرنه لوگوی قالب، وگرنه site_icon. */
    public static function welcome_attachment_id(): int
    {
        $id = (int) get_option('pam_bale_welcome_photo_id', 0);
        if ($id > 0) {
            return $id;
        }
        $id = function_exists('get_theme_mod') ? (int) get_theme_mod('custom_logo', 0) : 0;

        return $id > 0 ? $id : (int) get_option('site_icon', 0);
    }

    /**
     * JPG مربعی ۶۴۰×۶۴۰ (زمینه‌ی سفید، تصویر وسط) از یک پیوست.
     *
     * @return array{0:string,1:string}|null [نام فایل، بایت‌ها]
     */
    public static function square_jpeg(int $attachment_id, int $size = 640): ?array
    {
        if ($attachment_id <= 0 || !function_exists('get_attached_file')) {
            return null;
        }
        $path = (string) get_attached_file($attachment_id);
        if ($path === '' || !is_readable($path)) {
            return null;
        }
        $bytes = (string) file_get_contents($path);
        $jpeg  = self::square_jpeg_from_bytes($bytes, $size);
        if ($jpeg === null && function_exists('wp_get_image_editor') && function_exists('get_temp_dir')) {
            // GD بدون پشتیبانی WEBP: با ویرایشگر تصویر وردپرس (Imagick) اول PNG می‌سازیم.
            $editor = wp_get_image_editor($path);
            if (!is_wp_error($editor)) {
                $tmp   = trailingslashit(get_temp_dir()) . 'pam-bale-' . $attachment_id . '-' . wp_generate_password(8, false, false) . '.png';
                $saved = $editor->save($tmp, 'image/png');
                if (!is_wp_error($saved) && !empty($saved['path']) && is_readable((string) $saved['path'])) {
                    $jpeg = self::square_jpeg_from_bytes((string) file_get_contents((string) $saved['path']), $size);
                    @unlink((string) $saved['path']);
                }
            }
        }
        if ($jpeg === null) {
            return null;
        }

        return ['peyvandamn-' . $attachment_id . '.jpg', $jpeg];
    }

    /** تبدیل هر تصویر قابل‌خواندن با GD (JPG/PNG/WEBP/GIF) به JPG مربعی با حاشیه‌ی سفید. */
    public static function square_jpeg_from_bytes(string $bytes, int $size = 640): ?string
    {
        // ۱.۲۴.۲: GD بدون پشتیبانی JPEG (imagejpeg تعریف نشده) دیگر خطای مرگبار نمی‌دهد؛ null → لوگوی داخل افزونه.
        if ($bytes === '' || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg') || !function_exists('imagecreatetruecolor')) {
            return null;
        }
        try {
            return self::square_jpeg_gd($bytes, $size);
        } catch (\Throwable $e) {
            error_log('PAM square_jpeg failed: ' . get_class($e));

            return null;
        }
    }

    private static function square_jpeg_gd(string $bytes, int $size): ?string
    {
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        if ($w < 1 || $h < 1) {
            return null;
        }
        $canvas = imagecreatetruecolor($size, $size);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        $scale = min($size / $w, $size / $h);
        $nw    = max(1, (int) round($w * $scale));
        $nh    = max(1, (int) round($h * $scale));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $src, (int) (($size - $nw) / 2), (int) (($size - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($canvas, null, 90);
        $out = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($canvas);

        return $out !== '' ? $out : null;
    }

    // ───────────────────────────── همگام‌سازی ─────────────────────────────

    /**
     * همه‌ی متدها را پشت سر هم صدا می‌زند و نتیجه‌ی هر کدام را برمی‌گرداند
     * (و در option ذخیره می‌کند). فقط از پیشخوان (manage_options) صدا زده می‌شود.
     *
     * @return array<string, array{ok:bool, error:string}>
     */
    public static function sync(Pam_Bale_Api $api): array
    {
        $results = [];
        foreach (self::payloads($api->channel()) as $method => $params) {
            $r                = $api->call_detailed($method, $params);
            $results[$method] = ['ok' => (bool) $r['ok'], 'error' => $api->redact_own((string) $r['error'])];
        }
        // ۱.۲۴.۰: تلگرام setMyProfilePhoto برای ربات ندارد؛ فقط متن‌ها و فرمان‌ها همگام می‌شوند.
        if ($api->channel() !== 'bale') {
            update_option(self::OPTION_RESULTS . '_' . $api->channel(), ['time' => time(), 'kind' => 'sync', 'results' => $results], false);

            return $results;
        }
        $photo = self::square_jpeg(self::profile_attachment_id());
        if ($photo === null) {
            $results['setMyProfilePhoto'] = ['ok' => false, 'error' => 'تصویر لوگو/نشان سایت پیدا یا تبدیل نشد (پیوست را در تنظیمات انتخاب کنید).'];
        } else {
            $r = $api->call_multipart(
                'setMyProfilePhoto',
                ['photo' => (string) wp_json_encode(['type' => 'static', 'photo' => 'attach://avatar'])],
                ['avatar' => [$photo[0], $photo[1], 'image/jpeg']]
            );
            $results['setMyProfilePhoto'] = ['ok' => (bool) $r['ok'], 'error' => $api->redact_own((string) $r['error'])];
        }
        update_option(self::OPTION_RESULTS, ['time' => time(), 'kind' => 'sync', 'results' => $results], false);

        return $results;
    }

    /**
     * وضعیت فعلی از بله (getMe، getMyName، getMyShortDescription، getMyDescription، getMyCommands).
     *
     * @return array<string, array{ok:bool, value:string, error:string}>
     */
    public static function read_current(Pam_Bale_Api $api): array
    {
        $out = [];
        foreach (['getMe', 'getMyName', 'getMyShortDescription', 'getMyDescription', 'getMyCommands'] as $method) {
            $r     = $api->call_detailed($method);
            $value = '';
            if ($r['ok']) {
                $res = (array) $r['result'];
                switch ($method) {
                    case 'getMe':
                        $value = '@' . ($res['username'] ?? '') . ' — ' . ($res['first_name'] ?? '');
                        break;
                    case 'getMyName':
                        $value = (string) ($res['name'] ?? '');
                        break;
                    case 'getMyShortDescription':
                        $value = (string) ($res['short_description'] ?? '');
                        break;
                    case 'getMyDescription':
                        $value = (string) ($res['description'] ?? '');
                        break;
                    case 'getMyCommands':
                        $value = self::commands_text(array_values(array_filter($res, 'is_array')));
                        break;
                }
            }
            $out[$method] = ['ok' => (bool) $r['ok'], 'value' => $api->redact_own($value), 'error' => $api->redact_own((string) $r['error'])];
        }
        update_option(self::OPTION_RESULTS . '_read', ['time' => time(), 'results' => $out], false);

        return $out;
    }

    // ───────────────────────────── عکس خوش‌آمد ─────────────────────────────

    /** مسیر لوگوی JPEG داخل افزونه، یا '' اگر نیست. */
    public static function default_welcome_path(): string
    {
        $path = dirname(__DIR__, 2) . '/' . self::DEFAULT_WELCOME_ASSET;

        return is_readable($path) ? $path : '';
    }

    /**
     * عکس + زیرنویس + صفحه‌کلید inline. اول file_id ذخیره‌شده (بدون آپلود دوباره)،
     * وگرنه آپلود multipart و نگه‌داشتن file_id. ناموفق → false (فراخواننده متن می‌فرستد).
     */
    public static function send_welcome_photo(Pam_Bale_Api $api, string $chat_id, string $caption, array $markup): bool
    {
        // ۱.۲۴.۱: بدون تصویر انتخابی/لوگو (یا تبدیل ناموفق) → لوگوی JPEG داخل افزونه، برای هر دو کانال.
        $att = self::welcome_attachment_id();
        $key = $att > 0 ? $att . '|' . (function_exists('get_attached_file') ? (string) @filemtime((string) get_attached_file($att)) : '') : '';
        $default = self::default_welcome_path();
        if ($att <= 0) {
            if ($default === '') {
                return false;
            }
            $key = 'asset|' . (string) @filemtime($default) . '|' . (string) @filesize($default);
        }
        // ۱.۲۴.۰: file_id هر پیام‌رسان فقط در همان معتبر است → کش جدا برای هر کانال.
        $cache_opt = $api->channel() === 'bale' ? self::OPTION_PHOTO_CACHE : self::OPTION_PHOTO_CACHE . '_' . $api->channel();
        $cache     = get_option($cache_opt, []);
        $base  = ['chat_id' => $chat_id, 'caption' => mb_substr($caption, 0, self::CAPTION_MAX), 'reply_markup' => $markup];
        if (is_array($cache) && ($cache['key'] ?? '') === $key && !empty($cache['file_id'])) {
            $r = $api->call_detailed('sendPhoto', $base + ['photo' => (string) $cache['file_id']]);
            if ($r['ok']) {
                return true;
            }
        }
        try {
            $photo = $att > 0 ? self::square_jpeg($att) : null;
        } catch (\Throwable $e) {
            // ۱.۲۴.۲: تبدیل ناموفق (هر خطایی) → همان لوگوی JPEG داخل افزونه، بدون تبدیل.
            error_log('PAM welcome photo prep failed: ' . get_class($e));
            $photo = null;
        }
        if ($photo === null && $default !== '') {
            $key = 'asset|' . (string) @filemtime($default) . '|' . (string) @filesize($default);
            // ۱.۲۴.۲: تبدیل تصویر انتخابی ممکن نشد ولی لوگوی داخلی قبلاً آپلود شده → همان file_id (بدون آپلود دوباره).
            if (is_array($cache) && ($cache['key'] ?? '') === $key && !empty($cache['file_id'])) {
                $r = $api->call_detailed('sendPhoto', $base + ['photo' => (string) $cache['file_id']]);
                if ($r['ok']) {
                    return true;
                }
            }
            $photo = ['peyvandamn-welcome.jpg', (string) file_get_contents($default)];
        }
        if ($photo === null || $photo[1] === '') {
            return false;
        }
        $fields = [
            'chat_id'      => $chat_id,
            'caption'      => $base['caption'],
            'reply_markup' => (string) wp_json_encode($markup),
        ];
        $r = $api->call_multipart('sendPhoto', $fields, ['photo' => [$photo[0], $photo[1], 'image/jpeg']]);
        if (!$r['ok']) {
            return false;
        }
        $sizes = (array) ($r['result']['photo'] ?? []);
        $best  = end($sizes);
        if (is_array($best) && !empty($best['file_id'])) {
            update_option($cache_opt, ['key' => $key, 'file_id' => (string) $best['file_id']], false);
        }

        return true;
    }
}
