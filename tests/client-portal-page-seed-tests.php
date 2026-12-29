<?php
/**
 * آزمون مستقل seed صفحه‌های /panel/ و /panel-guide/ (client-portal 1.25.0).
 * - seed فقط از Installer::seed_pages() (فعال‌سازی یا ارتقا)؛ هیچ خودترمیمی ساعتی
 * - صفحهٔ Trash/پیش‌نویس مدیر هرگز بازگردانده یا منتشر نمی‌شود
 * - صفحهٔ ویرایش‌شده یا بدون ثبت seed بازنویسی نمی‌شود
 * - هیچ تطبیقی با عنوان صفحه انجام نمی‌شود
 * - آزمون پیوند خودکار کوییز دیگر در post_content نمی‌نویسد
 * اجرا: php tests/client-portal-page-seed-tests.php
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    final class WP_Post {
        public int $ID = 0;
        public string $post_type = 'page';
        public string $post_status = 'publish';
        public string $post_name = '';
        public string $post_title = '';
        public string $post_content = '';
        public string $post_modified_gmt = '';
        public function __construct(array $f) { foreach ($f as $k => $v) { $this->$k = $v; } }
    }
    final class WP_Error {}

    $GLOBALS['__options'] = [];
    $GLOBALS['__posts']   = [];
    $GLOBALS['__writes']  = [];
    $GLOBALS['__clock']   = 1000;
    $GLOBALS['__next_id'] = 100;

    function __now_gmt(): string { return gmdate('Y-m-d H:i:s', $GLOBALS['__clock']); }
    function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__options']) ? $GLOBALS['__options'][$k] : $d; }
    function update_option($k, $v, $autoload = null) { $GLOBALS['__options'][$k] = $v; return true; }
    function delete_option($k) { unset($GLOBALS['__options'][$k]); return true; }
    function get_post($id) { return $GLOBALS['__posts'][(int) $id] ?? null; }
    function wp_slash($v) { return $v; }
    function is_wp_error($v) { return $v instanceof WP_Error; }
    function clean_post_cache($id) {}
    function flush_rewrite_rules($hard = true) {}
    function esc_url($s) { return (string) $s; }
    function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
    function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
    function home_url($p = '') { return 'https://example.test' . $p; }
    function zdp_panel_url(): string { return 'https://example.test/panel/'; }
    function wp_insert_post(array $a) {
        $id = $GLOBALS['__next_id']++;
        $GLOBALS['__posts'][$id] = new WP_Post($a + ['ID' => $id, 'post_modified_gmt' => __now_gmt()]);
        $GLOBALS['__posts'][$id]->ID = $id;
        $GLOBALS['__writes'][] = ['insert', $id];
        return $id;
    }
    function wp_update_post(array $a) {
        $p = $GLOBALS['__posts'][(int) $a['ID']];
        foreach ($a as $k => $v) { if ($k !== 'ID') { $p->$k = $v; } }
        $p->post_modified_gmt = __now_gmt();
        $GLOBALS['__writes'][] = ['update', (int) $a['ID'], array_keys($a)];
        return (int) $a['ID'];
    }
    /** ویرایش مدیر در زمان بعدی. */
    function admin_edit(int $id, array $f): void {
        $GLOBALS['__clock'] += 60;
        foreach ($f as $k => $v) { $GLOBALS['__posts'][$id]->$k = $v; }
        $GLOBALS['__posts'][$id]->post_modified_gmt = __now_gmt();
    }

    // wpdb ساختگی: فقط دو پرس‌وجوی Installer را می‌شناسد و اگر عنوان در شرط بیاید، خطا می‌دهد.
    final class Fake_WPDB {
        public string $posts = 'wp_posts';
        public string $prefix = 'wp_';
        public function get_var(string $sql) {
            if (strpos($sql, 'post_title') !== false) { throw new RuntimeException('title-based lookup is forbidden'); }
            foreach ($GLOBALS['__posts'] as $p) {
                if ($p->post_type !== 'page' || $p->post_status !== 'publish') { continue; }
                if (strpos($sql, 'zdp_client_panel') !== false && (strpos($p->post_content, 'zdp_client_panel') !== false || strpos($p->post_content, 'custom_client_panel') !== false)) { return (string) $p->ID; }
                if (strpos($sql, "post_name = 'panel-guide'") !== false && $p->post_name === 'panel-guide') { return (string) $p->ID; }
            }
            return null;
        }
        public function get_row(string $sql) { throw new RuntimeException('unexpected get_row: ' . $sql); }
    }
    $GLOBALS['wpdb'] = new Fake_WPDB();
}

