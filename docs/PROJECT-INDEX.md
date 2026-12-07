# نقشه ایندکس پروژه massage (ehssanehs/massage — Persian Massage CRM)

**Stack:** PHP 8.2+ خالص (بدون فریم‌ورک)، MySQL/MariaDB، Bootstrap 5 RTL، Chart.js، بدون Composer vendor.
**Entry:** `public/index.php` (front controller + روتر با `?r=`) → `app/bootstrap.php`.
**CLI:** `bin/console` (install, migrate, seed, demo:seed, user:password, schedule:run, backup:create, backup:check).
**نصب:** `php bin/console install` + `.env` (از .env.example). اکانت پیش‌فرض: admin@example.com / password

## معماری
- **Core:** `DB` (PDO singleton، insert/update عمومی)، `Auth` (session، RBAC با role+permissions JSON، super_admin=* )، `Security` (CSRF، rate limit، cleanString).
- **Services:** `Audit` (audit_logs)، `FollowUpService` (تولید پیگیری از جلسات)، `SalaryService` (حقوق/پورسانت و جایگزینی پورسانت عادی با نرخ ثبت‌شدهٔ جلسهٔ مشتری عرب)، `ArabCommission` (اعتبارسنجی درصد و ثبت نرخ زمان جلسه)، `RetentionService` (RFM)، `BackupService` (mysqldump)، `RestoreCheckService`، `Notification`، `PaymentMethods` (لیست روش‌های پرداخت در جدول settings)، `Credit` (کیف اعتبار مشتری: لجر credit_transactions + موجودی customers.credit_balance + درصد credit_earn_percent).
- **Support:** `View` (layout RTL، dateInput/timeInput جلالی)، `Jalali` (تبدیل شمسی/میلادی، دوره ۳۳ساله خیام)، `DateRange`، `ClockTime` (نرمال‌سازی ساعت ۲۴ساعته)، `SearchQuery` (نرمال‌سازی فارسی: ی/ي، ک/ك، ارقام، اعراب؛ AND چندواژه‌ای)، `BirthMonth` (فیلتر ماه تولد شمسی ۱-۱۲ بدون سال)، `Tenant` (انتخاب بخش آقایان/خانم‌ها و تعیین دیتابیس همان بخش).
- **UI assets:** jalalidatepicker + timepicker محلی (بدون CDN برای این دو)، app.js.

## روتر (public/index.php ~865 خط)
- ماژول‌های CRUD دیتابیس‌محور از `config/modules.php`: customers, services, therapists, appointments, sessions (massage_sessions), expenses, inventory, packages, campaigns — هر کدام index/create/edit/show/delete با soft delete (deleted_at).
- صفحات اختصاصی: dashboard (آمار + هشدار انبار + نمودار درآمد ۳۰روزه api.revenue)، followups (گروه‌بندی معوق/امروز/آینده + ثبت نتیجه و ویرایش وضعیت/متن نتیجهٔ پیگیری انجام‌شده)، retention (RFM)، finance/reports (DateRange + export.csv با BOM)، salaries (تفکیک پورسانت عادی/عرب)، users (RBAC)، settings (برندینگ/لوگو/روش‌های پرداخت + درصد مشتری عرب)، backup، audit.
- منطق خاص: `check_double_booking` (تداخل نوبت درمانگر)، `after_save` (تایم‌لاین + پیگیری خودکار جلسه completed)، `list_sql` (JOIN+search مشترک برای ردیف/COUNT)، autofill قیمت از data-price خدمت.
- حساب پیش‌فرض لاگین روی فرم هاردکد شده (admin@example.com/password در value) — نکته امنیتی.
- مشتری با `customers.is_arab_customer` مشخص می‌شود؛ `settings.arab_customer_commission_percent` درصد مبلغ نهایی جلسه (۰ تا ۱۰۰، حداکثر دو رقم اعشار) است. هنگام ثبت جلسه، درصد همان زمان در `massage_sessions.arab_commission_percent` ذخیره می‌شود (`NULL` = پورسانت عادی؛ صفر = مشتری عرب با نرخ صفر). محاسبهٔ حقوق، فقط برای جلسات معمولی مدل پورسانت درمانگر را اعمال می‌کند و برای جلسات عرب درصد ثبت‌شده را جایگزین می‌سازد؛ حقوق پایه طبق مدل قبلی محفوظ است. تغییر بعدی تنظیمات/برچسب مشتری، جلسات قدیمی را تغییر نمی‌دهد؛ تغییر مشتریِ خود جلسه، نرخ جدید را اعمال می‌کند. قبل از استفاده روی نصب قدیمی `php bin/console migrate` الزامی است.

