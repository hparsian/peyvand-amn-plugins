<?php
namespace PsychAssessments\Tests;

use PsychAssessments\Tests\Intimacy\Engine;
use PsychAssessments\Tests\Intimacy\QuestionBank;
use PsychAssessments\Tests\Intimacy\Analysis;
use PsychAssessments\Tests\Intimacy\Report;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * پرسشنامه زمینه‌یابی نیازهای صمیمیت همسران (Intimacy Needs Survey — 42 items)
 *
 * Scientific source: «تکنیک‌های افزایش صمیمیت در زوج‌درمانی»، صفحات ۴۸ تا ۶۱.
 *
 * Registration is disabled by default and stays behind the feature flag
 * `psy_enable_intimacy_needs_assessment` (filter or option, value '1').
 * The scoring key for receptivity/reciprocity and the physical C item is still
 * pending scientific confirmation, so clinical use stays blocked.
 */
class IntimacyNeeds extends \PsychAssessments\Core\BaseTest {

    const FEATURE_FLAG = 'psy_enable_intimacy_needs_assessment';

    public function get_id(): string {
        return Engine::TEST_ID;
    }

    public function get_name(): string {
        return 'پرسشنامه زمینه‌یابی نیازهای صمیمیت همسران';
    }

    public function get_description(): string {
        return 'ابزار ۴۲ سؤالی صمیمیت زوجین در هشت حوزه و سه مؤلفه مستقل (شدت نیاز، رضایت از پذیرندگی، رضایت از تقابل) به‌همراه بخش مستقل صمیمیت زمانی. منبع: صفحات ۴۸ تا ۶۱. وضعیت: پیش‌نویس — غیرفعال برای استفاده بالینی تا تأیید کلید نمره‌گذاری.';
    }

    public function get_version(): string {
        return Engine::TEST_VERSION;
    }

    public function get_category(): string {
        return 'relationship';
    }

    /** No Chart.js canvas: reports use print-friendly HTML tables/bars. */
    public function needs_chart(): bool {
        return false;
    }

    public function get_scale(): array {
        return [
            'min'    => 1,
            'max'    => 10,
            'labels' => QuestionBank::options()[1]['labels'],
        ];
    }

    /** @return array<int,string> 42 questions; time questions included */
    public function get_questions(): array {
        return QuestionBank::questions();
    }

    public function get_schema_labels(): array {
        return QuestionBank::domain_labels();
    }

    public function get_domain_labels(): array {
        return QuestionBank::domain_labels();
    }

    /** @return array<string,string> domain id => Persian label (alias) */
    public function get_test_domain_labels(): array {
        return QuestionBank::domain_labels();
    }

    /** Per-question scale (Likert 1..10, boolean 0/1, duration 0..1440). */
    public function get_question_scales(): array {
        return QuestionBank::options();
    }

    /** @return array<int,string> question id => likert|boolean|duration */
    public function get_question_types(): array {
        return QuestionBank::types();
    }

    /** @return array<int,array{id:string,label:string,intro:string,questions:array}> 9 stages */
    public function get_sections(): array {
        return QuestionBank::sections();
    }

    /** True when the feature flag is explicitly enabled. */
    public static function is_enabled(): bool {
        $flag = false;
        if ( function_exists( 'apply_filters' ) ) {
            $flag = apply_filters( self::FEATURE_FLAG, false );
        }
        if ( ! $flag && function_exists( 'get_option' ) ) {
            $flag = get_option( self::FEATURE_FLAG, '0' ) === '1';
        }
        return (bool) $flag;
    }

    /** Clinical use additionally requires a confirmed scoring key. */
    public static function is_clinically_ready(): bool {
        try {
            return Engine::is_clinically_ready();
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /** Register only when the feature flag is on. */
    public static function maybe_register(): void {
        if ( ! self::is_enabled() ) {
            return;
        }
        try {
            // Validate the bank before exposing the test.
            QuestionBank::questions();
        } catch ( \Throwable $e ) {
            if ( function_exists( 'psy_log' ) ) {
                psy_log( 'error', 'intimacy_needs', 'question bank unavailable', [ 'error' => $e->getMessage() ] );
            }
            return;
        }
        \PsychAssessments\Core\Registry::register( new self() );
    }

    /** Sensitive data must not be stored in plaintext. */
    public function requires_encryption_at_rest(): bool {
        return true;
    }

    /** Do not e-mail raw answers/scores for this highly sensitive test. */
    public function send_answers_by_email(): bool {
        return false;
    }

    public function get_clinical_notice(): string {
        return '⚠️ این پرسشنامه در وضعیت پیش‌نویس علمی است. نمره‌گذاری رضایت از پذیرندگی، رضایت از تقابل و حوزه جسمی هنوز تکمیل نشده و نتیجه برای تصمیم‌گیری بالینی فعال نیست.';
    }

    /** Strict validation — never clamps invalid answers. */
    public function validate_answers( array $answers ): array {
        return Engine::validate_answers( $answers );
    }

    /** Normalize a single answer or return null when invalid. */
    public function normalize_answer( int $qid, $value ) {
        return Engine::normalize_answer( $qid, $value );
    }

    public function calculate( array $answers ): array {
        return Engine::calculate( $answers );
    }

    public function render_report( array $data, object $session ): string {
        // Support passing raw answers as a fallback for previews.
        if ( ! isset( $data['domains'] ) && isset( $data['answers'] ) && is_array( $data['answers'] ) ) {
            $data = Engine::calculate( $data['answers'] );
        }
        if ( ! isset( $data['domains'] ) ) {
            $data = Engine::calculate( $data );
        }
        return Report::individual( $data, $session );
    }

    /**
     * Couple report from two stored result arrays.
     * Caller MUST verify clinician capability and explicit couple linkage.
     */
    public static function render_comparison( array $first, array $second, string $name1 = 'همسر اول', string $name2 = 'همسر دوم', string $advisor_note = '' ): string {
        return Report::comparison( $first, $second, $name1, $name2, $advisor_note );
    }

    /** Descriptive couple analysis data (no HTML). */
    public static function compare_results( array $first, array $second, string $name1 = 'همسر اول', string $name2 = 'همسر دوم', string $advisor_note = '' ): array {
        return Analysis::couple( $first, $second, $name1, $name2, $advisor_note );
    }

    /** Individual descriptive analysis data. */
    public static function analyze(array $result): array {
        return Analysis::individual( $result );
    }
}
