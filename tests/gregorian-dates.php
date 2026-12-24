<?php
/**
 * Standalone harness: proves pa_core_gdate() and every plugin's local fallback
 * stay Gregorian while a Persian-Calendar-like filter turns wp_date() Jalali.
 * Run: php tests/gregorian-dates.php [--no-core]
 */
define( 'ABSPATH', __DIR__ . '/' );
$no_core = in_array( '--no-core', $argv, true );
$root    = dirname( __DIR__ );

// ---- minimal WordPress stubs --------------------------------------------
$GLOBALS['__filters'] = array();
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['__filters'][ $tag ][] = array( $cb, $args ); return true; }
function apply_filters( $tag, $value, ...$rest ) {
	foreach ( $GLOBALS['__filters'][ $tag ] ?? array() as list( $cb, $n ) ) {
		$value = $cb( ...array_slice( array_merge( array( $value ), $rest ), 0, $n ) );
	}
	return $value;
}
function wp_timezone() { return new DateTimeZone( 'Asia/Tehran' ); }
function wp_timezone_string() { return 'Asia/Tehran'; }
function wp_date( $format, $timestamp = null, $timezone = null ) {
	$ts  = null === $timestamp ? time() : $timestamp;
	$out = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $timezone ?: wp_timezone() )->format( $format );
	return apply_filters( 'wp_date', $out, $format, $ts, $timezone );
}
function date_i18n( $format, $ts = false ) { return apply_filters( 'date_i18n', wp_date( $format, $ts ?: null ), $format, $ts, false ); }

// ---- simulate Persian Calendar: rewrite Gregorian Y/m/d in output to Jalali
function sim_g2j( $gy, $gm, $gd ) {
	$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
	$gy2   = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
	$days  = 355666 + ( 365 * $gy ) + (int) ( ( $gy2 + 3 ) / 4 ) - (int) ( ( $gy2 + 99 ) / 100 ) + (int) ( ( $gy2 + 399 ) / 400 ) + $gd + $g_d_m[ $gm - 1 ];
	$jy    = -1595 + ( 33 * (int) ( $days / 12053 ) );
	$days %= 12053;
	$jy   += 4 * (int) ( $days / 1461 );
	$days %= 1461;
	if ( $days > 365 ) { $jy += (int) ( ( $days - 1 ) / 365 ); $days = ( $days - 1 ) % 365; }
	$jm = ( $days < 186 ) ? 1 + (int) ( $days / 31 ) : 7 + (int) ( ( $days - 186 ) / 30 );
	$jd = 1 + ( ( $days < 186 ) ? ( $days % 31 ) : ( ( $days - 186 ) % 30 ) );
	return array( $jy, $jm, $jd );
}
$persian_calendar = function ( $out, $format = '', $ts = null ) {
	$ts = $ts ?? time();
	$d  = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );
	list( $jy, $jm, $jd ) = sim_g2j( (int) $d->format( 'Y' ), (int) $d->format( 'n' ), (int) $d->format( 'j' ) );
	$map = array( 'Y' => sprintf( '%04d', $jy ), 'm' => sprintf( '%02d', $jm ), 'n' => (string) $jm, 'd' => sprintf( '%02d', $jd ), 'j' => (string) $jd );
	$res = '';
	foreach ( str_split( $format ) as $ch ) { $res .= isset( $map[ $ch ] ) ? $map[ $ch ] : $d->format( $ch ); }
	return $res;
};
add_filter( 'wp_date', $persian_calendar, 10, 3 );

// ---- assertions ------------------------------------------------------------
$pass = 0; $fail = 0;
function check( $label, $cond ) { global $pass, $fail; if ( $cond ) { $pass++; echo "PASS  $label\n"; } else { $fail++; echo "FAIL  $label\n"; } }
$is_greg = function ( $s ) { return (bool) preg_match( '/^(19|20)\d\d-\d\d-\d\d( \d\d:\d\d:\d\d)?$/', $s ); };

$ts_fixed = 1766779200; // 2025-12-26 20:00 UTC → 2025-12-26 23:30 Tehran → 1404-10-05
if ( ! $no_core ) {
	require $root . '/plugins/pivand-amn-core/includes/functions-dates.php';
	check( 'wp_date() is Jalali under the simulated filter', 0 === strpos( wp_date( 'Y-m-d', $ts_fixed ), '1404-10-05' ) );
	check( 'pa_core_gdate() stays Gregorian, site timezone', '2025-12-26 23:30:00' === pa_core_gdate( 'Y-m-d H:i:s', $ts_fixed ) );
	check( 'pa_core_gdate() crosses midnight in Tehran (not UTC)', '2025-12-27' === pa_core_gdate( 'Y-m-d', $ts_fixed + 3600 ) && '2025-12-26' === gmdate( 'Y-m-d', $ts_fixed + 3600 ) );
	check( 'pa_core_gdate_utc() equals gmdate()', gmdate( 'Y-m-d H:i:s', $ts_fixed ) === pa_core_gdate_utc( 'Y-m-d H:i:s', $ts_fixed ) );
	check( 'pa_core_gdate() now ~ current Gregorian', $is_greg( pa_core_gdate( 'Y-m-d H:i:s' ) ) );
}

