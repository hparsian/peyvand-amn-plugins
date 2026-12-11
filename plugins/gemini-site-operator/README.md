# Gemini Site Operator

اپراتور هوشمند و ناظر دائمی کل سایت وردپرس — متصل مستقیم از سمت سرور به Gemini API با کلید شخصی کاربر.

## ساختار فایل‌ها

```
gemini-site-operator/
├── gemini-site-operator.php          بوت‌استرپ، ثابت‌ها، بارگذاری، هوک فعال‌سازی
├── uninstall.php                     حذف محافظت‌شده (اختیاری با تنظیم)
├── readme.txt                        توضیحات استاندارد وردپرس
├── README.md                         همین سند
├── CHANGELOG.md
├── includes/
│   ├── class-gso-settings.php        تنظیمات، رمزنگاری/رمزگشایی کلید API، مدل‌ها
│   ├── class-gso-install.php         اسکیمای ۴ جدول، dbDelta، فعال/غیرفعال، کران‌ها
│   ├── class-gso-logger.php          لاگ عملیات در جدول اختصاصی + حذف داده حساس
│   ├── class-gso-limiter.php         محدودیت نرخ، سهمیه روزانه، Backoff نمایی + Jitter
│   ├── class-gso-contract.php        قرارداد JSON خروجی Gemini: پاکت، اسکیما، استانداردسازی
│   ├── class-gso-gemini.php          کلاینت Gemini: wp_remote_post، JSON schema، سوئیچ مدل
│   ├── class-gso-seo.php             پل Yoast/Rank Math/AIOSEO + متای جایگزین + JSON-LD
│   ├── class-gso-head.php            حذف تگ تکراری meta description و افزودن متای آرشیو
│   ├── class-gso-issues.php          CRUD نواقص، آمار، امتیاز سلامت، برچسب‌ها
│   ├── class-gso-snapshot.php        جمع‌آوری وضعیت، ثبت، بازگردانی
│   ├── class-gso-auditor.php         موتور ممیزی دسته‌ای (posts→attachments→terms→menus→site)
│   ├── class-gso-generator.php       تولید محتوا، متا، Alt، لینک داخلی، CSS
│   ├── class-gso-fixer.php           هندلرهای اصلاح + پیش‌نمایش/Diff
│   ├── class-gso-queue.php           صف پس‌زمینه: بچ، بودجه زمانی، Pause/Resume/Cancel/Retry
│   ├── class-gso-watcher.php         هوک‌های رویدادمحور + صف کوتاه + اسکن دوره‌ای
│   ├── class-gso-campaign.php        کمپین ۳۰ روزهٔ خودکار + راستی‌آزمایی چندمرحله‌ای
│   ├── class-gso-indexer.php         معرفی دوباره به گوگل (Indexing API + صف + سهمیه)
│   ├── class-gso-gsc.php             خواندن عملکرد واقعی و وضعیت ایندکس از Search Console
│   ├── class-gso-health.php          ضربان کران‌ها، تشخیص توقف زمان‌بندی و اعلان
│   ├── class-gso-doctor.php          بررسی آمادگی و سلامت سیستم (۱۵ بررسی)
│   ├── class-gso-updater.php         به‌روزرسانی خودکار از مخزن GitHub (نسخه + بستهٔ dist)
│   ├── class-gso-admin.php           منو، assets، register_setting، admin-post
│   ├── trait-gso-admin-pages.php     داشبورد، صف، ابزارها، تنظیمات، گزارش‌ها
│   └── trait-gso-admin-ajax.php      هندلرهای AJAX
└── assets/
    ├── css/admin.css                 رابط RTL
    └── js/admin.js                   fetch بدون jQuery، مودال Diff، پولینگ اسکن
```

## جریان کاری

```
[هوک ذخیره/انتشار]  ─┐
[اسکن دوره‌ای]       ─┼→ صف کوتاه بررسی ─→ GSO_Auditor (دسته‌ای)
[شروع اسکن دستی]    ─┘                          │
                                                ▼
                                   جدول gso_issues (fingerprint یکتا)
                                                │
                     ┌──────────────────────────┼─────────────────────────┐
                     ▼                          ▼                         ▼
             پیش‌نمایش قبل/بعد          پیشنهاد با Gemini        اعمال با Snapshot
                     │                          │                         │
                     └────────────► صف gso_queue (تکی/دسته‌ای) ◄──────────┘
                                                │
                                                ▼
                                   gso_snapshots → بازگشت یک‌کلیکی
```

