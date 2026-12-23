<?php
namespace PsychAssessments\Tests\Intimacy;

/**
 * Descriptive individual and couple analysis.
 *
 * Rules:
 * - No diagnostic labels, norms, or invented cut-offs.
 * - No combined "relationship health" score.
 * - Scoring follows figure 3-1 (pp. 59–60): N=A×B, S=C×B,
 *   receptivity=(C÷A)×100, reciprocity=(E÷D)×100.
 * - Physical C item is missing from the printed form; its receptivity stays null.
 * - Scores are never compared between different people as "normal/abnormal".
 */
final class Analysis {

    /** Per-domain clinical language and communication exercise. */
    public static function domain_guidance(): array {
        return [
            'emotional' => [
                'focus'    => 'همدلی، بیان احساسات و گوش‌دادن فعال',
                'exercise' => 'تمرین روزانه‌ی ۱۰ دقیقه گفت‌وگوی احساسی: هر همسر یک تجربه‌ی روز را بیان کند و همسر دیگر بدون قضاوت و بدون پیشنهاد، فقط آن را بازگو کند («شنیدم که گفتی...»).',
            ],
            'psychological' => [
                'focus'    => 'اعتماد، امنیت روانی و خودافشایی',
                'exercise' => 'تمرین خودافشایی تدریجی: هر نفر یک نگرانی یا امید شخصی را در سطحی که احساس امنیت می‌کند با همسرش در میان بگذارد و طرف مقابل فقط با پرسش‌های باز پاسخ دهد.',
            ],
            'intellectual' => [
                'focus'    => 'احترام به افکار و تفاوت دیدگاه‌ها',
                'exercise' => 'تمرین «دیدگاه من / دیدگاه تو»: درباره‌ی یک موضوع اختلافی، هر نفر دو دقیقه دیدگاه خود را بدون قطع کردن توضیح دهد و دیگری ابتدا آن را خلاصه کند.',
            ],
            'sexual' => [
                'focus'    => 'گفت‌وگو درباره‌ی نیازها، رضایت و مرزهای فردی',
                'exercise' => 'تمرین گفت‌وگوی محترمانه درباره‌ی نیازها و مرزها: هر نفر یک نیاز و یک مرز خود را با جمله‌های «من» بیان کند و طرف مقابل بدون داوری گوش دهد؛ توقف در هر زمان که یکی از دو نفر لازم بداند محترم است.',
            ],
            'physical' => [
                'focus'    => 'ابراز محبت جسمانی با رضایت طرفین',
                'exercise' => 'تمرین آغوش یا تماس جسمانی غیرجنسی کوتاه با توافق قبلی و امکان «نه گفتن» بدون دلخوری؛ هر نفر می‌تواند محبت جسمانی را پیشنهاد دهد یا رد کند.',
            ],
            'spiritual' => [
                'focus'    => 'احترام به ارزش‌ها و باورهای متفاوت',
                'exercise' => 'تمرین گفت‌وگو درباره‌ی ارزش‌ها: هر نفر یک ارزش یا تجربه‌ی معنوی مهم را بیان کند و همسر دیگر با کنجکاوی و احترام پرسش کند، بدون تلاش برای متقاعد کردن.',
            ],
            'aesthetic' => [
                'focus'    => 'اشتراک تجربه‌های هنری، طبیعت و زیبایی',
                'exercise' => 'تمرین تجربه‌ی زیباشناختی مشترک: هر هفته یک فعالیت کوتاه (پارک، موسیقی، عکاسی، تماشای یک اثر هنری) را با هم تجربه کنید و برداشت خود را برای هم بازگو کنید.',
            ],
            'social' => [
                'focus'    => 'فعالیت‌های مشترک و تجربه‌های مثبت',
                'exercise' => 'تمرین برنامه‌ریزی مشترک: هر نفر یک فعالیت اجتماعی ـ تفریحی پیشنهاد دهد و هر دو درباره‌ی زمان و شرایط آن با هم توافق کنند.',
            ],
        ];
    }

    private static function fa_label( string $domain ): string {
        $labels = QuestionBank::domain_labels();
        return $labels[ $domain ] ?? $domain;
    }

