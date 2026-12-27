<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * جدول‌های اختصاصی ربات (افزایشی؛ هیچ جدول پنل مراجعان تغییر نمی‌کند):
 *  - pam_channel_links: اتصال گفتگوی پیام‌رسان به حساب مراجع، فقط بعد از OTP.
 *  - pam_bot_sessions: مرحله‌ی فعلی گفتگو.
 *  - pam_webhook_events: شناسه‌ی update برای جلوگیری از پردازش تکراری.
 */
final class Pam_Store
{
    public static function table(string $name): string
    {
        global $wpdb;

        return $wpdb->prefix . 'pam_' . $name;
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();

        $links = self::table('channel_links');
        dbDelta("CREATE TABLE $links (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            channel varchar(20) NOT NULL DEFAULT '',
            external_id varchar(64) NOT NULL DEFAULT '',
            chat_id varchar(64) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            mobile varchar(20) NOT NULL DEFAULT '',
            verified_at datetime NULL DEFAULT NULL,
            revoked_at datetime NULL DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY channel_external (channel,external_id),
            KEY user_id (user_id)
        ) $charset;");

        $sessions = self::table('bot_sessions');
        dbDelta("CREATE TABLE $sessions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            channel varchar(20) NOT NULL DEFAULT '',
            chat_id varchar(64) NOT NULL DEFAULT '',
            step varchar(40) NOT NULL DEFAULT '',
            data longtext NULL,
            updated_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY channel_chat (channel,chat_id)
        ) $charset;");

        $events = self::table('webhook_events');
        dbDelta("CREATE TABLE $events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            channel varchar(20) NOT NULL DEFAULT '',
            update_id varchar(40) NOT NULL DEFAULT '',
            received_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY channel_update (channel,update_id)
        ) $charset;");

        if (class_exists('Pam_Wallet_Store')) {
            Pam_Wallet_Store::install(); // ۱.۱۸.۰
        }

        update_option('pam_msg_db_version', PAM_MSG_DB_VERSION, false);
    }

    /** true اگر این update تازه است (و ثبت شد)، false اگر قبلاً پردازش شده. */
    public static function claim_update(string $channel, string $update_id): bool
    {
        global $wpdb;
        $ok = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . self::table('webhook_events') . ' (channel, update_id, received_at) VALUES (%s, %s, %s)',
            $channel,
            $update_id,
            gmdate('Y-m-d H:i:s')
        ));

        return (int) $ok === 1;
    }

    public static function prune_events(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . self::table('webhook_events') . ' WHERE received_at < %s',
            gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS)
        ));
    }

    public static function get_session(string $channel, string $chat_id): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT step, data, updated_at FROM ' . self::table('bot_sessions') . ' WHERE channel = %s AND chat_id = %s',
            $channel,
            $chat_id
        ));
        if (!$row) {
            return ['step' => '', 'data' => []];
        }
        // جلسه‌ی رهاشده بعد از ۲ ساعت از نو شروع می‌شود.
        if (strtotime((string) $row->updated_at . ' UTC') < time() - 2 * HOUR_IN_SECONDS) {
            return ['step' => '', 'data' => []];
        }
        $data = json_decode((string) $row->data, true);

        return ['step' => (string) $row->step, 'data' => is_array($data) ? $data : []];
    }

    public static function save_session(string $channel, string $chat_id, string $step, array $data): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . self::table('bot_sessions') . ' (channel, chat_id, step, data, updated_at) VALUES (%s, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE step = VALUES(step), data = VALUES(data), updated_at = VALUES(updated_at)',
            $channel,
            $chat_id,
            $step,
            wp_json_encode($data),
            gmdate('Y-m-d H:i:s')
        ));
    }

    public static function linked_user(string $channel, string $external_id): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT user_id FROM ' . self::table('channel_links') . ' WHERE channel = %s AND external_id = %s AND revoked_at IS NULL AND verified_at IS NOT NULL',
            $channel,
            $external_id
        ));
    }

    public static function link(string $channel, string $external_id, string $chat_id, int $user_id, string $mobile): void
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . self::table('channel_links') . ' (channel, external_id, chat_id, user_id, mobile, verified_at, revoked_at, created_at)
             VALUES (%s, %s, %s, %d, %s, %s, NULL, %s)
             ON DUPLICATE KEY UPDATE chat_id = VALUES(chat_id), user_id = VALUES(user_id), mobile = VALUES(mobile), verified_at = VALUES(verified_at), revoked_at = NULL',
            $channel,
            $external_id,
            $chat_id,
            $user_id,
            $mobile,
            $now,
            $now
        ));
    }

    public static function unlink(string $channel, string $external_id): void
    {
        global $wpdb;
        $wpdb->update(
            self::table('channel_links'),
            ['revoked_at' => gmdate('Y-m-d H:i:s')],
            ['channel' => $channel, 'external_id' => $external_id],
            ['%s'],
            ['%s', '%s']
        );
    }

    /** @return array<int, string> chat_idهای فعال یک مراجع در یک کانال */
    public static function chats_for_user(string $channel, int $user_id): array
    {
        global $wpdb;

        return array_map('strval', $wpdb->get_col($wpdb->prepare(
            'SELECT chat_id FROM ' . self::table('channel_links') . ' WHERE channel = %s AND user_id = %d AND revoked_at IS NULL AND verified_at IS NOT NULL',
            $channel,
            $user_id
        )));
    }
}
