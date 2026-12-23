<?php
/**
 * End-to-end simulation for the Intimacy Needs Survey (no WordPress needed).
 * Run: php tests/intimacy-e2e.php
 *
 * Flow: raw browser-like payload -> strict validation -> scoring -> encrypted
 * at-rest round-trip -> individual report -> second spouse -> couple compare
 * -> offline export + manual entry parity -> negative/security checks.
 */
if ( PHP_SAPI !== 'cli' ) exit( 1 );
define( 'ABSPATH', '/' );

if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $tag, $value, ...$a ) { return $value; } }
if ( ! function_exists( 'get_option' ) ) { function get_option( $name, $default = false ) { return $default; } }
if ( ! function_exists( 'current_time' ) ) { function current_time( $t ) { return $t === 'timestamp' ? time() : '2026-12-23 12:00:00'; } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); } }
if ( ! function_exists( 'sanitize_email' ) ) { function sanitize_email( $e ) { return (string) $e; } }
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( $v ) { return trim( (string) $v ); } }
if ( ! function_exists( 'wp_timezone_string' ) ) { function wp_timezone_string() { return 'UTC'; } }

$plugin = __DIR__ . '/../plugins/pivand-amn-quiz-enterprise/';
require_once $plugin . 'includes/core/interface-test.php';
require_once $plugin . 'includes/core/class-psy-base-test.php';
require_once $plugin . 'includes/core/class-psy-scoring.php';
require_once $plugin . 'includes/core/class-psy-registry.php';
require_once $plugin . 'includes/tests/intimacy/class-intimacy-needs-question-bank.php';
require_once $plugin . 'includes/tests/intimacy/class-intimacy-needs-engine.php';
require_once $plugin . 'includes/tests/intimacy/class-intimacy-needs-analysis.php';
require_once $plugin . 'includes/tests/intimacy/class-intimacy-needs-report.php';
require_once $plugin . 'includes/tests/IntimacyNeeds.php';
require_once $plugin . 'includes/class-psy-offline-export.php';
require_once $plugin . 'includes/class-psy-manual-entry.php';
require_once $plugin . 'includes/core/class-psy-helpers.php';
require_once $plugin . 'includes/tests/CSI.php';
require_once $plugin . 'includes/tests/DAS.php';
require_once $plugin . 'includes/tests/LoveStory.php';

use PsychAssessments\Tests\Intimacy\Engine;
use PsychAssessments\Tests\Intimacy\QuestionBank;
use PsychAssessments\Tests\Intimacy\Report;
use PsychAssessments\Tests\IntimacyNeeds;

$pass = 0; $fail = 0; $failures = [];
$check = function ( string $name, bool $ok, string $detail = '' ) use ( &$pass, &$fail, &$failures ) {
    if ( $ok ) { $pass++; return; }
    $fail++; $failures[] = $name . ( $detail !== '' ? ' — ' . $detail : '' );
};

// ── 1. First spouse: browser-like payload for all 42 questions ─────────────
// Values are chosen so the hand calculation is easy to follow.
$wife = [];
$domain_ids = [
    'emotional' => [1,2,3,4,5], 'psychological' => [6,7,8,9,10], 'intellectual' => [11,12,13,14,15],
    'sexual' => [16,17,18,19,20], 'physical' => [21,22,23,24], 'spiritual' => [25,26,27,28,29],
    'aesthetic' => [30,31,32,33,34], 'social' => [35,36,37,38,39],
];
$i = 0;
foreach ( $domain_ids as $domain => $ids ) {
    if ( $domain === 'physical' ) {
        // A=21, B=22, D=23, E=24 (C missing from printed form)
        $wife[21] = '4'; $wife[22] = '5'; $wife[23] = '6'; $wife[24] = '5';
        continue;
    }
    $a = 3 + ( $i % 4 );      // 3..6
    $b = 4 + ( $i % 3 );      // 4..6
    $c = 5 + ( $i % 5 );      // 5..9
    $d = 2 + ( $i % 4 );      // 2..5
    $e = 4 + ( $i % 3 );      // 4..6
    $wife[ $ids[0] ] = (string) $a;
    $wife[ $ids[1] ] = (string) $b;
    $wife[ $ids[2] ] = (string) $c;
    $wife[ $ids[3] ] = (string) $d;
    $wife[ $ids[4] ] = (string) $e;
    $i++;
}
$wife[40] = 1;                                        // boolean yes, as JS sends
$wife[41] = [ 'hours' => 1, 'minutes' => 30 ];         // minimum 90 min
$wife[42] = [ 'hours' => 2, 'minutes' => 0 ];          // desired 120 min

