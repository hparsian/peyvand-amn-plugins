<?php
/**
 * Shared harness for standalone client-portal tests (WP stubs + SQLite wpdb).
 * Included by tests/*.php; not a test itself.
 */

declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli') {
        exit;
    }
    define('ABSPATH', __DIR__ . '/');
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
    define('ZDP_PLUGIN_DIR', dirname(__DIR__, 2) . '/plugins/pivand-amn-client-portal/');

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
    function get_userdata($id) { return (object) ['ID' => $id, 'display_name' => 'کاربر ' . $id, 'user_login' => 'u' . $id]; }
    function get_date_from_gmt_safe($d) { return $d; }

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
        public function get_row(string $sql, $output = null) { $r = $this->pdo->query($sql)->fetch($output === 'ARRAY_A' ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ); return $r ?: null; }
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


    function harness_create_tables(array $names): void {
        global $wpdb;
        $installer = file_get_contents(ZDP_PLUGIN_DIR . 'includes/class-installer.php');
        foreach ($names as $name) {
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
        }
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