## دیتابیس (database/schema.sql — 15 جدول)
branches, roles, users, settings, customers, services, therapists, appointments, massage_sessions, followups, customer_timeline, expenses, salary_runs, customer_packages, inventory_items, inventory_movements, campaigns, audit_logs.
- همه‌جا soft delete با deleted_at؛ FKهای InnoDB؛ تاریخ‌ها میلادی در DB، شمسی فقط در UI.
- Seed (`database/seeders/001_seed_defaults.sql`) فقط حداقلِ لازم برای کار کردن سامانه است: ۵ نقش (super_admin/manager/receptionist/therapist/accountant)، یک مدیر (`admin@example.com` / `password`، بدون شعبه) و ۱۰ تنظیم پیش‌فرض. **هیچ دادهٔ نمونه‌ای (خدمت، درمانگر، مشتری، نوبت، جلسه، پیگیری، هزینه، انبار، شعبه) ساخته نمی‌شود و دیتابیس بعد از نصب خالی است.** دادهٔ نمونه اختیاری در `database/seeders/002_demo_data.sql` است و با `php bin/console demo:seed` بارگذاری می‌شود.
- نقش‌ها حذف‌شدنی نیستند: `users.role_id` غیرNULL و کلید خارجی است و همهٔ بررسی‌های دسترسی از همان جدول خوانده می‌شوند؛ بدون آن‌ها هیچ کاربری قابل ساخت نیست.

## صفحهٔ عمومی و دو بخش مستقل (آقایان/خانم‌ها)
- `public/index.php` روت `home` را پیش از احراز هویت و بدون هیچ کوئری دیتابیس رندر می‌کند: دو کارت «خدمات ماساژ» و «بخش آموزش» + ورود پرسنل. استایل: `public/assets/css/public.css`.
- `app/Support/Tenant.php` تنها مرجع انتخاب بخش است؛ کلید بخش (`men`/`women`) در نشست سرور ذخیره می‌شود و هیچ‌گاه نام دیتابیس از درخواست خوانده نمی‌شود. با عوض‌شدن بخش، `uid`، `_csrf` و rate-limit نشست پاک می‌شوند.
- `DB_DATABASE_MEN` / `DB_DATABASE_WOMEN` هر بخش را به دیتابیس خودش وصل می‌کند (dbname از همان‌جا، نه از درخواست). اگر هیچ‌کدام تعیین نشده باشد، نصب تک‌بخشی با `DB_DATABASE` ادامه می‌یابد (`Tenant::isMulti()` تعیین‌کننده است).
- مسیرهای `/men` و `/women` نقطهٔ ورود هر بخش‌اند: `public/.htaccess` (Apache) و `public/router.php` (سرور توکار PHP). `public/men/index.php` و `public/women/index.php` هم فایل واقعی‌اند تا روی سرورهای بدون rewrite (nginx بدون try_files، Apache با AllowOverride None) هم کار کنند. `url()`/`redirect()`/`asset()` از `App\Support\Url` می‌آیند و نسبت به محل نصب ساخته می‌شوند، پس نصب در زیرپوشه (`/massage/public/`) هم بدون تنظیم اضافه کار می‌کند؛ قبلاً لینک‌ها مطلق از ریشهٔ دامنه بودند و در زیرپوشه همه ۴۰۴ می‌شدند.
- `bin/console` دستورهای دیتابیسی را برای همهٔ بخش‌های تنظیم‌شده اجرا می‌کند (`--tenant=men|women|all`). نام فایل پشتیبان بخش را در خود دارد (`backup-men-….sql`) تا دو بخش روی هم بازنویسی نشوند.
- تست‌ها: `node --test tests/public-tenants-routes.test.js`، `node tests/public-pages-render.cjs` و `python3 tests/tenants-http.py` (دو دیتابیس موقت، ورود واقعی HTTP، رد شدن ورود بین‌بخشی و باطل‌شدن نشست هنگام تعویض بخش).
- متن و محتوای صفحهٔ عمومی در `config/public-site.php` است (بدون کد؛ همان‌جا ویرایش شود).

