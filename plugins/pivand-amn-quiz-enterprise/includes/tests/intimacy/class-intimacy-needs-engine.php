<?php
namespace PsychAssessments\Tests\Intimacy;

/**
 * Strict scoring engine for the Spousal Intimacy Needs Survey.
 *
 * Verified from the printed book, figure 3-1 (pp. 59–60) and p. 58:
 *   Need intensity:            N = A × B
 *   Raw satisfaction score:    S = C × B
 *   Receptivity percentage:    R = (S ÷ N) × 100 = (C ÷ A) × 100
 *   Reciprocity percentage:    T = (E ÷ D) × 100
 *
 * Still missing from the printed form (kept as NULL, never guessed):
 *   - C item of the physical domain (pp. 54 has only 4 items: A, B, D, E)
 *
 * The engine never clamps invalid answers, never divides by zero, and never
 * invents a combined "relationship health" total.
 */
final class Engine {

    const TEST_ID         = 'intimacy_needs';
    const TEST_VERSION    = '1.0.0';
    const SCORING_VERSION = '1.0.0';
    const MAX_DAILY_MINUTES = 1440;

    /** @return array<string,array<string,mixed>> documented formula registry */
    public static function formula_registry(): array {
        return [
            'need_intensity' => [
                'symbol' => 'N',
                'formula' => 'A × B',
                'status' => 'provisional_from_persian_figure_3_1',
                'source' => 'صفحات ۵۹–۶۰، شکل ۳-۱ نسخه فارسی (موقت؛ متن اصلی انگلیسی هنوز تطبیق نشده)',
                'range'  => '1..100 برای هر حوزه؛ مجموع ۸ حوزه: 8..800',
            ],
            'raw_satisfaction' => [
                'symbol' => 'S',
                'formula' => 'C × B',
                'status' => 'provisional_from_persian_figure_3_1',
                'source' => 'صفحات ۵۹–۶۰، شکل ۳-۱ نسخه فارسی (موقت؛ متن اصلی انگلیسی هنوز تطبیق نشده)',
                'range'  => '1..100 برای هفت حوزه؛ حوزه جسمی نامشخص (C نامعلوم)',
            ],
            'receptivity_satisfaction' => [
                'symbol' => 'R',
                'formula' => '(S ÷ N) × 100 = (C × B) ÷ (A × B) × 100 = (C ÷ A) × 100',
                'status' => 'provisional_from_persian_figure_3_1',
                'source' => 'صفحات ۵۹–۶۰، شکل ۳-۱ نسخه فارسی (شاخص رضایت) و صفحه ۵۸ (موقت)',
                'range'  => '۰ تا ۱۰۰۰٪ برای هر حوزه؛ حوزه جسمی نامشخص (C نامعلوم)',
            ],
            'reciprocity_satisfaction' => [
                'symbol' => 'T',
                'formula' => '(E ÷ D) × 100',
                'status' => 'provisional_from_persian_figure_3_1',
                'source' => 'صفحات ۵۹–۶۰، شکل ۳-۱ نسخه فارسی (انتظار رضایت تقابلی) و صفحه ۵۸ (موقت)',
                'range'  => '۰ تا ۱۰۰۰٪ برای هر حوزه',
            ],
            'physical_item_c' => [
                'symbol' => 'C(physical)',
                'formula' => null,
                'status' => 'missing_item_in_printed_form',
                'source' => 'صفحه ۵۴ و شکل ۳-۱ (صفحه ۶۰) بخش VIII: فرم چاپی حوزه جسمی چهار سؤال دارد (۲۱ تا ۲۴)؛ سؤال نقش C در کتاب وجود ندارد',
                'range'  => null,
            ],
        ];
    }

    /** True only when every formula needed for clinical use is confirmed. */
    public static function is_clinically_ready(): bool {
        foreach ( self::formula_registry() as $formula ) {
            // Only a formula confirmed against the original English source may pass.
            if ( ( $formula['status'] ?? '' ) !== 'confirmed_against_english_source' ) {
                return false;
            }
        }
        return true;
    }

