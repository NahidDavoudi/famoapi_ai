-- =============================================================================
-- Migration 028: Exam percentage now uses Konkur negative marking
-- The stored `percentage` generated column previously used a plain ratio
-- (correct / total_q * 100) which omits the Konkur negative-marking penalty.
-- Report cards, weekly ranking and the exam-entry preview all display the
-- Konkur formula ((3*correct - wrong) / (3*total_q) * 100). Aligning the stored
-- column makes the flat results list, server-side sorting, per-student /
-- per-date averages and the dashboard consistently show the same value.
-- Range: [-33.33, 100], which fits DECIMAL(5,2).
-- Depends on: 002 (exam_results)
-- =============================================================================

ALTER TABLE exam_results
    DROP COLUMN percentage,
    ADD COLUMN percentage DECIMAL(5, 2)
        GENERATED ALWAYS AS (ROUND((((correct * 3) - wrong) * 100) / (NULLIF(total_q, 0) * 3), 2)) STORED;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback to the plain ratio):
-- ALTER TABLE exam_results
--     DROP COLUMN percentage,
--     ADD COLUMN percentage DECIMAL(5, 2)
--         GENERATED ALWAYS AS (ROUND((correct / NULLIF(total_q, 0)) * 100, 2)) STORED;
-- -----------------------------------------------------------------------------