### چرخه اسکن

`posts` → `html` → `attachments` → `variations` (ووکامرس) → `terms` → `menus` → `site` → `finish`

وضعیت در آپشن `gso_scan_state` ذخیره می‌شود؛ هر تیک یک دسته (پیش‌فرض ۱۰ آیتم) را پردازش می‌کند. پس از هر دسته، رویداد تک‌باره `gso_scan_followup` (۱۵ تا ۲۰ ثانیه بعد) دسته بعدی را اجرا می‌کند و `gso_scan_tick` هر ۵ دقیقه فقط نقش تور نجات دارد.

- **بودجه زمانی:** اگر پردازش یک دسته از `scan_time_budget` (پیش‌فرض ۲۰ ثانیه) بگذرد، دسته تمیز بسته می‌شود و `offset` دقیقاً به تعداد آیتم‌های بررسی‌شده جلو می‌رود؛ ادامه از همان نقطه در تیک بعد.
- **حافظه:** فهرست شناسه‌ها با `fields=ids`، `no_found_rows`، `cache_results=false` و پیمایش صفحه‌ای گرفته می‌شود؛ هر آیتم در لحظه پردازش خوانده می‌شود.
- **امنیت اجرا:** خطای یک آیتم، کل اسکن را متوقف نمی‌کند و در `errors` / `last_error` ثبت می‌شود.
- **سنجش HTML نهایی:** فاز `html` برای هر نوشته/برگهٔ منتشرشده یک بار خروجی عمومی صفحه را می‌خواند و H1، `<title>` و `meta description`/`og:description` را از همان HTML می‌سنجد. اگر HTML یک H1 یا متای درست داشته باشد، ایرادهای `missing_h1`/`multiple_h1`/`missing_meta_*` همان شیء بسته می‌شوند. پاسخ خطا یا کد ۴xx باعث هیچ داوری نمی‌شود. خاموش‌کردن: فیلتر `gso_html_probe`.
- **اجرای دستی وقتی کران بسته است:** `POST /bridge/scan/tick` با پارامتر اختیاری `seconds` (حداکثر ۲۰) چند تیک می‌زند و وضعیت، پیشرفت و آمار را برمی‌گرداند؛ `POST /bridge/scan` هم پس از شروع یک تیک اجرا می‌کند.
- **بستن ایرادهای کهنه:** اثرانگشت هر ایراد دیده‌شده در گزینهٔ `gso_scan_seen` ثبت می‌شود. در فاز `finish`، `GSO_Issues::reconcile()` ایرادهای محتوای حذف‌شده/سطل زباله و ایرادهایی را که این بار دیده نشدند می‌بندد و نتیجه در `closed_removed`/`closed_resolved` می‌آید. نوع‌هایی که در آن اسکن بررسی نشدند، ایرادهای `ai_*` و ایرادهای تکراری دست‌کاری نمی‌شوند.

### صف پس‌زمینه و کنترل نرخ

- صف کارهای سنگین در بچ‌های `queue_batch_size` (پیش‌فرض ۳) اجرا می‌شود و هر اجرا سقف `queue_time_budget` (پیش‌فرض ۲۵ ثانیه) دارد.
- زنجیره‌ی اجرا: پس از هر دسته، رویداد تک‌باره `gso_queue_followup` زمان‌بندی می‌شود؛ دیگر لازم نیست تا تیک پنج‌دقیقه‌ای صبر شود.
- قفل هم‌زمانی: ترنزینت `gso_queue_lock` با TTL ۱۲۰ ثانیه و توکن مالکیت؛ قفل فقط توسط همان اجرا آزاد می‌شود.
- قفل تیک کمپین: آپشن `gso_campaign_lock` با TTL ۱۵ دقیقه و توکن مالکیت؛ دو تیک هم‌زمان (کران + دکمهٔ دستی) هرگز با هم اجرا نمی‌شوند و قفل کهنه خودکار بازیابی می‌شود.

### حالت سایه (پیش‌نمایش بدون تغییر)
با روشن‌کردن `shadow_mode` در تنظیمات، کمپین همان اسکن روزانه و برنامه‌ریزی اولویت‌محور را انجام می‌دهد اما هیچ محتوایی را نمی‌نویسد، هیچ راستی‌آزمایی‌ای نمی‌زند و هیچ آدرسی به گوگل نمی‌فرستد؛ در گزارش روزانه می‌نویسد چند ایراد آمادهٔ اصلاح بود. اصلاح دستی از صفحهٔ صف همچنان کار می‌کند. برای اجرای واقعی، حالت سایه را خاموش کنید.

