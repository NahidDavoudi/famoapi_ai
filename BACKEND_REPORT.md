# گزارش واقعیت بک‌اند برای طراحی پنل «مدیر داخلی» و «مدرس»

> **دامنه و محدودیت این تحلیل:** این گزارش صرفاً بر اساس مطالعه‌ی خواندنی کد منبع، فایل‌های مایگریشن (`database/migrations/*`) و `openapi.yaml` تهیه شده است. هیچ فایلی تغییر داده نشده و هیچ کوئری یا مایگریشنی اجرا نشده است. وضعیت دیتای زنده، ایندکس‌ها، قیدها یا تریگرهایی که ممکن است خارج از مایگریشن‌ها به‌صورت دستی روی دیتابیس پروداکشن اعمال شده باشند، **نامطمئن** است.

---

## ۱. دیتابیس (بر اساس مایگریشن‌ها و اسکیمای واقعی)

### ۱.۱. نمای کلی قیدهای خارجی (Foreign Keys) و تریگرها
- در مایگریشن‌های `001` تا `016` **هیچ قید `FOREIGN KEY` واقعی** تعریف نشده است؛ برخی ایندکس‌ها صرفاً نام‌گذاری `fk_*` دارند اما از نوع `KEY` معمولی هستند (مثلاً `database/migrations/004_attendance_and_tutoring.sql:27-29,64-66`).
- قیدهای `FOREIGN KEY` واقعی تنها از مایگریشن `017` به بعد (`017`, `018`, `020`, `022`) وجود دارند (`database/migrations/017_question_bank.sql:92,110`، `018_exam_sessions.sql:48,50,76,78,80,98,121,123,137,139,141,153,155`، `020_curriculum_subject_equivalences.sql:20`، `022_tuition_management.sql:30,53,56`).
- هیچ **تریگر** دیتابیسی برای همگام‌سازی `users` با جداول نقش‌دار در مایگریشن‌ها وجود ندارد؛ تنها تریگرهای موجود در کل مایگریشن‌ها برای جلوگیری از `UPDATE`/`DELETE` روی `tuition_payments` و `tuition_audit_log` هستند (`database/migrations/022_tuition_management.sql:82-101`).

---

### ۱.۲. ساختار دقیق جداول

#### ۱) `users`
- **منبع:** `database/migrations/001_core_identity_and_users.sql:86-104` و تغییرات `database/migrations/014_admin_totp_2fa.sql:6-16`.
- **ستون‌ها و نوع‌ها:**
  - `id` `INT NOT NULL AUTO_INCREMENT` (PK)
  - `full_name` `VARCHAR(255) DEFAULT NULL`
  - `username` `VARCHAR(100) NOT NULL`
  - `phone` `VARCHAR(20) DEFAULT NULL`
  - `email` `VARCHAR(255) DEFAULT NULL`
  - `password_hash` `VARCHAR(255) NOT NULL`
  - `totp_secret` `TEXT NULL` (`014_admin_totp_2fa.sql:7`)
  - `totp_enabled` `TINYINT(1) NOT NULL DEFAULT 0` (`014_admin_totp_2fa.sql:10`)
  - `totp_last_used_step` `BIGINT UNSIGNED NULL` (`014_admin_totp_2fa.sql:13`)
  - `recovery_codes` `TEXT NULL` (`014_admin_totp_2fa.sql:16`)
  - `role` `ENUM('admin','supporter','student','teacher') NOT NULL DEFAULT 'student'` (`001_core_identity_and_users.sql:93`)
  - `linked_id` `INT DEFAULT NULL` (`001_core_identity_and_users.sql:94`)
  - `is_active` `TINYINT(1) NOT NULL DEFAULT 1`
  - `created_at` `DATETIME DEFAULT CURRENT_TIMESTAMP`
  - `last_login` `DATETIME DEFAULT NULL`
  - `chat_id` `VARCHAR(256) DEFAULT NULL`
  - `supporter_id` `INT DEFAULT NULL`
- **کلیدها و ایندکس‌ها:**
  - `PRIMARY KEY (id)` (`001:100`)
  - `UNIQUE KEY chat_id (chat_id)` (`001:101`)
  - `KEY idx_users_id (id)` (`001:102`)
  - `KEY idx_users_phone (phone)` (`001:103`)
- **نکات کلیدی:**
  - روی `username` یا `phone` قید `UNIQUE` در مایگریشن وجود ندارد (یکتایی در لایه کد بررسی می‌شود).
  - روی `linked_id` و `supporter_id` **هیچ `FOREIGN KEY` و حتی ایندکسی** وجود ندارد.

#### ۲) `students`
- **منبع:** `database/migrations/001_core_identity_and_users.sql:71-84`.
- **ستون‌ها و نوع‌ها:** `id INT PK AI`, `name VARCHAR(255) NOT NULL`, `grade INT NOT NULL`, `field VARCHAR(50) DEFAULT NULL`, `chat_id BIGINT DEFAULT NULL`, `phone VARCHAR(15) DEFAULT NULL`, `national_id VARCHAR(10) DEFAULT NULL`, `is_active TINYINT(1) NOT NULL DEFAULT 1`, `created_at DATETIME DEFAULT CURRENT_TIMESTAMP`, `supporter_id VARCHAR(256) DEFAULT NULL` (توجه: رشته‌ای است نه `INT`!).
- **کلیدها و ایندکس‌ها:** `PRIMARY KEY (id)`, `KEY idx_students_supporter (supporter_id)` (`001:82-83`).
- **FK / `user_id`:** ستون `user_id` **ندارد** و هیچ `FOREIGN KEY` **ندارد**.

#### ۳) `supporters` (و جدول مکمل `supporter_scopes`)
- **منبع:** `database/migrations/001_core_identity_and_users.sql:19-44` و `database/migrations/010_supporter_description.sql:6-7`.
- **ستون‌ها و نوع‌ها (`supporters`):** `id INT PK AI`, `name VARCHAR(255) NOT NULL`, `grade INT NOT NULL DEFAULT 12`, `field VARCHAR(50) NOT NULL DEFAULT ''`, `phone VARCHAR(15) DEFAULT NULL`, `chat_id BIGINT DEFAULT NULL`, `avatar VARCHAR(255) DEFAULT NULL`, `description TEXT DEFAULT NULL` (`010:7`), `is_active TINYINT(1) NOT NULL DEFAULT 1`, `admin_id INT DEFAULT NULL`, `created_at DATETIME DEFAULT CURRENT_TIMESTAMP`.
- **کلیدها و ایندکس‌ها:** `PRIMARY KEY (id)`, `KEY idx_supporters_is_active (is_active)` (`001:31-32`).
- **FK / `user_id`:** ستون `user_id` **ندارد**؛ نه به `users` و نه روی `admin_id` هیچ `FOREIGN KEY` **ندارد**.
- **جدول مکمل `supporter_scopes`** (`001:35-44`): `id`, `supporter_id INT`, `field VARCHAR(50)`, `grade INT`, `created_at` با `UNIQUE KEY uq_supporter_scope (supporter_id, field, grade)` و `KEY idx_scope_field_grade (field, grade)` (بدون FK).

#### ۴) `admins` (برای تکمیل نقش‌ها)
- **منبع:** `database/migrations/001_core_identity_and_users.sql:6-17`.
- **ستون‌ها و نوع‌ها:** `id INT PK AI`, `name VARCHAR(255) NOT NULL`, `phone VARCHAR(20) DEFAULT NULL`, `chat_id BIGINT DEFAULT NULL`, `is_active TINYINT(1) NOT NULL DEFAULT 1`, `created_at`, `updated_at`.
- **ایندکس‌ها:** `PRIMARY KEY (id)`, `KEY idx_admins_phone (phone)`, `KEY idx_admins_chat_id (chat_id)`. بدون `user_id` و بدون FK.

