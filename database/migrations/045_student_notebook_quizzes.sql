-- =============================================================================
-- Migration 045: Student Notebook Practice Quizzes & Public Share Links
-- - Stores student self-quiz snapshots and server-graded results (negative marking).
-- - Stores hashed, expiring public share links (/q/{token}) matching exam_result_links.
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (students)
-- =============================================================================

CREATE TABLE IF NOT EXISTS student_notebook_quizzes (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  student_id       INT             NOT NULL,
  title            VARCHAR(160)    NOT NULL,
  filters_json     JSON            DEFAULT NULL,
  items_json       JSON            NOT NULL,
  answers_json     JSON            DEFAULT NULL,
  subject_stats_json JSON          DEFAULT NULL,
  status           ENUM('in_progress', 'completed') NOT NULL DEFAULT 'in_progress',
  total_questions  INT UNSIGNED    NOT NULL DEFAULT 0,
  correct_count    INT UNSIGNED    NOT NULL DEFAULT 0,
  wrong_count      INT UNSIGNED    NOT NULL DEFAULT 0,
  blank_count      INT UNSIGNED    NOT NULL DEFAULT 0,
  recovered_count  INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT 'Previously wrong/blank items answered correctly now',
  previous_issue_count INT UNSIGNED NOT NULL DEFAULT 0,
  percentage       DECIMAL(6,2)    DEFAULT NULL,
  duration_seconds INT UNSIGNED    DEFAULT NULL,
  started_at       DATETIME        NOT NULL,
  completed_at     DATETIME        DEFAULT NULL,
  created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_snq_student_created (student_id, created_at),
  CONSTRAINT fk_snq_student
    FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_notebook_quiz_links (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  token_hash     CHAR(64)        NOT NULL,
  quiz_id        BIGINT UNSIGNED NOT NULL,
  student_id     INT             NOT NULL,
  expires_at     DATETIME        NOT NULL,
  revoked_at     DATETIME        DEFAULT NULL,
  last_viewed_at DATETIME        DEFAULT NULL,
  created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_snql_token_hash (token_hash),
  KEY idx_snql_quiz (quiz_id),
  KEY idx_snql_student (student_id),
  KEY idx_snql_expires (expires_at),
  CONSTRAINT fk_snql_quiz
    FOREIGN KEY (quiz_id) REFERENCES student_notebook_quizzes (id) ON DELETE CASCADE,
  CONSTRAINT fk_snql_student
    FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS student_notebook_quiz_links;
-- DROP TABLE IF EXISTS student_notebook_quizzes;
-- -----------------------------------------------------------------------------