## ماتریس پیگیری
- روت `followups.matrix` (منوی «ماتریس پیگیری»، مجوز `followups.view`): سطرها **همهٔ مشتریان** (حتی بدون پیگیری) و ستون‌ها **ترتیب پیگیری‌ها** (پیگیری ۱، ۲، ۳ ...) هستند؛ هر خانه وضعیت، تاریخ سررسید شمسی و متن کامل نتیجهٔ همان پیگیری را نشان می‌دهد.
- تعداد ستون‌ها یک بیشینهٔ **سراسری** است (نه صفحه‌ای) تا سرستون‌ها با ورق‌زدن تغییر نکنند. همهٔ پیگیری‌های مشتریان همان صفحه در **یک کوئری** خوانده می‌شوند (بدون N+1) و گروه‌بندی در PHP انجام می‌شود.
- صفحه فقط نمایشی نیست: هر خانه می‌تواند نتیجهٔ پیگیری خودش را **ثبت** کند (برای پیگیری در انتظار) یا **ویرایش** کند (وضعیت + نتیجه، برای پیگیری ثبت‌شده). فرم داخل همان خانه با collapse باز می‌شود و فقط برای دارندهٔ `followups.manage` رندر می‌شود.
- منطق ثبت/ویرایش در توابع مشترک `followup_record_result()` و `followup_edit_result()` است و هم صفحهٔ پیگیری‌ها و هم ماتریس از همان‌ها استفاده می‌کنند؛ پس قواعد (فقط ردیف باز قابل ثبت است، فقط ردیف ثبت‌شده قابل ویرایش، رویداد `followup_done` تکراری ساخته نمی‌شود، پیگیری بعدی با `refollow_days` زمان‌بندی می‌شود، ویرایش در `audit_logs` ثبت می‌شود) در دو صفحه یکی است. پس از ذخیره، کاربر با همان `q` و `page` به ماتریس برمی‌گردد.
- جستجو (نام کامل/موبایل/کد) و صفحه‌بندی مثل فهرست مشتریان است.
- `render_followup_matrix()` در `public/index.php`؛ استایل‌های `.matrix-*` در `public/assets/css/app.css` (ستون مشتری چسبان، اسکرول افقی).
- منوی فعال با «دقیق‌ترین تطابق» انتخاب می‌شود؛ در غیر این‌صورت هم «مرکز پیگیری» و هم «ماتریس پیگیری» هم‌زمان فعال می‌شدند.
- تست‌ها: `node --test tests/followup-matrix-routes.test.js` و `python3 tests/followup-matrix-http.py` (دیتابیس موقت، دادهٔ واقعی با ۰/۱/۳ پیگیری، چرخهٔ ثبت→ویرایش→رد ثبت تکراری روی HTTP واقعی).

## پیگیری دستی (افزودن پیگیری جدید)
- تابع مشترک `followup_create_manual()` در `public/index.php` تنها راه ساخت پیگیری دستی است و هر سه نقطهٔ ورود از آن استفاده می‌کنند: فرم بالای مرکز پیگیری، دکمهٔ «پیگیری جدید» روی هر ردیف، و دکمهٔ «ایجاد پیگیری» در ماتریس.
- فیلدها: تاریخ سررسید شمسی (الزامی، با `Jalali::toGregorian` اعتبارسنجی و میلادی ذخیره می‌شود) + اولویت (بالا/عادی/پایین) + شرح. پیگیری جدید همیشه با وضعیت `pending` ساخته می‌شود، `assigned_to` کاربر جاری است، یک رویداد `پیگیری دستی ثبت شد` در تایم‌لاین مشتری ثبت می‌شود و `audit_logs` هم `followups.create` را می‌گیرد. اولویت ناشناخته به «عادی» برمی‌گردد؛ تاریخ نامعتبر هیچ ردیفی نمی‌سازد.
- تاریخ پیش‌فرض «امروز» شمسی است (`followup_default_due_date()`).
- فرم بالای مرکز پیگیری مشتری را از `options('customer')` انتخاب می‌کند، پس مشتری‌ای که هیچ پیگیری فعالی ندارد (و در گروه‌های صفحه دیده نمی‌شود) هم قابل انتخاب است. فرم هر ردیف `customer_id` را از خود ردیف به‌صورت hidden می‌فرستد.
- در ماتریس، جدول همیشه یک ستون بیشتر از بلندترین زنجیرهٔ پیگیری دارد، بنابراین **اولین خانهٔ خالی هر مشتری** همیشه وجود دارد و دکمهٔ «ایجاد پیگیری» همان‌جا رندر می‌شود (برای مشتری بدون پیگیری، در ستون «پیگیری ۱»).
- همهٔ فرم‌ها فقط برای دارندهٔ `followups.manage` رندر می‌شوند و ارسال آن‌ها هم سمت سرور همان مجوز را لازم دارد.
- تست‌ها: `node --test tests/followup-create-routes.test.js` و بخش «پیگیری دستی» در `tests/followup-matrix-http.py`.

