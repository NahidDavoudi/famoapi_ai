-- =============================================================================
-- Migration 029: Exam events, participant exam times, and recoverable exam deletes
-- MySQL 8.0+ / 8.4+
-- =============================================================================

CREATE TABLE IF NOT EXISTS exam_events (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    exam_date    DATE NOT NULL,
    title        VARCHAR(180) NOT NULL,
    status       ENUM('scheduled', 'in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'scheduled',
    created_by   INT DEFAULT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_exam_events_date_status (exam_date, status, id),
    KEY idx_exam_events_created_by (created_by),
    CONSTRAINT fk_exam_events_created_by
        FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exam_event_students (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id     BIGINT UNSIGNED NOT NULL,
    student_id   INT NOT NULL,
    status       ENUM('scheduled', 'in_progress', 'completed', 'no_show') NOT NULL DEFAULT 'scheduled',
    started_at   DATETIME DEFAULT NULL,
    started_by   INT DEFAULT NULL,
    ended_at     DATETIME DEFAULT NULL,
    ended_by     INT DEFAULT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_exam_event_student (event_id, student_id),
    KEY idx_exam_event_students_student (student_id, event_id),
    KEY idx_exam_event_students_status (event_id, status),
    CONSTRAINT fk_exam_event_students_event
        FOREIGN KEY (event_id) REFERENCES exam_events (id) ON DELETE CASCADE,
    CONSTRAINT fk_exam_event_students_student
        FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE,
    CONSTRAINT fk_exam_event_students_started_by
        FOREIGN KEY (started_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_exam_event_students_ended_by
        FOREIGN KEY (ended_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An event groups the student/shelf sessions that form one operational exam.
-- Existing rows intentionally stay NULL; historical events are not inferred
-- from date alone because one student may have multiple exams on a day.
ALTER TABLE exam_sessions
    ADD COLUMN exam_event_id BIGINT UNSIGNED DEFAULT NULL AFTER exam_date;
ALTER TABLE exam_sessions
    ADD KEY idx_exam_sessions_event (exam_event_id);
ALTER TABLE exam_sessions
    ADD CONSTRAINT fk_exam_sessions_event
        FOREIGN KEY (exam_event_id) REFERENCES exam_events (id) ON DELETE SET NULL;

ALTER TABLE exam_results
    ADD COLUMN exam_event_id BIGINT UNSIGNED DEFAULT NULL AFTER exam_session_id;
ALTER TABLE exam_results
    ADD KEY idx_exam_results_event (exam_event_id);
ALTER TABLE exam_results
    ADD CONSTRAINT fk_exam_results_event
        FOREIGN KEY (exam_event_id) REFERENCES exam_events (id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS exam_bin_records (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    record_type     ENUM('result', 'event') NOT NULL,
    original_id     BIGINT UNSIGNED NOT NULL,
    payload         JSON NOT NULL,
    deleted_by      INT DEFAULT NULL,
    deleted_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    restore_until   DATETIME NOT NULL,
    restored_by     INT DEFAULT NULL,
    restored_at     DATETIME DEFAULT NULL,
    purged_by       INT DEFAULT NULL,
    purged_at       DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_exam_bin_active (record_type, restored_at, purged_at, restore_until),
    KEY idx_exam_bin_original (record_type, original_id, deleted_at),
    CONSTRAINT fk_exam_bin_deleted_by
        FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_exam_bin_restored_by
        FOREIGN KEY (restored_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_exam_bin_purged_by
        FOREIGN KEY (purged_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
