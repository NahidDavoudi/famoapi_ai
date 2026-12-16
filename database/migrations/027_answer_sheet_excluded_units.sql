-- =============================================================================
-- Migration 027: Answer-sheet unit exclusions
-- Admins can drop a question (or one sub-part of a multipart question) from
-- grading (flawed question / out of student's program). Excluded units stay
-- stored for audit but leave the correct/wrong/blank counts and the percentage
-- denominator entirely.
-- Depends on: 025 (electronic answer sheets)
-- =============================================================================

ALTER TABLE exam_answer_sheets
    ADD COLUMN excluded_units_json JSON DEFAULT NULL AFTER grading_json;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- ALTER TABLE exam_answer_sheets DROP COLUMN excluded_units_json;
-- -----------------------------------------------------------------------------
