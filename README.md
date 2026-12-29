# Peyvand Amn (پیوند امن) — WordPress Plugin Ecosystem

مجموعهٔ افزونه‌های وردپرس برای کلینیک روان‌شناسی و سلامت روان: پروندهٔ رمزنگاری‌شدهٔ مراجعین، پنل مراجع، آزمون‌های روان‌سنجی، پیامک/ایمیل، و داشبورد درمانگر.

## افزونه‌ها

| افزونه | نسخه | نقش |
|---|---|---|
| [`pivand-amn-core`](plugins/pivand-amn-core) | 1.11.1 | هستهٔ مشترک، رمزنگاری، جدول‌ها، سلامت سیستم |
| [`pivand-amn-case-file`](plugins/pivand-amn-case-file) | 1.17.2 | پروندهٔ مراجعین و فایل‌های رمزنگاری‌شده |
| [`pivand-amn-client-portal`](plugins/pivand-amn-client-portal) | 1.25.0 | پنل مراجعان |
| [`pivand-amn-quiz-enterprise`](plugins/pivand-amn-quiz-enterprise) | 3.9.2 | آزمون‌های روان‌سنجی و گزارش‌ها |
| [`peyvand-amn-unified-dashboard`](plugins/peyvand-amn-unified-dashboard) | 2.13.0 | داشبورد یکپارچهٔ درمانگر |
| [`pivand-amn-sms-bridge`](plugins/pivand-amn-sms-bridge) | 1.2.1 | پل پیامک (ملی پیامک) |
| [`pivand-amn-smtp-mailer`](plugins/pivand-amn-smtp-mailer) | 1.5.9 | ارسال ایمیل SMTP |
| [`pivand-amn-2fa`](plugins/pivand-amn-2fa) | 1.4.1 | احراز دومرحله‌ای ادمین |
| [`payvand-contact`](plugins/payvand-contact) | 1.4.7 | فرم ارتباط سریع |
| [`payvand-amn-ui-kit`](plugins/payvand-amn-ui-kit) | 2.0.2 | کیت رابط کاربری مشترک |

> افزونه‌های `gemini-site-operator`، `pivand-amn-content-writer` و `piwand-daily-feed` در ۲۰۲۶-۱۲-۲۹ از سایت و از این مخزن حذف شدند.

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
- داشبورد یکپارچه نسخهٔ تازهٔ افزونه‌های فهرست سفید را از `dist/` همین مخزن پیشنهاد می‌کند (`Version` هدر و `dist/<slug>-<version>.zip` باید هم‌نام باشند). از نسخهٔ ۲.۱۳.۰ به‌روزرسانی خودکار پیش‌فرض خاموش است و نصب با دکمهٔ «به‌روزرسانی» انجام می‌شود، مگر مدیر آن را روشن کند.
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
