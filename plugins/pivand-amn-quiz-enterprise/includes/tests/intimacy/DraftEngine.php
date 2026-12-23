<?php
namespace PsychAssessments\Tests\Intimacy;

require_once __DIR__ . '/class-intimacy-needs-question-bank.php';
require_once __DIR__ . '/class-intimacy-needs-engine.php';
require_once __DIR__ . '/class-intimacy-needs-analysis.php';

/**
 * Backward-compatible draft wrapper.
 * All scoring now lives in Engine (strict validation, null preservation,
 * versioning). This class is kept only so earlier draft references do not
 * break; it is NOT registered with WordPress and NOT for clinical use.
 */
final class DraftEngine {

    /** Legacy mapping constant (physical C stays null until confirmed). */
    const MAP = [
        'emotional'     => [ 1, 2, 3, 4, 5 ],
        'psychological' => [ 6, 7, 8, 9, 10 ],
        'intellectual'  => [ 11, 12, 13, 14, 15 ],
        'sexual'        => [ 16, 17, 18, 19, 20 ],
        'spiritual'     => [ 25, 26, 27, 28, 29 ],
        'aesthetic'     => [ 30, 31, 32, 33, 34 ],
        'social'        => [ 35, 36, 37, 38, 39 ],
        'physical'      => [ 21, 22, null, 23, 24 ],
    ];

    public static function calculate( array $answers ): array {
        $result = Engine::calculate( $answers );

        $legacy_domains = [];
        foreach ( $result['domains'] as $domain => $row ) {
            $legacy_domains[ $domain ] = [
                'need'             => $row['need'],
                'raw_satisfaction' => $row['raw_satisfaction'],
                'receptivity'      => $row['receptivity'],
                'reciprocity'      => $row['reciprocity'],
            ];
        }

        $missing = array_values( array_unique( array_merge(
            $result['answer_status']['missing'],
            $result['answer_status']['invalid']
        ) ) );
        sort( $missing );

        return [
            'status'            => $result['clinical_use_allowed'] ? 'verified' : 'draft_not_for_clinical_use',
            'test_version'      => $result['test_version'],
            'scoring_version'   => $result['scoring_version'],
            'total'             => null,
            'domains'           => $legacy_domains,
            'totals'            => $result['totals'],
            'time'              => $result['time'],
            'invalid_or_missing' => $missing,
        ];
    }

    public static function individual( array $answers ): array {
        $result = self::calculate( $answers );
        $full   = Engine::calculate( $answers );
        $analysis = Analysis::individual( $full );
        $result['highest_need_domains'] = $analysis['highest_need_domains'];
        $result['analysis'] = $analysis;
        $result['interpretation_fa'] = 'شدت نیاز بیانگر اهمیت گزارش‌شده است، نه اختلال. رضایت از پذیرندگی و تقابل تا تأیید فرمول‌ها قابل تفسیر نیست.';
        return $result;
    }

    /**
     * Caller must independently authorize clinician and verify explicit couple
     * linkage (same couple record).
     */
    public static function compare( array $first, array $second ): array {
        $a = Engine::calculate( $first );
        $b = Engine::calculate( $second );
        return Analysis::couple( $a, $b );
    }
}
