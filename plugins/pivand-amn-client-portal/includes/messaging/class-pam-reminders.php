<?php

declare(strict_types=1);

use ZoojDarman\ClientPortal\Booking;
use ZoojDarman\ClientPortal\Plugin as ZdpPlugin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ۱.۲۲.۰ — یادآوری جلسه در بله (از ۱.۲۴.۰ تلگرام هم)، ۲۴ ساعت و ۲ ساعت پیش از هر جلسه‌ی تأییدشده، فقط برای
 * گفتگوهای بله‌ی متصل مراجع. کنار یادآوری پیامکی/ایمیلی موجود (Cron) و بدون تغییر آن.
 * هر یادآوری فقط یک‌بار: ستون‌های افزایشی bale_reminder_24h_at / bale_reminder_2h_at با
 * UPDATE شرطی (Booking::claim_once). جابه‌جایی نوبت هر دو را پاک می‌کند.
 */
final class Pam_Reminders
{
    public const HOOK     = 'pam_bale_session_reminders';
    public const SCHEDULE = 'zdp_every_five_minutes';

    public static function boot(): void
    {
        add_action(self::HOOK, [self::class, 'run']);
        if (function_exists('wp_next_scheduled') && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 120, self::SCHEDULE, self::HOOK);
        }
    }

    public static function clear(): void
    {
        if (function_exists('wp_next_scheduled')) {
            $ts = wp_next_scheduled(self::HOOK);
            if ($ts) {
                wp_unschedule_event($ts, self::HOOK);
            }
        }
    }

    /**
     * کمتر یا مساوی ۲ ساعت مانده → یادآوری ۲ ساعته؛ بین ۲ و ۲۴ ساعت → یادآوری ۲۴ ساعته.
     *
     * @return array{24h: int[], 2h: int[]} شناسه‌ی نوبت‌هایی که یادآوری گرفتند
     */
    public static function run(?int $now = null): array
    {
        $sent = ['24h' => [], '2h' => []];
        // ۱.۲۴.۰: هر کانال روشن (بله و/یا تلگرام)؛ یادآوری به گفتگوهای متصل هر دو می‌رود.
        $channels = Pam_Bot::enabled_channels();
        if (!$channels) {
            return $sent;
        }
        $now     = $now ?? time();
        $booking = ZdpPlugin::instance()->booking();
        foreach ($booking->get_bookings_for_bale_reminders($now) as $b) {
            $left  = Booking::session_ts($b) - $now;
            $which = $left <= 2 * HOUR_IN_SECONDS ? '2h' : '24h';
            $col   = $which === '2h' ? 'bale_reminder_2h_at' : 'bale_reminder_24h_at';
            if (!empty($b->$col)) {
                continue;
            }
            // گفتگوی متصل ندارد: علامت نمی‌خورد تا اگر بعداً متصل شد هنوز یادآوری بگیرد.
            $has_chat = false;
            foreach ($channels as $channel) {
                if (Pam_Store::chats_for_user($channel, (int) $b->user_id)) {
                    $has_chat = true;
                    break;
                }
            }
            if (!$has_chat) {
                continue;
            }
            if (!$booking->claim_once((int) $b->id, $col)) {
                continue;
            }
            Pam_Bot::notify_user((int) $b->user_id, Pam_Bot::reminder_text($b, $which));
            $sent[$which][] = (int) $b->id;
        }

        return $sent;
    }
}
