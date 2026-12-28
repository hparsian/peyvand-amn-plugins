<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

use ZoojDarman\ClientPortal\Gateways\Zarinpal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * نوبت‌دهی + پرداخت زرین‌پال یا کارت‌به‌کارت دستی.
 * - رزرو هم‌زمان یک بازه‌ی زمانی با یک named lock سطح‌اپلیکیشن (GET_LOCK) و
 *   بررسی نوبت‌های «فعال» (نه لغو/ناموفق) برای همان بازه جلوگیری می‌شود؛
 *   برخلاف یک UNIQUE KEY دیتابیسی، این روش باعث نمی‌شود یک پرداخت شکست‌خورده
 *   آن بازه را برای همیشه قفل کند.
 * - بازگشت از درگاه پرداخت با الگوی PRG (Post/Redirect/Get) انجام می‌شود تا
 *   رفرش صفحه دوباره callback را صدا نزند.
 * - همه‌ی کوئری‌ها prepared statement هستند.
 */
final class Booking
{
    /** طول هر جلسه‌ی نوبت‌دهی به دقیقه — طبق درخواست: ۴۵ دقیقه، ثابت برای کل سیستم. */
    private const SLOT_DURATION_MINUTES = 45;

    /** پیش‌فرض بازه‌ی نمایش جدولِ شورت‌کد عمومیِ نوبت‌دهی (تعداد روز روبه‌جلو). */
    private const GRID_DAYS_AHEAD = 14;

    /**
     * فقط تصویر (jpg/png) برای رسید کارت‌به‌کارت پذیرفته می‌شود — طبق تصمیم
     * صریح، نه PDF. هر دو کلید (پسوند => mime واقعی) برای اعتبارسنجی دوگانه
     * لازم است: پسوند فایل به‌تنهایی قابل‌جعل است (کاربر می‌تواند یک فایل غیر
     * تصویری را دستی .jpg نام‌گذاری کند)؛ mime واقعی با wp_check_filetype_and_ext
     * (که خودِ محتوای فایل را هم چک می‌کند) تایید می‌شود.
     */
    private const RECEIPT_ALLOWED_MIME = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png'];

    /** حداکثر حجم مجاز فایل رسید (۵ مگابایت) — جلوگیری از آپلود فایل‌های حجیم/مخرب. */
    private const RECEIPT_MAX_BYTES = 5 * 1024 * 1024;

    /**
     * باگ رفع‌شده: قبلاً نوبتی که مراجع بعد از رفتن به درگاه زرین‌پال هرگز به
     * سایت برنگشت (نه پرداخت را کامل کرد، نه صریحاً چیزی را لغو کرد) برای
     * همیشه در وضعیت «در انتظار پرداخت» می‌ماند. چون already_taken/get_booked_slots
     * فقط وضعیت‌های 'ناموفق' و 'لغو شده' را نادیده می‌گیرند، همان بازه‌ی زمانی
     * تا ابد برای بقیه‌ی مراجعان قفل می‌ماند — حتی برای پرداختی که هرگز کامل
     * نشده. این مقدار طول عمر (به دقیقه) یک نوبتِ «در انتظار پرداخت» است؛
     * بعد از این مدت expire_stale_pending_bookings() آن را 'ناموفق' می‌کند تا
     * بازه آزاد شود. عمداً فقط برای مسیر زرین‌پال است، نه کارت‌به‌کارت
     * («در انتظار تایید واریز» می‌تواند طبیعتاً بیشتر طول بکشد چون مراجع باید
     * اول واریز کند و رسید بگذارد).
     */
    private const PENDING_PAYMENT_EXPIRE_MINUTES = 30;

    private Security $security;
    private Leads $leads;
    private Zarinpal $gateway;

    public function __construct(Security $security, Leads $leads)
    {
        $this->security = $security;
        $this->leads    = $leads;
        $this->gateway  = new Zarinpal();

        add_action('wp_ajax_zdp_create_booking', [$this, 'handle_create_booking']);
        add_action('wp_ajax_nopriv_zdp_create_booking', [$this, 'handle_create_booking']);
        add_action('init', [$this, 'handle_zarinpal_callback']);

        // آپلود رسید کارت‌به‌کارت: عمداً روی admin-ajax.php (نه REST/wp-json)
        // ثبت شده، دقیقاً مثل zdp_create_booking. طبق تجربه‌ی مستندشده‌ی همین
        // پروژه (نگاه کن به یادداشت‌های Client_Panel::register_rest_routes)،
        // یک لایه‌ی امنیتی/فایروال سطح هاست درخواست‌های POST به wp-json را
        // سخت‌گیرانه‌تر بررسی می‌کند؛ آپلود فایل هم که ذاتاً POST است، برای
        // جلوگیری از تکرار همان مشکل روی همان مسیر اثبات‌شده (admin-ajax)
        // قرار گرفت. فقط برای کاربر لاگین‌شده معنا دارد، پس نسخه‌ی nopriv ندارد.
        add_action('wp_ajax_zdp_upload_receipt', [$this, 'handle_upload_receipt']);

        // ۱.۲۳.۱: پیامک مدیر فقط با شواهد پرداخت (رسید یا کیف پول بله) و فقط وقتی هشدار
        // بله‌ی پذیرش (اولویت ۳۰) به هیچ گفتگویی نرسید؛ اولویت ۴۰ تا نتیجه‌ی آن معلوم باشد.
        add_action('zdp_booking_receipt_recorded', [$this, 'on_receipt_admin_sms'], 40, 4);
        add_action('pam_wallet_payment_recorded', [$this, 'on_wallet_admin_sms'], 40, 3);

        // شورت‌کد عمومی جدول نوبت‌دهی برای صفحه‌ی اصلی/هر صفحه‌ی معمولی سایت —
        // برخلاف فرم داخل پنل، برای مراجعِ لاگین‌نشده هم قابل‌استفاده است.
        add_shortcode('zdp_booking_widget', [$this, 'render_booking_widget_shortcode']);

        // نام/قیمت خدمات مستقیم داخل HTML ویجت چاپ می‌شود و صفحه‌ی عمومی
        // (مثلاً صفحه‌ی اصلی) توسط افزونه‌ی کش ذخیره می‌شود؛ پس با هر تغییر
        // در لیست خدمات باید کش صفحات پاک شود وگرنه قیمت قدیمی نمایش داده می‌شود.
        add_action('update_option_zdp_services_list', [Cache_Guard::class, 'purge_pages']);
        add_action('add_option_zdp_services_list', [Cache_Guard::class, 'purge_pages']);
        add_action('delete_option_zdp_services_list', [Cache_Guard::class, 'purge_pages']);

        // جدول/کارت قیمت خدمات برای صفحات عمومی؛ از همان منبع واحد (zdp_services_list)
        // که ویجت رزرو و تب «نوبت‌ها»ی پنل می‌خوانند، تا هیچ‌جا قیمت دستی تایپ نشود.
        add_shortcode('zdp_services_prices', [$this, 'render_services_prices_shortcode']);

        add_action('rest_api_init', [$this, 'register_rest_routes']);

        // پل بین OTP_Auth و Booking بدون وابستگیِ مستقیم کلاس به کلاس (طبق
        // قرارداد معماری این اکوسیستم: فقط از طریق هوک/فیلتر). وقتی مراجعِ
        // جدول عمومی، بلافاصله بعد از تایید موفق کد OTP یک بازه‌ی درِ-انتظار
        // داشته باشد، OTP_Auth با همین فیلتر و user_id واقعاً تازه‌ساخته‌شده
        // (نه از کوکی/is_user_logged_in، چون کوکی هنوز روی مرورگر ست نشده)
        // از Booking می‌خواهد همان‌جا نوبت را ثبت کند.
        add_filter('zdp_otp_login_pending_booking', [$this, 'create_booking_from_otp_flow'], 10, 3);

        // باگ رفع‌شده (نگاه کن به توضیح PENDING_PAYMENT_EXPIRE_MINUTES بالا):
        // یک کرون ساعتیِ خودکفا برای آزادسازی نوبت‌های «در انتظار پرداخت»یی
        // که رها شده‌اند. عمداً مستقیم اینجا (نه در Cron جداگانه) رجیستر شده
        // چون این وابسته به منطق/جدول همین کلاس است و نیازی به وابستگی
        // متقابل با class-cron.php ندارد. wp_next_scheduled از ثبت تکراری
        // در هر page load جلوگیری می‌کند.
        add_action('zdp_expire_stale_pending_bookings', [$this, 'expire_stale_pending_bookings']);
        if (!wp_next_scheduled('zdp_expire_stale_pending_bookings')) {
            wp_schedule_event(time(), 'hourly', 'zdp_expire_stale_pending_bookings');
        }

        // ۱.۲۱.۰ — مهلت پرداخت: کرون ۵ دقیقه‌ای (انقضا + یادآوری). هوک ساعتی
        // قدیمی هم همان Payment_Hold::run را صدا می‌زند؛ همه‌ی UPDATEها شرطی‌اند،
        // پس اجرای هر دو هیچ نوبتی را دوبار پردازش نمی‌کند.
        add_filter('cron_schedules', [self::class, 'add_cron_schedule']);
        add_action(Payment_Hold::CRON_HOOK, [$this, 'run_payment_hold_cron']);
        if (!wp_next_scheduled(Payment_Hold::CRON_HOOK)) {
            wp_schedule_event(time() + 60, Payment_Hold::CRON_SCHEDULE, Payment_Hold::CRON_HOOK);
        }
    }

    /** @param array<string, array<string, mixed>> $schedules */
    public static function add_cron_schedule($schedules): array
    {
        $schedules = is_array($schedules) ? $schedules : [];
        if (!isset($schedules[Payment_Hold::CRON_SCHEDULE])) {
            $schedules[Payment_Hold::CRON_SCHEDULE] = ['interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'هر ۵ دقیقه (مهلت پرداخت نوبت)'];
        }

        return $schedules;
    }

    /** @return array{expired: int[], reminded: int[], legacy_expired: int[]} */
    public function run_payment_hold_cron(): array
    {
        return Payment_Hold::run();
    }

    /**
     * ثبت route عمومیِ REST برای گرفتنِ جدول بازه‌های خالی/پر — بدون نیاز به
     * لاگین (مثل send-otp/verify-otp، فقط با nonce استاندارد wp_rest که برای
     * بازدیدکننده‌ی لاگین‌نشده هم معتبر صادر می‌شود).
     */
    public function register_rest_routes(): void
    {
        register_rest_route('zdp/v1', '/booking-grid', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_booking_grid'],
            // ۱.۱۸.۱: جدول بازه‌ها داده‌ی عمومیِ فقط‌خواندنی است (فقط آزاد/پر/گذشته،
            // بدون هیچ داده‌ی شخصی) — دیگر nonce لازم ندارد. nonce کش‌شده در HTML
            // صفحه‌ی /checkout/ برای مهمان‌ها 403 «نشست شما منقضی شده» می‌داد.
            'permission_callback' => [$this, 'rest_grid_permission_check'],
        ]);
    }

    /** سقف پیش‌فرض درخواست booking-grid برای هر IP در هر دقیقه (فیلتر `zdp_booking_grid_rate_limit`). */
    public const GRID_RATE_LIMIT_PER_MINUTE = 60;

    /**
     * دسترسی عمومی به booking-grid + محدودیت نرخ سبک برای هر IP (پنجره‌ی ثابت
     * یک‌دقیقه‌ای با transient). بیش از سقف → 429.
     */
    public function rest_grid_permission_check(\WP_REST_Request $request): bool|\WP_Error
    {
        $limit = (int) apply_filters('zdp_booking_grid_rate_limit', self::GRID_RATE_LIMIT_PER_MINUTE);
        if ($limit <= 0) {
            return true;
        }
        $ip  = get_client_ip();
        $key = 'zdp_grid_rl_' . md5($ip . '|' . (int) floor(time() / 60));
        $hits = (int) get_transient($key);
        if ($hits >= $limit) {
            return new \WP_Error(
                'zdp_rate_limited',
                'تعداد درخواست‌ها زیاد است. لطفاً یک دقیقه‌ی دیگر دوباره تلاش کنید.',
                ['status' => 429]
            );
        }
        set_transient($key, $hits + 1, 2 * MINUTE_IN_SECONDS);

        return true;
    }

    /**
     * کاربرِ واقعاً لاگین‌شده برای این درخواست REST: فقط اگر وردپرس کاربر را
     * شناخته باشد **و** nonce معتبر wp_rest همراه درخواست باشد. بدون nonce
     * (یا با nonce نامعتبر) درخواست مهمان حساب می‌شود — نه 403 — تا داده‌ی
     * شخصی (نام، اعتبار بسته) هرگز بدون nonce (مثلاً درخواست cross-origin با
     * کوکی) بیرون نرود.
     */
    public static function grid_request_user_id(\WP_REST_Request $request): int
    {
        if (!is_user_logged_in()) {
            return 0;
        }
        $nonce = (string) $request->get_header('X-WP-Nonce');
        if ($nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return 0;
        }

        return (int) get_current_user_id();
    }

    /** همان الگوی تکرارشده‌ی nonce استاندارد REST در OTP_Auth/Client_Panel — عمداً بدون وابستگیِ مستقیم بین کلاس‌ها. */
    public function rest_permission_check(\WP_REST_Request $request): bool|\WP_Error
    {
        $nonce = $request->get_header('X-WP-Nonce');

        if (!$nonce || !wp_verify_nonce($nonce, 'wp_rest')) {
            return new \WP_Error(
                'zdp_rest_forbidden',
                'نشست شما منقضی شده. لطفاً صفحه را رفرش کنید.',
                ['status' => 403]
            );
        }

        return true;
    }

    public function rest_booking_grid(\WP_REST_Request $request): \WP_REST_Response
    {
        Cache_Guard::no_store();

        $days = (int) $request->get_param('days');
        if ($days <= 0 || $days > 60) {
            $days = self::GRID_DAYS_AHEAD;
        }

        // نوع خدمت هرگز مستقیم از کلاینت پذیرفته نمی‌شود (طبق همان اصل امنیتیِ
        // create_booking_internal) — فقط شناسه گرفته می‌شود و نوع واقعی از
        // تعریف رسمی خدمت در پیشخوان بازیابی می‌شود.
        $service_id   = sanitize_text_field((string) $request->get_param('service_id'));
        $service_type = 'both';
        if ($service_id !== '') {
            foreach ($this->get_services() as $s) {
                if (($s['id'] ?? '') === $service_id) {
                    $service_type = (string) ($s['type'] ?? 'both');
                    break;
                }
            }
        }

        // نکته: این پاسخ توسط Cache_Guard::no_store() از کش صفحه/CDN معاف
        // شده (برخلاف HTML اسکلتِ ویجت که ممکن است کش شود)، پس همین‌جا منبع
        // امنِ وضعیتِ واقعیِ لاگین است — نگاه کن به یادداشت‌های
        // render_booking_widget_shortcode برای چرایی این تغییر.
        // ۱.۱۸.۱: لاگین فقط با nonce معتبر شناخته می‌شود (grid_request_user_id)؛
        // در غیر این صورت پاسخ مهمان (بدون نام و اعتبار) برمی‌گردد.
        $uid       = self::grid_request_user_id($request);
        $logged_in = $uid > 0;
        $full_name = $logged_in ? (string) get_user_meta($uid, 'zdp_full_name', true) : '';

        // ۱.۱۵.۰: اعتبار بسته‌ی کاربرِ لاگین‌شده به تفکیک خدمت (credits) — این
        // پاسخ no-store است، پس داده‌ی شخصی فقط از همین مسیر به JS می‌رسد.
        $extra = (array) apply_filters('zdp_booking_grid_extra', [], $uid);

        return new \WP_REST_Response([
            'success' => true,
            'data'    => array_merge(
                $this->get_booking_grid($days, $service_type),
                $extra,
                ['logged_in' => $logged_in, 'full_name' => $full_name]
            ),
        ], 200);
    }