## سایت عمومی

- `app/Support/PublicSite.php` صفحهٔ اصلی، فهرست ماساژها، صفحهٔ هر ماساژ، آموزش و صفحهٔ ۴۰۴ را می‌سازد. عنوان‌ها و متن‌ها از `SiteContent` می‌آیند و کاتالوگ از جدول `massage_types`.
- `app/Support/SiteContent.php` اتصال اختصاصی محتوای سایت را می‌سازد (`SITE_DATABASE`، وگرنه `DB_DATABASE`، و در نصب دوبخشی `DB_DATABASE_MEN`). تنها جدول‌هایی که می‌خواند `site_blocks` و `massage_types` هستند؛ صفحهٔ عمومی هیچ جدول CRM را باز نمی‌کند. `SiteContent::$fixtures` فقط برای هارنس تست است.
- مسیرها: `home`، `massage-types` (فهرست)، `massage-type&slug=...` (صفحهٔ هر ماساژ)، `education`؛ به‌علاوهٔ نام‌های قدیمی `public.massage` و `public.education` که همان صفحه‌ها را برمی‌گردانند.
- نام مسیر `services` عمداً برای ماژول CRM «خدمات» باقی مانده است؛ فهرست عمومی `massage-types` نام دارد تا صفحهٔ پرسنل پوشانده نشود.
- پنل: `site-content` (ویرایش متن‌ها با مجوز `settings.manage`، فقط کلیدهای موجود در `site_blocks` ذخیره می‌شوند) و ماژول `site_types` (کاتالوگ، با مجوز `services`).
- تصویرسازی‌ها در `public/assets/img/massage/*.svg`؛ کلید هر تصویر در ستون `illustration` است و فهرست مجاز در `config/public-site.php`.
- استایل: `public/assets/css/public.css` با پالت کاغذ/جنگل/خاک‌رس، قوس به‌عنوان نشانهٔ تکرارشونده، و سه تنظیم ENERGY 2 / RHYTHM 2 / MOTION 1.

## نوبت‌دهی آنلاین

- `app/Services/Booking.php` تنها مرجع زمان‌های خالی است. اتصال خودش را از `DB_DATABASE_<SECTION>` می‌سازد (در نصب تک‌بخشی `DB_DATABASE`).
- زمان خالی از `therapists.working_schedule` (`{"sat":"09-17"}`)، مدت خدمت و نوبت‌های موجود همان روز محاسبه می‌شود؛ پله‌ها ۳۰ دقیقه است و اسلاتی که از ساعت پایان شیفت بگذرد پیشنهاد نمی‌شود.
- ظرفیت: برای هر ساعت، اگر دست‌کم یک درمانگر آن خدمت را بلد باشد و در آن بازه آزاد باشد، زمان ارائه می‌شود. با دو درمانگر، یک ساعت می‌تواند دو رزرو بگیرد.
- ثبت نوبت اجباری سمت سرور دوباره اعتبارسنجی می‌شود (خدمت، تاریخ، ساعت، موبایل) و داخل تراکنش دوباره تداخل بررسی می‌شود؛ دو مهمان هم‌زمان نمی‌توانند یک اسلات آخر را بگیرند.
- مشتری با موبایل پیدا می‌شود و اگر نبود با کد `WEB-...` ساخته می‌شود. نوبت با `source='online'`، `status='pending'` و `booking_ref` ذخیره می‌شود.
- مسیرها: `booking` (عمومی، سه‌مرحله‌ای بدون جاوااسکریپت: خدمت ← روز ← ساعت و مشخصات)، `booking-status` (پیگیری و لغو با کد) و `online` (پنل پرسنل، تأیید/لغو با `appointments.manage`).
- `Booking::availableDays()` فقط روزهایی را فهرست می‌کند که برای همان خدمت دست‌کم یک زمان خالی دارند؛ eligibility از `therapists.service_ids` می‌آید (خالی = همهٔ خدمات).
- `Booking::normalizeRef()` کد را به حروف بزرگ و بدون فاصله تبدیل می‌کند، پس ورود `80192c` هم کار می‌کند.
- لغو توسط مهمان فقط در وضعیت `pending` ممکن است؛ `Booking::cancel()` شرط را در همان UPDATE هم می‌گذارد تا درخواست هم‌زمان نتواند نوبت تأییدشده را لغو کند.
- مهاجرت `007_online_booking.sql` ستون‌های `source` و `booking_ref` و ایندکس‌ها را اضافه می‌کند و تکرارشدنی است.

