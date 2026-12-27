<?php
/**
 * آزمون مستقل بسته‌های جلسات (client-portal 1.15.0).
 * بخش ۱: قواعد خالص Package_Rules (بدون نیاز به هیچ افزونه‌ی PHP).
 * بخش ۲: یکپارچه با Booking + Packages روی SQLite (PDO) با یک wpdb کوچک —
 *        مصرف اعتبار هنگام رزرو، بازگشت با لغو به‌موقع، عدم بازگشت با لغو
 *        دیرهنگام، برگرداندن لغو، خرید کارت‌به‌کارت + تایید، انقضا، محدوده.
 * اجرا: php tests/packages-tests.php
 */

declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('ABSPATH', __DIR__ . '/');
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('ZDP_PLUGIN_DIR', dirname(__DIR__) . '/plugins/pivand-amn-client-portal/');

    $GLOBALS['__opts'] = [];
    $GLOBALS['__filters'] = [];
    $GLOBALS['__meta'] = [];
    $GLOBALS['__mails'] = [];
    $GLOBALS['__uid'] = 0;

    function add_filter($tag, $cb, $prio = 10, $args = 1) { $GLOBALS['__filters'][$tag][$prio][] = [$cb, $args]; return true; }
    function add_action($tag, $cb, $prio = 10, $args = 1) { return add_filter($tag, $cb, $prio, $args); }
    function apply_filters($tag, $value, ...$rest) {
        if (empty($GLOBALS['__filters'][$tag])) { return $value; }
        ksort($GLOBALS['__filters'][$tag]);
        foreach ($GLOBALS['__filters'][$tag] as $list) {
            foreach ($list as [$cb, $n]) { $value = $cb(...array_slice(array_merge([$value], $rest), 0, max(1, $n))); }
        }
        return $value;
    }
    function do_action($tag, ...$args) {
        if (empty($GLOBALS['__filters'][$tag])) { return; }
        ksort($GLOBALS['__filters'][$tag]);
        foreach ($GLOBALS['__filters'][$tag] as $list) {
            foreach ($list as [$cb, $n]) { $cb(...array_slice($args, 0, $n)); }
        }
    }
    function remove_filter(...$a) { return true; }
    function has_filter($t) { return !empty($GLOBALS['__filters'][$t]); }
    function add_shortcode(...$a) {}
    function wp_next_scheduled(...$a) { return true; }
    function wp_schedule_event(...$a) { return true; }
    function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__opts']) ? $GLOBALS['__opts'][$k] : $d; }
    function update_option($k, $v, ...$a) { $GLOBALS['__opts'][$k] = $v; return true; }
    function add_option($k, $v, ...$a) { if (!array_key_exists($k, $GLOBALS['__opts'])) { $GLOBALS['__opts'][$k] = $v; } return true; }
    function delete_option($k) { unset($GLOBALS['__opts'][$k]); return true; }
    function get_transient($k) { return $GLOBALS['__opts']['_t_' . $k] ?? false; }
    function set_transient($k, $v, $e = 0) { $GLOBALS['__opts']['_t_' . $k] = $v; return true; }
    function delete_transient($k) { unset($GLOBALS['__opts']['_t_' . $k]); return true; }
    function wp_timezone() { return new DateTimeZone('Asia/Tehran'); }
    function current_time($f) { return (new DateTimeImmutable('now', wp_timezone()))->format($f === 'mysql' ? 'Y-m-d H:i:s' : $f); }
    function get_date_from_gmt($d, $f = 'Y-m-d H:i:s') { return (new DateTimeImmutable($d, new DateTimeZone('UTC')))->setTimezone(wp_timezone())->format($f); }
    function is_user_logged_in() { return $GLOBALS['__uid'] > 0; }
    function get_current_user_id() { return $GLOBALS['__uid']; }
    function update_user_meta($u, $k, $v) { $GLOBALS['__meta'][$u][$k] = $v; return true; }
    function get_user_meta($u, $k, $s = false) { return $GLOBALS['__meta'][$u][$k] ?? ''; }
    function sanitize_text_field($s) { return trim((string) $s); }
    function sanitize_textarea_field($s) { return trim((string) $s); }
    function sanitize_key($s) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $s)); }
    function wp_unslash($s) { return $s; }
    function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
    function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
    function esc_url($s) { return (string) $s; }
    function esc_js($s) { return addslashes((string) $s); }
    function checked($a, $b = true, $e = true) { $r = ((string) $a === (string) $b) ? ' checked="checked"' : ''; if ($e) { echo $r; } return $r; }
    function wp_generate_password($n = 12, $s = true, $x = false) { return substr(str_repeat(bin2hex(random_bytes(16)), 2), 0, $n); }
    function wp_rand($a = 0, $b = 0) { return random_int($a, $b); }
    function wp_mail($to, $sub, $body) { $GLOBALS['__mails'][] = $sub; return true; }
    function admin_url($p = '') { return 'https://example.test/wp-admin/' . $p; }
    function add_query_arg($k, $v = null, $url = null) {
        if (is_array($k)) { $url = $v; $q = http_build_query($k); } else { $q = urlencode($k) . '=' . urlencode((string) $v); }
        return $url . (strpos((string) $url, '?') === false ? '?' : '&') . $q;
    }
    function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE); }
    function wp_unique_id($p = '') { static $i = 0; return $p . (++$i); }
    function is_wp_error($x) { return false; }
    function current_user_can($c) { return !empty($GLOBALS["__caps"][$c]); }
    function wp_doing_cron() { return false; }

    spl_autoload_register(function (string $class): void {
        $prefix = 'ZoojDarman\\ClientPortal\\';
        if (!str_starts_with($class, $prefix)) { return; }
        $parts = explode('\\', substr($class, strlen($prefix)));
        $file  = 'class-' . strtolower(str_replace('_', '-', array_pop($parts))) . '.php';
        $path  = ZDP_PLUGIN_DIR . 'includes/' . (count($parts) ? implode('/', array_map('strtolower', $parts)) . '/' : '') . $file;
        if (is_readable($path)) { require_once $path; }
    });

    $GLOBALS['__pass'] = 0;
    $GLOBALS['__fail'] = 0;
    function check(string $label, bool $cond): void {
        if ($cond) { $GLOBALS['__pass']++; echo "PASS  $label\n"; } else { $GLOBALS['__fail']++; echo "FAIL  $label\n"; }
    }
}

