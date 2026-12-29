<?php

declare(strict_types=1);

use ZoojDarman\ClientPortal\Booking_State;
use ZoojDarman\ClientPortal\Installer;

if (!defined('ABSPATH')) {
    exit;
}

/** دسترسی داده‌ی کیف پول بله؛ در آزمون‌ها با پیاده‌سازی حافظه‌ای جایگزین می‌شود. */
interface Pam_Wallet_Repo
{
    /** @return array{user_id:int, amount_toman:int, label:string, description:string}|null فقط اگر هنوز قابل پرداخت است */
    public function payable_target(string $kind, int $ref_id): ?array;

    public function find_open_payment(string $kind, int $ref_id): ?array;

    public function find_payment(int $id): ?array;

    public function find_payment_by_token(string $token): ?array;

    public function find_by_charge(string $charge_id): ?array;

    public function create_payment(array $row): int;

    public function mark_invoiced(int $id, string $chat_id): void;

    /** شرطی: فقط از pending/invoiced → paid. true یعنی همین فراخوانی ثبت کرد. */
    public function mark_paid(int $id, string $charge_id, string $provider_charge_id, string $payer_id, int $amount_rial): bool;

    public function set_status(int $id, string $status, string $note = ''): void;

    public function record_orphan(?array $payment, string $charge_id, string $provider_charge_id, string $payer_id, int $amount_rial, string $note): void;

    /** اعمال پرداخت روی نوبت/بسته (شرطی و idempotent). */
    public function apply_paid(string $kind, int $ref_id, string $ref, string $charge_id): bool;
}

/** پیاده‌سازی $wpdb. جدول افزایشی pam_wallet_payments (PAM_MSG_DB_VERSION 2). */
final class Pam_Wallet_Store implements Pam_Wallet_Repo
{
    private const BOOKING_PAYABLE = ['در انتظار تایید واریز', 'در انتظار پرداخت'];

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'pam_wallet_payments';
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        dbDelta("CREATE TABLE $t (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(10) NOT NULL DEFAULT '',
            ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            pay_token varchar(40) NULL DEFAULT NULL,
            amount_rial bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            test_mode tinyint(1) NOT NULL DEFAULT 0,
            chat_id varchar(64) NOT NULL DEFAULT '',
            payer_id varchar(64) NOT NULL DEFAULT '',
            charge_id varchar(80) NULL DEFAULT NULL,
            provider_charge_id varchar(80) NOT NULL DEFAULT '',
            paid_amount bigint(20) unsigned NOT NULL DEFAULT 0,
            note varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            updated_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            paid_at datetime NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY pay_token (pay_token),
            UNIQUE KEY charge_id (charge_id),
            KEY target (kind,ref_id)
        ) " . $wpdb->get_charset_collate() . ';');
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function row(string $sql): ?array
    {
        global $wpdb;
        $r = $wpdb->get_row($sql, ARRAY_A);

        return is_array($r) ? $r : null;
    }

    /** ۱.۲۴.۲ — نوبت رسید دارد: receipt_path پر است یا ردیف در انتظار در zdp_booking_receipts. */
    public static function booking_receipt_submitted(array $b): bool
    {
        if ((string) ($b['receipt_path'] ?? '') !== '') {
            return true;
        }

        return class_exists('\\ZoojDarman\\ClientPortal\\Booking_Receipts')
            && \ZoojDarman\ClientPortal\Booking_Receipts::pending_for_booking((int) ($b['id'] ?? 0)) !== null;
    }

    /** ۱.۲۴.۲ — برای پیام روشن «رسید فرستاده‌اید» به‌جای «قابل پرداخت نیست». */
    public function receipt_submitted(string $kind, int $ref_id): bool
    {
        global $wpdb;
        if ($kind === Pam_Wallet::KIND_BOOKING) {
            $b = $this->row($wpdb->prepare('SELECT * FROM ' . Installer::table('bookings') . ' WHERE id = %d', $ref_id));

            return $b !== null && self::booking_receipt_submitted($b);
        }
        if ($kind === Pam_Wallet::KIND_PACKAGE) {
            $p = $this->row($wpdb->prepare('SELECT * FROM ' . Installer::table('packages') . ' WHERE id = %d', $ref_id));

            return $p !== null && (string) ($p['receipt_path'] ?? '') !== '';
        }

        return false;
    }