## کارت هدیه و پرداخت

- `app/Services/GiftCard.php`: ساخت سفارش (کد `GIFT-XXXX-XXXX`)، تأیید callback، فهرست پنل. مبلغ و کد سمت سرور تعیین می‌شوند و مبلغ verify از رکورد خوانده می‌شود.
- `app/Services/Payment/Zarinpal.php`: REST v4 زرین‌پال (request/verify). `$transport` تنها برای تست است تا payload بدون شبکه بررسی شود. کدهای خطا به فارسی نگاشت می‌شوند.
- درایور: `PAYMENT_DRIVER=zarinpal|fake`؛ بدون مرچنت‌آیدی هیچ درگاهی فعال نیست و فرم سایت مخفی می‌شود.
- مسیرها: `gift` (عمومی، POST → redirect به درگاه) و `payment.callback` (بدون ورود، با authority) و `gifts` (پنل، `packages.view`/`packages.manage`).
- جدول `gift_cards` در پایگاه‌دادهٔ محتوای سایت است؛ `bin/console migrate|seed` وقتی `SITE_DATABASE` تنظیم باشد آن را هم پوشش می‌دهد.

## جستجو در فهرست‌های انتخابی

- `?r=lookup&type=customer|therapist|service&q=...` یک JSON کوچک (`id`,`label`) برمی‌گرداند؛ زیر ۲ کاراکتر خالی است، نوع ناشناخته ۴۰۰، و مجوز همان ماژول (`customers.view`/`therapists.view`/`services.view`) لازم است. `%` و `_` در کوئری escape می‌شوند.
- در `public/assets/js/app.js` هر `select.select-rel` با بیش از ۸ گزینه یک کادر جستجو بالای خود می‌گیرد. فیلتر سمت مرورگر روی همان گزینه‌هاست؛ اگر نتیجه‌ای نبود، از endpoint بالا می‌پرسد و گزینه‌های تازه را به همان `select` اضافه می‌کند. خود `select` سر جایش می‌ماند، پس فرم، `required` و حالت بدون JavaScript دست‌نخورده می‌مانند.

## تصاویر کاتالوگ

- ستون `massage_types.image` مسیر تصویر را نگه می‌دارد؛ مسیرهای `uploads/site/...` آپلود مدیر هستند و `assets/img/massage/photos/...` عکس‌های همراه پروژه. اگر خالی باشد، تصویرسازی SVG همان اسلاگ استفاده می‌شود.
- `App\Support\ImageUpload` تنها جایی است که آپلود می‌پذیرد: بررسی `getimagesize` (فقط JPEG/PNG/WebP)، سقف ۴ مگابایت، نام تصادفی، ذخیره در `public/uploads/site/`. `public/uploads/.htaccess` اجرای هر فایل اسکریپتی را در آن پوشه می‌بندد.
- ماژول `site_types` با `image => true` فرمش `multipart/form-data` می‌شود و بلوک آپلود در `module_form` رندر می‌شود؛ `apply_upload()` فقط قبل از insert/update صدا زده می‌شود.
- `Url::asset()` و `Url::upload()` زمان تغییر فایل را به آدرس اضافه می‌کنند (`?v=`) تا آپدیت CSS/JS در کش مرورگر گیر نکند.

## گزارش دریافتی بر اساس روش پرداخت

- در «گزارش‌ها» (و «مالی») کنار بازهٔ تاریخ، فیلتر «روش پرداخت» اضافه شده است. جدول برای هر روش: تعداد جلسه، **دریافت‌شده** (فقط `payment_status='paid'`)، **باقی‌مانده** (unpaid/partial) و جمع کل.
- «دریافت‌شده» عمداً فقط پول واقعاً پرداخت‌شده است؛ مبلغ جلسهٔ پرداخت‌نشده در ستون جدا می‌آید تا جمع، عددی بی‌توضیح نباشد.
- خروجی CSV هم همان فیلتر را می‌گیرد و ستون `payment_method` را دارد.
- روش‌های پرداخت از `PaymentMethods::all()` می‌آیند، پس روش غیرفعالِ قدیمی هم برای گزارش قابل انتخاب است.

