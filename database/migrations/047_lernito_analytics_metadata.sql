-- =============================================================================
-- Migration 047: Lernito Analytics Metadata (Per-Part Difficulty, Finer Topics,
--                Primary Reference, Quality Flags, Popularity & Exam Score)
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 017_question_bank.sql
-- Additive only: populated offline from lernito_questions.raw_json via
--   `php scripts/backfill_lernito_metadata.php --apply` (zero Lernito calls).
-- =============================================================================

-- 1. Per-part difficulty and finer topic hierarchy on lernito_question_parts
--    Fixes multipart questions where sub-questions have different difficulties
--    (e.g. subQuestion 0 easy, subQuestion 1 hard) and indexes subject1/2/branch_string.
ALTER TABLE lernito_question_parts
  ADD COLUMN difficulty TINYINT UNSIGNED DEFAULT NULL AFTER is_descriptive,
  ADD COLUMN subject1 VARCHAR(255) DEFAULT NULL AFTER subject,
  ADD COLUMN subject2 VARCHAR(255) DEFAULT NULL AFTER subject1,
  ADD COLUMN branch_string VARCHAR(500) DEFAULT NULL AFTER subject2,
  ADD KEY idx_lernito_qp_difficulty (difficulty),
  ADD KEY idx_lernito_qp_lesson_subject1 (lesson(80), subject1(100));

-- 2. Indexed primary reference, quality flags, popularity & score on lernito_questions
ALTER TABLE lernito_questions
  ADD COLUMN primary_ref_kind VARCHAR(32) DEFAULT NULL AFTER flags_json,
  ADD COLUMN primary_ref_type VARCHAR(100) DEFAULT NULL AFTER primary_ref_kind,
  ADD COLUMN primary_ref_year SMALLINT UNSIGNED DEFAULT NULL AFTER primary_ref_type,
  ADD COLUMN is_buggy TINYINT(1) NOT NULL DEFAULT 0 AFTER primary_ref_year,
  ADD COLUMN has_bug_report TINYINT(1) NOT NULL DEFAULT 0 AFTER is_buggy,
  ADD COLUMN num_of_expand INT UNSIGNED DEFAULT NULL AFTER has_bug_report,
  ADD COLUMN exam_score DECIMAL(5,2) DEFAULT NULL AFTER num_of_expand,
  ADD KEY idx_lernito_q_ref_type_year (primary_ref_type(60), primary_ref_year),
  ADD KEY idx_lernito_q_ref_kind (primary_ref_kind),
  ADD KEY idx_lernito_q_quality (is_buggy, has_bug_report);

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- ALTER TABLE lernito_questions
--   DROP INDEX idx_lernito_q_quality,
--   DROP INDEX idx_lernito_q_ref_kind,
--   DROP INDEX idx_lernito_q_ref_type_year,
--   DROP COLUMN exam_score,
--   DROP COLUMN num_of_expand,
--   DROP COLUMN has_bug_report,
--   DROP COLUMN is_buggy,
--   DROP COLUMN primary_ref_year,
--   DROP COLUMN primary_ref_type,
--   DROP COLUMN primary_ref_kind;
-- ALTER TABLE lernito_question_parts
--   DROP INDEX idx_lernito_qp_lesson_subject1,
--   DROP INDEX idx_lernito_qp_difficulty,
--   DROP COLUMN branch_string,
--   DROP COLUMN subject2,
--   DROP COLUMN subject1,
--   DROP COLUMN difficulty;
-- -----------------------------------------------------------------------------
