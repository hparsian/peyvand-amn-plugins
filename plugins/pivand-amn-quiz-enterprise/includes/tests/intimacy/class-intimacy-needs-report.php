<?php
namespace PsychAssessments\Tests\Intimacy;

/**
 * Print-friendly, RTL report builder for the intimacy needs assessment.
 *
 * Uses pure HTML tables + inline percentage bars (no JavaScript, no canvas),
 * so the same markup works in the dashboard, browser print, and mPDF export.
 * Every panel has a numeric table fallback; null values are shown as «نامشخص»
 * and are never drawn as zero.
 */
final class Report {

    const CLINIC_NAME = 'کلینیک روان‌شناسی پیوند امن';

    private static function esc( $value ): string {
        return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
    }

    private static function val( $value ): string {
        return $value === null ? 'نامشخص' : self::esc( $value );
    }

    private static function counselor_name(): string {
        $name = function_exists( 'get_option' ) ? (string) get_option( 'psy_exam_therapist_name', '' ) : '';
        if ( trim( $name ) === '' ) {
            $name = 'مهناز خوینی';
        }
        return $name;
    }

    private static function jalali( string $datetime ): string {
        if ( $datetime === '' ) {
            return '---';
        }
        if ( function_exists( 'pa_to_jalali' ) ) {
            return (string) pa_to_jalali( $datetime, 'Y/m/d' );
        }
        return $datetime;
    }

    private static function now_mysql(): string {
        if ( function_exists( 'current_time' ) ) {
            return (string) current_time( 'mysql' );
        }
        return date( 'Y-m-d H:i:s' );
    }