### سلامت زمان‌بندی و صفحهٔ Doctor
- `GSO_Health` پیش از اجرای هر کران یک ضربان (زمان + تعداد اجرا) در آپشن `gso_health` ثبت می‌کند و فاصله‌های غیرعادی را یک‌بار در لاگ هشدار می‌دهد.
- `GSO_Health::status()` برای هر کران «زمان‌بندی موجود / آخرین اجرا / اجرای بعدی / عقب‌افتادگی» را می‌سازد و فقط کران‌هایی را لازم می‌داند که در وضعیت فعلی معنا دارند (کمپین در حال اجرا، ارسال گوگل روشن، اسکن دوره‌ای فعال).
- صفحهٔ «سلامت سیستم» (`gso-doctor`) ۱۵ بررسی دارد: PHP، وردپرس، OpenSSL، HTTPS، WP-Cron، ضربان کران‌ها، جدول/ستون‌های دیتابیس، کلید Gemini، سطح خودکارسازی و حالت سایه، وضعیت کمپین، اعتبارنامهٔ گوگل، محدودیت رسمی Indexing API، صف معرفی، حافظهٔ PHP و امتیاز سلامت.
- دکمهٔ «ترمیم زمان‌بندی» همهٔ کران‌ها را دوباره ثبت می‌کند؛ اگر زمان‌بندی از کار بیفتد، اعلان خطا در پیشخوان و رویداد `health.cron_failed` ثبت می‌شود.
- **ترمیم خودکار:** کران‌های ازدست‌رفته (مثلاً وقتی رکورد WP-Cron پاک می‌شود) حداکثر ۱۰ دقیقه بعد خودکار ثبت می‌شوند و رویداد `health.cron_repaired` در گزارش می‌آید.
- **تشخیص دو مسیره:** وضعیت هر کران هم در WP-Cron و هم در صف Action Scheduler خوانده می‌شود؛ تیک کمپینِ در حال اجرا که در Action Scheduler زمان‌بندی شده دیگر به‌اشتباه «بدون زمان‌بندی» گزارش نمی‌شود.

### Google Search Console (ترافیک واقعی و وضعیت ایندکس)
- **اتصال خواندنی با همان Service Account:** دامنهٔ `webmasters.readonly`؛ هیچ نوشتنی روی ملک انجام نمی‌شود. در Google Cloud باید **Google Search Console API** فعال باشد، سپس در تنظیمات «اتصال خواندنی» را روشن کنید و ملک را وارد کنید (مثلاً `https://example.com/` یا `sc-domain:example.com`). ایمیل سرویس‌اکانت هم باید در Search Console → Settings → Users and permissions به‌عنوان Full یا Restricted اضافه شده باشد.
- **عملکرد هر صفحه:** `searchAnalytics/query` با بُعد `page` برای بازهٔ قابل تنظیم (پیش‌فرض ۲۸ روز، دادهٔ نهایی با تأخیر چندروزه) و کش شش‌ساعته؛ کلیک، نمایش، CTR و رتبهٔ میانگین هر آدرس نرمال‌سازی و ذخیره می‌شود (تا ۲۰۰۰ صفحهٔ اثرگذار).
- **وضعیت واقعی ایندکس:** `urlInspection/index:inspect` برای صفحات دارای ایراد باز و پرترافیک‌ترین صفحات؛ نتیجه (`PASS`/`PARTIAL`/`FAIL`) با پوشش، وضعیت خزش و زمان آخرین خزش کش ۲۴ ساعته دارد و روزانه حداکثر `gsc_inspect_limit` صفحه بازرسی می‌شود.
- **اولویت‌بندی بر پایهٔ ترافیک:** در کمپین، شدت ایراد همیشه اولویت اول است و بین ایرادهای هم‌سطح، صفحه‌ای که کلیک/نمایش بیشتری دارد جلوتر می‌رود (`clicks + impressions/20`)؛ با `gsc_priority` قابل خاموش‌کردن است.
- **نمایش نتیجه:** کارت Search Console در صفحهٔ کمپین (کلیک/نمایش/CTR، پرترافیک‌ترین صفحات، توزیع وضعیت ایندکس و جدول صفحات بازرسی‌شده با آخرین خزش) و سه بررسی در صفحهٔ سلامت سیستم (اتصال، داده، وضعیت ایندکس).
- **کران روزانهٔ `gso_gsc_tick`:** داده و بازرسی‌ها را تازه می‌کند و در پایش سلامت زمان‌بندی دیده می‌شود. خطاهای ۴۰۱/۴۰۳/۴۲۹ با پیام فارسی و ارجاع به افزودن سرویس‌اکانت در Search Console گزارش می‌شوند.

