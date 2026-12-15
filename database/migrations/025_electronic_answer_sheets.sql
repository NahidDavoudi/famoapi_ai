-- =============================================================================
-- Migration 025: Electronic Answer Sheet (beta) — feat/electronic-answer-sheet
-- Depends on: 002 (exam_results), 018 (exam_sessions)
-- Branch: feat/electronic-answer-sheet (safe to drop/rename if another branch adds 025)
-- =============================================================================

-- 1. Raw student answer sheets keyed by exam session (never deleted, kept for audit).
CREATE TABLE IF NOT EXISTS exam_answer_sheets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  exam_session_id BIGINT UNSIGNED NOT NULL,
  student_id INT NOT NULL,
  raw_answers_json JSON NOT NULL,
  answer_key_snapshot_json JSON DEFAULT NULL,
  grading_json JSON DEFAULT NULL,
  warnings_json JSON DEFAULT NULL,
  question_count INT UNSIGNED NOT NULL DEFAULT 0,
  correct_count INT UNSIGNED NOT NULL DEFAULT 0,
  wrong_count INT UNSIGNED NOT NULL DEFAULT 0,
  blank_count INT UNSIGNED NOT NULL DEFAULT 0,
  no_key_count INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('draft', 'applied') NOT NULL DEFAULT 'draft',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_exam_answer_sheets_session (exam_session_id),
  KEY idx_exam_answer_sheets_student (student_id, created_at),
  CONSTRAINT fk_exam_answer_sheets_session
    FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id) ON DELETE CASCADE,
  CONSTRAINT fk_exam_answer_sheets_student
    FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Result provenance (required by feature spec: every result records its source).
ALTER TABLE exam_results
    ADD COLUMN result_source ENUM('manual', 'electronic') NOT NULL DEFAULT 'manual' AFTER skipped;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- ALTER TABLE exam_results DROP COLUMN result_source;
-- DROP TABLE IF EXISTS exam_answer_sheets;
-- -----------------------------------------------------------------------------
