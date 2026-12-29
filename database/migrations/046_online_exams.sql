-- =============================================================================
-- Migration 046: Online Exams (Lernito interactive/answer-sheet + Uploaded PDF)
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (students, users), 017 (lernito_shelves), 018 (exam_sessions)
-- =============================================================================

CREATE TABLE IF NOT EXISTS online_exams (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title               VARCHAR(180)    NOT NULL,
    exam_date           DATE            NOT NULL,
    source_type         ENUM('lernito_shelf', 'uploaded_pdf') NOT NULL,
    allowed_mode        ENUM('interactive', 'answer_sheet', 'both') NOT NULL DEFAULT 'answer_sheet',
    shelf_id            BIGINT UNSIGNED DEFAULT NULL,
    question_pdf_path   VARCHAR(512)    DEFAULT NULL,
    question_pdf_name   VARCHAR(255)    DEFAULT NULL,
    question_pdf_size   BIGINT UNSIGNED DEFAULT NULL,
    answer_pdf_path     VARCHAR(512)    DEFAULT NULL,
    answer_pdf_name     VARCHAR(255)    DEFAULT NULL,
    answer_pdf_size     BIGINT UNSIGNED DEFAULT NULL,
    question_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    choice_count        TINYINT UNSIGNED NOT NULL DEFAULT 4,
    answer_key_json     JSON            DEFAULT NULL,
    sections_json       JSON            DEFAULT NULL,
    duration_minutes    INT UNSIGNED    DEFAULT NULL,
    answers_released    TINYINT(1)      NOT NULL DEFAULT 0,
    answers_released_at DATETIME        DEFAULT NULL,
    answers_released_by INT             DEFAULT NULL,
    created_by          INT             DEFAULT NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_online_exams_date (exam_date, id),
    KEY idx_online_exams_shelf (shelf_id),
    KEY idx_online_exams_released (answers_released),
    CONSTRAINT fk_online_exams_shelf
        FOREIGN KEY (shelf_id) REFERENCES lernito_shelves (id) ON DELETE SET NULL,
    CONSTRAINT fk_online_exams_released_by
        FOREIGN KEY (answers_released_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_online_exams_created_by
        FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS online_exam_assignments (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    online_exam_id  BIGINT UNSIGNED NOT NULL,
    student_id      INT             NOT NULL,
    status          ENUM('assigned', 'in_progress', 'submitted') NOT NULL DEFAULT 'assigned',
    selected_mode   ENUM('interactive', 'answer_sheet') DEFAULT NULL,
    started_at      DATETIME        DEFAULT NULL,
    submitted_at    DATETIME        DEFAULT NULL,
    answers_json    JSON            DEFAULT NULL,
    flagged_json    JSON            DEFAULT NULL,
    grading_json    JSON            DEFAULT NULL,
    exam_result_ids_json JSON       DEFAULT NULL,
    correct_count   INT UNSIGNED    NOT NULL DEFAULT 0,
    wrong_count     INT UNSIGNED    NOT NULL DEFAULT 0,
    blank_count     INT UNSIGNED    NOT NULL DEFAULT 0,
    percentage      DECIMAL(6,2)    DEFAULT NULL,
    exam_session_id BIGINT UNSIGNED DEFAULT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_oea_exam_student (online_exam_id, student_id),
    KEY idx_oea_student_status (student_id, status, id),
    KEY idx_oea_exam_status (online_exam_id, status),
    KEY idx_oea_session (exam_session_id),
    CONSTRAINT fk_oea_exam
        FOREIGN KEY (online_exam_id) REFERENCES online_exams (id) ON DELETE CASCADE,
    CONSTRAINT fk_oea_student
        FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE,
    CONSTRAINT fk_oea_session
        FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS online_exam_assignments;
-- DROP TABLE IF EXISTS online_exams;
-- -----------------------------------------------------------------------------