    /** Convert Persian/Arabic digits to ASCII digits (no other changes). */
    public static function normalize_digits( string $value ): string {
        return strtr( $value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ] );
    }

    /** Strict non-negative integer parser. Floats, arrays, booleans are rejected. */
    private static function strict_int( $value, int $min, int $max ): ?int {
        if ( is_int( $value ) ) {
            $n = $value;
        } elseif ( is_string( $value ) ) {
            $s = trim( self::normalize_digits( $value ) );
            if ( $s === '' || ! preg_match( '/^[0-9]+$/D', $s ) ) {
                return null;
            }
            $n = (int) $s;
        } else {
            return null;
        }
        return ( $n >= $min && $n <= $max ) ? $n : null;
    }

    /** Strict Likert 1..10 parser. Never clamps. */
    public static function parse_likert( $value ): ?int {
        return self::strict_int( $value, 1, 10 );
    }

    /** Strict boolean parser (true/false, 1/0, بله/خیر). */
    public static function parse_boolean( $value ): ?bool {
        if ( is_bool( $value ) ) {
            return $value;
        }
        if ( $value === 1 || $value === 0 ) {
            return $value === 1;
        }
        if ( is_string( $value ) ) {
            $s = trim( $value );
            $s = self::normalize_digits( $s );
            $lower = strtolower( $s );
            if ( in_array( $lower, [ '1', 'true', 'yes', 'بله', 'بلی', 'آری' ], true ) ) {
                return true;
            }
            if ( in_array( $lower, [ '0', 'false', 'no', 'خیر', 'نه' ], true ) ) {
                return false;
            }
        }
        return null;
    }

    /**
     * Strict duration parser. Accepts ['hours'=>h,'minutes'=>m], "HH:MM", or
     * "X ساعت و Y دقیقه". Returns ['hours'=>int,'minutes'=>int] or null.
     * Total daily time must stay between 0 and 1440 minutes.
     */
    public static function parse_duration( $value ): ?array {
        if ( is_array( $value ) ) {
            $h = self::strict_int( $value['hours'] ?? null, 0, 24 );
            $m = self::strict_int( $value['minutes'] ?? null, 0, 59 );
            if ( $h === null || $m === null ) {
                return null;
            }
        } elseif ( is_string( $value ) ) {
            $s = trim( self::normalize_digits( $value ) );

            if ( preg_match( '/^([0-9]{1,2})\s*:\s*([0-9]{1,2})$/D', $s, $m1 ) ) {
                $h = (int) $m1[1];
                $m = (int) $m1[2];
                if ( $h > 24 || $m > 59 ) {
                    return null;
                }
            } elseif ( preg_match( '/^([0-9]{1,2})\s*(?:ساعت|ساعتها|ساعت‌)\s*(?:و\s*)?([0-9]{1,2})?\s*(?:دقیقه)?$/u', $s, $m2 ) ) {
                $h = (int) $m2[1];
                $m = isset( $m2[2] ) && $m2[2] !== '' ? (int) $m2[2] : 0;
                if ( $h > 24 || $m > 59 ) {
                    return null;
                }
            } else {
                return null;
            }
        } else {
            return null;
        }

        if ( ( $h * 60 + $m ) > self::MAX_DAILY_MINUTES ) {
            return null;
        }
        return [ 'hours' => $h, 'minutes' => $m ];
    }

    public static function duration_minutes( ?array $duration ): ?int {
        if ( $duration === null ) {
            return null;
        }
        return ( (int) $duration['hours'] * 60 ) + (int) $duration['minutes'];
    }

    public static function format_duration( ?int $minutes ): ?string {
        if ( $minutes === null ) {
            return null;
        }
        $h = intdiv( $minutes, 60 );
        $m = $minutes % 60;
        return $h . ' ساعت و ' . $m . ' دقیقه';
    }

    /** Normalize a single answer according to its question type. */
    public static function normalize_answer( int $qid, $value ) {
        $types = QuestionBank::types();
        $type  = $types[ $qid ] ?? null;
        if ( $type === 'likert' ) {
            return self::parse_likert( $value );
        }
        if ( $type === 'boolean' ) {
            return self::parse_boolean( $value );
        }
        if ( $type === 'duration' ) {
            return self::parse_duration( $value );
        }
        return null;
    }

    /**
     * Strictly validate a full answer set against all 42 questions.
     *
     * @return array{valid:bool,normalized:array<int,mixed>,errors:array<int,string>,missing:array<int,int>,invalid:array<int,int>}
     */
    public static function validate_answers( array $answers ): array {
        $types    = QuestionBank::types();
        $normalized = [];
        $errors   = [];
        $missing  = [];
        $invalid  = [];

        // Reject unknown or malformed keys.
        foreach ( array_keys( $answers ) as $key ) {
            $int_key = is_int( $key ) ? $key : ( preg_match( '/^[0-9]+$/D', (string) $key ) ? (int) $key : -1 );
            if ( $int_key < 1 || $int_key > 42 || ! isset( $types[ $int_key ] ) ) {
                $errors[ $int_key ] = 'شناسه سؤال نامعتبر است.';
            }
        }

        foreach ( $types as $qid => $type ) {
            $raw = $answers[ $qid ] ?? ( $answers[ (string) $qid ] ?? null );
            if ( $raw === null || $raw === '' || ( is_array( $raw ) && empty( $raw ) ) ) {
                $missing[] = $qid;
                $errors[ $qid ] = 'پاسخ این سؤال الزامی است.';
                continue;
            }
            $value = self::normalize_answer( $qid, $raw );
            if ( $value === null ) {
                $invalid[] = $qid;
                if ( $type === 'likert' ) {
                    $errors[ $qid ] = 'پاسخ باید عدد صحیح بین ۱ تا ۱۰ باشد.';
                } elseif ( $type === 'boolean' ) {
                    $errors[ $qid ] = 'پاسخ باید «بله» یا «خیر» باشد.';
                } else {
                    $errors[ $qid ] = 'زمان باید به شکل ساعت (۰ تا ۲۴) و دقیقه (۰ تا ۵۹) و حداکثر ۲۴ ساعت در روز باشد.';
                }
                continue;
            }
            $normalized[ $qid ] = $value;
        }

        ksort( $normalized );
        return [
            'valid'      => empty( $errors ),
            'normalized' => $normalized,
            'errors'     => $errors,
            'missing'    => $missing,
            'invalid'    => $invalid,
        ];
    }

    private static function total_or_null( array $rows, string $key ): ?int {
        $sum = 0;
        foreach ( $rows as $row ) {
            if ( $row[ $key ] === null ) {
                return null;
            }
            $sum += (int) $row[ $key ];
        }
        return $sum;
    }

    /** Sum percentage scores; null when any domain score is missing. */
    private static function percent_total_or_null( array $rows, string $key ): ?float {
        $sum = 0.0;
        foreach ( $rows as $row ) {
            if ( $row[ $key ] === null ) {
                return null;
            }
            $sum += (float) $row[ $key ];
        }
        return round( $sum, 1 );
    }

    /**
     * Calculate all scores. Invalid answers become null (never clamped).
     */
    public static function calculate( array $answers ): array {
        $normalized = [];
        foreach ( QuestionBank::types() as $qid => $type ) {
            $raw = $answers[ $qid ] ?? ( $answers[ (string) $qid ] ?? null );
            $normalized[ $qid ] = $raw === null ? null : self::normalize_answer( $qid, $raw );
        }

        $map        = QuestionBank::map();
        $order      = QuestionBank::domain_order();
        $domains    = [];
        $missing    = [];
        $invalid    = [];

        foreach ( QuestionBank::types() as $qid => $type ) {
            $raw = $answers[ $qid ] ?? ( $answers[ (string) $qid ] ?? null );
            if ( $raw === null || $raw === '' || ( is_array( $raw ) && empty( $raw ) ) ) {
                $missing[] = $qid;
            } elseif ( $normalized[ $qid ] === null ) {
                $invalid[] = $qid;
            }
        }

        foreach ( $order as $domain ) {
            $ids = $map[ $domain ] ?? [ null, null, null, null, null ];
            [ $qa, $qb, $qc, $qd, $qe ] = array_pad( $ids, 5, null );

            $a = $qa !== null ? ( $normalized[ $qa ] ?? null ) : null;
            $b = $qb !== null ? ( $normalized[ $qb ] ?? null ) : null;
            $c = $qc !== null ? ( $normalized[ $qc ] ?? null ) : null;
            $d = $qd !== null ? ( $normalized[ $qd ] ?? null ) : null;
            $e = $qe !== null ? ( $normalized[ $qe ] ?? null ) : null;

            $need = ( $a !== null && $b !== null ) ? ( $a * $b ) : null;
            // S = C × B — only when C exists (physical C is missing → null).
            $raw_satisfaction = ( $c !== null && $b !== null ) ? ( $c * $b ) : null;
            // R = (S ÷ N) × 100 = (C ÷ A) × 100 (figure 3-1 index row).
            $receptivity = ( $raw_satisfaction !== null && $need !== null && $need > 0 )
                ? round( ( $raw_satisfaction / $need ) * 100, 1 )
                : null;
            // T = (E ÷ D) × 100 (figure 3-1 reciprocity row).
            $reciprocity = ( $d !== null && $e !== null && $d > 0 )
                ? round( ( $e / $d ) * 100, 1 )
                : null;

            $domains[ $domain ] = [
                'need'             => $need,
                'raw_satisfaction' => $raw_satisfaction,
                'receptivity'      => $receptivity,
                'reciprocity'      => $reciprocity,
                'items'            => [
                    'A' => $qa, 'B' => $qb, 'C' => $qc, 'D' => $qd, 'E' => $qe,
                ],
                'values'           => [
                    'A' => $a, 'B' => $b, 'C' => $c, 'D' => $d, 'E' => $e,
                ],
            ];
        }

        $sat_raw = $answers[40] ?? ( $answers['40'] ?? null );
        $satisfied = ( $sat_raw === null || $sat_raw === '' ) ? null : self::parse_boolean( $sat_raw );

        $min_dur = $normalized[41] ?? null;
        $des_dur = $normalized[42] ?? null;
        $min_minutes = self::duration_minutes( is_array( $min_dur ) ? $min_dur : null );
        $des_minutes = self::duration_minutes( is_array( $des_dur ) ? $des_dur : null );

        $review_recommended = ( $min_minutes !== null && $des_minutes !== null && $des_minutes < $min_minutes );

        $totals = [
            'need'        => self::total_or_null( $domains, 'need' ),
            // Sum of the eight domain percentages; null while physical C is missing.
            'receptivity' => self::percent_total_or_null( $domains, 'receptivity' ),
            // All eight domains have D and E, so this total is always available for a full answer set.
            'reciprocity' => self::percent_total_or_null( $domains, 'reciprocity' ),
        ];

        return [
            'test_id'             => self::TEST_ID,
            'test_version'        => self::TEST_VERSION,
            'scoring_version'     => self::SCORING_VERSION,
            'scoring_status'      => self::is_clinically_ready() ? 'confirmed' : 'provisional',
            'clinical_use_allowed'=> self::is_clinically_ready(),
            'total'               => null, // no combined health score is invented
            'domains'             => $domains,
            'totals'              => $totals,
            'raw_satisfaction_total' => self::total_or_null( $domains, 'raw_satisfaction' ),
            'time'                => [
                'satisfied'                  => $satisfied,
                'minimum'                    => is_array( $min_dur ) ? $min_dur : null,
                'desired'                    => is_array( $des_dur ) ? $des_dur : null,
                'minimum_minutes'            => $min_minutes,
                'desired_minutes'            => $des_minutes,
                'review_recommended'         => $review_recommended,
                'desired_less_than_minimum'  => $review_recommended,
            ],
            'formulas'            => self::formula_registry(),
            'answer_status'       => [
                'complete' => empty( $missing ) && empty( $invalid ),
                'missing'  => array_values( array_unique( $missing ) ),
                'invalid'  => array_values( array_unique( $invalid ) ),
            ],
        ];
    }
}