namespace ZoojDarman\ClientPortal {
    function now_utc(): string { return gmdate('Y-m-d H:i:s'); }
    function audit_log(string $a, array $c = []): void { $GLOBALS['__audit'][] = $a; }
    function zdp_panel_url(): string { return 'https://example.test/panel/'; }
    function zdp_get_user_mobile(int $u): string { return ''; }
    function normalize_digits(string $v): string { return strtr($v, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']); }
    function zdp_icon(string $n, int $s = 18, array $a = []): string { return ''; }
}

namespace {
    use ZoojDarman\ClientPortal\Package_Rules as R;

    // ───────────── بخش ۱: قواعد خالص ─────────────
    $offers = R::default_offers();
    check('default offers 5(+1) and 10(+2)', $offers === [['total' => 5, 'free' => 1], ['total' => 10, 'free' => 2]]);
    check('5-pack pays 4', R::paid_sessions($offers[0]) === 4);
    check('10-pack pays 8', R::paid_sessions($offers[1]) === 8);
    $prices = ['فردی حضوری' => 1800000, 'فردی آنلاین' => 1300000, 'فردی تلفنی' => 1100000, 'مشترک حضوری' => 2500000, 'مشترک آنلاین' => 2000000, 'مشترک تلفنی' => 1800000];
    $expect5 = [7200000, 5200000, 4400000, 10000000, 8000000, 7200000];
    $i = 0;
    foreach ($prices as $name => $unit) {
        check("amount 5-pack $name", R::package_amount($unit, $offers[0]) === $expect5[$i]);
        check("amount 10-pack $name", R::package_amount($unit, $offers[1]) === $expect5[$i] * 2);
        $i++;
    }
    check('price with Persian digits and commas', R::price_to_int('۱,۸۰۰,۰۰۰') === 1800000);
    check('zero price → zero amount', R::package_amount(0, $offers[0]) === 0);
    check('sanitize drops free>=total, dupes, total<2; sorts', R::sanitize_offers([['total' => 10, 'free' => 2], ['total' => 3, 'free' => 3], ['total' => 1, 'free' => 0], ['total' => 10, 'free' => 1], ['total' => 5, 'free' => 1]]) === [['total' => 5, 'free' => 1], ['total' => 10, 'free' => 2]]);
    check('sanitize non-array → []', R::sanitize_offers('x') === []);
    check('scope service: same id only', R::service_matches('a', 1800000, ['id' => 'a', 'price' => '1800000'], 'service') && !R::service_matches('a', 1800000, ['id' => 'b', 'price' => '1300000'], 'service'));
    check('scope price_cap: cheaper ok, dearer no', R::service_matches('a', 1800000, ['id' => 'b', 'price' => '1300000'], 'price_cap') && !R::service_matches('a', 1800000, ['id' => 'c', 'price' => '2500000'], 'price_cap'));
    check('remaining never negative', R::remaining(5, -3, 4) === 0 && R::remaining(5, 1, 2) === 4);
    check('no expiry when null/empty', !R::is_expired(null, '2030-01-01 00:00:00') && !R::is_expired('', '2030-01-01 00:00:00'));
    check('expired when past', R::is_expired('2026-01-01 00:00:00', '2026-01-02 00:00:00'));
    check('expiry_from 0 days = null', R::expiry_from('2026-12-27 10:00:00', 0) === null);
    check('expiry_from 30 days', R::expiry_from('2026-12-27 10:00:00', 30) === '2027-01-26 10:00:00');
    check('refund ≥24h allowed', R::refund_allowed('2026-12-29 10:00:00', '2026-12-28 10:00:00', 24));
    check('refund <24h refused', !R::refund_allowed('2026-12-29 09:59:00', '2026-12-28 10:00:00', 24));
    check('labels', R::status_label('active', 0) === 'تمام شده' && R::status_label('active', 2, true) === 'منقضی شده' && R::status_label('pending_receipt') === 'در انتظار تایید واریز');
    check('offer label', R::offer_label(['total' => 5, 'free' => 1]) === 'بسته‌ی ۵ جلسه‌ای (۴ جلسه پرداخت + ۱ جلسه هدیه)');

    // ───────────── بخش ۲: یکپارچه روی SQLite ─────────────
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "SKIP  integration (pdo_sqlite not available)\n";
    } else {
        final class Mini_WPDB {
            public string $prefix = 'wp_';
            public string $usermeta = 'wp_usermeta';
            public int $insert_id = 0;
            public PDO $pdo;
            public function __construct() {
                $this->pdo = new PDO('sqlite::memory:');
                $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $this->pdo->sqliteCreateFunction('GET_LOCK', fn ($n, $t) => 1, 2);
                $this->pdo->sqliteCreateFunction('RELEASE_LOCK', fn ($n) => 1, 1);
            }
            public function get_charset_collate(): string { return ''; }
            public function prepare(string $sql, ...$args) {
                if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
                $i = 0;
                return preg_replace_callback('/%[dsf]/', function ($m) use (&$i, $args) {
                    $v = $args[$i++] ?? null;
                    return $m[0] === '%d' ? (string) (int) $v : ($m[0] === '%f' ? (string) (float) $v : $this->pdo->quote((string) $v));
                }, $sql);
            }
            public function query(string $sql) {
                if (preg_match('/^\s*SELECT/i', $sql)) { $this->pdo->query($sql); return 1; }
                $n = $this->pdo->exec($sql);
                if (preg_match('/^\s*INSERT/i', $sql)) { $this->insert_id = (int) $this->pdo->lastInsertId(); }
                return $n;
            }
            public function get_var(string $sql) { $r = $this->pdo->query($sql)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
            public function get_row(string $sql) { $r = $this->pdo->query($sql)->fetch(PDO::FETCH_OBJ); return $r ?: null; }
            public function get_results(string $sql) { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_OBJ); }
            public function get_col(string $sql) { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN, 0); }
            public function insert(string $t, array $d, $f = null) {
                $cols = implode(',', array_keys($d));
                $vals = implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $this->pdo->quote((string) $v), array_values($d)));
                $n = $this->pdo->exec("INSERT INTO $t ($cols) VALUES ($vals)");
                $this->insert_id = (int) $this->pdo->lastInsertId();
                return $n;
            }
            public function update(string $t, array $d, array $w, $f = null, $wf = null) {
                $set = implode(',', array_map(fn ($k, $v) => "$k = " . ($v === null ? 'NULL' : $this->pdo->quote((string) $v)), array_keys($d), $d));
                $wh  = implode(' AND ', array_map(fn ($k, $v) => "$k = " . $this->pdo->quote((string) $v), array_keys($w), $w));
                return $this->pdo->exec("UPDATE $t SET $set WHERE $wh");
            }
            public function delete(string $t, array $w, $f = null) {
                $wh = implode(' AND ', array_map(fn ($k, $v) => "$k = " . $this->pdo->quote((string) $v), array_keys($w), $w));
                return $this->pdo->exec("DELETE FROM $t WHERE $wh");
            }
        }

        global $wpdb;
        $wpdb = new Mini_WPDB();

        // DDL از خودِ Installer خوانده و به SQLite تبدیل می‌شود تا ستون‌های واقعی آزموده شوند.
        $installer = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-installer.php');
        foreach (['bookings', 'packages', 'package_ledger', 'booking_state_log', 'booking_receipts', 'messages'] as $name) {
            if (!preg_match('/\$\w+ = self::table\(\'' . $name . '\'\);\s*dbDelta\("CREATE TABLE \$\w+ \((.*?)\) \$charset_collate;"\);/s', $installer, $m)) {
                check("installer DDL for $name found", false);
                continue;
            }
            $lines = array_filter(array_map('trim', explode("\n", $m[1])), function ($l) {
                return $l !== '' && !preg_match('/^(PRIMARY KEY|KEY|UNIQUE KEY)\b/', $l);
            });
            $lines = array_map(function ($l) {
                $l = rtrim($l, ',');
                $l = preg_replace('/^id bigint\(20\) unsigned NOT NULL AUTO_INCREMENT$/', 'id INTEGER PRIMARY KEY AUTOINCREMENT', $l);
                return str_replace(' unsigned', '', $l);
            }, $lines);
            $wpdb->pdo->exec("CREATE TABLE wp_zdp_$name (" . implode(",\n", $lines) . ')');
            check("installer DDL for $name converts and creates", true);
        }

        update_option('zdp_services_list', [
            ['id' => 'svc_ind_inp', 'name' => 'مشاوره فردی حضوری', 'price' => '1800000', 'type' => 'in_person'],
            ['id' => 'svc_ind_onl', 'name' => 'مشاوره فردی آنلاین', 'price' => '1300000', 'type' => 'online'],
            ['id' => 'svc_joint_inp', 'name' => 'جلسه مشترک حضوری', 'price' => '2500000', 'type' => 'in_person'],
        ]);
        update_option('zdp_payment_method', 'manual');

        $security = new ZoojDarman\ClientPortal\Security();
        $booking  = new ZoojDarman\ClientPortal\Booking($security, new ZoojDarman\ClientPortal\Leads());
        $packages = new ZoojDarman\ClientPortal\Packages($security, $booking);

        $GLOBALS['__uid'] = 7;
        $user = 7;

        // خرید کارت‌به‌کارت → در انتظار تایید؛ اعتبار هنوز صفر.
        $r = $packages->create_purchase($user, 'svc_ind_inp', 5);
        check('manual purchase created', $r['success'] && !empty($r['data']['manual_payment']));
        $pid = (int) $r['data']['package_id'];
        $p = $packages->get_package($pid);
        check('amount = 4 × 1,800,000', (int) $p->amount === 7200000 && $p->status === 'pending_receipt');
        check('pending package gives no credit', ZoojDarman\ClientPortal\Packages::is_usable($p) === false);
        $r2 = $packages->create_purchase($user, 'svc_ind_inp', 10);
        check('second pending manual purchase refused', !$r2['success']);
        check('bad offer refused', !$packages->create_purchase($user, 'svc_ind_inp', 7)['success']);
        check('bad service refused', !$packages->create_purchase($user, 'nope', 5)['success']);

        // رزرو با اعتبار قبل از تایید → رد.
        $date = (new DateTimeImmutable('now', wp_timezone()))->modify('+3 days')->format('Y-m-d');
        $res = $booking->create_booking_internal($user, ['service_id' => 'svc_ind_inp', 'booking_date' => $date, 'booking_time' => '10:00', 'full_name' => 'مراجع آزمون', 'use_credit' => true]);
        check('credit booking refused before approval', !$res['success']);

        check('admin approve activates', $packages->activate($pid, '', 'admin'));
        check('approve is idempotent', !$packages->activate($pid, '', 'admin'));
        $p = $packages->get_package($pid);
        check('active, 5 remaining, default expiry = 365 days', $p->status === 'active' && ZoojDarman\ClientPortal\Packages::remaining_of($p) === 5 && $p->expires_at !== null && substr((string) $p->expires_at, 0, 10) === gmdate('Y-m-d', time() + 365 * 86400));

        $extra = $packages->filter_grid_extra([], $user);
        $credits = (array) $extra['credits'];
        check('grid credits only for same service', ($credits['svc_ind_inp'] ?? 0) === 5 && !isset($credits['svc_ind_onl']));
        check('guest gets no credits', (array) $packages->filter_grid_extra([], 0)['credits'] === []);

        // رزرو با اعتبار.
        $res = $booking->create_booking_internal($user, ['service_id' => 'svc_ind_inp', 'booking_date' => $date, 'booking_time' => '10:00', 'full_name' => 'مراجع آزمون', 'use_credit' => true]);
        check('credit booking succeeds', $res['success'] && !empty($res['data']['credit_used']));
        $bid = (int) $res['data']['booking_id'];
        $b = $booking->get_booking($bid);
        check('credit booking confirmed, price 0, ref set', $b->status === 'تایید شده' && $b->price === '0' && $b->ref_id !== '');
        check('one credit used', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 4);
        check('ledger linked to booking', $packages->booking_credit($bid) === [$pid => -1]);

        // رزرو تک‌جلسه دست‌نخورده.
        $res2 = $booking->create_booking_internal($user, ['service_id' => 'svc_ind_inp', 'booking_date' => $date, 'booking_time' => '11:00', 'full_name' => 'مراجع آزمون']);
        $b2 = $booking->get_booking((int) $res2['data']['booking_id']);
        check('single booking path unchanged', $res2['success'] && $b2->status === 'در انتظار تایید واریز' && $b2->price === '1800000');
        check('single booking used no credit', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 4);
        check('other service credit refused (scope=service)', !$booking->create_booking_internal($user, ['service_id' => 'svc_ind_onl', 'booking_date' => $date, 'booking_time' => '12:00', 'full_name' => 'مراجع آزمون', 'use_credit' => true])['success']);

        // لغو به‌موقع (۷۲ ساعت مانده) → بازگشت.
        $booking->update_status($bid, 'لغو شده');
        check('timely cancel refunds credit', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 5);
        $booking->update_status($bid, 'لغو شده');
        check('repeat cancel does not double-refund', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 5);
        // برگرداندن لغو → دوباره کسر.
        $booking->update_status($bid, 'تایید شده');
        check('un-cancel re-consumes credit', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 4);
        // لغو دیرهنگام (پنجره ۱۰۰۰ ساعت) → عدم بازگشت.
        update_option('zdp_pkg_refund_hours', 1000);
        $booking->update_booking_fields($bid, ['status' => 'لغو شده']);
        check('late cancel keeps credit used', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 4);
        update_option('zdp_pkg_refund_hours', 24);

        // مصرف آخرین جلسه‌ها و رد پس از اتمام.
        $times = ['13:00', '14:00', '15:00', '16:00'];
        foreach ($times as $t) {
            $booking->create_booking_internal($user, ['service_id' => 'svc_ind_inp', 'booking_date' => (new DateTimeImmutable('now', wp_timezone()))->modify('+4 days')->format('Y-m-d'), 'booking_time' => $t, 'full_name' => 'مراجع آزمون', 'use_credit' => true]);
            $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_'), ARRAY_FILTER_USE_KEY);
        }
        check('package exhausted at 0', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 0);
        check('consume beyond zero refused (atomic guard)', $packages->consume($pid, $user) === 0);

        // حذف نوبتِ آینده‌ی اعتباری → بازگشت.
        $last = (int) $wpdb->get_var('SELECT booking_id FROM wp_zdp_package_ledger WHERE booking_id > 0 ORDER BY id DESC LIMIT 1');
        $booking->delete_booking($last);
        check('deleting future credit booking refunds', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 1);

        // تنظیم دستی (+۲) و ضدمنفی.
        $wpdb->query("UPDATE wp_zdp_packages SET sessions_bonus = sessions_bonus + 2 WHERE id = $pid");
        check('bonus adds to remaining', ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid)) === 3);

        // انقضا.
        update_option('zdp_pkg_expiry_days', 30);
        update_option('zdp_payment_method', 'manual');
        $r3 = $packages->create_purchase($user, 'svc_joint_inp', 10);
        check('joint 10-pack amount = 8 × 2.5M', (int) $packages->get_package((int) $r3['data']['package_id'])->amount === 20000000);
        $packages->activate((int) $r3['data']['package_id'], '', 'admin');
        $p3 = $packages->get_package((int) $r3['data']['package_id']);
        check('expiry set from setting', $p3->expires_at !== null && substr((string) $p3->expires_at, 0, 10) === gmdate('Y-m-d', time() + 30 * 86400));
        $wpdb->query('UPDATE wp_zdp_packages SET expires_at = ' . $wpdb->pdo->quote(gmdate('Y-m-d H:i:s', time() - 60)) . ' WHERE id = ' . (int) $p3->id);
        check('expired package not usable', !ZoojDarman\ClientPortal\Packages::is_usable($packages->get_package((int) $p3->id)));
        check('expired package cannot be consumed', $packages->consume((int) $p3->id, $user) === 0);

        // محدوده‌ی price_cap: بسته‌ی فردی حضوری برای فردی آنلاین (ارزان‌تر).
        update_option('zdp_pkg_scope', 'price_cap');
        $credits = (array) $packages->filter_grid_extra([], $user)['credits'];
        check('price_cap lets cheaper service use credit', ($credits['svc_ind_onl'] ?? 0) === 3 && !isset($credits['svc_joint_inp']));
        update_option('zdp_pkg_scope', 'service');

        // گزینه‌ها در ویجت.
        $w_on = $packages->render_widget_payment_options('', []);
        check('widget options render when enabled', str_contains($w_on, 'zdp-bw-paymode') && str_contains($w_on, 'value="package"') && str_contains($w_on, 'value="credit"'));
        // ۱.۱۶.۱ (P2): فروش بسته خاموش → «خرید بسته» نه، ولی «استفاده از اعتبار» بماند.
        update_option('zdp_pkg_enabled', 0);
        $w_off = $packages->render_widget_payment_options('', []);
        check('P2: sales off still renders credit option', str_contains($w_off, 'value="credit"') && str_contains($w_off, 'data-credit-only="1"'));
        check('P2: sales off hides package purchase', !str_contains($w_off, 'value="package"') && !str_contains($w_off, 'zdp-bw-pkg-buy'));
        $sp = (int) $wpdb->get_var("SELECT sessions_used FROM wp_zdp_packages WHERE id = $pid");
        $resOff = $booking->create_booking_internal($user, ['service_id' => 'svc_ind_inp', 'booking_date' => $date, 'booking_time' => '18:00', 'full_name' => 'مراجع آزمون', 'use_credit' => true]);
        check('P2: credit booking still works with sales off', $resOff['success'] && !empty($resOff['data']['credit_used']));
        $booking->update_status((int) $resOff['data']['booking_id'], 'لغو شده');
        check('P2: and refunds on timely cancel', (int) $wpdb->get_var("SELECT sessions_used FROM wp_zdp_packages WHERE id = $pid") === $sp);
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_'), ARRAY_FILTER_USE_KEY);
        update_option('zdp_pkg_enabled', 1);
        check('panel section renders', str_contains($packages->render_panel_section('', $user), 'بسته‌های من'));

        // ───── ۱.۱۶.۱ (P1): برگرداندن لغو بدون اعتبار نباید موفق شود ─────
        $rem = fn () => ZoojDarman\ClientPortal\Packages::remaining_of($packages->get_package($pid));
        $start = $rem();
        $rx = $booking->create_booking_internal($user, ['service_id' => 'svc_ind_inp', 'booking_date' => $date, 'booking_time' => '17:00', 'full_name' => 'مراجع آزمون', 'use_credit' => true]);
        $GLOBALS['__opts'] = array_filter($GLOBALS['__opts'], fn ($k) => !str_starts_with((string) $k, '_t_zdp_rl_'), ARRAY_FILTER_USE_KEY);
        $x = (int) $rx['data']['booking_id'];
        check('P1 setup: credit booking used one', $rx['success'] && $rem() === $start - 1);
        check('P1 setup: timely cancel refunds', $booking->update_status($x, 'لغو شده') === true && $rem() === $start);

        // بسته لغو شد → برگرداندن لغو رد می‌شود.
        $wpdb->query("UPDATE wp_zdp_packages SET status = 'cancelled' WHERE id = $pid");
        check('P1: un-cancel refused when package cancelled', $booking->update_status($x, 'تایید شده') === false);
        check('P1: booking stays cancelled', $booking->get_booking($x)->status === 'لغو شده');
        check('P1: refusal reason given', str_contains($booking->last_status_error(), 'اعتبار بسته'));
        check('P1: no credit row added on refusal', $packages->booking_credit($x) === [$pid => 0]);
        $ok = $booking->update_booking_fields($x, ['status' => 'فعال', 'therapist_note' => 'یادداشت آزمون']);
        $bx = $booking->get_booking($x);
        check('P1: edit path refuses status but saves other fields', $ok === false && $bx->status === 'لغو شده' && $bx->therapist_note === 'یادداشت آزمون');

        // بسته فعال ولی تمام‌شده → رد.
        $wpdb->query("UPDATE wp_zdp_packages SET status = 'active', sessions_used = sessions_total + sessions_bonus WHERE id = $pid");
        check('P1: un-cancel refused when package exhausted', $booking->update_status($x, 'تایید شده') === false && $booking->get_booking($x)->status === 'لغو شده');

        // بسته منقضی → رد.
        $wpdb->query("UPDATE wp_zdp_packages SET sessions_used = 0, expires_at = " . $wpdb->pdo->quote(gmdate('Y-m-d H:i:s', time() - 60)) . " WHERE id = $pid");
        check('P1: un-cancel refused when package expired', $booking->update_status($x, 'تایید شده') === false && (int) $wpdb->get_var("SELECT sessions_used FROM wp_zdp_packages WHERE id = $pid") === 0);

        // بسته معتبر → برگرداندن لغو یک‌بار کسر می‌کند.
        $wpdb->query("UPDATE wp_zdp_packages SET expires_at = " . $wpdb->pdo->quote(gmdate('Y-m-d H:i:s', time() + 86400 * 30)) . " WHERE id = $pid");
        $before = $rem();
        check('P1: un-cancel succeeds with credit', $booking->update_status($x, 'تایید شده') === true && $booking->get_booking($x)->status === 'تایید شده');
        check('P1: exactly one credit consumed', $rem() === $before - 1 && $packages->booking_credit($x) === [$pid => -1]);
        $booking->update_status($x, 'فعال');
        check('P1: active→active-like change does not consume again', $rem() === $before - 1);

        // شکست نوشتن بعد از کسر پیشین → بازگشت.
        $booking->update_status($x, 'لغو شده');
        $before = $rem();
        check('P1: pre-consume in filter', $packages->filter_status_change_error('', $x, 'لغو شده', 'فعال') === '' && $rem() === $before - 1);
        $packages->on_status_change_failed($x, 'لغو شده', 'فعال');
        check('P1: failed write restores the pre-consumed credit', $rem() === $before && $packages->booking_credit($x) === [$pid => 0]);

        // نوبت بدون اعتبار بسته: هیچ مانعی.
        check('P1: non-credit booking un-cancel unaffected', $booking->update_status((int) $res2['data']['booking_id'], 'لغو شده') && $booking->update_status((int) $res2['data']['booking_id'], 'در انتظار تایید واریز'));
    }

    echo "\n{$GLOBALS['__pass']} passed, {$GLOBALS['__fail']} failed\n";
    exit($GLOBALS['__fail'] > 0 ? 1 : 0);
}