namespace ZoojDarman\ClientPortal {
    $GLOBALS['__audit'] = [];
    function audit_log(string $action, array $context = []): void { $GLOBALS['__audit'][] = $action; }
}

namespace {
    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/class-installer.php';
    use ZoojDarman\ClientPortal\Installer;

    $pass = 0; $fail = 0;
    function check(string $label, bool $cond): void { global $pass, $fail; if ($cond) { $pass++; echo "PASS  $label\n"; } else { $fail++; echo "FAIL  $label\n"; } }
    function reset_site(): void { $GLOBALS['__options'] = []; $GLOBALS['__posts'] = []; $GLOBALS['__writes'] = []; $GLOBALS['__clock'] += 3600; }
    function writes(): int { return count($GLOBALS['__writes']); }

    // 1) نصب تازه با ارتقا: هر دو صفحه ساخته و seed ثبت می‌شود.
    reset_site();
    Installer::seed_pages('upgrade');
    $panel = (int) get_option('zdp_panel_page_id');
    $guide = (int) get_option('zdp_guide_page_id');
    check('fresh install creates /panel/', $panel > 0 && get_post($panel)->post_name === 'panel');
    check('fresh install creates /panel-guide/', $guide > 0 && get_post($guide)->post_name === 'panel-guide');
    $state = get_option(Installer::SEED_OPTION);
    check('seed state recorded for both pages', isset($state['panel'], $state['guide']) && $state['guide']['id'] === $guide);

    // 2) دوباره اجرا: هیچ نوشتنی.
    $w = writes();
    Installer::seed_pages('upgrade');
    check('second run writes nothing', writes() === $w);

    // 3) مدیر راهنما را Trash می‌کند: نه ارتقا و نه فعال‌سازی بازش نمی‌گرداند.
    admin_edit($guide, ['post_status' => 'trash']);
    update_option('zdp_guide_content_version', 'old');
    $w = writes();
    Installer::seed_pages('upgrade');
    Installer::seed_pages('activation');
    check('trashed guide stays trashed (upgrade + activation)', get_post($guide)->post_status === 'trash' && writes() === $w);

    // 4) مدیر پنل را Trash می‌کند: بازگردانده نمی‌شود و صفحهٔ تازه هم ساخته نمی‌شود.
    admin_edit($panel, ['post_status' => 'trash']);
    $w = writes();
    Installer::seed_pages('activation');
    check('trashed panel stays trashed, no duplicate', get_post($panel)->post_status === 'trash' && writes() === $w && (int) get_option('zdp_panel_page_id') === $panel);

    // 5) پیش‌نویس هم منتشر نمی‌شود.
    reset_site();
    Installer::seed_pages('upgrade');
    $guide = (int) get_option('zdp_guide_page_id');
    admin_edit($guide, ['post_status' => 'draft']);
    update_option('zdp_guide_content_version', 'old');
    Installer::seed_pages('upgrade');
    check('draft guide is not republished', get_post($guide)->post_status === 'draft');

    // 6) راهنمای ویرایش‌شده توسط مدیر بازنویسی نمی‌شود.
    reset_site();
    Installer::seed_pages('upgrade');
    $guide = (int) get_option('zdp_guide_page_id');
    admin_edit($guide, ['post_content' => '<p>متن خود مدیر</p>']);
    update_option('zdp_guide_content_version', 'old');
    Installer::seed_pages('upgrade');
    check('admin-edited guide content is kept', get_post($guide)->post_content === '<p>متن خود مدیر</p>');

    // 7) ویرایش فقط با تاریخ تازه (هش برابر) هم ویرایش حساب می‌شود.
    reset_site();
    Installer::seed_pages('upgrade');
    $guide = (int) get_option('zdp_guide_page_id');
    admin_edit($guide, []);
    update_option('zdp_guide_content_version', 'old');
    $w = writes();
    Installer::seed_pages('upgrade');
    check('guide modified after seed (same content) is not overwritten', writes() === $w);

