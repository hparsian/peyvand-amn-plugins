<?php
/**
 * تاریخ میلادیِ «ماشینی» که هیچ فیلتری رویش اثر ندارد.
 *
 * چرا؟ افزونه‌ی جانبی Persian Calendar خروجی wp_date() و date_i18n() را
 * (از طریق فیلترهای wp_date / date_i18n) به تاریخ شمسی تبدیل می‌کند. هر جا
 * تاریخ برای ماشین ساخته می‌شود — ذخیره در DB، مقایسه با ستون DATETIME که
 * با current_time('mysql') نوشته شده، ارسال به API گوگل، کلید سهمیه، کران
 * پاک‌سازی صف — خروجی شمسی ('1405-09-03') همه‌چیز را می‌شکند.
 *
 * این توابع مستقیم با DateTimeImmutable + wp_timezone() کار می‌کنند و هیچ
 * hook وردپرسی را صدا نمی‌زنند، پس همیشه میلادی و با ارقام لاتین‌اند.
 * برای نمایش به انسان همچنان wp_date() / pas_jalali_* را به کار ببرید.
 *
 * @package pivand-amn-core
 * @since   1.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'pa_core_gdate' ) ) {
    /**
     * تاریخ میلادی به وقت محلی سایت (timezone تنظیمات وردپرس).
     *
     * معادل wp_date( $format, $timestamp ) ولی بدون فیلتر و بدون ترجمه‌ی نام
     * ماه/روز. مثال: pa_core_gdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ).
     *
     * @param string   $format    قالب PHP date().
     * @param int|null $timestamp Unix timestamp (UTC)؛ null یعنی اکنون.
     * @return string
     */
    function pa_core_gdate( string $format, ?int $timestamp = null ): string {
        $tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
        $ts = null === $timestamp ? time() : $timestamp;
        return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( $format );
    }
}

if ( ! function_exists( 'pa_core_gdate_utc' ) ) {
    /**
     * تاریخ میلادی به UTC (معادل gmdate، فقط برای خوانایی و تقارن).
     *
     * @param string   $format    قالب PHP date().
     * @param int|null $timestamp Unix timestamp؛ null یعنی اکنون.
     * @return string
     */
    function pa_core_gdate_utc( string $format, ?int $timestamp = null ): string {
        $ts = null === $timestamp ? time() : $timestamp;
        return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( $format );
    }
}
