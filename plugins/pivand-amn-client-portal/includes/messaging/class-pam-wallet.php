<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * پرداخت با کیف پول بله (۱.۱۸.۰) — مستندات: https://docs.bale.ai (بخش «پرداخت»).
 *
 * جریان:
 *  ۱. پنل/چک‌اوت برای نوبتِ «در انتظار تایید واریز» یا بسته‌ی «در انتظار واریز»
 *     یک ردیف pam_wallet_payments با توکن تصادفی می‌سازد و لینک عمیق
 *     https://ble.ir/<bot>?start=pay_<token> را نشان می‌دهد.
 *  ۲. ربات با /start pay_<token> صورتحساب sendInvoice می‌فرستد (مبلغ به ریال =
 *     تومانِ لیست قیمت × ۱۰؛ payload = pw:<id>:<امضا>).
 *  ۳. pre_checkout_query: پیش از نهایی‌شدن، دوباره بررسی می‌شود که نوبت/بسته
 *     هنوز قابل پرداخت و مبلغ همان است، سپس answerPreCheckoutQuery (حداکثر ۱۰ ثانیه).
 *  ۴. message.successful_payment: تنها مبنای ثبت پرداخت. idempotent با
 *     telegram_payment_charge_id (UNIQUE). نوبت → payment_state=paid و
 *     «منتظر تأیید پذیرش» (پذیرش همچنان تأیید نهایی می‌کند)؛ بسته → علامت
 *     «پرداخت‌شده با کیف پول» و فعال‌سازی فقط با تأیید پذیرش (قاعده‌ی فعلی).
 *
 * کارت‌به‌کارت + رسید دست نمی‌خورد. پیش‌فرض خاموش؛ «حالت آزمایشی» با توکن
 * WALLET-TEST-1111111111111111 (فقط مالک بازو می‌تواند پرداخت کند، پولی جابه‌جا نمی‌شود).
 * توکن واقعی فقط در option (autoload=no) یا ثابت PAM_WALLET_PROVIDER_TOKEN؛ هرگز در git یا لاگ.
 */
final class Pam_Wallet
{
    public const TEST_TOKEN     = 'WALLET-TEST-1111111111111111';
    public const START_PREFIX   = 'pay_';
    public const DEFAULT_BOT    = 'peyvandamn_bot';
    public const KIND_BOOKING   = 'booking';
    public const KIND_PACKAGE   = 'package';

    private Pam_Bale_Api $api;
    private Pam_Wallet_Repo $repo;

    public function __construct(Pam_Bale_Api $api, Pam_Wallet_Repo $repo)
    {
        $this->api  = $api;
        $this->repo = $repo;
    }

    // ───────────────────────────── تنظیمات ─────────────────────────────

    public static function enabled(): bool
    {
        if (!(int) get_option('pam_wallet_enabled', 0)) {
            return false;
        }

        return self::provider_token() !== '';
    }

    public static function test_mode(): bool
    {
        return (int) get_option('pam_wallet_test_mode', 1) === 1;
    }

    public static function stored_token(): string
    {
        if (defined('PAM_WALLET_PROVIDER_TOKEN') && is_string(PAM_WALLET_PROVIDER_TOKEN) && PAM_WALLET_PROVIDER_TOKEN !== '') {
            return PAM_WALLET_PROVIDER_TOKEN;
        }

        return (string) get_option('pam_wallet_provider_token', '');
    }

    /** توکنی که واقعاً در sendInvoice می‌رود. */
    public static function provider_token(): string
    {
        return self::test_mode() ? self::TEST_TOKEN : self::stored_token();
    }

    /** قالب مجاز توکن ذخیره‌شده: بدون فاصله، ۸ تا ۲۵۶ نویسه‌ی چاپی. قالب دقیق توکن بله منتشر نشده. */
    public static function valid_token_format(string $token): bool
    {
        return (bool) preg_match('/^[\x21-\x7E]{8,256}$/', $token);
    }

