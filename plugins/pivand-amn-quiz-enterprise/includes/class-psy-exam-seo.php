<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * سئوی صفحهٔ خصوصی آزمون (?psy_exam=1&token=...) — از 3.9.9.
 *
 * این صفحه لینک شخصیِ هر مراجع است و نباید ایندکس یا دنبال شود. چون کوئری
 * وردپرس روی این URL همان صفحهٔ اصلی است، Rank Math عنوان، robots
 * («index, follow») و canonical صفحهٔ اصلی را هم در wp_head چاپ می‌کرد و
 * صفحه دو <title> داشت. این کلاس فقط وقتی psy_exam در URL هست:
 *  - robots را (هستهٔ وردپرس wp_robots و Rank Math) به noindex, nofollow می‌برد؛
 *  - canonical را خاموش می‌کند (rank_math/frontend/canonical → false، rel_canonical هسته)؛
 *  - عنوان سند را (pre_get_document_title / rank_math/frontend/title) عنوان آزمون می‌کند؛
 *  - خروجی wp_head را پاک‌سازی می‌کند تا هر <title>، meta robots و canonical
 *    دیگری حذف شود و صفحه دقیقاً یک عنوان و یک meta robots داشته باشد.
 * Private per-client exam link: noindex, nofollow, exactly one <title>, no canonical.
 */
final class Psy_Quiz_Exam_Seo {

    public const ROBOTS = 'noindex, nofollow';

    /** آیا درخواست فعلی صفحهٔ مستقل آزمون است؟ */
    public static function is_exam_request(): bool {
        return isset( $_GET['psy_exam'] );
    }

    /** ثبت فیلترها — فقط برای صفحهٔ آزمون؛ برای بقیهٔ سایت هیچ اثری ندارد. */
    public static function register(): void {
        if ( ! self::is_exam_request() ) {
            return;
        }
        add_filter( 'wp_robots', [ __CLASS__, 'filter_wp_robots' ], PHP_INT_MAX );
        add_filter( 'rank_math/frontend/robots', [ __CLASS__, 'filter_rank_math_robots' ], PHP_INT_MAX );
        add_filter( 'rank_math/frontend/canonical', '__return_false', PHP_INT_MAX );
        add_filter( 'pre_get_document_title', [ __CLASS__, 'title' ], PHP_INT_MAX );
        add_filter( 'rank_math/frontend/title', [ __CLASS__, 'title' ], PHP_INT_MAX );
        add_action( 'template_redirect', [ __CLASS__, 'remove_core_head_tags' ], 0 );
    }

    /** عنوان هسته و canonical هسته روی این صفحه چاپ نشوند (عنوان را خودمان یک‌بار چاپ می‌کنیم). */
    public static function remove_core_head_tags(): void {
        remove_action( 'wp_head', '_wp_render_title_tag', 1 );
        remove_action( 'wp_head', 'rel_canonical' );
    }

    /** @param array $robots */
    public static function filter_wp_robots( $robots ): array {
        return [ 'noindex' => true, 'nofollow' => true, 'noarchive' => true ];
    }

    /** @param array $robots */
    public static function filter_rank_math_robots( $robots ): array {
        return [ 'index' => 'noindex', 'follow' => 'nofollow', 'archive' => 'noarchive' ];
    }

    public static function title( $title = '' ): string {
        return get_bloginfo( 'name' ) . ' — آزمون آنلاین';
    }

    /** تنها عنوان و تنها meta robots صفحه. */
    public static function head_tags(): string {
        return '<title>' . esc_html( self::title() ) . "</title>\n"
            . '<meta name="robots" content="' . self::ROBOTS . ", noarchive\" />\n";
    }

    /** حذف هر <title>، meta robots و link canonical دیگر از خروجی wp_head. */
    public static function sanitize_head( string $html ): string {
        $html = (string) preg_replace( '#<title\b[^>]*>.*?</title>\s*#is', '', $html );
        $html = (string) preg_replace( '#<meta\b[^>]*\bname\s*=\s*["\']?robots["\']?[^>]*>\s*#i', '', $html );
        $html = (string) preg_replace( '#<link\b[^>]*\brel\s*=\s*["\']?canonical["\']?[^>]*>\s*#i', '', $html );
        return $html;
    }
}