    // 8) seed دست‌نخورده با تغییر نسخهٔ متن، تازه می‌شود.
    reset_site();
    Installer::seed_pages('upgrade');
    $guide = (int) get_option('zdp_guide_page_id');
    get_post($guide)->post_content = get_post($guide)->post_content; // بدون تغییر
    update_option('zdp_guide_content_version', 'old');
    $w = writes();
    Installer::seed_pages('upgrade');
    check('unmodified seeded guide is refreshed on content version change', writes() === $w + 1 && get_option('zdp_guide_content_version') === Installer::GUIDE_CONTENT_VERSION);

    // 9) صفحهٔ میراث (بدون ثبت seed) دست نمی‌خورد.
    reset_site();
    $legacy = wp_insert_post(['post_title' => 'راهنمای پنل', 'post_name' => 'panel-guide', 'post_content' => '<p>میراث</p>', 'post_status' => 'publish', 'post_type' => 'page']);
    update_option('zdp_guide_page_id', $legacy);
    update_option('zdp_guide_content_version', '2.1');
    $GLOBALS['__writes'] = [];
    Installer::ensure_guide_page_exists('upgrade');
    check('legacy guide without seed record is not overwritten', get_post($legacy)->post_content === '<p>میراث</p>' && writes() === 0);

    // 10) تطبیق با عنوان وجود ندارد؛ پذیرش فقط با نامک منتشرشده.
    reset_site();
    $titled = wp_insert_post(['post_title' => 'راهنمای پنل', 'post_name' => 'my-guide', 'post_content' => '<p>x</p>', 'post_status' => 'trash', 'post_type' => 'page']);
    Installer::ensure_guide_page_exists('upgrade');
    $gid = (int) get_option('zdp_guide_page_id');
    check('page matched by title is neither adopted nor untrashed', $gid !== $titled && get_post($titled)->post_status === 'trash' && get_post($titled)->post_content === '<p>x</p>');
    reset_site();
    $slugged = wp_insert_post(['post_title' => 'Guide', 'post_name' => 'panel-guide', 'post_content' => '<p>own</p>', 'post_status' => 'publish', 'post_type' => 'page']);
    update_option('zdp_guide_content_version', 'old');
    Installer::ensure_guide_page_exists('upgrade');
    check('published panel-guide page is adopted without rewriting it', (int) get_option('zdp_guide_page_id') === $slugged && get_post($slugged)->post_content === '<p>own</p>');

    // 11) پنل کاملاً پاک‌شده: ارتقا نمی‌سازد، فعال‌سازی صریح می‌سازد.
    reset_site();
    Installer::seed_pages('upgrade');
    $panel = (int) get_option('zdp_panel_page_id');
    unset($GLOBALS['__posts'][$panel]);
    $w = writes();
    Installer::ensure_booking_page_exists('upgrade');
    check('permanently deleted panel is not recreated by an upgrade', writes() === $w);
    Installer::ensure_booking_page_exists('activation');
    check('explicit activation recreates a permanently deleted panel', (int) get_option('zdp_panel_page_id') !== $panel && writes() === $w + 1);

    // 12) پنل موجود با شورت‌کد پذیرفته می‌شود.
    reset_site();
    $own = wp_insert_post(['post_title' => 'x', 'post_name' => 'portal', 'post_content' => '[zdp_client_panel]', 'post_status' => 'publish', 'post_type' => 'page']);
    $GLOBALS['__writes'] = [];
    Installer::ensure_booking_page_exists('upgrade');
    check('existing shortcode page is adopted, nothing written', (int) get_option('zdp_panel_page_id') === $own && writes() === 0);

    // 13) بررسی ایستا: بدون خودترمیمی ساعتی، بدون ساخت در ۴۰۴، بدون نوشتن کوییز در post_content.
    $root   = dirname(__DIR__) . '/plugins/pivand-amn-client-portal/includes/';
    $plugin = file_get_contents($root . 'class-plugin.php');
    $quiz   = file_get_contents($root . 'class-quiz-funnel.php');
    check('no hourly self-heal transient', strpos($plugin, "set_transient('zdp_panel_page_check'") === false);
    check('class-plugin seeds only via seed_pages()', strpos($plugin, 'ensure_guide_page_exists') === false && strpos($plugin, 'ensure_booking_page_exists') === false);
    check('quiz funnel never writes post_content', strpos($quiz, 'wp_update_post') === false && !preg_match("/add_action\\(\\s*'(save_post\\w*|added_post_meta|updated_post_meta)'/", $quiz));

    echo "\nRESULT: PASS $pass  FAIL $fail\n";
    exit($fail ? 1 : 0);
}