    public static function bot_username(): string
    {
        $u = preg_replace('/[^A-Za-z0-9_]/', '', ltrim((string) get_option('pam_bale_bot_username', self::DEFAULT_BOT), '@'));

        return $u !== '' ? $u : self::DEFAULT_BOT;
    }

    public static function deep_link(string $token): string
    {
        return 'https://ble.ir/' . self::bot_username() . '?start=' . self::START_PREFIX . $token;
    }

    public static function toman_to_rial(int $toman): int
    {
        return $toman * 10;
    }

    private static function secret(): string
    {
        if (function_exists('wp_salt')) {
            return (string) wp_salt('auth');
        }

        return (string) get_option('pam_bale_webhook_secret', 'pam-wallet');
    }

    public static function sign(int $payment_id, int $amount_rial, string $token): string
    {
        return substr(hash_hmac('sha256', $payment_id . '|' . $amount_rial . '|' . $token, self::secret()), 0, 16);
    }

    // ───────────────────────────── لینک پرداخت ─────────────────────────────

    /** لینک عمیق بله برای نوبت/بسته‌ی قابل پرداخت همین مراجع، یا '' اگر ممکن نیست. */
    public function link_for(string $kind, int $ref_id, int $user_id): string
    {
        $payment = $this->ensure_payment($kind, $ref_id, $user_id);

        return $payment !== null ? self::deep_link((string) $payment['pay_token']) : '';
    }

    /** ردیف صورتحساب باز (موجود یا تازه) برای هدفِ قابل پرداختِ همین مراجع. */
    public function ensure_payment(string $kind, int $ref_id, int $user_id): ?array
    {
        if (!self::enabled() || $user_id <= 0) {
            return null;
        }
        $target = $this->repo->payable_target($kind, $ref_id);
        if ($target === null || (int) $target['user_id'] !== $user_id || (int) $target['amount_toman'] <= 0) {
            return null;
        }
        $amount = self::toman_to_rial((int) $target['amount_toman']);
        $open   = $this->repo->find_open_payment($kind, $ref_id);
        if ($open !== null && (int) $open['amount_rial'] === $amount && (int) $open['test_mode'] === (self::test_mode() ? 1 : 0)) {
            return $open;
        }
        $token = bin2hex(random_bytes(12)); // ۲۴ نویسه‌ی hex کوچک؛ با sanitize_key ربات سازگار
        $id    = $this->repo->create_payment([
            'kind'        => $kind,
            'ref_id'      => $ref_id,
            'user_id'     => $user_id,
            'pay_token'   => $token,
            'amount_rial' => $amount,
            'test_mode'   => self::test_mode() ? 1 : 0,
        ]);

        return $id > 0 ? $this->repo->find_payment($id) : null;
    }

    /** از داخل ربات (دکمه‌ی «پرداخت با کیف پول بله» بعد از ثبت نوبت). */
    public function start_for(string $kind, int $ref_id, int $user_id, string $chat_id): void
    {
        if (method_exists($this->repo, 'receipt_submitted') && $this->repo->receipt_submitted($kind, $ref_id)) {
            // ۱.۲۴.۲: رسید کارت‌به‌کارت رسیده؛ صورتحساب تازه ساخته نمی‌شود (پرداخت دوباره).
            $this->api->send($chat_id, '🧾 برای این مورد رسید کارت‌به‌کارت فرستاده‌اید و در انتظار بررسی پذیرش است؛ پرداخت با کیف پول لازم نیست.');

            return;
        }
        $payment = $this->ensure_payment($kind, $ref_id, $user_id);
        if ($payment === null) {
            $this->api->send($chat_id, 'برای این مورد امکان پرداخت با کیف پول بله وجود ندارد. لطفاً از کارت‌به‌کارت و ارسال رسید استفاده کنید.');

            return;
        }
        $this->start($chat_id, (string) $payment['pay_token']);
    }

    // ───────────────────────────── صورتحساب ─────────────────────────────

