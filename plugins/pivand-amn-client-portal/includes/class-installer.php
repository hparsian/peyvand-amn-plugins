<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

final class Installer
{
    public static function table(string $name): string
    {
        global $wpdb;

        return $wpdb->prefix . 'zdp_' . $name;
    }

    /**
     * ساخت/آپدیت جداول با dbDelta. نکته‌ی حیاتی dbDelta: دقیقاً دو فاصله بعد
     * از PRIMARY KEY، هر ستون در خط خودش، و بدون کاما اضافه در انتهای آخرین
     * ستون — در غیر این صورت dbDelta به‌صورت خاموش تغییرات را اعمال نمی‌کند
     * (این دقیقاً همان باگ فاصله‌گذاری بود که در pivand-amn-login رفع شد).
     */
    public static function create_or_upgrade_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();

        $bookings = self::table('bookings');
        dbDelta("CREATE TABLE $bookings (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            service_name varchar(255) NOT NULL DEFAULT '',
            price varchar(100) NOT NULL DEFAULT '',
            booking_date date NOT NULL,
            booking_time varchar(20) NOT NULL DEFAULT '',
            status varchar(50) NOT NULL DEFAULT 'در انتظار بررسی',
            authority varchar(100) NOT NULL DEFAULT '',
            ref_id varchar(100) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            booking_source varchar(30) NOT NULL DEFAULT 'site',
            session_type varchar(20) NOT NULL DEFAULT '',
            therapist_note text NULL,
            reminder_sent_at datetime NULL DEFAULT NULL,
            receipt_path varchar(255) NOT NULL DEFAULT '',
            receipt_uploaded_at datetime NULL DEFAULT NULL,
            booking_state varchar(32) NULL DEFAULT NULL,
            payment_state varchar(32) NULL DEFAULT NULL,
            hold_expires_at datetime NULL DEFAULT NULL,
            hold_reminder_sent_at datetime NULL DEFAULT NULL,
            hold_expired_at datetime NULL DEFAULT NULL,
            reschedule_count int(11) NOT NULL DEFAULT 0,
            online_app varchar(20) NOT NULL DEFAULT '',
            bale_reminder_24h_at datetime NULL DEFAULT NULL,
            bale_reminder_2h_at datetime NULL DEFAULT NULL,
            survey_sent_at datetime NULL DEFAULT NULL,
            survey_done_at datetime NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY booking_slot (booking_date,booking_time),
            KEY booking_state (booking_state),
            KEY hold_expires_at (hold_expires_at)
        ) $charset_collate;");

        // اگر از نسخه‌ای که uniq_slot را به‌عنوان UNIQUE KEY داشت آپگرید شده،
        // آن ایندکس را حذف کن. آن قید یک باگ جدی داشت: چون هیچ نوبت لغو/ناموفقی
        // هیچ‌وقت از جدول حذف نمی‌شود (فقط status تغییر می‌کند)، همان
        // UNIQUE(booking_date, booking_time) باعث می‌شد یک بازه‌ی زمانی که
        // پرداختش یک‌بار شکست خورده، برای همیشه غیرقابل‌رزرو بماند — حتی برای
        // مراجع دیگر. dbDelta ایندکس‌های اضافی را خودش حذف نمی‌کند، پس دستی
        // چک و DROP می‌شود. کنترل هم‌زمانی حالا با یک named lock در سطح
        // اپلیکیشن انجام می‌شود (نگاه کنید به Booking::handle_create_booking).
        $existing_index = $wpdb->get_row("SHOW INDEX FROM $bookings WHERE Key_name = 'uniq_slot'");
        if ($existing_index) {
            $wpdb->query("ALTER TABLE $bookings DROP INDEX uniq_slot");
        }