### محدودیت رسمی Google Indexing API
طبق مستندات گوگل، Indexing API فقط صفحات دارای `JobPosting` یا `BroadcastEvent` (در `VideoObject`) را می‌پذیرد و روشی عمومی برای معرفی همهٔ آدرس‌ها نیست. این افزونه صف و ارسال را با سهمیهٔ محدود و احتیاط نگه می‌دارد، اما برای صفحات معمولی باید نقشهٔ سایت، لینک داخلی و درخواست ایندکس در Search Console مسیر اصلی باشند. اسکن و اصلاح سایت به این API وابسته نیست.
- وضعیت‌های قلم: `pending` → `running` → `done` / `failed` / `skipped` و شمارنده `attempts`.
- **Pause / Resume / Cancel / Retry** در داشبورد و صفحه صف؛ Resume اقلام کنارگذاشته‌شده با Cancel را دوباره به صف برمی‌گرداند.
- **سطوح خودکارسازی:** `report_only` فقط گزارش، `safe_auto` فقط موارد `low` و `safe` را خودکار اعمال می‌کند، `review_required` هیچ اصلاحی را خودکار نمی‌نویسد و `full_auto` (مورد استفادهٔ کمپین) همه را با Snapshot اعمال می‌کند.
- **Action Scheduler:** اگر نصب باشد رویدادهای تک‌بارهٔ صف/اسکن/پایش با `as_schedule_single_action` در گروه `gemini-site-operator` زمان‌بندی می‌شوند؛ در غیر این صورت WP-Cron.
- **کنترل پیش از نوشتن:** `GSO_Fixer::validate_target()` وجود شیء، تطبیق نوع، خارج نبودن از سطل زباله و دسترسی فعلی کاربر را قبل از Snapshot بررسی می‌کند.
- با اتمام سهمیه روزانه، صف به `paused_quota` می‌رود و زمان از سرگیری (نیمه‌شب سایت) نمایش داده می‌شود.
- پیشرفت واقعی (`processed / total`)، سرعت آیتم در دقیقه، تعداد خطا، ETA و آخرین لاگ در داشبورد به‌صورت زنده به‌روزرسانی می‌شوند.

## کمپین خودکار ۳۰ روزه

> «یک بار شروع کن، یک ماه بدون اپراتور.»

صفحهٔ **Gemini Operator ← کمپین ۳۰ روزه** یک ماشین حالت کامل است: هر تیک فقط یک قدم کوچک برمی‌دارد و خودش تیک بعدی را زمان‌بندی می‌کند.

### چرخهٔ روزانه

1. **اسکن کامل روزانه** — تا وقتی اسکن تمام نشود هیچ اصلاحی شروع نمی‌شود (نتایج باید تازه باشند).
2. **اولویت‌بندی** — ایرادهای باز خودکار به ترتیب `critical → high → medium → low`، سپس `proposed` پیش از `open`، سپس قدیمی‌ترها انتخاب می‌شوند.
3. **اصلاح آرام** — در هر تیک حداکثر یک دستهٔ کوچک (`queue_batch_size`) اصلاح می‌شود و سقف روزانه (`campaign_daily_fix_limit`، پیش‌فرض ۲۵) رعایت می‌گردد.
4. **راستی‌آزمایی چندمرحله‌ای** — بعد از هر اصلاح، همان شیء دوباره ممیزی می‌شود:
   * پیش‌فرض `campaign_verify_passes = 2` (موارد محتوایی/اسکیما/Alt محصول حداقل ۳).
   * فاصلهٔ مرحلهٔ اول `campaign_verify_delay` (پیش‌فرض ۱۵ دقیقه) و مراحل بعد به‌صورت فزاینده دیرتر.
   * اگر ایراد دوباره پیدا شود، پیشنهاد قبلی دور ریخته می‌شود، مورد باز می‌شود و با پرامپت تازه اصلاح می‌گردد (`campaign_max_fix_attempts`، پیش‌فرض ۳).
   * پس از سقف تلاش، وضعیت `needs_review` می‌گیرد تا حلقهٔ بی‌پایان ساخته نشود و در گزارش نهایی دیده شود.
