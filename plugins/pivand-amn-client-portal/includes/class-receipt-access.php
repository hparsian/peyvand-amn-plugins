<?php

declare(strict_types=1);

namespace ZoojDarman\ClientPortal;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۱۵.۱ — دسترسی کنترل‌شده به تصویر رسیدهای کارت‌به‌کارت.
 *
 * مشکل قبلی: رسیدها زیر uploads/zdp-receipts/ با نام تصادفی ذخیره می‌شدند و
 * لینک مستقیم فایل در پنل و پیشخوان نمایش داده می‌شد؛ هر کسی که آدرس را
 * داشت (تاریخچه‌ی مرورگر، فوروارد لینک، لاگ پروکسی) بدون ورود رسید مالی را
 * می‌دید.
 *
 * حالا:
 *  - لینک‌ها از admin-post.php?action=zdp_receipt عبور می‌کنند و فقط برای
 *    مالک همان نوبت/بسته یا کاربر دارای قابلیت مدیریت مراجعین سرو می‌شوند.
 *  - مسیر فایل فقط از دیتابیس خوانده می‌شود (نه از ورودی کاربر) و با realpath
 *    محدود به پوشه‌ی zdp-receipts می‌شود.
 *  - در پوشه‌ی رسیدها یک .htaccess «Deny» نوشته می‌شود تا روی Apache/LiteSpeed
 *    دسترسی مستقیم بسته شود. روی nginx باید یک قانون location در سرور اضافه
 *    شود (نگاه کنید به README، بخش «رسیدهای خصوصی»).
 *  - هیچ فایل موجودی جابه‌جا یا حذف نمی‌شود و هیچ ستونی تغییر نمی‌کند.
 */
final class Receipt_Access
{
    public const ACTION = 'zdp_receipt';
    public const DIR    = 'zdp-receipts';

    private Security $security;

    public function __construct(Security $security)
    {
        $this->security = $security;
        add_action('admin_post_' . self::ACTION, [$this, 'serve']);
        add_action('admin_post_nopriv_' . self::ACTION, [$this, 'deny_guest']);
        // بستن پوشه‌ی رسیدهای موجود یک‌بار برای هر نسخه (بدون نیاز به آپلود تازه).
        add_action('admin_init', [self::class, 'maybe_protect_existing']);
    }

    public static function maybe_protect_existing(): void
    {
        if (get_option('zdp_receipts_protected_version') === ZDP_VERSION) {
            return;
        }
        self::protect_directory();
        update_option('zdp_receipts_protected_version', ZDP_VERSION, false);
    }

    /** آدرس امن نمایش رسید. kind: booking، package یا booking_receipt (۱.۱۷.۰). */
    public static function url(string $kind, int $id): string
    {
        return add_query_arg(
            ['action' => self::ACTION, 'kind' => $kind, 'id' => $id],
            admin_url('admin-post.php')
        );
    }

    /** پوشه‌ی رسیدها را برای وب‌سرورهای Apache/LiteSpeed می‌بندد (idempotent). */
    public static function protect_directory(): void
    {
        $dir = trailingslashit(wp_upload_dir()['basedir']) . self::DIR;
        if (!is_dir($dir)) {
            return;
        }
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            $rules = "# Pivand Amn: receipts are served only through admin-post.php?action=zdp_receipt\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
            @file_put_contents($htaccess, $rules);
        }
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
    }

    public function deny_guest(): void
    {
        status_header(403);
        nocache_headers();
        exit;
    }

    public function serve(): void
    {
        $kind = isset($_GET['kind']) ? sanitize_key(wp_unslash($_GET['kind'])) : '';
        $id   = isset($_GET['id']) ? (int) $_GET['id'] : 0;

        if (!is_user_logged_in() || $id <= 0 || !in_array($kind, ['booking', 'package', 'booking_receipt'], true)) {
            $this->deny_guest();
        }

        global $wpdb;
        if ($kind === 'booking_receipt') {
            // ۱.۱۷.۰: هر رسید از جدول رسیدهای متعدد (zdp_booking_receipts).
            $row = $wpdb->get_row($wpdb->prepare('SELECT user_id, file_path AS receipt_path FROM ' . Installer::table('booking_receipts') . ' WHERE id = %d', $id));
        } else {
            $table = Installer::table($kind === 'booking' ? 'bookings' : 'packages');
            $row   = $wpdb->get_row($wpdb->prepare("SELECT user_id, receipt_path FROM $table WHERE id = %d", $id));
        }

        if (!$row || empty($row->receipt_path)) {
            status_header(404);
            nocache_headers();
            exit;
        }

        $is_owner = (int) $row->user_id === get_current_user_id();
        if (!$is_owner && !$this->security->current_user_can_manage() && !current_user_can(Reception_Role::CAP)) {
            audit_log('receipt_access_denied', ['kind' => $kind, 'id' => $id, 'user_id' => get_current_user_id()]);
            $this->deny_guest();
        }

        $root = realpath(trailingslashit(wp_upload_dir()['basedir']) . self::DIR);
        $file = realpath(trailingslashit(wp_upload_dir()['basedir']) . ltrim((string) $row->receipt_path, '/'));

        if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
            status_header(404);
            nocache_headers();
            exit;
        }

        $type = wp_check_filetype($file, ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png']);
        if (empty($type['type'])) {
            $this->deny_guest();
        }

        if (!$is_owner) {
            audit_log('receipt_viewed_by_staff', ['kind' => $kind, 'id' => $id, 'user_id' => get_current_user_id()]);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header(200);
        header('Content-Type: ' . $type['type']);
        header('Content-Length: ' . (string) filesize($file));
        header('Content-Disposition: inline; filename="receipt-' . $kind . '-' . $id . '.' . $type['ext'] . '"');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        readfile($file);
        exit;
    }
}