    /** پارامترهای sendInvoice طبق مستندات بله (بدون currency؛ واحد همیشه ریال است). */
    public function build_invoice(array $payment, array $target, string $chat_id): array
    {
        $amount = (int) $payment['amount_rial'];
        $title  = $payment['kind'] === self::KIND_PACKAGE ? 'بسته جلسات پیوند امن' : 'نوبت مشاوره پیوند امن';
        $desc   = trim((string) ($target['description'] ?? ''));
        if ($desc === '') {
            $desc = $title;
        }
        $desc = self::format_desc_numbers($desc);

        return [
            'chat_id'        => $chat_id,
            'title'          => mb_substr($title, 0, 32),
            'description'    => mb_substr($desc, 0, 255),
            'payload'        => 'pw:' . (int) $payment['id'] . ':' . self::sign((int) $payment['id'], $amount, (string) $payment['pay_token']),
            'provider_token' => self::provider_token(),
            'prices'         => [['label' => mb_substr((string) ($target['label'] ?? $title), 0, 64), 'amount' => $amount]],
        ];
    }

    /**
     * ۱.۱۸.۱ (ظاهری): عددهای بلندِ بی‌جداکننده در متن توضیح صورتحساب (مثل
     * مبلغ ۲۵000000) با جداکننده‌ی هزارگان نوشته می‌شوند. تاریخ/ساعت/شماره‌های
     * کوتاه (کمتر از ۵ رقم، یا چسبیده به - : /) دست نمی‌خورند. مبلغ واقعی
     * (prices) هرگز تغییر نمی‌کند.
     */
    public static function format_desc_numbers(string $text): string
    {
        return (string) preg_replace_callback(
            '/(?<![\d\-:\/.,٬])\d{5,}(?![\d\-:\/.,٬])/u',
            static fn (array $m): string => number_format((float) $m[0], 0, '.', ','),
            $text
        );
    }

    /**
     * ۱.۱۹.۰: یک خط «در انتظار پرداخت» با جزئیات، پیش از صورتحسابِ /start pay_<token>.
     * '' اگر لینک نامعتبر یا دیگر قابل پرداخت نیست (پیام خطای start() کافی است).
     */
    public function pending_summary(string $token): string
    {
        if (!self::enabled()) {
            return '';
        }
        $token   = strtolower(preg_replace('/[^a-f0-9]/i', '', $token));
        $payment = $token !== '' ? $this->repo->find_payment_by_token($token) : null;
        if ($payment === null || $this->payable_error($payment) !== null) {
            return '';
        }
        $target = (array) $this->repo->payable_target((string) $payment['kind'], (int) $payment['ref_id']);
        $head   = $payment['kind'] === self::KIND_PACKAGE ? 'بسته‌ی در انتظار پرداخت شما:' : 'نوبت در انتظار پرداخت شما:';

        return $head . "\n" . $this->target_lines($payment, $target);
    }

    /** جزئیات خوانا: مورد، زمان (شمسی اگر ممکن)، مبلغ به تومان. */
    private function target_lines(array $payment, array $target): string
    {
        $lines = [];
        if ($payment['kind'] === self::KIND_BOOKING && !empty($target['booking_date']) && class_exists('Pam_Bot')) {
            $bot     = new Pam_Bot($this->api, $this);
            $lines[] = '• ' . (string) ($target['label'] ?? 'نوبت مشاوره');
            $lines[] = '• ' . $bot->jalali((string) $target['booking_date']) . ' ساعت ' . $bot->fa_digits(substr((string) ($target['booking_time'] ?? ''), 0, 5));
            $lines[] = '• شماره نوبت: ' . $bot->fa_digits((string) (int) $payment['ref_id']);
        } else {
            $lines[] = '• ' . self::format_desc_numbers((string) ($target['description'] ?? $target['label'] ?? ''));
        }
        $lines[] = '• مبلغ: ' . self::format_toman(intdiv((int) $payment['amount_rial'], 10));

        return implode("\n", $lines);
    }