5. **معرفی به گوگل** — فقط پس از تأیید نهایی، آدرس همان صفحه (`URL_UPDATED`) در صف Indexing API قرار می‌گیرد و با سهمیهٔ روزانه ارسال می‌شود.
6. **پایان** — وقتی هیچ ایراد خودکار، راستی‌آزمایی باز، قلم صف یا ارسال معلقی نمانده باشد و اسکن روز انجام شده باشد، کمپین `completed` می‌شود. موارد نیازمند داده/تصمیم انسانی (قیمت، موجودی و مانند آن) هرگز حدس زده نمی‌شوند و فقط گزارش می‌شوند.

### حالت‌ها و کنترل

| وضعیت | معنا |
|---|---|
| `idle/stopped` | خاموش؛ با «شروع کمپین» فعال می‌شود |
| `running` | در حال اجرا؛ تیک بعدی خودکار زمان‌بندی می‌شود |
| `paused` | توقف موقت؛ با «ادامه» از همان روز ادامه می‌یابد |
| `completed` | هیچ ایراد خودکارِ باقی‌مانده‌ای نیست |

شروع کمپین سطح خودکارسازی را روی `full_auto` می‌گذارد و `campaign_enabled` را روشن می‌کند. تیک هر ۵ دقیقه به‌عنوان تور نجات از کران اجرا می‌شود و زنجیرهٔ اصلی با رویدادهای تک‌باره جلو می‌رود.

## معرفی دوباره به گوگل (Indexing API)

* ارسال از سمت سرور با Service Account و JWT (`RS256`) انجام می‌شود؛ هیچ وابستگی Composer لازم نیست.
* کلید JSON رمزنگاری‌شده ذخیره می‌شود (`google_service_json`) و هرگز در فرم یا لاگ نمایش داده نمی‌شود.
* هر آدرس یک ردیف در `wp_gso_index` دارد: `pending → running → sent/failed`، با حداکثر ۵ تلاش و ثبت پیام خطای گوگل.
* سهمیهٔ روزانه (`google_daily_index_limit`، پیش‌فرض ۱۵۰) از سهمیهٔ واقعی گوگل کمتر است تا خطای ۴۲۹ رخ ندهد. آدرس تکراری در بازهٔ یک‌ساعته دوباره صف نمی‌شود.
* راه‌اندازی: در Google Cloud پروژه بسازید، **Indexing API** را فعال کنید، Service Account بسازید و کلید JSON بگیرید؛ سپس ایمیل سرویس‌اکانت را در **Search Console** به‌عنوان Owner اضافه کنید و JSON را در تنظیمات ذخیره کنید.

## جدول‌های دیتابیس

| جدول | نقش | کلیدها |
|---|---|---|
| `wp_gso_issues` | ایرادها، payload اصلاح و وضعیت راستی‌آزمایی | `UNIQUE(fingerprint)`، `(object_type,object_id)`، `(status,severity)`، `(verify_state,verify_due_at)` |
| `wp_gso_queue` | اقلام اصلاح | `(status,priority)`، `issue_id` |
| `wp_gso_snapshots` | نسخه قبل از تغییر | `(object_type,object_id)`، `issue_id` |
| `wp_gso_logs` | گزارش عملیات | `level`، `created_at` |
| `wp_gso_index` | صف معرفی به گوگل | `url(191)`، `(status,created_at)` |

ستون‌های تازهٔ جدول ایرادها: `verify_state`، `verify_attempts`، `verify_required`، `verify_due_at`، `fix_attempts` و `submitted_at`.

`fingerprint = md5(object_type|object_id|issue_type)`؛ اسکن مجدد ردیف را به‌روزرسانی می‌کند و اگر موردی قبلاً «اصلاح‌شده» بوده و دوباره پیدا شود، به «باز» برمی‌گردد (تشخیص بازگشت مشکل).

## سطوح خودکارسازی

| سطح | رفتار صف خودکار |
|---|---|
| `report_only` | فقط کشف و گزارش؛ هیچ اصلاحی اجرا نمی‌شود |
| `safe_auto` | موارد `safe` (Alt، متا، خلاصه، توضیح دسته، اسکیما، شناسه تکراری) اعمال می‌شوند |
| `review_required` | پیشنهاد آماده می‌شود و تا تأیید اپراتور اعمال نمی‌شود |
| `full_auto` | همهٔ اصلاح‌های خودکار بدون تأیید اعمال می‌شوند (با Snapshot و راستی‌آزمایی کمپین)؛ هنگام شروع کمپین خودکار فعال می‌شود |