#### ۵) جدول مدرس‌ها: `instructors` (جدول `teachers` وجود ندارد)
- **منبع:** `database/migrations/001_core_identity_and_users.sql:46-59` (و مکمل `instructor_social_links` در `001:61-69`).
- **نام واقعی جدول:** `instructors` (هیچ جدولی با نام `teachers` در مایگریشن‌ها یا کد وجود ندارد).
- **ستون‌ها و نوع‌ها:** `id INT PK AI`, `name VARCHAR(255) NOT NULL`, `title VARCHAR(255) NOT NULL`, `description TEXT DEFAULT NULL`, `image_url TEXT DEFAULT NULL`, `initial_letter VARCHAR(10) DEFAULT NULL`, `display_order INT DEFAULT 0`, `is_active TINYINT(1) NOT NULL DEFAULT 1`, `created_at DATETIME DEFAULT CURRENT_TIMESTAMP`, `updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`.
- **ایندکس‌ها:** `PRIMARY KEY (id)`, `KEY idx_instructors_id (id)` (`001:57-58`).
- **آیا ستون `user_id` دارد؟** **خیر** (حتی ستون `phone` هم ندارد). هیچ `FOREIGN KEY` ندارد.
- **`users.linked_id` برای نقش `teacher` به چه جدولی اشاره می‌کند؟** دقیقاً به **`instructors.id`**. مدارک در کد:
  - `app/Modules/Auth/AuthService.php:59-66` (در زمان ساخت payload JWT، اگر `role === 'teacher'` باشد، `instructor_id = linked_id` قرار می‌گیرد).
  - `app/Modules/Auth/AuthService.php:981-984` (هنگام `updateProfile` برای `role === 'teacher'` جدول `instructors` با `WHERE id = :id` آپدیت می‌شود).
  - `app/Modules/Tutoring/TutoringService.php:180-182,269-271` (در صورت نبود claim، `linked_id` کاربر با `role === 'teacher'` به‌عنوان `instructor_id` خوانده می‌شود).
  - `app/Modules/Exams/ExamResult.php:270,306,490` (`LEFT JOIN instructors i ON u.role = 'teacher' AND u.linked_id = i.id`).
  - `app/Modules/ActivityLogs/ActivityLog.php:126-127` (`SELECT name FROM instructors WHERE id = :id`).

#### ۶) `daily_attendance` (جدول `attendance` به این نام وجود ندارد)
- **منبع:** `database/migrations/004_attendance_and_tutoring.sql:6-30` (و `database/mysql_upgrade_from_dump.sql:14` برای upgrade).
- **ستون‌ها و نوع‌ها:**
  - `id` `BIGINT UNSIGNED NOT NULL AUTO_INCREMENT` (PK)
  - `attendance_date` `DATE NOT NULL`
  - `student_id` `INT DEFAULT NULL` (`NULL` برای مهمان)
  - `guest_name` `VARCHAR(255) DEFAULT NULL`
  - `field` `VARCHAR(50) DEFAULT NULL`
  - `status` `ENUM('present','absent','excused') NOT NULL DEFAULT 'present'`
  - `arrived_at` `DATETIME DEFAULT NULL`
  - `exam_started_at` `DATETIME DEFAULT NULL`
  - `exam_ended_at` `DATETIME DEFAULT NULL`
  - `departed_at` `DATETIME DEFAULT NULL`
  - `removed_at` `DATETIME DEFAULT NULL`
  - `removed_by` `INT DEFAULT NULL`
  - `created_by` `INT DEFAULT NULL`
  - `client_uuid` `CHAR(36) DEFAULT NULL`
  - `created_at` `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
  - `updated_at` `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- **کلیدها و ایندکس‌ها (`004:23-29`):**
  - `PRIMARY KEY (id)`
  - `UNIQUE KEY uq_att_student_day (attendance_date, student_id)`
  - `UNIQUE KEY uq_att_client_uuid (client_uuid)`
  - `KEY idx_att_day_field (attendance_date, field)`
  - `KEY fk_att_student (student_id)` — **صرفاً ایندکس معمولی، نه `FOREIGN KEY` واقعی**
  - `KEY fk_att_removed_by (removed_by)` — **صرفاً ایندکس معمولی، نه `FOREIGN KEY` واقعی**
  - `KEY fk_att_created_by (created_by)` — **صرفاً ایندکس معمولی، نه `FOREIGN KEY` واقعی**

