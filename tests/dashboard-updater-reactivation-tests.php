<?php
/**
 * آزمون مستقل حفظ وضعیت فعال پس از آپدیت از داشبورد (unified-dashboard 2.13.1).
 * - افزونهٔ فعال پس از آپدیت فعال می‌ماند (Plugin_Upgrader آن را پیش از نصب غیرفعال می‌کند)
 * - افزونهٔ غیرفعال پس از آپدیت غیرفعال می‌ماند
 * - آپدیت خود داشبورد (خودآپدیت) دوباره فعال می‌شود و آخر از همه آپدیت می‌شود
 * - هسته پیش از بقیه آپدیت و فعال می‌شود
 * - خطای activate_plugin در errors گزارش می‌شود؛ آپدیت ناموفق هم افزونه را خاموش نمی‌گذارد
 * - گزینهٔ معلق (درخواست قطع‌شده) در بارگذاری بعدی پیشخوان تمام می‌شود و فقط فهرست سفید را روشن می‌کند
 * - مسیر آپدیت خودکار وردپرس (auto_update) دست نخورده است
 * Plugin_Upgrader بدل حافظه‌ای است و رفتار deactivate_plugin_before_upgrade وردپرس را شبیه‌سازی می‌کند.
 * اجرا: php tests/dashboard-updater-reactivation-tests.php
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('PAS_DASHBOARD_OPTION', 'pas_dashboard_settings');

    final class WP_Error {
        private string $m;
        public function __construct(string $code = '', string $m = '') { $this->m = $m; }
        public function get_error_message(): string { return $this->m; }
    }

    $GLOBALS['__options']  = [];
    $GLOBALS['__active']   = [];
    $GLOBALS['__network']  = [];
    $GLOBALS['__multi']    = false;
    $GLOBALS['__log']      = [];
    $GLOBALS['__fail_act'] = [];
    $GLOBALS['__caps']     = ['activate_plugins' => true];

    function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__options']) ? $GLOBALS['__options'][$k] : $d; }
    function update_option($k, $v, $autoload = null) { $GLOBALS['__options'][$k] = $v; return true; }
    function delete_option($k) { unset($GLOBALS['__options'][$k]); return true; }
    function is_wp_error($v) { return $v instanceof WP_Error; }
    function sanitize_key($k) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $k)); }
    function __($s, $d = null) { return $s; }
    function is_multisite() { return (bool) $GLOBALS['__multi']; }
    function current_user_can($c) { return !empty($GLOBALS['__caps'][$c]); }
    function is_plugin_active($f) { return in_array($f, $GLOBALS['__active'], true) || is_plugin_active_for_network($f); }
    function is_plugin_active_for_network($f) { return is_multisite() && in_array($f, $GLOBALS['__network'], true); }
    function activate_plugin($f, $redirect = '', $network = false, $silent = false) {
        $GLOBALS['__log'][] = ['activate', $f, (bool) $network, (bool) $silent];
        if (in_array($f, $GLOBALS['__fail_act'], true)) { return new WP_Error('x', 'boom ' . $f); }
        if ($network) { $GLOBALS['__network'][] = $f; } else { $GLOBALS['__active'][] = $f; }
        return null;
    }
    function deactivate_plugins($f, $silent = false) {
        $GLOBALS['__active']  = array_values(array_diff($GLOBALS['__active'], [$f]));
        $GLOBALS['__network'] = array_values(array_diff($GLOBALS['__network'], [$f]));
    }

    /** بدل Plugin_Upgrader: مثل وردپرس (خارج از کران) پیش از نصب غیرفعال می‌کند. */
    final class Fake_Upgrader {
        public $skin;
        public static array $fail = [];
        public function __construct() { $this->skin = (object) ['result' => null]; }
        public function upgrade($file) {
            $GLOBALS['__log'][] = ['upgrade', $file];
            if (is_plugin_active($file)) { deactivate_plugins($file, true); }
            if (isset(self::$fail[$file])) { return new WP_Error('up', 'upgrade failed ' . $file); }
            return true;
        }
    }

    require dirname(__DIR__) . '/plugins/peyvand-amn-unified-dashboard/includes/class-dashboard-updater.php';

    $pass = 0; $fail = 0;
    function check(string $label, bool $cond): void { global $pass, $fail; if ($cond) { $pass++; echo "PASS  $label\n"; } else { $fail++; echo "FAIL  $label\n"; } }
    function reset_site(array $active = [], array $network = [], bool $multi = false): void {
        $GLOBALS['__options'] = []; $GLOBALS['__active'] = $active; $GLOBALS['__network'] = $network;
        $GLOBALS['__multi'] = $multi; $GLOBALS['__log'] = []; $GLOBALS['__fail_act'] = []; Fake_Upgrader::$fail = [];
    }
    function factory(): callable { return static function () { return new Fake_Upgrader(); }; }
    function order_of(string $kind): array { $o = []; foreach ($GLOBALS['__log'] as $e) { if ($e[0] === $kind && !in_array($e[1], $o, true)) { $o[] = $e[1]; } } return $o; }

    $DASH   = 'peyvand-amn-unified-dashboard/peyvand-amn-unified-dashboard.php';
    $CORE   = 'pivand-amn-core/pivand-amn-core.php';
    $PORTAL = 'pivand-amn-client-portal/pivand-amn-client-portal.php';
    $SMS    = 'pivand-amn-sms-bridge/pivand-amn-sms-bridge.php';

    // 1) افزونهٔ فعال پس از آپدیت فعال می‌ماند.
    reset_site([$PORTAL]);
    $r = PAS_Dashboard_Updater::upgrade_files([$PORTAL], factory());
    check('active plugin is updated', $r['done'] === 1 && $r['failed'] === 0);
    check('active plugin stays active after update', is_plugin_active($PORTAL));
    check('reactivation is silent and single-site', in_array(['activate', $PORTAL, false, true], $GLOBALS['__log'], true));
    check('reactivated list reports it', $r['reactivated'] === [$PORTAL] && $r['errors'] === []);
    check('pending option cleared after success', get_option(PAS_Dashboard_Updater::REACTIVATE_OPTION, 'none') === 'none');

    // 2) افزونهٔ غیرفعال غیرفعال می‌ماند.
    reset_site([$CORE]);
    $r = PAS_Dashboard_Updater::upgrade_files([$SMS], factory());
    check('inactive plugin is updated', $r['done'] === 1);
    check('inactive plugin stays inactive', !is_plugin_active($SMS) && order_of('activate') === []);
    check('other active plugin untouched', is_plugin_active($CORE));

    // 3) خودآپدیت داشبورد + هسته + پورتال: همه فعال، ترتیب هسته اول و داشبورد آخر.
    reset_site([$DASH, $CORE, $PORTAL, $SMS]);
    $r = PAS_Dashboard_Updater::upgrade_files([$DASH, $PORTAL, $CORE], factory());
    check('self-update: all three updated', $r['done'] === 3);
    check('self-update: dashboard reactivated', is_plugin_active($DASH));
    check('self-update: core and portal reactivated', is_plugin_active($CORE) && is_plugin_active($PORTAL));
    check('update order: core first, dashboard last', order_of('upgrade') === [$CORE, $PORTAL, $DASH]);
    check('reactivation order: core first, dashboard last', order_of('activate') === [$CORE, $PORTAL, $DASH]);
    check('not-updated plugin untouched', is_plugin_active($SMS) && !in_array($SMS, order_of('activate'), true));

    // 4) خطای فعال‌سازی گزارش می‌شود.
    reset_site([$PORTAL]);
    $GLOBALS['__fail_act'] = [$PORTAL];
    $r = PAS_Dashboard_Updater::upgrade_files([$PORTAL], factory());
    check('activate_plugin WP_Error lands in errors', $r['done'] === 1 && count($r['errors']) >= 1 && strpos($r['errors'][0], 'boom') !== false);

    // 5) آپدیت ناموفق هم افزونهٔ فعال را خاموش نمی‌گذارد.
    reset_site([$CORE]);
    Fake_Upgrader::$fail = [$CORE => true];
    $r = PAS_Dashboard_Updater::upgrade_files([$CORE], factory());
    check('failed upgrade counted', $r['failed'] === 1 && $r['done'] === 0);
    check('failed upgrade leaves previously active plugin active', is_plugin_active($CORE));

    // 6) چندسایته: فعال در شبکه، در شبکه دوباره فعال می‌شود.
    reset_site([], [$CORE], true);
    $r = PAS_Dashboard_Updater::upgrade_files([$CORE], factory());
    check('network-active plugin reactivated network-wide', is_plugin_active_for_network($CORE) && in_array(['activate', $CORE, true, true], $GLOBALS['__log'], true));

    // 7) درخواست قطع‌شده: گزینهٔ معلق در بارگذاری بعدی پیشخوان تمام می‌شود.
    reset_site([]);
    update_option(PAS_Dashboard_Updater::REACTIVATE_OPTION, [$DASH => false, 'evil/evil.php' => false, $CORE => false]);
    PAS_Dashboard_Updater::resume_reactivation();
    check('resume reactivates whitelisted pending plugins', is_plugin_active($CORE) && is_plugin_active($DASH));
    check('resume never activates non-whitelisted file', !is_plugin_active('evil/evil.php'));
    check('resume order: core first', order_of('activate') === [$CORE, $DASH]);
    check('resume clears pending option', get_option(PAS_Dashboard_Updater::REACTIVATE_OPTION, 'none') === 'none');

    // 8) بدون کپابیلیتی، resume کاری نمی‌کند.
    reset_site([]);
    $GLOBALS['__caps'] = [];
    update_option(PAS_Dashboard_Updater::REACTIVATE_OPTION, [$CORE => false]);
    PAS_Dashboard_Updater::resume_reactivation();
    check('resume requires activate_plugins', !is_plugin_active($CORE) && get_option(PAS_Dashboard_Updater::REACTIVATE_OPTION, 'none') !== 'none');
    $GLOBALS['__caps'] = ['activate_plugins' => true];

    // 9) بررسی ایستا: حلقهٔ آپدیت از upgrade_files می‌گذرد و auto_update دست نخورده است.
    $src = file_get_contents(dirname(__DIR__) . '/plugins/peyvand-amn-unified-dashboard/includes/class-dashboard-updater.php');
    check('perform_updates delegates to upgrade_files', preg_match('/function perform_updates[\s\S]*?self::upgrade_files\(/', $src) === 1);
    check('resume hooked on admin_init', strpos($src, "add_action( 'admin_init', array( __CLASS__, 'resume_reactivation' )") !== false);
    check('auto_update filter unchanged (no activation there)', preg_match('/function auto_update\([\s\S]*?\n\t}\n/', $src, $m) === 1 && strpos($m[0], 'activate') === false);

    echo "\nRESULT: PASS $pass  FAIL $fail\n";
    exit($fail ? 1 : 0);
}