اقلامی که اپراتور دستی به صف می‌فرستد (`action=fix`) همیشه با Snapshot اعمال می‌شوند.

## هندلرهای اصلاح

`set_meta_title`، `set_meta_description`، `set_alt`، `set_inline_alt`، `expand_content`، `add_cta`، `insert_h1`، `normalize_h1`، `inject_schema`، `set_excerpt`، `set_term_description`، `dedupe_ids`، `remove_broken_link`، `clear_debug_log`، `set_short_description`، `structure_product_content`، `set_product_alt`، `assign_product_terms`، `insert_product_links`، `insert_internal_links` و `manual` (فقط گزارش).

هر هندلر پیش از اجرا `GSO_Snapshot::collect_state()` را ثبت می‌کند: محتوا/عنوان/خلاصه، متاهای سئو و Alt، متای محصول (قیمت، موجودی، تصویر شاخص و گالری)، تخصیص دسته/برچسب محصول، توضیح ترم، یا CSS سفارشی.

## ممیزی تخصصی محصول و فیلدهای سئو

### ووکامرس (در صورت فعال بودن)

| بررسی | نوع ایراد | اصلاح |
|---|---|---|
| نبود/کم‌حجمی توضیحات کامل | `woo_missing_description` | `structure_product_content` |
| نبود/کم‌حجمی توضیح کوتاه | `woo_missing_short_description`، `woo_short_description_short` | `set_short_description` |
| تصویر شاخص/گالری و `Alt` تصاویر محصول | `woo_missing_image`، `woo_missing_gallery`، `attachment_missing_alt` | `set_product_alt` / دستی |
| قیمت و وضعیت موجودی (محصول و تنوع) | `woo_missing_price`، `woo_stock_unclear`، `woo_variation_*` | دستی (افزونه حدس نمی‌زند) |
| دسته‌بندی و برچسب | `woo_missing_category`، `woo_missing_tag` | `assign_product_terms` |
| یکنواختی ساختار معرفی | `woo_inconsistent_structure` | `structure_product_content` |
| نبود لینک داخلی | `missing_internal_links` | `insert_product_links` |

تولید محتوای محصول فقط از دادهٔ موجود (نام، SKU، ویژگی‌های ثبت‌شده، دسته و متن فعلی) استفاده می‌کند و در پرامپت صریحاً جعل عدد/ابعاد/جنس/گارانتی ممنوع شده است. قیمت و موجودی هرگز خودکار پر یا حدس زده نمی‌شوند.

### فیلدهای سئو

- افزونه فعال به‌صورت خودکار شناسایی می‌شود: Yoast (`_yoast_wpseo_*`)، Rank Math (`rank_math_*`)، AIOSEO (`_aioseo_*`)، SEOPress (`_seopress_titles_*`). در نبود همه، از متای اختصاصی `_gso_meta_title` / `_gso_meta_description` استفاده و در `wp_head` چاپ می‌شود.
- «نبود متای اختصاصی» جدا از عنوان مؤثری که افزونه سئو از عنوان نوشته می‌سازد تشخیص داده می‌شود.
- تکراری بودن عنوان، توضیحات متا و محتوا با نمایهٔ هش‌محور در طول اسکن شناسایی و در پایان آن گزارش می‌شود.
- هر نوشتن متا با پیش‌نمایش قبل/بعد، طول مجاز و Snapshot قابل بازگشت انجام می‌شود.

## Gemini API

- Endpoint: `https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`
- کلید در هدر `x-goog-api-key` (نه در URL و لاگ).
- `systemInstruction` از تنظیمات، `responseMimeType: application/json` و `responseSchema` برای خروجی ساختاریافته.
- محدودیت نرخ در `GSO_Limiter`: پنجره دقیقه‌ای (`rate_limit_per_min`)، سقف روزانه (`daily_request_limit`، ۰ = بی‌نهایت) و فاصله `request_delay_ms`.
- خطاهای ۴۲۹/۵۰۰/۵۰۲/۵۰۳/۵۰۴ به‌صورت `retryable` علامت می‌خورند و **Backoff نمایی با Jitter** (۲→۴→۸… تا `backoff_max_seconds`) اعمال می‌شود؛ آیتم به `pending` برمی‌گردد (حداکثر ۵ تلاش).
- خطای ۴۲۹ مربوط به سهمیه روزانه، صف را به `paused_quota` می‌برد تا درخواست بی‌نتیجه ارسال نشود.
- **سوئیچ خودکار مدل:** اسکن و اصلاح سریع با `bulk_model`، تولید/بازنویسی با `deep_model`؛ در صورت در دسترس نبودن مدل (۴۰۴/۴۰۰) یک‌بار مدل دیگر امتحان می‌شود (قابل خاموش‌کردن با `auto_model_switch`).
- `timeout` هر درخواست بین ۲۰ تا ۱۲۰ ثانیه (پیشنهاد ۴۵–۶۰) و هرگز بیشتر از بودجه زمانی دسته نیست.

