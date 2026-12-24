-- =============================================================================
-- Migration 034: Atomic DB shelf fetch lock, fetched_at state, and remote hash
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 017 (lernito_shelves), 026 (lernito_shelf_content), 031
-- =============================================================================

ALTER TABLE lernito_shelves
    ADD COLUMN remote_records_hash CHAR(64) DEFAULT NULL AFTER records_hash;

ALTER TABLE lernito_shelf_content
    ADD COLUMN fetched_at DATETIME DEFAULT NULL AFTER records_hash;

ALTER TABLE lernito_shelf_content
    ADD COLUMN fetch_locked_at DATETIME DEFAULT NULL AFTER fetched_at;

ALTER TABLE lernito_shelf_content
    ADD COLUMN fetch_lock_token VARCHAR(64) DEFAULT NULL AFTER fetch_locked_at;

UPDATE lernito_shelf_content c
INNER JOIN lernito_shelves s ON s.id = c.shelf_id
SET c.fetched_at = GREATEST(c.questions_ready_at, c.answers_synced_at)
WHERE c.fetched_at IS NULL
  AND c.questions_ready_at IS NOT NULL
  AND c.answers_synced_at IS NOT NULL
  AND c.missing_question_count = 0
  AND c.last_error IS NULL
  AND s.records_hash IS NOT NULL
  AND c.records_hash = s.records_hash;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- ALTER TABLE lernito_shelf_content
--     DROP COLUMN fetch_lock_token,
--     DROP COLUMN fetch_locked_at,
--     DROP COLUMN fetched_at;
-- ALTER TABLE lernito_shelves DROP COLUMN remote_records_hash;
-- -----------------------------------------------------------------------------
