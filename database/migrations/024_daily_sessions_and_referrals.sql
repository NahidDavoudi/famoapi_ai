-- =============================================================================
-- Migration 024: Session Templates, Daily Remedial Sessions, Referrals & Teacher Check-ins
-- Target Engine: MySQL 8.0+ / 8.4+
-- =============================================================================
-- Foreign keys are defined strictly between NEW tables introduced here.
-- References to pre-existing tables (students, users, instructors,
-- tutoring_classrooms, tutoring_sessions) use matching column types and plain
-- indexes without cross-table FK constraints to stay resilient to legacy engines.

-- 1. Reusable weekday templates (e.g. پنجشنبه = 4, جمعه = 5 in ISO-8601)
CREATE TABLE IF NOT EXISTS session_templates (
    id         INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    name       VARCHAR(150)     NOT NULL,
    weekday    TINYINT UNSIGNED NOT NULL COMMENT 'ISO-8601 weekday: Mon=1 .. Thu=4, Fri=5 .. Sun=7',
    is_active  TINYINT(1)       NOT NULL DEFAULT 1,
    created_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_session_templates_weekday_active (weekday, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Students included in a weekday template
CREATE TABLE IF NOT EXISTS template_students (
    template_id INT UNSIGNED NOT NULL,
    student_id  INT          NOT NULL,
    PRIMARY KEY (template_id, student_id),
    KEY idx_template_students_student (student_id),
    CONSTRAINT fk_template_students_template
        FOREIGN KEY (template_id) REFERENCES session_templates (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Classrooms included in a weekday template (grouped by field + ordered)
CREATE TABLE IF NOT EXISTS template_classrooms (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    template_id  INT UNSIGNED NOT NULL,
    field        VARCHAR(64)  NOT NULL DEFAULT '',
    classroom_id INT          NOT NULL,
    sort_order   INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_template_classroom_field (template_id, field, classroom_id),
    KEY idx_template_classrooms_template_sort (template_id, sort_order, id),
    KEY idx_template_classrooms_classroom (classroom_id),
    CONSTRAINT fk_template_classrooms_template
        FOREIGN KEY (template_id) REFERENCES session_templates (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Daily remedial session (1 per Tehran calendar date)
CREATE TABLE IF NOT EXISTS daily_sessions (
    id           BIGINT UNSIGNED        NOT NULL AUTO_INCREMENT,
    session_date DATE                   NOT NULL,
    template_id  INT UNSIGNED           DEFAULT NULL,
    status       ENUM('open','closed')  NOT NULL DEFAULT 'open',
    opened_by    INT                    DEFAULT NULL,
    opened_at    DATETIME               NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_by    INT                    DEFAULT NULL,
    closed_at    DATETIME               DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_daily_sessions_date (session_date),
    KEY idx_daily_sessions_status (status, session_date),
    KEY idx_daily_sessions_template (template_id),
    KEY idx_daily_sessions_opened_by (opened_by),
    KEY idx_daily_sessions_closed_by (closed_by),
    CONSTRAINT fk_daily_sessions_template
        FOREIGN KEY (template_id) REFERENCES session_templates (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Snapshot of students attending a daily session (isolated from template edits)
CREATE TABLE IF NOT EXISTS daily_session_students (
    id               BIGINT UNSIGNED            NOT NULL AUTO_INCREMENT,
    daily_session_id BIGINT UNSIGNED            NOT NULL,
    student_id       INT                        NOT NULL,
    source           ENUM('template','manual')  NOT NULL DEFAULT 'template',
    added_by         INT                        DEFAULT NULL,
    removed_at       DATETIME                   DEFAULT NULL,
    removed_by       INT                        DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dss_session_student (daily_session_id, student_id),
    KEY idx_dss_session_active (daily_session_id, removed_at),
    KEY idx_dss_student (student_id),
    KEY idx_dss_added_by (added_by),
    KEY idx_dss_removed_by (removed_by),
    CONSTRAINT fk_dss_daily_session
        FOREIGN KEY (daily_session_id) REFERENCES daily_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Snapshot of classrooms active in a daily session (isolated from template edits)
CREATE TABLE IF NOT EXISTS daily_session_classrooms (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    daily_session_id BIGINT UNSIGNED NOT NULL,
    field            VARCHAR(64)     NOT NULL DEFAULT '',
    classroom_id     INT             NOT NULL,
    sort_order       INT             NOT NULL DEFAULT 0,
    removed_at       DATETIME        DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dsc_session_field_classroom (daily_session_id, field, classroom_id),
    KEY idx_dsc_session_active (daily_session_id, removed_at, sort_order),
    KEY idx_dsc_classroom (classroom_id),
    CONSTRAINT fk_dsc_daily_session
        FOREIGN KEY (daily_session_id) REFERENCES daily_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Remedial referrals from internal manager to a classroom
CREATE TABLE IF NOT EXISTS remedial_referrals (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    daily_session_id    BIGINT UNSIGNED NOT NULL,
    student_id          INT             NOT NULL,
    classroom_id        INT             NOT NULL,
    status              ENUM('referred','in_progress','completed','no_show','cancelled') NOT NULL DEFAULT 'referred',
    referred_by         INT             DEFAULT NULL,
    referred_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    tutoring_session_id BIGINT UNSIGNED DEFAULT NULL,
    cancelled_by        INT             DEFAULT NULL,
    cancelled_at        DATETIME        DEFAULT NULL,
    no_show_at          DATETIME        DEFAULT NULL,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    active_referral_key VARCHAR(96)
        GENERATED ALWAYS AS (
            IF(status IN ('referred','in_progress'), CONCAT(daily_session_id, ':', student_id, ':', classroom_id), NULL)
        ) VIRTUAL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_active_referral (active_referral_key),
    KEY idx_referrals_session_updated (daily_session_id, updated_at),
    KEY idx_referrals_session_classroom_status (daily_session_id, classroom_id, status),
    KEY idx_referrals_student (student_id),
    KEY idx_referrals_classroom (classroom_id),
    KEY idx_referrals_tutoring_session (tutoring_session_id),
    KEY idx_referrals_referred_by (referred_by),
    CONSTRAINT fk_referrals_daily_session
        FOREIGN KEY (daily_session_id) REFERENCES daily_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Teacher daily check-in records (stateless QR or audited manual check-in)
CREATE TABLE IF NOT EXISTS teacher_checkins (
    id               BIGINT UNSIGNED      NOT NULL AUTO_INCREMENT,
    daily_session_id BIGINT UNSIGNED      NOT NULL,
    instructor_id    INT                  NOT NULL,
    checked_in_at    DATETIME             NOT NULL DEFAULT CURRENT_TIMESTAMP,
    method           ENUM('qr','manual')  NOT NULL,
    recorded_by      INT                  DEFAULT NULL,
    reason           VARCHAR(500)         DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_teacher_checkin_session_instructor (daily_session_id, instructor_id),
    KEY idx_teacher_checkins_session_time (daily_session_id, checked_in_at),
    KEY idx_teacher_checkins_method_time (method, checked_in_at),
    KEY idx_teacher_checkins_instructor (instructor_id),
    KEY idx_teacher_checkins_recorded_by (recorded_by),
    CONSTRAINT fk_teacher_checkins_daily_session
        FOREIGN KEY (daily_session_id) REFERENCES daily_sessions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