#### ۷) `tutoring_classrooms` (و جدول مکمل `tutoring_classroom_audit_logs`)
- **منبع:** `database/migrations/004_attendance_and_tutoring.sql:32-41`.
- **ستون‌ها و نوع‌ها:** `id INT PK AI`, `name VARCHAR(100) NOT NULL`, `instructor_id INT NOT NULL`, `sort_order INT NOT NULL DEFAULT 0`, `is_active TINYINT(1) NOT NULL DEFAULT 1`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`.
- **کلیدها و ایندکس‌ها:** `PRIMARY KEY (id)`, `UNIQUE KEY uq_classroom_instructor (instructor_id)` (`004:39-40`).
- **FK:** هیچ `FOREIGN KEY` واقعی به `instructors` ندارد.
- **جدول مکمل `tutoring_classroom_audit_logs`** (`database/migrations/008_tutoring_classroom_audit_log.sql:6-21`): ستون‌های `id`, `classroom_id`, `instructor_id`, `actor_user_id`, `actor_role`, `actor_instructor_id`, `action`, `summary`, `before_json`, `after_json`, `diff_json`, `created_at`؛ بدون FK واقعی.

#### ۸) `tutoring_sessions`
- **منبع:** `database/migrations/004_attendance_and_tutoring.sql:43-67`.
- **ستون‌ها و نوع‌ها:**
  - `id` `BIGINT UNSIGNED NOT NULL AUTO_INCREMENT` (PK)
  - `session_date` `DATE NOT NULL`
  - `classroom_id` `INT NOT NULL`
  - `student_id` `INT NOT NULL`
  - `attendance_id` `BIGINT UNSIGNED DEFAULT NULL`
  - `entered_at` `DATETIME NOT NULL`
  - `ended_at` `DATETIME DEFAULT NULL`
  - `client_entered_at` `DATETIME DEFAULT NULL`
  - `entry_source` `ENUM('auto','manual') NOT NULL DEFAULT 'auto'`
  - `needs_review` `TINYINT(1) NOT NULL DEFAULT 0`
  - `created_by` `INT DEFAULT NULL`
  - `client_uuid` `CHAR(36) DEFAULT NULL`
  - `created_at`, `updated_at` `DATETIME NOT NULL`
  - `open_student_key` `INT GENERATED ALWAYS AS (IF(ended_at IS NULL, student_id, NULL)) VIRTUAL` (`004:58`)
- **کلیدها و ایندکس‌ها (`004:59-66`):**
  - `PRIMARY KEY (id)`
  - `UNIQUE KEY uq_sess_client_uuid (client_uuid)`
  - `UNIQUE KEY uq_sess_one_open_per_student (open_student_key)` (تضمین حداکثر یک جلسه باز برای هر دانش‌آموز در سطح دیتابیس)
  - `KEY idx_sess_day_class (session_date, classroom_id)`
  - `KEY idx_sess_class_open (classroom_id, ended_at)`
  - `KEY fk_sess_student (student_id)`, `KEY fk_sess_attendance (attendance_id)`, `KEY fk_sess_created_by (created_by)` — **همه صرفاً `KEY` معمولی هستند، نه `FOREIGN KEY` واقعی**.

#### ۹) وضعیت مدرس: `tutoring_teacher_status_log`
- **منبع:** `database/migrations/004_attendance_and_tutoring.sql:69-80`.
- **ستون‌ها و نوع‌ها:** `id BIGINT UNSIGNED PK AI`, `instructor_id INT NOT NULL`, `status ENUM('absent','ready','break') NOT NULL`, `status_date DATE NOT NULL`, `started_at DATETIME NOT NULL`, `ended_at DATETIME DEFAULT NULL`, `client_uuid CHAR(36) DEFAULT NULL`.
- **کلیدها و ایندکس‌ها:** `PRIMARY KEY (id)`, `UNIQUE KEY uq_status_client_uuid (client_uuid)`, `KEY idx_status_teacher_day (instructor_id, status_date, ended_at)` (`004:77-79`). بدون FK واقعی.

#### ۱۰) آزمون‌ها: `exam_results` (جدول `exams` وجود ندارد)
- **منبع:** `database/migrations/002_academic_and_planner.sql:19-34` و تغییرات `database/migrations/018_exam_sessions.sql:127-141`.
- **ستون‌ها و نوع‌ها (وضعیت نهایی پس از مایگریشن 018):**
  - `id` `INT NOT NULL AUTO_INCREMENT` (PK)
  - `student_id` `INT NOT NULL`
  - `file_id` `INT DEFAULT NULL`
  - `exam_session_id` `BIGINT UNSIGNED DEFAULT NULL` (`018:129`)
  - `exam_session_topic_id` `BIGINT UNSIGNED DEFAULT NULL` (`018:130`)
  - `exam_date` `DATE NOT NULL`
  - `subject_id` `INT DEFAULT NULL` (`018:131`)
  - `topic_ids_json` `JSON DEFAULT NULL` (`018:132`)
  - `subject` `VARCHAR(128) NOT NULL` (`018:127`؛ قبلاً `VARCHAR(50)`)
  - `chapter` `VARCHAR(255) DEFAULT NULL` (`018:128`؛ قبلاً `VARCHAR(100)`)
  - `total_q` `INT NOT NULL`
  - `correct` `INT NOT NULL DEFAULT 0`
  - `wrong` `INT NOT NULL DEFAULT 0`
  - `skipped` `INT NOT NULL DEFAULT 0`
  - `percentage` `DECIMAL(5,2) GENERATED ALWAYS AS (ROUND(((correct / NULLIF(total_q, 0)) * 100), 2)) STORED` (`002:30`)
  - `created_at` `DATETIME DEFAULT CURRENT_TIMESTAMP`
- **کلیدها، ایندکس‌ها و FKها:**
  - `PRIMARY KEY (id)` (`002:32`)
  - `KEY idx_exam_results_student_date (student_id, exam_date)` (`002:33`)
  - `KEY idx_exam_results_session (exam_session_id)` (`018:134`)
  - `KEY idx_exam_results_subject_id (subject_id)` (`018:135`)
  - **FKهای واقعی (`018:136-141`):**
    - `fk_exam_results_session` → `exam_sessions(id) ON DELETE SET NULL`
    - `fk_exam_results_session_topic` → `exam_session_topics(id) ON DELETE SET NULL`
    - `fk_exam_results_subject` → `curriculum_nodes(id) ON DELETE SET NULL`
  - **توجه:** روی `student_id` هیچ `FOREIGN KEY` واقعی وجود ندارد.
- **جداول مکمل آزمون:** `exam_comments` (`database/migrations/006_exam_comments_and_share_links.sql:6-17`، بدون FK)، `exam_result_links` (`006:19-34`، بدون FK)، `exam_result_topics` (`018:144-156`، دارای FK واقعی به `exam_results(id)` و `curriculum_nodes(id)`).

#### ۱۱) `exam_sessions` (و جداول مکمل آن)
- **منبع:** `database/migrations/018_exam_sessions.sql:54-81`.
- **ستون‌ها و نوع‌ها:**
  - `id` `BIGINT UNSIGNED PK AI`
  - `student_id` `INT NOT NULL`
  - `shelf_id` `BIGINT UNSIGNED NOT NULL`
  - `exam_date` `DATE NOT NULL`
  - `shelf_name_snapshot` `VARCHAR(255) NOT NULL DEFAULT ''`
  - `shelf_account_snapshot` `VARCHAR(32) NOT NULL`
  - `total_questions` `INT UNSIGNED NOT NULL DEFAULT 0`
  - `skipped_descriptive` `INT UNSIGNED NOT NULL DEFAULT 0`
  - `missing_question_count` `INT UNSIGNED NOT NULL DEFAULT 0`
  - `is_incomplete` `TINYINT(1) NOT NULL DEFAULT 0`
  - `has_unclassified_topics` `TINYINT(1) NOT NULL DEFAULT 0`
  - `warnings_json` `JSON DEFAULT NULL`
  - `created_by_user_id` `INT DEFAULT NULL`
  - `created_at`, `updated_at` `DATETIME NOT NULL`
- **کلیدها، ایندکس‌ها و FKهای واقعی (`018:70-80`):**
  - `PRIMARY KEY (id)`
  - `UNIQUE KEY uq_exam_sessions_student_shelf_date (student_id, shelf_id, exam_date)`
  - `KEY idx_exam_sessions_student_date (student_id, exam_date)`
  - `KEY idx_exam_sessions_shelf (shelf_id)`
  - `KEY idx_exam_sessions_created_at (created_at)`
  - `CONSTRAINT fk_exam_sessions_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE`
  - `CONSTRAINT fk_exam_sessions_shelf FOREIGN KEY (shelf_id) REFERENCES lernito_shelves (id) ON DELETE RESTRICT`
  - `CONSTRAINT fk_exam_sessions_created_by FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL`
- **جداول مکمل:** `exam_session_questions` (`018:84-99`، FK به `exam_sessions`), `exam_session_topics` (`018:102-124` + `database/migrations/021_exam_session_topics_merged_sources.sql:5-6`، FK به `exam_sessions` و `curriculum_nodes`).

---

### ۱.۳. رابطه‌ی دقیق `users` با هر جدول نقش‌دار و وضعیت سینک در کد

در هیچ‌یک از چهار جدول نقش‌دار (`admins`, `supporters`, `students`, `instructors`) کلید خارجی به `users` (یا از `users.linked_id` به آن‌ها) وجود **ندارد**؛ اتصال صرفاً منطقی از طریق زوج `(users.role, users.linked_id)` در کد PHP برقرار است:

1. **`students` (`role = 'student'`):**
   - **نوع رابطه:** ستون عددی بدون قید `users.linked_id = students.id`.
   - **سینک در کد (بدون تریگر):**
     - ایجاد: `StudentService::create()` (`app/Modules/Students/StudentService.php:52-65` — اگر شماره `09000000000` باشد اکانت `users` نمی‌سازد)، `StudentService::createUserAccount()` (`StudentService.php:143-155`)، و خودثبت‌نامی `AuthService::createStudentAccount()` (`app/Modules/Auth/AuthService.php:167-191`).
     - ویرایش: `StudentService::update()` فقط تغییر `phone` را به `users.username` و `users.phone` سینک می‌کند (`StudentService.php:105-115` — **تغییر `name` را به `users.full_name` سینک نمی‌کند**). `StudentService::toggleStatus()` وضعیت `is_active` را سینک می‌کند (`StudentService.php:222-229`). در مسیر برعکس، `AuthService::updateProfile()` نام و شماره را به `students` سینک می‌کند (`AuthService.php:978-980`).
     - حذف: `Student::delete()` ردیف `users` را با `DELETE FROM users WHERE linked_id = :linked_id AND role = 'student'` حذف می‌کند (`app/Modules/Students/Student.php:214-215`).
2. **`supporters` (`role = 'supporter'`):**
   - **نوع رابطه:** ستون عددی بدون قید `users.linked_id = supporters.id`.
   - **سینک در کد (بدون تریگر):**
     - ایجاد: `SupporterService::create()` ردیف متناظر در `users` را با رمز پیش‌فرض `'1234'` می‌سازد (`app/Modules/Supporters/SupporterService.php:132-143`).
     - ویرایش: `SupporterService::update()` فیلدهای `full_name`، `username/phone`، `password_hash` و `is_active` را در `users` سینک می‌کند (`SupporterService.php:246-289`). در جهت معکوس، `AuthService::updateProfile()` نام و شماره را به `supporters` سینک می‌کند (`AuthService.php:975-977`).
     - حذف: `Supporter::delete()` ردیف `users` را با `DELETE FROM users WHERE linked_id = :linked_id AND role = 'supporter'` حذف می‌کند (`app/Modules/Supporters/Supporter.php:402-403`).
3. **`instructors` (`role = 'teacher'`):**
   - **نوع رابطه:** ستون عددی بدون قید `users.linked_id = instructors.id`.
   - **سینک در کد — شکاف حیاتی:**
     - `InstructorService` (`app/Modules/Instructors/InstructorService.php:26-112`) و `Instructor` (`app/Modules/Instructors/Instructor.php:35-77`) **هیچ‌گونه سینکی با جدول `users` ندارند**! ساخت، ویرایش یا حذف یک استاد در `instructors` هیچ ردیفی در `users` ایجاد/ویرایش/حذف نمی‌کند.
     - در کل API و CLI (`nad` و `scripts/*`) **هیچ endpoint یا دستور CLI برای ساخت حساب کاربری با `role = 'teacher'`** وجود ندارد (تنها ردیف‌های `users` با نقش `teacher` احتمالاً مستقیماً در دیتابیس درج شده‌اند — وضعیت واقعی پروداکشن **نامطمئن**).
     - تنها سینک موجود یک‌طرفه و معکوس است: `AuthService::updateProfile()` فقط `name` را به `instructors.name` می‌نویسد (`app/Modules/Auth/AuthService.php:981-984`).
4. **`admins` (`role = 'admin'`):**
   - **نوع رابطه:** ستون عددی بدون قید `users.linked_id = admins.id` (اختیاری؛ `Admin::findById()` در `app/Modules/Admins/Admin.php:13-31` ابتدا `admins` و سپس `users WHERE role='admin'` را چک می‌کند).
   - **سینک در کد:** هیچ endpoint مدیریت CRUD برای `admins` وجود ندارد؛ تنها `AuthService::updateProfile()` در صورت `linked_id > 0` فیلدهای `name` و `phone` را در `admins` آپدیت می‌کند (`app/Modules/Auth/AuthService.php:972-974`).

---

### ۱.۴. مقادیر مجاز `users.role` و نقاط بررسی آن
- **در دیتابیس:** از نوع **`ENUM('admin','supporter','student','teacher') NOT NULL DEFAULT 'student'`** (`database/migrations/001_core_identity_and_users.sql:93` و `database/mysql_upgrade_from_dump.sql:18`).
- **نقاط بررسی در کد PHP:**
  - `User::VALID_ROLES = ['admin', 'supporter', 'student', 'teacher']` و چک صریح هنگام `User::create()` (`app/Modules/Auth/User.php:10,120-124`). همچنین `role` در `ALLOWED_UPDATE_COLUMNS` نیست (`app/Modules/Auth/User.php:28-43`) بنابراین با `User::update()` قابل تغییر نیست.
  - `Authorization::ROLE_RULES` (`app/Core/Authorization.php:13-34,65`).
  - بررسی‌های شرطی نقش در: `AuthService.php:52,61,237,241,274,344,360,916,972-984`، `AuthController.php:93,227`، `TutoringService.php:178,180,199,248,269`، `ActivityLog.php:126,252,774,887,978`، `RateLimitMiddleware.php:152`.
- **نکته‌ی طراحی مهم:** هیچ نقشی با عنوان `internal_manager` / `manager` / «مدیر داخلی» در دیتابیس یا کد وجود **ندارد**؛ نقش‌های موجود صرفاً همان ۴ نقش `admin`, `supporter`, `student`, `teacher` هستند.

---

## ۲. نقش‌ها و دسترسی

### ۲.۱. مکانیزم احراز هویت (JWT و کوکی)
- **نوع توکن و الگوریتم:** JWT با امضای `HS256` (`app/Core/Auth.php:10,39`) و کلید `$_ENV['JWT_SECRET']` (`app/Core/Auth.php:14,44`).
- **انقضا (TTL):** پیش‌فرض **`86400` ثانیه (۲۴ ساعت)** قابل تنظیم با `JWT_TTL` (`app/Core/Auth.php:18` و `app/Core/AuthCookie.php:149`).
- **Claims داخل JWT (`app/Core/Auth.php:23-37`):**
  - `jti` (شناسه یکتا برای blacklist در Redis هنگام logout)
  - `typ` (مقدار پیش‌فرض `'access'`)
  - `sub` (`users.id`)
  - `role` (`admin` | `supporter` | `student` | `teacher`)
  - `student_id` (`int|null`؛ برابر `linked_id` برای `student`)
  - `instructor_id` (`int|null`؛ برابر `linked_id` برای `teacher` طبق `AuthService.php:59-66`)
  - `two_fa_verified` (`bool`؛ برای `admin` اجباری است که `true` باشد)
  - `iat` و `exp`
  - `amr` (آرایه اختیاری روش احراز هویت)
- **محل خواندن توکن در درخواست (`app/Modules/Auth/AuthMiddleware.php:20-27`):**
  1. اولویت اول: هدر `Authorization: Bearer <token>`.
  2. اولویت دوم (Fallback): کوکی `famo_jwt` (نام قابل تغییر با `JWT_COOKIE_NAME` در `app/Core/AuthCookie.php:10-18`).
- **چک‌های تکمیلی در `AuthMiddleware`:**
  - بررسی ابطال توکن در Redis (`JwtRevocation::isRevoked()` در `AuthMiddleware.php:35`).
  - رد کردن درخواست ادمین بدون `two_fa_verified === true` با 401 (`AuthMiddleware.php:39-41`) و مجدداً در `Authorization` با 403 (`app/Core/Authorization.php:81-95`).
  - بررسی فعال بودن حساب از دیتابیس (`users.is_active === 0` → 401 در `AuthMiddleware.php:43-52`).
- **آیا کوکی `HttpOnly` روی `.famoacademy.ir` پیاده‌سازی شده است؟**
  - **بله، کاملاً پیاده‌سازی شده است** (`app/Core/AuthCookie.php:147-205`):
    - پرچم `HttpOnly` همیشه ست می‌شود (`AuthCookie.php:201`).
    - اگر `JWT_COOKIE_DOMAIN` خالی باشد و هاست درخواست با `/(^|\.)famoacademy\.ir$/i` مطابقت کند، به‌صورت خودکار **`Domain=.famoacademy.ir`** ست می‌شود (`AuthCookie.php:164-171`).
    - `Path=/`، `Expires` و `Max-Age=$ttl` (`AuthCookie.php:162`)، `Secure` (`AuthCookie.php:189-199`) و `SameSite=Lax` (یا `None` در درخواست cross-site، `AuthCookie.php:173-187,202`).
    - این کوکی در مسیرهای `login`, `verify-2fa`, `register`, `change-password` صادر (`app/Modules/Auth/AuthController.php:125,260,621,734`) و در `logout` پاک می‌شود (`AuthController.php:669`).
    - اگر کلاینت هدر `X-Auth-Mode: cookie` بفرستد، فیلد `token` از بدنه JSON حذف شده و احراز هویت صرفاً از طریق کوکی `HttpOnly` انجام می‌شود (`AuthController.php:114-117,248-251,610-613,722-725`).

---

### ۲.۲. تمام میدل‌ویرها و گاردهای نقش در سیستم

| میدل‌ویر / گارد | محل تعریف | نقش‌ها / شرط مجاز |
|---|---|---|
| `AuthMiddleware` | `app/Modules/Auth/AuthMiddleware.php:16-85` | هر JWT معتبر و غیرباطل و فعال (+ `two_fa_verified=true` برای `admin`) |
| `Authorization('admin')` (`$requireAdmin`) | `app/Core/Authorization.php:14-17`, `routes/api.php:83` | `['admin']` |
| `Authorization('supporter')` (`$requireSupporter`) | `app/Core/Authorization.php:18-21`, `routes/api.php:84` | `['admin', 'supporter']` |
| `Authorization('teacher')` (`$requireTeacher`) | `app/Core/Authorization.php:22-25`, `routes/api.php:85` | `['admin', 'teacher']` |
| `Authorization('staff')` (`$requireStaff`) | `app/Core/Authorization.php:26-29`, `routes/api.php:86` | `['admin', 'supporter', 'teacher']` |
| `Authorization('student')` | `app/Core/Authorization.php:30-33` | `['admin', 'supporter', 'student']` (در `routes/api.php` نمونه‌سازی نشده است) |
| `ContentAccessMiddleware` | `app/Modules/Stats/ContentAccessMiddleware.php:17-40`, `routes/api.php:123` | فقط `user_id`های لیست‌شده در `ADMIN_CONTENT_READER_IDS` (سطح دوم روی `admin`) |
| `BotServiceMiddleware` | `app/Modules/Bot/BotServiceMiddleware.php:17-65` | هدر `X-Bot-Key` برابر `BOT_SERVICE_KEY` (+ `BOT_IP_ALLOWLIST` اختیاری) |
| `BotAuth` | `app/Modules/Bot/BotAuth.php:25-100` | هدرهای ربات (`X-Bot-Role` ∈ `student|supporter|admin` + حساب فعال متصل در تلگرام) |

---

### ۲.۳. ماتریس دسترسی روت‌های `attendance/*` و `tutoring/*`

منبع: `routes/api.php:455-474` (تمامی این روت‌ها دارای `AuthMiddleware` و `$authRateLimit` نیز هستند).

| متد و مسیر | میدل‌ویر نقش | نقش‌های مجاز | خط در `routes/api.php` |
|---|---|---|---|
| `GET /api/v1/attendance` | `$requireSupporter` | `admin`, `supporter` (**`teacher` مسدود**) | `456` |
| `GET /api/v1/attendance/print` | `$requireSupporter` | `admin`, `supporter` | `457` |
| `PUT /api/v1/attendance/entries` | `$requireSupporter` | `admin`, `supporter` | `458` |
| `PATCH /api/v1/attendance/{id}/times` | `$requireSupporter` | `admin`, `supporter` | `459` |
| `POST /api/v1/attendance/guests` | `$requireSupporter` | `admin`, `supporter` | `460` |
| `GET /api/v1/tutoring/me` | `$requireTeacher` | `admin`, `teacher` (**`supporter` مسدود**) | `463` |
| `PUT /api/v1/tutoring/status` | `$requireTeacher` | `admin`, `teacher` | `464` |
| `GET /api/v1/tutoring/students` | `$requireTeacher` | `admin`, `teacher` | `465` |
| `POST /api/v1/tutoring/sessions` | `$requireTeacher` | `admin`, `teacher` | `466` |
| `POST /api/v1/tutoring/sessions/{id}/end` | `$requireTeacher` | `admin`, `teacher` | `467` |
| `GET /api/v1/tutoring/board` | `$requireStaff` | `admin`, `supporter`, `teacher` | `468` |
| `GET /api/v1/tutoring/classrooms` | `$requireStaff` | `admin`, `supporter`, `teacher` | `469` |
| `POST /api/v1/tutoring/classrooms` | `$requireStaff` | `admin`, `supporter`, `teacher` ⚠️ | `470` |
| `GET /api/v1/tutoring/classrooms/audit-logs` | `$requireStaff` | `admin`, `supporter`, `teacher` | `471` |
| `GET /api/v1/tutoring/classrooms/{id}/audit-logs` | `$requireStaff` | `admin`, `supporter`, `teacher` | `472` |
| `PUT\|PATCH /api/v1/tutoring/classrooms/{id}` | `$requireStaff` | `admin`, `supporter`, `teacher` ⚠️ | `473` |
| `DELETE /api/v1/tutoring/classrooms/{id}` | `$requireStaff` | `admin`, `supporter`, `teacher` ⚠️ | `474` |

> ⚠️ **نکته‌ی مهم برای پنل مدرس و مدیر داخلی:** روت‌های ساخت، ویرایش و حذف ستون‌های کلاس (`POST/PUT/PATCH/DELETE /api/v1/tutoring/classrooms*`) به جای `$requireAdmin` پشت `$requireStaff` قرار دارند (`routes/api.php:470,473,474`)؛ یعنی در حال حاضر **حتی `teacher` و `supporter` هم از نظر بک‌اند اجازه‌ی ایجاد/تغییر/حذف هر کلاسی را دارند**.

---

### ۲.۴. شناسایی مدرس در `GET /tutoring/me` و فیلتر شاگردان در `GET /tutoring/students`

1. **`GET /api/v1/tutoring/me` (`app/Modules/Tutoring/TutoringService.php:19-36,197-282`):**
   - **برای نقش `teacher`:**
     - در `resolveInstructorId()` (`TutoringService.php:262-271`) ابتدا `instructor_id` از claim داخل JWT خوانده می‌شود؛ اگر خالی بود، ردیف کاربر از جدول `users` با `sub` واکشی شده و اگر `role === 'teacher'` و `linked_id > 0` باشد همان `linked_id` برگردانده می‌شود؛ در غیر این صورت `403 FORBIDDEN` (`TutoringService.php:281`).
     - سپس در `resolveClassroom()` (`TutoringService.php:234-238`) کلاس با `SELECT ... FROM tutoring_classrooms WHERE instructor_id = :instructor_id LIMIT 1` (`app/Modules/Tutoring/Tutoring.php:19-26`) پیدا می‌شود؛ اگر کلاسی نباشد `404 NOT_FOUND`.
   - **برای نقش `admin` (`TutoringService.php:201-232`):** به ترتیب از query paramهای `classroom_id`، سپس `instructor_id`، سپس `instructor_id` داخل JWT، و در نهایت اولین کلاس فعال (`Tutoring::firstActiveClassroom()`) استفاده می‌کند.
2. **`GET /api/v1/tutoring/students` (`app/Modules/Tutoring/TutoringController.php:74-83`, `TutoringService.php:54-57`, `Tutoring.php:526-551`):**
   - **آیا شاگردان در بک‌اند بر اساس کلاس مدرس یا حضور امروز فیلتر می‌شوند؟** **خیر، به هیچ وجه.**
   - کوئری دقیق در `app/Modules/Tutoring/Tutoring.php:528-535`:
     ```sql
     SELECT id, name, grade, field FROM students WHERE is_active = 1
     -- و در صورت وجود پارامتر q:
     AND (name LIKE :name_q OR phone LIKE :phone_q)
     ORDER BY name ASC, id ASC
     ```
   - هیچ `JOIN` با `tutoring_classrooms`، `daily_attendance` یا رشته‌ی مدرس وجود ندارد؛ تمام دانش‌آموزان فعال سیستم برگردانده می‌شوند.

---

### ۲.۵. Endpointهای بدون احراز هویت (عمومی)

منبع: `routes/api.php:154-203,504-509`.

- **سلامت سرویس:** `GET /health` (`routes/api.php:154`)، `GET /api/v1/health` (`155`).
- **ورود، ثبت‌نام، 2FA، بازیابی رمز و خروج:**
  - `POST /api/v1/auth/login` (`158`)
  - `POST /api/v1/auth/register` (`159`)
  - `POST /api/v1/auth/verify-2fa` (`160`)
  - `POST /api/v1/auth/2fa/resend` (`161`)
  - `POST /api/v1/auth/2fa/switch-channel` (`162`)
  - `POST /api/v1/auth/password/forgot` (`163`)
  - `POST /api/v1/auth/password/verify` (`166`)
  - `POST /api/v1/auth/password/reset` (`168`)
  - `POST /api/v1/auth/logout` (`174` — عمداً بدون `AuthMiddleware` تا کوکی‌های منقضی هم پاک شوند)
- **احراز هویت تلگرام (Login Widget):**
  - `POST /api/v1/auth/telegram/verify` (`177`)
  - `POST /api/v1/auth/telegram/register` (`178`)
  - `POST /api/v1/auth/telegram/link` (`179`)
  - `POST /api/v1/auth/telegram/verify-2fa` (`180`)
- **مسیرهای عمومی وب‌سایت (`/api/v1/public/*`):**
  - `GET /api/v1/public/courses` (`184`)
  - `GET /api/v1/public/instructors` (`185`)
  - `GET /api/v1/public/supporters` (`186`)
  - `GET /api/v1/public/blog/posts` (`187`)
  - `GET /api/v1/public/blog/posts/{slug}` (`188`)
  - `GET /api/v1/public/blog/categories` (`189`)
  - `GET /api/v1/public/blog/categories/{category}/posts` (`190`)
  - `GET /api/v1/public/admissions` (`191`)
  - `GET /api/v1/public/testimonials` (`192`)
  - `POST /api/v1/public/testimonials` (`198`)
  - `GET /api/v1/public/exam-results/{token}` (`202` — لینک عمومی اشتراک کارنامه)
- **CORS Preflight:** `OPTIONS /{routes:.+}` (`504-509`).
- *(یادآوری)* مسیرهای `/api/v1/bot/*` (`routes/api.php:331-385`) بدون JWT کاربر هستند، اما همگی پشت `BotServiceMiddleware` (احراز هویت با کلید سرویس `X-Bot-Key`) قرار دارند و دسته‌ی دوم آن‌ها علاوه بر آن پشت `BotAuth` هستند.

---

## ۳. منطق Tutoring و Attendance (تحلیل کد کامل)

### ۳.۱. رفتار دقیق `PUT /api/v1/attendance/entries` با `removed: true`
منبع: `app/Modules/Attendance/AttendanceService.php:51-79,126-133` و `app/Modules/Attendance/Attendance.php:76-139`.

1. **حذف فیزیکی یا برچسب نرم (Soft-Remove)؟**
   - رکورد **حذف فیزیکی نمی‌شود**؛ صرفاً ستون `removed_at` برابر زمان UTC فعلی (`IranDay::nowUtc()`) قرار می‌گیرد (`Attendance.php:85,97-105,113-124`).
   - ستون‌های `removed_by` و `created_by` در جدول وجود دارند (`004:18-19`) اما در کد `Attendance::upsertEntry()` **اصلاً نوشته نمی‌شوند** (همیشه `NULL` می‌مانند).
   - اگر هنگام ارسال `removed: true` فیلد `status` ارسال نشود، کد به‌طور پیش‌فرض `status = 'present'` را هم روی ردیف بازنویسی می‌کند (`Attendance.php:84,98`).
2. **پیامدها برای مهرهای زمانی (`arrived_at`, `exam_started_at`, `exam_ended_at`, `departed_at`):**
   - **پاک نمی‌شوند:** کوئری `UPDATE daily_attendance SET status = :status, removed_at = :removed_at, updated_at = :updated_at WHERE id = :id` (`Attendance.php:97-99`) هیچ‌یک از ۴ ستون زمانی را دستکاری نمی‌کند؛ تمام مهرهای زمانی قبلی روی رکورد در دیتابیس باقی می‌مانند.
   - **در لیست روزانه مخفی می‌شوند:** در `Attendance::listDay()` (`Attendance.php:30-33,54`) شرط `AND a.removed_at IS NULL` در `LEFT JOIN` وجود دارد؛ بنابراین برای دانش‌آموز، ردیف با `id: null` و ۴ مهر زمانی `null` برگردانده می‌شود و برای مهمان، ردیف کاملاً از خروجی حذف می‌شود.
   - **بازگشت خودکار مهرهای قبلی هنگام افزودن مجدد:** چون `findIdByDateStudent()` شرط `removed_at IS NULL` ندارد (`Attendance.php:94,234-243`), اگر همان روز دوباره `PUT /attendance/entries` با `removed: false` (یا بدون `removed`) فرستاده شود، همان رکورد قبلی با `removed_at = NULL` احیا می‌شود و **مهرهای زمانی قدیمی بدون پاک شدن دوباره نمایش داده می‌شوند**.
   - **امکان ویرایش زمان روی رکورد حذف‌شده:** در `PATCH /attendance/{id}/times`، متد `Attendance::setTime()` فقط وجود `id` را با `findIdByPk()` چک می‌کند (`Attendance.php:163,245-254`) و `removed_at IS NULL` را بررسی نمی‌کند؛ پس اگر کلاینت `id` قبلی را نگه داشته باشد، می‌تواند زمان‌های رکورد حذف‌شده را هم تغییر دهد.
   - **تأثیر روی `tutoring_sessions`:** در `Tutoring::findPresentAttendanceId()` (`app/Modules/Tutoring/Tutoring.php:797-809`) شرط `status = 'present' AND removed_at IS NULL` چک می‌شود؛ بنابراین رکورد حذف‌شده به جلسه‌ی جدید لینک نمی‌شود، اما `attendance_id` جلساتی که قبلاً باز شده‌اند تغییر نمی‌کند.

---

### ۳.۲. منطق `POST /api/v1/tutoring/sessions` و `POST /api/v1/tutoring/sessions/{id}/end`

#### الف) شروع جلسه: `POST /api/v1/tutoring/sessions`
منبع: `app/Modules/Tutoring/TutoringController.php:85-100`, `TutoringService.php:63-96`, `Tutoring.php:560-620`.
- **ورودی‌ها:**
  - `student_id` (`int`, اجباری، باید `> 0`؛ خطای `422` در `TutoringService.php:67-70` — نکته: وجود دانش‌آموز در جدول `students` قبل از INSERT چک نمی‌شود و FK هم وجود ندارد!).
  - `client_uuid` (`string|null`, اختیاری؛ کلید idempotency — اگر از قبل وجود داشته باشد همان جلسه با HTTP `200` برگردانده می‌شود و در حالت جدید `201`, `TutoringController.php:94`, `TutoringService.php:77-82`).
  - `entered_at` یا alias `started_at` (`string|null`, اختیاری؛ به UTC تبدیل می‌شود، پیش‌فرض `IranDay::nowUtc()` در `TutoringService.php:84`).
  - برای `admin` فقط: `classroom_id` یا `instructor_id` اختیاری برای انتخاب کلاس هدف (`TutoringService.php:201-216`).
- **مقادیر خودکار و قیدها:**
  - `session_date` برابر `IranDay::today()` (تاریخ تقویم تهران، `TutoringService.php:89`, `app/Modules/Bot/IranDay.php:29-32`).
  - `attendance_id`: در صورت وجود ردیف `daily_attendance` هم‌روز با `status = 'present' AND removed_at IS NULL` پر می‌شود، وگرنه `NULL` (`Tutoring.php:577,797-809`).
  - `entry_source` به صورت ثابت `'auto'` و `needs_review` به صورت ثابت `0` ثبت می‌شود (`Tutoring.php:587,594`). ستون `client_entered_at` در هیچ جای کد پر نمی‌شود (همیشه `NULL`).
  - `created_by` برابر `$user->sub` است (`TutoringService.php:91`).
  - **قید هم‌زمانی:** ایندکس `UNIQUE uq_sess_one_open_per_student (open_student_key)` (`004:58,61`) اجازه‌ی باز بودن هم‌زمان دو جلسه برای یک دانش‌آموز را نمی‌دهد و خطای `409 CONFLICT` برمی‌گرداند (`Tutoring.php:614-616`).
  - **نکته:** قیدی برای «حداکثر یک جلسه باز به ازای هر کلاس» در دیتابیس یا کد وجود **ندارد**! (در `board()` و `openSession()` فقط آخرین جلسه‌ی باز با `ORDER BY id DESC LIMIT 1` نمایش داده می‌شود — `Tutoring.php:703-708`).
- **وضعیت‌های ممکن:**
  - روی `tutoring_sessions` **ستون `status` وجود ندارد**؛ وضعیت جلسه صرفاً از روی `ended_at IS NULL` (باز) یا `ended_at IS NOT NULL` (بسته‌شده) تعیین می‌شود.
  - وضعیت‌های مدرس در جدول جداگانه‌ی `tutoring_teacher_status_log` و فقط مقادیر `ENUM('absent','ready','break')` (`004:72`, `TutoringService.php:13`) هستند که از طریق `PUT /api/v1/tutoring/status` تغییر می‌کنند.

#### ب) پایان جلسه: `POST /api/v1/tutoring/sessions/{id}/end`
منبع: `app/Modules/Tutoring/TutoringController.php:102-113`, `TutoringService.php:101-108`, `Tutoring.php:628-667`.
- **ورودی‌ها:** `{id}` در مسیر + بدنه اختیاری `ended_at` (`string|null`؛ پیش‌فرض `IranDay::nowUtc()`).
- **قیدها و دسترسی:**
  - برای `teacher`: فقط جلسه‌ی باز (`ended_at IS NULL`) متعلق به کلاسِ خودش (`classroom_id IN (SELECT id FROM tutoring_classrooms WHERE instructor_id = :instructor_id)`) قابل بستن است (`Tutoring.php:645-659`).
  - برای `admin`: می‌تواند هر جلسه‌ی باز را با `id` ببندد (`Tutoring.php:632-643`).
  - اگر جلسه وجود نداشته باشد، قبلاً بسته شده باشد، یا متعلق به کلاس مدرس دیگری باشد، `rowCount() === 0` شده و `404 NOT_FOUND` («جلسه یافت نشد») برمی‌گرداند (`Tutoring.php:662-664`).

---

### ۳.۳. پارامتر `since` در `GET /api/v1/tutoring/board`
منبع: `app/Modules/Tutoring/TutoringController.php:115-123`, `TutoringService.php:113-121,284-301`, `Tutoring.php:674-762`.

- **ورودی:** پارامتر کوئری اختیاری `since` (هر رشته تاریخ/زمان معتبر برای `DateTimeImmutable`؛ در `normalizeTime()` به UTC با فرمت `Y-m-d H:i:s` تبدیل می‌شود؛ اگر نامعتبر باشد `422`).
- **چه چیزی برمی‌گرداند؟**
  - ابتدا تمام کلاس‌های فعال (`c.is_active = 1`) همراه با آخرین وضعیت بازِ امروز مدرس (`status`, `status_since` از `tutoring_teacher_status_log` با `status_date = IranDay::today() AND ended_at IS NULL`) و آخرین جلسه‌ی بازِ کلاس (`session_id`, `entered_at`, اطلاعات `student` از `tutoring_sessions` با `ended_at IS NULL`) واکشی می‌شوند (`Tutoring.php:679-714`).
  - سپس برای هر کلاس، بزرگ‌ترین زمان بین `status_since` و `entered_at` محاسبه می‌شود (`$activity = self::laterTimestamp($row['status_since'], $row['entered_at'])` در `Tutoring.php:718`).
  - اگر `since` ارسال شده باشد، **فقط کلاس‌هایی برگردانده می‌شوند که `$activity !== null && $activity >= $since` باشد** (`Tutoring.php:719-721`).
- **ترتیب خروجی:** همیشه ثابت است: `ORDER BY c.sort_order ASC, c.id ASC` (`Tutoring.php:711`) — نه بر اساس زمان تغییر.
- **محدودیت مهم برای Polling با `since`:** چون در کوئری فقط `s2.ended_at IS NULL` دیده می‌شود، **اگر یک جلسه بسته شود (`POST /sessions/{id}/end`)، فیلد `entered_at` در خروجی `NULL` می‌شود و زمان `ended_at` اصلاً در `$activity` لحاظ نمی‌شود**! در نتیجه در حالت polling افزایشی با `?since=...`، فرانت متوجه بسته شدن جلسه نخواهد شد (مگر اینکه کل تخته را بدون `since` بخواند یا وضعیت مدرس همزمان عوض شده باشد).

---

### ۳.۴. رابطه‌ی مدرس و کلاس (1:1 یا M:N؟) و مدل‌سازی «ادبیات/عربی»
- **رابطه‌ی واقعی در دیتابیس و کد:** **یک‌به‌یک (1:1)** بر اساس `instructor_id`:
  - قید `UNIQUE KEY uq_classroom_instructor (instructor_id)` در `database/migrations/004_attendance_and_tutoring.sql:40`.
  - واکشی کلاس مدرس با `WHERE instructor_id = :instructor_id LIMIT 1` در `app/Modules/Tutoring/Tutoring.php:21-25`.
- **Workaround موجود در `createClassroom()` (`app/Modules/Tutoring/Tutoring.php:168-171`):**
  - اگر هنگام ساخت کلاس، آن `instructor_id` قبلاً کلاس فعال داشته باشد، کد به‌طور بی‌صدا یک ردیف جدید و تکراری در جدول `instructors` می‌سازد (`createDedicatedInstructor()`) و کلاس دوم را به `instructor_id` جدید وصل می‌کند تا از خطای `UNIQUE` عبور کند.
  - **پیامد برای پنل مدرس:** چون هر حساب `users` با نقش `teacher` فقط یک `linked_id` (یک `instructor_id`) دارد، **یک استاد واقعی با یک اکانت لاگین نمی‌تواند دو کلاس را در پنل مدرس مدیریت کند** (در `GET /tutoring/me`، `POST /tutoring/sessions` و `POST /tutoring/sessions/{id}/end` فقط کلاس متصل به همان `linked_id` قابل دسترسی است).
- **کلاس «ادبیات/عربی» چطور مدل شده است؟**
  - هیچ مدل‌سازی، نگاشت خاص، جدول یا کدی برای «ادبیات/عربی» در ماژول tutoring (یا دیتابیس) وجود **ندارد**. هر ستون کلاس صرفاً یک ردیف در `tutoring_classrooms` با فیلد متنی `name VARCHAR(100)` و `instructor_id` است که فیلد `field` در پاسخ API آن از `instructors.title` خوانده می‌شود (`Tutoring.php:78,684,731`).

---

## ۴. ارتباط آزمون و حضور

- **آیا `daily_attendance.exam_ended_at` به `exam_results` یا `exam_sessions` لینک دارد؟**
  - **خیر، هیچ ارتباطی (نه FK و نه منطق کدی) وجود ندارد.**
  - بررسی کل مخزن (`app/`, `routes/`, `database/`) نشان می‌دهد تنها استفاده‌ی خارجی از `daily_attendance` در `app/Modules/Tutoring/Tutoring.php:799` است و در کل ماژول `app/Modules/Exams/*` هیچ ارجاعی به `daily_attendance` یا `exam_ended_at` وجود ندارد.
  - همچنین `exam_results` و `exam_sessions` صرفاً از طریق `(student_id, exam_date)` (با تاریخ تهران `YYYY-MM-DD`) به دانش‌آموز و روز متصل هستند (`002:33`, `018:72`, `app/Modules/Exams/ExamResult.php:79,108,146`).

- **کوئری پیشنهادی برای تشخیص «کارنامه‌ی شاگرد برای امروز آماده است»** *(صرفاً پیشنهادی، اجرا نشده؛ `:today` باید از `IranDay::today()` یعنی تاریخ روز تهران تأمین شود)*:

  **الف) کوئری سریع و مستقیم فقط از `exam_results` (برای تمام دانش‌آموزان یا یک لیست `student_id` در روز `:today`):**
  ```sql
  SELECT
      er.student_id,
      COUNT(er.id)                AS subjects_count,
      ROUND(AVG(er.percentage), 1) AS avg_percentage,
      MAX(er.created_at)          AS last_result_at,
      1                           AS report_card_ready
  FROM exam_results er
  WHERE er.exam_date = :today
    AND er.student_id IN (:student_ids)
  GROUP BY er.student_id;
  ```
  *(از ایندکس موجود `idx_exam_results_student_date (student_id, exam_date)` در `database/migrations/002_academic_and_planner.sql:33` استفاده می‌کند.)*

  **ب) کوئری ترکیبی پیشنهادی برای پنل مدیر داخلی (ترکیب `daily_attendance` + `exam_results` + `exam_sessions` برای روز `:today`):**
  ```sql
  SELECT
      da.id                 AS attendance_id,
      da.student_id,
      da.exam_started_at,
      da.exam_ended_at,
      COALESCE(er_agg.subjects_count, 0)         AS subjects_count,
      er_agg.avg_percentage,
      er_agg.last_result_at,
      COALESCE(es_agg.sessions_count, 0)         AS exam_sessions_count,
      COALESCE(es_agg.any_incomplete, 0)         AS has_incomplete_session,
      CASE
          WHEN COALESCE(er_agg.subjects_count, 0) > 0
               AND COALESCE(es_agg.any_incomplete, 0) = 0
              THEN 1
          ELSE 0
      END AS report_card_ready
  FROM daily_attendance da
  LEFT JOIN (
      SELECT
          student_id,
          COUNT(id) AS subjects_count,
          ROUND(AVG(percentage), 1) AS avg_percentage,
          MAX(created_at) AS last_result_at
      FROM exam_results
      WHERE exam_date = :today
      GROUP BY student_id
  ) er_agg ON er_agg.student_id = da.student_id
  LEFT JOIN (
      SELECT
          student_id,
          COUNT(id) AS sessions_count,
          MAX(is_incomplete) AS any_incomplete
      FROM exam_sessions
      WHERE exam_date = :today
      GROUP BY student_id
  ) es_agg ON es_agg.student_id = da.student_id
  WHERE da.attendance_date = :today
    AND da.removed_at IS NULL
    AND da.student_id IS NOT NULL;
  ```
  *(نکته: اگر در برخی آزمون‌های قدیمی/دستی ردیفی در `exam_sessions` نباشد و فقط در `exam_results` ثبت شده باشد، شرط `COALESCE(es_agg.any_incomplete, 0) = 0` همچنان `report_card_ready = 1` برمی‌گرداند.)*

---

## ۵. شعبه (بندپی / بابل)

- **آیا مفهوم شعبه در هیچ جدول، ستون، enum یا مسیر API وجود دارد؟**
  - **خیر، مطلقاً وجود ندارد.**
  - جستجو در تمامی فایل‌های `database/migrations/*`, `app/*`, `routes/api.php` و `openapi.yaml` برای کلیدواژه‌های `بندپی`، `بابل`، `شعبه`، `campus` و `branch` نشان داد هیچ موجودیت یا فیلدی برای شعبه فیزیکی وجود ندارد.
  - تمامی کاربردهای کلمه‌ی `branch` در کد صرفاً به **رشته‌ی تحصیلی** (ریاضی/تجربی/انسانی) در ماژول‌های `Curriculum` و `Exams` اشاره دارد (`app/Modules/Exams/SubjectRollupResolver.php:15,20,170,423,440`، `app/Modules/Curriculum/SubjectEquivalenceAnalyzer.php:8-251`، `app/Modules/Curriculum/CurriculumRepository.php:582-584`، `database/migrations/020_curriculum_subject_equivalences.sql:1`) یا شاخه‌ی منطقی کد (`app/Core/TwoFactor/AdminTwoFactorService.php:466`, `app/Modules/Auth/AuthService.php:484`).

---

## ۶. وضعیت `openapi.yaml`

- فایل‌های `/openapi.yaml` و `/public/openapi.yaml` از نظر محتوا و حجم (۴۴۵٬۵۶۷ بایت) کاملاً یکسان هستند.
- **مسیرهای موجود در `openapi.yaml` در مقایسه با `routes/api.php:456-474`:**
  - **همه‌ی ۵ روت `attendance/*` موجود هستند** (`openapi.yaml:5326-5536`):
    - `GET /api/v1/attendance` (`5326`)
    - `PUT /api/v1/attendance/entries` (`5365`)
    - `PATCH /api/v1/attendance/{id}/times` (`5412`)
    - `POST /api/v1/attendance/guests` (`5461`)
    - `GET /api/v1/attendance/print` (`5501`)
  - **همه‌ی ۱۲ روت `tutoring/*` موجود هستند** (`openapi.yaml:5539-6102`):
    - `GET /api/v1/tutoring/me` (`5539`)
    - `PUT /api/v1/tutoring/status` (`5584`)
    - `GET /api/v1/tutoring/students` (`5620`)
    - `POST /api/v1/tutoring/sessions` (`5662`)
    - `POST /api/v1/tutoring/sessions/{id}/end` (`5719`)
    - `GET /api/v1/tutoring/board` (`5763`)
    - `GET /api/v1/tutoring/classrooms` (`5796`) و `POST /api/v1/tutoring/classrooms` (`5820`)
    - `PUT` (`5876`)، `PATCH` (`5925`) و `DELETE` (`5974`) روی `/api/v1/tutoring/classrooms/{id}` (`5873`)
    - `GET /api/v1/tutoring/classrooms/audit-logs` (`6003`)
    - `GET /api/v1/tutoring/classrooms/{id}/audit-logs` (`6060`)
  - **روت جامانده در `openapi.yaml` برای `attendance/*` و `tutoring/*`:** **ندارد (۰ مورد).**
- **آیا نقش‌های مجاز در `openapi.yaml` مستند شده‌اند؟**
  - **در سطح تک‌تک operationها:** **خیر.** در هیچ‌یک از ۱۷ endpoint مربوط به `attendance/*` و `tutoring/*` فیلدی مثل `x-roles` یا توضیحی در `description` درباره نقش‌های مجاز نیامده است؛ صرفاً `security: [bearerAuth: []]` و پاسخ `403` ذکر شده است (`openapi.yaml:5326-6102`).
  - **در سطح `tags` (انتهای فایل):**
    - تگ `DailyAttendance` نقش را ذکر کرده است: `Daily attendance board (admin & supporter)` (`openapi.yaml:13707`) — منطبق با کد.
    - تگ `Tutoring` **هیچ نقشی ذکر نکرده است**: `Tutoring classroom, teacher status & sessions` (`openapi.yaml:13708-13709`)، در حالی که ۵ مسیر آن `admin|teacher` و ۷ مسیر آن `admin|supporter|teacher` هستند.
- **عدم انطباق‌های جزئی `openapi.yaml` با کد واقعی:**
  1. `securitySchemes` فقط `bearerAuth` (هدر Bearer) را تعریف کرده (`openapi.yaml:9983-9988`) و مکانیزم احراز هویت با کوکی `famo_jwt` (`AuthCookie.php:10-205`) را مستند نکرده است.
  2. پارامترهای اختیاری مخصوص `admin` یعنی `classroom_id` و `instructor_id` در `GET /tutoring/me`، `PUT /tutoring/status` و `POST /tutoring/sessions` (`TutoringService.php:202-216,251-259`) و همچنین alias `started_at` در `POST /tutoring/sessions` (`TutoringService.php:84`) در اسکیما نیامده‌اند.
  3. در `PUT /attendance/entries` فیلد `date` در اسکیما `required` است (`openapi.yaml:5393`)، اما کد در صورت نبود `date` به `IranDay::today()` fallback می‌کند (`AttendanceService.php:53,115-117`).

---

## جدول جمع‌بندی نهایی

| موجودیت | جدول | FK به `users`؟ | نکته‌ی مهم |
|---|---|---|---|
| کاربر و احراز هویت | `users` (`001:86`) | — (جدول مرجع) | `role` از نوع `ENUM('admin','supporter','student','teacher')`؛ بدون نقش «مدیر داخلی»؛ `linked_id` بدون FK و ایندکس؛ کوکی `HttpOnly` روی `.famoacademy.ir` پیاده شده (`AuthCookie.php:166-201`). |
| مدیر | `admins` (`001:6`) | خیر | اتصال منطقی از `users.linked_id` (اختیاری؛ `Admin.php:13-31`)؛ بدون CRUD؛ ورود مدیر الزاماً نیازمند `two_fa_verified=true` (`AuthMiddleware.php:39`). |
| پشتیبان | `supporters` (`001:19`) + `supporter_scopes` (`001:35`) | خیر | بدون `user_id`؛ سینک کامل ایجاد/ویرایش/حذف در `SupporterService`/`Supporter`؛ تنها نقش غیر-ادمینِ مجاز برای `attendance/*` و همچنین مجاز به CRUD روی `tutoring/classrooms`. |
| دانش‌آموز | `students` (`001:71`) | خیر | بدون `user_id`؛ `supporter_id` از نوع `VARCHAR(256)`؛ سینک ایجاد/تغییر تلفن/وضعیت/حذف در کد (ویرایش `name` به `users.full_name` سینک نمی‌شود — `StudentService.php:105-115`). |
| مدرس / استاد | `instructors` (`001:46`) | خیر | جدول `teachers` وجود ندارد؛ بدون `user_id` و `phone`؛ `users.linked_id` برای `role='teacher'` به `instructors.id` اشاره می‌کند؛ **هیچ سینکی در `InstructorService` و هیچ endpoint ساخت اکانت `teacher` وجود ندارد**. |
| حضور و غیاب روزانه | `daily_attendance` (`004:6`) | خیر (`KEY` معمولی روی `created_by`/`removed_by`) | فقط `admin` و `supporter`؛ `removed:true` حذف نرم است، مهرهای زمانی قبلی را پاک نمی‌کند، `removed_by` را نمی‌نویسد و در احیا زمان‌های قبلی برمی‌گردند (`Attendance.php:85-105`). بدون لینک به آزمون‌ها. |
| کلاس رفع‌اشکال | `tutoring_classrooms` (`004:32`) + `tutoring_classroom_audit_logs` (`008:6`) | خیر | رابطه‌ی 1:1 با `instructors` (`uq_classroom_instructor`)؛ یک کاربر `teacher` نمی‌تواند دو کلاس داشته باشد؛ CRUD آن با `$requireStaff` باز است (`routes/api.php:470-474`)؛ مدل‌سازی خاصی برای «ادبیات/عربی» نیست. |
| جلسه‌ی رفع‌اشکال | `tutoring_sessions` (`004:43`) | خیر (`KEY` معمولی روی `created_by`) | قید DB یک جلسه باز برای هر شاگرد (`uq_sess_one_open_per_student` → `409`)؛ بدون ستون `status`؛ `GET /tutoring/students` هیچ فیلتری روی کلاس/حضور ندارد (`Tutoring.php:526-551`)؛ بسته شدن جلسه در `?since=` تخته دیده نمی‌شود (`Tutoring.php:718-721`). |
| وضعیت مدرس | `tutoring_teacher_status_log` (`004:69`) | خیر | `status ENUM('absent','ready','break')` متصل به `instructor_id` (نه `user_id`)؛ روزانه بر مبنای `IranDay::today()`. |
| نتایج آزمون (کارنامه) | `exam_results` (`002:19`, `018:127`) + `exam_comments`/`exam_result_links`/`exam_result_topics` | خیر (FK فقط به `exam_sessions`, `exam_session_topics`, `curriculum_nodes`) | جدول `exams` وجود ندارد؛ بدون FK به `students` یا `users` و بدون لینک به `daily_attendance.exam_ended_at`؛ ارتباط با حضور صرفاً منطقی از طریق `(student_id, exam_date)`. |
| نشست آزمون (لرنیتو) | `exam_sessions` (`018:54`) + `exam_session_questions`/`exam_session_topics` | **بله** (`created_by_user_id` → `users(id) ON DELETE SET NULL`، `018:79-80`) | دارای FK واقعی به `students(id)`، `lernito_shelves(id)` و `users(id)`؛ کلید یکتا `(student_id, shelf_id, exam_date)`؛ فیلد `is_incomplete` برای تشخیص کامل بودن کارنامه مفید است. |
| شعبه (بندپی/بابل) | وجود ندارد | — | هیچ مفهوم یا فیلد شعبه‌ای در کل دیتابیس و API تعریف نشده است. |