// ---- each plugin's local helper (extracted from its main file) -------------
$helpers = array(
	'gso_gdate'           => 'gemini-site-operator/gemini-site-operator.php',
	'aco_gdate'           => 'pivand-amn-content-writer/pivand-amn-content-writer.php',
	'zdp_gdate'           => 'pivand-amn-client-portal/pivand-amn-client-portal.php',
	'pas_dashboard_gdate' => 'peyvand-amn-unified-dashboard/peyvand-amn-unified-dashboard.php',
	'psy_gdate'           => 'pivand-amn-quiz-enterprise/pivand-amn-quiz-enterprise.php',
	'pwdf_gdate'          => 'piwand-daily-feed/piwand-daily-feed.php',
);
foreach ( $helpers as $fn => $file ) {
	$src = file_get_contents( $root . '/plugins/' . $file );
	if ( ! preg_match( "/if \\( ! function_exists\\( '$fn' \\) \\) \\{.*?\\n\\}\\n/s", $src, $m ) ) { check( "$fn found in $file", false ); continue; }
	eval( $m[0] );
	check( "$fn() Gregorian" . ( $no_core ? ' (core absent → local fallback)' : ' (via core)' ), '2025-12-26 23:30:00' === $fn( 'Y-m-d H:i:s', $ts_fixed ) );
}
// SMTP: namespaced private static method
$smtp = file_get_contents( $root . '/plugins/pivand-amn-smtp-mailer/pivand-amn-smtp-mailer.php' );
if ( preg_match( '/    private static function gdate\(.*?\n    \}\n/s', $smtp, $m ) ) {
	eval( "namespace Pivand\\SmtpMailer; final class T { " . $m[0] . ' public static function t($f,$t){ return self::gdate($f,$t);} }' );
	check( 'ZSM_Mail_Queue::gdate() Gregorian' . ( $no_core ? ' (local fallback)' : '' ), '2025-12-26 23:30:00' === \Pivand\SmtpMailer\T::t( 'Y-m-d H:i:s', $ts_fixed ) );
} else { check( 'ZSM gdate found', false ); }

// ---- real-world consequences (before vs after) ----------------------------
// GSC window (class-gso-gsc.php)
check( 'GSC startDate before fix was Jalali (bug reproduced)', 0 === strpos( wp_date( 'Y-m-d', time() - 30 * 86400 ), '14' ) );
check( 'GSC startDate after fix is Gregorian', $is_greg( gso_gdate( 'Y-m-d', time() - 30 * 86400 ) ) );
// SMTP retention: rows created 40 days ago (Gregorian current_time('mysql'))
$created = ( new DateTimeImmutable( '@' . ( time() - 40 * 86400 ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
check( 'SMTP retention before fix never purged ("2026…" < "1405…" false)', ! ( $created < wp_date( 'Y-m-d H:i:s', time() - 30 * 86400 ) ) );
check( 'SMTP retention after fix purges old rows', $created < zdp_gdate( 'Y-m-d H:i:s', time() - 30 * 86400 ) );
// Indexer daily quota: a URL sent 3 days ago must not count as "today"
$sent3 = ( new DateTimeImmutable( '@' . ( time() - 3 * 86400 ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
check( 'Indexer sent_today before fix counted old rows', $sent3 >= wp_date( 'Y-m-d 00:00:00' ) );
check( 'Indexer sent_today after fix excludes old rows', ! ( $sent3 >= gso_gdate( 'Y-m-d 00:00:00' ) ) );
// Intake birth date: 1370/05/21 → 1991-08-12
$greg_birth = '1991-08-12';
check( 'Intake before fix rejected a 1991 birth date as future', $greg_birth > wp_date( 'Y-m-d' ) );
check( 'Intake after fix accepts it', ! ( $greg_birth > zdp_gdate( 'Y-m-d' ) ) );
check( 'Intake form_date year input is Gregorian (>=2025)', (int) zdp_gdate( 'Y' ) >= 2025 );
// Display path untouched
check( 'Display wp_date() still Jalali (date_i18n too)', 0 === strpos( date_i18n( 'Y/m/d', $ts_fixed ), '1404/10/05' ) );

echo "\nRESULT: PASS $pass  FAIL $fail\n";
exit( $fail ? 1 : 0 );