$validation = Engine::validate_answers( $wife );
$check( 'E2E: full browser payload is valid', $validation['valid'] === true, json_encode( $validation['errors'], JSON_UNESCAPED_UNICODE ) );
$check( 'E2E: normalized set has exactly 42 answers', count( $validation['normalized'] ) === 42 );
$check( 'E2E: yes/no normalized to bool true', $validation['normalized'][40] === true );
$check( 'E2E: durations normalized to arrays', $validation['normalized'][41] === [ 'hours' => 1, 'minutes' => 30 ] && $validation['normalized'][42] === [ 'hours' => 2, 'minutes' => 0 ] );

$result = Engine::calculate( $validation['normalized'] );

// Recompute expected values independently.
$expected_need = 0; $expected_rec_sum = 0.0; $expected_rcp_sum = 0.0; $rec_missing = false;
foreach ( $domain_ids as $domain => $ids ) {
    $a = $validation['normalized'][ $ids[0] ];
    $b = $validation['normalized'][ $ids[1] ];
    if ( $domain === 'physical' ) {
        // items 21–24 map to A, B, D, E; C is missing.
        $d = $validation['normalized'][ $ids[2] ];
        $e = $validation['normalized'][ $ids[3] ];
    } else {
        $d = $validation['normalized'][ $ids[3] ];
        $e = $validation['normalized'][ $ids[4] ];
    }
    $exp_need = $a * $b;
    $expected_need += $exp_need;
    $check( "E2E: $domain need = A×B", $result['domains'][ $domain ]['need'] === $exp_need, (string) $result['domains'][ $domain ]['need'] );
    $exp_rcp = round( ( $e / $d ) * 100, 1 );
    $expected_rcp_sum += $exp_rcp;
    $check( "E2E: $domain reciprocity = E÷D×100", $result['domains'][ $domain ]['reciprocity'] === $exp_rcp );
    if ( $domain === 'physical' ) {
        $check( 'E2E: physical raw satisfaction and receptivity are null', $result['domains']['physical']['raw_satisfaction'] === null && $result['domains']['physical']['receptivity'] === null );
        $check( 'E2E: physical C slot stays null', QuestionBank::map()['physical'][2] === null );
        $rec_missing = true;
    } else {
        $c = $validation['normalized'][ $ids[2] ];
        $exp_raw = $c * $b;
        $exp_rec = round( ( $exp_raw / $exp_need ) * 100, 1 );
        $expected_rec_sum += $exp_rec;
        $check( "E2E: $domain raw satisfaction = C×B", $result['domains'][ $domain ]['raw_satisfaction'] === $exp_raw );
        $check( "E2E: $domain receptivity = (C×B)÷(A×B)×100", $result['domains'][ $domain ]['receptivity'] === $exp_rec, var_export( $result['domains'][ $domain ]['receptivity'], true ) . ' vs ' . $exp_rec );
    }
}
$check( 'E2E: total need matches independent sum', $result['totals']['need'] === $expected_need, (string) $result['totals']['need'] );
$check( 'E2E: receptivity total null because physical C missing', $rec_missing && $result['totals']['receptivity'] === null );
$check( 'E2E: reciprocity total matches independent sum', $result['totals']['reciprocity'] === round( $expected_rcp_sum, 1 ), var_export( $result['totals']['reciprocity'], true ) );
$check( 'E2E: no combined relationship-health total', array_key_exists( 'total', $result ) && $result['total'] === null );
$check( 'E2E: time satisfied true, 90/120 minutes', $result['time']['satisfied'] === true && $result['time']['minimum_minutes'] === 90 && $result['time']['desired_minutes'] === 120 );
$check( 'E2E: desired >= minimum -> no review flag', $result['time']['review_recommended'] === false );
$check( 'E2E: full answers marked complete', $result['answer_status']['complete'] === true );

