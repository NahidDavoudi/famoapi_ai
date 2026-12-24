-- =============================================================================
-- Migration 035: Per-assignment question and answer release timestamps
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 018 (student_shelves)
-- =============================================================================

ALTER TABLE student_shelves
    ADD COLUMN question_release_at DATETIME DEFAULT NULL AFTER assigned_at;

ALTER TABLE student_shelves
    ADD COLUMN answer_release_at DATETIME DEFAULT NULL AFTER question_release_at;

UPDATE student_shelves
SET question_release_at = COALESCE(
        question_release_at,
        CONVERT_TZ(
            CASE
                WHEN CONVERT_TZ(assigned_at, '+00:00', '+03:30') >= TIMESTAMP(DATE(CONVERT_TZ(assigned_at, '+00:00', '+03:30')), '23:00:00')
                    THEN DATE_ADD(TIMESTAMP(DATE(CONVERT_TZ(assigned_at, '+00:00', '+03:30')), '23:00:00'), INTERVAL 1 DAY)
                ELSE TIMESTAMP(DATE(CONVERT_TZ(assigned_at, '+00:00', '+03:30')), '23:00:00')
            END,
            '+03:30',
            '+00:00'
        )
    ),
    answer_release_at = COALESCE(
        answer_release_at,
        CONVERT_TZ(
            CASE
                WHEN CONVERT_TZ(assigned_at, '+00:00', '+03:30') >= TIMESTAMP(DATE(CONVERT_TZ(assigned_at, '+00:00', '+03:30')), '23:00:00')
                    THEN DATE_ADD(TIMESTAMP(DATE(CONVERT_TZ(assigned_at, '+00:00', '+03:30')), '23:00:00'), INTERVAL 1 DAY)
                ELSE TIMESTAMP(DATE(CONVERT_TZ(assigned_at, '+00:00', '+03:30')), '23:00:00')
            END,
            '+03:30',
            '+00:00'
        )
    )
WHERE question_release_at IS NULL OR answer_release_at IS NULL;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- ALTER TABLE student_shelves
--     DROP COLUMN answer_release_at,
--     DROP COLUMN question_release_at;
-- -----------------------------------------------------------------------------