    /**
     * Build individual descriptive analysis from a computed result.
     */
    public static function individual( array $result ): array {
        $domains  = (array) ( $result['domains'] ?? [] );
        $guidance = self::domain_guidance();
        $order    = QuestionBank::domain_order();

        $per_domain = [];
        $need_values = [];

        foreach ( $order as $domain ) {
            $row = (array) ( $domains[ $domain ] ?? [] );
            $need = $row['need'] ?? null;
            $raw_sat = $row['raw_satisfaction'] ?? null;
            $receptivity = $row['receptivity'] ?? null;
            $reciprocity = $row['reciprocity'] ?? null;

            if ( $need !== null ) {
                $need_values[ $domain ] = (int) $need;
            }

            $g = $guidance[ $domain ] ?? [ 'focus' => '', 'exercise' => '' ];
            $strengths = [];
            $areas = [];
            $comparison = '';

            if ( $need === null && $raw_sat === null && $receptivity === null && $reciprocity === null ) {
                $comparison = 'نمره‌ی این حوزه به دلیل پاسخ ناقص یا نامعتبر محاسبه نشده است.';
            } else {
                $parts = [];
                if ( $need !== null ) {
                    $parts[] = 'شدت نیاز (A×B): ' . $need;
                }
                if ( $raw_sat !== null ) {
                    $parts[] = 'نمره خام رضایت (C×B): ' . $raw_sat;
                }
                if ( $receptivity !== null ) {
                    $parts[] = 'رضایت از پذیرندگی ((C×B)÷(A×B)×100): ' . number_format( (float) $receptivity, 1 ) . '٪';
                }
                if ( $reciprocity !== null ) {
                    $parts[] = 'رضایت از تقابل ((E÷D)×100): ' . number_format( (float) $reciprocity, 1 ) . '٪';
                }
                $comparison = implode( '؛ ', $parts ) . '. مقادیر توصیفی‌اند و نقطه‌ی برش جمعیتی ندارند.';

                if ( $receptivity === null ) {
                    $areas[] = 'رضایت از پذیرندگی این حوزه محاسبه نمی‌شود: سؤال نقش C در فرم چاپی حوزه جسمی وجود ندارد.';
                } elseif ( $receptivity >= 100 ) {
                    $strengths[] = 'رضایت از پذیرندگی گزارش‌شده برابر یا بیشتر از شدت نیاز است (' . number_format( (float) $receptivity, 1 ) . '٪).';
                } else {
                    $areas[] = 'رضایت از پذیرندگی کمتر از ۱۰۰٪ است؛ پذیرش گزارش‌شده از همسر کمتر از شدت نیاز است (' . number_format( (float) $receptivity, 1 ) . '٪).';
                }

                if ( $reciprocity === null ) {
                    $areas[] = 'رضایت از تقابل این حوزه به دلیل پاسخ ناقص محاسبه نمی‌شود.';
                } elseif ( $reciprocity >= 100 ) {
                    $strengths[] = 'رضایت از تقابل گزارش‌شده برابر یا بیشتر از اهمیت گزارش‌شده است (' . number_format( (float) $reciprocity, 1 ) . '٪).';
                } else {
                    $areas[] = 'رضایت از تقابل کمتر از ۱۰۰٪ است؛ پاسخ‌دهی همسر کمتر از اهمیت گزارش‌شده‌ی این حوزه است (' . number_format( (float) $reciprocity, 1 ) . '٪).';
                }
            }

            $per_domain[ $domain ] = [
                'label'          => self::fa_label( $domain ),
                'need'           => $need,
                'raw_satisfaction' => $raw_sat,
                'receptivity'    => $receptivity,
                'reciprocity'    => $reciprocity,
                'comparison_fa'  => $comparison,
                'focus'          => $g['focus'],
                'strengths'      => $strengths,
                'areas_to_explore' => $areas,
                'session_topic'  => 'گفت‌وگو درباره‌ی ' . self::fa_label( $domain ) . ' و ' . $g['focus'],
                'exercise'       => $g['exercise'],
            ];
        }

        $highest = [];
        if ( ! empty( $need_values ) ) {
            $max = max( $need_values );
            foreach ( $need_values as $domain => $value ) {
                if ( $value === $max ) {
                    $highest[] = $domain;
                }
            }
        }

        $time = (array) ( $result['time'] ?? [] );
        $time_analysis = self::time_analysis( $time );

        return [
            'domains'               => $per_domain,
            'highest_need_domains'  => $highest,
            'highest_need_labels'   => array_map( static fn( $d ) => self::fa_label( $d ), $highest ),
            'raw_satisfaction_note' => 'رضایت از پذیرندگی از (C×B)÷(A×B)×100 و رضایت از تقابل از (E÷D)×100 محاسبه می‌شود (شکل ۳-۱). حوزه‌ی جسمی در فرم چاپی فقط چهار سؤال دارد؛ سؤال نقش C وجود ندارد، بنابراین رضایت خام و رضایت از پذیرندگی این حوزه و مجموع رضایت از پذیرندگی «نامشخص» می‌ماند.',
            'time_analysis'         => $time_analysis,
            'notes'                 => [
                'تفاوت نمرات به‌تنهایی نشانه‌ی اختلال یا ناسازگاری نیست.',
                'افزایش شدت نیاز به‌تنهایی به معنای بهبود یا بدتر شدن رابطه نیست.',
                'این تحلیل ابزار کمک‌بالینی است و جایگزین ارزیابی تخصصی و مصاحبه‌ی بالینی نیست.',
            ],
        ];
    }

