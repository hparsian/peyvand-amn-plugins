# Peyvand Amn (پیوند امن) — WordPress Plugin Ecosystem

مجموعهٔ افزونه‌های وردپرس برای کلینیک روان‌شناسی و سلامت روان: پروندهٔ رمزنگاری‌شدهٔ مراجعین، پنل مراجع، آزمون‌های روان‌سنجی، پیامک/ایمیل، داشبورد درمانگر و اپراتور خودکار سئو و کیفیت سایت.

## افزونه‌ها

| افزونه | نسخه | نقش |
|---|---|---|
| [`gemini-site-operator`](plugins/gemini-site-operator) | 2.2.1 | ممیزی کل سایت، اصلاح خودکار، کمپین ۳۰ روزهٔ بدون اپراتور، اولویت بر پایهٔ ترافیک Search Console، پایش سلامت زمان‌بندی و حالت سایه |
| [`pivand-amn-core`](plugins/pivand-amn-core) | 1.10.0 | هستهٔ مشترک، رمزنگاری، جدول‌ها، سلامت سیستم |
| [`pivand-amn-case-file`](plugins/pivand-amn-case-file) | 1.17.1 | پروندهٔ مراجعین و فایل‌های رمزنگاری‌شده |
| [`pivand-amn-client-portal`](plugins/pivand-amn-client-portal) | 1.14.0 | پنل مراجعان |
| [`pivand-amn-quiz-enterprise`](plugins/pivand-amn-quiz-enterprise) | 3.9.1 | آزمون‌های روان‌سنجی و گزارش‌ها |
| [`peyvand-amn-unified-dashboard`](plugins/peyvand-amn-unified-dashboard) | 2.12.3 | داشبورد یکپارچهٔ درمانگر |
| [`pivand-amn-content-writer`](plugins/pivand-amn-content-writer) | 2.9.23 | تولید محتوا با هوش مصنوعی |
| [`pivand-amn-sms-bridge`](plugins/pivand-amn-sms-bridge) | 1.2.0 | پل پیامک (ملی پیامک) |
| [`pivand-amn-smtp-mailer`](plugins/pivand-amn-smtp-mailer) | 1.5.8 | ارسال ایمیل SMTP |
| [`pivand-amn-2fa`](plugins/pivand-amn-2fa) | 1.4.0 | احراز دومرحله‌ای ادمین |
| [`payvand-contact`](plugins/payvand-contact) | 1.4.6 | فرم ارتباط سریع |
| [`payvand-amn-ui-kit`](plugins/payvand-amn-ui-kit) | 2.0.1 | کیت رابط کاربری مشترک |
| [`piwand-daily-feed`](plugins/piwand-daily-feed) | 1.1.7 | فید محتوای روزانه |

## Gemini Site Operator 2.0 — کمپین خودکار ۳۰ روزه

اوج این نسخه یک حلقهٔ کامل و بدون اپراتور است:

1. هر روز یک **اسکن کامل** از سایت.
2. اصلاح به ترتیب اولویت (`critical → high → medium → low`) با سقف روزانه.
3. **راستی‌آزمایی چندمرحله‌ای** هر اصلاح با ممیزی مجدد (۲ مرحله؛ موارد حساس ۳ مرحله) و فاصلهٔ زمانی فزاینده.
4. اصلاح دوبارهٔ موارد بازگشته با پیشنهاد تازه تا سقف تعیین‌شده، سپس نشانه‌گذاری برای بازبینی.
5. معرفی خودکار آدرس هر بخش تأییدشده به **Google Indexing API** (`URL_UPDATED`).
6. گزارش کامل روزانه و پایان خودکار وقتی هیچ ایراد خودکارِ باقی‌مانده‌ای نیست.

تنظیمات از «Gemini Operator ← تنظیمات» و شروع/کنترل از «Gemini Operator ← کمپین ۳۰ روزه» انجام می‌شود. راه‌اندازی Google Indexing با Service Account (بدون وابستگی Composer) و صف محلی `wp_gso_index` انجام می‌شود.

جزئیات فنی: [README افزونه](plugins/gemini-site-operator/README.md) و [تغییرات](plugins/gemini-site-operator/CHANGELOG.md).

## ساختار مخزن

```
plugins/<slug>/           سورس هر افزونهٔ وردپرس (نصب مستقیم با zip)
dist/<slug>-<version>.zip بستهٔ آمادهٔ نصب/به‌روزرسانی — باید با سورس هم‌خوان باشد
src/ views/ public/       پیشخوان نمایشی Node/Express (اختیاری، برای پیش‌نمایش UI)
scripts/                  آزمون E2E API پیشخوان نمایشی
.github/workflows/        ساخت بسته‌ها و کنترل هم‌خوانی dist با سورس
```

## نصب و به‌روزرسانی

- نصب: بستهٔ `dist/<slug>-<version>.zip` را از «افزونه‌ها ← افزودن ← بارگذاری» نصب کنید.
- به‌روزرسانی Gemini Site Operator مستقیماً از مخزن GitHub انجام می‌شود؛ `Version` هدر و `dist/gemini-site-operator-<version>.zip` باید هم‌نام باشند.
- CI در هر تغییر `plugins/**` بستهٔ تازه می‌سازد و اگر بستهٔ `dist` با سورس هم‌خوان نباشد، جاب را قرمز می‌کند. پس از هر تغییر: `Version` را بالا ببرید و zip را بازسازی/کامیت کنید.

## توسعهٔ پیشخوان نمایشی

```bash
bun install        # یا npm ci
bun run dev        # http://localhost:3000
bun run lint       # tsc --noEmit
bun run test:api   # آزمون E2E API
```

## امنیت

- کلید Gemini و اعتبارنامهٔ Service Account گوگل فقط سمت سرور و رمزنگاری‌شده (AES-256 با salt وردپرس) ذخیره می‌شوند.
- همهٔ فرم‌ها/درخواست‌های AJAX افزونه‌های مدیریتی nonce و بررسی `manage_options` دارند.
- همهٔ اصلاح‌ها پیش از نوشتن Snapshot می‌گیرند و با یک کلیک قابل بازگشت‌اند.
