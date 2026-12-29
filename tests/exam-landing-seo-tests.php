<?php
/**
 * آزمون مستقل سئوی صفحه‌های مستقل آزمون و فرود کوییز
 * (quiz-enterprise 3.9.9، client-portal 1.25.1).
 * - صفحهٔ خصوصی آزمون (?psy_exam=1&token=...): فیلترها فقط با psy_exam ثبت می‌شوند،
 *   robots هسته و Rank Math → noindex, nofollow، canonical → false، عنوان آزمون،
 *   پاک‌سازی <title>/robots/canonical تکراری از wp_head، دقیقاً یک <title>.
 * - صفحهٔ فرود کوییز (?zdp_quiz_landing=...): noindex, follow، یک <title>، بدون canonical.
 * اجرا: php tests/exam-landing-seo-tests.php
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('ZDP_PLUGIN_URL', 'https://example.test/wp-content/plugins/pivand-amn-client-portal/');

    $GLOBALS['__filters'] = [];
    $GLOBALS['__removed'] = [];

    function add_filter($tag, $cb, $prio = 10, $args = 1) { $GLOBALS['__filters'][$tag][] = [$cb, $prio]; return true; }
    function add_action($tag, $cb, $prio = 10, $args = 1) { return add_filter($tag, $cb, $prio, $args); }
    function remove_action($tag, $cb, $prio = 10) { $GLOBALS['__removed'][] = [$tag, $cb]; return true; }
    function get_bloginfo($k = '') { return 'مشاوره و روانشناسی پیوند امن | مهناز خوینی زوج درمانگر'; }
    function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
    function esc_url($s) { return (string) $s; }
    function __return_false() { return false; }

    $pass = 0; $fail = 0;
    function check(string $label, bool $cond): void { global $pass, $fail; if ($cond) { $pass++; echo "PASS  $label\n"; } else { $fail++; echo "FAIL  $label\n"; } }
    function first_cb(string $tag) { return $GLOBALS['__filters'][$tag][0][0] ?? null; }

    $root = dirname(__DIR__);
    require $root . '/plugins/pivand-amn-quiz-enterprise/includes/class-psy-exam-seo.php';

    // ── ۱) بدون psy_exam هیچ فیلتری ثبت نمی‌شود ───────────────────────────
    $_GET = [];
    Psy_Quiz_Exam_Seo::register();
    check('no psy_exam → no filters registered', $GLOBALS['__filters'] === []);

    // ── ۲) با psy_exam فیلترها ثبت می‌شوند ─────────────────────────────────
    $_GET = ['psy_exam' => '1', 'token' => 'invalidtest'];
    Psy_Quiz_Exam_Seo::register();
    foreach (['wp_robots', 'rank_math/frontend/robots', 'rank_math/frontend/canonical', 'pre_get_document_title', 'rank_math/frontend/title', 'template_redirect'] as $t) {
        check("psy_exam → $t hooked", isset($GLOBALS['__filters'][$t]));
    }
    check('filters run last (PHP_INT_MAX)', ($GLOBALS['__filters']['rank_math/frontend/robots'][0][1] ?? 0) === PHP_INT_MAX);

    $core = (first_cb('wp_robots'))(['index' => true, 'follow' => true, 'max-image-preview' => 'large']);
    check('wp_robots → noindex + nofollow only', !empty($core['noindex']) && !empty($core['nofollow']) && !isset($core['index']) && !isset($core['follow']) && !isset($core['max-image-preview']));

    $rm = (first_cb('rank_math/frontend/robots'))(['index' => 'index', 'follow' => 'follow', 'max-snippet' => 'max-snippet:-1']);
    check('rank_math robots → noindex, nofollow', ($rm['index'] ?? '') === 'noindex' && ($rm['follow'] ?? '') === 'nofollow' && !isset($rm['max-snippet']));

    check('rank_math canonical → false', (first_cb('rank_math/frontend/canonical'))('https://peyvandamn.ir/') === false);

    $home_title = 'کلینیک زوج درمانی در تهران (پونک) و آنلاین | پیوند امن';
    $exam_title = get_bloginfo('name') . ' — آزمون آنلاین';
    check('pre_get_document_title → exam title', (first_cb('pre_get_document_title'))('') === $exam_title);
    check('rank_math title → exam title (not home)', (first_cb('rank_math/frontend/title'))($home_title) === $exam_title);

    (first_cb('template_redirect'))();
    $removed = array_map(static fn($r) => $r[0] . ':' . (is_string($r[1]) ? $r[1] : '?'), $GLOBALS['__removed']);
    check('core title tag removed from wp_head', in_array('wp_head:_wp_render_title_tag', $removed, true));
    check('core rel_canonical removed from wp_head', in_array('wp_head:rel_canonical', $removed, true));

    // ── ۳) پاک‌سازی wp_head با خروجی واقعی Rank Math روی صفحهٔ اصلی ─────
    $rank_head = "<title>$home_title</title>\n"
        . "<meta name=\"description\" content=\"x\"/>\n"
        . "<meta name=\"robots\" content=\"follow, index, max-snippet:-1, max-video-preview:-1, max-image-preview:large\"/>\n"
        . "<link rel=\"canonical\" href=\"https://peyvandamn.ir/\" />\n"
        . "<meta property=\"og:title\" content=\"x\" />\n"
        . "<link rel='stylesheet' id='psy-quiz-front-css' href='frontend.css' media='all' />\n"
        . "<script src='frontend.js'></script>\n";
    $clean = Psy_Quiz_Exam_Seo::sanitize_head($rank_head);
    check('sanitize: home <title> removed', stripos($clean, '<title') === false && strpos($clean, $home_title) === false);
    check('sanitize: index,follow robots removed', stripos($clean, 'name="robots"') === false);
    check('sanitize: canonical removed', stripos($clean, 'canonical') === false);
    check('sanitize: other tags kept (description/og/css/js)', strpos($clean, 'name="description"') !== false && strpos($clean, 'og:title') !== false && strpos($clean, 'psy-quiz-front-css') !== false && strpos($clean, 'frontend.js') !== false);
    check('sanitize: single-quoted/uppercase variants removed', Psy_Quiz_Exam_Seo::sanitize_head("<TITLE>a</TITLE><meta name='robots' content='index'><link rel='canonical' href='/'>") === '');

    $page_head = Psy_Quiz_Exam_Seo::head_tags() . $clean;
    check('exam head: exactly one <title>', substr_count(strtolower($page_head), '<title') === 1);
    check('exam head: exactly one meta robots, noindex, nofollow', substr_count($page_head, 'name="robots"') === 1 && strpos($page_head, 'noindex, nofollow') !== false);
    check('exam head: title is the exam title', strpos($page_head, '<title>' . esc_html($exam_title) . '</title>') !== false);

    // ── ۴) قالب صفحهٔ آزمون: عنوان دستی حذف و wp_head پاک‌سازی می‌شود ─────
    $front = (string) file_get_contents($root . '/plugins/pivand-amn-quiz-enterprise/includes/class-psy-frontend.php');
    check('frontend: no hard-coded <title> left', !preg_match('/<title>\s*<\?php/i', $front) && stripos($front, '</title>') === false);
    check('frontend: head_tags() echoed once', substr_count($front, 'Psy_Quiz_Exam_Seo::head_tags()') === 1);
    check('frontend: wp_head buffered and sanitized', (bool) preg_match('/ob_start\(\);\s*wp_head\(\);\s*echo Psy_Quiz_Exam_Seo::sanitize_head\(/', $front));
    check('frontend: register() called', strpos($front, 'Psy_Quiz_Exam_Seo::register();') !== false);
    check('frontend: X-Robots-Tag noindex, nofollow kept', strpos($front, "X-Robots-Tag: noindex, nofollow") !== false);
    check('frontend: «دسترسی ممکن نیست» error page kept', strpos($front, 'دسترسی ممکن نیست') !== false);
    $main = (string) file_get_contents($root . '/plugins/pivand-amn-quiz-enterprise/pivand-amn-quiz-enterprise.php');
    check('quiz main: seo class required before frontend', strpos($main, 'class-psy-exam-seo.php') !== false && strpos($main, 'class-psy-exam-seo.php') < strpos($main, 'class-psy-frontend.php'));
    check('quiz main: version 3.9.9', strpos($main, 'Version: 3.9.9') !== false && strpos($main, "'PSY_VERSION',    '3.9.9'") !== false);
}

namespace ZoojDarman\ClientPortal {
    require dirname(__DIR__) . '/plugins/pivand-amn-client-portal/includes/class-quiz-funnel.php';

    $root = dirname(__DIR__);
    check('landing: robots constant is noindex, follow', Quiz_Funnel::LANDING_ROBOTS === 'noindex, follow');
    $head = Quiz_Funnel::landing_head('تست رایگان: سطح صمیمیت و ارتباط در رابطه شما');
    check('landing head: exactly one <title>', substr_count($head, '<title>') === 1);
    check('landing head: title text', strpos($head, '<title>تست رایگان: سطح صمیمیت و ارتباط در رابطه شما</title>') !== false);
    check('landing head: meta robots noindex, follow', strpos($head, '<meta name="robots" content="noindex, follow">') !== false);
    check('landing head: no canonical', stripos($head, 'canonical') === false);
    check('landing head: charset/viewport/css kept', strpos($head, 'charset="UTF-8"') !== false && strpos($head, 'name="viewport"') !== false && strpos($head, 'assets/css/panel.css') !== false);
    check('landing head: title escaped', strpos(Quiz_Funnel::landing_head('<b>x</b>'), '<b>') === false);

    $src = (string) file_get_contents($root . '/plugins/pivand-amn-client-portal/includes/class-quiz-funnel.php');
    $render = substr($src, (int) strpos($src, 'public function render_landing_page'));
    check('landing render: uses landing_head()', strpos($render, 'self::landing_head(') !== false);
    check('landing render: no second hard-coded <title>', strpos($render, '<title>') === false);
    check('landing render: X-Robots-Tag noindex, follow', strpos($render, "header('X-Robots-Tag: ' . self::LANDING_ROBOTS)") !== false);
    check('landing render: no wp_head (no SEO plugin duplicates)', strpos($render, 'wp_head(') === false);
    check('landing render: quiz shortcode (questions) kept', strpos($render, '[zdp_public_quiz topic=') !== false);
    $main = (string) file_get_contents($root . '/plugins/pivand-amn-client-portal/pivand-amn-client-portal.php');
    check('portal main: version 1.25.1', strpos($main, 'Version: 1.25.1') !== false && strpos($main, "define('ZDP_VERSION', '1.25.1');") !== false);

    global $pass, $fail;
    echo "\n$pass passed, $fail failed\n";
    exit($fail > 0 ? 1 : 0);
}