    /**
     * فیلتر پل‌زننده به OTP_Auth — نگاه کن به توضیح بالای __construct.
     * $pending شکل ['service_id'=>..,'booking_date'=>..,'booking_time'=>..,'full_name'=>..] دارد.
     *
     * @param array<string, mixed> $result نتیجه‌ی تجمیعی که به پاسخ verify-otp اضافه می‌شود.
     * @param array<string, mixed> $pending
     * @return array<string, mixed>
     */
    public function create_booking_from_otp_flow(array $result, int $user_id, array $pending): array
    {
        $service_id = (string) ($pending['service_id'] ?? '');
        $date       = (string) ($pending['booking_date'] ?? '');
        $time       = (string) ($pending['booking_time'] ?? '');

        // هیچ‌کدام از سه فیلد ارسال نشده: این صرفاً یک ورود معمولی به پنل
        // است (نه از دلِ ویجت رزرو نوبت)، نه یک تلاشِ ناقص برای رزرو. حالت
        // طبیعی است، چیزی لاگ نمی‌شود.
        if ($service_id === '' && $date === '' && $time === '') {
            return $result;
        }

        // باگ رفع‌شده («تایید OTP کار می‌کند ولی نوبت ثبت نمی‌شود، بدون هیچ
        // خطایی»): قبلاً اگر فقط یکی از این سه فیلد خالی بود (نه هرسه)، این
        // متد همچنان همین‌جا بی‌صدا return می‌کرد — مراجع لاگین و به پنل
        // ریدایرکت می‌شد، بدون این‌که نوبتی ساخته شود یا هیچ ردی از این
        // اتفاق در لاگ امنیتی بماند. حالا دقیقاً همین حالت («تلاش برای رزرو
        // انجام شد، ولی یکی از فیلدها موقع رسیدن به سرور خالی بود») ثبت
        // می‌شود؛ کدام فیلد خالی مانده از همین ردیفِ لاگ مشخص است.
        if ($service_id === '' || $date === '' || $time === '') {
            audit_log('otp_pending_booking_incomplete', [
                'user_id'      => $user_id,
                'service_id'   => $service_id,
                'booking_date' => $date,
                'booking_time' => $time,
            ]);

            return $result;
        }

        $booking_result = $this->create_booking_internal($user_id, $pending);
        $result['pending_booking'] = $booking_result;

        return $result;
    }

    /**
     * پیش‌فرض امن اگر ادمین هنوز تنظیمات ساعات‌کاری را ذخیره نکرده باشد:
     * همه‌ی روزها فعال، ۹ تا ۲۱، بدون بازه‌ی استراحت — یعنی رفتار قبلی
     * (بدون محدودیت واقعی) برای نصب‌های موجود به‌طور ناگهانی نمی‌شکند تا
     * خودشان تنظیمش کنند.
     *
     * break_start/break_end (طبق درخواست کارفرما): یک بازه‌ی اختیاریِ
     * «استراحت/عدم مشاوره» داخل همان روزِ کاری (مثلاً ناهار ۱۳:۰۰ تا
     * ۱۴:۰۰) — نه یک روز کامل تعطیل. اگر هر دو مقدار خالی باشند (پیش‌فرض)،
     * یعنی آن روز بازه‌ی استراحتی ندارد و کل بازه‌ی start..end پیوسته باز
     * است (دقیقاً رفتار قبل از این قابلیت).
     */
    public static function default_business_hours(): array
    {
        $hours = [];
        for ($w = 0; $w <= 6; $w++) {
            $hours[$w] = ['enabled' => true, 'start' => '09:00', 'end' => '21:00', 'mode' => 'both', 'break_start' => '', 'break_end' => ''];
        }
        return $hours;
    }

    /**
     * آیا ساعت $time داخل بازه‌ی استراحتِ تعریف‌شده برای این روز است؟ اگر
     * break_start یا break_end خالی/نامعتبر باشد (یا break_start >=
     * break_end)، یعنی آن روز اصلاً بازه‌ی استراحت ندارد — همیشه false.
     */
    private static function is_within_break(array $day_conf, string $time): bool
    {
        $break_start = (string) ($day_conf['break_start'] ?? '');
        $break_end   = (string) ($day_conf['break_end'] ?? '');

        if ($break_start === '' || $break_end === '' || $break_start >= $break_end) {
            return false;
        }

        return $time >= $break_start && $time < $break_end;
    }

    /**
     * اعتبارسنجی سمت سرور ساعات‌کاری/تعطیلی. قبل از این متد، سرور فقط چک
     * می‌کرد بازه قبلاً رزرو نشده باشد؛ هیچ محدودیتی روی معتبربودنِ خودِ
     * بازه (روز تعطیل، خارج از ساعت کاری) نبود.
     *
     * @return string|null پیام خطا در صورت نامعتبر بودن، یا null اگر مجاز است.
     */
    /**
     * @param string $service_type نوع خدمت: 'phone' | 'online' | 'in_person' | 'both' (پیش‌فرض
     *               'both' برای خدمات قدیمی‌تری که هنوز این فیلد را ندارند).
     */
    /**
     * «آنلاین» (مشاوره‌ی تصویری) زیرمجموعه‌ی «تلفنی» حساب می‌شود: خودِ خدمت
     * قیمت و برچسبِ جدای خودش را دارد، اما در تنظیمِ «حالت روز» که فقط بین
     * حضوری/غیرحضوری فرق می‌گذارد (zdp_business_hours[$w]['mode'])، همان
     * روزهایی که «فقط تلفنی» تنظیم شده‌اند برای خدمات آنلاین هم مجازند.
     */
    private static function is_remote_service_type(string $service_type): bool
    {
        return in_array($service_type, ['phone', 'online'], true);
    }

    /**
     * آیا نوعِ خدمتِ انتخابی با حالتِ تنظیم‌شده‌ی آن روز (phone/in_person/both)
     * سازگار است؟ true یعنی مجاز، false یعنی مغایرت (آن روز برای این خدمت بسته است).
     */
    private static function service_type_matches_day_mode(string $service_type, string $day_mode): bool
    {
        if ($day_mode === 'both' || $service_type === 'both') {
            return true;
        }
        if ($day_mode === 'phone' && self::is_remote_service_type($service_type)) {
            return true;
        }
        return $service_type === $day_mode;
    }