// ── 2. Encrypted at-rest round-trip (simulated wrapper) + individual report ─
$stored_answers = 'ENC::' . base64_encode( wp_json_encode( $validation['normalized'] ) );
$stored_result  = 'ENC::' . base64_encode( wp_json_encode( $result ) );
$decoded        = json_decode( base64_decode( substr( $stored_result, 5 ) ), true );
$check( 'E2E: stored result is not plaintext JSON', strpos( $stored_result, '"domains"' ) === false );
$check( 'E2E: stored result round-trips to identical domains', json_encode( $decoded['domains'] ) === json_encode( $result['domains'] ) );

$session = (object) [ 'client_name' => 'مراجع آزمایشی', 'client_phone' => '09000000000', 'completed_at' => '2026-12-23 12:00:00' ];
$html = Report::individual( $decoded, $session );
$check( 'E2E: individual report renders RTL', strpos( $html, 'dir="rtl"' ) !== false );
$check( 'E2E: individual report has 4+ panels', substr_count( $html, 'data-panel="' ) >= 4 );
$check( 'E2E: individual report shows percent sign', strpos( $html, '٪' ) !== false );
$check( 'E2E: individual report shows نامشخص for physical receptivity', strpos( $html, 'نامشخص' ) !== false );
$check( 'E2E: individual report is script-free', stripos( $html, '<script' ) === false && stripos( $html, '<canvas' ) === false );
$check( 'E2E: report includes missing-C note', strpos( $html, 'سؤال نقش C' ) !== false );

// ── 3. Second spouse + couple comparison ───────────────────────────────────
$husband = [];
foreach ( $domain_ids as $domain => $ids ) {
    if ( $domain === 'physical' ) {
        $husband[21] = 6; $husband[22] = 7; $husband[23] = 8; $husband[24] = 4;
        continue;
    }
    $husband[ $ids[0] ] = 7; $husband[ $ids[1] ] = 6; $husband[ $ids[2] ] = 5; $husband[ $ids[3] ] = 5; $husband[ $ids[4] ] = 6;
}
$husband[40] = 0; $husband[41] = [ 'hours' => 0, 'minutes' => 45 ]; $husband[42] = [ 'hours' => 0, 'minutes' => 30 ];
$h_val  = Engine::validate_answers( $husband );
$check( 'E2E: second spouse payload valid', $h_val['valid'] === true );
$h_res  = Engine::calculate( $h_val['normalized'] );
$check( 'E2E: second spouse desired < minimum flags review only', $h_res['time']['review_recommended'] === true && $h_res['answer_status']['complete'] === true );
$couple_html = Report::comparison( $decoded, $h_res, 'همسر اول', 'همسر دوم', 'یادداشت آزمایشی مشاور' );
$check( 'E2E: couple report renders with both names and note', strpos( $couple_html, 'همسر اول' ) !== false && strpos( $couple_html, 'همسر دوم' ) !== false && strpos( $couple_html, 'یادداشت آزمایشی مشاور' ) !== false );
$check( 'E2E: couple report shows receptivity percentages', strpos( $couple_html, '٪' ) !== false );
$check( 'E2E: couple report shows physical null', strpos( $couple_html, 'نامشخص' ) !== false );
$check( 'E2E: couple report script-free', stripos( $couple_html, '<script' ) === false );
$couple_data = IntimacyNeeds::compare_results( $decoded, $h_res, 'همسر اول', 'همسر دوم' );
$check( 'E2E: couple charts have 8 rows per component', count( $couple_data['charts']['need'] ) === 8 && count( $couple_data['charts']['receptivity'] ) === 8 && count( $couple_data['charts']['reciprocity'] ) === 8 );
$check( 'E2E: couple totals independent', $couple_data['totals']['need']['first'] === $expected_need && $couple_data['totals']['receptivity']['first'] === null && $couple_data['totals']['reciprocity']['first'] !== null && (float) $couple_data['totals']['reciprocity']['first'] === (float) $result['totals']['reciprocity'] );

