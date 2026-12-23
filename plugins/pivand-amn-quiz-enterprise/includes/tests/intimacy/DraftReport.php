<?php
namespace PsychAssessments\Tests\Intimacy;

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-intimacy-needs-engine.php';
require_once __DIR__ . '/class-intimacy-needs-analysis.php';
require_once __DIR__ . '/class-intimacy-needs-report.php';

/**
 * Backward-compatible draft wrapper around the print-friendly Report builder.
 * No scripts, no external dependencies. Draft — not for clinical use.
 */
final class DraftReport {

    const LABELS = [
        'emotional'       => 'عاطفی',
        'psychological'   => 'روان‌شناختی',
        'intellectual'    => 'عقلانی',
        'sexual'          => 'جنسی',
        'spiritual'       => 'معنوی',
        'aesthetic'       => 'زیباشناختی',
        'social'          => 'اجتماعی ـ تفریحی',
        'physical'        => 'جسمی',
        'minimum_minutes' => 'حداقل زمان',
        'desired_minutes' => 'زمان دلخواه',
    ];

    public static function renderComparison( array $a, array $b ): string {
        $first  = Engine::calculate( $a );
        $second = Engine::calculate( $b );
        return Report::comparison( $first, $second, 'همسر اول', 'همسر دوم' );
    }
}