### قرارداد JSON خروجی (نسخهٔ ۱.۰)

- `GSO_Contract` تک‌منبع اسکیما، متن قرارداد و اعتبارسنجی است؛ با پرچم `contract`، متن قرارداد به پرامپت افزوده و پاسخ به پاکت استاندارد تبدیل می‌شود:
  `schema_version`، `mode` (`audit | fix_preview | bulk_fix`)، `target` (`object_type`، `object_id`، `url`)، `health_score`، `summary`، `issues`، `proposed_changes` و `warnings`.
- هر آیتم `issues` شامل `issue_id`، `category` (`seo | content | structure | media | woocommerce | technical`)، `severity` (`critical | high | medium | low`)، `priority_rank`، `title`، `description`، `field_path`، `current_value_excerpt`، `recommended_action`، `auto_fix_safe` و `requires_manual_approval` است.
- `proposed_changes` چهار بخش دارد: `seo` (عنوان/توضیح متا، کلیدواژه، canonical، robots)، `content` (عنوان، HTML، خلاصه، یادداشت هدینگ‌ها، لینک‌های داخلی)، `media` (Alt تصاویر) و `woocommerce` (توضیح کوتاه/کامل، دسته و برچسب، Alt شاخص/گالری، محصولات مکمل، بررسی قیمت و موجودی، `unverified_specs_note`).
- اگر JSON ناقص یا نامعتبر برگردد، یک بار درخواست ترمیمی با دمای پایین‌تر و توکن بیشتر فرستاده می‌شود؛ در صورت شکست دوم، خطای `gso_json_failed` با دلیل ثبت و آیتم `failed` علامت می‌خورد و بچ بعدی ادامه می‌یابد.
- `GSO_Contract::normalize()` کلیدهای ناشناخته را حذف، نوع‌ها را اصلاح، مقادیر غیرمجاز را به مقدار امن تبدیل و ایرادها را بر اساس سطح و `priority_rank` مرتب می‌کند؛ ورودی خام مدل هرگز بی‌واسطه ذخیره نمی‌شود.

## به‌روزرسانی از GitHub

- منبع: شاخهٔ `main` مخزن `hparsian/peyvand-amn-plugins` (هدر `Update URI` در فایل اصلی، بدون وابستگی به wordpress.org).
- نسخهٔ تازه از `plugins/gemini-site-operator/gemini-site-operator.php` (خط `Version:`) خوانده می‌شود و بسته از `dist/gemini-site-operator-<version>.zip` همان شاخه نصب می‌گردد.
- نتیجه یک ساعت کش می‌شود (`gso_github_release`)؛ دکمهٔ «بررسی به‌روزرسانی» یا `?force-check=1` این کش را پاک می‌کند؛ اگر نسخهٔ ریموت بزرگ‌تر باشد و بسته در دسترس باشد، در فهرست به‌روزرسانی‌ها و برای **به‌روزرسانی خودکار** قرار می‌گیرد. اگر بسته پیدا نشود، چیزی پیشنهاد نمی‌شود و دلیل در گزارش عملیات ثبت می‌شود.
- هنگام فعال‌سازی، این افزونه به گزینهٔ `auto_update_plugins` اضافه می‌شود؛ برای خاموش‌کردن خودکار: فیلتر `gso_github_auto_update` را `false` کنید.
- برای فورک: در `wp-config.php` مقدار `GSO_GITHUB_REPO` (به شکل `owner/repo`) و در صورت نیاز `GSO_GITHUB_BRANCH` را تعریف کنید.
- انتشار نسخهٔ تازه: `Version` و `GSO_VERSION` را بالا ببرید، `dist/gemini-site-operator-<version>.zip` را بازسازی و کامیت کنید و به `main` پوش کنید. تا زمانی که zip هم‌نام نسخه نباشد، آپدیت پیشنهاد نمی‌شود.

## AJAX tasks

