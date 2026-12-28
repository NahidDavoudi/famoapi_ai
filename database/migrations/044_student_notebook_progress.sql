-- =============================================================================
-- Migration 044: Student Mistake Notebook Mastery Progress
-- Tracks per-student mastery status ('needs_review' | 'mastered') keyed by the
-- exact same stable question-unit identity as teacher_question_marks.
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (students)
-- =============================================================================

CREATE TABLE IF NOT EXISTS student_notebook_progress (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  student_id          INT             NOT NULL,
  exam_session_id     BIGINT UNSIGNED NOT NULL,
  lernito_question_id VARCHAR(64)     NOT NULL,
  unit_key            VARCHAR(64)     NOT NULL COMMENT 'single or part:<index>',
  status              ENUM('needs_review', 'mastered') NOT NULL DEFAULT 'needs_review',
  updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_snp_student_item (student_id, exam_session_id, lernito_question_id, unit_key),
  KEY idx_snp_student_status (student_id, status),
  CONSTRAINT fk_snp_student
    FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS student_notebook_progress;
-- -----------------------------------------------------------------------------