    public static function format_toman(int $toman): string
    {
        return strtr(number_format($toman), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹', ',' => '٬']) . ' تومان';
    }

    /** /start pay_<token> در گفتگوی خصوصی. */
    public function start(string $chat_id, string $token): void
    {
        if (!self::enabled()) {
            $this->api->send($chat_id, 'پرداخت با کیف پول بله فعلاً فعال نیست. لطفاً از روش کارت‌به‌کارت و ارسال رسید استفاده کنید.');

            return;
        }
        $token   = strtolower(preg_replace('/[^a-f0-9]/i', '', $token));
        $payment = $token !== '' ? $this->repo->find_payment_by_token($token) : null;
        $error   = $this->payable_error($payment);
        if ($error !== null) {
            $this->api->send($chat_id, $error);

            return;
        }
        $target = $this->repo->payable_target((string) $payment['kind'], (int) $payment['ref_id']);
        $params = $this->build_invoice($payment, (array) $target, $chat_id);
        $sent   = $this->api->call('sendInvoice', $params);
        if ($sent === null) {
            $this->api->send($chat_id, 'ارسال صورتحساب کیف پول ناموفق بود. لطفاً چند دقیقه بعد دوباره امتحان کنید یا از کارت‌به‌کارت استفاده کنید.');

            return;
        }
        $this->repo->mark_invoiced((int) $payment['id'], $chat_id);
        $note = self::test_mode() ? "\n(حالت آزمایشی: پولی جابه‌جا نمی‌شود و فقط مالک بازو می‌تواند پرداخت کند.)" : '';
        $this->api->send($chat_id, 'صورتحساب بالا را با «پرداخت» از کیف پول بله بپردازید. بعد از پرداخت، نوبت/بسته منتظر تأیید نهایی پذیرش می‌ماند.' . $note);
    }

    /** null یعنی قابل پرداخت؛ وگرنه پیام فارسی خطا. */
    private function payable_error(?array $payment, ?int $total_rial = null): ?string
    {
        if ($payment === null) {
            return 'لینک پرداخت معتبر نیست یا منقضی شده است. لطفاً از پنل مراجعان دوباره لینک بگیرید.';
        }
        if (!in_array((string) $payment['status'], ['pending', 'invoiced'], true)) {
            return 'این صورتحساب قبلاً پرداخت یا باطل شده است.';
        }
        $target = $this->repo->payable_target((string) $payment['kind'], (int) $payment['ref_id']);
        if ($target === null) {
            return 'این نوبت/بسته دیگر قابل پرداخت نیست (ممکن است لغو یا قبلاً پرداخت شده باشد). با پذیرش تماس بگیرید.';
        }
        $expected = self::toman_to_rial((int) $target['amount_toman']);
        if ($expected <= 0 || $expected !== (int) $payment['amount_rial'] || (int) $target['user_id'] !== (int) $payment['user_id']) {
            return 'مبلغ یا مشخصات این صورتحساب تغییر کرده است. لطفاً از پنل مراجعان لینک تازه بگیرید.';
        }
        if ($total_rial !== null && $total_rial !== $expected) {
            return 'مبلغ پرداخت با صورتحساب یکی نیست.';
        }

        return null;
    }

    /** @return array{0:int,1:string}|null [payment_id, sig] */
    public static function parse_payload(string $payload): ?array
    {
        if (!preg_match('/^pw:(\d{1,18}):([a-f0-9]{16})$/', $payload, $m)) {
            return null;
        }

        return [(int) $m[1], $m[2]];
    }

    private function payment_from_payload(string $payload): ?array
    {
        $parsed = self::parse_payload($payload);
        if ($parsed === null) {
            return null;
        }
        $payment = $this->repo->find_payment($parsed[0]);
        if ($payment === null) {
            return null;
        }
        $sig = self::sign((int) $payment['id'], (int) $payment['amount_rial'], (string) $payment['pay_token']);

        return hash_equals($sig, $parsed[1]) ? $payment : null;
    }

    // ───────────────────────────── pre_checkout_query ─────────────────────────────

    /** @return bool پاسخ ok که به بله داده شد */
    public function handle_pre_checkout(array $q): bool
    {
        $id = (string) ($q['id'] ?? '');
        if ($id === '') {
            return false;
        }
        $error = null;
        if (!self::enabled()) {
            $error = 'پرداخت با کیف پول فعلاً غیرفعال است.';
        } else {
            $currency = (string) ($q['currency'] ?? 'IRR');
            if ($currency !== '' && strtoupper($currency) !== 'IRR') {
                $error = 'واحد پول پشتیبانی نمی‌شود.';
            } else {
                $payment = $this->payment_from_payload((string) ($q['invoice_payload'] ?? ''));
                $error   = $payment === null ? 'صورتحساب معتبر نیست.' : $this->payable_error($payment, (int) ($q['total_amount'] ?? -1));
            }
        }
        $params = ['pre_checkout_query_id' => $id, 'ok' => $error === null];
        if ($error !== null) {
            $params['error_message'] = mb_substr($error, 0, 200);
        }
        $this->api->call('answerPreCheckoutQuery', $params);

        return $error === null;
    }

    // ───────────────────────────── successful_payment ─────────────────────────────

    /**
     * @return string recorded | duplicate | double_paid | unapplied | invalid
     */
    public function handle_successful_payment(array $msg): string
    {
        $sp        = (array) ($msg['successful_payment'] ?? []);
        $chat_id   = (string) ($msg['chat']['id'] ?? '');
        $payer_id  = (string) ($msg['from']['id'] ?? $chat_id);
        $charge_id = substr(trim((string) ($sp['telegram_payment_charge_id'] ?? '')), 0, 80);
        $provider  = substr(trim((string) ($sp['provider_payment_charge_id'] ?? '')), 0, 80);
        $total     = (int) ($sp['total_amount'] ?? 0);

        if ($charge_id === '') {
            $this->log('wallet_payment_without_charge_id', []);

            return 'invalid';
        }
        // idempotent: همان charge دوبار (تکرار update یا webhook) اثری ندارد.
        if ($this->repo->find_by_charge($charge_id) !== null) {
            return 'duplicate';
        }

        $payment = $this->payment_from_payload((string) ($sp['invoice_payload'] ?? ''));
        if ($payment === null) {
            $this->repo->record_orphan(null, $charge_id, $provider, $payer_id, $total, 'payload نامعتبر');
            $this->log('wallet_payment_invalid_payload', ['charge' => $charge_id]);
            $this->notify_admin('پرداخت کیف پول بله با صورتحساب نامعتبر — بررسی و در صورت لزوم برگشت وجه');

            return 'invalid';
        }

        if (!$this->repo->mark_paid((int) $payment['id'], $charge_id, $provider, $payer_id, $total)) {
            // همین صورتحساب قبلاً با charge دیگری پرداخت شده → پرداخت دوم برای برگشت وجه ثبت می‌شود.
            $this->repo->record_orphan($payment, $charge_id, $provider, $payer_id, $total, 'پرداخت تکراری یک صورتحساب');
            $this->log('wallet_payment_double', ['payment_id' => (int) $payment['id']]);
            $this->notify_admin('پرداخت تکراری کیف پول بله برای صورتحساب ' . (int) $payment['id'] . ' — برگشت وجه لازم است');
            if ($chat_id !== '') {
                $this->api->send($chat_id, 'این صورتحساب قبلاً پرداخت شده بود. پرداخت دوم شما ثبت شد و پذیرش برای برگشت وجه با شما هماهنگ می‌کند.');
            }

            return 'double_paid';
        }

        $expected = (int) $payment['amount_rial'];
        $target   = (array) $this->repo->payable_target((string) $payment['kind'], (int) $payment['ref_id']);
        $ref      = 'BW-' . ($provider !== '' ? $provider : $charge_id);
        $applied  = $total === $expected && $this->repo->apply_paid((string) $payment['kind'], (int) $payment['ref_id'], $ref, $charge_id);
        if (!$applied) {
            $this->repo->set_status((int) $payment['id'], 'paid_unapplied', $total !== $expected ? 'مبلغ متفاوت' : 'نوبت/بسته دیگر قابل پرداخت نبود');
            $this->log('wallet_payment_unapplied', ['payment_id' => (int) $payment['id']]);
            $this->notify_admin('پرداخت کیف پول بله ثبت شد ولی روی نوبت/بسته اعمال نشد (صورتحساب ' . (int) $payment['id'] . ') — بررسی دستی');
            if ($chat_id !== '') {
                $this->api->send($chat_id, 'پرداخت شما دریافت شد (کد پیگیری ' . $ref . ') اما نیاز به بررسی پذیرش دارد. همکاران ما به‌زودی با شما تماس می‌گیرند.');
            }

            return 'unapplied';
        }

        $this->log('wallet_payment_recorded', ['payment_id' => (int) $payment['id'], 'kind' => (string) $payment['kind'], 'test' => (int) $payment['test_mode']]);
        $this->notify_admin('پرداخت کیف پول بله دریافت شد (' . ($payment['kind'] === self::KIND_PACKAGE ? 'بسته' : 'نوبت') . ' ' . (int) $payment['ref_id'] . ') — منتظر تأیید پذیرش');
        if ($chat_id !== '') {
            $this->api->send($chat_id, self::receipt_text($payment, $target, $total, $ref, $this->api));
        }
        // ۱.۲۲.۰: هشدار پذیرش در بله (Pam_Staff).
        if (function_exists('do_action')) {
            do_action('pam_wallet_payment_recorded', (string) $payment['kind'], (int) $payment['ref_id'], intdiv($total, 10));
        }

        return 'recorded';
    }

    /** ۱.۱۹.۰ — رسید خوانای پرداخت موفق: مبلغ، نوبت/بسته، شماره پیگیری، «منتظر تأیید پذیرش». */
    public static function receipt_text(array $payment, array $target, int $total_rial, string $ref, ?Pam_Bale_Api $api = null): string
    {
        $is_pkg = $payment['kind'] === self::KIND_PACKAGE;
        $lines  = ['✅ پرداخت شما با کیف پول بله انجام شد.', '', '🧾 رسید پرداخت'];
        $lines[] = '• مبلغ: ' . self::format_toman(intdiv($total_rial, 10));
        if (!$is_pkg && !empty($target['booking_date']) && class_exists('Pam_Bot')) {
            $bot     = new Pam_Bot($api);
            $lines[] = '• نوبت: ' . (string) ($target['label'] ?? '') . ' — ' . $bot->jalali((string) $target['booking_date']) . ' ساعت ' . $bot->fa_digits(substr((string) ($target['booking_time'] ?? ''), 0, 5));
            $lines[] = '• شماره نوبت: ' . $bot->fa_digits((string) (int) $payment['ref_id']);
        } else {
            $desc    = trim((string) ($target['description'] ?? ''));
            $lines[] = ($is_pkg ? '• بسته: ' : '• نوبت: ') . ($desc !== '' ? self::format_desc_numbers($desc) : 'شماره ' . (int) $payment['ref_id']);
        }
        $lines[] = '• شماره پیگیری: ' . $ref;
        $lines[] = '';
        $lines[] = $is_pkg
            ? '⏳ وضعیت: منتظر تأیید پذیرش — بسته بعد از تأیید پذیرش فعال می‌شود.'
            : '⏳ وضعیت: منتظر تأیید پذیرش — نوبت بعد از تأیید نهایی پذیرش قطعی می‌شود و نتیجه از همین بازو اعلام می‌شود.';

        return implode("\n", $lines);
    }

    private function log(string $action, array $ctx): void
    {
        if (function_exists('ZoojDarman\\ClientPortal\\audit_log')) {
            \ZoojDarman\ClientPortal\audit_log($action, $ctx);
        }
    }

    private function notify_admin(string $subject): void
    {
        if (function_exists('do_action')) {
            do_action('pam_wallet_admin_notice', $subject);
        }
    }
}
