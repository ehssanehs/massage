# آموزش گام‌به‌گام نصب و راه‌اندازی سامانه مدیریت مرکز ماساژ

این سامانه یک وب‌اپلیکیشن PHP برای مدیریت مرکز ماساژ شامل CRM مشتریان، نوبت‌دهی، مدیریت مالی و گزارش‌ها است. در این آموزش، نصب این سامانه را روی سیستم‌عامل‌های مختلف یاد خواهید ­گرفت.

---

## فهرست مطالب

1. [پیش‌نیازها](#پیش‌نیازها)
2. [نصب روی Ubuntu (سرور واقعی)](#نصب-روی-ubuntu-سرور-واقعی)
3. [نصب روی Windows با XAMPP](#نصب-روی-windows-با-xampp)
4. [نصب روی aaPanel (پنل هاستینگ)](#نصب-روی-aapanel-پنل-هاستینگ)
5. [تنظیمات بعد از نصب](#تنظیمات-بعد-از-نصب)
6. [عیب‌یابی](#عیب‌یابی)
7. [امنیت و نکات مهم](#امنیت-و-نکات-مهم)
8. [بکاپ و بازیابی](#بکاپ-و-بازیابی)

---

## پیش‌نیازها

قبل از شروع نصب، مطمئن شوید که سیستم شما این شرایط را دارد:

| نیاز | حداقل نسخه |
|------|------------|
| PHP | 8.2 یا بالاتر |
| MySQL | 8+ یا MariaDB 10.6+ |
| وب‌سرور | Apache یا Nginx |
| افزونه‌های PHP | pdo_mysql, mbstring, json |
| mysqldump | برای بکاپ خودکار |

---

## نصب روی Ubuntu (سرور واقعی)

### مرحله ۱: به‌روزرسانی سیستم

```bash
sudo apt update && sudo apt upgrade -y
```

### مرحله ۲: نصب وب‌سرور Nginx

```bash
sudo apt install nginx -y
sudo systemctl start nginx
sudo systemctl enable nginx
```

### مرحله ۳: نصب PHP 8.2 و افزونه‌ها

```bash
sudo apt install software-properties-common -y
sudo add-apt-repository ppa:ondrej/php -y
sudo apt update
sudo apt install php8.2-fpm php8.2-mysql php8.2-mbstring php8.2-cli php8.2-json php8.2-curl php8.2-xml php8.2-zip -y
```

**بررسی نصب PHP:**
```bash
php -v
```

### مرحله ۴: نصب MySQL

```bash
sudo apt install mysql-server -y
sudo mysql_secure_installation
```

در این مرحله از شما سوالاتی پرسیده می‌شود:
- رمز عبور root را تنظیم کنید
- حذف دیتابیس تست: بله
- حذف کاربر anonymous: بله
- غیرفعال کردن ورود ریموت root: بله

### مرحله ۵: ساخت دیتابیس

```bash
sudo mysql -u root -p
```

وقتی وارد MySQL شدید:
```sql
CREATE DATABASE massage_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'massage_user'@'localhost' IDENTIFIED BY 'رمز-ع-بور-قوی-شما';
GRANT ALL PRIVILEGES ON massage_crm.* TO 'massage_user'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

### مرحله ۶: آپلود فایل‌های پروژه

```bash
sudo mkdir -p /var/www/massage
sudo chown -R $USER:$USER /var/www/massage
```

فایل‌های پروژه را به مسیر `/var/www/massage` کپی کنید. اگر از Git استفاده می‌کنید:
```bash
cd /var/www/massage
git clone <آدرس-مخزن> .
```

### مرحله ۷: تنظیم فایل محیطی (.env)

```bash
cd /var/www/massage
cp .env.example .env
nano .env
```

مقادیر زیر را ویرایش کنید:
```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://example.com

DB_HOST=127.0.0.1
DB_PORT=3306
DB_USERNAME=massage_user
DB_PASSWORD=رمز-ع-بور-قوی-شما

# دو بخش مستقل: هر بخش دیتابیس و پرسنل و مدیر خودش را دارد.
DB_DATABASE_MEN=massage_men
DB_DATABASE_WOMEN=massage_women

SESSION_SECURE=true
```

> برای نصب تک‌بخشی (بدون تفکیک آقایان/خانم‌ها) هیچ‌کدام از `DB_DATABASE_MEN` و
> `DB_DATABASE_WOMEN` را تعیین نکنید و فقط `DB_DATABASE=massage_crm` را بگذارید؛
> در این حالت فرم ورود بخش نمی‌خواهد و همه‌چیز مثل قبل کار می‌کند.

### مرحله ۸: نصب سامانه

```bash
cd /var/www/massage
php bin/console install
```

این دستور هر دو بخش را می‌سازد و migrate می‌کند (به‌ترتیب آقایان و خانم‌ها).
برای اجرای دستور روی یک بخش خاص از `--tenant=` استفاده کنید:

```bash
php bin/console migrate --tenant=women
php bin/console user:password boss@women.local 'رمز-قوی' --tenant=women
```

**دیتابیس بعد از نصب خالی است.** فقط ۵ نقش، یک مدیر و تنظیمات پیش‌فرض ساخته می‌شود؛
هیچ خدمت، درمانگر، مشتری، نوبت یا دادهٔ نمونهٔ دیگری اضافه نمی‌شود. اکانت مدیر:
`admin@example.com` / `password` — **بلافاصله بعد از اولین ورود رمز را از
«تغییر رمز عبور» عوض کنید.**

اگر برای نمایش یا تست، دادهٔ نمونه می‌خواهید:

```bash
php bin/console demo:seed            # نمونهٔ کامل: خدمات، درمانگران، مشتریان، ...
php bin/console demo:seed --tenant=women   # فقط برای یک بخش
```

### دو بخش مستقل (آقایان / خانم‌ها)

- آدرس `/men` فقط بخش آقایان و `/women` فقط بخش خانم‌ها را باز می‌کند؛ هیچ‌کدام
  به دیتابیس دیگری دسترسی ندارد. بخش انتخابی در نشست سرور نگه‌داری می‌شود و
  با عوض‌کردن بخش، ورود قبلی باطل می‌شود.
- هر بخش کاربران و مدیران جدا دارد؛ اطلاعات یک بخش در بخش دیگر دیده نمی‌شود.
- صفحهٔ اصلی سایت (`/`) عمومی است و دو بخش «خدمات ماساژ» و «بخش آموزش» را
  نشان می‌دهد؛ ورود پرسنل از همان صفحه انجام می‌شود.
- اگر روی Apache اجرا می‌کنید، فایل `public/.htaccess` مسیرهای `/men` و
  `/women` را هدایت می‌کند. برای اجرای محلی با سرور توکار PHP:

```bash
php8.2 -S 127.0.0.1:8080 -t public public/router.php
```

### تنظیم وب‌سرور (مهم برای جلوگیری از خطای ۴۰۴)

ریشهٔ سایت (DocumentRoot) باید پوشهٔ `public/` باشد، نه ریشهٔ پروژه.

**Apache** — `.htaccess` فقط وقتی خوانده می‌شود که اجازه داده باشید:

```apache
<VirtualHost *:80>
    ServerName example.com
    DocumentRoot /var/www/massage/public

    <Directory /var/www/massage/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

```bash
sudo a2enmod rewrite && sudo systemctl reload apache2
```

اگر `AllowOverride None` باشد، فایل `.htaccess` نادیده گرفته می‌شود. در این حالت هم
مسیرهای `/men/` و `/women/` کار می‌کنند (آن‌ها فایل واقعی روی دیسک هستند) و فقط
آدرس بدون اسلش `/men` نیاز به rewrite دارد.

**nginx** — `try_files` را اضافه کنید:

```nginx
server {
    server_name example.com;
    root /var/www/massage/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    # Backup dumps must never be downloadable (Apache users get this from
    # public/storage/.htaccess; nginx does not read .htaccess files).
    location ^~ /storage/ { deny all; }

    location ~ /\. { deny all; }
}
```

**نصب در زیرپوشه** (مثلاً `http://example.com/massage/`) هم پشتیبانی می‌شود:
همهٔ لینک‌ها نسبت به محل نصب ساخته می‌شوند، پس نیازی به تنظیم اضافه نیست —
فقط DocumentRoot را به همان زیرپوشه اشاره دهید یا پوشهٔ `public` را با نام
دلخواه کپی کنید.

> اگر سایت بالا می‌آید ولی با کلیک روی «ورود پرسنل» خطای ۴۰۴ می‌گیرید، یعنی
> DocumentRoot به `public/` اشاره نمی‌کند یا وب‌سرور اجازهٔ rewrite ندارد.

### مرحله ۹: تنظیم مجوزهای فایل

```bash
sudo chown -R www-data:www-data /var/www/massage
sudo chmod -R 755 /var/www/massage
sudo chmod -R 775 /var/www/massage/public/uploads
sudo chmod -R 775 /var/www/massage/public/storage
```

### مرحله ۱۰: تنظیم Nginx

```bash
sudo nano /etc/nginx/sites-available/massage
```

محتوای زیر را وارد کنید:
```nginx
server {
    listen 80;
    server_name example.com www.example.com;
    root /var/www/massage/public;
    index index.php;
    charset utf-8;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

فعال‌سازی سایت:
```bash
sudo ln -s /etc/nginx/sites-available/massage /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl reload nginx
```

### مرحله ۱۱: نصب SSL (اختصاری)

```bash
sudo apt install certbot python3-certbot-nginx -y
sudo certbot --nginx -d example.com -d www.example.com
```

### مرحله ۱۲: تنظیم Cron Jobs

```bash
sudo crontab -e
```

خطوط زیر را اضافه کنید:
```cron
* * * * * cd /var/www/massage && php bin/console schedule:run >> storage-cron.log 2>&1
0 2 * * * cd /var/www/massage && php bin/console backup:create >> backup-cron.log 2>&1
```

### مرحله ۱۳: تنظیمات PHP-FPM

```bash
sudo nano /etc/php/8.2/fpm/php.ini
```

مقادیر زیر را پیدا و ویرایش کنید:
```ini
upload_max_filesize = 10M
post_max_size = 12M
memory_limit = 256M
max_execution_time = 120
session.cookie_httponly = 1
session.cookie_samesite = Lax
```

سپس PHP-FPM را ریستارت کنید:
```bash
sudo systemctl restart php8.2-fpm
```

---

## نصب روی Windows با XAMPP

### مرحله ۱: دانلود و نصب XAMPP

1. به سایت [Apache Friends](https://www.apachefriends.org/) بروید
2. نسخه با PHP 8.2 یا بالاتر را دانلود کنید
3. XAMPP را نصب کنید (مسیر پیش‌فرض: `C:\xampp`)

### مرحله ۲: شروع سرویس‌ها

1. XAMPP Control Panel را باز کنید
2. Apache و MySQL را Start کنید

### مرحله ۳: کپی فایل‌های پروژه

فایل‌های پروژه را در مسیر زیر کپی کنید:
```
C:\xampp\htdocs\massage
```

### مرحله ۴: ساخت دیتابیس

1. مرورگر را باز کنید و به آدرس `http://localhost/phpmyadmin` بروید
2. روی «Databases» کلیک کنید
3. نام دیتابیس را `massage_crm` وارد کنید
4. Collation را `utf8mb4_unicode_ci` انتخاب کنید
5. روی «Create» کلیک کنید

### مرحله ۵: تنظیم فایل محیطی

1. به مسیر `C:\xampp\htdocs\massage` بروید
2. فایل `.env.example` را کپی کنید و نام آن را به `.env` تغییر دهید
3. فایل `.env` را با Notepad باز کنید و مقادیر زیر را ویرایش کنید:

```env
APP_ENV=development
APP_DEBUG=true
APP_URL=http://localhost/massage

DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=massage_crm
DB_USERNAME=root
DB_PASSWORD=

SESSION_SECURE=false
```

**نکته:** در XAMPP پیش‌فرض، رمز عبور MySQL خالی است.

### مرحله ۶: نصب سامانه

CMD (خط فرمان) را باز کنید:
```cmd
cd C:\xampp\htdocs\massage
php bin\console install
```

### مرحله ۷: تنظیم DocumentRoot (اختصاری)

برای اینکه سامانه با آدرس `http://localhost/massage` کار کند:

1. فایل `C:\xampp\apache\conf\extra\httpd-vhosts.conf` را باز کنید
2. بلوک زیر را اضافه کنید:

```apache
<VirtualHost *:80>
    DocumentRoot "C:/xampp/htdocs/massage/public"
    ServerName massage.local
    <Directory "C:/xampp/htdocs/massage/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

3. فایل `C:\Windows\System32\drivers\etc\hosts` را ویرایش کنید و خط زیر را اضافه کنید:
```
127.0.0.1 massage.local
```

4. Apache را ریستارت کنید

### مرحله ۸: دسترسی به سامانه

مرورگر را باز کنید:
```
http://localhost/massage
```
یا اگر VirtualHost تنظیم کردید:
```
http://massage.local
```

---

## نصب روی aaPanel (پنل هاستینگ)

aaPanel یک پنل مدیریت سرور رایگان است که نصب وب‌سرور و دیتابیس را بسیار آسان می‌کند.

### مرحله ۱: نصب aaPanel

```bash
URL=$(ifconfig eth0 | grep inet | grep -v inet6 | awk '{print $2}') && echo $URL
```

**برای Ubuntu/Debian:**
```bash
wget -O install.sh https://www.aapanel.com/script/install-ubuntu_6.0_en.sh && sudo bash install.sh aapanel
```

**برای CentOS:**
```bash
yum install -y wget && wget -O install.sh https://www.aapanel.com/script/install_6.0_en.sh && bash install.sh aapanel
```

پس از نصب، آدرس پنل و نام کاربری/رمز عبور نمایش داده می‌شود. آن‌ها را یادداشت کنید.

### مرحله ۲: ورود به پنل aaPanel

1. آدرس نمایش داده شده در مرورگر باز کنید (معمولاً `http://IP:8888`)
2. با نام کاربری و رمز عبور وارد شوید

### مرحله ۳: نصب پکیج‌های پایه

وقتی برای اولین بار وارد می‌شوید، aaPanel پکیج‌های پیشنهادی نصب را نشان می‌دهد:

1. **LNMP Stack** را انتخاب کنید (Nginx + MySQL + PHP)
2. مطمئن شوید این موارد نصب می‌شوند:
   - Nginx (هر نسخه‌ای)
   - MySQL 8.0 یا MariaDB 10.6
   - PHP 8.2
3. روی «One-Click Install» کلیک کنید و منتظر بمانید

### مرحله ۴: تنظیم PHP 8.2

1. از منوی سمت چپ روی «App Store» کلیک کنید
2. PHP 8.2 را پیدا کنید و روی «Settings» کلیک کنید
3. تب «Install extensions» را انتخاب کنید
4. این افزونه‌ها را نصب کنید:
   - `pdo_mysql`
   - `mbstring`
   - `json`
   - `curl`
   - `xml`
   - `zip`

### مرحله ۵: ساخت سایت

1. از منوی سمت چپ روی «Website» کلیک کنید
2. روی «Add site» کلیک کنید
3. اطلاعات را وارد کنید:
   - **Domain:** دامنه یا IP سرور شما
   - **PHP Version:** PHP-8.2 را انتخاب کنید
4. روی «Submit» کلیک کنید

### مرحله ۶: ساخت دیتابیس

1. از منوی سمت چپ روی «Database» کلیک کنید
2. روی «Add database» کلیک کنید
3. اطلاعات را وارد کنید:
   - **Database Name:** `massage_crm`
   - **Username:** `massage_user`
   - **Password:** یک رمز عبور قوی انتخاب کنید
   - **Permission:** `Local server`
4. روی «Submit» کلیک کنید

### مرحله ۷: آپلود فایل‌های پروژه

1. از منوی سمت چپ روی «Files» کلیک کنید
2. به مسیر سایت بروید (معمولاً `/www/wwwroot/your-domain.com`)
3. فایل‌های پروژه را آپلود کنید:
   - روی «Upload» کلیک کنید
   - فایل ZIP پروژه را انتخاب کنید
   - بعد از آپلود، روی فایل ZIP راست‌کلیک کنید و «Uncompress» را بزنید
4. فایل‌های پروژه باید مستقیماً در پوشه سایت قرار بگیرند (نه در یک زیرپوشه اضافی)

### مرحله ۸: تنظیم DocumentRoot

1. از منوی سمت چپ روی «Website» کلیک کنید
2. روی نام سایت خود کلیک کنید
3. در تب «Site directory»:
   - مسیر را به `/www/wwwroot/your-domain.com/public` تغییر دهید
4. روی «Save» کلیک کنید

### مرحله ۹: تنظیم فایل محیطی

از بخش «Files» یا SSH:
```bash
cd /www/wwwroot/your-domain.com
cp .env.example .env
```

فایل `.env` را ویرایش کنید:
```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com

DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=massage_crm
DB_USERNAME=massage_user
DB_PASSWORD=رمز-ع-بوری-که-در-مرحله-6-تنظیم-کردید

SESSION_SECURE=true
```

### مرحله ۱۰: نصب سامانه

از طریق SSH یا «Terminal» در aaPanel:
```bash
cd /www/wwwroot/your-domain.com
php bin/console install
```

### مرحله ۱۱: تنظیم مجوزهای فایل

```bash
chown -R www:www /www/wwwroot/your-domain.com
chmod -R 755 /www/wwwroot/your-domain.com
chmod -R 775 /www/wwwroot/your-domain.com/public/uploads
chmod -R 775 /www/wwwroot/your-domain.com/public/storage
```

### مرحله ۱۲: تنظیم SSL

1. از منوی سمت چپ روی «Website» کلیک کنید
2. روی نام سایت خود کلیک کنید
3. تب «SSL» را انتخاب کنید
4. روی «Let's Encrypt» کلیک کنید
5. دامنه خود را انتخاب کنید و روی «Apply» کلیک کنید
5. «Force HTTPS» را فعال کنید

### مرحله ۱۳: تنظیم Cron Jobs

1. از منوی سمت چپ روی «Cron» کلیک کنید
2. روی «Add cron» کلیک کنید
3. دو کرون جاب بسازید:

**کرون جاب اول (هر دقیقه):**
- **Type:** Shell Script
- **Name:** massage-scheduler
- **Period:** Every 1 minute
- **Script:**
```bash
cd /www/wwwroot/your-domain.com && php bin/console schedule:run >> storage-cron.log 2>&1
```

**کرون جاب دوم (هر روز ساعت ۲ صبح):**
- **Type:** Shell Script
- **Name:** massage-backup
- **Period:** Daily at 02:00
- **Script:**
```bash
cd /www/wwwroot/your-domain.com && php bin/console backup:create >> backup-cron.log 2>&1
```

### مرحله ۱۴: تنظیمات PHP

1. از «App Store» روی PHP 8.2 کلیک کنید و «Settings» را بزنید
2. تب «Performance tuning» را انتخاب کنید
3. مقادیر زیر را تنظیم کنید:
   - `upload_max_filesize`: 10M
   - `post_max_size`: 12M
   - `memory_limit`: 256M
   - `max_execution_time`: 120
4. روی «Save» کلیک کنید

---

## تنظیمات بعد از نصب

### ورود به سامانه

آدرس سامانه را در مرورگر باز کنید و با اطلاعات زیر وارد شوید:

| فیلد | مقدار |
|------|-------|
| ایمیل | `admin@example.com` |
| رمز عبور | `password` |

**⚠️ مهم:** بعد از اولین ورود حتماً رمز عبور را تغییر دهید!

### تغییر رمز عبور

اگر به هر دلیلی نتوانستید وارد شوید:

```bash
php bin/console seed
```

یا رمز دلخواه خود را تنظیم کنید:
```bash
php bin/console user:password admin@example.com رمز-جدید-شما
```

---

## جستجو در فهرست‌ها

در فهرست مشتریان می‌توانید نام کامل، بخشی از نام/نام خانوادگی، موبایل یا کد مشتری را جستجو کنید. «علی احمدی» و «احمدی علی» هر دو قابل جستجو هستند؛ تفاوت حروف «ی/ي» و «ک/ك»، فاصله/نیم‌فاصلهٔ نام مرکب و ارقام فارسی/انگلیسی مانع پیدا شدن اطلاعات قبلی نمی‌شود.

نام مشتری در فهرست نوبت‌ها، جلسات و پکیج‌ها هم قابل جستجو است. نتیجه‌ها بین صفحه‌ها عبارت جستجو را حفظ می‌کنند؛ برای بازگشت به همهٔ رکوردهای حذف‌نشده، **پاک‌کردن جستجو** را بزنید. نیازی به ویرایش دوبارهٔ اسامی یا تغییر دیتابیس نیست.

---

### فیلتر بازهٔ تاریخ تولد

در بالای فهرست **مشتریان**، بخش **بازهٔ تاریخ تولد (شمسی)** را پر کنید و **جستجو** را بزنید. برای مثال از `۱۳۶۰/۰۱/۰۱` تا `۱۳۶۹/۱۲/۲۹`، مشتریانی را می‌یابد که تاریخ تولدشان داخل این بازه است؛ روز ابتدا و انتها هم شامل نتیجه می‌شوند.

- هر دو فیلد اختیاری‌اند: فقط «از» یعنی متولدین آن روز و بعد، فقط «تا» یعنی متولدین آن روز و قبل. خالی‌بودن هر دو یعنی بدون محدودیت تاریخ تولد.
- بازه، **سال تولد را نیز در نظر می‌گیرد**؛ این فیلترِ تاریخ کامل است، نه سالگرد تولد در همهٔ سال‌ها.
- می‌توانید هم‌زمان نام یا موبایل را هم جستجو کنید. تاریخ تولد در ستون جدید جدول به‌صورت شمسی نمایش داده می‌شود.
- فیلترها هنگام رفتن به صفحهٔ بعد حفظ می‌شوند. **پاک‌کردن فیلترها**، نام/موبایل و بازه را پاک می‌کند و فهرست را به حالت عادی برمی‌گرداند.
- هنگام فعال‌بودن بازه، مشتریان با تاریخ تولد نامشخص نمایش داده نمی‌شوند. تاریخ نامعتبر یا بازهٔ معکوس باید اصلاح شود؛ نیازی به تغییر دیتابیس یا اطلاعات قبلی نیست.

---

## ورود آسان ساعت

در فرم‌های ثبت و ویرایش نوبت و جلسه، ساعت را به‌صورت ۲۴ساعته وارد کنید:

- برای **۰۹:۰۰** کافی است `۹` و برای **۰۹:۳۰** کافی است `۹۳۰` یا `۹:۳۰` بنویسید. ارقام فارسی، عربی و انگلیسی پذیرفته می‌شوند.
- دکمهٔ **انتخاب** کنار فیلد، ساعت‌های ۰ تا ۲۳ و میان‌بر دقیقه‌های ۰۰، ۱۵، ۳۰ و ۴۵ را نشان می‌دهد. دقیقهٔ دلخواه را هم می‌توانید تایپ کنید و سپس **تأیید** بزنید.
- **الان** از منطقهٔ زمانی تنظیم‌شدهٔ سامانه استفاده می‌کند. **پاک‌کردن** فیلد را خالی می‌کند؛ ساعت‌های الزامی باید پیش از ذخیره دوباره وارد شوند.
- ورود دستی بدون JavaScript هم کار می‌کند. این تغییر نیاز به migration ندارد و ساعت‌های قبلی را جابه‌جا یا بازنویسی نمی‌کند.

---

## عیب‌یابی

### مشکل: صفحه سفید نمایش داده می‌شود

**راه‌حل:**
1. بررسی کنید که PHP نصب است: `php -v`
2. فایل لاگ خطا را بررسی کنید:
   - Ubuntu: `/var/log/nginx/error.log`
   - XAMPP: `C:\xampp\apache\logs\error.log`
   - aaPanel: `/www/server/nginx/logs/error.log`
3. مطمئن شوید DocumentRoot به پوشه `public` اشاره می‌کند

### مشکل: صفحه خطای فارسی (به‌جای صفحه سفید)

از نسخه‌های جدید، سامانه به‌جای صفحه سفید یک **صفحه خطای فارسی** نمایش می‌دهد. برای دیدن جزئیات فنی خطا (پیام، فایل و شماره خط) در فایل `.env` مقدار `APP_DEBUG=true` را تنظیم کنید (در محیط Production آن را روی `false` بگذارید). خطاها همچنین در لاگ PHP وب‌سرور با پیشوند `[massage-crm]` ثبت می‌شوند.

### مشکل: تقویم شمسی روی فیلدهای تاریخ باز نمی‌شود

تقویم شمسی سامانه کاملاً محلی است (نیازی به اینترنت/CDN ندارد). اگر باز نمی‌شود:
1. مطمئن شوید فایل‌های `public/assets/js/jalalidatepicker.js` و `public/assets/css/jalalidatepicker.css` روی سرور موجود‌اند.
2. کش مرورگر را خالی کنید (Ctrl+F5).
3. در کنسول مرورگر (F12) نباید خطای جاوااسکریپتی وجود داشته باشد؛ فیلدهای تاریخ باید صفت `data-jdp` داشته باشند.

### مشکل: خطای 500 Internal Server Error

**راه‌حل:**
1. مجوزهای فایل را بررسی کنید
2. فایل `.env` وجود دارد و تنظیمات دیتابیس صحیح است
3. دستور نصب را دوباره اجرا کنید: `php bin/console install`

### مشکل: اتصال به دیتابیس برقرار نمی‌شود

**راه‌حل:**
1. اطلاعات دیتابیس در فایل `.env` را بررسی کنید
2. MySQL در حال اجرا است: `sudo systemctl status mysql`
3. کاربر دیتابیس مجوز دسترسی دارد

### مشکل: خطای Permission Denied

**راه‌حل (Linux/Ubuntu/aaPanel):**
```bash
sudo chown -R www-data:www-data /var/www/massage  # Ubuntu
sudo chown -R www:www /www/wwwroot/your-domain.com  # aaPanel
sudo chmod -R 755 /var/www/massage
sudo chmod -R 775 /var/www/massage/public/uploads
sudo chmod -R 775 /var/www/massage/public/storage
sudo chmod -R 775 /var/www/massage/storage
```

### مشکل: بعد از وارد کردن ایمیل و رمز عبور، دوباره فرم ورود نمایش داده می‌شود (بدون هیچ خطایی)

این یعنی اطلاعات ورود صحیح بوده اما «نشست» (Session) بین صفحات حفظ نمی‌شود.

**راه‌حل:**
1. مطمئن شوید پوشه `storage/sessions` وجود دارد و توسط وب‌سرور قابل نوشتن است (سامانه به‌صورت خودکار از آن به‌عنوان مسیر ذخیره نشست استفاده می‌کند وقتی مسیر پیش‌فرض PHP خراب است):
   ```bash
   mkdir -p storage/sessions
   sudo chown -R www-data:www-data storage
   sudo chmod -R 775 storage
   ```
2. اگر سایت بدون HTTPS اجرا می‌شود، در فایل `.env` حتماً `SESSION_SECURE=false` باشد؛ وگرنه مرورگر کوکی نشست را برنمی‌گرداند.
3. کوکی‌های مرورگر را بررسی کنید (حالت ناشناس/افزونه‌های مسدودکننده را تست کنید یا با مرورگر دیگری امتحان کنید).
4. اگر با `php -S` یا وب‌سرور دیگری اجرا می‌کنید، صفحه را با همان آدرسی باز کنید که کوکی برای آن صادر شده است (مثلاً `localhost` با `127.0.0.1` متفاوت است).

### مشکل: رمز عبور مدیر را نمی‌دانم / فراموش کرده‌ام

**راه‌حل:** رمز را از خط فرمان بازنشانی کنید:
```bash
php bin/console user:password admin@example.com رمز_جدید
```
سپس با ایمیل و رمز جدید وارد شوید.

---

## پیامک

۱. **تنظیمات** ← بخش «پنل پیامک»: سرویس‌دهنده (کاوه‌نگار یا ملی‌پیامک)، کلید API، شمارهٔ خط فرستنده را وارد کنید و «ارسال پیامک فعال باشد» را روشن کنید.
   - کاوه‌نگار: کلید API از پنل کاوه‌نگار (تنظیمات ← کلید API).
   - ملی‌پیامک: `username:password` حساب پنل.
۲. اگر می‌خواهید پیامک خودکار برود: «هنگام ثبت نوبت آنلاین»، «هنگام تأیید نوبت» و «یادآوری نوبت فردا» را روشن کنید. متن هرکدام قابل ویرایش است.
۳. یادآوری نوبت فردا با زمان‌بندی روزانه اجرا می‌شود:

```bash
sudo -u www-data php bin/console schedule:run
```

۴. ارسال دستی: منوی **پیامک** ← شماره‌ها (با کاما یا خط جدید) و متن. وضعیت هر ارسال و خطای احتمالی در همان صفحه دیده می‌شود.

## به‌روزرسانی نسخهٔ نصب‌شده

این بخش برای وقتی است که سامانه از قبل نصب شده و می‌خواهید کد جدید را روی همان
دیتابیس بیاورید. هیچ داده‌ای پاک نمی‌شود.

**۱) قبل از هر چیز پشتیبان بگیرید** (از پنل یا مستقیم):

```bash
mysqldump -u root -p --default-character-set=utf8mb4 --single-transaction --no-tablespaces massage_men  > backup-men-$(date +%F).sql
mysqldump -u root -p --default-character-set=utf8mb4 --single-transaction --no-tablespaces massage_women > backup-women-$(date +%F).sql
cp -a /var/www/massage /var/www/massage-backup-$(date +%F)
```

**۲) کد را بیاورید:**

```bash
cd /var/www/massage
sudo -u www-data git status --short      # باید خالی باشد
sudo -u www-data git pull origin main
```

اگر فایل‌هایی را دستی روی سرور تغییر داده‌اید و git اجازهٔ pull نمی‌دهد، تغییرات
محلی را کنار بگذارید (`git stash`) یا اگر لازم نیستند `git checkout -- .` بزنید؛
فایل `.env` تحت git نیست و دست نمی‌خورد.

اگر `git pull` این خطا را داد:

```
fatal: detected dubious ownership in repository at '/var/www/massage'
```

یعنی مالک پوشه با کاربری که git را اجرا می‌کند یکی نیست. `git config --global`
فقط برای همان کاربری است که آن را اجرا می‌کند؛ اگر با کاربر خودتان اجرا کنید و
git را با `www-data` صدا بزنید، هنوز خطا می‌دهد. یکی از این دو کار درست است:

```bash
# راه اول: استثنا را برای همان کاربری ثبت کنید که git را اجرا می‌کند
sudo -u www-data git config --global --add safe.directory /var/www/massage

# راه دوم (توصیه‌شده): مالکیت پروژه را به کاربر وب‌سرور بدهید
sudo chown -R www-data:www-data /var/www/massage
sudo chmod -R 775 /var/www/massage/storage /var/www/massage/public/uploads
```

بررسی: `sudo -u www-data git config --global --get-all safe.directory`

**۳) ساختار دیتابیس را به‌روز کنید** (برای هر دو بخش):

```bash
sudo -u www-data php bin/console migrate
```

این کار جدول‌های `site_blocks`، `massage_types` و `gift_cards` را می‌سازد و
ستون‌های `source`/`booking_ref` را به `appointments` اضافه می‌کند. تکرارش هم
بی‌خطر است.

**۴) محتوای سایت را اضافه کنید:**

```bash
sudo -u www-data php bin/console site:seed
```

این دستور فقط متن‌های سایت و ۱۵ نوع ماساژ را اضافه می‌کند (`INSERT IGNORE`) و
هیچ‌وقت چیزی را که خودتان تغییر داده‌اید بازنویسی نمی‌کند.

> از `php bin/console seed` برای آپدیت استفاده نکنید: آن دستور تنظیمات و رمز
> مدیر را به مقدار پیش‌فرض برمی‌گرداند و فقط برای نصب تازه است.

**۵) در `.env` (اختیاری):**

```
# فقط اگر می‌خواهید محتوای سایت در دیتابیس جدا باشد
# SITE_DATABASE=massage_site

# فروش کارت هدیه (تا وقتی مرچنت خالی است فرم خرید در سایت نمایش داده نمی‌شود)
PAYMENT_DRIVER=zarinpal
ZARINPAL_MERCHANT_ID=
ZARINPAL_CURRENCY=IRR
ZARINPAL_SANDBOX=false
```

اگر `SITE_DATABASE` را تنظیم کردید، آن دیتابیس را بسازید، به کاربر MySQL دسترسی
بدهید و یک‌بار دیگر `php bin/console migrate` را اجرا کنید.

**۶) دسترسی پوشه‌ها و ری‌استارت:**

```bash
sudo chown -R www-data:www-data storage public/uploads
sudo chmod -R 775 storage public/uploads
sudo systemctl reload php8.2-fpm
```

**۷) بررسی بعد از آپدیت:**

- صفحهٔ اصلی، «انواع ماساژ»، «رزرو نوبت» و «کارت هدیه» باز شوند.
- در پنل: «محتوای سایت»، «کاتالوگ ماساژها»، «نوبت‌های آنلاین» و «کارت‌های هدیه».
- یک بکاپ دستی بگیرید؛ اگر پیام «روش جایگزین PHP» دیدید یعنی `mysqldump` روی
  این سرور در دسترس نیست ولی فایل سالم ساخته شده است.

## سایت عمومی و پنل محتوای سایت

صفحهٔ اصلی، فهرست انواع ماساژ، صفحهٔ هر ماساژ و صفحهٔ آموزش با آدرس‌های
`?r=home`، `?r=massage-types`، `?r=massage-type&slug=...` و `?r=education`
سرو می‌شوند. مسیرهای قدیمی `?r=public.massage` و `?r=public.education` هم
همان صفحه‌ها را برمی‌گردانند، پس لینک‌های قبلی نمی‌شکنند.

- **متن‌ها و کاتالوگ در پایگاه‌داده هستند، نه در فایل PHP.** مدیر از پنل
  «محتوای سایت» (متن‌ها) و «کاتالوگ ماساژها» (عنوان، توضیح، تصویرسازی، مدت،
  قیمت، ترتیب، نمایش/مخفی) آن‌ها را تغییر می‌دهد و تغییر بلافاصله در سایت دیده
  می‌شود.
- محتوای سایت در پایگاه‌دادهٔ جداگانهٔ `SITE_DATABASE` نگه‌داری می‌شود؛ در نصب
  تک‌بخشی همان `DB_DATABASE` است. صفحه‌های عمومی فقط `site_blocks` و
  `massage_types` را می‌خوانند و هیچ جدول CRM را باز نمی‌کنند.
- `php bin/console install` (و `seed`) متن‌های پیش‌فرض و ۱۵ نوع ماساژ را
  می‌سازد، ولی هیچ دادهٔ مشتری/جلسه/هزینه‌ای نمی‌سازد.
- **تصاویر:** هر نوع ماساژ یک عکس واقعی دارد (`public/assets/img/massage/photos/`)
  و تصویرسازی‌های SVG (`public/assets/img/massage/*.svg`) فقط نقش جایگزین دارند.
  منبع و مجوز عکس‌ها در [docs/IMAGE-CREDITS.md](docs/IMAGE-CREDITS.md) است.
- **تغییر تصویر از پنل:** «کاتالوگ ماساژها» ← ویرایش ← «تصویر اصلی». فایل در
  `public/uploads/site/` ذخیره می‌شود (JPG/PNG/WebP تا ۴ مگابایت). اگر فایلی
  انتخاب نکنید تصویر فعلی می‌ماند و با تیک «حذف تصویر فعلی» می‌توانید به
  تصویرسازی SVG برگردید.
- **کش دارایی‌ها:** آدرس CSS/JS با `?v=<زمان تغییر فایل>` تولید می‌شود، پس بعد از
  هر آپدیت مرورگر نسخهٔ جدید را می‌گیرد و لازم نیست دستی hard refresh کنید.
- فیلدهایی که مدیر خالی بگذارد (تلفن، آدرس، ساعت کار، شبکه‌های اجتماعی) در سایت
  رندر نمی‌شوند؛ جای خالی با متن ساختگی پر نمی‌شود.

## کارت هدیه و درگاه پرداخت

- فروش کارت هدیه از `?r=gift` انجام می‌شود و کارت‌ها در جدول `gift_cards` (پایگاه‌دادهٔ محتوای سایت) ذخیره می‌شوند.
- درگاه **زرین‌پال** است. تا وقتی `ZARINPAL_MERCHANT_ID` خالی باشد، فرم خرید در سایت نمایش داده نمی‌شود و پیام «فروش آنلاین هنوز فعال نشده است» با راهنمای تماس نشان داده می‌شود؛ هیچ پرداخت موفقی شبیه‌سازی نمی‌شود.
- برای فعال‌سازی، در `.env` مقدار بدهید:

```
PAYMENT_DRIVER=zarinpal
ZARINPAL_MERCHANT_ID=xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx
ZARINPAL_CURRENCY=IRR        # یا IRT برای تومان
ZARINPAL_SANDBOX=false       # برای تست true
PAYMENT_CALLBACK_URL=        # خالی بماند تا خودکار ساخته شود
```

- ترتیب کار: سفارش با مبلغ سمت سرور ساخته می‌شود ← انتقال به درگاه ← بازگشت به `?r=payment.callback` ← تأیید (verify) ← تغییر وضعیت به «پرداخت‌شده» و نمایش کد. اگر پرداخت لغو شود یا تأیید نشود، کارت پرداخت‌شده ثبت نمی‌شود.
- callback تکرارشدنی است: بار دوم یا رفرش صفحه، کارت دوم نمی‌سازد (کد ۱۰۱ زرین‌پال هم موفق حساب می‌شود).
- مبلغ ارسالی به درگاه همیشه از رکورد سفارش خوانده می‌شود، نه از پارامتر مرورگر.
- اعتبار کارت یک سال است و پرسنل از پنل «کارت‌های هدیه» آن را «استفاده‌شده» علامت می‌زند.
- `PAYMENT_DRIVER=fake` فقط برای تست است و هرگز پیش‌فرض نیست.

## امنیت و نکات مهم

### چک‌لیست امنیتی

- [ ] رمز عبور پیش‌فرض مدیر را تغییر دهید
- [ ] HTTPS را فعال کنید و `SESSION_SECURE=true` تنظیم کنید
- [ ] دسترسی مستقیم به فایل `.env` را مسدود کنید
- [ ] از کاربر دیتابیس اختصاصی با حداقل دسترسی استفاده کنید
- [ ] بکاپ روزانه تنظیم کنید
- [ ] PHP، Nginx/Apache و MySQL را به‌روز نگه دارید
- [ ] فایروال سرور را تنظیم کنید
- [ ] Fail2ban نصب کنید

### تنظیمات امنیتی Production

در فایل `.env`:
```env
APP_ENV=production
APP_DEBUG=false
SESSION_SECURE=true
```

---

## بکاپ و بازیابی

### بکاپ دستی

از داخل سامانه، به بخش «پشتیبان‌گیری» بروید یا دستور زیر اجرا کنید:
```bash
php bin/console backup:create
```

فایل‌های بکاپ در مسیر `public/storage/backups` ذخیره می‌شوند.

### بازیابی بکاپ

تغییرات جلالی ساختار یا فرمت تاریخ‌های دیتابیس را تغییر نداده‌اند؛ تاریخ‌های داخل بکاپ SQL باید میلادی باقی بمانند. ابتدا بکاپ قدیمی را **در محیط ایزوله/دیتابیس آزمایشی، نه روی دیتابیس اصلی** ریستور کنید و سپس بررسی فقط‌خواندنی را اجرا کنید:

```bash
DB_DATABASE=massage_restore_check php bin/console backup:check
```

این فرمان دیتابیس انتخاب‌شده را بررسی می‌کند؛ فایل SQL را وارد نمی‌کند و داده‌ای را تغییر نمی‌دهد. نام اتصال را با محیط آزمایشی تطبیق دهید. ستون‌های مفقود، نوع نامناسب تاریخ، تاریخ صفر/نامعتبر و سال‌های مشکوک ناشی از باگ قدیمی گزارش می‌شوند.

**پس از ریستور، `install`، `seed`، `demo:seed` یا `database/schema.sql` را اجرا نکنید؛ ممکن است حساب مدیر و تنظیمات بازنویسی شوند و دادهٔ نمونه اضافه شود.**

مراحل ایمن ریستور، محدودیت‌های این بررسی، نکتهٔ دستورات `USE` داخل dump و تفسیر کد خروج در [راهنمای بازیابی بکاپ قدیمی](docs/RESTORE.md) توضیح داده شده است.

### اگر `mysqldump` روی سرور کار نکرد

بعضی هاست‌ها کاربر MySQL با دسترسی محدود می‌دهند یا `mysqldump`/`exec` را می‌بندند.
بکاپ حالا در دو مرحله انجام می‌شود:

1. `mysqldump` با گزینه‌های `--single-transaction --quick --skip-lock-tables
   --no-tablespaces --set-gtid-purged=OFF` اجرا می‌شود تا محدودیت‌های رایج
   (نداشتن `LOCK TABLES`، `PROCESS` یا `SUPER`) مانع نشوند.
2. اگر کلاینت در دسترس نباشد یا خطا بدهد، همان دیتابیس با PDO و
   `SHOW CREATE TABLE` + `INSERT`های دسته‌ای دامپ می‌شود. پیام موفقیت پنل
   می‌گوید کدام روش استفاده شده است.

اگر هر دو روش شکست بخوردند، پیام خطا **علت هر دو** را نشان می‌دهد (کد خروج و
متن خطای `mysqldump`، به‌همراه خطای روش جایگزین) تا سرور قابل تشخیص باشد.
تست `python3 tests/backup-fallback.py` عمداً `PATH` را خالی می‌کند تا مسیر
جایگزین را بسنجد و فایل ساخته‌شده را واقعاً ریستور می‌کند.

### بکاپ خودکار

با تنظیم Cron Jobs که در بالا توضیح داده شد، بکاپ خودکار هر روز ساعت ۲ صبح انجام می‌شود.

### اگر بکاپ قدیمی خطای ۱۰۶۴ داد

اگر ابتدای فایل بکاپ خطی مثل زیر باشد، آن فایل با نسخهٔ قدیمی سامانه ساخته شده و
خط اولش SQL نیست (هشدار خود `mysqldump` داخل فایل نوشته شده است):

```
mysqldump: [Warning] Using a password on the command line interface can be insecure.
```

این خط را حذف کنید و بعد ریستور کنید:

```bash
sed -i '/^mysqldump:/d' backup-YYYYMMDD-HHMMSS.sql
mysql --default-character-set=utf8mb4 -u root -p DBNAME < backup-YYYYMMDD-HHMMSS.sql
```

پس از `git pull` این مشکل دیگر رخ نمی‌دهد؛ بکاپ‌های جدید مستقیماً قابل ریستورند.
تست `python3 tests/backup-dump.py` یک چرخهٔ کامل بکاپ و ریستور را روی دیتابیس
موقت بررسی می‌کند.

### امنیت فایل‌های بکاپ

فایل بکاپ همهٔ اطلاعات مشتریان و هش کاربران را دارد و نام فایل قابل حدس است
(تاریخ و ساعت). پوشهٔ `public/storage/` هرگز نباید از اینترنت قابل دانلود باشد:

- **Apache:** فایل `public/storage/.htaccess` این مسیر را می‌بندد (پس از `git pull` فعال است).
- **nginx:** این بلوک را به کانفیگ اضافه کنید: `location ^~ /storage/ { deny all; }`
- **توصیهٔ بهتر:** بکاپ را بیرون از وبروت نگه دارید. `BACKUP_PATH` مسیر مطلق را هم می‌پذیرد:
  ```env
  BACKUP_PATH=/var/backups/massage
  ```

با `curl -I http://your-domain/storage/backups/<file>.sql` بررسی کنید که پاسخ ۴۰۳ یا ۴۰۴ باشد، نه ۲۰۰.

---

## اطلاعات فنی

### ویژگی‌های سامانه

- مدیریت مشتریان با CRM پیشرفته
- نوبت‌دهی آنلاین
- مدیریت مالی و حقوق درمانگران
- گزارش‌های متنوع و نمودارها
- پشتیبانی از تاریخ شمسی
- رابط کاربری فارسی و RTL
- تم روشن و تاریک
- مدیریت شعب (آماده برای چند شعبه)

### نقش‌های کاربری

| نقش | دسترسی |
|------|--------|
| مدیر کل | دسترسی کامل به همه بخش‌ها |
| مدیر | مدیریت عملیاتی مرکز |
| پذیرش | نوبت‌دهی و پذیرش مشتری |
| درمانگر | مشاهده نوبت‌ها و جلسات خود |
| حسابدار | مدیریت مالی و گزارش‌ها |

---

## پشتیبانی

در صورت بروز مشکل:
1. فایل لاگ سرور را بررسی کنید
2. از دستورات عیب‌یابی بالا استفاده کنید
3. مطمئن شوید تمام پیش‌نیازها نصب شده‌اند

---

**موفق باشید! 🎉**