// ── 4. Offline export + manual entry round-trip ───────────────────────────
$tobj = new IntimacyNeeds();
$method = new ReflectionMethod( 'Psy_Quiz_Offline_Export', 'build_html' );
$method->setAccessible( true );
$offline_html = $method->invoke(
    null, 'مراجع آزمایشی', 'intimacy_needs', 42, QuestionBank::questions(), $tobj->get_scale(),
    $tobj->get_question_scales(), 'clinic@example.com', $tobj->get_question_types(), $tobj->get_sections()
);
$check( 'E2E: offline export has 42 question cards', substr_count( $offline_html, 'class="q-card"' ) === 42 );
$check( 'E2E: offline export has 2 duration rows', substr_count( $offline_html, 'class="dur-h"' ) === 2 );
$check( 'E2E: offline JS selector is valid template literal', strpos( $offline_html, 'input[name="q_${qnum}"]' ) !== false );
$check( 'E2E: offline empty durations do not auto-answer', strpos( $offline_html, "hsRaw !== '' || msRaw !== ''" ) !== false );

$offline_text = "شناسه آزمون: intimacy_needs\nمراجع: مراجع آزمایشی\n";
foreach ( $wife as $qid => $raw ) {
    if ( $qid === 40 ) {
        $offline_text .= "سوال 40: " . ( $raw ? 'بله' : 'خیر' ) . "\n";
    } elseif ( $qid === 41 ) {
        $offline_text .= "سوال 41: 1 ساعت و 30 دقیقه\n";
    } elseif ( $qid === 42 ) {
        $offline_text .= "سوال 42: 2 ساعت و 0 دقیقه\n";
    } else {
        $offline_text .= "سوال $qid: $raw\n";
    }
}
$parsed = Psy_Quiz_Manual_Entry::parse( $offline_text );
$check( 'E2E: manual parser reads all 42 answers', count( $parsed['answers'] ) === 42 && empty( $parsed['errors'] ), (string) count( $parsed['answers'] ) );
$m_val = Engine::validate_answers( $parsed['answers'] );
$check( 'E2E: manual answers pass strict validation', $m_val['valid'] === true, json_encode( $m_val['errors'], JSON_UNESCAPED_UNICODE ) );
$m_res = Engine::calculate( $m_val['normalized'] );
$check( 'E2E: online and offline totals match exactly', $m_res['totals'] === $result['totals'] );
$check( 'E2E: online and offline per-domain domains match exactly', $m_res['domains'] === $result['domains'] );
$check( 'E2E: online and offline time match exactly', $m_res['time'] === $result['time'] );

// ── 5. Negative / security checks ─────────────────────────────────────────
$tampered = $wife;
$tampered[1] = 11;
$check( 'E2E: out-of-range likert rejected (not clamped)', Engine::validate_answers( $tampered )['valid'] === false );
$tampered = $wife;
$tampered[40] = 'شاید';
$check( 'E2E: invalid boolean rejected', Engine::validate_answers( $tampered )['valid'] === false );
$tampered = $wife;
$tampered[41] = '24:01';
$check( 'E2E: duration beyond 24h rejected', Engine::validate_answers( $tampered )['valid'] === false );
$tampered = $wife;
$tampered[43] = 5;
$check( 'E2E: extra question id rejected', Engine::validate_answers( $tampered )['valid'] === false );
unset( $tampered[43], $tampered[7] );
$check( 'E2E: missing answer rejected', Engine::validate_answers( $tampered )['valid'] === false );
$check( 'E2E: sensitive test requires encryption at rest', $tobj->requires_encryption_at_rest() === true );
$check( 'E2E: sensitive test never emails answers/scores', $tobj->send_answers_by_email() === false );
$check( 'E2E: no Chart.js needed', $tobj->needs_chart() === false );
$check( 'E2E: test registered and enabled by default', IntimacyNeeds::is_enabled() === true );
IntimacyNeeds::maybe_register();
$check( 'E2E: registry exposes intimacy_needs', \PsychAssessments\Core\Registry::get( 'intimacy_needs' ) instanceof IntimacyNeeds );
$check( 'E2E: existing tests still registered (regression)', \PsychAssessments\Core\Registry::get( 'csi' ) !== null && \PsychAssessments\Core\Registry::get( 'das' ) !== null && \PsychAssessments\Core\Registry::get( 'love_story' ) !== null );

echo "E2E PASS: $pass  FAIL: $fail\n";
if ( $fail > 0 ) {
    foreach ( $failures as $f ) echo " - FAIL: $f\n";
    exit( 1 );
}
echo "E2E ALL PASSED\n";
exit( 0 );