    private static function time_analysis( array $time ): array {
        $satisfied = $time['satisfied'] ?? null;
        $min = $time['minimum_minutes'] ?? null;
        $des = $time['desired_minutes'] ?? null;
        $review = ! empty( $time['review_recommended'] );

        $lines = [];
        if ( $satisfied === null ) {
            $lines[] = 'پاسخ به کفایت زمان فعلی: نامشخص.';
        } else {
            $lines[] = $satisfied
                ? 'پاسخ‌دهنده زمان فعلی مشترک را برای صمیمیت کافی گزارش کرده است.'
                : 'پاسخ‌دهنده زمان فعلی مشترک را برای صمیمیت کافی ندانسته است.';
        }
        $lines[] = $min === null
            ? 'حداقل زمان روزانه‌ی موردنیاز: نامشخص.'
            : 'حداقل زمان روزانه‌ی موردنیاز: ' . Engine::format_duration( $min ) . ' (' . $min . ' دقیقه).';
        $lines[] = $des === null
            ? 'زمان مطلوب روزانه: نامشخص.'
            : 'زمان مطلوب روزانه: ' . Engine::format_duration( $des ) . ' (' . $des . ' دقیقه).';
        if ( $review ) {
            $lines[] = 'زمان مطلوب کمتر از حداقل زمان موردنیاز گزارش شده است؛ بازبینی پاسخ‌دهنده در جلسه توصیه می‌شود.';
        }

        return [
            'satisfied'          => $satisfied,
            'minimum_minutes'    => $min,
            'desired_minutes'    => $des,
            'minimum_text'       => Engine::format_duration( $min ),
            'desired_text'       => Engine::format_duration( $des ),
            'review_recommended' => $review,
            'lines'              => $lines,
        ];
    }