`scan_start`, `scan_stop`, `scan_status`, `queue_run`, `queue_status`, `queue_pause`, `queue_resume`, `queue_cancel`, `queue_retry`, `queue_retry_item`, `test_api`, `fix_preview`, `fix_prepare`, `fix_apply`, `issue_ignore`, `issue_reopen`, `bulk_fix`, `bulk_enqueue`, `bulk_filter`, `rollback`, `ai_review`, `campaign_start`, `campaign_pause`, `campaign_resume`, `campaign_stop`, `campaign_run`, `campaign_status`, `index_test`, `index_run`, `index_retry` — همه از `admin-ajax.php?action=gso_ajax` با nonce `gso_ajax`.

## هوک‌های وردپرس

- Actionهای افزونه: `gso_queue_tick`، `gso_queue_followup`، `gso_scan_tick`، `gso_scan_followup`، `gso_watch_tick`، `gso_schedule_scan`، `gso_campaign_tick`، `gso_index_tick`، `gso_issue_fixed`
- فیلتر: `gso_cta_keywords` برای سنجش CTA
- Menu slugها: `gso-dashboard`، `gso-campaign`، `gso-queue`، `gso-tools`، `gso-settings`، `gso-logs`

## امنیت

- `ABSPATH` در همه فایل‌ها، `manage_options` در منوها و AJAX.
- `check_admin_referer` برای فرم‌های admin-post و `check_ajax_referer` برای AJAX.
- `sanitize_*` برای ورودی‌ها، `esc_html/esc_attr/esc_url/wp_kses_post` برای خروجی‌ها.
- `$wpdb->prepare` در همه کوئری‌های دارای متغیر.
- کلید API با AES-256-CBC و کلید مشتق‌شده از `wp_salt('auth')` رمزنگاری می‌شود؛ در لاگ‌ها با `scrub()` حذف می‌شود.

## نیازمندی‌ها

WordPress 6.6+، PHP 8.1+، اختیاری: WooCommerce، Yoast SEO / Rank Math / AIOSEO.

## پل اپراتور (REST API)

برای کار با سایت از بیرون، افزونه یک REST API محدود دارد. پیش‌فرض خاموش است و با تیک «پل اپراتور» در تنظیمات روشن می‌شود.

- **آدرس پایه:** `/wp-json/gso/v1/bridge`
- **احراز هویت:** Application Password وردپرس (پروفایل کاربر ← Application Passwords) برای کاربری با `manage_options`. هیچ کلید اختصاصی در افزونه نیست؛ با حذف همان رمز، دسترسی قطع می‌شود.
- **فقط HTTPS.**

| مسیر | متد | کار |
|---|---|---|
| `/status` | GET | نسخهٔ وردپرس/PHP/افزونه‌ها، آمار ایرادها، صف، اسکن، Search Console |
| `/posts` | GET / POST | فهرست نوشته‌ها / ساخت نوشتهٔ تازه |
| `/posts/{id}` | GET / POST | خواندن یا ویرایش عنوان، محتوا، خلاصه، وضعیت، عنوان و توضیح متا |
| `/posts/{id}/links` | POST | پیشنهاد لینک داخلی |
| `/issues` | GET | فهرست ایرادها با فیلتر وضعیت/شدت |
| `/issues/{id}` | GET | پیش‌نمایش اصلاح |
| `/issues/{id}/apply` | POST | اعمال اصلاح (با Snapshot و قابل بازگشت) |
| `/scan` | GET / POST | وضعیت اسکن / شروع اسکن تازه |
| `/gsc` | GET / POST | دادهٔ ذخیره‌شدهٔ Search Console / تازه‌سازی |
| `/log` | GET | آخرین رخدادهای لاگ |
| `/queue` | GET / POST | وضعیت صف / آزادکردن صف از حالت مکث |
| `/queue/run` | POST | اجرای یک دستهٔ صف (پارامتر `max` تا ۵۰ قلم) |
| `/gemini/test` | POST | آزمایش کلید Gemini |
| `/posts/{id}/robots` | POST | روشن/خاموش‌کردن noindex (`noindex=true|false`) |
| `/cache/purge` | POST | پاک‌سازی کش WP Rocket و سایتمپ Rank Math (`object_cache=true` اختیاری) |
| `/redirects` | GET / POST | فهرست یا ساخت تغییرمسیر ۳۰۱ (`from`، `to`، `remove`) |

این پل هیچ اجرای کد دلخواه، نصب افزونه یا تغییر کاربر و تنظیمات حساسی ندارد. هر نوشتن با شناسهٔ کاربر و نام مسیر در لاگ اپراتور ثبت می‌شود.