    public function payable_target(string $kind, int $ref_id): ?array
    {
        global $wpdb;
        if ($kind === Pam_Wallet::KIND_BOOKING) {
            $b = $this->row($wpdb->prepare('SELECT * FROM ' . Installer::table('bookings') . ' WHERE id = %d', $ref_id));
            if ($b === null || !in_array((string) $b['status'], self::BOOKING_PAYABLE, true)) {
                return null;
            }
            if ((string) $b['booking_date'] < current_time('Y-m-d')) {
                return null;
            }
            // ۱.۲۱.۰: نوبتی که مهلت پرداختش گذشته (حتی پیش از اجرای کرون) قابل پرداخت نیست.
            if (class_exists('\\ZoojDarman\\ClientPortal\\Payment_Hold') && \ZoojDarman\ClientPortal\Payment_Hold::is_expired_row((object) $b)) {
                return null;
            }
            // ۱.۲۴.۲: رسید کارت‌به‌کارت فرستاده شده (یا در انتظار بررسی است) → پرداخت کیف پول = پرداخت دوباره.
            if (self::booking_receipt_submitted($b)) {
                return null;
            }
            $price = (int) preg_replace('/\D+/', '', (string) $b['price']);

            return [
                'user_id'      => (int) $b['user_id'],
                'amount_toman' => $price,
                'label'        => (string) $b['service_name'],
                'description'  => 'نوبت ' . $b['service_name'] . ' — ' . $b['booking_date'] . ' ' . substr((string) $b['booking_time'], 0, 5) . ' (شماره ' . (int) $b['id'] . ')',
                'booking_date' => (string) $b['booking_date'],
                'booking_time' => (string) $b['booking_time'],
            ];
        }
        if ($kind === Pam_Wallet::KIND_PACKAGE) {
            $p = $this->row($wpdb->prepare('SELECT * FROM ' . Installer::table('packages') . ' WHERE id = %d', $ref_id));
            if ($p === null || (string) $p['status'] !== 'pending_receipt' || str_starts_with((string) $p['authority'], 'BW:')) {
                return null;
            }
            // ۱.۲۴.۲: رسید کارت‌به‌کارت بسته رسیده → با کیف پول دوباره پرداخت نمی‌شود.
            if ((string) ($p['receipt_path'] ?? '') !== '') {
                return null;
            }

            return [
                'user_id'      => (int) $p['user_id'],
                'amount_toman' => (int) $p['amount'],
                'label'        => 'بسته ' . (int) $p['sessions_total'] . ' جلسه‌ای',
                'description'  => 'بسته ' . (int) $p['sessions_total'] . ' جلسه‌ای ' . $p['service_name'] . ' (شماره ' . (int) $p['id'] . ')',
            ];
        }

        return null;
    }