    private static function styles(): string {
        return <<<CSS
.psy-intimacy-report{direction:rtl;text-align:right;font-family:Tahoma,"Vazirmatn",sans-serif;color:#1f2937;line-height:1.9;font-size:13px}
.psy-intimacy-report *{box-sizing:border-box}
.psy-intimacy-head{border:1px solid #d1d5db;border-radius:10px;padding:14px 16px;margin-bottom:14px;background:#f8fafc}
.psy-intimacy-head h2{margin:0 0 4px;font-size:18px}
.psy-intimacy-head .meta{font-size:12px;color:#475569}
.psy-intimacy-banner{border:1px solid #f59e0b;background:#fffbeb;color:#92400e;border-radius:8px;padding:10px 12px;margin:10px 0;font-size:12px}
.psy-intimacy-cards{width:100%;border-collapse:separate;border-spacing:6px;margin:8px 0 14px}
.psy-intimacy-card{border:1px solid #e2e8f0;border-radius:8px;padding:8px 10px;background:#fff;vertical-align:top}
.psy-intimacy-card .k{font-size:11px;color:#64748b}
.psy-intimacy-card .v{font-size:15px;font-weight:bold;color:#0f172a}
.psy-intimacy-panel{border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;margin:14px 0;page-break-inside:avoid;background:#fff}
.psy-intimacy-panel h3{margin:0 0 6px;font-size:15px}
.psy-intimacy-panel .scale{font-size:11px;color:#64748b;margin:0 0 8px}
.psy-intimacy-legend{margin:4px 0 8px;font-size:11px}
.psy-intimacy-dot{display:inline-block;width:10px;height:10px;border-radius:2px;margin-left:4px;vertical-align:middle}
.psy-intimacy-table{width:100%;border-collapse:collapse;font-size:12px}
.psy-intimacy-table th,.psy-intimacy-table td{border:1px solid #e2e8f0;padding:6px 8px;vertical-align:top;text-align:right}
.psy-intimacy-table thead th{background:#f1f5f9;font-weight:bold}
.psy-intimacy-track{width:100%;height:10px;background:#e5e7eb;border-radius:3px;overflow:hidden;margin-top:3px}
.psy-intimacy-fill{height:10px;border-radius:3px}
.psy-intimacy-fill.first{background:#0f766e}
.psy-intimacy-fill.second{background:#e11d48}
.psy-intimacy-fill.single{background:#0f766e}
.psy-intimacy-null{color:#94a3b8;font-size:11px}
.psy-intimacy-analysis{border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;margin:10px 0;page-break-inside:avoid}
.psy-intimacy-analysis h4{margin:0 0 6px;font-size:13px}
.psy-intimacy-analysis ul{margin:4px 18px 6px 0;padding:0}
.psy-intimacy-note{border-right:3px solid #0f766e;background:#f0fdfa;padding:8px 10px;margin:8px 0;font-size:12px}
.psy-intimacy-refs{font-size:11px;color:#64748b;border-top:1px solid #e2e8f0;margin-top:14px;padding-top:8px}
@media print{.psy-intimacy-report{font-size:11px}.psy-intimacy-panel,.psy-intimacy-analysis{page-break-inside:avoid}.psy-intimacy-print-break{page-break-before:always}}
CSS;
    }

    private static function bar( ?float $value, int $max, string $class_name ): string {
        if ( $value === null || $max <= 0 ) {
            return '<div class="psy-intimacy-track" style="width:100%;height:10px;background:#e5e7eb;border-radius:3px;margin-top:3px" aria-hidden="true"></div>';
        }
        $pct   = max( 0, min( 100, ( 100 * $value ) / $max ) );
        $color = $class_name === 'second' ? '#e11d48' : '#0f766e';
        // Inline styles keep bars visible in mPDF, which may ignore embedded <style> tags.
        return '<div class="psy-intimacy-track" style="width:100%;height:10px;background:#e5e7eb;border-radius:3px;margin-top:3px">'
            . '<div class="psy-intimacy-fill ' . self::esc( $class_name ) . '" style="width:' . round( $pct, 1 ) . '%;height:10px;border-radius:3px;background:' . $color . '"></div>'
            . '</div>';
    }

    /**
     * Four standard panels for couple comparison.
     */
    private static function couple_panels( array $couple ): string {
        $names = $couple['names'] ?? [ 'همسر اول', 'همسر دوم' ];
        $html  = '';

        $defs = [
            'need'        => [ 'title' => '۱) شدت نیاز به صمیمیت در هشت حوزه', 'max' => 100, 'unit' => 'از ۱۰۰ (A×B)', 'formula_note' => 'فرمول: N = A × B (شکل ۳-۱)' ],
            'receptivity' => [ 'title' => '۲) رضایت از پذیرندگی در هشت حوزه', 'max' => 100, 'unit' => 'درصد — (C×B)÷(A×B)×100', 'formula_note' => 'فرمول از شکل ۳-۱؛ حوزه جسمی نامشخص است (سؤال C در فرم چاپی وجود ندارد). نوار تا ۱۰۰٪ پر می‌شود و عدد می‌تواند بیش از ۱۰۰٪ باشد.' ],
            'reciprocity' => [ 'title' => '۳) رضایت از تقابل در هشت حوزه', 'max' => 100, 'unit' => 'درصد — (E÷D)×100', 'formula_note' => 'فرمول از شکل ۳-۱. نوار تا ۱۰۰٪ پر می‌شود و عدد می‌تواند بیش از ۱۰۰٪ باشد.' ],
        ];

        foreach ( $defs as $key => $def ) {
            $rows = (array) ( $couple['charts'][ $key ] ?? [] );
            $html .= '<section class="psy-intimacy-panel" data-panel="' . self::esc( $key ) . '">';
            $html .= '<h3>' . self::esc( $def['title'] ) . '</h3>';
            $html .= '<p class="scale">مقیاس: ۰ تا ' . self::esc( $def['max'] ) . ' — ' . self::esc( $def['unit'] ) . ' | ' . self::esc( $def['formula_note'] ) . '</p>';
            $html .= '<div class="psy-intimacy-legend">'
                . '<span class="psy-intimacy-dot" style="background:#0f766e"></span>' . self::esc( $names[0] )
                . ' &nbsp; <span class="psy-intimacy-dot" style="background:#e11d48"></span>' . self::esc( $names[1] )
                . '</div>';
            $html .= '<table class="psy-intimacy-table"><thead><tr>'
                . '<th scope="col">حوزه</th>'
                . '<th scope="col">' . self::esc( $names[0] ) . '</th>'
                . '<th scope="col">' . self::esc( $names[1] ) . '</th>'
                . '<th scope="col">اختلاف (اول منهای دوم)</th>'
                . '</tr></thead><tbody>';
            foreach ( $rows as $row ) {
                $html .= '<tr><th scope="row">' . self::esc( $row['label'] ) . '</th>';
                foreach ( [ 'first', 'second' ] as $side ) {
                    $v = $row[ $side ];
                    $cls = $side === 'first' ? 'first' : 'second';
                    $html .= '<td data-value="' . ( $v === null ? '' : self::esc( $v ) ) . '">'
                        . ( $v === null
                            ? '<span class="psy-intimacy-null">نامشخص</span>'
                            : self::esc( $v ) . ' ' . self::bar( (float) $v, (int) $def['max'], $cls ) )
                        . '</td>';
                }
                $diff = $row['difference'];
                $html .= '<td>' . ( $diff === null ? '<span class="psy-intimacy-null">نامشخص</span>' : self::esc( ( $diff > 0 ? '+' : '' ) . $diff ) ) . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table></section>';
        }

        // Panel 4 — time intimacy (minutes; max 1440).
        $html .= '<section class="psy-intimacy-panel" data-panel="time">';
        $html .= '<h3>۴) صمیمیت زمانی (مستقل از سه مؤلفه)</h3>';
        $html .= '<p class="scale">مقیاس: ۰ تا ۱۴۴۰ دقیقه در شبانه‌روز</p>';
        $html .= '<div class="psy-intimacy-legend"><span class="psy-intimacy-dot" style="background:#0f766e"></span>' . self::esc( $names[0] )
            . ' &nbsp; <span class="psy-intimacy-dot" style="background:#e11d48"></span>' . self::esc( $names[1] ) . '</div>';
        $html .= '<table class="psy-intimacy-table"><thead><tr><th scope="col">شاخص زمانی</th><th scope="col">' . self::esc( $names[0] ) . '</th><th scope="col">' . self::esc( $names[1] ) . '</th><th scope="col">اختلاف (دقیقه)</th></tr></thead><tbody>';
        $labels = [ 'minimum_minutes' => 'حداقل زمان روزانه‌ی موردنیاز', 'desired_minutes' => 'زمان مطلوب روزانه' ];
        foreach ( $labels as $key => $label ) {
            $row = $couple['time'][ $key ] ?? [ 'first' => null, 'second' => null, 'difference' => null ];
            $html .= '<tr><th scope="row">' . self::esc( $label ) . '</th>';
            foreach ( [ 'first', 'second' ] as $side ) {
                $v = $row[ $side ];
                $cls = $side === 'first' ? 'first' : 'second';
                if ( $v === null ) {
                    $html .= '<td><span class="psy-intimacy-null">نامشخص</span></td>';
                } else {
                    $html .= '<td>' . self::esc( $v ) . ' دقیقه (' . self::esc( Engine::format_duration( (int) $v ) ) . ')' . self::bar( (int) $v, Engine::MAX_DAILY_MINUTES, $cls ) . '</td>';
                }
            }
            $diff = $row['difference'];
            $html .= '<td>' . ( $diff === null ? '<span class="psy-intimacy-null">نامشخص</span>' : self::esc( ( $diff > 0 ? '+' : '' ) . $diff ) ) . '</td></tr>';
        }
        $ts = $couple['time_satisfaction'] ?? [ null, null ];
        $html .= '<tr><th scope="row">کفایت زمان فعلی برای صمیمیت</th>';
        foreach ( [ 0, 1 ] as $i ) {
            $v = $ts[ $i ] ?? null;
            $html .= '<td>' . ( $v === null ? '<span class="psy-intimacy-null">نامشخص</span>' : ( $v ? 'بله' : 'خیر' ) ) . '</td>';
        }
        $html .= '<td>—</td></tr>';
        $html .= '</tbody></table></section>';

        return $html;
    }

    private static function couple_analysis_html( array $couple ): string {
        $html = '<section class="psy-intimacy-panel" data-panel="analysis"><h3>تحلیل مقایسه‌ای زوجین</h3>';
        $html .= '<p>' . self::esc( $couple['interpretation_fa'] ) . '</p>';

        $html .= '<h4>شباهت‌ها در شدت نیاز</h4>';
        if ( empty( $couple['similarities'] ) ) {
            $html .= '<p class="psy-intimacy-null">حوزه‌ای با نمره‌ی برابر در شدت نیاز گزارش نشده است.</p>';
        } else {
            $html .= '<p>' . self::esc( implode( '، ', $couple['similarities'] ) ) . '</p>';
        }

        $html .= '<h4>تفاوت‌ها در شدت نیاز (از بیشترین اختلاف)</h4>';
        if ( empty( $couple['differences'] ) ) {
            $html .= '<p class="psy-intimacy-null">تفاوتی در شدت نیاز گزارش نشده است.</p>';
        } else {
            $html .= '<table class="psy-intimacy-table"><thead><tr><th>حوزه</th><th>همسر اول</th><th>همسر دوم</th><th>اختلاف</th></tr></thead><tbody>';
            foreach ( $couple['differences'] as $d ) {
                $html .= '<tr><td>' . self::esc( $d['label'] ) . '</td><td>' . self::esc( $d['first'] ) . '</td><td>' . self::esc( $d['second'] ) . '</td><td>' . self::esc( ( $d['difference'] > 0 ? '+' : '' ) . $d['difference'] ) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        $html .= '<h4>اولویت‌های پیشنهادی برای بررسی درمانگر</h4>';
        if ( empty( $couple['priorities'] ) ) {
            $html .= '<p class="psy-intimacy-null">با داده‌های فعلی اولویتی قابل استخراج نیست.</p>';
        } else {
            $html .= '<ul>';
            foreach ( $couple['priorities'] as $p ) {
                $html .= '<li>' . self::esc( $p['label'] ) . ' — ' . self::esc( $p['reason'] ) . '</li>';
            }
            $html .= '</ul>';
        }

        $html .= '<div class="psy-intimacy-note"><strong>یادداشت اختصاصی مشاور:</strong> ';
        $html .= trim( (string) ( $couple['advisor_note'] ?? '' ) ) === ''
            ? '<span class="psy-intimacy-null">ثبت نشده است.</span>'
            : nl2br( self::esc( $couple['advisor_note'] ) );
        $html .= '</div>';

        $html .= '<ul>';
        foreach ( (array) ( $couple['notes'] ?? [] ) as $note ) {
            $html .= '<li>' . self::esc( $note ) . '</li>';
        }
        $html .= '</ul></section>';
        return $html;
    }

    /**
     * Render a couple comparison report.
     */
    public static function comparison( array $first, array $second, string $name1 = 'همسر اول', string $name2 = 'همسر دوم', string $advisor_note = '' ): string {
        $couple = Analysis::couple( $first, $second, $name1, $name2, $advisor_note );
        $now = self::now_mysql();

        $html  = '<article class="psy-intimacy-report" dir="rtl" lang="fa">';
        $html .= '<style>' . self::styles() . '</style>';
        $html .= '<div class="psy-intimacy-head">';
        $html .= '<h2>' . self::esc( self::CLINIC_NAME ) . ' — گزارش مقایسه‌ای پرسشنامه زمینه‌یابی نیازهای صمیمیت همسران</h2>';
        $html .= '<div class="meta">مشاور: ' . self::esc( self::counselor_name() ) . ' | تاریخ تهیه: ' . self::esc( self::jalali( $now ) ) . '</div>';
        $html .= '<div class="meta">مراجع اول: ' . self::esc( $name1 ) . ' | مراجع دوم: ' . self::esc( $name2 ) . '</div>';
        $html .= '<div class="meta">نسخه آزمون: ' . self::esc( Engine::TEST_VERSION ) . ' | نسخه نمره‌گذاری: ' . self::esc( $first['scoring_version'] ?? Engine::SCORING_VERSION ) . ' | منبع: صفحات ۴۸ تا ۶۱</div>';
        $html .= '</div>';
        $html .= '<div class="psy-intimacy-banner">⚠️ وضعیت موقت — فرمول‌های شدت نیاز، رضایت خام، رضایت از پذیرندگی و رضایت از تقابل از شکل ۳-۱ نسخه‌ی فارسی (صفحات ۵۹–۶۰) گرفته شده‌اند و هنوز با متن اصلی انگلیسی فصل ۳ کتاب تطبیق نشده‌اند. تعداد سؤالات حوزه‌های جسمی و معنوی هم باید با منبع انگلیسی بررسی شود. سؤال نقش C در فرم چاپی فارسی حوزه‌ی جسمی وجود ندارد؛ رضایت خام و رضایت از پذیرندگی این حوزه و مجموع رضایت از پذیرندگی «نامشخص» است.</div>';

        $html .= self::couple_panels( $couple );

        // Totals table
        $html .= '<section class="psy-intimacy-panel" data-panel="totals"><h3>مجموع‌های مستقل سه مؤلفه</h3>';
        $html .= '<table class="psy-intimacy-table"><thead><tr><th>مؤلفه</th><th>' . self::esc( $name1 ) . '</th><th>' . self::esc( $name2 ) . '</th><th>اختلاف</th></tr></thead><tbody>';
        foreach ( [ 'need' => 'مجموع شدت نیاز', 'receptivity' => 'مجموع رضایت از پذیرندگی', 'reciprocity' => 'مجموع رضایت از تقابل' ] as $key => $label ) {
            $t = $couple['totals'][ $key ] ?? [ 'first' => null, 'second' => null, 'difference' => null ];
            $html .= '<tr><th scope="row">' . self::esc( $label ) . '</th><td>' . self::val( $t['first'] ) . '</td><td>' . self::val( $t['second'] ) . '</td><td>' . self::val( $t['difference'] ) . '</td></tr>';
        }
        $html .= '</tbody></table></section>';

        $html .= self::couple_analysis_html( $couple );
        $html .= '<div class="psy-intimacy-refs">منبع ابزار: «تکنیک‌های افزایش صمیمیت در زوج‌درمانی»، صفحات ۴۸ تا ۶۱ (دستورالعمل اجرا، حوزه‌ها، شکل ۳-۱ و شکل ۳-۲). '
            . 'صمیمیت زمانی بخش چهارم و مستقل است و در مجموع سه مؤلفه وارد نمی‌شود. هیچ نمره‌ی ترکیبی سلامت رابطه محاسبه نمی‌شود. '
            . 'مجوز استفاده‌ی دیجیتال از ابزار و ترجمه باید پیش از انتشار بررسی و ثبت شود.</div>';
        $html .= '</article>';
        return $html;
    }

    /**
     * Render an individual report.
     */
    public static function individual( array $result, object $session ): string {
        $analysis = Analysis::individual( $result );
        $domains  = (array) ( $result['domains'] ?? [] );
        $time     = (array) ( $result['time'] ?? [] );
        $client   = (string) ( $session->client_name ?? ( $session->patient_name ?? '---' ) );
        $phone    = (string) ( $session->client_phone ?? ( $session->patient_phone ?? '' ) );
        $date     = self::jalali( (string) ( $session->completed_at ?? '' ) );
        $note     = (string) ( $session->advisor_note ?? '' );

        $html  = '<article class="psy-intimacy-report" dir="rtl" lang="fa">';
        $html .= '<style>' . self::styles() . '</style>';
        $html .= '<div class="psy-intimacy-head">';
        $html .= '<h2>' . self::esc( self::CLINIC_NAME ) . ' — پرسشنامه زمینه‌یابی نیازهای صمیمیت همسران</h2>';
        $html .= '<div class="meta">مشاور: ' . self::esc( self::counselor_name() ) . '</div>';
        $html .= '<div class="meta">نام مراجع: ' . self::esc( $client ) . ( $phone !== '' ? ' | شماره تماس: ' . self::esc( $phone ) : '' ) . '</div>';
        $html .= '<div class="meta">تاریخ تکمیل: ' . self::esc( $date ) . ' | نسخه آزمون: ' . self::esc( $result['test_version'] ?? Engine::TEST_VERSION ) . ' | نسخه نمره‌گذاری: ' . self::esc( $result['scoring_version'] ?? Engine::SCORING_VERSION ) . '</div>';
        $html .= '</div>';
        $html .= '<div class="psy-intimacy-banner">⚠️ وضعیت موقت — فرمول‌های شدت نیاز، رضایت خام، رضایت از پذیرندگی و رضایت از تقابل از شکل ۳-۱ نسخه‌ی فارسی (صفحات ۵۹–۶۰) گرفته شده‌اند و هنوز با متن اصلی انگلیسی فصل ۳ کتاب تطبیق نشده‌اند. تعداد سؤالات حوزه‌های جسمی و معنوی هم باید با منبع انگلیسی بررسی شود. سؤال نقش C در فرم چاپی فارسی حوزه‌ی جسمی وجود ندارد؛ رضایت خام و رضایت از پذیرندگی این حوزه و مجموع رضایت از پذیرندگی «نامشخص» است و نباید صفر تفسیر شود.</div>';

        // Summary cards.
        $cards = [
            [ 'شدت نیاز (مجموع ۸ حوزه)', self::val( $result['totals']['need'] ?? null ) . ( ( $result['totals']['need'] ?? null ) !== null ? ' از ۸۰۰' : '' ) ],
            [ 'رضایت از پذیرندگی', self::val( $result['totals']['receptivity'] ?? null ) ],
            [ 'رضایت از تقابل', self::val( $result['totals']['reciprocity'] ?? null ) ],
            [ 'صمیمیت زمانی', isset( $time['satisfied'] ) && $time['satisfied'] !== null ? ( $time['satisfied'] ? 'زمان فعلی کافی: بله' : 'زمان فعلی کافی: خیر' ) : 'نامشخص' ],
        ];
        $html .= '<table class="psy-intimacy-cards"><tr>';
        foreach ( $cards as $card ) {
            $html .= '<td class="psy-intimacy-card"><div class="k">' . self::esc( $card[0] ) . '</div><div class="v">' . self::esc( $card[1] ) . '</div></td>';
        }
        $html .= '</tr></table>';

        // Chart 1 — need intensity (individual).
        $html .= '<section class="psy-intimacy-panel" data-panel="need"><h3>۱) شدت نیاز به صمیمیت در هشت حوزه</h3>';
        $html .= '<p class="scale">مقیاس: ۰ تا ۱۰۰ برای هر حوزه (N = A × B؛ شکل ۳-۱) | مجموع ۸ حوزه: ۸ تا ۸۰۰</p>';
        $html .= '<table class="psy-intimacy-table"><thead><tr><th>حوزه</th><th>شدت نیاز</th></tr></thead><tbody>';
        foreach ( QuestionBank::domain_order() as $domain ) {
            $need = $domains[ $domain ]['need'] ?? null;
            $label = QuestionBank::domain_labels()[ $domain ] ?? $domain;
            $html .= '<tr><th scope="row">' . self::esc( $label ) . '</th><td data-value="' . ( $need === null ? '' : self::esc( $need ) ) . '">'
                . ( $need === null ? '<span class="psy-intimacy-null">نامشخص</span>' : self::esc( $need ) . ' ' . self::bar( (int) $need, 100, 'single' ) )
                . '</td></tr>';
        }
        $html .= '</tbody></table></section>';

        // Charts 2 & 3 — receptivity and reciprocity percentages (figure 3-1).
        foreach ( [
            'receptivity' => [ '۲) رضایت از پذیرندگی در هشت حوزه', 'فرمول: (C×B)÷(A×B)×100 (شکل ۳-۱)؛ حوزه جسمی نامشخص است (سؤال C در فرم چاپی وجود ندارد). نوار تا ۱۰۰٪ پر می‌شود و عدد می‌تواند بیش از ۱۰۰٪ باشد.' ],
            'reciprocity' => [ '۳) رضایت از تقابل در هشت حوزه', 'فرمول: (E÷D)×100 (شکل ۳-۱). نوار تا ۱۰۰٪ پر می‌شود و عدد می‌تواند بیش از ۱۰۰٪ باشد.' ],
        ] as $key => $def ) {
            $html .= '<section class="psy-intimacy-panel" data-panel="' . self::esc( $key ) . '"><h3>' . self::esc( $def[0] ) . '</h3>';
            $html .= '<p class="scale">' . self::esc( $def[1] ) . '</p>';
            $html .= '<table class="psy-intimacy-table"><thead><tr><th>حوزه</th><th>مقدار</th></tr></thead><tbody>';
            foreach ( QuestionBank::domain_order() as $domain ) {
                $value = $domains[ $domain ][ $key ] ?? null;
                $label = QuestionBank::domain_labels()[ $domain ] ?? $domain;
                $html .= '<tr><th scope="row">' . self::esc( $label ) . '</th><td>'
                    . ( $value === null ? '<span class="psy-intimacy-null">نامشخص</span>' : self::esc( $value ) . '٪ ' . self::bar( (float) $value, 100, 'single' ) )
                    . '</td></tr>';
            }
            $html .= '</tbody></table></section>';
        }

        // Chart 4 — time intimacy.
        $html .= '<section class="psy-intimacy-panel" data-panel="time"><h3>۴) صمیمیت زمانی (مستقل از سه مؤلفه)</h3>';
        $html .= '<p class="scale">مقیاس: ۰ تا ۱۴۴۰ دقیقه در شبانه‌روز</p>';
        $html .= '<table class="psy-intimacy-table"><thead><tr><th>شاخص</th><th>مقدار</th></tr></thead><tbody>';
        foreach ( [ 'minimum_minutes' => 'حداقل زمان روزانه‌ی موردنیاز', 'desired_minutes' => 'زمان مطلوب روزانه' ] as $key => $label ) {
            $v = $time[ $key ] ?? null;
            $html .= '<tr><th scope="row">' . self::esc( $label ) . '</th><td>'
                . ( $v === null ? '<span class="psy-intimacy-null">نامشخص</span>' : self::esc( $v ) . ' دقیقه (' . self::esc( Engine::format_duration( (int) $v ) ) . ')' . self::bar( (int) $v, Engine::MAX_DAILY_MINUTES, 'single' ) )
                . '</td></tr>';
        }
        $sat = $time['satisfied'] ?? null;
        $html .= '<tr><th scope="row">کفایت زمان فعلی برای صمیمیت</th><td>' . ( $sat === null ? '<span class="psy-intimacy-null">نامشخص</span>' : ( $sat ? 'بله' : 'خیر' ) ) . '</td></tr>';
        if ( ! empty( $time['review_recommended'] ) ) {
            $html .= '<tr><th scope="row">بازبینی پاسخ</th><td>زمان مطلوب کمتر از حداقل زمان موردنیاز است؛ بازبینی پاسخ‌دهنده توصیه می‌شود.</td></tr>';
        }
        $html .= '</tbody></table></section>';

        // Raw satisfaction table (available raw score only).
        $html .= '<section class="psy-intimacy-panel" data-panel="raw-satisfaction"><h3>نمره خام رضایت (S = C × B)</h3>';
        $html .= '<p class="scale">این نمره، نمره خام رابطه‌ی (۲) در شکل ۳-۱ است و درصد رضایت محسوب نمی‌شود؛ حوزه‌ی جسمی به دلیل نبود سؤال نقش C محاسبه نمی‌شود.</p>';
        $html .= '<table class="psy-intimacy-table"><thead><tr><th>حوزه</th><th>شدت نیاز (A×B)</th><th>نمره خام رضایت (C×B)</th></tr></thead><tbody>';
        foreach ( QuestionBank::domain_order() as $domain ) {
            $need = $domains[ $domain ]['need'] ?? null;
            $raw  = $domains[ $domain ]['raw_satisfaction'] ?? null;
            $label = QuestionBank::domain_labels()[ $domain ] ?? $domain;
            $html .= '<tr><th scope="row">' . self::esc( $label ) . '</th><td>' . self::val( $need ) . '</td><td>' . self::val( $raw ) . '</td></tr>';
        }
        $html .= '</tbody></table></section>';

        // Individual domain analysis.
        $html .= '<h3>تحلیل تخصصی فردی</h3>';
        foreach ( QuestionBank::domain_order() as $domain ) {
            $a = $analysis['domains'][ $domain ];
            $html .= '<section class="psy-intimacy-analysis" data-domain="' . self::esc( $domain ) . '">';
            $html .= '<h4>' . self::esc( $a['label'] ) . ' — ' . self::esc( $a['focus'] ) . '</h4>';
            $html .= '<ul>';
            $html .= '<li>شدت نیاز: ' . self::val( $a['need'] ) . '</li>';
            $html .= '<li>نمره خام رضایت: ' . self::val( $a['raw_satisfaction'] ) . '</li>';
            $html .= '<li>رضایت از پذیرندگی: ' . self::val( $a['receptivity'] ) . ( $a['receptivity'] !== null ? '٪' : '' ) . ' — رضایت از تقابل: ' . self::val( $a['reciprocity'] ) . ( $a['reciprocity'] !== null ? '٪' : '' ) . '</li>';
            $html .= '</ul>';
            $html .= '<p>' . self::esc( $a['comparison_fa'] ) . '</p>';
            if ( ! empty( $a['strengths'] ) ) {
                $html .= '<p><strong>نقاط قوت گزارش‌شده:</strong> ' . self::esc( implode( ' ', $a['strengths'] ) ) . '</p>';
            }
            if ( ! empty( $a['areas_to_explore'] ) ) {
                $html .= '<p><strong>حوزه‌های قابل بررسی:</strong></p><ul>';
                foreach ( $a['areas_to_explore'] as $area ) {
                    $html .= '<li>' . self::esc( $area ) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= '<p><strong>موضوع پیشنهادی جلسه مشاوره:</strong> ' . self::esc( $a['session_topic'] ) . '</p>';
            $html .= '<p><strong>تمرین ارتباطی:</strong> ' . self::esc( $a['exercise'] ) . '</p>';
            $html .= '</section>';
        }

        // Highest need domains.
        if ( ! empty( $analysis['highest_need_labels'] ) ) {
            $html .= '<div class="psy-intimacy-note"><strong>بالاترین شدت نیاز گزارش‌شده در میان حوزه‌ها (مقایسه درونی، بدون نقطه برش):</strong> ' . self::esc( implode( '، ', $analysis['highest_need_labels'] ) ) . '</div>';
        }

        // Time analysis.
        $html .= '<section class="psy-intimacy-panel" data-panel="time-analysis"><h3>تحلیل صمیمیت زمانی</h3><ul>';
        foreach ( $analysis['time_analysis']['lines'] as $line ) {
            $html .= '<li>' . self::esc( $line ) . '</li>';
        }
        $html .= '</ul></section>';

        // Advisor note.
        $html .= '<div class="psy-intimacy-note"><strong>یادداشت مشاور:</strong> ' . ( trim( $note ) === '' ? '<span class="psy-intimacy-null">ثبت نشده است.</span>' : nl2br( self::esc( $note ) ) ) . '</div>';

        // Limitations.
        $html .= '<section class="psy-intimacy-panel" data-panel="limitations"><h3>محدودیت‌ها و توضیحات</h3><ul>';
        foreach ( $analysis['notes'] as $note_line ) {
            $html .= '<li>' . self::esc( $note_line ) . '</li>';
        }
        $html .= '<li>' . self::esc( $analysis['raw_satisfaction_note'] ) . '</li>';
        $html .= '<li>صمیمیت زمانی بخش چهارم و مستقل است و در مجموع سه مؤلفه وارد نمی‌شود.</li>';
        $html .= '<li>هیچ نمره کلی ترکیبی تحت عنوان سلامت رابطه محاسبه یا گزارش نمی‌شود.</li>';
        $html .= '</ul></section>';

        $html .= '<div class="psy-intimacy-refs">منبع ابزار: «تکنیک‌های افزایش صمیمیت در زوج‌درمانی»، صفحات ۴۸ تا ۶۱ (صفحات ۴۸–۴۹ دستورالعمل اجرا، ۵۰–۵۷ حوزه‌ها و سؤالات، ۵۸ صمیمیت زمانی، ۵۹–۶۰ شکل ۳-۱، ۶۱ شکل ۳-۲). '
            . 'متن سؤالات با صفحات ۵۰–۵۷ تطبیق داده شد؛ سؤال نقش C در حوزه‌ی جسمی در فرم چاپی وجود ندارد. مجوز استفاده‌ی دیجیتال پیش از انتشار باید ثبت شود.</div>';
        $html .= '</article>';
        return $html;
    }

    /**
     * Short summary line for e-mails / listings (no sensitive answers).
     */
    public static function summary_text( array $result ): string {
        $need = $result['totals']['need'] ?? null;
        $time = $result['time'] ?? [];
        $rec = $result['totals']['receptivity'] ?? null;
        $rcp = $result['totals']['reciprocity'] ?? null;
        return 'شدت نیاز (مجموع ۸ حوزه): ' . ( $need === null ? 'نامشخص' : $need )
            . ' | رضایت از پذیرندگی: ' . ( $rec === null ? 'نامشخص' : $rec . '٪' )
            . ' | رضایت از تقابل: ' . ( $rcp === null ? 'نامشخص' : $rcp . '٪' )
            . ' | صمیمیت زمانی: حداقل ' . ( isset( $time['minimum_minutes'] ) && $time['minimum_minutes'] !== null ? $time['minimum_minutes'] . ' دقیقه' : 'نامشخص' )
            . '، مطلوب ' . ( isset( $time['desired_minutes'] ) && $time['desired_minutes'] !== null ? $time['desired_minutes'] . ' دقیقه' : 'نامشخص' );
    }
}