        $messages = self::table('messages');
        dbDelta("CREATE TABLE $messages (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            message_text text NOT NULL,
            admin_reply text NULL,
            status varchar(50) NOT NULL DEFAULT 'خوانده نشده',
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            replied_by bigint(20) unsigned NOT NULL DEFAULT 0,
            replied_at datetime NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id)
        ) $charset_collate;");

        $surveys = self::table('surveys');
        dbDelta("CREATE TABLE $surveys (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            q1 text NOT NULL,
            q2 text NOT NULL,
            q3 text NOT NULL,
            suggestions text NULL,
            rating tinyint(1) unsigned NULL DEFAULT NULL,
            extra_answers longtext NULL,
            consent tinyint(1) NOT NULL DEFAULT 0,
            approved tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id)
        ) $charset_collate;");

        $intake = self::table('intake');
        dbDelta("CREATE TABLE $intake (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            file_number varchar(50) NOT NULL DEFAULT '',
            payload longtext NOT NULL,
            payload_encrypted tinyint(1) NOT NULL DEFAULT 0,
            submitted_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            updated_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY user_id (user_id)
        ) $charset_collate;");

        $leads = self::table('leads');
        dbDelta("CREATE TABLE $leads (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            phone varchar(20) NOT NULL DEFAULT '',
            source varchar(100) NOT NULL DEFAULT '',
            quiz_topic varchar(50) NOT NULL DEFAULT '',
            quiz_score int(11) NOT NULL DEFAULT 0,
            quiz_band varchar(50) NOT NULL DEFAULT '',
            followed_up_24h tinyint(1) NOT NULL DEFAULT 0,
            followed_up_72h tinyint(1) NOT NULL DEFAULT 0,
            link_clicked tinyint(1) NOT NULL DEFAULT 0,
            booked tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            KEY phone (phone)
        ) $charset_collate;");

        // 1.0.7: بسته‌های جلسات (طرح همدلی) و دفتر اعتبار. فقط جدول‌های تازه
        // ساخته می‌شوند؛ جدول نوبت‌ها و داده‌های موجود دست نمی‌خورند.
        $packages = self::table('packages');
        dbDelta("CREATE TABLE $packages (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            service_id varchar(100) NOT NULL DEFAULT '',
            service_name varchar(255) NOT NULL DEFAULT '',
            sessions_total int(11) NOT NULL DEFAULT 0,
            sessions_free int(11) NOT NULL DEFAULT 0,
            sessions_bonus int(11) NOT NULL DEFAULT 0,
            sessions_used int(11) NOT NULL DEFAULT 0,
            unit_price bigint(20) unsigned NOT NULL DEFAULT 0,
            amount bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(30) NOT NULL DEFAULT 'pending_payment',
            payment_method varchar(20) NOT NULL DEFAULT '',
            authority varchar(100) NOT NULL DEFAULT '',
            ref_id varchar(100) NOT NULL DEFAULT '',
            receipt_path varchar(255) NOT NULL DEFAULT '',
            receipt_uploaded_at datetime NULL DEFAULT NULL,
            admin_note text NULL,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            activated_at datetime NULL DEFAULT NULL,
            expires_at datetime NULL DEFAULT NULL,
            updated_at datetime NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY status (status)
        ) $charset_collate;");

        $ledger = self::table('package_ledger');
        dbDelta("CREATE TABLE $ledger (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            package_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            booking_id bigint(20) unsigned NOT NULL DEFAULT 0,
            delta int(11) NOT NULL DEFAULT 0,
            reason varchar(40) NOT NULL DEFAULT '',
            note varchar(255) NOT NULL DEFAULT '',
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            KEY package_id (package_id),
            KEY booking_id (booking_id)
        ) $charset_collate;");

        // 1.0.8 (۱.۱۷.۰): ماشین حالت نوبت. دو ستون افزایشی بالا (booking_state،
        // payment_state؛ NULL تا پرکردن اولیه) + تاریخچه‌ی انتقال‌ها + رسیدهای
        // متعدد. status قدیمی دست نمی‌خورد.
        $state_log = self::table('booking_state_log');
        dbDelta("CREATE TABLE $state_log (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) unsigned NOT NULL,
            field varchar(16) NOT NULL DEFAULT 'booking',
            from_state varchar(32) NOT NULL DEFAULT '',
            to_state varchar(32) NOT NULL DEFAULT '',
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source varchar(20) NOT NULL DEFAULT '',
            reason varchar(255) NOT NULL DEFAULT '',
            legacy_status varchar(50) NOT NULL DEFAULT '',
            forced tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            KEY booking_id (booking_id)
        ) $charset_collate;");

        $receipts = self::table('booking_receipts');
        dbDelta("CREATE TABLE $receipts (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            booking_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            file_path varchar(255) NOT NULL DEFAULT '',
            channel varchar(20) NOT NULL DEFAULT 'site',
            status varchar(20) NOT NULL DEFAULT 'pending',
            rejection_reason varchar(500) NOT NULL DEFAULT '',
            reviewed_by bigint(20) unsigned NOT NULL DEFAULT 0,
            reviewed_at datetime NULL DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            KEY booking_id (booking_id),
            KEY status (status)
        ) $charset_collate;");

        Booking_State::backfill();

        update_option('zdp_db_version', ZDP_DB_VERSION);
        Security::register_capability();
    }

    /**
     * مهاجرت یک‌باره‌ی داده‌های واقعی مراجعین از جداول قدیمی wp_cpp_* (اگر
     * وجود داشته باشند) به جداول جدید wp_zdp_*. فقط یک‌بار اجرا می‌شود
     * (پرچم option) تا اجرای مجدد activation باعث تکرار رکوردها نشود.
     * هیچ داده‌ای از جداول قدیمی حذف نمی‌شود — صرفاً کپی می‌شود، تا در صورت
     * بروز مشکل بتوان به افزونه‌ی قبلی برگشت.
     */
    public static function migrate_from_legacy_plugin(): void
    {
        if (get_option('zdp_legacy_migrated')) {
            return;
        }

        global $wpdb;
        $legacy_bookings = $wpdb->prefix . 'cpp_bookings';
        $legacy_messages = $wpdb->prefix . 'cpp_messages';
        $legacy_surveys  = $wpdb->prefix . 'cpp_surveys';
        $legacy_leads    = $wpdb->prefix . 'cpp_leads';

        // phpcs:disable WordPress.DB -- جداول dynamic هستند و از پیش با dbDelta ساخته شده‌اند.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $legacy_bookings)) === $legacy_bookings) {
            $wpdb->query(
                "INSERT IGNORE INTO {$wpdb->prefix}zdp_bookings
                 (id,user_id,service_name,price,booking_date,booking_time,status,authority,ref_id,created_at)
                 SELECT id,user_id,service_name,price,booking_date,booking_time,status,authority,ref_id,created_at
                 FROM $legacy_bookings"
            );
            self::log_migration_error('bookings');
        }

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $legacy_messages)) === $legacy_messages) {
            $wpdb->query(
                "INSERT IGNORE INTO {$wpdb->prefix}zdp_messages
                 (id,user_id,message_text,admin_reply,status,created_at)
                 SELECT id,user_id,message_text,admin_reply,status,created_at
                 FROM $legacy_messages"
            );
            self::log_migration_error('messages');
        }

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $legacy_surveys)) === $legacy_surveys) {
            $wpdb->query(
                "INSERT IGNORE INTO {$wpdb->prefix}zdp_surveys
                 (id,q1,q2,q3,suggestions,consent,approved,created_at)
                 SELECT id,q1,q2,q3,suggestions,consent,approved,created_at
                 FROM $legacy_surveys"
            );
            self::log_migration_error('surveys');
        }

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $legacy_leads)) === $legacy_leads) {
            $wpdb->query(
                "INSERT IGNORE INTO {$wpdb->prefix}zdp_leads
                 (id,phone,source,quiz_topic,quiz_score,quiz_band,followed_up_24h,followed_up_72h,link_clicked,booked,created_at)
                 SELECT id,phone,source,quiz_topic,quiz_score,quiz_band,followed_up_24h,followed_up_72h,link_clicked,booked,created_at
                 FROM $legacy_leads"
            );
            self::log_migration_error('leads');
        }
        // phpcs:enable

        // مهاجرت متای کاربران: cpp_billing_phone / cpp_full_name -> zdp_mobile / zdp_full_name
        // بدون حذف متای قدیمی، تا سازگاری با هر کد باقی‌مانده حفظ شود.
        $users = get_users(['meta_key' => 'cpp_billing_phone', 'fields' => ['ID']]);
        foreach ($users as $u) {
            $mobile = get_user_meta($u->ID, 'cpp_billing_phone', true);
            if ($mobile && !get_user_meta($u->ID, 'zdp_mobile', true)) {
                zdp_set_user_mobile((int) $u->ID, to_local_format((string) $mobile));
            }
            $full_name = get_user_meta($u->ID, 'cpp_full_name', true);
            if ($full_name && !get_user_meta($u->ID, 'zdp_full_name', true)) {
                update_user_meta($u->ID, 'zdp_full_name', $full_name);
            }
        }

        // رفع ناهماهنگی کشف‌شده: این پلاگین تا نسخه‌ی ۱.۴.۵ فقط متای اختصاصی
        // `zdp_mobile` را می‌ساخت، نه `cellphone` — کلید هویت مشترکی که
        // pivand-amn-panel و pivand-amn-sms-bridge و بقیه‌ی اکوسیستم برایش
        // انتظار دارند. یعنی مراجعینی که از طریق این پلاگین حساب ساخته بودند
        // برای بقیه‌ی افزونه‌ها نامرئی بودند. این مهاجرت یک‌باره، برای هر
        // کاربری که zdp_mobile دارد ولی هنوز cellphone ندارد، آن را پر می‌کند.
        $zdp_only_users = get_users(['meta_key' => 'zdp_mobile', 'fields' => ['ID']]);
        foreach ($zdp_only_users as $u) {
            if (get_user_meta($u->ID, 'cellphone', true)) {
                continue;
            }
            $mobile = get_user_meta($u->ID, 'zdp_mobile', true);
            if ($mobile) {
                update_user_meta((int) $u->ID, 'cellphone', $mobile);
            }
        }

        update_option('zdp_legacy_migrated', gmdate('Y-m-d H:i:s'));
        audit_log('legacy_migration_completed');
    }

    /**
     * اگر آخرین query روی $wpdb خطا داشته باشد، در audit log ثبت می‌کند.
     * چون migrate_from_legacy_plugin() فقط یک‌بار اجرا می‌شود، بی‌صدا رد شدن
     * از کنار خطای یکی از ۴ کوئری یعنی آن بخش برای همیشه ناقص می‌ماند بدون
     * این‌که جایی ثبت شده باشد.
     */
    private static function log_migration_error(string $table): void
    {
        global $wpdb;
        if ($wpdb->last_error !== '') {
            audit_log('legacy_migration_error', [
                'table' => $table,
                'error' => $wpdb->last_error,
            ]);
        }
    }

    /**
     * ترمیم مستقل برای سایت‌هایی که قبل از رفع باگ ستون‌های survey (نبود id
     * در SELECT که باعث خطای «تعداد ستون‌ها مطابقت ندارد» و شکست کامل کوئری
     * می‌شد) پرچم zdp_legacy_migrated را با موفقیت کاذب دریافت کرده‌اند.
     * چون آن پرچم دیگر هرگز اجازه‌ی اجرای مجدد کل migrate_from_legacy_plugin()
     * را نمی‌دهد، این تابع مستقل از آن پرچم صرفاً وضعیت surveys را می‌سنجد و
     * فقط در صورت ناقص بودن، همان یک جدول را دوباره migrate می‌کند. باید در
     * admin_init یا یک‌بار به‌صورت دستی هوک شود.
     */
    public static function reconcile_legacy_surveys(): void
    {
        if (get_option('zdp_surveys_reconciled')) {
            return;
        }

        global $wpdb;
        $legacy_surveys = $wpdb->prefix . 'cpp_surveys';

        // phpcs:disable WordPress.DB
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $legacy_surveys)) !== $legacy_surveys) {
            update_option('zdp_surveys_reconciled', gmdate('Y-m-d H:i:s'));
            return;
        }

        $legacy_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $legacy_surveys");
        $new_count    = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}zdp_surveys");

        if ($new_count < $legacy_count) {
            $wpdb->query(
                "INSERT IGNORE INTO {$wpdb->prefix}zdp_surveys
                 (id,q1,q2,q3,suggestions,consent,approved,created_at)
                 SELECT id,q1,q2,q3,suggestions,consent,approved,created_at
                 FROM $legacy_surveys"
            );
            self::log_migration_error('surveys_reconcile');
            audit_log('legacy_surveys_reconciled', [
                'before' => $new_count,
                'legacy' => $legacy_count,
            ]);
        }

        update_option('zdp_surveys_reconciled', gmdate('Y-m-d H:i:s'));
    }

    /**
     * جدول‌های موقتِ افزونه‌ی قدیمی که فقط برای migrate خوانده می‌شوند و
     * هیچ‌جای کد روی‌شان نمی‌نویسد. نگه‌داشتن دائمی‌شان روی دیتابیس فایده‌ای
     * ندارد، ولی حذف خودکار و بی‌قیدوشرط‌شان هم خطرناک است — اگر migration
     * ناقص بوده و کسی متوجه نشده باشد، تنها منبع بازیابی از بین می‌رود.
     * برای همین حذف این جداول هرگز خودکار (نه در activation، نه در هیچ هوکی)
     * انجام نمی‌شود؛ فقط از پنل ادمین و با تایید دستی، و فقط وقتی parity
     * کامل تایید شده باشد.
     */
    private const LEGACY_TABLES = [
        'cpp_bookings' => 'zdp_bookings',
        'cpp_messages' => 'zdp_messages',
        'cpp_surveys'  => 'zdp_surveys',
        'cpp_leads'    => 'zdp_leads',
    ];

    /**
     * گزارش parity بین هر جدول قدیمی و معادل جدیدش، برای نمایش در پنل ادمین
     * قبل از این‌که ادمین اجازه‌ی حذف بدهد. هر ردیف شامل:
     * - exists: آیا جدول قدیمی اصلاً روی این سایت وجود دارد
     * - legacy_count / new_count: تعداد ردیف هر طرف
     * - safe_to_drop: true فقط وقتی new_count >= legacy_count (یعنی هیچ
     *   ردیفی در معادل جدید کم نیست)
     */
    public static function legacy_table_parity(): array
    {
        global $wpdb;
        $report = [];

        foreach (self::LEGACY_TABLES as $legacy_suffix => $new_suffix) {
            $legacy_table = $wpdb->prefix . $legacy_suffix;
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $legacy_table)) === $legacy_table;

            $legacy_count = $exists ? (int) $wpdb->get_var("SELECT COUNT(*) FROM $legacy_table") : 0;
            $new_count    = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}{$new_suffix}");

            $report[$legacy_suffix] = [
                'legacy_table' => $legacy_table,
                'new_table'    => $wpdb->prefix . $new_suffix,
                'exists'       => $exists,
                'legacy_count' => $legacy_count,
                'new_count'    => $new_count,
                'safe_to_drop' => !$exists || $new_count >= $legacy_count,
            ];
        }

        return $report;
    }

    /**
     * DROP قطعی جداول قدیمی. فقط جداولی که در زمان فراخوانی safe_to_drop
     * هستند (parity کامل شده) واقعاً حذف می‌شوند؛ بقیه بی‌صدا رد می‌شوند تا
     * فراخوانی از پنل ادمین بتواند به کاربر بگوید کدام‌ها حذف نشدند.
     * پیش‌نیاز اضافه: هر دو پرچم migration باید قطعی شده باشند، وگرنه اصلاً
     * parity معنی ندارد (ممکن است migration هنوز در حال انجام باشد).
     *
     * @return array<string,bool> نگاشت نام‌جدول => آیا واقعاً DROP شد
     */
    public static function drop_legacy_tables(): array
    {
        $results = [];

        if (!get_option('zdp_legacy_migrated') || !get_option('zdp_surveys_reconciled')) {
            audit_log('legacy_cleanup_blocked', ['reason' => 'migration_not_finalized']);
            return $results;
        }

        global $wpdb;
        $parity = self::legacy_table_parity();

        foreach ($parity as $legacy_suffix => $row) {
            if (!$row['exists']) {
                continue;
            }
            if (!$row['safe_to_drop']) {
                $results[$legacy_suffix] = false;
                continue;
            }

            // phpcs:ignore WordPress.DB -- نام جدول از لیست ثابت داخلی می‌آید، نه ورودی کاربر.
            $wpdb->query("DROP TABLE IF EXISTS {$row['legacy_table']}");
            $results[$legacy_suffix] = true;
        }

        audit_log('legacy_tables_dropped', [
            'dropped_by' => get_current_user_id(),
            'results'    => $results,
        ]);

        return $results;
    }

    /** آپشن ثبت آخرین seed صفحه‌ها: ['panel'|'guide' => ['id','modified_gmt','hash','at']]. */
    public const SEED_OPTION = 'zdp_page_seed_state';

    /** نسخهٔ متن پیش‌فرض صفحهٔ راهنما (guide_page_content). */
    public const GUIDE_CONTENT_VERSION = '2.2';

    /**
     * ساخت صفحه‌های /panel/ و /panel-guide/ — از ۱.۲۵.۰ فقط هنگام فعال‌سازی
     * افزونه ($context = 'activation') یا ارتقای نسخه ($context = 'upgrade').
     *
     * دیگر هیچ «خودترمیمی» ساعتی یا هنگام ۴۰۴ وجود ندارد. قواعد:
     *   - صفحه‌ای که مدیر Trash/پیش‌نویس/خصوصی کرده هرگز بازگردانده یا منتشر
     *     نمی‌شود و نامکش دست نمی‌خورد.
     *   - صفحه‌ای که مدیر برای همیشه پاک کرده، فقط با فعال‌سازی صریح دوبارهٔ
     *     افزونه از نو ساخته می‌شود، نه با ارتقا.
     *   - محتوای صفحه فقط وقتی بازنویسی می‌شود که خود افزونه آن را seed کرده
     *     و از آن زمان ویرایش نشده باشد (post_modified_gmt و هش محتوا با
     *     ثبت seed یکی باشد). صفحهٔ بدون ثبت seed (نصب‌های پیش از ۱.۲۵.۰)
     *     ویرایش‌شده فرض می‌شود و دست نمی‌خورد.
     *   - صفحه هرگز با عنوانش پیدا نمی‌شود؛ فقط با شناسهٔ ذخیره‌شده، شورت‌کد
     *     (برای پنل) یا نامک منتشرشدهٔ panel-guide (برای راهنما).
     */
    public static function seed_pages(string $context = 'upgrade'): void
    {
        self::ensure_booking_page_exists($context);
        self::ensure_guide_page_exists($context);
    }

    /** @return array<string,array<string,mixed>> */
    private static function seed_state(): array
    {
        $state = get_option(self::SEED_OPTION, []);

        return is_array($state) ? $state : [];
    }

    /** ثبت وضعیت صفحه درست پس از نوشتن خود افزونه، برای تشخیص ویرایش بعدی مدیر. */
    private static function record_seed(string $key, int $page_id): void
    {
        if (function_exists('clean_post_cache')) {
            clean_post_cache($page_id);
        }
        $page = get_post($page_id);
        if (!$page instanceof \WP_Post) {
            return;
        }

        $state       = self::seed_state();
        $state[$key] = [
            'id'           => $page_id,
            'modified_gmt' => (string) $page->post_modified_gmt,
            'hash'         => md5((string) $page->post_content),
            'at'           => time(),
        ];
        update_option(self::SEED_OPTION, $state, false);
    }

    /**
     * آیا محتوای این صفحه را می‌توان با متن پیش‌فرض تازه جایگزین کرد؟ فقط اگر
     * آخرین نوشتهٔ روی آن همان seed خود افزونه باشد.
     */
    public static function is_unmodified_seed(string $key, \WP_Post $page): bool
    {
        $state = self::seed_state()[$key] ?? null;
        if (!is_array($state) || (int) ($state['id'] ?? 0) !== (int) $page->ID) {
            return false;
        }
        if ((string) $page->post_modified_gmt > (string) ($state['modified_gmt'] ?? '')) {
            return false;
        }

        return hash_equals((string) ($state['hash'] ?? ''), md5((string) $page->post_content));
    }

    /**
     * اطمینان از وجود صفحه‌ی «/panel/» حاوی شورت‌کد پنل مراجع (فقط از
     * seed_pages()). صفحهٔ ذخیره‌شده در هر وضعیتی (حتی Trash) مال مدیر است و
     * دست نمی‌خورد؛ صفحهٔ کاملاً پاک‌شده فقط با فعال‌سازی دوباره ساخته می‌شود.
     * صفحهٔ موجود فقط با شورت‌کد درون محتوایش پذیرفته می‌شود، نه با عنوان.
     */
    public static function ensure_booking_page_exists(string $context = 'upgrade'): void
    {
        $stored_id = (int) get_option('zdp_panel_page_id');

        if ($stored_id) {
            $stored_page = get_post($stored_id);

            if ($stored_page instanceof \WP_Post && $stored_page->post_type === 'page') {
                // منتشر، پیش‌نویس، خصوصی یا Trash: تصمیم مدیر است؛ هیچ بازگردانی‌ای نیست.
                return;
            }

            if ($context !== 'activation') {
                return; // پاک‌شدن دائمی هم تصمیم مدیر است؛ فقط فعال‌سازی صریح دوباره می‌سازد.
            }

            delete_option('zdp_panel_page_id');
            audit_log('panel_page_missing_recreating', ['old_page_id' => $stored_id]);
        }

        global $wpdb;
        $existing = $wpdb->get_var(
            "SELECT ID FROM {$wpdb->posts}
             WHERE (post_content LIKE '%custom_client_panel%' OR post_content LIKE '%zdp_client_panel%')
             AND post_status = 'publish' AND post_type = 'page' ORDER BY ID ASC LIMIT 1"
        );

        if ($existing) {
            update_option('zdp_panel_page_id', (int) $existing);

            return;
        }

        $page_id = wp_insert_post(wp_slash([
            'post_title'   => 'پنل مراجعان',
            'post_name'    => 'panel',
            'post_content' => '[zdp_client_panel]',
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ]));

        if (!is_wp_error($page_id) && $page_id) {
            update_option('zdp_panel_page_id', (int) $page_id);
            self::record_seed('panel', (int) $page_id);
            audit_log('panel_page_created', ['page_id' => $page_id]);
        }
    }

    /**
     * اطمینان از وجود صفحه‌ی مستقل «راهنمای پنل» با نشانی /panel-guide/ (فقط
     * از seed_pages()). صفحهٔ ذخیره‌شده در هر وضعیتی دست مدیر است: Trash یا
     * پیش‌نویس هرگز منتشر نمی‌شود و نامکش اجباری عوض نمی‌شود. متن پیش‌فرض
     * تازه فقط روی صفحهٔ منتشرشده‌ای می‌نشیند که از آخرین seed ویرایش نشده
     * باشد. صفحهٔ موجود فقط با نامک منتشرشدهٔ panel-guide پذیرفته می‌شود.
     */
    public static function ensure_guide_page_exists(string $context = 'upgrade'): void
    {
        $content_ver = self::GUIDE_CONTENT_VERSION;
        $stored_id   = (int) get_option('zdp_guide_page_id');

        if ($stored_id > 0) {
            $page = get_post($stored_id);

            if ($page instanceof \WP_Post && $page->post_type === 'page') {
                if ($page->post_status === 'publish' && get_option('zdp_guide_content_version') !== $content_ver) {
                    if (self::is_unmodified_seed('guide', $page)) {
                        wp_update_post(wp_slash([
                            'ID'           => $stored_id,
                            'post_content' => self::guide_page_content(),
                        ]));
                        self::record_seed('guide', $stored_id);
                        audit_log('guide_page_content_refreshed', ['page_id' => $stored_id, 'version' => $content_ver]);
                    } else {
                        audit_log('guide_page_content_kept', ['page_id' => $stored_id, 'version' => $content_ver]);
                    }
                    update_option('zdp_guide_content_version', $content_ver);
                }

                return;
            }

            if ($context !== 'activation') {
                return;
            }

            delete_option('zdp_guide_page_id');
        }

        global $wpdb;
        $existing = $wpdb->get_var(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'page' AND post_status = 'publish' AND post_name = 'panel-guide'
             ORDER BY ID ASC LIMIT 1"
        );
        if ($existing) {
            // صفحهٔ خود مدیر است؛ فقط پذیرفته می‌شود و محتوایش دست نمی‌خورد.
            update_option('zdp_guide_page_id', (int) $existing);
            return;
        }

        $page_id = wp_insert_post(wp_slash([
            'post_title'   => 'راهنمای پنل',
            'post_name'    => 'panel-guide',
            'post_content' => self::guide_page_content(),
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ]));

        if (!is_wp_error($page_id) && $page_id) {
            update_option('zdp_guide_page_id', (int) $page_id);
            update_option('zdp_guide_content_version', $content_ver);
            self::record_seed('guide', (int) $page_id);
            if (function_exists('flush_rewrite_rules')) {
                flush_rewrite_rules(false);
            }
            audit_log('guide_page_created', ['page_id' => $page_id]);
        }
    }

    /** متن کامل و طراحی‌شدهٔ راهنمای گام‌به‌گام پنل مراجعان (فقط روی /panel-guide/). */
    public static function guide_page_content(): string
    {
        $panel_url     = esc_url(zdp_panel_url());
        $home_url      = esc_url(home_url('/'));
        $support_phone = trim((string) get_option('zdp_support_phone', ''));
        $support_tel   = preg_replace('/[^0-9+]/', '', $support_phone);
        $support_block = $support_phone !== ''
            ? '<a class="zdp-guide-link zdp-guide-tel" href="tel:' . esc_attr($support_tel) . '" dir="rtl">پشتیبانی: <span dir="ltr">' . esc_html($support_phone) . '</span></a>'
            : '';

        $html = <<<'HTML'
<div class="zdp-guide-page">
<div class="zdp-guide-topbar"><a class="zdp-guide-brand" href="{{HOME_URL}}"><span class="zdp-guide-brand-dot" aria-hidden="true"></span>کلینیک روانشناسی پیوند امن</a><a class="zdp-guide-back-mini" href="{{PANEL_URL}}">بازگشت به پنل</a></div>
<header class="zdp-guide-hero"><span class="zdp-guide-eyebrow">مرکز راهنمای مراجعان</span><h1>راهنمای گام‌به‌گام و کامل استفاده از پنل مراجعان پیوند امن</h1><p>پنل مراجعان پیوند امن سامانه‌ای یکپارچه، امن و اختصاصی است که به‌منظور سازماندهی برنامه مشاوره‌ها، ثبت وقت جدید و دسترسی شفاف به اطلاعات جلسات در اختیار شما قرار دارد. با بهره‌گیری از این بستر، نیاز به هماهنگی‌های مکرر کاهش یافته و امکان نظارت مستقیم بر وضعیت مشاوره‌ها به‌سادگی مهیا شده است.</p></header>
<section class="zdp-guide-card"><div class="zdp-guide-card-head"><span class="zdp-guide-step">۱</span><h2>ورود به حساب کاربری و احراز هویت امن</h2></div><p>فرایند احراز هویت در پنل مراجعان بر اساس دریافت کد یک‌بارمصرف طراحی شده تا ضمن سرعت‌بخشی به ورود، امنیت داده‌ها نیز به‌طور کامل حفظ شود:</p><h3>مراحل دریافت کد تایید و ورود</h3><ol class="zdp-guide-list"><li><span>۱</span>در کادر مربوط به ورود، شماره تلفن همراه یا نشانی پست الکترونیک خود را وارد نمایید.</li><li><span>۲</span>منتظر ارسال پیامک یا ایمیل حاوی کد یک‌بارمصرف بمانید.</li><li><span>۳</span>کد دریافتی را فقط و فقط در کادر مشخص‌شده در همین سامانه وارد کنید و از ارائه آن به دیگران خودداری فرمایید.</li></ol><h3>یکپارچگی سوابق و شماره تماس قبلی</h3><p>اگر پیش از این از خدمات پیوند امن استفاده کرده‌اید یا نوبتی رزرو نموده‌اید، الزامی است مجدداً با همان شماره موبایل یا آدرس ایمیل پیشین وارد پنل شوید. این تطابق هویت تضمین می‌کند که پرونده‌ها، اطلاعات پیشین و گزارش نوبت‌های گذشته بدون اختلال در دسترس شما باقی بماند.</p><p class="zdp-guide-note"><strong>نکته مهم امنیتی:</strong> در صورت ورود به پنل کاربری از طریق رایانه‌ها یا تلفن‌های همراه مشترک و عمومی، حتماً پس از اتمام فعالیت، از بخش کاربری خارج شوید (Log out). برای آگاهی دقیق‌تر از شیوه حفاظت از اطلاعات، صفحه حریم خصوصی را بررسی کنید.</p></section>
<section class="zdp-guide-card"><div class="zdp-guide-card-head"><span class="zdp-guide-step">۲</span><h2>رزرو نوبت جدید و پیگیری وقت‌های ثبت‌شده</h2></div><h3>انتخاب نوع مشاوره و بررسی هزینه‌ها</h3><p>در بخش «نوبت‌ها»، دسترسی کاملی به تقویم و گزینه‌های مشاوره فراهم است. شما می‌توانید نوع خدمت مورد نظر خود را مشخص کنید، تاریخ‌های دارای ظرفیت خالی را بررسی نمایید و ساعت سازگار با برنامه‌ریزی شخصی خود را انتخاب کنید. در صورت تمایل به کسب اطلاعات مالی و اطلاع دقیق از مبالغ هر جلسه، می‌توانید به صفحه تعرفه جلسات مراجعه نمایید.</p><h3>بررسی وضعیت رزرو در بخش «نوبت‌های من»</h3><p>پس از طی مراحل ثبت وقت، لازم است بلافاصله وضعیت را در بخش «نوبت‌های من» پنل چک کنید. نمایش زمان و مشخصات جلسه در این بخش، نشانه نهایی شدن قطعی رزرو در سامانه است.</p></section>
<section class="zdp-guide-card"><div class="zdp-guide-card-head"><span class="zdp-guide-step">۳</span><h2>اقدامات ضروری و آمادگی‌های پیش از آغاز جلسه</h2></div><h3>تکمیل فرم ارزیابی اولیه مراجع</h3><p>در صورتی که پس از ورود به پنل یا بعد از ثبت نوبت، اعلانی مبنی بر ضرورت پر کردن فرم ارزیابی اولیه مشاهده کردید، آن را با دقت تکمیل کنید. پاسخ‌دهی به این فرم پیش از فرارسیدن موعد جلسه الزامی است و پیش‌نیاز تشخیصی و درمانی مهمی برای مشاور شما محسوب می‌شود.</p><h3>فراهم‌سازی بستر مشاوره آنلاین یا تلفنی</h3><p>چنانچه مشاوره شما به‌صورت تلفنی یا آنلاین برگزار می‌شود، پیش از ساعت جلسه محیطی آرام، خلوت و فاقد رفت‌وآمد را برای مکالمه آماده کنید تا حریم خصوصی شما حفظ شده و تمرکز لازم در طول جلسه فراهم باشد.</p></section>
<section class="zdp-guide-card"><div class="zdp-guide-card-head"><span class="zdp-guide-step">۴</span><h2>قوانین لغو، جابه‌جایی و هماهنگی با پذیرش</h2></div><p>برنامه‌ریزی دقیق جلسات به رعایت زمان‌بندی توسط طرفین وابسته است. در صورتی که به هر دلیلی نیاز به تغییر روز یا ساعت جلسه تعیین‌شده دارید، موظفید حداقل ۲۴ ساعت پیش از شروع موعد مقرر، موضوع را با پذیرش و پشتیبانی هماهنگ نمایید.</p></section>
<div class="zdp-guide-cta"><p>جهت بررسی وقت‌های فعال، رزرو نوبت جدید یا پیگیری پرونده مشاوره‌های پیشین، هم‌اکنون وارد پنل کاربری خود در پیوند امن شوید.</p><div class="zdp-guide-actions"><a class="zdp-guide-btn" href="{{PANEL_URL}}">ورود و پیگیری آنلاین خدمات</a>{{SUPPORT_BLOCK}}<a class="zdp-guide-link" href="{{HOME_URL}}">بازگشت به صفحه اصلی سایت</a></div></div>
</div>
HTML;

        return str_replace(['{{PANEL_URL}}', '{{HOME_URL}}', '{{SUPPORT_BLOCK}}'], [$panel_url, $home_url, $support_block], $html);
    }

    /**
     * مقداردهی اولیه‌ی کد الگوهای پیامکی تأییدشده در ملی‌پیامک برای دامنه‌ی
     * peyvandamn.ir. از add_option استفاده می‌شود (نه update_option) تا اگر
     * روی سایتی از قبل مقدار دیگری دستی ست شده، این مقادیر آن را بازنویسی
     * نکنند — فقط نصب تازه یا فیلد خالی را پر می‌کنند.
     *
     * نگاشت کد الگو ↔ کاربرد (طبق پنل ملی‌پیامک، تاریخ تایید ۱۴۰۵/۰۴/۲۲):
     * 493403 = «کد ورود»            → OTP ورود
     * 493405 = «تایید نوبت»          → تاییدیه‌ی نوبت برای مراجع
     * 493406 = «منشی»               → اطلاع نوبت جدید به مدیر
     * 493408 = «الگوی ۲۴ ساعته»     → پیگیری لید ۲۴ ساعته
     * 493411 = «الگوی ۷۲ ساعته»     → پیگیری لید ۷۲ ساعته
     */
    public static function seed_default_sms_templates(): void
    {
        add_option('zdp_sms_body_id', '493403');
        add_option('zdp_sms_booking_body_id', '493405');
        add_option('zdp_sms_admin_body_id', '493406');
        add_option('zdp_lead_followup_24h_template', '493408');
        add_option('zdp_lead_followup_72h_template', '493411');
        // باگ رفع‌شده: قبلاً این مقدار با پیشوند بین‌المللی «۰۰۹۸» seed می‌شد،
        // در حالی‌که هر شماره‌ی موبایل دیگر در این پلاگین همیشه با
        // to_local_format() به فرمت 09xxxxxxxxx نرمال می‌شود (همان فرمتی که
        // placeholder فیلد در پیشخوان هم نشان می‌دهد و handler واقعی pas_send_sms
        // انتظارش را دارد) — نگاه کن به رفع مشابه در Admin::handle_save_settings.
        add_option('zdp_admin_mobile', '09199087264');
        add_option('zdp_appointment_reminder_enabled', false);
        add_option('zdp_appointment_reminder_hours_before', 24);
        add_option('zdp_sms_reminder_body_id', '498328');
    }
}