    /**
     * Descriptive couple comparison. Caller MUST have verified clinician
     * authorization and an explicit couple link (same couple record).
     */
    public static function couple( array $first, array $second, string $name1 = 'همسر اول', string $name2 = 'همسر دوم', string $advisor_note = '' ): array {
        $labels = QuestionBank::domain_labels();
        $order  = QuestionBank::domain_order();
        $d1     = (array) ( $first['domains'] ?? [] );
        $d2     = (array) ( $second['domains'] ?? [] );

        $charts = [ 'need' => [], 'receptivity' => [], 'reciprocity' => [] ];
        foreach ( $order as $domain ) {
            foreach ( [ 'need', 'receptivity', 'reciprocity' ] as $key ) {
                $x = $d1[ $domain ][ $key ] ?? null;
                $y = $d2[ $domain ][ $key ] ?? null;
                $charts[ $key ][] = [
                    'domain'     => $domain,
                    'label'      => $labels[ $domain ] ?? $domain,
                    'first'      => $x,
                    'second'     => $y,
                    'difference' => ( $x !== null && $y !== null ) ? round( (float) $x - (float) $y, 1 ) : null,
                ];
            }
        }

        $time = [ 'minimum_minutes' => [], 'desired_minutes' => [] ];
        $t1 = (array) ( $first['time'] ?? [] );
        $t2 = (array) ( $second['time'] ?? [] );
        foreach ( [ 'minimum_minutes', 'desired_minutes' ] as $key ) {
            $x = $t1[ $key ] ?? null;
            $y = $t2[ $key ] ?? null;
            $time[ $key ] = [
                'measure'    => $key,
                'first'      => $x,
                'second'     => $y,
                'difference' => ( $x !== null && $y !== null ) ? ( (int) $x - (int) $y ) : null,
            ];
        }

        // Similarities / differences on need scores only.
        $similar = [];
        $different = [];
        $priorities = [];
        foreach ( $charts['need'] as $row ) {
            if ( $row['first'] === null || $row['second'] === null ) {
                continue;
            }
            $abs = abs( (float) $row['difference'] );
            if ( $abs === 0 ) {
                $similar[] = $row['label'];
            } else {
                $different[] = [
                    'domain' => $row['domain'],
                    'label'  => $row['label'],
                    'first'  => $row['first'],
                    'second' => $row['second'],
                    'difference' => $row['difference'],
                    'abs'    => $abs,
                ];
                $priorities[] = [
                    'domain' => $row['domain'],
                    'label'  => $row['label'],
                    'abs'    => $abs,
                    'reason' => 'تفاوت در شدت نیاز گزارش‌شده',
                ];
            }
        }
        usort( $different, static fn( $a, $b ) => $b['abs'] <=> $a['abs'] );
        usort( $priorities, static fn( $a, $b ) => $b['abs'] <=> $a['abs'] );

        // Add the domain(s) with the highest reported need for either spouse
        // (internal ranking only — no population cut-off is invented).
        $domain_max = [];
        foreach ( $order as $domain ) {
            $vals = [];
            $x = $d1[ $domain ]['need'] ?? null;
            $y = $d2[ $domain ]['need'] ?? null;
            if ( $x !== null ) { $vals[] = (int) $x; }
            if ( $y !== null ) { $vals[] = (int) $y; }
            if ( ! empty( $vals ) ) {
                $domain_max[ $domain ] = max( $vals );
            }
        }
        if ( ! empty( $domain_max ) ) {
            $top = max( $domain_max );
            foreach ( $domain_max as $domain => $val ) {
                if ( $val === $top && ! in_array( $domain, array_column( $priorities, 'domain' ), true ) ) {
                    $priorities[] = [
                        'domain' => $domain,
                        'label'  => $labels[ $domain ] ?? $domain,
                        'abs'    => 0,
                        'reason' => 'بالاترین شدت نیاز گزارش‌شده برای یکی از دو همسر (رتبه‌بندی درونی)',
                    ];
                }
            }
        }
        $priorities = array_slice( $priorities, 0, 5 );

        $totals = [
            'need' => [
                'first'  => $first['totals']['need'] ?? null,
                'second' => $second['totals']['need'] ?? null,
                'difference' => ( isset( $first['totals']['need'], $second['totals']['need'] ) && $first['totals']['need'] !== null && $second['totals']['need'] !== null )
                    ? (int) $first['totals']['need'] - (int) $second['totals']['need']
                    : null,
            ],
            'receptivity' => [
                'first'  => $first['totals']['receptivity'] ?? null,
                'second' => $second['totals']['receptivity'] ?? null,
                'difference' => ( isset( $first['totals']['receptivity'], $second['totals']['receptivity'] ) && $first['totals']['receptivity'] !== null && $second['totals']['receptivity'] !== null )
                    ? round( (float) $first['totals']['receptivity'] - (float) $second['totals']['receptivity'], 1 )
                    : null,
            ],
            'reciprocity' => [
                'first'  => $first['totals']['reciprocity'] ?? null,
                'second' => $second['totals']['reciprocity'] ?? null,
                'difference' => ( isset( $first['totals']['reciprocity'], $second['totals']['reciprocity'] ) && $first['totals']['reciprocity'] !== null && $second['totals']['reciprocity'] !== null )
                    ? round( (float) $first['totals']['reciprocity'] - (float) $second['totals']['reciprocity'], 1 )
                    : null,
            ],
        ];

        return [
            'status'              => 'provisional',
            'names'               => [ $name1, $name2 ],
            'charts'              => $charts,
            'time'                => $time,
            'time_satisfaction'   => [ $t1['satisfied'] ?? null, $t2['satisfied'] ?? null ],
            'totals'              => $totals,
            'similarities'        => $similar,
            'differences'         => $different,
            'priorities'          => $priorities,
            'advisor_note'        => $advisor_note,
            'interpretation_fa'   => 'اختلاف نمره‌ها توصیفی است و به معنای ناسازگاری یا مقصر بودن یکی از همسران نیست. رضایت از پذیرندگی و رضایت از تقابل بر پایه‌ی فرمول موقت برگرفته از شکل ۳-۱ نسخه‌ی فارسی محاسبه شده‌اند؛ تطبیق با متن اصلی انگلیسی هنوز انجام نشده است. رضایت از پذیرندگی حوزه‌ی جسمی به دلیل نبود سؤال C در فرم چاپی فارسی نامشخص است.',
            'notes'               => [
                'مقایسه فقط با اتصال صریح پرونده‌ی زوجین و توسط درمانگر مجاز انجام می‌شود.',
                'پاسخ‌های خصوصی هیچ همسر برای همسر دیگر نمایش داده نمی‌شود.',
            ],
        ];
    }
}
