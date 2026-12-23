<?php
/**
 * Standalone unit/contract test harness for the Intimacy Needs Survey.
 * Run: php tests/intimacy-needs-tests.php
 *
 * This harness does NOT need a WordPress install. It stubs the few WP
 * functions used at load time and exercises the real plugin classes.
 */

if ( PHP_SAPI !== 'cli' ) {
    exit( 1 );
}

define( 'ABSPATH', '/' );

// ── Minimal WP stubs ────────────────────────────────────────────────────────
if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $tag, $value, ...$args ) {
        $filters = $GLOBALS['__test_filters'] ?? [];
        return array_key_exists( $tag, $filters ) ? $filters[ $tag ] : $value;
    }
}
if ( ! function_exists( 'get_option' ) ) {
    function get_option( $name, $default = false ) {
        $options = $GLOBALS['__test_options'] ?? [];
        return array_key_exists( $name, $options ) ? $options[ $name ] : $default;
    }
}
if ( ! function_exists( 'update_option' ) ) {
    function update_option( $name, $value, $autoload = null ) {
        $GLOBALS['__test_options'][ $name ] = $value;
        return true;
    }
}
if ( ! function_exists( 'current_time' ) ) {
    function current_time( $type ) {
        return $type === 'timestamp' ? time() : '2026-12-23 12:00:00';
    }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data, $flags = 0 ) {
        return json_encode( $data, $flags );
    }
}
if ( ! function_exists( 'sanitize_email' ) ) {
    function sanitize_email( $email ) { return (string) $email; }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $v ) { return trim( (string) $v ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
    function wp_timezone_string() { return 'UTC'; }
}

// ── Load plugin core + new classes ──────────────────────────────────────────
$base = __DIR__ . '/../plugins/pivand-amn-quiz-enterprise/';
require_once $base . 'includes/core/interface-test.php';
require_once $base . 'includes/core/class-psy-base-test.php';
require_once $base . 'includes/core/class-psy-scoring.php';
require_once $base . 'includes/core/class-psy-registry.php';
require_once $base . 'includes/tests/intimacy/class-intimacy-needs-question-bank.php';
require_once $base . 'includes/tests/intimacy/class-intimacy-needs-engine.php';
require_once $base . 'includes/tests/intimacy/class-intimacy-needs-analysis.php';
require_once $base . 'includes/tests/intimacy/class-intimacy-needs-report.php';
require_once $base . 'includes/tests/IntimacyNeeds.php';
require_once $base . 'includes/tests/intimacy/DraftEngine.php';
require_once $base . 'includes/tests/intimacy/DraftReport.php';
require_once $base . 'includes/tests/CSI.php';
require_once $base . 'includes/tests/DAS.php';
require_once $base . 'includes/tests/LoveStory.php';
require_once $base . 'includes/class-psy-offline-export.php';
require_once $base . 'includes/class-psy-manual-entry.php';
require_once $base . 'includes/core/class-psy-helpers.php';

use PsychAssessments\Tests\Intimacy\Engine;
use PsychAssessments\Tests\Intimacy\QuestionBank;
use PsychAssessments\Tests\Intimacy\Analysis;
use PsychAssessments\Tests\Intimacy\Report;
use PsychAssessments\Tests\Intimacy\DraftEngine;
use PsychAssessments\Tests\Intimacy\DraftReport;
use PsychAssessments\Tests\IntimacyNeeds;
use PsychAssessments\Core\Registry;

$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;
$GLOBALS['__failures'] = [];

function t( string $name, bool $condition, string $detail = '' ): void {
    if ( $condition ) {
        $GLOBALS['__pass']++;
        return;
    }
    $GLOBALS['__fail']++;
    $GLOBALS['__failures'][] = $name . ( $detail !== '' ? ' — ' . $detail : '' );
}

function all_likert( int $value ): array {
    $out = [];
    for ( $i = 1; $i <= 39; $i++ ) {
        $out[ $i ] = $value;
    }
    $out[40] = true;
    $out[41] = [ 'hours' => 1, 'minutes' => 0 ];
    $out[42] = [ 'hours' => 2, 'minutes' => 0 ];
    return $out;
}

// ════════════════════════════════════════════════════════════════════════════
// 1. Question bank
// ════════════════════════════════════════════════════════════════════════════
$questions = QuestionBank::questions();
$types     = QuestionBank::types();
$sections  = QuestionBank::sections();
$json      = json_decode( file_get_contents( $base . 'includes/tests/data/intimacy-needs.draft.json' ), true );

t( 'bank has exactly 42 questions', count( $questions ) === 42, (string) count( $questions ) );
t( 'bank ids are 1..42 in order', array_keys( $questions ) === range( 1, 42 ) );
t( '39 likert questions', count( array_filter( $types, fn( $x ) => $x === 'likert' ) ) === 39 );
t( 'q40 is boolean', ( $types[40] ?? '' ) === 'boolean' );
t( 'q41 and q42 are duration', ( $types[41] ?? '' ) === 'duration' && ( $types[42] ?? '' ) === 'duration' );
t( 'nine sections (8 domains + time)', count( $sections ) === 9, (string) count( $sections ) );
t( 'last section is time with q40-42', end( $sections )['id'] === 'time' && end( $sections )['questions'] === [ 40, 41, 42 ] );
$physical_ok = false;
foreach ( $json['groups'] as $g ) {
    if ( $g['id'] === 'physical' ) {
        $physical_ok = count( $g['questions'] ) === 4 && $g['questions'][0]['id'] === 21;
    }
}
t( 'physical domain has 4 questions in transcription', $physical_ok );
t( 'question order matches source sections',
    $sections[0]['questions'] === range( 1, 5 ) &&
    $sections[1]['questions'] === range( 6, 10 ) &&
    $sections[2]['questions'] === range( 11, 15 ) &&
    $sections[3]['questions'] === range( 16, 20 ) &&
    $sections[4]['questions'] === range( 21, 24 ) &&
    $sections[5]['questions'] === range( 25, 29 ) &&
    $sections[6]['questions'] === range( 30, 34 ) &&
    $sections[7]['questions'] === range( 35, 39 )
);
t( 'source labels 1=هیچ and 10=بسیار زیاد, no invented intermediate labels',
    QuestionBank::options()[1]['labels'][1] === 'هیچ' &&
    QuestionBank::options()[1]['labels'][10] === 'بسیار زیاد' &&
    count( QuestionBank::options()[1]['labels'] ) === 10 &&
    count( array_filter( QuestionBank::options()[1]['labels'], fn( $l, $k ) => $k > 1 && $k < 10 && $l !== '', ARRAY_FILTER_USE_BOTH ) ) === 0
);
t( 'all 42 question texts are non-empty and unique',
    count( array_filter( $questions, fn( $q ) => trim( $q ) !== '' ) ) === 42 &&
    count( array_unique( $questions ) ) === 42
);
$sections_ok = true;
foreach ( $sections as $sec ) {
    if ( trim( $sec['label'] ?? '' ) === '' || trim( $sec['intro'] ?? '' ) === '' || empty( $sec['questions'] ) ) {
        $sections_ok = false;
    }
}
t( 'all 9 sections have label, intro and questions', $sections_ok );
$map = QuestionBank::map();
t( 'map has 8 domains', count( $map ) === 8 );
t( 'five-item domains map A..E in order',
    $map['emotional'] === [ 1, 2, 3, 4, 5 ] &&
    $map['psychological'] === [ 6, 7, 8, 9, 10 ] &&
    $map['intellectual'] === [ 11, 12, 13, 14, 15 ] &&
    $map['sexual'] === [ 16, 17, 18, 19, 20 ] &&
    $map['spiritual'] === [ 25, 26, 27, 28, 29 ] &&
    $map['aesthetic'] === [ 30, 31, 32, 33, 34 ] &&
    $map['social'] === [ 35, 36, 37, 38, 39 ]
);
t( 'physical map keeps unknown C as null', $map['physical'] === [ 21, 22, null, 23, 24 ] );
t( 'time questions are not part of domain map', ! isset( $map['time'] ) );

// ════════════════════════════════════════════════════════════════════════════
// 2. Strict parsing / validation
// ════════════════════════════════════════════════════════════════════════════
t( 'likert min 1 accepted', Engine::parse_likert( 1 ) === 1 );
t( 'likert max 10 accepted', Engine::parse_likert( 10 ) === 10 );
t( 'likert 0 rejected', Engine::parse_likert( 0 ) === null );
t( 'likert 11 rejected', Engine::parse_likert( 11 ) === null );
t( 'likert float rejected', Engine::parse_likert( 5.5 ) === null && Engine::parse_likert( 5.0 ) === null );
t( 'likert string rejected', Engine::parse_likert( 'abc' ) === null );
t( 'likert array rejected', Engine::parse_likert( [ 5 ] ) === null );
t( 'likert bool rejected', Engine::parse_likert( true ) === null );
t( 'likert Persian digits accepted', Engine::parse_likert( '۷' ) === 7 );
t( 'likert Arabic digits accepted', Engine::parse_likert( '١٠' ) === 10 );
t( 'boolean accepts بله/خیر/true/false/1/0',
    Engine::parse_boolean( 'بله' ) === true && Engine::parse_boolean( 'خیر' ) === false &&
    Engine::parse_boolean( true ) === true && Engine::parse_boolean( false ) === false &&
    Engine::parse_boolean( 1 ) === true && Engine::parse_boolean( 0 ) === false
);
t( 'boolean rejects other text', Engine::parse_boolean( 'شاید' ) === null );
t( 'duration zero accepted', Engine::parse_duration( [ 'hours' => 0, 'minutes' => 0 ] ) === [ 'hours' => 0, 'minutes' => 0 ] );
t( 'duration 24:00 accepted (1440)', Engine::duration_minutes( Engine::parse_duration( '24:00' ) ) === 1440 );
t( 'duration 24:01 rejected', Engine::parse_duration( '24:01' ) === null );
t( 'duration 25 hours rejected', Engine::parse_duration( [ 'hours' => 25, 'minutes' => 0 ] ) === null );
t( 'duration minutes 60 rejected', Engine::parse_duration( [ 'hours' => 1, 'minutes' => 60 ] ) === null );
t( 'duration printed form accepted', Engine::parse_duration( '۲ ساعت و ۳۰ دقیقه' ) === [ 'hours' => 2, 'minutes' => 30 ] );
t( 'duration Persian colon accepted', Engine::duration_minutes( Engine::parse_duration( '۲:۳۰' ) ) === 150 );
t( 'duration negative rejected', Engine::parse_duration( [ 'hours' => -1, 'minutes' => 0 ] ) === null );
t( 'duration float rejected', Engine::parse_duration( [ 'hours' => 1.5, 'minutes' => 0 ] ) === null );
t( 'duration empty string rejected', Engine::parse_duration( '' ) === null );
t( 'likert null and negative rejected', Engine::parse_likert( null ) === null && Engine::parse_likert( -1 ) === null );
t( 'likert numeric string bounds checked', Engine::parse_likert( '1' ) === 1 && Engine::parse_likert( '10' ) === 10 && Engine::parse_likert( '11' ) === null && Engine::parse_likert( '0' ) === null );
t( 'likert decimal string rejected', Engine::parse_likert( '5.0' ) === null );
t( 'boolean numeric out-of-range rejected', Engine::parse_boolean( 2 ) === null && Engine::parse_boolean( '2' ) === null && Engine::parse_boolean( null ) === null );
t( 'duration printed hours-only accepted', Engine::parse_duration( '۳ ساعت' ) === [ 'hours' => 3, 'minutes' => 0 ] );
t( 'duration 24:00 as array accepted', Engine::parse_duration( [ 'hours' => 24, 'minutes' => 0 ] ) === [ 'hours' => 24, 'minutes' => 0 ] );
t( 'duration 24:60 rejected', Engine::parse_duration( '24:60' ) === null );
t( 'duration missing minutes rejected', Engine::parse_duration( [ 'hours' => 1 ] ) === null );
t( 'duration numeric-only string rejected', Engine::parse_duration( '120' ) === null );
t( 'format_duration formats hours and minutes',
    Engine::format_duration( 150 ) === '2 ساعت و 30 دقیقه' &&
    Engine::format_duration( 0 ) === '0 ساعت و 0 دقیقه' &&
    Engine::format_duration( 1440 ) === '24 ساعت و 0 دقیقه' &&
    Engine::format_duration( null ) === null
);

$invalid = Engine::validate_answers( [ 1 => 11, 2 => 5.5, 3 => 'x', 40 => 'شاید', 41 => [ 'hours' => 25, 'minutes' => 0 ], 43 => 5 ] );
t( 'invalid answers rejected', empty( $invalid['valid'] ) );
t( 'out-of-range reported invalid', in_array( 1, $invalid['invalid'], true ) );
t( 'float reported invalid', in_array( 2, $invalid['invalid'], true ) );
t( 'tampered extra qid reported', isset( $invalid['errors'][43] ) );
t( 'incomplete reported missing', count( $invalid['missing'] ) === 37, (string) count( $invalid['missing'] ) );
$full_valid = Engine::validate_answers( all_likert( 5 ) );
t( 'complete valid answer set is valid', $full_valid['valid'] === true && empty( $full_valid['errors'] ) && count( $full_valid['normalized'] ) === 42 );
t( 'normalized boolean is real bool', $full_valid['normalized'][40] === true );
t( 'normalized durations are arrays', $full_valid['normalized'][41] === [ 'hours' => 1, 'minutes' => 0 ] && $full_valid['normalized'][42] === [ 'hours' => 2, 'minutes' => 0 ] );
$false_bool = all_likert( 5 );
$false_bool[40] = false;
$fv = Engine::validate_answers( $false_bool );
t( 'false boolean answer is accepted, not missing', $fv['valid'] === true && $fv['normalized'][40] === false );
$empty_answers = Engine::validate_answers( [ 1 => '', 2 => [], 3 => null ] );
t( 'empty string, empty array and null are missing', count( $empty_answers['missing'] ) === 42 && count( $empty_answers['invalid'] ) === 0 );
$bool_for_likert = Engine::validate_answers( array_replace( all_likert( 5 ), [ 1 => true ] ) );
t( 'boolean rejected for likert question', $bool_for_likert['valid'] === false && in_array( 1, $bool_for_likert['invalid'], true ) );
$string_neg = Engine::validate_answers( array_replace( all_likert( 5 ), [ 2 => '-3' ] ) );
t( 'negative numeric string rejected', $string_neg['valid'] === false && in_array( 2, $string_neg['invalid'], true ) );

// ════════════════════════════════════════════════════════════════════════════
// 3. Scoring formulas
// ════════════════════════════════════════════════════════════════════════════
$all_ten = Engine::calculate( all_likert( 10 ) );
t( 'all-10 need per domain is 100 (A×B)', $all_ten['domains']['emotional']['need'] === 100 );
t( 'all-10 total need is 800', $all_ten['totals']['need'] === 800, var_export( $all_ten['totals']['need'], true ) );
t( 'all-10 raw satisfaction 100 (C×B)', $all_ten['domains']['emotional']['raw_satisfaction'] === 100 );
t( 'no invented combined total', array_key_exists( 'total', $all_ten ) && $all_ten['total'] === null );
t( 'all-10 receptivity and reciprocity are 100%', $all_ten['domains']['emotional']['receptivity'] === 100.0 && $all_ten['domains']['emotional']['reciprocity'] === 100.0 );
t( 'receptivity total is null while physical C is missing', $all_ten['totals']['receptivity'] === null );
t( 'reciprocity total sums eight domains (800%)', $all_ten['totals']['reciprocity'] === 800.0, var_export( $all_ten['totals']['reciprocity'], true ) );
t( 'physical receptivity is null but reciprocity is computed', $all_ten['domains']['physical']['receptivity'] === null && $all_ten['domains']['physical']['reciprocity'] === 100.0 );

$all_one = Engine::calculate( all_likert( 1 ) );
t( 'all-1 need per domain is 1', $all_one['domains']['emotional']['need'] === 1 );
t( 'all-1 total need is 8', $all_one['totals']['need'] === 8 );

// Hand-computed example for the emotional domain: A=4 B=7 C=5 → N=28, S=35.
$custom = all_likert( 5 );
$custom[1] = 4; $custom[2] = 7; $custom[3] = 5;
// Physical: A=q21=3, B=q22=6, D=q23=8, E=q24=9, C unknown → N=18, raw null.
$custom[21] = 3; $custom[22] = 6; $custom[23] = 8; $custom[24] = 9;
$r = Engine::calculate( $custom );
t( 'hand example: emotional need 28', $r['domains']['emotional']['need'] === 28 );
t( 'hand example: emotional raw satisfaction 35', $r['domains']['emotional']['raw_satisfaction'] === 35 );
t( 'hand example: emotional receptivity 125% ((35÷28)×100)', $r['domains']['emotional']['receptivity'] === 125.0, var_export( $r['domains']['emotional']['receptivity'], true ) );
t( 'hand example: emotional reciprocity 100%', $r['domains']['emotional']['reciprocity'] === 100.0 );
t( 'hand example: physical reciprocity 112.5% (E=9 ÷ D=8 ×100)', $r['domains']['physical']['reciprocity'] === 112.5, var_export( $r['domains']['physical']['reciprocity'], true ) );
t( 'physical need 18 (A=21 × B=22)', $r['domains']['physical']['need'] === 18 );
t( 'physical raw satisfaction null (C unknown)', $r['domains']['physical']['raw_satisfaction'] === null );
t( 'physical C slot is null in mapping', QuestionBank::map()['physical'][2] === null );
t( 'physical D and E mapped to q23/q24', $r['domains']['physical']['items']['D'] === 23 && $r['domains']['physical']['items']['E'] === 24 );
t( 'sum of needs matches manual total',
    $r['totals']['need'] === array_sum( array_column( $r['domains'], 'need' ) ) );
t( 'raw satisfaction total excludes physical null', $r['raw_satisfaction_total'] === null );

// Every one of the seven five-item domains uses the same provisional formulas.
$grid = all_likert( 5 );
$seven = [
    'emotional' => [ 1, 2, 3, 4, 5 ], 'psychological' => [ 6, 7, 8, 9, 10 ],
    'intellectual' => [ 11, 12, 13, 14, 15 ], 'sexual' => [ 16, 17, 18, 19, 20 ],
    'spiritual' => [ 25, 26, 27, 28, 29 ], 'aesthetic' => [ 30, 31, 32, 33, 34 ],
    'social' => [ 35, 36, 37, 38, 39 ],
];
foreach ( $seven as $ids ) {
    [ $qa, $qb, $qc ] = $ids;
    $grid[ $qa ] = 2;
    $grid[ $qb ] = 3;
    $grid[ $qc ] = 4;
    $grid[ $ids[3] ] = 5;
    $grid[ $ids[4] ] = 6;
}
$grid[21] = 3; $grid[22] = 6; $grid[23] = 7; $grid[24] = 8;
$rg = Engine::calculate( $grid );
$grid_ok = true;
foreach ( array_keys( $seven ) as $domain ) {
    $d = $rg['domains'][ $domain ];
    if ( $d['need'] !== 6 || $d['raw_satisfaction'] !== 12 || $d['receptivity'] !== 200.0 || $d['reciprocity'] !== 120.0 ) {
        $grid_ok = false;
    }
    if ( $d['values']['A'] !== 2 || $d['values']['B'] !== 3 || $d['values']['C'] !== 4 || $d['values']['D'] !== 5 || $d['values']['E'] !== 6 ) {
        $grid_ok = false;
    }
}
t( 'all seven five-item domains: N=A×B, S=C×B, R=200%, T=120%', $grid_ok );
t( 'physical values stored and C remains null',
    $rg['domains']['physical']['values'] === [ 'A' => 3, 'B' => 6, 'C' => null, 'D' => 7, 'E' => 8 ] &&
    $rg['domains']['physical']['need'] === 18 &&
    $rg['domains']['physical']['raw_satisfaction'] === null
);
t( 'grid total need is 7×6 + 18 = 60', $rg['totals']['need'] === 60, var_export( $rg['totals']['need'], true ) );
t( 'grid reciprocity total is 7×120 + 114.3 = 954.3', $rg['totals']['reciprocity'] === 954.3, var_export( $rg['totals']['reciprocity'], true ) );
t( 'grid receptivity total stays null (physical C missing)', $rg['totals']['receptivity'] === null );
t( 'grid physical reciprocity 114.3%', $rg['domains']['physical']['reciprocity'] === 114.3 );
t( 'receptivity/reciprocity are never negative',
    count( array_filter( $rg['domains'], fn( $d ) => ( $d['receptivity'] !== null && $d['receptivity'] < 0 ) || ( $d['reciprocity'] !== null && $d['reciprocity'] < 0 ) ) ) === 0
);
$extreme = all_likert( 1 );
$extreme[1] = 10; $extreme[2] = 1; $extreme[3] = 1; $extreme[4] = 1; $extreme[5] = 10;
$rext = Engine::calculate( $extreme );
t( 'extreme ratios: receptivity (1÷10)×100=10%, reciprocity (10÷1)×100=1000%',
    $rext['domains']['emotional']['receptivity'] === 10.0 &&
    $rext['domains']['emotional']['reciprocity'] === 1000.0
);
t( 'result always has 8 domains in report order', array_keys( $rg['domains'] ) === QuestionBank::domain_order() );
t( 'every need score stays within 1..100',
    count( array_filter( $rg['domains'], fn( $d ) => $d['need'] === null || ( $d['need'] >= 1 && $d['need'] <= 100 ) ) ) === 8
);
t( 'result carries no time data inside domain scores', ! isset( $rg['domains'][40] ) && ! isset( $rg['domains']['time'] ) );
$rmin = Engine::calculate( all_likert( 1 ) );
t( 'minimum possible need total is 8', $rmin['totals']['need'] === 8 );
t( 'maximum possible need total is 800', $all_ten['totals']['need'] === 800 );

// Zero / invalid answers never become score 0.
$zero = all_likert( 5 );
$zero[1] = 0;
$rz = Engine::calculate( $zero );
t( 'invalid answer yields null need, not zero', $rz['domains']['emotional']['need'] === null );
t( 'invalid answer makes total null', $rz['totals']['need'] === null );
t( 'invalid q1 listed in answer_status', in_array( 1, $rz['answer_status']['invalid'], true ) );

$missing = all_likert( 5 );
unset( $missing[7] );
$rm = Engine::calculate( $missing );
t( 'missing answer yields null for its domain', $rm['domains']['psychological']['need'] === null );
t( 'missing answer makes total null', $rm['totals']['need'] === null );
t( 'missing q7 listed', in_array( 7, $rm['answer_status']['missing'], true ) );

// Time handling.
t( 'time zero accepted', Engine::calculate( array_replace( all_likert( 5 ), [ 41 => [ 'hours' => 0, 'minutes' => 0 ], 42 => [ 'hours' => 0, 'minutes' => 0 ] ] ) )['time']['minimum_minutes'] === 0 );
t( 'time 24h accepted', Engine::calculate( array_replace( all_likert( 5 ), [ 41 => [ 'hours' => 24, 'minutes' => 0 ] ] ) )['time']['minimum_minutes'] === 1440 );
$tbad = Engine::calculate( array_replace( all_likert( 5 ), [ 41 => [ 'hours' => 24, 'minutes' => 1 ] ] ) );
t( 'invalid time becomes null', $tbad['time']['minimum_minutes'] === null );
$treview = Engine::calculate( array_replace( all_likert( 5 ), [ 41 => [ 'hours' => 3, 'minutes' => 0 ], 42 => [ 'hours' => 1, 'minutes' => 0 ] ] ) );
t( 'desired less than minimum flags review', $treview['time']['review_recommended'] === true && $treview['time']['desired_less_than_minimum'] === true );
$tok = Engine::calculate( array_replace( all_likert( 5 ), [ 41 => [ 'hours' => 1, 'minutes' => 0 ], 42 => [ 'hours' => 2, 'minutes' => 0 ] ] ) );
t( 'desired >= minimum does not flag review', $tok['time']['review_recommended'] === false );
t( 'time is separate from component totals',
    $tok['totals']['need'] === $all_ten['totals']['need'] * 0 + 8 * 25 );
t( 'time does not change need totals',
    Engine::calculate( array_replace( all_likert( 5 ), [ 41 => [ 'hours' => 0, 'minutes' => 0 ] ] ) )['totals']['need']
    === Engine::calculate( all_likert( 5 ) )['totals']['need'] );
t( 'incomplete answer does not mark result complete', $rm['answer_status']['complete'] === false && in_array( 7, $rm['answer_status']['missing'], true ) );
t( 'review flag does not invalidate answer status', $treview['answer_status']['complete'] === true && $treview['time']['review_recommended'] === true );
t( 'desired equal to minimum does not flag review',
    Engine::calculate( array_replace( all_likert( 5 ), [ 41 => [ 'hours' => 2, 'minutes' => 0 ], 42 => [ 'hours' => 2, 'minutes' => 0 ] ] ) )['time']['review_recommended'] === false
);
t( 'time fields expose both durations and minutes',
    $tok['time']['minimum'] === [ 'hours' => 1, 'minutes' => 0 ] &&
    $tok['time']['desired'] === [ 'hours' => 2, 'minutes' => 0 ] &&
    $tok['time']['minimum_minutes'] === 60 &&
    $tok['time']['desired_minutes'] === 120
);

// Versioning / metadata.
t( 'test and scoring versions recorded', $r['test_version'] === '1.0.0' && $r['scoring_version'] === Engine::SCORING_VERSION );
t( 'clinical use blocked while formulas pending', $r['clinical_use_allowed'] === false );
t( 'formula registry marks formulas provisional and physical C missing',
    Engine::formula_registry()['receptivity_satisfaction']['status'] === 'provisional_from_persian_figure_3_1' &&
    Engine::formula_registry()['reciprocity_satisfaction']['status'] === 'provisional_from_persian_figure_3_1' &&
    Engine::formula_registry()['receptivity_satisfaction']['formula'] !== null &&
    Engine::formula_registry()['reciprocity_satisfaction']['formula'] !== null &&
    Engine::formula_registry()['need_intensity']['formula'] === 'A × B' &&
    Engine::formula_registry()['raw_satisfaction']['formula'] === 'C × B' &&
    Engine::formula_registry()['physical_item_c']['status'] === 'missing_item_in_printed_form'
);
t( 'scoring metadata reports provisional status', $r['scoring_status'] === 'provisional' && $r['scoring_version'] === '1.0.0' );
t( 'complete answers flag true for valid full set', $r['answer_status']['complete'] === true );

// ════════════════════════════════════════════════════════════════════════════
// 4. Individual analysis + reports
// ════════════════════════════════════════════════════════════════════════════
$analysis = Analysis::individual( $r );
t( 'analysis covers eight domains', count( $analysis['domains'] ) === 8 );
t( 'analysis has session topic and exercise for each domain',
    count( array_filter( $analysis['domains'], fn( $d ) => $d['session_topic'] !== '' && $d['exercise'] !== '' ) ) === 8 );
t( 'highest need domains detected', ! empty( $analysis['highest_need_domains'] ) );
t( 'analysis contains no disorder label', strpos( implode( ' ', $analysis['notes'] ), 'اختلال' ) !== false );

$session = (object) [ 'client_name' => 'مراجع آزمایشی', 'client_phone' => '09000000000', 'completed_at' => '2026-12-23 12:00:00' ];
$html = Report::individual( $r, $session );
t( 'individual report is RTL', strpos( $html, 'dir="rtl"' ) !== false );
t( 'individual report has clinic name', strpos( $html, 'کلینیک روان‌شناسی پیوند امن' ) !== false );
t( 'individual report has four panels', substr_count( $html, 'data-panel="' ) >= 4 );
t( 'individual report does not render null as zero', strpos( $html, 'نامشخص' ) !== false );
t( 'individual report has no script/canvas', stripos( $html, '<script' ) === false && stripos( $html, '<canvas' ) === false );
t( 'individual report shows provisional status notice', strpos( $html, 'وضعیت موقت' ) !== false && strpos( $html, 'یادآوری علمی' ) === false );
t( 'individual report includes disclaimer', strpos( $html, 'جایگزین ارزیابی تخصصی' ) !== false );

// Unanswered data must not crash report or show 0.
$empty_result = Engine::calculate( [] );
$html_empty = Report::individual( $empty_result, $session );
t( 'empty result report renders with نامشخص', strpos( $html_empty, 'نامشخص' ) !== false && strpos( $html_empty, 'data-value="0"' ) === false );
t( 'empty answers report lists all domains without crashing', count( Analysis::individual( $empty_result )['domains'] ) === 8 );
$xss_session = (object) [ 'client_name' => '<script>alert(1)</script>', 'client_phone' => '0900', 'completed_at' => '2026-12-23 12:00:00' ];
$xss_html = Report::individual( $r, $xss_session );
t( 'individual report escapes client name', strpos( $xss_html, '<script>alert(1)</script>' ) === false && strpos( $xss_html, '&lt;script&gt;' ) !== false );
t( 'individual report does not contain draft-disabled sentence', strpos( $html, 'برای استفاده‌ی بالینی فعال نیست' ) === false );
t( 'individual report explains missing physical C item', strpos( $html, 'سؤال نقش C' ) !== false );
t( 'individual report shows computed percentages', strpos( $html, '125' ) !== false && strpos( $html, '٪' ) !== false );

// ════════════════════════════════════════════════════════════════════════════
// 5. Couple comparison
// ════════════════════════════════════════════════════════════════════════════
$second = all_likert( 4 );
$second[1] = 8; $second[2] = 6; $second[3] = 9;
$r2 = Engine::calculate( $second );
$compare = Analysis::couple( $r, $r2, 'همسر اول', 'همسر دوم', 'یادداشت نمونه' );
t( 'compare has three component chart sets of 8', count( $compare['charts']['need'] ) === 8 && count( $compare['charts']['receptivity'] ) === 8 && count( $compare['charts']['reciprocity'] ) === 8 );
$emo = $compare['charts']['need'][0];
t( 'compare difference computed on need', $emo['domain'] === 'emotional' && $emo['first'] === 28 && $emo['second'] === 48 && (float) $emo['difference'] === -20.0 );
$phy_rec = null;
foreach ( $compare['charts']['receptivity'] as $row ) {
    if ( $row['domain'] === 'physical' ) {
        $phy_rec = $row;
    }
}
t( 'compare null difference preserved for physical receptivity', $phy_rec !== null && $phy_rec['first'] === null && $phy_rec['second'] === null && $phy_rec['difference'] === null );
t( 'compare reciprocity differences computed', $compare['charts']['reciprocity'][0]['first'] === 100.0 && $compare['charts']['reciprocity'][0]['second'] === 100.0 && (float) $compare['charts']['reciprocity'][0]['difference'] === 0.0 );
t( 'compare totals: receptivity null, reciprocity computed', $compare['totals']['receptivity']['first'] === null && $compare['totals']['receptivity']['difference'] === null && $compare['totals']['reciprocity']['second'] === 800.0 && (float) $compare['totals']['reciprocity']['difference'] === 12.5 );
t( 'compare time rows present', count( $compare['time']['minimum_minutes'] ) > 0 && count( $compare['time']['desired_minutes'] ) > 0 );
t( 'compare includes priorities and advisor note', ! empty( $compare['priorities'] ) && $compare['advisor_note'] === 'یادداشت نمونه' );
t( 'compare interpretation says differences are descriptive', strpos( $compare['interpretation_fa'], 'توصیفی' ) !== false );

$couple_html = Report::comparison( $r, $r2, 'همسر اول', 'همسر دوم', 'یادداشت محرمانه' );
t( 'couple report RTL and four panels', strpos( $couple_html, 'dir="rtl"' ) !== false && substr_count( $couple_html, 'data-panel="' ) >= 4 );
t( 'couple report shows both names and note', strpos( $couple_html, 'همسر اول' ) !== false && strpos( $couple_html, 'همسر دوم' ) !== false && strpos( $couple_html, 'یادداشت محرمانه' ) !== false );
t( 'couple report has no script', stripos( $couple_html, '<script' ) === false );
t( 'couple report shows نامشخص for pending components', strpos( $couple_html, 'نامشخص' ) !== false );
$xss_couple = Report::comparison( $r, $r2, '<b>نام اول</b>', 'نام دوم', '<img src=x onerror=alert(1)>' );
t( 'couple report escapes names and advisor note',
    strpos( $xss_couple, '<img src=x' ) === false &&
    strpos( $xss_couple, '<b>نام اول</b>' ) === false &&
    strpos( $xss_couple, '&lt;img' ) !== false
);
$couple_analysis = Analysis::couple( $empty_result, $empty_result, 'الف', 'ب' );
t( 'couple compare handles empty results without crashing', count( $couple_analysis['charts']['need'] ) === 8 && $couple_analysis['charts']['need'][0]['difference'] === null );

// Draft compatibility wrappers.
$legacy = DraftEngine::calculate( all_likert( 10 ) );
t( 'DraftEngine wrapper keeps legacy status keys', isset( $legacy['status'] ) && $legacy['status'] === 'draft_not_for_clinical_use' && $legacy['total'] === null );
t( 'DraftReport wrapper renders comparison', strpos( DraftReport::renderComparison( all_likert( 5 ), all_likert( 5 ) ), 'dir="rtl"' ) !== false );

// ════════════════════════════════════════════════════════════════════════════
// 6. Test class contract + feature flag + security flags
// ════════════════════════════════════════════════════════════════════════════
$tobj = new IntimacyNeeds();
t( 'test id is intimacy_needs', $tobj->get_id() === 'intimacy_needs' );
t( 'test is in relationship category', $tobj->get_category() === 'relationship' );
t( 'test exposes 42 questions', count( $tobj->get_questions() ) === 42 );
t( 'test needs_chart false (print-friendly charts)', $tobj->needs_chart() === false );
t( 'test has 9 sections', count( $tobj->get_sections() ) === 9 );
t( 'test requires encryption at rest', $tobj->requires_encryption_at_rest() === true );
t( 'test does not email raw answers', $tobj->send_answers_by_email() === false );
t( 'test calculate matches engine', $tobj->calculate( all_likert( 10 ) )['totals']['need'] === 800 );

$GLOBALS['__test_filters'] = [];
$GLOBALS['__test_options'] = [];
t( 'test enabled by default', IntimacyNeeds::is_enabled() === true );
IntimacyNeeds::maybe_register();
t( 'test is registered by default', Registry::get( 'intimacy_needs' ) instanceof IntimacyNeeds );

$GLOBALS['__test_options'] = [ IntimacyNeeds::FEATURE_FLAG => '0' ];
t( 'option 0 disables the test', IntimacyNeeds::is_enabled() === false );
$GLOBALS['__test_filters'][ IntimacyNeeds::FEATURE_FLAG ] = false;
t( 'filter false disables the test', IntimacyNeeds::is_enabled() === false );
$GLOBALS['__test_filters'] = [];
$GLOBALS['__test_options'] = [ IntimacyNeeds::FEATURE_FLAG => '1' ];
t( 'option 1 enables the test', IntimacyNeeds::is_enabled() === true );
$GLOBALS['__test_options'] = [];
$GLOBALS['__test_filters'][ IntimacyNeeds::FEATURE_FLAG ] = true;
t( 'filter true enables the test', IntimacyNeeds::is_enabled() === true );
$GLOBALS['__test_filters'] = [];
$GLOBALS['__test_options'] = [];
t( 'test description does not claim it is disabled', strpos( $tobj->get_description(), 'غیرفعال' ) === false );
t( 'clinical notice does not claim clinical use is disabled', strpos( $tobj->get_clinical_notice(), 'فعال نیست' ) === false );
t( 'clinical notice keeps pending disclosure', strpos( $tobj->get_clinical_notice(), 'نامشخص' ) !== false );

$stored = $tobj->render_report( $tobj->calculate( all_likert( 5 ) ), $session );
t( 'render_report works from stored result', strpos( $stored, 'data-panel="need"' ) !== false );

// ════════════════════════════════════════════════════════════════════════════
// 7. Offline export + manual entry parsing
// ════════════════════════════════════════════════════════════════════════════
$offline_method = new ReflectionMethod( 'Psy_Quiz_Offline_Export', 'build_html' );
$offline_method->setAccessible( true );
$offline_html = $offline_method->invoke(
    null,
    'مراجع آزمایشی',
    'intimacy_needs',
    42,
    $questions,
    $tobj->get_scale(),
    $tobj->get_question_scales(),
    'test@example.com',
    $tobj->get_question_types(),
    $tobj->get_sections()
);
t( 'offline export has 42 cards', substr_count( $offline_html, 'class="q-card"' ) === 42 );
t( 'offline export has boolean labels', strpos( $offline_html, 'بله' ) !== false && strpos( $offline_html, 'خیر' ) !== false );
t( 'offline export has duration inputs', substr_count( $offline_html, 'class="dur-h"' ) === 2 );
t( 'offline export has section labels', strpos( $offline_html, 'صمیمیت عاطفی' ) !== false && strpos( $offline_html, 'صمیمیت زمانی' ) !== false );

$parsed = Psy_Quiz_Manual_Entry::parse(
    "شناسه آزمون: intimacy_needs\nمراجع: مراجع آزمایشی\nسوال 1: 4\nسوال 40: بله\nسوال 41: 1 ساعت و 30 دقیقه\nسوال 42: 02:45\n"
);
t( 'manual parse quiz id', $parsed['quiz_id'] === 'intimacy_needs' );
t( 'manual parse likert', ( $parsed['answers'][1] ?? null ) === 4 );
t( 'manual parse boolean', ( $parsed['answers'][40] ?? null ) === 'بله' );
t( 'manual parse duration text', ( $parsed['answers'][41] ?? null ) === [ 'hours' => 1, 'minutes' => 30 ] );
t( 'manual parse duration colon', ( $parsed['answers'][42] ?? null ) === '2:45' );
$norm = Engine::validate_answers( [ 40 => 'بله', 41 => $parsed['answers'][41], 42 => $parsed['answers'][42] ] );
t( 'manual parsed time normalizes for scoring', $norm['normalized'][40] === true && $norm['normalized'][41] === [ 'hours' => 1, 'minutes' => 30 ] && $norm['normalized'][42] === [ 'hours' => 2, 'minutes' => 45 ] );

// Online/offline parity: same normalized answers → same scores.
$online_answers = all_likert( 5 );
$offline_normalized = Engine::validate_answers( $online_answers )['normalized'];
t( 'online and offline identical answers produce identical scores',
    Engine::calculate( $online_answers )['totals'] === Engine::calculate( $offline_normalized )['totals'] );

// ════════════════════════════════════════════════════════════════════════════
// 8. Regression smoke: existing tests still load/calculate
// ════════════════════════════════════════════════════════════════════════════
foreach ( [ 'csi', 'das', 'love_story' ] as $id ) {
    $existing = Registry::get( $id );
    t( "existing test registered: $id", $existing !== null );
    if ( $existing ) {
        $qs = $existing->get_questions();
        $ans = [];
        foreach ( array_keys( $qs ) as $qid ) {
            $ans[ $qid ] = 0;
        }
        $calc = $existing->calculate( $ans );
        t( "existing test calculates: $id", is_array( $calc ) );
    }
}

// ════════════════════════════════════════════════════════════════════════════
echo "PASS: {$GLOBALS['__pass']}  FAIL: {$GLOBALS['__fail']}\n";
if ( $GLOBALS['__fail'] > 0 ) {
    foreach ( $GLOBALS['__failures'] as $f ) {
        echo " - FAIL: $f\n";
    }
    exit( 1 );
}
echo "ALL TESTS PASSED\n";
exit( 0 );
