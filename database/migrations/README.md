# راهنمای مدیریت Migrationهای دیتابیس فامو

از این به بعد **هیچ تغییر اسکیمایی نباید دستی روی دیتابیس سرور اجرا شود**. تمام تغییرات دیتابیس فقط از طریق فایل‌های SQL این پوشه و اسکریپت `scripts/migrate.php` اعمال می‌شوند.

## ۱. ساختن migration جدید
1. قبل از ساختن فایل جدید، آخرین شماره را ببینید (`ls database/migrations/`).
2. فایل را با پیشوند عددی سه‌رقمی **یکتا** و نام توصیفی بسازید:
   ```text
   037_short_descriptive_name.sql
   ```
   - هیچ‌وقت پیشوند تکراری نسازید (مثل وضعیت تاریخی `025_electronic_answer_sheets.sql` و `025_instructors_is_active_and_timestamps.sql`).
3. فایل را طوری بنویسید که تا جای ممکن ایمن و خوانا باشد:
   - برای جدول جدید از `CREATE TABLE IF NOT EXISTS` استفاده کنید.
   - برای `ALTER TABLE`های چندبخشی، بهتر است هر `ADD COLUMN` / `ADD KEY` یک دستور جدا باشد تا اگر خطایی رخ داد، تشخیص و اصلاح آن ساده‌تر باشد.
   - برای `UPDATE`های داده، شرط `WHERE` بگذارید (مثل `WHERE col IS NULL`) تا اجرای دوباره باعث بازنویسی اشتباه نشود.
   - پایین فایل، دستور برگشت دستی (`-- DOWN`) را به‌صورت کامنت بنویسید.
4. حتماً قبل از دیپلوی، migration جدید را روی محیط لوکال (که از دامپ تازه‌ی سرور ساخته شده) تست کنید و اجرای دوم `php scripts/migrate.php` را هم بررسی کنید (`No pending migrations.`).

## ۲. ویرایش نکردن فایل‌های اعمال‌شده
- **هرگز** فایلی را که قبلاً روی سرور اجرا و در جدول `migrations` ثبت شده است ویرایش، تغییر نام یا حذف نکنید.
- `Migrator` فقط نام فایل را چک می‌کند (نه محتوا یا checksum آن را)؛ بنابراین ویرایش فایل اعمال‌شده روی سرور اجرا نمی‌شود، اما محیط‌های جدید و قدیم را ناهماهنگ می‌کند.
- اگر لازم است ستون، ایندکس یا فرمول قبلی تغییر کند، همیشه یک **migration جدید** با شماره‌ی بعدی بسازید.

## ۳. دستورهای اصلی
```bash
# فقط نمایش وضعیت همه‌ی فایل‌ها (بدون هیچ تغییری در دیتابیس)
php scripts/migrate.php --status

# فقط نمایش فایل‌های اعمال‌نشده‌ای که قرار است اجرا شوند (بدون هیچ تغییری)
php scripts/migrate.php --dry-run

# اجرای migrationهای باقی‌مانده
php scripts/migrate.php
```

### هماهنگ‌سازی یک‌باره‌ی دیتابیس قدیمی (baseline)
برای دیتابیس‌هایی که migrationهای `023` تا `033` (به‌جز `025_instructors_is_active_and_timestamps.sql`) قبلاً دستی رویشان اجرا شده‌اند:
```bash
# اول فقط بررسی اسکیما بدون نوشتن در دیتابیس
php scripts/baseline_migrations.php --dry-run

# سپس ثبت موارد تأییدشده در جدول migrations (در صورت هرگونه نقص، با خطا متوقف می‌شود)
php scripts/baseline_migrations.php
```
اجرای دوباره‌ی آن بی‌ضرر است (`INSERT IGNORE`).

## ۴. ترتیب استاندارد دیپلوی روی سرور
می‌توانید از اسکریپت آماده‌ی [`scripts/deploy_migrate.sh`](../../scripts/deploy_migrate.sh) استفاده کنید:
1. **بکاپ کامل دیتابیس** با `mysqldump --single-transaction --routines --triggers --hex-blob` و فشرده‌سازی + تست سلامت `gzip -t` (اگر بکاپ ناموفق باشد، اسکریپت بلافاصله متوقف می‌شود).
2. *(فقط بار اول روی سرور)* اجرای `baseline_migrations.php --dry-run` و سپس `baseline_migrations.php` با `RUN_BASELINE=1`.
3. نمایش `php scripts/migrate.php --status` و بررسی دستی فهرست فایل‌های در صف.
4. **تأیید دستی اپراتور** (تایپ دقیق `APPLY`).
5. اجرای `php scripts/migrate.php`.
6. بررسی مجدد `php scripts/migrate.php --status` (باید `Pending: 0` باشد) و تست سریع سلامت API (`/api/v1/health`).

### راه برگشت از بکاپ (Rollback)
در صورت بروز خطا:
```bash
gunzip -c "<BACKUP_FILE.sql.gz>" | docker exec -i -e MYSQL_PWD="<DB_PASSWORD>" db mysql -u<DB_USER> --default-character-set=utf8mb4 <DB_NAME>
```
سپس `php scripts/migrate.php --status` را بررسی کنید و سرویس‌ها را بالا بیاورید.