## دستورهای کنسول

`install` (نصب تازه)، `migrate` (ساختار، برای همهٔ بخش‌ها + SITE_DATABASE)، `seed` (نصب تازه: نقش/مدیر/تنظیمات + محتوای سایت)، `site:seed` (فقط محتوای سایت، ایمن برای اجرا روی نصب فعال)، `site:check` (دیتابیس محتوا و تعداد رکوردها/عکس‌ها)، `demo:seed`، `user:password`، `schedule:run`، `backup:create`، `backup:check`.

## بکاپ

- `BackupService::create()` اول `mysqldump` را با فلگ‌های سازگار با کاربر محدود اجرا می‌کند؛ اگر شکست بخورد یا کلاینت موجود نباشد، با PDO (`SHOW CREATE TABLE` + INSERTهای ۵۰۰تایی) دامپ می‌کند. `BackupService::lastMethod()` می‌گوید کدام روش موفق شد.
- پیام خطا هر دو علت را با هم نشان می‌دهد؛ دیگر «mysqldump با خطا پایان یافت» بدون جزئیات وجود ندارد.

## وضعیت‌های پیگیری

`pending` (در انتظار)، `contacted` (تماس گرفته شد)، `not_answered` (پاسخ نداد)، `sms` (پیامک فرستادم)، `telegram` (تلگرام فرستادم)، `interested`، `booked`، `requested_later`، `refused`.

- منبع حقیقت `FOLLOWUP_RESULT_STATUSES` / `FOLLOWUP_EDIT_STATUSES` در `public/index.php` است؛ هر وضعیت جدید باید در هر دو، در `$statusMeta`، در `status_badge()`، در `config/lang/fa.php` و در منوهای سه‌گانهٔ (ماتریس ثبت، ماتریس ویرایش، لیست مرکز پیگیری) اضافه شود.
- `sms` و `telegram` مثل تماس، `contacted_at` را پر می‌کنند و پیگیری را از فهرست فعال خارج می‌کنند؛ در فیلتر «انجام‌شده» دو گروه جدا دارند.

## پیامک (پنل پیامک و API)

- سرویس: `app/Services/Sms.php` — یک نقطهٔ ورود (`Sms::send`) روی دو ارائه‌دهنده: **کاوه‌نگار** و **ملی‌پیامک**. کلید API و خط فرستنده از «تنظیمات» خوانده می‌شوند، نه از کد.
- بدون کلید/خط یا وقتی «ارسال پیامک فعال باشد» خاموش است، `Sms::configured()` منفی است و هیچ پیامکی ارسال نمی‌شود؛ خطاها در `sms_log` ثبت می‌شوند و **هرگز** خطای پیامک، ثبت نوبت یا تأیید آن را نمی‌شکند.
- هر ارسال در `sms_log` (شماره، متن، ارائه‌دهنده، وضعیت، خطا، `trigger_name`، کاربر، مشتری) ذخیره می‌شود.
- **دستی:** `?r=sms` — چند شماره (کاما/خط جدید)، حداکثر ۵۰ شماره در هر ارسال، شمارهٔ نامعتبر شمرده می‌شود نه ارسال، صفحهٔ لاگ ۱۰۰ مورد آخر. مجوز: `campaigns.view` برای دیدن، `campaigns.manage` برای ارسال.
- **اتوماتیک:** ثبت نوبت آنلاین (`booking`)، تأیید نوبت توسط پرسنل (`confirm`)، یادآوری نوبت فردا در `bin/console schedule:run` (`reminder:<appointment id>`؛ هر نوبت یک بار در روز).
- کلید تنظیمات: `sms_enabled`, `sms_provider`, `sms_api_key`, `sms_sender`, `sms_on_booking`, `sms_on_confirm`, `sms_on_reminder`, `sms_tpl_booking|confirm|reminder`.
- جای‌نگهدارهای متن: `{name}` `{service}` `{date}` `{time}` `{ref}` `{center}`.
- برای ملی‌پیامک کلید به شکل `username:password` ذخیره می‌شود.
- مسیرهای عمومی نوبت‌دهی بخش انتخاب‌شده ندارند؛ ارسال پیامکشان داخل `Tenant::runAs()` انجام می‌شود تا تنظیمات و لاگ در دیتابیس همان بخش بنشیند.
- ارائه‌دهندهٔ `fake` فقط با `SMS_ALLOW_TEST_PROVIDER=1` در فهرست تنظیمات دیده می‌شود و برای تست است.