    private function validate_business_hours(string $date, string $time, string $service_type = 'both'): ?string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return 'فرمت تاریخ یا ساعت نامعتبر است.';
        }

        // باگ رفع‌شده («رزرو نوبت برای تاریخ/ساعت گذشته»): تا قبل از این،
        // این متد فقط تعطیلی/ساعت‌کاری را چک می‌کرد، نه گذشته‌بودنِ خودِ
        // تاریخ را. جدولِ [zdp_booking_widget] (get_booking_grid) خودش
        // سلول‌های گذشته را در UI غیرقابل‌کلیک نشان می‌دهد، اما این فقط یک
        // محدودیتِ ظاهریِ سمت کلاینت بود؛ چون create_booking_internal مستقیماً
        // از AJAX خام (بدون گذر از UI گرید) هم صدا زده می‌شود، یک مراجع
        // می‌توانست با ارسال دستیِ درخواست (بدون هیچ دستکاری در دیتابیس)
        // برای دیروز یا هر تاریخ گذشته‌ای «نوبت» ثبت کند. مقایسه بر اساس
        // current_time (وقت محلی سایت، نه UTC سرور) انجام می‌شود تا با
        // get_booking_grid که همان منطق را برای today/now_time به کار
        // می‌برد یکسان باشد.
        $today_str = current_time('Y-m-d');
        $now_time  = current_time('H:i');
        if ($date < $today_str || ($date === $today_str && $time <= $now_time)) {
            return 'امکان رزرو نوبت برای تاریخ یا ساعتی که گذشته است وجود ندارد.';
        }

        // باگ رفع‌شده («رزرو نوبت روی ساعت‌های غیررند، همپوشان با نوبتِ رند
        // موجود»): طبق طراحیِ مستندشده‌ی سیستم (نگاه کن به توضیح بالای
        // get_booking_grid)، هر جلسه دقیقاً ۴۵ دقیقه است و فقط از یک عدد رند
        // ساعت (HH:00) شروع می‌شود — یعنی «۰۹:۰۰ تا ۰۹:۴۵» یک بازه‌ی معتبر
        // است، ولی «۰۹:۱۵» یا «۰۹:۳۰» نیست. قبل از این، هیچ اعتبارسنجی‌ای
        // روی دقیقه‌ی booking_time وجود نداشت؛ چون تشخیصِ «بازه‌ی اشغال» فقط
        // بر اساس تطابقِ دقیقِ رشته‌ی ساعت است (نه هم‌پوشانیِ واقعیِ بازه‌ها)،
        // یک درخواست با ساعت غیررند (مثلاً ۰۹:۲۰) می‌توانست هم‌زمان با نوبتِ
        // رندِ ۰۹:۰۰ (که کل ۰۹:۰۰ تا ۰۹:۴۵ را اشغال کرده) ثبت شود — یعنی دو
        // مراجع برای یک بازه‌ی هم‌پوشان، هر دو نوبتِ «فعال» می‌گرفتند.
        if (substr($time, 3, 2) !== '00') {
            return 'ساعت انتخابی نامعتبر است؛ فقط ساعت‌های رند (مثلاً ۰۹:۰۰) قابل رزرو هستند.';
        }

        $ts = strtotime($date);
        if ($ts === false) {
            return 'تاریخ نامعتبر است.';
        }

        $blackout = get_option('zdp_blackout_dates', []);
        if (!is_array($blackout)) {
            $blackout = [];
        }
        if (in_array($date, $blackout, true)) {
            return 'در این تاریخ امکان رزرو نوبت وجود ندارد (تعطیل).';
        }

        $hours = get_option('zdp_business_hours', self::default_business_hours());
        if (!is_array($hours)) {
            $hours = self::default_business_hours();
        }
        $weekday  = (int) gmdate('w', $ts); // 0=یکشنبه ... 6=شنبه، مطابق date('w') وردپرس
        $day_conf = $hours[$weekday] ?? ['enabled' => false, 'start' => '09:00', 'end' => '21:00', 'mode' => 'both'];

        if (empty($day_conf['enabled'])) {
            return 'در این روز از هفته نوبت‌دهی فعال نیست.';
        }

        if ($time < $day_conf['start'] || $time >= $day_conf['end']) {
            return sprintf('ساعت انتخابی خارج از بازه‌ی کاری است (%s تا %s).', $day_conf['start'], $day_conf['end']);
        }

        if (self::is_within_break($day_conf, $time)) {
            return sprintf('این ساعت در بازه‌ی استراحت است (%s تا %s) و قابل رزرو نیست.', $day_conf['break_start'], $day_conf['break_end']);
        }

        // کنترل ادمین روی نوع مشاوره‌ی هر روز (تلفنی/حضوری/هردو). اگر خدمتِ
        // انتخابی «هردو» باشد (یا برچسب نوع نداشته باشد)، همیشه مجاز است؛
        // فقط وقتی خدمت صراحتاً «تلفنی» یا «حضوری» باشد و آن روز فقط نوع
        // مقابل را پشتیبانی کند، رد می‌شود.
        $day_mode = (string) ($day_conf['mode'] ?? 'both');
        if (!self::service_type_matches_day_mode($service_type, $day_mode)) {
            $day_mode_label = $day_mode === 'phone' ? 'تلفنی/آنلاین' : 'حضوری';
            return sprintf('در این روز فقط جلسات %s برگزار می‌شود.', $day_mode_label);
        }

        return null;
    }

    public function handle_create_booking(): void
    {
        $this->security->verify_ajax_nonce();

        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'برای رزرو نوبت ابتدا وارد پنل شوید.']);
        }

        $data = [
            'service_id'   => isset($_POST['service_id']) ? sanitize_text_field(wp_unslash($_POST['service_id'])) : '',
            'booking_date' => isset($_POST['booking_date']) ? sanitize_text_field(wp_unslash($_POST['booking_date'])) : '',
            'booking_time' => isset($_POST['booking_time']) ? sanitize_text_field(wp_unslash($_POST['booking_time'])) : '',
            'full_name'    => isset($_POST['full_name']) ? sanitize_text_field(wp_unslash($_POST['full_name'])) : '',
            // ۱.۱۵.۰: رزرو با اعتبار بسته‌ی جلسات (به‌جای پرداخت). فقط یک پرچم
            // است؛ این‌که اعتباری واقعاً وجود دارد، سمت سرور بررسی می‌شود.
            'use_credit'   => !empty($_POST['use_credit']) && $_POST['use_credit'] !== '0',
        ];

        $result = $this->create_booking_internal(get_current_user_id(), $data);

        if ($result['success']) {
            wp_send_json_success($result['data']);
        }

        wp_send_json_error($result['data']);
    }

    /**
     * آپلود رسید کارت‌به‌کارت توسط خودِ مراجع، برای نوبتی که در وضعیت «در
     * انتظار تایید واریز» است. بعد از آپلود موفق، نوبت هنوز به‌صورت خودکار
     * «تایید شده» نمی‌شود — فقط مسیر رسید در دیتابیس ذخیره می‌شود تا ادمین
     * از تب «نوبت‌ها» ببیندش و دستی تایید کند (همان update_status موجود).
     */
    public function handle_upload_receipt(): void
    {
        $this->security->verify_ajax_nonce();

        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'برای آپلود رسید ابتدا وارد پنل شوید.']);
        }

        $user_id    = get_current_user_id();
        $booking_id = isset($_POST['booking_id']) ? (int) $_POST['booking_id'] : 0;

        if (!$this->security->allow('receipt_upload_' . $user_id, 10, 600)) {
            wp_send_json_error(['message' => 'تعداد تلاش‌های شما بیش از حد مجاز است. کمی صبر کنید.']);
        }

        $booking = $booking_id ? $this->get_booking($booking_id) : null;

        // مالکیت نوبت + وضعیت هر دو چک می‌شود: نه مراجع دیگری بتواند رسید
        // برای نوبتِ این کاربر آپلود کند، نه بشود برای نوبتی که اصلاً منتظر
        // تایید واریز نیست (مثلاً از قبل تایید شده یا لغو شده) رسید فرستاد.
        if (!$booking || (int) $booking->user_id !== $user_id) {
            wp_send_json_error(['message' => 'نوبت مورد نظر یافت نشد.']);
        }

        // ۱.۲۱.۰: رسید دیرهنگام برای نوبتی که با پایان مهلت پرداخت ناموفق شده هم پذیرفته می‌شود.
        if (!Payment_Hold::accepts_receipt($booking)) {
            wp_send_json_error(['message' => 'این نوبت در وضعیت انتظار تایید واریز نیست.']);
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

        // اعتبارسنجی واقعیِ نوع فایل (نه فقط پسوند/mime ارسالی مرورگر که هر دو
        // قابل‌جعل‌اند) — wp_check_filetype_and_ext خودش محتوای فایل را با
        // فهرست مجاز مقایسه می‌کند.
        $checked = wp_check_filetype_and_ext((string) $file['tmp_name'], (string) $file['name'], self::RECEIPT_ALLOWED_MIME);
        if (empty($checked['ext']) || empty($checked['type'])) {
            wp_send_json_error(['message' => 'فقط فایل تصویری (jpg یا png) پذیرفته می‌شود.']);
        }

        // دفاع دوم، مستقل از wp_check_filetype_and_ext: تایید این‌که فایل
        // واقعاً یک تصویر قابل‌دیکد است (getimagesize محتوای واقعی پیکسل‌ها
        // را می‌خواند، نه فقط هدر/پسوند).
        if (@getimagesize((string) $file['tmp_name']) === false) {
            wp_send_json_error(['message' => 'فایل ارسالی یک تصویر معتبر نیست.']);
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';

        $upload_dir_filter = static function (array $dirs): array {
            $dirs['subdir'] = '/zdp-receipts' . $dirs['subdir'];
            $dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
            $dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];

            return $dirs;
        };

        add_filter('upload_dir', $upload_dir_filter);

        // نام فایل نهایی عمداً کاملاً بی‌ربط به نام اصلی است (شناسه‌ی نوبت +
        // یک توکن رندوم)، نه فقط sanitize_file_name روی نام کاربر — چون
        // آدرس نهایی زیر uploads/ عمومی و قابل‌حدس‌زدن نباید باشد.
        $file['name'] = 'receipt-' . $booking_id . '-' . wp_generate_password(12, false, false) . '.' . $checked['ext'];

        $overrides = [
            'test_form' => false,
            'mimes'     => self::RECEIPT_ALLOWED_MIME,
        ];

        $moved = wp_handle_upload($file, $overrides);
        remove_filter('upload_dir', $upload_dir_filter);

        if (empty($moved['file']) || !empty($moved['error'])) {
            wp_send_json_error(['message' => 'ذخیره‌ی فایل ناموفق بود. لطفاً دوباره تلاش کنید.']);
        }

        // اگر مراجع قبلاً یک‌بار رسید (احتمالاً اشتباه) آپلود کرده بود، فایل
        // قبلی حذف می‌شود تا فایل‌های یتیم روی هاست انباشته نشوند.
        // ۱.۱۵.۱ — رسید قبلی دیگر حذف نمی‌شود: شواهد مالی است و باید برای
        // بررسی پذیرش و حسابرسی بماند. فقط مسیر قبلی در Audit ثبت می‌شود.
        if (!empty($booking->receipt_path)) {
            audit_log('booking_receipt_replaced', ['booking_id' => $booking_id, 'previous_path' => (string) $booking->receipt_path]);
        }

        $upload_basedir = wp_upload_dir()['basedir'];
        $relative_path  = ltrim(str_replace($upload_basedir, '', (string) $moved['file']), '/\\');

        // جلوگیری از directory listing روی پوشه‌ی رسیدها (بسیاری از هاست‌های
        // cPanel/LiteSpeed پیش‌فرض listing را برای پوشه‌های بدون index باز
        // می‌گذارند). یک index.php خالی کافی است؛ چون نام فایل رسید هم رندوم
        // است، این فقط یک لایه‌ی دفاعی اضافه است، نه تنها خط دفاع.
        $receipt_dir = dirname((string) $moved['file']);
        if (!is_file($receipt_dir . '/index.php')) {
            @file_put_contents($receipt_dir . '/index.php', "<?php\n// Silence is golden.\n");
        }

        Receipt_Access::protect_directory();
        $outcome = $this->save_receipt($booking_id, $relative_path);

        if ($outcome === 'late_slot_taken') {
            wp_send_json_success(['message' => 'رسید شما ثبت شد، اما مهلت پرداخت این نوبت تمام شده بود و این زمان دیگر آزاد نیست. همکاران پذیرش برای بازگرداندن وجه یا تعیین زمان دیگر با شما تماس می‌گیرند.', 'late' => true]);
        }

        wp_send_json_success(['message' => 'رسید با موفقیت آپلود شد و در انتظار تایید ادمین است.']);
    }

    /**
     * منطق واقعیِ ساخت نوبت، مستقل از transport. قبلاً این منطق مستقیماً
     * داخل handle_create_booking (که فقط برای مراجعِ از قبل لاگین‌شده در
     * پنل صدا زده می‌شود) بود. حالا به این متد مستقل منتقل شده تا مسیر دومی
     * هم بتواند از همان منطق (اعتبارسنجی ساعت کاری، قفل هم‌زمانی، قیمت امن
     * سمت سرور، پیامک ادمین، کارت‌به‌کارت/زرین‌پال) استفاده کند: شورت‌کد
     * عمومی نوبت‌دهی روی صفحه‌ی اصلی ([zdp_booking_widget]) که مراجعِ هنوز
     * لاگین‌نکرده یک بازه را انتخاب می‌کند و بلافاصله بعد از تایید کد OTP
     * (همان لحظه‌ای که سرور برای اولین‌بار user_id واقعی را دارد، پیش از
     * این‌که مرورگر اصلاً کوکی ورود را داشته باشد) این متد صدا زده می‌شود —
     * نگاه کن به OTP_Auth::process_verify_otp و فیلتر zdp_otp_login_pending_booking
     * پایین همین فایل.
     *
     * @return array{success: bool, data: array<string, mixed>}
     */
    public function create_booking_internal(int $user_id, array $data): array
    {
        $service_id = (string) ($data['service_id'] ?? '');
        $date       = (string) ($data['booking_date'] ?? '');
        $time       = (string) ($data['booking_time'] ?? '');
        $full_name  = (string) ($data['full_name'] ?? '');

        if (empty($service_id) || empty($date) || empty($time)) {
            return ['success' => false, 'data' => ['message' => 'اطلاعات نوبت ناقص است.']];
        }

        if (mb_strlen($full_name) < 2) {
            return ['success' => false, 'data' => ['message' => 'لطفاً نام و نام‌خانوادگی را وارد کنید.']];
        }

        // نام همراه با نوبت وارد می‌شود ولی متعلق به خودِ مراجع است (نه یک
        // نوبت خاص)، پس در پرونده‌ی کاربر (usermeta) ذخیره می‌شود تا در همه‌جای
        // پنل/پیشخوان یکسان دیده شود. مقدار قبلی در صورت وجود بازنویسی می‌شود
        // چون این تنها فرمی است که خودِ مراجع نامش را واردش می‌کند.
        update_user_meta($user_id, 'zdp_full_name', $full_name);

        // امنیت: نام و قیمت هرگز از کلاینت پذیرفته نمی‌شود — فقط شناسه‌ی خدمت
        // از کاربر گرفته می‌شود و نام/قیمت واقعی از لیست خدمات تعریف‌شده توسط
        // ادمین (zdp_services_list) بازیابی می‌شود. قبلاً price مستقیماً از
        // $_POST خوانده و بدون اعتبارسنجی به درگاه پرداخت فرستاده می‌شد —
        // یعنی هر کاربری می‌توانست با ویرایش درخواست، هر مبلغ دلخواهی
        // (حتی صفر یا منفی) پرداخت کند. این باگ اینجا رفع شده است.
        //
        // نکته: تشخیص service قبل از اعتبارسنجی ساعات‌کاری جابه‌جا شد (قبلاً
        // بعدش بود) چون حالا اعتبارسنجی ساعات‌کاری به نوع خدمت (تلفنی/حضوری)
        // هم نیاز دارد — نگاه کن به کنترل «مدیر می‌تواند مشخص کند این روز
        // فقط تلفنی/حضوری/هردو باشد» در validate_business_hours().
        $service = null;
        foreach ($this->get_services() as $s) {
            if (($s['id'] ?? '') === $service_id) {
                $service = $s;
                break;
            }
        }

        if ($service === null) {
            return ['success' => false, 'data' => ['message' => 'خدمت انتخاب‌شده معتبر نیست.']];
        }

        $service_type = (string) ($service['type'] ?? 'both');

        $hours_error = $this->validate_business_hours($date, $time, $service_type);
        if ($hours_error !== null) {
            return ['success' => false, 'data' => ['message' => $hours_error]];
        }

        $service_name = sanitize_text_field((string) $service['name']);
        $price        = preg_replace('/\D+/', '', (string) $service['price']);

        if ($price === '' || (int) $price <= 0) {
            return ['success' => false, 'data' => ['message' => 'خدمت انتخاب‌شده معتبر نیست.']];
        }

        if (!$this->security->allow('booking_' . $user_id, 5, 300)) {
            return ['success' => false, 'data' => ['message' => 'تعداد درخواست‌های رزرو شما بیش از حد مجاز است. کمی صبر کنید.']];
        }

        // ۱.۱۵.۰ — رزرو با اعتبار بسته: بسته‌ی قابل‌استفاده از طریق فیلتر
        // (Packages) پیدا می‌شود؛ کسر واقعی جلسه پایین‌تر، داخل همان قفل بازه،
        // به‌صورت اتمیک انجام می‌شود. بدون این پرچم، مسیر تک‌جلسه دقیقاً مثل قبل است.
        $credit_pkg = null;
        $ledger_id  = 0;
        if (!empty($data['use_credit'])) {
            $credit_pkg = apply_filters('zdp_find_usable_package', null, $user_id, $service);
            if (!is_array($credit_pkg) || empty($credit_pkg['id'])) {
                return ['success' => false, 'data' => ['message' => 'برای این خدمت اعتبار بسته‌ی فعالی ندارید. لطفاً «پرداخت تک‌جلسه» را انتخاب کنید.']];
            }
        }

        // ۱.۲۱.۰ — سقف نوبت پرداخت‌نشده‌ی هم‌زمان برای هر مراجع (پیش‌فرض ۱؛ ۰ = خاموش).
        if ($credit_pkg === null) {
            // ۱.۲۳.۰ — نوبت‌های پرداخت‌نشده‌ی منقضی‌شده‌ی اخیر: رزرو آنلاین پرداختی موقتاً بسته است.
            // نوبت با اعتبار بسته و ثبت دستی پذیرش/مدیر (create_manual_booking) شامل نمی‌شود.
            $block_error = Anti_Abuse::booking_block_error($user_id);
            if ($block_error !== null) {
                return ['success' => false, 'data' => ['message' => $block_error, 'booking_blocked' => true]];
            }
            $cap_error = Payment_Hold::cap_error($user_id);
            if ($cap_error !== null) {
                return ['success' => false, 'data' => ['message' => $cap_error, 'unpaid_cap' => true]];
            }
        }

        global $wpdb;
        $table = Installer::table('bookings');

        $payment_method = get_option('zdp_payment_method', 'zarinpal');
        $initial_status = $payment_method === 'manual' ? 'در انتظار تایید واریز' : 'در انتظار پرداخت';
        $insert_price   = $price;
        if ($credit_pkg !== null) {
            // جلسه از قبل (با خرید بسته) پرداخت شده: نوبت مستقیم تایید می‌شود و
            // مبلغ این ردیف صفر است تا پرداخت دوبار شمرده نشود.
            $initial_status = 'تایید شده';
            $insert_price   = '0';
        }
        // ۱.۲۱.۰ — مهلت پرداخت فقط برای نوبتی که پرداخت لازم دارد (نه اعتبار بسته).
        $hold_expires_at = $credit_pkg === null ? Payment_Hold::new_expiry() : null;
        $freed_holds     = [];

        // قفل نام‌دار MySQL برای جلوگیری از رزرو هم‌زمان یک بازه‌ی زمانی توسط
        // دو مراجع. برخلاف نسخه‌ی قبلی که با UNIQUE KEY دیتابیس این کار را
        // می‌کرد، این روش وضعیت نوبت‌های لغو/ناموفق را نادیده می‌گیرد — یعنی
        // یک پرداخت شکست‌خورده دیگر آن بازه را برای همیشه قفل نمی‌کند.
        $lock_name = 'zdp_slot_' . md5($date . '_' . $time);
        $got_lock  = (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name));

        if ($got_lock !== 1) {
            return ['success' => false, 'data' => ['message' => 'سیستم موقتاً شلوغ است، لطفاً چند ثانیه دیگر دوباره تلاش کنید.']];
        }

        try {
            // ۱.۲۱.۰: نوبتِ پرداخت‌نشده‌ای که مهلتش گذشته، پیش از درج همین‌جا (داخل قفل) منقضی می‌شود.
            $freed_holds = Payment_Hold::expire_due_in_slot($date, $time);

            $already_taken = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $table WHERE booking_date = %s AND booking_time = %s AND " . Payment_Hold::occupied_clause(),
                $date,
                $time
            ));

            if ($already_taken > 0) {
                return ['success' => false, 'data' => ['message' => 'این بازه‌ی زمانی هم‌اکنون توسط مراجع دیگری رزرو شد. لطفاً زمان دیگری انتخاب کنید.']];
            }

            if ($credit_pkg !== null) {
                $ledger_id = (int) apply_filters('zdp_consume_package_credit', 0, (int) $credit_pkg['id'], $user_id);
                if ($ledger_id <= 0) {
                    return ['success' => false, 'data' => ['message' => 'اعتبار بسته‌ی شما برای این رزرو کافی نیست یا منقضی شده است.']];
                }
            }

            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT INTO $table (user_id, service_name, price, booking_date, booking_time, status, created_at, hold_expires_at)
                 VALUES (%d, %s, %s, %s, %s, %s, %s, " . ($hold_expires_at === null ? 'NULL' : '%s') . ')',
                ...array_merge(
                    [$user_id, $service_name, $insert_price, $date, $time, $initial_status, now_utc()],
                    $hold_expires_at === null ? [] : [$hold_expires_at]
                )
            ));
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            foreach ($freed_holds as $freed_id) {
                Payment_Hold::notify_expired((int) $freed_id);
            }
        }

        if ($inserted === false) {
            if ($credit_pkg !== null && $ledger_id > 0) {
                do_action('zdp_package_credit_restore', (int) $credit_pkg['id'], $ledger_id, 'booking_insert_failed');
            }
            return ['success' => false, 'data' => ['message' => 'خطا در ثبت نوبت. لطفاً دوباره تلاش کنید.']];
        }

        $booking_id = (int) $wpdb->insert_id;

        // ۱.۲۲.۰: منبع رزرو (مثلاً ربات بله) و برنامه‌ی جلسه‌ی آنلاین، فقط از فهرست مجاز.
        $extra_cols = [];
        $source_in  = sanitize_key((string) ($data['booking_source'] ?? ''));
        if ($source_in !== '' && array_key_exists($source_in, self::ALL_SOURCES)) {
            $extra_cols['booking_source'] = $source_in;
        }
        $app_in = sanitize_key((string) ($data['online_app'] ?? ''));
        if ($app_in !== '' && array_key_exists($app_in, self::ONLINE_APPS)) {
            $extra_cols['online_app'] = $app_in;
        }
        if ($extra_cols) {
            $wpdb->update($table, $extra_cols, ['id' => $booking_id], array_fill(0, count($extra_cols), '%s'), ['%d']);
        }

        // اگر این مراجع قبلاً از فانل کوییز عمومی به‌عنوان لید ثبت شده بود،
        // همین‌جا وضعیت «رزرو کرده؟» در تب لیدها به‌روزرسانی می‌شود — قبلاً
        // Leads::mark_booked() اصلاً هیچ‌جا صدا زده نمی‌شد و ستون «رزرو کرده؟»
        // همیشه خالی می‌ماند.
        $client_mobile = zdp_get_user_mobile($user_id);
        if ($client_mobile !== '') {
            $this->leads->mark_booked($client_mobile);
        }

        // ── مسیر اعتبار بسته (۱.۱۵.۰): بدون پرداخت، نوبت همین‌جا تایید می‌شود.
        if ($credit_pkg !== null) {
            do_action('zdp_package_credit_attach_booking', $ledger_id, $booking_id);
            $ref_id = $this->generate_manual_tracking_code();
            $wpdb->update($table, ['ref_id' => $ref_id], ['id' => $booking_id], ['%s'], ['%d']);
            audit_log('booking_created_with_package_credit', ['booking_id' => $booking_id, 'user_id' => $user_id, 'package_id' => (int) $credit_pkg['id']]);
            Booking_State::sync_from_legacy($booking_id, 'نوبت با اعتبار بسته ثبت شد');
            $this->notify_client_booking_confirmed($user_id, $ref_id);
            $this->notify_admin_new_booking($service_name, '0', $date, $time);
            do_action('zdp_booking_created', $booking_id, $user_id);

            return [
                'success' => true,
                'data'    => [
                    'credit_used' => true,
                    'booking_id'  => $booking_id,
                    'redirect'    => zdp_panel_url(),
                    'message'     => 'نوبت شما با اعتبار بسته ثبت و تایید شد.',
                ],
            ];
        }

        // ── مسیر کارت‌به‌کارت دستی: بدون درگاه، رزرو فوراً ثبت می‌شود و اطلاعات
        // کارت‌های تعریف‌شده در پیشخوان به مراجع نمایش داده می‌شود؛ مدیر بعداً
        // بعد از دیدن رسید، وضعیت را از تب «نوبت‌ها» به «تایید شده» تغییر می‌دهد.
        if ($payment_method === 'manual') {
            Booking_State::sync_from_legacy($booking_id, 'نوبت ثبت شد (کارت‌به‌کارت)');
            // ۱.۲۳.۱: پیامک مدیر دیگر هنگام ساخت نوبت کارت‌به‌کارت (هنوز پرداخت‌نشده) فرستاده
            // نمی‌شود؛ با رسید یا پرداخت کیف پول (on_receipt_admin_sms / on_wallet_admin_sms).
            audit_log('booking_created_manual_payment', ['booking_id' => $booking_id, 'user_id' => $user_id]);

            $cards = get_option('zdp_manual_payment_cards', []);

            // برای مسیر رزروِ صفحه‌ی اصلی (کاربر لاگین‌نشده که همین لحظه با
            // OTP وارد شد): پنل بلافاصله بعد از این ریدایرکت رندر می‌شود، ولی
            // نتیجه‌ی همین AJAX (شامل کارت‌ها) روی همان صفحه‌ی قبلی می‌ماند و
            // به پنل منتقل نمی‌شود. یک ترنزینت کوتاه‌عمر ذخیره می‌شود تا تب
            // نوبت‌های پنل، فقط برای همان بار اول، جعبه‌ی راهنمای پرداخت را
            // خودش نشان دهد. برای رزرو معمولی از داخل پنل (کاربر از قبل لاگین
            // است) هم بی‌ضرر است، چون آن مسیر خودش با جاوااسکریپت همان لحظه
            // کارت‌ها را نشان می‌دهد و هیچ‌وقت به این ترنزینت نگاه نمی‌کند.
            $hold_text = $hold_expires_at !== null ? Payment_Hold::creation_text($hold_expires_at) : '';

            set_transient('zdp_pending_payment_' . $user_id, [
                'booking_id'   => $booking_id,
                'service_name' => $service_name,
                'price'        => $price,
                'cards'        => $cards,
            ], 15 * MINUTE_IN_SECONDS);

            do_action('zdp_booking_created', $booking_id, $user_id);

            // ۱.۱۸.۰: کیف پول بله (اگر فعال) bale_wallet_url را اضافه می‌کند؛ کارت‌ها دست نمی‌خورند.
            return [
                'success' => true,
                'data'    => apply_filters('zdp_manual_payment_response', [
                    'manual_payment' => true,
                    'booking_id'     => $booking_id,
                    'cards'          => $cards,
                    'message'        => 'نوبت شما ثبت شد. لطفاً مبلغ را به یکی از کارت‌های زیر واریز کرده و رسید را برای پشتیبانی ارسال کنید.' . ($hold_text !== '' ? ' ' . $hold_text : ''),
                    'hold_expires_at' => $hold_expires_at,
                    'hold_text'       => $hold_text,
                ], $booking_id, $user_id),
            ];
        }

        $payment = $this->gateway->request_payment(
            (int) $price,
            "پرداخت نوبت {$service_name}",
            add_query_arg(['zdp_payment_callback' => $booking_id], zdp_panel_url())
        );

        if (!$payment['success']) {
            $wpdb->delete($table, ['id' => $booking_id], ['%d']);
            return ['success' => false, 'data' => ['message' => $payment['message'] ?? 'خطا در اتصال به درگاه پرداخت.']];
        }

        $wpdb->update($table, ['authority' => $payment['authority']], ['id' => $booking_id], ['%s'], ['%d']);
        audit_log('booking_payment_started', ['booking_id' => $booking_id, 'user_id' => $user_id]);
        Booking_State::sync_from_legacy($booking_id, 'نوبت ثبت شد (درگاه)');
        do_action('zdp_booking_created', $booking_id, $user_id);

        return ['success' => true, 'data' => ['redirect' => $payment['gateway_url']]];
    }

    /**
     * بازگشت از درگاه؛ روی 'init' اجرا می‌شود (نه template_redirect) تا حتی
     * قبل از رندر صفحه هم redirect نهایی انجام شود. پس از تایید/رد پرداخت،
     * همیشه با wp_safe_redirect به صفحه‌ی پنل با یک query flag تمیز هدایت
     * می‌کند (الگوی PRG) — کاربر هرگز مستقیماً روی URL callback زرین‌پال
     * باقی نمی‌ماند، پس رفرش صفحه هرگز callback را دوباره صدا نمی‌زند.
     */
    public function handle_zarinpal_callback(): void
    {
        if (!isset($_GET['zdp_payment_callback'])) {
            return;
        }

        $booking_id = (int) $_GET['zdp_payment_callback'];
        $authority  = isset($_GET['Authority']) ? sanitize_text_field(wp_unslash($_GET['Authority'])) : '';
        $status     = isset($_GET['Status']) ? sanitize_text_field(wp_unslash($_GET['Status'])) : '';

        global $wpdb;
        $table   = Installer::table('bookings');
        $booking = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d AND authority = %s", $booking_id, $authority));

        $redirect_base = zdp_panel_url();

        // ۱.۱۵.۱ — Idempotency: callback فقط روی نوبتی اثر دارد که هنوز «در انتظار
        // پرداخت» است. قبلاً باز کردن دوباره‌ی همان آدرس بازگشت (رفرش، تاریخچه‌ی
        // مرورگر، یا ساخت دستی URL با Status=NOK) نوبتِ پرداخت‌شده را «ناموفق»
        // می‌کرد و بازه را آزاد می‌کرد؛ با Status=OK هم (کد ۱۰۱ زرین‌پال) پیامک
        // تایید دوباره ارسال می‌شد. حالا هیچ تغییری روی نوبت غیرمعلق انجام نمی‌شود.
        if ($booking && $booking->status !== 'در انتظار پرداخت') {
            audit_log('booking_payment_callback_ignored', ['booking_id' => $booking_id, 'status' => (string) $booking->status]);
            $flag = in_array($booking->status, ['تایید شده', Booking_State::LEGACY_AWAITING_RECEPTION], true) ? 'success' : 'failed';
            wp_safe_redirect(add_query_arg('zdp_payment', $flag, $redirect_base));
            exit;
        }

        if (!$booking || $status !== 'OK') {
            if ($booking) {
                $n = $wpdb->query($wpdb->prepare(
                    "UPDATE $table SET status = 'ناموفق' WHERE id = %d AND status = 'در انتظار پرداخت'",
                    $booking_id
                ));
                audit_log('booking_payment_cancelled', ['booking_id' => $booking_id]);
                if ((int) $n === 1) {
                    Booking_State::sync_from_legacy($booking_id, 'پرداخت در درگاه لغو شد', 'gateway');
                }
            }
            wp_safe_redirect(add_query_arg('zdp_payment', 'failed', $redirect_base));
            exit;
        }

        $verification = $this->gateway->verify_payment($authority, (int) $booking->price);

        if ($verification['success']) {
            $this->mark_gateway_paid($booking_id, (string) $verification['ref_id']);
            wp_safe_redirect(add_query_arg('zdp_payment', 'success', $redirect_base));
        } else {
            $n = $wpdb->query($wpdb->prepare(
                "UPDATE $table SET status = 'ناموفق' WHERE id = %d AND status = 'در انتظار پرداخت'",
                $booking_id
            ));
            audit_log('booking_payment_verification_failed', ['booking_id' => $booking_id]);
            if ((int) $n === 1) {
                Booking_State::sync_from_legacy($booking_id, 'تأیید پرداخت درگاه ناموفق بود', 'gateway');
            }
            wp_safe_redirect(add_query_arg('zdp_payment', 'failed', $redirect_base));
        }

        exit;
    }

    /**
     * پرداخت درگاه تأیید شد (verify موفق). UPDATE شرطی: اگر دو callback هم‌زمان
     * برسند فقط یکی ردیف را تغییر می‌دهد و فقط همان یکی اعلان می‌فرستد.
     *
     * ۱.۱۷.۰ — پرداخت ≠ تأیید: با zdp_reception_gate (پیش‌فرض روشن) نوبت به
     * status «در انتظار بررسی» (= منتظر تأیید پذیرش) می‌رود، نه «تایید شده». پیامک
     * تأیید نوبت تا تأیید نهایی پذیرش نمی‌رود؛ مراجع در پنل/بله پیام «پرداخت
     * دریافت شد» می‌گیرد. با خاموش‌کردن گزینه، رفتار ۱.۱۶ برمی‌گردد.
     */
    public function mark_gateway_paid(int $booking_id, string $ref_id): bool
    {
        global $wpdb;
        $table   = Installer::table('bookings');
        $gate    = Booking_State::reception_gate_enabled();
        $target  = $gate ? Booking_State::LEGACY_AWAITING_RECEPTION : 'تایید شده';
        $affected = (int) $wpdb->query($wpdb->prepare(
            "UPDATE $table SET status = %s, ref_id = %s, hold_expires_at = NULL WHERE id = %d AND status = 'در انتظار پرداخت'",
            $target,
            $ref_id,
            $booking_id
        ));
        if ($affected !== 1) {
            return false;
        }
        $booking = $this->get_booking($booking_id);
        audit_log('booking_payment_verified', ['booking_id' => $booking_id, 'ref_id' => $ref_id]);
        Booking_State::apply($booking_id, ['payment_state' => Booking_State::PAY_PAID], 'پرداخت درگاه تأیید شد', ['source' => 'gateway']);
        Booking_State::sync_from_legacy($booking_id, $gate ? 'پرداخت شد؛ منتظر تأیید پذیرش' : 'پرداخت شد', 'gateway');
        if ($booking) {
            if ($gate) {
                $this->notify_client_payment_received((int) $booking->user_id, $booking_id, $ref_id);
            } else {
                $this->notify_client_booking_confirmed((int) $booking->user_id, $ref_id);
            }
            $this->notify_admin_new_booking($booking->service_name, $booking->price, $booking->booking_date, $booking->booking_time);
        }

        return true;
    }

    /** اعلان «پرداخت دریافت شد، منتظر تأیید پذیرش»: صندوق پیام پنل + بله (اگر متصل). */
    private function notify_client_payment_received(int $user_id, int $booking_id, string $ref_id): void
    {
        global $wpdb;
        $text = 'پرداخت نوبت شماره ' . $booking_id . ' دریافت شد (کد پیگیری ' . $ref_id . '). نوبت پس از تأیید نهایی پذیرش قطعی می‌شود و نتیجه به شما اطلاع داده می‌شود.';
        $wpdb->insert(Installer::table('messages'), [
            'user_id'      => $user_id,
            'message_text' => '[پذیرش] ' . $text,
            'admin_reply'  => null,
            'status'       => 'پاسخ داده شده',
            'created_at'   => now_utc(),
        ]);
        if (class_exists('Pam_Bot') && method_exists('Pam_Bot', 'notify_user')) {
            \Pam_Bot::notify_user($user_id, '💳 ' . $text);
        }
    }

    /**
     * اجرای ساعتیِ WP-Cron — نگاه کن به توضیح ثابت PENDING_PAYMENT_EXPIRE_MINUTES
     * و رجیستر شدنِ این هوک در __construct. هر نوبتِ «در انتظار پرداخت»یی که
     * بیش از این مدت از created_at آن گذشته و مراجع هرگز از درگاه برنگشته
     * (یا برگشته ولی handle_zarinpal_callback به هر دلیلی هرگز اجرا نشده،
     * مثلاً بستن مرورگر وسط راه) را 'ناموفق' می‌کند تا بازه‌ی زمانی برای
     * مراجعان دیگر دوباره آزاد شود. عمداً وضعیتِ کارت‌به‌کارتِ «در انتظار تایید
     * واریز» را دست نمی‌زند — آن مسیر تایید دستیِ ادمین دارد و مدت‌زمانش
     * طبیعتاً قابل پیش‌بینی نیست.
     */
    public function expire_stale_pending_bookings(): void
    {
        // ۱.۲۱.۰: منطق به Payment_Hold::run منتقل شد (قاعده‌ی قدیمی ۳۰ دقیقه‌ای
        // زرین‌پال برای ردیف‌های بدون مهلت + انقضای مهلت پرداخت). شرطی و idempotent.
        Payment_Hold::run();
    }

    /**
     * پیامک تاییدیه‌ی نوبت برای مراجع — از کد الگوی zdp_sms_booking_body_id.
     *
     * قبلاً نتیجه‌ی apply_filters اصلاً بررسی نمی‌شد — یعنی اگر پیامک fail
     * می‌شد (مثلاً اعتبار ملی‌پیامک تمام شده)، مراجع هیچ‌وقت نمی‌فهمید نوبتش
     * تایید شده، و هیچ‌کس هم متوجه نمی‌شد. حالا اگر ارسال ناموفق باشد، یک
     * ایمیل هشدار به ادمین می‌رود (تنها کانال پشتیبان واقعی، چون ایمیل
     * واقعی مراجع در سیستم ذخیره نمی‌شود — نگاه کن به class-cron.php).
     */
    private function notify_client_booking_confirmed(int $user_id, string $ref_id): void
    {
        // به فرم ارزیابی (Intake) خبر می‌دهد تا اگر مراجع هنوز فرم را پر نکرده، پیامک «فرم مراجع را پر کنید» برود.
        do_action('zdp_booking_confirmed_for_client', $user_id);

        $body_id = get_option('zdp_sms_booking_body_id', '');
        $mobile  = zdp_get_user_mobile($user_id);

        if (empty($body_id) || empty($mobile)) {
            return;
        }

        $sent = apply_filters('pas_send_sms', null, $mobile, $body_id, ['REF' => $ref_id]);

        if (!$sent) {
            $admin_email = get_option('admin_email');
            if ($admin_email) {
                wp_mail(
                    $admin_email,
                    'پیامک تاییدیه‌ی نوبت ارسال نشد',
                    sprintf(
                        "پیامک تاییدیه‌ی نوبت برای مراجع با شماره %s (کد پیگیری: %s) ارسال نشد.\n" .
                        "لطفاً اعتبار پنل ملی‌پیامک را بررسی کن و در صورت نیاز خودت با مراجع تماس بگیر تا از تایید نوبتش مطمئن بشه.",
                        $mobile,
                        $ref_id
                    )
                );
            }
            audit_log('booking_confirmation_sms_failed', ['user_id' => $user_id, 'ref_id' => $ref_id]);
        }
    }

    /** ۱.۲۳.۱ — رسید تازه (سایت/پنل یا ربات؛ همه از Booking_Receipts::record/record_late). */
    public function on_receipt_admin_sms(int $receipt_id, int $booking_id, int $user_id = 0, bool $late = false): void
    {
        $this->maybe_notify_admin_payment($booking_id, 'receipt');
    }

    /** ۱.۲۳.۱ — پرداخت موفق کیف پول بله برای نوبت (بسته‌ها بی‌تغییر). */
    public function on_wallet_admin_sms(string $kind, int $ref_id, int $toman = 0): void
    {
        if ($kind !== 'package') {
            $this->maybe_notify_admin_payment($ref_id, 'wallet');
        }
    }

    /**
     * پیامک مدیر برای شواهد پرداخت، فقط به‌عنوان جایگزین بله: اگر هشدار پذیرش همین رویداد
     * به دست‌کم یک گفتگو رسید، پیامک نمی‌رود. برای هر نوبت حداکثر یک پیامک در ۱۰ دقیقه.
     */
    private function maybe_notify_admin_payment(int $booking_id, string $event): void
    {
        if ($booking_id <= 0) {
            return;
        }
        if (class_exists('Pam_Staff') && \Pam_Staff::delivered($event, $booking_id) > 0) {
            return;
        }
        $key = 'zdp_admin_sms_pay_' . $booking_id;
        if (get_transient($key)) {
            return;
        }
        $booking = $this->get_booking($booking_id);
        if (!$booking) {
            return;
        }
        set_transient($key, 1, 10 * MINUTE_IN_SECONDS);
        $this->notify_admin_new_booking((string) $booking->service_name, (string) $booking->price, (string) $booking->booking_date, (string) $booking->booking_time);
        audit_log('admin_sms_payment_fallback', ['booking_id' => $booking_id, 'event' => $event]);
    }

    /** پیامک اطلاع‌رسانی نوبت جدید برای مدیر — از کد الگوی zdp_sms_admin_body_id. */
    private function notify_admin_new_booking(string $service_name, string $price, string $date, string $time): void
    {
        $body_id     = get_option('zdp_sms_admin_body_id', '');
        $admin_mobile = get_option('zdp_admin_mobile', '');

        if (empty($body_id) || empty($admin_mobile)) {
            return;
        }

        apply_filters('pas_send_sms', null, $admin_mobile, $body_id, [
            'SERVICE' => $service_name,
            'PRICE'   => $price,
            'DATE'    => Jalali::gregorian_to_jalali_string($date),
            'TIME'    => $time,
        ]);
    }

    /** لیست خدمات قابل رزرو، از تب «خدمات و پرداخت» در پیشخوان. */
    public function get_services(): array
    {
        $list = get_option('zdp_services_list', []);

        return is_array($list) ? array_values($list) : [];
    }

    /**
     * قالب‌بندی واحد قیمت (تومان) برای همه‌ی نمایش‌ها؛ فقط ارقام نگه داشته می‌شود
     * (ارقام فارسی/جداکننده هم تحمل می‌شود) تا مثلاً «1,500,000» به «1» تبدیل نشود.
     */
    public static function format_price($price): string
    {
        $digits = preg_replace('/\D+/', '', normalize_digits((string) $price));

        return number_format((float) $digits);
    }

    /**
     * [zdp_services_prices] — فهرست خدمات و قیمت‌ها از منبع واحد.
     * پارامترها: type="" | phone | online | in_person ، title="" ، cta="رزرو نوبت" ، link="".
     */
    public function render_services_prices_shortcode($atts = []): string
    {
        wp_enqueue_style('zdp-panel');

        $atts = shortcode_atts(['title' => '', 'type' => '', 'cta' => 'رزرو نوبت', 'link' => ''], (array) $atts, 'zdp_services_prices');
        $type = sanitize_key((string) $atts['type']);

        $all      = array_values(array_filter($this->get_services(), 'is_array'));
        $services = array_values(array_filter($all, static function ($s) use ($type) {
            $t = (string) ($s['type'] ?? 'both');

            return $type === '' || $t === 'both' || $t === $type;
        }));
        if (empty($services)) {
            return '';
        }

        $labels = ['both' => 'تلفنی و حضوری', 'phone' => 'تلفنی', 'online' => 'آنلاین (تصویری)', 'in_person' => 'حضوری'];
        $link   = trim((string) $atts['link']) !== '' ? (string) $atts['link'] : zdp_panel_url();
        // اثر انگشت کوتاهِ لیست فعلی: با مقدار همین صفحه مقایسه کنید تا مشخص شود
        // صفحه از کش قدیمی می‌آید یا لیست واقعاً عوض نشده است.
        $rev = substr(md5((string) wp_json_encode($all)), 0, 8);

        ob_start();
        ?>
        <section class="zdp-services-prices" dir="rtl" data-zdp-services-rev="<?php echo esc_attr($rev); ?>">
            <?php if (trim((string) $atts['title']) !== '') : ?>
                <h3 class="zdp-services-prices-title"><?php echo esc_html((string) $atts['title']); ?></h3>
            <?php endif; ?>
            <div class="zdp-services-grid">
                <?php foreach ($services as $s) :
                    $t = (string) ($s['type'] ?? 'both');
                    ?>
                    <article class="zdp-service-card">
                        <h4 class="zdp-service-name"><?php echo esc_html((string) ($s['name'] ?? '')); ?></h4>
                        <span class="zdp-service-type"><?php echo esc_html($labels[$t] ?? $labels['both']); ?></span>
                        <p class="zdp-service-price"><strong><?php echo esc_html(self::format_price($s['price'] ?? 0)); ?></strong> تومان</p>
                        <a class="zdp-service-cta" href="<?php echo esc_url($link); ?>"><?php echo esc_html((string) $atts['cta']); ?></a>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php

        return (string) ob_get_clean();
    }

    public function get_booking(int $booking_id): ?object
    {
        global $wpdb;
        $table = Installer::table('bookings');

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $booking_id));

        return $row ?: null;
    }

    /**
     * نوبتِ در-انتظار-تایید-واریزِ این کاربر (اگر باشد). تا وقتی ادمین این
     * نوبت را از تب «نوبت‌ها» تایید نکرده، پنل مراجع به‌جای جدول رزرو، همین
     * وضعیت + فرم آپلود رسید را نشان می‌دهد — نگاه کن به
     * Client_Panel::render_appointments_tab. بعد از تایید (status از
     * «در انتظار تایید واریز» خارج می‌شود)، این متد دیگر چیزی برنمی‌گرداند
     * و جدول رزرو برای نوبت بعدی دوباره ظاهر می‌شود.
     */
    public function get_pending_manual_payment_booking(int $user_id): ?object
    {
        global $wpdb;
        $table = Installer::table('bookings');

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table WHERE user_id = %d AND status = 'در انتظار تایید واریز' ORDER BY created_at DESC LIMIT 1",
            $user_id
        ));

        return $row ?: null;
    }

    /**
     * ۱.۲۱.۰ — آخرین نوبتِ این مراجع که با پایان مهلت پرداخت ناموفق شده و هنوز
     * رسید دیرهنگام برایش پذیرفته می‌شود (برای ربات/پنل وقتی نوبت منتظر رسید ندارد).
     */
    public function get_late_receipt_booking(int $user_id): ?object
    {
        global $wpdb;
        $table = Installer::table('bookings');
        $row   = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table WHERE user_id = %d AND status = 'ناموفق' AND hold_expired_at IS NOT NULL AND receipt_path = '' AND hold_expired_at >= %s AND booking_date >= %s ORDER BY hold_expired_at DESC LIMIT 1",
            $user_id,
            gmdate('Y-m-d H:i:s', time() - Payment_Hold::LATE_RECEIPT_WINDOW_HOURS * 3600),
            current_time('Y-m-d')
        ));

        return $row ?: null;
    }

    /**
     * ذخیره‌ی مسیر نسبی (نسبت به uploads/) فایل رسید آپلودشده روی یک نوبت.
     *
     * ۱.۲۱.۰: مهلت پرداخت برداشته می‌شود. رسید دیرهنگام (نوبتِ منقضی‌شده با مهلت):
     * اگر بازه هنوز آزاد باشد نوبت برمی‌گردد (late_revived)، وگرنه رسید ذخیره،
     * نوبت ناموفق می‌ماند و پذیرش باخبر می‌شود (late_slot_taken).
     *
     * @return string normal | late_revived | late_slot_taken
     */
    public function save_receipt(int $booking_id, string $relative_path, string $channel = 'site'): string
    {
        global $wpdb;
        $table = Installer::table('bookings');

        $before  = $this->get_booking($booking_id);
        $outcome = 'normal';
        if ($before && Payment_Hold::is_expired_row($before) && !Payment_Hold::clear_expired_under_lock($before)) {
            $before = $this->get_booking($booking_id); // در همین فاصله منقضی شد
        }
        if ($before && Payment_Hold::is_hold_expired_failure($before)) {
            $outcome = Payment_Hold::handle_late_receipt($before) === 'revived' ? 'late_revived' : 'late_slot_taken';
        }

        $wpdb->update(
            $table,
            ['receipt_path' => $relative_path, 'receipt_uploaded_at' => now_utc()],
            ['id' => $booking_id],
            ['%s', '%s'],
            ['%d']
        );

        audit_log('booking_receipt_uploaded', ['booking_id' => $booking_id]);

        $row = $this->get_booking($booking_id);
        if ($outcome === 'late_slot_taken') {
            // نوبت ناموفق می‌ماند؛ رسید (شواهد مالی) ثبت می‌شود تا پذیرش برگشت وجه/زمان دیگر را پیگیری کند.
            Booking_Receipts::record_late($booking_id, $row ? (int) $row->user_id : 0, $relative_path, $channel);
            if ($row) {
                Payment_Hold::notify_late_receipt_slot_taken($row);
            }

            return $outcome;
        }

        Payment_Hold::clear($booking_id);

        // ۱.۱۷.۰: هر رسید یک ردیف جدا (چند رسید برای یک پرداخت) + «منتظر تأیید پذیرش».
        Booking_Receipts::record($booking_id, $row ? (int) $row->user_id : 0, $relative_path, $channel);

        return $outcome;
    }

    /** ساخت URL کامل و قابل‌نمایش رسید از مسیر نسبی ذخیره‌شده در دیتابیس. */
    public static function receipt_url(object $booking): string
    {
        if (empty($booking->receipt_path)) {
            return '';
        }

        return Receipt_Access::url('booking', (int) $booking->id);
    }

    public function get_bookings_for_user(int $user_id): array
    {
        global $wpdb;
        $table = Installer::table('bookings');

        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE user_id = %d ORDER BY booking_date DESC, booking_time DESC",
            $user_id
        ));
    }

    /**
     * لیست ساعت‌های اشغال‌شده‌ی یک روز — برای وقتی که UI نهایی از بازه‌های
     * زمانی ثابت (مثل ۱۰:۰۰، ۱۱:۰۰...) به‌جای input آزاد time استفاده کند و
     * بخواهد ساعت‌های پر را غیرفعال نشان دهد. فعلاً به هیچ AJAX endpoint‌ای
     * وصل نیست چون فرم فعلی پنل از input آزاد time استفاده می‌کند.
     */
    public function get_booked_slots(string $date): array
    {
        global $wpdb;
        $table = Installer::table('bookings');

        return $wpdb->get_col($wpdb->prepare(
            "SELECT booking_time FROM $table WHERE booking_date = %s AND " . Payment_Hold::occupied_clause(),
            $date
        ));
    }

    /**
     * جدول بازه‌های خالی/پر برای شورت‌کد عمومی نوبت‌دهی — از امروز به مدت
     * $days روز جلوتر. ستون‌های ساعت بر اساس گسترده‌ترین بازه‌ی کاریِ
     * تعریف‌شده در بین همه‌ی روزهای هفته ساخته می‌شود (تا جدول برای هر روز
     * تعداد ستون یکسان داشته باشد)؛ روزهایی که بازه‌ی کاری کوتاه‌تر یا
     * تعطیل دارند، سلول‌های خارج از بازه‌شان را «غیرفعال» نشان می‌دهند، نه
     * این‌که کل ستون را حذف کنند.
     *
     * هر سلول یکی از این وضعیت‌هاست: 'open' (قابل‌رزرو)، 'taken' (رزروشده)،
     * 'past' (برای امروز، ساعتی که گذشته)، 'closed' (خارج از ساعت کاری/تعطیل).
     *
     * @return array{slot_times: string[], days: array<int, array<string, mixed>>}
     */
    public function get_booking_grid(int $days = self::GRID_DAYS_AHEAD, string $service_type = 'both'): array
    {
        $hours    = get_option('zdp_business_hours', self::default_business_hours());
        $blackout = get_option('zdp_blackout_dates', []);
        if (!is_array($hours)) {
            $hours = self::default_business_hours();
        }
        if (!is_array($blackout)) {
            $blackout = [];
        }
        $duration = self::SLOT_DURATION_MINUTES;

        // گسترده‌ترین بازه‌ی کاریِ تعریف‌شده در بین روزهای هفته‌ی فعال، برای
        // ساخت ستون‌های مشترک جدول.
        $earliest_start = null;
        $latest_end     = null;
        foreach ($hours as $day_conf) {
            if (empty($day_conf['enabled'])) {
                continue;
            }
            $start = (string) ($day_conf['start'] ?? '09:00');
            $end   = (string) ($day_conf['end'] ?? '21:00');
            if ($earliest_start === null || $start < $earliest_start) {
                $earliest_start = $start;
            }
            if ($latest_end === null || $end > $latest_end) {
                $latest_end = $end;
            }
        }
        if ($earliest_start === null) {
            $earliest_start = '09:00';
            $latest_end     = '21:00';
        }

        // نکته‌ی مهم (طبق توضیح صریح کارفرما): جلسه‌ی بعدی از یک عددِ رند
        // ساعت شروع می‌شود، نه بلافاصله ۴۵ دقیقه بعد از قبلی. یعنی اگر یک
        // جلسه ۹:۰۰ تا ۹:۴۵ باشد، جلسه‌ی بعدی ۱۰:۰۰ شروع می‌شود (نه ۹:۴۵) —
        // همیشه ۱۵ دقیقه فاصله‌ی بین دو جلسه. پس ستون‌های جدول روی عددهای
        // رند ساعت (HH:00) هستند، نه پشتِ‌سرهمِ every-45-minutes. اگر ساعت
        // شروع خودش رند نبود (مثلاً ۰۹:۳۰)، به ساعت رندِ بعدی گرد می‌شود.
        $start_hour = (int) explode(':', $earliest_start)[0];
        if ((int) explode(':', $earliest_start)[1] > 0) {
            $start_hour++;
        }
        $end_ts = strtotime('1970-01-01 ' . $latest_end . ':00');

        $slot_times = [];
        for ($h = $start_hour; $h <= 23; $h++) {
            $slot_start_ts = strtotime(sprintf('1970-01-01 %02d:00:00', $h));
            if ($slot_start_ts + $duration * 60 > $end_ts) {
                break;
            }
            $slot_times[] = sprintf('%02d:00', $h);
        }

        $today    = new \DateTimeImmutable('today', wp_timezone());
        $now_time = current_time('H:i');
        $days_out = [];

        for ($i = 0; $i < $days; $i++) {
            $d          = $today->modify(sprintf('+%d day', $i));
            $date_str   = $d->format('Y-m-d');
            $weekday_no = (int) $d->format('w');
            $day_conf   = $hours[$weekday_no] ?? ['enabled' => false, 'start' => '09:00', 'end' => '21:00', 'mode' => 'both'];
            $day_mode   = (string) ($day_conf['mode'] ?? 'both');

            // آیا نوع خدمتِ انتخاب‌شده اصلاً در این روز مجاز است؟ (تلفنی/آنلاین/حضوری/هردو)
            $mode_mismatch = !self::service_type_matches_day_mode($service_type, $day_mode);
            $closed_day    = in_array($date_str, $blackout, true) || empty($day_conf['enabled']) || $mode_mismatch;

            $booked = [];
            if (!$closed_day) {
                foreach ($this->get_booked_slots($date_str) as $t) {
                    $booked[] = substr((string) $t, 0, 5);
                }
            }

            $slots = [];
            foreach ($slot_times as $time) {
                if ($closed_day) {
                    $slots[$time] = 'closed';
                    continue;
                }
                if ($time < (string) $day_conf['start'] || $time >= (string) $day_conf['end']) {
                    $slots[$time] = 'closed';
                    continue;
                }
                if (self::is_within_break($day_conf, $time)) {
                    $slots[$time] = 'closed';
                    continue;
                }
                if ($i === 0 && $time <= $now_time) {
                    $slots[$time] = 'past';
                    continue;
                }
                $slots[$time] = in_array($time, $booked, true) ? 'taken' : 'open';
            }

            [$jy, $jm, $jd] = Jalali::to_jalali((int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j'));

            $mode_label = null;
            if ($day_mode === 'phone') {
                $mode_label = 'فقط تلفنی/آنلاین';
            } elseif ($day_mode === 'in_person') {
                $mode_label = 'فقط حضوری';
            }

            $days_out[] = [
                'date'         => $date_str,
                'weekday'      => Jalali::weekday_name($weekday_no),
                'jalali_day'   => $jd,
                'jalali_month' => Jalali::month_name($jm),
                'closed'       => $closed_day,
                'mode_label'   => $mode_label,
                'slots'        => $slots,
            ];
        }

        return ['slot_times' => $slot_times, 'days' => $days_out];
    }

    /**
     * شورت‌کد عمومی [zdp_booking_widget]: جدول ریسپانسیوِ روز×ساعت که هر
     * بازدیدکننده (لاگین یا نه) می‌تواند از آن یک نوبت خالی انتخاب کند. اگر
     * لاگین نباشد، بعد از انتخاب بازه، شماره موبایل + کد تایید پیامکی از او
     * گرفته می‌شود (همان مکانیزم OTP پنل)؛ بلافاصله بعد از تایید کد، خودِ
     * نوبت ثبت می‌شود (نگاه کن به create_booking_from_otp_flow) و مراجع با
     * یک ناوبری واقعی (نه AJAX) وارد پنل می‌شود تا کارت‌های پرداخت را ببیند.
     * تمام رندر HTML اینجا فقط اسکلت است؛ داده‌ی جدول با fetch از
     * zdp/v1/booking-grid توسط panel.js پر می‌شود تا جدول همیشه لحظه‌ای
     * (نه کش‌شده‌ی صفحه) باشد.
     */
    public function render_booking_widget_shortcode($atts = []): string
    {
        wp_enqueue_style('zdp-panel');
        wp_enqueue_script('zdp-panel');

        // پارامتر جدید width: طبق درخواست کارفرما، شورت‌کد روی صفحه‌ی اصلی
        // باید تمام عرض ستون محتوا را بگیرد (نه فقط ۷۶۰ پیکسل وسط‌چین
        // مثل قبل). چون همین شورت‌کد ممکن است جای دیگری (مثلاً کنار
        // متن، در یک ستون باریک‌تر) هم استفاده شود، این رفتار پیش‌فرض
        // عوض نشد — با [zdp_booking_widget width="full"] فعال می‌شود.
        $atts = shortcode_atts(['title' => 'رزرو نوبت آنلاین', 'width' => 'normal'], (array) $atts, 'zdp_booking_widget');

        if (empty($this->get_services())) {
            return '';
        }

        $full_width = strtolower(trim((string) $atts['width'])) === 'full';

        // هم‌سان‌سازی با ظاهر تب «نوبت‌ها»ی داخل پنل (نگاه کن به
        // Client_Panel::render_appointments_tab): آنجا عنوان به‌صورت یک
        // h3 ساده *بالای* کادر (داخل .zdp-card.zdp-card-form) چاپ می‌شود،
        // نه به‌عنوان عنوان تزئینیِ وسط‌چین با خط زیرش که داخل خودِ
        // .zdp-booking-widget (نگاه کن به .zdp-booking-widget-title در
        // panel.css) رندر می‌شد. قبلاً این شورت‌کد عنوان را مستقیم به
        // render_grid_widget_markup می‌داد و همان استایل تزئینی داخل کادر
        // را می‌گرفت؛ یعنی طراحی صفحه‌ی اصلی با طراحی پنل یکی نبود. حالا
        // عنوان بیرون از کادر (در همان قالب .zdp-card.zdp-card-form پنل)
        // چاپ می‌شود و '' به render_grid_widget_markup داده می‌شود تا
        // داخل کادر عنوان تکراری رندر نشود.
        ob_start();
        ?>
        <div class="zdp-card zdp-card-form">
            <?php if ($atts['title'] !== '') : ?>
                <h3><?php echo esc_html($atts['title']); ?></h3>
            <?php endif; ?>
            <?php
            // باگ رفع‌شده («فقط ۱ فیلد به‌جای ۲ فیلد نشان داده می‌شود»):
            // اینجا قبلاً is_user_logged_in() مستقیم موقع رندر HTML بررسی و
            // داخل خروجیِ قابل‌کش (data-logged-in و حذف/نمایش فیلد موبایل و
            // مرحله‌ی OTP) ثابت می‌شد. اگر یک پلاگین کش صفحه (WP Rocket/
            // LiteSpeed و مشابه) همین صفحه را یک‌بار وقتی کاربری لاگین بوده
            // کش کند، همان HTML لاگین‌شده (فقط نام، بدون موبایل/OTP) برای
            // همیشه به تمام بازدیدکننده‌های مهمان نشان داده می‌شد؛ سمت سرور
            // (handle_create_booking) واقعاً is_user_logged_in() را دوباره
            // چک می‌کرد و چون مهمان واقعاً لاگین نبود، درخواست رد می‌شد.
            // اصلاح: این اسکلت HTML همیشه با false (حالت مهمان) رندر
            // می‌شود — دقیقاً همان الگویی که [zdp_client_panel] از قبل
            // استفاده می‌کند — و وضعیت واقعیِ لاگین از طریق همان REST گرید
            // (rest_booking_grid) که panel.js صدا می‌زند تشخیص داده و بعداً
            // UI با جاوااسکریپت تنظیم می‌شود، نه موقع رندر PHP.
            echo $this->render_grid_widget_markup(false, '', '', $full_width);
            ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * بدنه‌ی مشترک جدول گرید نوبت‌دهی (روز×ساعت). این markup قبلاً فقط
     * داخل render_booking_widget_shortcode (برای صفحه‌ی اصلی سایت) وجود
     * داشت. تب «نوبت‌ها»ی داخل خودِ پنل (Client_Panel::render_appointments_tab)
     * یک فرم کاملاً جدا و قدیمی داشت — یک input[type="time"] آزاد که مراجع
     * می‌توانست هر ساعتی (حتی خارج از ساعت‌کاری/۴۵‌دقیقه‌ای/عدد رند) تایپ
     * کند؛ اعتبارسنجی سمت سرور (validate_business_hours) جلوی ثبت نهایی را
     * می‌گرفت، ولی مراجع تا لحظه‌ی خطا هیچ زمان خالی/پری نمی‌دید. یعنی
     * مراجعِ لاگین‌شده (اکثریت مراجعانِ واقعی، چون بعد از اولین نوبت همیشه
     * از طریق پنل وارد می‌شوند نه دوباره از صفحه‌ی اصلی) هیچ‌وقت جدول جدید
     * را نمی‌دید. این متد استخراج شد تا هر دو مصرف‌کننده (شورت‌کد عمومی و
     * تب پنل) از یک markup و یک فایل JS (initBookingWidget در panel.js،
     * روی سلکتور .zdp-booking-widget) استفاده کنند؛ برای پنل با
     * data-logged-in="1" رندر می‌شود که مرحله‌ی موبایل/OTP را کامل حذف
     * می‌کند و مستقیم دکمه‌ی «ثبت نهایی نوبت» را نشان می‌دهد.
     *
     * منوی انتخاب خدمت (زیربخش «خدمت مورد نظر») هم از همین‌جا برای هر دو
     * مصرف‌کننده به‌صورت گرید کارت‌های انتخابی (radiogroup) رندر می‌شود —
     * نگاه کن به CHANGELOG نسخه‌ی ۱.۹.۱۷.۰.
     *
     * @param string $title      اگر خالی باشد، هیچ h3 عنوانی چاپ نمی‌شود
     *                           (تب پنل خودش قبلاً یک h3 «رزرو نوبت جدید» دارد).
     * @param string $full_name  برای پیش‌پرکردن فیلد نام داخل پنل (از usermeta).
     * @param bool   $full_width اگر true باشد، کلاس‌ اصلاح‌کننده‌ی
     *                           .zdp-booking-widget--full اضافه می‌شود (بدون
     *                           حداکثر عرض ۷۶۰ پیکسلی، تمام عرض کانتینر
     *                           والد را پر می‌کند) — نگاه کن به panel.css.
     */
    public function render_grid_widget_markup(bool $logged_in, string $title = '', string $full_name = '', bool $full_width = false): string
    {
        $services = $this->get_services();
        $widget_class = 'zdp-booking-widget' . ($full_width ? ' zdp-booking-widget--full' : '');

        ob_start();
        ?>
        <div class="<?php echo esc_attr($widget_class); ?>" dir="rtl" data-logged-in="<?php echo $logged_in ? '1' : '0'; ?>">
            <?php if ($title !== '') : ?>
                <h3 class="zdp-booking-widget-title"><?php echo esc_html($title); ?></h3>
            <?php endif; ?>

            <?php
            // بازطراحی به یک دراپ‌داون استاندارد: ویجت شیک قبلی (دکمه+منوی
            // سفارشی روی select مخفی) هم به‌خاطر آی‌دی‌های تکراری بین دو
            // نمونه‌ی ویجت (شورت‌کد عمومی + تب پنل) درست کار نمی‌کرد، هم
            // ظاهرش طبق نظر کارفرما نامناسب بود. الان یک select معمولی و
            // کاملاً بومی مرورگر است — همان استایل استاندارد
            // .zdp-booking-widget select (نگاه کن به panel.css) را می‌گیرد،
            // هیچ منطق بازشو/بسته‌شوی جاوااسکریپتی جداگانه‌ای لازم ندارد و
            // نمی‌تواند بین نمونه‌های مختلف ویجت تداخل کند.
            ?>
            <div class="zdp-bw-field">
                <label for="zdp-bw-service">خدمت مورد نظر</label>
                <select id="zdp-bw-service">
                    <?php foreach ($services as $s) : ?>
                        <option value="<?php echo esc_attr($s['id']); ?>">
                            <?php echo esc_html($s['name'] . ' — ' . self::format_price($s['price']) . ' تومان'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php
            // ۱.۱۵.۰: «نحوه‌ی پرداخت» (تک‌جلسه / خرید بسته / اعتبار بسته) — از
            // Packages؛ اگر بسته‌ها غیرفعال باشند خروجی خالی است و ویجت مثل قبل است.
            echo apply_filters('zdp_booking_widget_payment_options', '', $services); // phpcs:ignore WordPress.Security.EscapeOutput -- داخل فیلتر escape شده.
            ?>

            <?php
            // یادداشت قوانین رزرو نوبت (طبق درخواست صریح کارفرما): مدت جلسه،
            // مسئولیت تماس تلفنی، مهلت جابه‌جایی، و محرمانگی. عمداً به‌عنوان
            // یک آرایه‌ی خطوط جداگانه نگه داشته شده (نه یک بلوک HTML خام) تا
            // هر خط از esc_html عبور کند و ویرایش/اضافه‌کردن خط جدید بعداً
            // ساده باشد.
            $bw_notice_lines = [
                ['icon' => 'clock',   'text' => 'جلسه فردی ۴۵ دقیقه و جلسه مشترک (زوج) ۹۰ دقیقه است.'],
                ['icon' => 'phone',   'text' => 'برای جلسات تلفنی، تماس رأس ساعت انتخاب‌شده از طرف مراجع برقرار می‌شود.'],
                ['icon' => 'refresh', 'text' => 'برای جابه‌جایی نوبت، حداقل تا ۲۴ ساعت قبل با پشتیبانی هماهنگ کنید.'],
                ['icon' => 'lock',    'text' => 'تمام جلسات و اطلاعات شما کاملاً محرمانه است.'],
            ];
            ?>
            <ul class="zdp-bw-notice">
                <?php foreach ($bw_notice_lines as $line) : ?>
                    <li><span class="zdp-icon-inline"><?php echo zdp_icon($line['icon'], 16); ?></span><?php echo esc_html($line['text']); ?></li>
                <?php endforeach; ?>
            </ul>

            <div class="zdp-bw-legend" id="zdp-bw-legend">
                <span class="zdp-bw-legend-chip zdp-bw-legend-open"><i class="zdp-bw-dot zdp-bw-dot-open"></i> خالی</span>
                <span class="zdp-bw-legend-chip zdp-bw-legend-taken"><i class="zdp-bw-dot zdp-bw-dot-taken"></i> رزروشده</span>
                <span class="zdp-bw-legend-chip zdp-bw-legend-closed"><i class="zdp-bw-dot zdp-bw-dot-closed"></i> گذشته</span>
            </div>

            <div class="zdp-bw-quickfilters" id="zdp-bw-quickfilters" hidden>
                <button type="button" class="zdp-bw-qf-btn" data-qf="today">امروز</button>
                <button type="button" class="zdp-bw-qf-btn" data-qf="tomorrow">فردا</button>
            </div>

            <div class="zdp-bw-grid-wrap">
                <div class="zdp-bw-grid-loading" id="zdp-bw-skeleton" role="status" aria-live="polite"></div>
                <!-- طبق درخواست کارفرما، جدول/گرید هفتگی کاملاً حذف شد؛ مراجع
                     همیشه نمای «یک‌روزه» (renderDayView در panel.js) را می‌بیند
                     و با دکمه‌های ‹ › روز قبل/بعد (یا فیلترهای سریع امروز/فردا)
                     بین روزها جابه‌جا می‌شود. -->
                <div class="zdp-bw-day-view" id="zdp-bw-day-view" hidden></div>
            </div>

            <div class="zdp-bw-confirm" id="zdp-bw-confirm" hidden>
                <p class="zdp-bw-selected-summary" id="zdp-bw-selected-summary"></p>

                <div class="zdp-bw-step" data-step="name">
                    <label for="zdp-bw-fullname">نام و نام‌خانوادگی</label>
                    <input type="text" id="zdp-bw-fullname" autocomplete="name" value="<?php echo esc_attr($full_name); ?>" placeholder="مثلاً: زهرا احمدی">

                    <?php
                    // هر دو بلوکِ «مهمان» (موبایل+OTP) و «لاگین‌شده» (دکمه‌ی
                    // مستقیم) همیشه در HTML رندر می‌شوند (نه فقط یکی بر اساس
                    // $logged_in) تا وقتی این markup برای شورت‌کد عمومی صفحه‌ی
                    // اصلی استفاده می‌شود (که همیشه با $logged_in=false صدا
                    // زده می‌شود، نگاه کن به render_booking_widget_shortcode)،
                    // جاوااسکریپت بتواند بعد از تشخیص واقعیِ وضعیت لاگین
                    // (از REST، نه از این HTML کش‌شده) بین‌شان سوییچ کند —
                    // بدون نیاز به تزریق HTML جدید. حالت hidden زیر فقط
                    // پیش‌فرضِ نمایش (قبل از پاسخ REST) را تعیین می‌کند.
                    ?>
                    <?php
                    // تغییر رفتار (طبق درخواست صریح کارفرما): مراجعِ مهمان
                    // دیگر موبایل و کد تایید را همین‌جا داخل شورت‌کد وارد
                    // نمی‌کند. بعد از انتخاب زمان + نام، با همین یک دکمه به
                    // صفحه‌ی واقعیِ ورود پنل (/panel/) هدایت می‌شود و آنجا،
                    // در همان فرم استاندارد ورودِ پنل، شماره موبایل و کد
                    // تایید را وارد می‌کند. انتخاب خدمت/تاریخ/ساعت/نام از
                    // طریق querystring همراه او می‌رود (نگاه کن به هندلر
                    // کلیک #zdp-bw-goto-panel در panel.js) و سمت پنل، بعد از تایید
                    // موفق کد، همان نوبت خودکار ثبت می‌شود (همان مکانیزم
                    // filter موجود zdp_otp_login_pending_booking که پیش‌تر
                    // هم برای رزرو لاگین‌شده استفاده می‌شد — نگاه کن به
                    // Client_Panel::render_login_form / initLoginForm).
                    ?>
                    <div class="zdp-bw-guest-fields" <?php echo $logged_in ? 'hidden' : ''; ?>>
                        <button type="button" id="zdp-bw-goto-panel" class="zdp-btn-primary">
                            <span class="zdp-btn-label">ادامه و ورود به پنل</span>
                            <span class="zdp-btn-spinner" aria-hidden="true"></span>
                        </button>
                    </div>
                    <button type="button" id="zdp-bw-book-loggedin" class="zdp-btn-primary" <?php echo $logged_in ? '' : 'hidden'; ?>>
                        <span class="zdp-btn-label">ثبت نهایی نوبت</span>
                        <span class="zdp-btn-spinner" aria-hidden="true"></span>
                    </button>
                </div>

                <p id="zdp-bw-result" role="status" aria-live="polite"></p>
            </div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * برای پیشخوان ادمین: همه‌ی نوبت‌ها به‌همراه نام و موبایل مراجع، بدون N+1.
     * $search (اختیاری) روی نام کامل (usermeta zdp_full_name)، شماره موبایل،
     * یا کد پیگیری (b.ref_id) فیلتر می‌کند — برای جدول مدیریت نوبت‌ها
     * (جست‌وجو/فیلتر).
     *
     * باگ رفع‌شده: کد پیگیری (هم ref_id واقعیِ زرین‌پال، هم کدِ DP-XXXXXX
     * ساخته‌شده برای تایید دستیِ کارت‌به‌کارت — نگاه کن به
     * generate_manual_tracking_code) در پیامکِ تاییدیه به مراجع فرستاده
     * می‌شد، ولی تا این نسخه هیچ‌جای پیشخوان قابل‌جست‌وجو نبود؛ یعنی وقتی
     * مراجع تلفنی کدش را می‌گفت، پشتیبانی هیچ راهی برای پیدا کردن نوبت با
     * همان کد نداشت. حالا ref_id هم به شرط جست‌وجو اضافه شده است.
     */
    public function get_all_bookings_with_client_names(int $limit = 100, string $search = ''): array
    {
        global $wpdb;
        $table      = Installer::table('bookings');
        $users_meta = $wpdb->usermeta;

        // اولویت با cellphone (کلید مشترک اکوسیستم)؛ اگر روی یک کاربرِ قدیمی
        // هنوز ست نشده، از zdp_mobile به‌عنوان fallback استفاده می‌شود.
        $sql = "SELECT b.*, COALESCE(um_c.meta_value, um_z.meta_value) AS mobile, um_name.meta_value AS full_name
             FROM $table b
             LEFT JOIN $users_meta um_c ON um_c.user_id = b.user_id AND um_c.meta_key = 'cellphone'
             LEFT JOIN $users_meta um_z ON um_z.user_id = b.user_id AND um_z.meta_key = 'zdp_mobile'
             LEFT JOIN $users_meta um_name ON um_name.user_id = b.user_id AND um_name.meta_key = 'zdp_full_name'";

        $params = [];
        if ($search !== '') {
            $sql     .= " WHERE um_name.meta_value LIKE %s OR um_c.meta_value LIKE %s OR um_z.meta_value LIKE %s OR b.ref_id LIKE %s";
            $like     = '%' . $wpdb->esc_like($search) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql     .= " ORDER BY b.created_at DESC LIMIT %d";
        $params[] = $limit;

        return $wpdb->get_results($wpdb->prepare($sql, ...$params));
    }

    /** آخرین دلیل رد تغییر وضعیت (برای پیام پیشخوان). */
    private string $last_status_error = '';

    public function last_status_error(): string
    {
        return $this->last_status_error;
    }

    /**
     * ۱.۱۶.۱: پیش از نوشتن وضعیت، افزونه‌های هم‌خانواده (Packages) می‌توانند
     * تغییر را رد کنند — مثلاً برگرداندن نوبتِ لغوشده‌ی اعتباری وقتی بسته دیگر
     * اعتبار ندارد. فیلتر رشته‌ی خالی (مجاز) یا متن خطا برمی‌گرداند.
     */
    private function status_change_vetoed(int $booking_id, string $old_status, string $new_status): bool
    {
        $this->last_status_error = '';
        if ($old_status === $new_status) {
            return false;
        }
        $error = (string) apply_filters('zdp_booking_status_change_error', '', $booking_id, $old_status, $new_status);
        if ($error === '') {
            return false;
        }
        $this->last_status_error = $error;
        audit_log('booking_status_change_refused', ['booking_id' => $booking_id, 'from' => $old_status, 'to' => $new_status, 'reason' => $error]);

        return true;
    }

    /** @return bool false اگر تغییر رد شد یا نوشتن ناموفق بود (دلیل: last_status_error()). */
    public function update_status(int $booking_id, string $status): bool
    {
        global $wpdb;
        $table      = Installer::table('bookings');
        $old_status = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM $table WHERE id = %d", $booking_id));
        if ($this->status_change_vetoed($booking_id, $old_status, $status)) {
            return false;
        }
        $written = $wpdb->update($table, ['status' => $status], ['id' => $booking_id], ['%s'], ['%d']);
        if ($written === false) {
            // اعتباری که فیلتر بالا برای این تغییر کسر کرده بود برگردد.
            do_action('zdp_booking_status_change_failed', $booking_id, $old_status, $status);
            $this->last_status_error = 'ذخیره‌ی وضعیت نوبت ناموفق بود.';
            return false;
        }
        audit_log('booking_status_changed_by_admin', ['booking_id' => $booking_id, 'status' => $status]);

        // ۱.۱۵.۰: بازگشت/کسر اعتبار بسته هنگام لغو یا برگرداندن لغو (Packages).
        do_action('zdp_booking_status_changed', $booking_id, $old_status, $status);

        // اگر مدیر یک نوبت کارت‌به‌کارت را دستی «تایید شده» کرد، همان پیامک
        // تاییدیه‌ای که در مسیر زرین‌پال خودکار ارسال می‌شود، اینجا هم می‌رود
        // تا مراجع بی‌خبر نماند.
        //
        // باگ رفع‌شده («کد رهگیری تولید نمی‌شود»): ستون ref_id فقط در مسیر
        // خودکار زرین‌پال (بعد از verify_payment) پر می‌شد. برای تایید دستیِ
        // کارت‌به‌کارت، ref_id هیچ‌وقت مقداردهی نمی‌شد و اینجا قبلاً به‌جای آن
        // یک خط‌تیره‌ی ثابت ('—') در پیامک مراجع می‌رفت — یعنی مراجع هیچ‌وقت
        // کد پیگیری واقعی دریافت نمی‌کرد. حالا اگر ref_id هنوز خالی باشد، یک
        // کد پیگیری منحصربه‌فرد همین‌جا ساخته و در دیتابیس ذخیره می‌شود، دقیقاً
        // مثل ref_id واقعی زرین‌پال، پیش از ارسال پیامک.
        if ($status === 'تایید شده') {
            $booking = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $booking_id));
            if ($booking) {
                $ref_id = (string) $booking->ref_id;
                if ($ref_id === '') {
                    $ref_id = $this->generate_manual_tracking_code();
                    $wpdb->update($table, ['ref_id' => $ref_id], ['id' => $booking_id], ['%s'], ['%d']);
                    audit_log('booking_manual_ref_id_generated', ['booking_id' => $booking_id, 'ref_id' => $ref_id]);
                }
                $this->notify_client_booking_confirmed((int) $booking->user_id, $ref_id);
            }
        }

        return true;
    }

    /** کانال‌های مجاز برای «نحوه‌ی رزرو» نوبت‌های ثبت‌شده توسط درمانگر. */
    public const MANUAL_SOURCES = ['phone' => 'تلفنی', 'whatsapp' => 'واتساپ', 'instagram' => 'اینستاگرام', 'in_person' => 'حضوری', 'other' => 'سایر'];

    /**
     * همان MANUAL_SOURCES به‌علاوه‌ی «سایت» — برای جایی که نوبت‌های خودِ سایت
     * (رزرو مستقیم توسط مراجع) هم باید کنار نوبت‌های دستی نمایش/ویرایش شوند
     * (جدول مدیریت نوبت‌ها). فرم «ثبت نوبت جدید» عمداً فقط از MANUAL_SOURCES
     * استفاده می‌کند چون درمانگر هیچ‌وقت یک نوبت دستی را «سایت» علامت نمی‌زند.
     */
    public const ALL_SOURCES = ['site' => 'سایت', 'bale' => 'ربات بله', 'telegram' => 'ربات تلگرام'] + self::MANUAL_SOURCES;

    /** ۱.۲۲.۰ — برنامه‌ی تماس جلسه‌ی آنلاین که مراجع در ربات انتخاب می‌کند. */
    public const ONLINE_APPS = ['bale' => 'بله', 'whatsapp' => 'واتساپ'];

    /** ۱.۲۲.۰ — جابه‌جایی توسط خود مراجع: حداقل فاصله تا جلسه و سقف دفعات برای هر نوبت. */
    public const RESCHEDULE_MIN_HOURS = 24;
    public const RESCHEDULE_MAX       = 1;

    /** انواع مجاز جلسه برای نوبت دستی. */
    public const SESSION_TYPES = ['in_person' => 'حضوری', 'online' => 'آنلاین', 'phone' => 'تلفنی'];

    /** وضعیت‌های مجاز نوبت‌های دستی (علاوه بر وضعیت‌های مسیر پرداخت آنلاین). */
    public const MANUAL_STATUSES = ['فعال', 'لغو شده', 'انجام شده', 'عدم حضور'];

    /**
     * ثبت نوبتی که خارج از سایت رزرو شده (تلفنی، واتساپ، اینستاگرام، حضوری)
     * و درمانگر خودش آن را در پیشخوان وارد می‌کند. برخلاف create_booking_internal
     * این مسیر هیچ درگاه پرداخت/قفل هم‌زمانی ندارد — درمانگر خودش مسئول عدم
     * تداخل زمانی است، اما برای جلوگیری از خطای ساده یک هشدار نرم (نه رد
     * قطعی) در صورت تداخل با نوبت فعال دیگری برگردانده می‌شود.
     *
     * @return array{success: bool, data: array<string, mixed>}
     */
    public function create_manual_booking(array $data): array
    {
        $full_name = sanitize_text_field((string) ($data['full_name'] ?? ''));
        $mobile    = to_local_format(sanitize_text_field((string) ($data['mobile'] ?? '')));
        $date      = sanitize_text_field((string) ($data['booking_date'] ?? ''));
        $time      = sanitize_text_field((string) ($data['booking_time'] ?? ''));
        $session   = sanitize_text_field((string) ($data['session_type'] ?? ''));
        $source    = sanitize_text_field((string) ($data['booking_source'] ?? 'other'));
        $note      = sanitize_textarea_field((string) ($data['therapist_note'] ?? ''));

        if (mb_strlen($full_name) < 2) {
            return ['success' => false, 'data' => ['message' => 'لطفاً نام و نام‌خانوادگی مراجع را وارد کنید.']];
        }
        if (!is_valid_mobile($mobile)) {
            return ['success' => false, 'data' => ['message' => 'شماره موبایل معتبر نیست.']];
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm) || !checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])
            || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return ['success' => false, 'data' => ['message' => 'تاریخ یا ساعت جلسه نامعتبر است.']];
        }
        if (!array_key_exists($session, self::SESSION_TYPES)) {
            return ['success' => false, 'data' => ['message' => 'نوع جلسه نامعتبر است.']];
        }
        if (!array_key_exists($source, self::MANUAL_SOURCES)) {
            $source = 'other';
        }

        $user_id = zdp_find_or_create_user_by_mobile($mobile);
        if (is_wp_error($user_id)) {
            return ['success' => false, 'data' => ['message' => 'ساخت/یافتن پرونده‌ی مراجع ناموفق بود: ' . $user_id->get_error_message()]];
        }

        update_user_meta($user_id, 'zdp_full_name', $full_name);
        zdp_set_user_mobile($user_id, $mobile);

        global $wpdb;
        $table = Installer::table('bookings');

        $conflict = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE booking_date = %s AND booking_time = %s AND " . Payment_Hold::occupied_clause(),
            $date,
            $time
        ));

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT INTO $table
             (user_id, service_name, price, booking_date, booking_time, status, booking_source, session_type, therapist_note, created_at)
             VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
            $user_id,
            self::SESSION_TYPES[$session] . ' (ثبت دستی)',
            '0',
            $date,
            $time,
            'فعال',
            $source,
            $session,
            $note,
            now_utc()
        ));

        if ($inserted === false) {
            return ['success' => false, 'data' => ['message' => 'خطا در ثبت نوبت.']];
        }

        $booking_id = (int) $wpdb->insert_id;
        audit_log('manual_booking_created', ['booking_id' => $booking_id, 'user_id' => $user_id, 'source' => $source]);
        Booking_State::sync_from_legacy($booking_id, 'نوبت دستی در پیشخوان ثبت شد');

        $message = 'نوبت با موفقیت ثبت شد.';
        if ($conflict > 0) {
            $message .= ' توجه: در همین بازه‌ی زمانی، نوبت فعال دیگری هم ثبت شده بود — لطفاً بررسی کنید.';
        }

        return ['success' => true, 'data' => ['message' => $message, 'booking_id' => $booking_id]];
    }

    /**
     * ویرایش نوبت توسط درمانگر: تاریخ/ساعت/نوع جلسه/نحوه‌ی رزرو/یادداشت/وضعیت.
     * فقط فیلدهای ارسال‌شده در $fields به‌روزرسانی می‌شوند. اگر تاریخ یا ساعت
     * تغییر کند، reminder_sent_at پاک می‌شود تا اگر جلسه‌ی جابه‌جاشده هنوز در
     * آینده باشد، یادآوری برایش دوباره ارسال شود.
     */
    public function update_booking_fields(int $booking_id, array $fields): bool
    {
        global $wpdb;
        $table = Installer::table('bookings');

        $data   = [];
        $format = [];

        if (isset($fields['booking_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $fields['booking_date'])) {
            $data['booking_date'] = $fields['booking_date'];
            $format[]              = '%s';
        }
        if (isset($fields['booking_time']) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $fields['booking_time'])) {
            $data['booking_time'] = $fields['booking_time'];
            $format[]              = '%s';
        }
        if (isset($fields['session_type']) && array_key_exists($fields['session_type'], self::SESSION_TYPES)) {
            $data['session_type'] = $fields['session_type'];
            $format[]              = '%s';
        }
        if (isset($fields['booking_source']) && array_key_exists($fields['booking_source'], self::ALL_SOURCES)) {
            $data['booking_source'] = $fields['booking_source'];
            $format[]                = '%s';
        }
        if (isset($fields['therapist_note'])) {
            $data['therapist_note'] = sanitize_textarea_field((string) $fields['therapist_note']);
            $format[]                = '%s';
        }
        if (isset($fields['status'])) {
            $data['status'] = sanitize_text_field((string) $fields['status']);
            $format[]        = '%s';
        }

        if (empty($data)) {
            return false;
        }

        if (isset($data['booking_date']) || isset($data['booking_time'])) {
            // wpdb->update مقدار null را صرف‌نظر از placeholder فرمت، به‌درستی
            // به‌صورت SQL NULL می‌نویسد؛ پس همان '%s' هم برای این ستون کافی است.
            $data['reminder_sent_at'] = null;
            $format[]                  = '%s';
        }

        $old_status = isset($data['status'])
            ? (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM $table WHERE id = %d", $booking_id))
            : '';

        $this->last_status_error = '';
        if (isset($data['status']) && $this->status_change_vetoed($booking_id, $old_status, (string) $data['status'])) {
            // ۱.۱۶.۱: وضعیت رد شد؛ بقیه‌ی فیلدها ذخیره می‌شوند.
            $error = $this->last_status_error;
            $i     = array_search('status', array_keys($data), true);
            unset($data['status']);
            array_splice($format, (int) $i, 1);
            if (empty($data)) {
                return false;
            }
            $updated = $wpdb->update($table, $data, ['id' => $booking_id], $format, ['%d']);
            $this->last_status_error = $error;
            if ($updated !== false) {
                audit_log('booking_edited_by_therapist', ['booking_id' => $booking_id, 'fields' => array_keys($data)]);
            }
            return false;
        }

        $updated = $wpdb->update($table, $data, ['id' => $booking_id], $format, ['%d']);
        if ($updated === false && isset($data['status'])) {
            do_action('zdp_booking_status_change_failed', $booking_id, $old_status, (string) $data['status']);
        }
        if ($updated !== false) {
            audit_log('booking_edited_by_therapist', ['booking_id' => $booking_id, 'fields' => array_keys($data)]);
            if (isset($data['status'])) {
                do_action('zdp_booking_status_changed', $booking_id, $old_status, (string) $data['status']);
            }
        }

        return $updated !== false;
    }

    /**
     * نوبت‌های فعالی که ساعت جلسه‌شان در بازه‌ی «الان تا X ساعت دیگر» است و
     * هنوز یادآوری برایشان ارسال نشده — برای کرون یادآوری خودکار. مقایسه بر
     * اساس وقت محلی سایت (wp_timezone) انجام می‌شود چون booking_date/time
     * ساعت واقعی جلسه به وقت کلینیک است، نه UTC.
     */
    public function get_bookings_needing_reminder(int $hours_before): array
    {
        global $wpdb;
        $table = Installer::table('bookings');

        $now    = new \DateTimeImmutable('now', wp_timezone());
        $window = $now->modify(sprintf('+%d hours', max(1, $hours_before)));

        // مقایسهٔ دقیق در PHP انجام می‌شود و در SQL فقط بازهٔ روزانه فیلتر
        // می‌شود. دلیل: TIMESTAMP(booking_date, booking_time) مخصوص MySQL
        // است و در SQLite (محیط آزمون) خطا می‌دهد؛ نتیجه‌اش صفر ردیف بود که
        // یعنی هیچ یادآوری‌ای ارسال نمی‌شد، بدون هیچ خطای دیده‌شدنی.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table
             WHERE status IN ('فعال', 'تایید شده')
               AND reminder_sent_at IS NULL
               AND booking_date BETWEEN %s AND %s",
            $now->format('Y-m-d'),
            $window->format('Y-m-d')
        ));

        $due = [];
        foreach ($rows as $row) {
            $time = substr((string) $row->booking_time, 0, 8);
            if (strlen($time) === 5) {
                $time .= ':00';
            }

            $slot = \DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $row->booking_date . ' ' . $time,
                wp_timezone()
            );

            if ($slot && $slot >= $now && $slot <= $window) {
                $due[] = $row;
            }
        }

        return $due;
    }

    public function mark_reminder_sent(int $booking_id): void
    {
        global $wpdb;
        $wpdb->update(Installer::table('bookings'), ['reminder_sent_at' => now_utc()], ['id' => $booking_id], ['%s'], ['%d']);
    }

    /**
     * حذف کامل یک نوبت. برخلاف تغییر وضعیت به «لغو شده» (که رکورد را برای
     * تاریخچه/لاگ نگه می‌دارد)، این متد ردیف را کاملاً از دیتابیس پاک می‌کند —
     * برای مواردی مثل نوبتِ دستیِ اشتباه‌ثبت‌شده که اصلاً نباید در گزارش‌ها
     * بماند. توصیه: برای نوبت‌های واقعی که فقط لغو شده‌اند، ترجیحاً از تغییر
     * وضعیت استفاده شود، نه حذف؛ حذف بیشتر برای پاک‌سازی خطای ورود داده است.
     */
    public function delete_booking(int $booking_id): bool
    {
        global $wpdb;
        $row     = $this->get_booking($booking_id);
        $deleted = $wpdb->delete(Installer::table('bookings'), ['id' => $booking_id], ['%d']);
        if ($deleted) {
            audit_log('booking_deleted_by_therapist', ['booking_id' => $booking_id]);
            if ($row) {
                // ۱.۱۵.۰: اگر نوبت با اعتبار بسته ثبت شده بود، طبق همان قانون لغو برگردد.
                do_action('zdp_booking_deleted', $row);
            }
        }

        return (bool) $deleted;
    }

    // ───────────────────── ۱.۲۲.۰ — بازوی بله: جابه‌جایی، یادآوری، نظرسنجی ─────────────────────

    /** خدمتِ همان نوبت از روی نام (نوبت فقط service_name دارد)؛ null اگر دیگر تعریف نیست. */
    public function service_for_booking(object $b): ?array
    {
        $name = (string) ($b->service_name ?? '');
        foreach ($this->get_services() as $s) {
            if (is_array($s) && (string) ($s['name'] ?? '') === $name) {
                return $s;
            }
        }

        return null;
    }

    /** نوع خدمت نوبت برای جدول بازه‌ها؛ اگر خدمت پیدا نشود از session_type یا 'both'. */
    public function service_type_for_booking(object $b): string
    {
        $s = $this->service_for_booking($b);
        if ($s !== null && !empty($s['type'])) {
            return (string) $s['type'];
        }
        $st = (string) ($b->session_type ?? '');

        return in_array($st, ['phone', 'online', 'in_person'], true) ? $st : 'both';
    }

    /** خدمت «آنلاین» (تماس تصویری/پیام‌رسان): نوع online، یا تلفنی که نامش «آنلاین» دارد. */
    public static function is_online_service(array $service): bool
    {
        $type = (string) ($service['type'] ?? '');

        return $type === 'online' || ($type === 'phone' && str_contains((string) ($service['name'] ?? ''), 'آنلاین'));
    }

    /** جلسه‌ی غیرحضوری (آنلاین/تلفنی) — برای متن یادآوری «کلینیک تماس می‌گیرد». */
    public function is_remote_booking(object $b): bool
    {
        if ((string) ($b->online_app ?? '') !== '') {
            return true;
        }
        if (in_array((string) ($b->session_type ?? ''), ['online', 'phone'], true)) {
            return true;
        }

        return self::is_remote_service_type($this->service_type_for_booking($b));
    }

    /** زمان شروع جلسه (به وقت کلینیک) به‌صورت timestamp. */
    public static function session_ts(object $b): int
    {
        $time = substr((string) ($b->booking_time ?? ''), 0, 5);
        $dt   = \DateTimeImmutable::createFromFormat('Y-m-d H:i', (string) ($b->booking_date ?? '') . ' ' . $time, wp_timezone());

        return $dt ? $dt->getTimestamp() : 0;
    }

    /**
     * آیا مراجع خودش (از ربات) می‌تواند این نوبت را جابه‌جا کند؟
     *
     * @return string ok | state (نوبت تأییدشده/منتظر تأیید نیست) | too_late (کمتر از ۲۴ ساعت) | used (یک‌بار جابه‌جا شده)
     */
    public static function reschedule_eligibility(object $b, ?int $now = null): string
    {
        $state = (string) ($b->booking_state ?? '');
        if (!in_array($state, [Booking_State::CONFIRMED, Booking_State::AWAITING_RECEPTION], true)) {
            return 'state';
        }
        if ((int) ($b->reschedule_count ?? 0) >= self::RESCHEDULE_MAX) {
            return 'used';
        }
        $ts = self::session_ts($b);
        if ($ts <= 0 || $ts - ($now ?? time()) <= self::RESCHEDULE_MIN_HOURS * HOUR_IN_SECONDS) {
            return 'too_late';
        }

        return 'ok';
    }

    /** بازه‌های آزاد (open) جدول رزرو برای همان نوع خدمت این نوبت: [date => [time, …]]. */
    public function reschedule_open_slots(object $b, int $days = self::GRID_DAYS_AHEAD): array
    {
        $grid = $this->get_booking_grid($days, $this->service_type_for_booking($b));
        $out  = [];
        foreach ((array) ($grid['days'] ?? []) as $day) {
            if (!empty($day['closed'])) {
                continue;
            }
            foreach ((array) ($day['slots'] ?? []) as $time => $state) {
                if ($state === 'open') {
                    $out[(string) $day['date']][] = (string) $time;
                }
            }
        }

        return $out;
    }

    /**
     * جابه‌جایی نوبت توسط خود مراجع (۱.۲۲.۰): فقط یک‌بار، فقط بیش از ۲۴ ساعت پیش از
     * جلسه، فقط به بازه‌ی آزاد جدول رزرو برای همان خدمت، زیر همان قفل GET_LOCK ثبت نوبت.
     * قیمت، پرداخت، رسیدها و حالت نوبت دست نمی‌خورند؛ بازه‌ی قبلی خودبه‌خود آزاد می‌شود.
     * لغو توسط مراجع وجود ندارد.
     *
     * @return array{success: bool, message: string}
     */
    public function reschedule_booking(int $booking_id, int $user_id, string $date, string $time): array
    {
        $b = $this->get_booking($booking_id);
        if (!$b || (int) $b->user_id !== $user_id || $user_id <= 0) {
            return ['success' => false, 'message' => 'نوبت پیدا نشد.'];
        }
        $why = self::reschedule_eligibility($b);
        if ($why === 'used') {
            return ['success' => false, 'message' => 'این نوبت یک‌بار جابه‌جا شده است. برای تغییر دوباره با پذیرش تماس بگیرید.'];
        }
        if ($why === 'too_late') {
            return ['success' => false, 'message' => 'کمتر از ۲۴ ساعت به جلسه مانده است. برای جابه‌جایی با پذیرش تماس بگیرید.'];
        }
        if ($why !== 'ok') {
            return ['success' => false, 'message' => 'این نوبت قابل جابه‌جایی نیست.'];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^([01]\d|2[0-3]):00$/', $time)) {
            return ['success' => false, 'message' => 'زمان انتخاب‌شده معتبر نیست.'];
        }
        $old_date = (string) $b->booking_date;
        $old_time = substr((string) $b->booking_time, 0, 5);
        if ($date === $old_date && $time === $old_time) {
            return ['success' => false, 'message' => 'این همان زمان فعلی نوبت است.'];
        }
        // فقط بازه‌ای که همین حالا در جدول رزرو همان خدمت «آزاد» است (ساعت کاری، تعطیلی، گذشته، پر).
        $open = $this->reschedule_open_slots($b);
        if (!in_array($time, $open[$date] ?? [], true)) {
            return ['success' => false, 'message' => 'این زمان دیگر آزاد نیست. لطفاً زمان دیگری انتخاب کنید.'];
        }

        global $wpdb;
        $table     = Installer::table('bookings');
        $lock_name = 'zdp_slot_' . md5($date . '_' . $time);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name)) !== 1) {
            return ['success' => false, 'message' => 'سیستم موقتاً شلوغ است، لطفاً چند ثانیه دیگر دوباره تلاش کنید.'];
        }
        $freed = [];
        try {
            $freed = Payment_Hold::expire_due_in_slot($date, $time);
            $taken = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $table WHERE booking_date = %s AND booking_time = %s AND id <> %d AND " . Payment_Hold::occupied_clause(),
                $date,
                $time,
                $booking_id
            ));
            if ($taken > 0) {
                return ['success' => false, 'message' => 'این بازه‌ی زمانی هم‌اکنون توسط مراجع دیگری رزرو شد. لطفاً زمان دیگری انتخاب کنید.'];
            }
            $n = (int) $wpdb->query($wpdb->prepare(
                "UPDATE $table SET booking_date = %s, booking_time = %s, reschedule_count = reschedule_count + 1,
                    reminder_sent_at = NULL, bale_reminder_24h_at = NULL, bale_reminder_2h_at = NULL
                 WHERE id = %d AND user_id = %d AND reschedule_count < %d AND booking_date = %s AND booking_time = %s",
                $date,
                $time,
                $booking_id,
                $user_id,
                self::RESCHEDULE_MAX,
                $old_date,
                (string) $b->booking_time
            ));
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            foreach ($freed as $freed_id) {
                Payment_Hold::notify_expired((int) $freed_id);
            }
        }
        if ($n !== 1) {
            return ['success' => false, 'message' => 'این نوبت هم‌زمان تغییر کرد. لطفاً «نوبت‌های من» را دوباره باز کنید.'];
        }

        Booking_State::log_note($booking_id, 'جابه‌جایی توسط مراجع از ' . $old_date . ' ' . $old_time . ' به ' . $date . ' ' . $time, 'client', $user_id);
        audit_log('booking_rescheduled_by_client', ['booking_id' => $booking_id, 'user_id' => $user_id]);
        do_action('zdp_booking_rescheduled', $booking_id, $old_date, $old_time, $date, $time);

        return ['success' => true, 'message' => 'نوبت جابه‌جا شد.'];
    }

    /** ستون‌های «یک‌بار» ۱.۲۲.۰ که فقط با UPDATE شرطی پر می‌شوند. */
    private const ONCE_COLUMNS = ['bale_reminder_24h_at', 'bale_reminder_2h_at', 'survey_sent_at', 'survey_done_at'];

    /** پرکردن اتمیک یک ستون «یک‌بار»؛ true فقط برای اولین فراخوان (idempotent). */
    public function claim_once(int $booking_id, string $column): bool
    {
        if (!in_array($column, self::ONCE_COLUMNS, true)) {
            return false;
        }
        global $wpdb;
        $table = Installer::table('bookings');

        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE $table SET $column = %s WHERE id = %d AND $column IS NULL",
            now_utc(),
            $booking_id
        )) === 1;
    }

    /** نوبت‌های تأییدشده‌ای که جلسه‌شان در ۲۴ ساعت آینده است و هنوز یکی از دو یادآوری بله را نگرفته‌اند. */
    public function get_bookings_for_bale_reminders(?int $now = null): array
    {
        global $wpdb;
        $table = Installer::table('bookings');
        $now   = $now ?? time();
        $tz    = wp_timezone();
        $from  = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y-m-d');
        $to    = (new \DateTimeImmutable('@' . ($now + 25 * HOUR_IN_SECONDS)))->setTimezone($tz)->format('Y-m-d');

        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table
             WHERE (booking_state = %s OR (booking_state IS NULL AND status IN ('فعال', 'تایید شده')))
               AND (bale_reminder_24h_at IS NULL OR bale_reminder_2h_at IS NULL)
               AND booking_date BETWEEN %s AND %s",
            Booking_State::CONFIRMED,
            $from,
            $to
        ));

        return array_values(array_filter($rows, static function ($r) use ($now) {
            $ts = self::session_ts($r);

            return $ts > $now && $ts - $now <= 24 * HOUR_IN_SECONDS;
        }));
    }

    /**
     * کد پیگیریِ نوبت‌های تایید دستی (کارت‌به‌کارت) — چون این پرداخت‌ها از
     * هیچ درگاهی عبور نمی‌کنند، شماره‌ی تراکنش واقعی وجود ندارد؛ این کد فقط
     * برای این است که مراجع (و پشتیبانی) یک مرجع کوتاه و قابل‌جست‌وجو برای
     * پیگیری نوبت داشته باشند، نه یک شناسه‌ی امنیتی. فرمت: «DP-» + ۶ کاراکتر
     * حروف‌بزرگ/عدد (چیزی که تلفنی/پیامکی راحت خوانده و گفته شود).
     */
    private function generate_manual_tracking_code(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // بدون حروف/ارقام مشابه (O/0، I/1)
        $code     = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= $alphabet[wp_rand(0, strlen($alphabet) - 1)];
        }

        return 'DP-' . $code;
    }
}
