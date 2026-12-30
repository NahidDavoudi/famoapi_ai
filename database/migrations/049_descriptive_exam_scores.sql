-- =============================================================================
-- Migration 049: Descriptive Exam Scores
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (students, users)
-- Additive only: completely separate from test exam_results / Konkur ranking.
-- =============================================================================

CREATE TABLE IF NOT EXISTS descriptive_exam_scores (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id         INT             NOT NULL,
    subject            VARCHAR(128)    NOT NULL,
    term               ENUM('first', 'second') NOT NULL,
    score              DECIMAL(6, 2)   NOT NULL,
    max_score          DECIMAL(6, 2)   NOT NULL DEFAULT 20.00,
    exam_date          DATE            NOT NULL,
    note               VARCHAR(500)    DEFAULT NULL,
    created_by_user_id INT             DEFAULT NULL,
    created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_desc_scores_student_term_date (student_id, term, exam_date),
    KEY idx_desc_scores_date_subject_term (exam_date, subject, term),
    KEY idx_desc_scores_subject (subject),
    CONSTRAINT fk_desc_scores_student
        FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE,
    CONSTRAINT fk_desc_scores_created_by
        FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS descriptive_exam_scores;
-- -----------------------------------------------------------------------------