    public function find_open_payment(string $kind, int $ref_id): ?array
    {
        global $wpdb;

        return $this->row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE kind = %s AND ref_id = %d AND status IN ('pending','invoiced') ORDER BY id DESC LIMIT 1",
            $kind,
            $ref_id
        ));
    }

    public function find_payment(int $id): ?array
    {
        global $wpdb;

        return $this->row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id));
    }

    public function find_payment_by_token(string $token): ?array
    {
        global $wpdb;

        return $this->row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE pay_token = %s', $token));
    }

    public function find_by_charge(string $charge_id): ?array
    {
        global $wpdb;

        return $this->row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE charge_id = %s', $charge_id));
    }

    public function create_payment(array $row): int
    {
        global $wpdb;
        // صورتحساب‌های باز قبلی همین هدف (مثلاً مبلغ یا حالت آزمایشی عوض شده) باطل می‌شوند.
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . " SET status = 'void', updated_at = %s WHERE kind = %s AND ref_id = %d AND status IN ('pending','invoiced')",
            self::now(),
            (string) $row['kind'],
            (int) $row['ref_id']
        ));
        $ok = $wpdb->insert(self::table(), [
            'kind'        => (string) $row['kind'],
            'ref_id'      => (int) $row['ref_id'],
            'user_id'     => (int) $row['user_id'],
            'pay_token'   => (string) $row['pay_token'],
            'amount_rial' => (int) $row['amount_rial'],
            'status'      => 'pending',
            'test_mode'   => (int) $row['test_mode'],
            'created_at'  => self::now(),
            'updated_at'  => self::now(),
        ], ['%s', '%d', '%d', '%s', '%d', '%s', '%d', '%s', '%s']);

        return $ok ? (int) $wpdb->insert_id : 0;
    }

    public function mark_invoiced(int $id, string $chat_id): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . " SET status = 'invoiced', chat_id = %s, updated_at = %s WHERE id = %d AND status IN ('pending','invoiced')",
            $chat_id,
            self::now(),
            $id
        ));
    }

    public function mark_paid(int $id, string $charge_id, string $provider_charge_id, string $payer_id, int $amount_rial): bool
    {
        global $wpdb;
        $n = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . " SET status = 'paid', charge_id = %s, provider_charge_id = %s, payer_id = %s, paid_amount = %d, paid_at = %s, updated_at = %s
             WHERE id = %d AND status IN ('pending','invoiced') AND charge_id IS NULL",
            $charge_id,
            $provider_charge_id,
            $payer_id,
            $amount_rial,
            self::now(),
            self::now(),
            $id
        ));

        return (int) $n === 1;
    }

    public function set_status(int $id, string $status, string $note = ''): void
    {
        global $wpdb;
        $wpdb->update(self::table(), ['status' => $status, 'note' => mb_substr($note, 0, 250), 'updated_at' => self::now()], ['id' => $id], ['%s', '%s', '%s'], ['%d']);
    }

    public function record_orphan(?array $payment, string $charge_id, string $provider_charge_id, string $payer_id, int $amount_rial, string $note): void
    {
        global $wpdb;
        // INSERT IGNORE: UNIQUE(charge_id) نگهبان تکرار است.
        $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . self::table() . ' (kind, ref_id, user_id, pay_token, amount_rial, status, test_mode, payer_id, charge_id, provider_charge_id, paid_amount, note, created_at, updated_at, paid_at)
             VALUES (%s, %d, %d, NULL, %d, %s, %d, %s, %s, %s, %d, %s, %s, %s, %s)',
            (string) ($payment['kind'] ?? ''),
            (int) ($payment['ref_id'] ?? 0),
            (int) ($payment['user_id'] ?? 0),
            (int) ($payment['amount_rial'] ?? 0),
            'needs_refund',
            (int) ($payment['test_mode'] ?? 0),
            $payer_id,
            $charge_id,
            $provider_charge_id,
            $amount_rial,
            mb_substr($note, 0, 250),
            self::now(),
            self::now(),
            self::now()
        ));
    }

    public function apply_paid(string $kind, int $ref_id, string $ref, string $charge_id): bool
    {
        global $wpdb;
        if ($kind === Pam_Wallet::KIND_BOOKING) {
            $t = Installer::table('bookings');
            // پرداخت ≠ تأیید: همیشه «منتظر تأیید پذیرش»، مستقل از zdp_reception_gate.
            $n = (int) $wpdb->query($wpdb->prepare(
                "UPDATE $t SET status = %s, ref_id = %s, hold_expires_at = NULL WHERE id = %d AND status IN ('در انتظار تایید واریز', 'در انتظار پرداخت')",
                Booking_State::LEGACY_AWAITING_RECEPTION,
                mb_substr($ref, 0, 100),
                $ref_id
            ));
            if ($n !== 1) {
                return false;
            }
            Booking_State::apply($ref_id, ['payment_state' => Booking_State::PAY_PAID], 'پرداخت با کیف پول بله', ['source' => 'bale_wallet', 'force' => true]);
            Booking_State::sync_from_legacy($ref_id, 'پرداخت با کیف پول بله؛ منتظر تأیید پذیرش', 'bale_wallet');
            $b = $wpdb->get_row($wpdb->prepare("SELECT user_id FROM $t WHERE id = %d", $ref_id));
            if ($b) {
                $wpdb->insert(Installer::table('messages'), [
                    'user_id'      => (int) $b->user_id,
                    'message_text' => '[پذیرش] پرداخت نوبت شماره ' . $ref_id . ' با کیف پول بله دریافت شد (کد پیگیری ' . $ref . '). نوبت پس از تأیید نهایی پذیرش قطعی می‌شود.',
                    'admin_reply'  => null,
                    'status'       => 'پاسخ داده شده',
                    'created_at'   => self::now(),
                ]);
            }

            return true;
        }
        if ($kind === Pam_Wallet::KIND_PACKAGE) {
            $t = Installer::table('packages');
            // فعال‌سازی همچنان فقط با «تایید» پذیرش در تب بسته‌ها (Packages::activate).
            $n = (int) $wpdb->query($wpdb->prepare(
                "UPDATE $t SET payment_method = 'bale_wallet', authority = %s, updated_at = %s
                 WHERE id = %d AND status = 'pending_receipt' AND authority NOT LIKE 'BW:%%'",
                mb_substr('BW:' . $charge_id, 0, 100),
                self::now(),
                $ref_id
            ));

            return $n === 1;
        }

        return false;
    }
}