## خدمات اضافهٔ جلسه

- جدول `session_addons` (نوع خدمت، مدت، مبلغ) به هر جلسه وصل است؛ `massage_sessions.addons_total` جمع آن‌ها را نگه می‌دارد.
- فرم جلسه یک تکرارگر سه‌ردیفی دارد؛ ردیف خالی نادیده گرفته می‌شود. در ویرایش، ردیف‌ها از دیتابیس پر می‌شوند و ذخیره، مجموعه را کامل جایگزین می‌کند.
- `save_session_addons()` فقط **اختلاف** (`new - old`) را به `final_amount` اضافه می‌کند، پس ویرایش یک ردیف بقیه را دوباره حساب نمی‌کند. همهٔ گزارش‌ها که `final_amount` را جمع می‌زنند خودبه‌خود خدمات اضافه را هم شامل می‌شوند.
- صفحهٔ جلسه، خدمات اضافه و جمعشان را نشان می‌دهد.

## قراردادهای مهم (برای توسعه آینده)
- هر فرم POST با CSRF (`View::csrf` / `Security::verifyCsrf`).
- خروجی‌ها با `e()`؛ تاریخ ورودی کاربر جلالی است، ذخیره میلادی (`Jalali::toGregorian` در normalize_post).
- فیلدهای select/rel در modules.php به‌صورت `[label, type, options|flags]`؛ typeهای پشتیبانی‌شده در `input_html`.
- جستجو همیشه از `SearchQuery` + `list_sql` — REGEXP_REPLACE حذف شده (سازگار با MySQL قدیمی‌تر).
- ماژول جدید = جدول + تعریف در config/modules.php (+ اختیاری سرویس در app/Services).
- تست‌ها: `php tests/*.php` و `node --test tests/*.test.js` (نیاز PHP 8.2 + pdo_sqlite + Node 18؛ Playwright اختیاری).

## بیعانه نوبت‌ها
- `app/Support/AppointmentDeposit.php`: نرمال‌سازی دقیق مبلغ غیرمنفی و تشخیص وجود ستون در بکاپ قدیمی.
- `appointments.deposit_amount`، migration 004؛ فرم/نمایش/ستون لیست و فیلتر `deposit=1` در public/index.php.
- تست‌ها: `deposit-routes.test.js`، `deposit.php`، `deposit-http.py` (HTTP/MySQL واقعی روی دیتابیس‌های موقت).

- فهرست‌های ماژول‌های CRUD با کلیک روی سرستون‌ها به‌صورت صعودی/نزولی در خود SQL مرتب می‌شوند؛ مرتب‌سازی قبل از صفحه‌بندی انجام می‌شود و با جستجو، ماه تولد و فیلتر بیعانه حفظ می‌شود. ورودی `sort` فقط ستون‌های فهرست‌شده در `config/modules.php` و `dir` فقط asc/desc را می‌پذیرد. جدول‌های فرعیِ بدون صفحه‌بندی در مرورگر روی ردیف‌های نمایش‌داده‌شده مرتب می‌شوند (نه رکوردهای بیرون از محدودهٔ جدول).
- تست: `node --test tests/sort-routes.test.js tests/table-sort.test.js` و `python3 tests/sort-http.py` (MySQL/HTTP با دیتابیس موقت).

## وضعیت اجرا روی این سرور
- کلون در `/root/massage`.
- سرور آماده: PHP 8.2.33 (fpm/cli + pdo_mysql/sqlite, mbstring, curl, xml, zip)، MySQL 8.0.46.
- DB: `massage_crm` با یوزر `massage_user`؛ `.env` تنظیم و `bin/console install` اجرا شده. ادمین: admin@example.com / password.
- نکته: `tests/search.php` باید مثل پروداکشن `numericKeys=[1,2]` پاس دهد (فیکس eabee8b)؛ بدون آن جستجوی ارقام عربی در تست شکست می‌خورد ولی برنامه سالم است.
