<?php
/**
 * آزمون پرداخت با کیف پول بله (client-portal 1.18.0) بدون وردپرس:
 * صورتحساب sendInvoice، اعتبارسنجی pre_checkout_query، ثبت idempotent
 * successful_payment و مسیریابی ربات. API بله و دیتابیس با بدل حافظه‌ای.
 * اجرا: php tests/bale-wallet-tests.php
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);

    $GLOBALS['opts']    = ['pam_bale_enabled' => 1, 'pam_bale_token' => '1:x'];
    $GLOBALS['trans']   = [];
    $GLOBALS['actions'] = [];

    function get_option($k, $d = false) { return $GLOBALS['opts'][$k] ?? $d; }
    function update_option($k, $v, $a = null) { $GLOBALS['opts'][$k] = $v; return true; }
    function get_transient($k) { return $GLOBALS['trans'][$k] ?? false; }
    function set_transient($k, $v, $t = 0) { $GLOBALS['trans'][$k] = $v; return true; }
    function sanitize_key($s) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $s)); }
    function do_action(...$a) { $GLOBALS['actions'][] = $a; }
    function wp_salt($scheme = 'auth') { return 'test-salt-' . $scheme; }
    function home_url($p = '') { return 'https://peyvandamn.ir' . $p; }

    final class Pam_Store
    {
        public static function get_session(string $c, string $chat): array { return ['step' => '', 'data' => []]; }
        public static function save_session(string $c, string $chat, string $step, array $data): void {}
        public static function linked_user(string $c, string $ext): int { return 7; }
    }

    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-bale-api.php';
    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-wallet-store.php';
    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-wallet.php';
    require __DIR__ . '/../plugins/pivand-amn-client-portal/includes/messaging/class-pam-bot.php';

    final class Fake_Api extends Pam_Bale_Api
    {
        public array $calls = [];
        public array $sent = [];
        public bool $fail = false;
        public function call(string $method, array $params = []): ?array { $this->calls[] = [$method, $params]; return $this->fail ? null : ['ok' => true]; }
        public function send(string $chat_id, string $text, ?array $markup = null): void { $this->sent[] = ['chat' => $chat_id, 'text' => $text, 'markup' => $markup]; }
        public function answer_callback(string $id, string $t = ''): void {}
        public function last_call(string $method): ?array { foreach (array_reverse($this->calls) as [$m, $p]) { if ($m === $method) { return $p; } } return null; }
        public function count(string $method): int { return count(array_filter($this->calls, fn ($c) => $c[0] === $method)); }
    }

    final class Mem_Repo implements Pam_Wallet_Repo
    {
        public array $targets = [];   // "kind:id" => target
        public array $payments = [];  // id => row
        public array $applied = [];
        public array $orphans = [];
        public bool $apply_ok = true;
        private int $next = 1;

        public function payable_target(string $kind, int $ref_id): ?array { return $this->targets["$kind:$ref_id"] ?? null; }
        public function find_open_payment(string $kind, int $ref_id): ?array
        {
            foreach (array_reverse($this->payments, true) as $p) {
                if ($p['kind'] === $kind && $p['ref_id'] === $ref_id && in_array($p['status'], ['pending', 'invoiced'], true)) { return $p; }
            }
            return null;
        }
        public function find_payment(int $id): ?array { return $this->payments[$id] ?? null; }
        public function find_payment_by_token(string $token): ?array { foreach ($this->payments as $p) { if (($p['pay_token'] ?? '') === $token) { return $p; } } return null; }
        public function find_by_charge(string $charge_id): ?array
        {
            foreach ($this->payments as $p) { if (($p['charge_id'] ?? null) === $charge_id) { return $p; } }
            foreach ($this->orphans as $o) { if ($o['charge_id'] === $charge_id) { return $o; } }
            return null;
        }
        public function create_payment(array $row): int
        {
            foreach ($this->payments as &$p) { if ($p['kind'] === $row['kind'] && $p['ref_id'] === $row['ref_id'] && in_array($p['status'], ['pending', 'invoiced'], true)) { $p['status'] = 'void'; } }
            unset($p);
            $id = $this->next++;
            $this->payments[$id] = $row + ['id' => $id, 'status' => 'pending', 'charge_id' => null, 'chat_id' => ''];
            return $id;
        }
        public function mark_invoiced(int $id, string $chat_id): void { $this->payments[$id]['status'] = 'invoiced'; $this->payments[$id]['chat_id'] = $chat_id; }
        public function mark_paid(int $id, string $charge_id, string $prov, string $payer, int $amount): bool
        {
            $p = $this->payments[$id] ?? null;
            if (!$p || !in_array($p['status'], ['pending', 'invoiced'], true) || $p['charge_id'] !== null) { return false; }
            $this->payments[$id]['status'] = 'paid';
            $this->payments[$id]['charge_id'] = $charge_id;
            return true;
        }
        public function set_status(int $id, string $status, string $note = ''): void { $this->payments[$id]['status'] = $status; }
        public function record_orphan(?array $payment, string $charge_id, string $prov, string $payer, int $amount, string $note): void
        {
            if ($this->find_by_charge($charge_id) === null) { $this->orphans[] = ['charge_id' => $charge_id, 'note' => $note]; }
        }
        public function apply_paid(string $kind, int $ref_id, string $ref, string $charge_id): bool
        {
            if (!$this->apply_ok) { return false; }
            $this->applied[] = [$kind, $ref_id, $ref];
            unset($this->targets["$kind:$ref_id"]); // دیگر قابل پرداخت نیست
            return true;
        }
    }

    $pass = 0;
    $fail = 0;
    function check(bool $cond, string $label): void
    {
        global $pass, $fail;
        if ($cond) { $pass++; } else { $fail++; echo "FAIL: $label\n"; }
    }

    function fresh(): array
    {
        $GLOBALS['opts']['pam_wallet_enabled'] = 1;
        $GLOBALS['opts']['pam_wallet_test_mode'] = 1;
        unset($GLOBALS['opts']['pam_wallet_provider_token']);
        $api  = new Fake_Api();
        $repo = new Mem_Repo();
        $repo->targets['booking:41'] = ['user_id' => 7, 'amount_toman' => 1800000, 'label' => 'زوج‌درمانی حضوری', 'description' => 'نوبت زوج‌درمانی حضوري — 2027-01-03 11:00 (شماره 41)'];
        $repo->targets['package:5']  = ['user_id' => 7, 'amount_toman' => 7200000, 'label' => 'بسته 5 جلسه‌ای', 'description' => 'بسته 5 جلسه‌ای مشاوره فردی (شماره 5)'];

        return [$api, $repo, new Pam_Wallet($api, $repo)];
    }

    function pay_msg(string $payload, int $total, string $charge, string $prov = 'TRK-1'): array
    {
        return ['chat' => ['id' => 900, 'type' => 'private'], 'from' => ['id' => 900], 'successful_payment' => [
            'currency' => 'IRR', 'total_amount' => $total, 'invoice_payload' => $payload,
            'telegram_payment_charge_id' => $charge, 'provider_payment_charge_id' => $prov,
        ]];
    }

    // ── تنظیمات و توکن ──────────────────────────────────────────────
    [$api, $repo, $w] = fresh();
    check(Pam_Wallet::enabled(), 'enabled in test mode without stored token');
    check(Pam_Wallet::provider_token() === 'WALLET-TEST-1111111111111111', 'test token used in test mode');
    $GLOBALS['opts']['pam_wallet_test_mode'] = 0;
    check(!Pam_Wallet::enabled(), 'live mode without token is disabled');
    $GLOBALS['opts']['pam_wallet_provider_token'] = 'LIVE-abc_123:XYZ';
    check(Pam_Wallet::enabled() && Pam_Wallet::provider_token() === 'LIVE-abc_123:XYZ', 'live mode uses stored token');
    $GLOBALS['opts']['pam_wallet_enabled'] = 0;
    check(!Pam_Wallet::enabled(), 'toggle off disables');
    check(Pam_Wallet::valid_token_format('WALLET-TEST-1111111111111111'), 'test token format accepted');
    check(Pam_Wallet::valid_token_format('123456:ab-CD_ef.gh/ij+kl='), 'generic token format accepted');
    check(!Pam_Wallet::valid_token_format('has space token'), 'token with space rejected');
    check(!Pam_Wallet::valid_token_format('short'), 'too short token rejected');
    check(Pam_Wallet::toman_to_rial(1800000) === 18000000, 'toman→rial ×10');

    // ── لینک عمیق ──────────────────────────────────────────────────
    [$api, $repo, $w] = fresh();
    $GLOBALS['opts']['pam_wallet_enabled'] = 0;
    check($w->link_for('booking', 41, 7) === '', 'no link when disabled');
    $GLOBALS['opts']['pam_wallet_enabled'] = 1;
    $link = $w->link_for('booking', 41, 7);
    check((bool) preg_match('#^https://ble\.ir/peyvandamn_bot\?start=pay_[a-f0-9]{24}$#', $link), 'deep link shape: ' . $link);
    check($w->link_for('booking', 41, 7) === $link, 'open payment reused');
    check($w->link_for('booking', 41, 8) === '', 'other user gets no link');
    check($w->link_for('booking', 99, 7) === '', 'non-payable booking gets no link');
    check(count($repo->payments) === 1 && $repo->payments[1]['amount_rial'] === 18000000, 'one payment row in rial');
    $GLOBALS['opts']['pam_bale_bot_username'] = '@Other_Bot';
    check(str_starts_with($w->link_for('booking', 41, 7), 'https://ble.ir/Other_Bot?start=pay_'), 'bot username option used');
    unset($GLOBALS['opts']['pam_bale_bot_username']);

    // ── payload صورتحساب ─────────────────────────────────────────────
    [$api, $repo, $w] = fresh();
    $p   = $w->ensure_payment('booking', 41, 7);
    $inv = $w->build_invoice($p, $repo->targets['booking:41'], '900');
    check($inv['chat_id'] === '900', 'invoice chat_id');
    check(mb_strlen($inv['title']) >= 1 && mb_strlen($inv['title']) <= 32, 'title 1..32 chars');
    check(mb_strlen($inv['description']) >= 1 && mb_strlen($inv['description']) <= 255, 'description 1..255 chars');
    check((bool) preg_match('/^pw:1:[a-f0-9]{16}$/', $inv['payload']) && strlen($inv['payload']) <= 128, 'payload format and ≤128 bytes');
    check($inv['provider_token'] === Pam_Wallet::TEST_TOKEN, 'invoice uses test token');
    check($inv['prices'] === [['label' => 'زوج‌درمانی حضوری', 'amount' => 18000000]], 'prices LabeledPrice in rial');
    check(!array_key_exists('currency', $inv), 'no currency param (Bale sendInvoice has none; always IRR)');
    $pk  = $w->ensure_payment('package', 5, 7);
    $inv = $w->build_invoice($pk, $repo->targets['package:5'], '900');
    check($inv['prices'][0]['amount'] === 72000000 && $inv['title'] === 'بسته جلسات پیوند امن', 'package invoice amount and title');
    check(Pam_Wallet::parse_payload('pw:12:0123456789abcdef') === [12, '0123456789abcdef'], 'parse payload');
    check(Pam_Wallet::parse_payload('pw:12:xyz') === null && Pam_Wallet::parse_payload('other') === null, 'reject malformed payload');

    // ── /start pay_ ─────────────────────────────────────────────────
    [$api, $repo, $w] = fresh();
    $p = $w->ensure_payment('booking', 41, 7);
    $w->start('900', (string) $p['pay_token']);
    $sent = $api->last_call('sendInvoice');
    check($sent !== null && $sent['prices'][0]['amount'] === 18000000, 'start sends invoice');
    check($repo->payments[1]['status'] === 'invoiced' && $repo->payments[1]['chat_id'] === '900', 'payment marked invoiced');
    $api2 = new Fake_Api(); $w2 = new Pam_Wallet($api2, $repo);
    $w2->start('900', 'deadbeefdeadbeefdeadbeef');
    check($api2->count('sendInvoice') === 0 && str_contains(end($api2->sent)['text'], 'معتبر نیست'), 'unknown token refused');
    $api->fail = true; $p2 = $w->ensure_payment('package', 5, 7); $w->start('900', (string) $p2['pay_token']);
    check($repo->payments[$p2['id']]['status'] === 'pending', 'failed sendInvoice leaves payment pending');

    // ── pre_checkout_query ──────────────────────────────────────────
    [$api, $repo, $w] = fresh();
    $p   = $w->ensure_payment('booking', 41, 7);
    $pl  = $w->build_invoice($p, $repo->targets['booking:41'], '900')['payload'];
    $q   = ['id' => 'q1', 'from' => ['id' => 900], 'currency' => 'IRR', 'total_amount' => 18000000, 'invoice_payload' => $pl];
    check($w->handle_pre_checkout($q) === true, 'valid pre-checkout ok');
    $ans = $api->last_call('answerPreCheckoutQuery');
    check($ans === ['pre_checkout_query_id' => 'q1', 'ok' => true], 'answerPreCheckoutQuery ok=true params');
    check($w->handle_pre_checkout(['total_amount' => 1000] + $q) === false, 'wrong amount refused');
    $ans = $api->last_call('answerPreCheckoutQuery');
    check($ans['ok'] === false && $ans['error_message'] !== '', 'refusal carries error_message');
    check($w->handle_pre_checkout(['invoice_payload' => 'pw:1:0000000000000000'] + $q) === false, 'tampered signature refused');
    check($w->handle_pre_checkout(['currency' => 'USD'] + $q) === false, 'non-IRR currency refused');
    $saved = $repo->targets['booking:41']; unset($repo->targets['booking:41']);
    check($w->handle_pre_checkout($q) === false, 'booking no longer payable refused');
    $repo->targets['booking:41'] = ['amount_toman' => 2000000] + $saved;
    check($w->handle_pre_checkout($q) === false, 'price changed since invoice refused');
    $repo->targets['booking:41'] = $saved;
    $GLOBALS['opts']['pam_wallet_enabled'] = 0;
    check($w->handle_pre_checkout($q) === false, 'disabled wallet refuses pre-checkout');
    $GLOBALS['opts']['pam_wallet_enabled'] = 1;
    check($w->handle_pre_checkout(['id' => ''] + $q) === false && $api->count('answerPreCheckoutQuery') === 7, 'missing id: no answer sent');

    // ── successful_payment (idempotent) ─────────────────────────────
    [$api, $repo, $w] = fresh();
    $p  = $w->ensure_payment('booking', 41, 7);
    $pl = $w->build_invoice($p, $repo->targets['booking:41'], '900')['payload'];
    check($w->handle_successful_payment(pay_msg($pl, 18000000, 'CH-1', 'TRK-77')) === 'recorded', 'first successful_payment recorded');
    check($repo->applied === [['booking', 41, 'BW-TRK-77']], 'booking marked paid once with provider tracking ref');
    check($repo->payments[1]['status'] === 'paid' && $repo->payments[1]['charge_id'] === 'CH-1', 'payment row paid with charge id');
    check($w->handle_successful_payment(pay_msg($pl, 18000000, 'CH-1', 'TRK-77')) === 'duplicate', 'same charge again is duplicate');
    check(count($repo->applied) === 1, 'duplicate does not re-apply');
    check($w->handle_successful_payment(pay_msg($pl, 18000000, 'CH-2')) === 'double_paid', 'second charge for same invoice flagged');
    check(count($repo->applied) === 1 && count($repo->orphans) === 1 && $repo->orphans[0]['charge_id'] === 'CH-2', 'double payment recorded for refund, not applied');
    check($w->handle_successful_payment(pay_msg($pl, 18000000, 'CH-2')) === 'duplicate', 'repeated double charge is duplicate');
    check(str_contains($api->sent[0]['text'], 'منتظر') || str_contains($api->sent[0]['text'], 'تأیید'), 'client told reception still confirms');

    [$api, $repo, $w] = fresh();
    $p  = $w->ensure_payment('package', 5, 7);
    $pl = $w->build_invoice($p, $repo->targets['package:5'], '900')['payload'];
    check($w->handle_successful_payment(pay_msg($pl, 1000, 'CH-9')) === 'unapplied', 'amount mismatch not applied');
    check($repo->applied === [] && $repo->payments[1]['status'] === 'paid_unapplied', 'mismatch kept for manual review');
    check($w->handle_successful_payment(pay_msg('pw:1:0000000000000000', 72000000, 'CH-10')) === 'invalid', 'bad payload invalid');
    check($w->handle_successful_payment(pay_msg($pl, 72000000, '')) === 'invalid', 'missing charge id invalid');

    [$api, $repo, $w] = fresh();
    $p  = $w->ensure_payment('package', 5, 7);
    $pl = $w->build_invoice($p, $repo->targets['package:5'], '900')['payload'];
    check($w->handle_successful_payment(pay_msg($pl, 72000000, 'CH-P')) === 'recorded' && $repo->applied[0][0] === 'package', 'package payment recorded (activation left to reception)');
    $repo2 = $repo; $repo2->apply_ok = false;
    $p3 = $w->ensure_payment('booking', 41, 7);
    $pl3 = $w->build_invoice($p3, $repo->targets['booking:41'], '900')['payload'];
    check($w->handle_successful_payment(pay_msg($pl3, 18000000, 'CH-Q')) === 'unapplied', 'cancelled-meanwhile booking → unapplied');

    // ── مسیریابی ربات ──────────────────────────────────────────────
    [$api, $repo, $w] = fresh();
    $bot = new Pam_Bot($api, $w);
    $p   = $w->ensure_payment('booking', 41, 7);
    $bot->handle_update(['update_id' => 1, 'message' => ['chat' => ['id' => 900, 'type' => 'private'], 'from' => ['id' => 900], 'text' => '/start pay_' . $p['pay_token']]]);
    check($api->count('sendInvoice') === 1, 'bot /start pay_ sends invoice');
    $firstInvoiceIdx = null; $welcomeIdx = null; $pendingIdx = null;
    foreach ($api->sent as $i => $m) {
        if ($welcomeIdx === null && isset($m['markup']['inline_keyboard']) && str_contains($m['text'], 'پیوند امن')) { $welcomeIdx = $i; }
        if ($pendingIdx === null && str_starts_with($m['text'], 'نوبت در انتظار پرداخت شما:')) { $pendingIdx = $i; }
    }
    check($welcomeIdx !== null && $pendingIdx !== null && $welcomeIdx < $pendingIdx, '/start pay_: welcome first, then pending line');
    check($pendingIdx !== null && str_contains($api->sent[$pendingIdx]['text'], '۱٬۸۰۰٬۰۰۰ تومان'), 'pending line shows amount in toman');
    $pl = $api->last_call('sendInvoice')['payload'];
    $bot->handle_update(['update_id' => 2, 'pre_checkout_query' => ['id' => 'pq', 'currency' => 'IRR', 'total_amount' => 18000000, 'invoice_payload' => $pl, 'from' => ['id' => 900]]]);
    check(($api->last_call('answerPreCheckoutQuery')['ok'] ?? null) === true, 'bot routes pre_checkout_query');
    $GLOBALS['trans'] = ['pam_rl_' . md5('bale900') => 999]; // محدودیت نرخ پر است
    $bot->handle_update(['update_id' => 3, 'message' => pay_msg($pl, 18000000, 'CH-B')]);
    check(count($repo->applied) === 1, 'successful_payment processed even when rate-limited');
    $GLOBALS['trans'] = [];

    echo "bale-wallet-tests: $pass passed, $fail failed\n";
    exit($fail === 0 ? 0 : 1);
}
