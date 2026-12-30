-- =============================================================================
-- Migration 048: Exam Generator Engine (Local Generated Shelves & Blueprints)
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (students, users), 017 (lernito_shelves),
--             018 (exam_sessions), 046 (online_exams), 047 (lernito analytics)
-- Additive only: does NOT modify any existing exam or Lernito rows.
-- =============================================================================

-- 1. Distinguish locally generated exam shelves from Lernito-synced shelves.
--    Generated shelves also use account = 'famo_local' (outside LERNITO_ACCOUNTS)
--    so LernitoSyncService::deactivateMissingShelves() never touches them.
ALTER TABLE lernito_shelves
  ADD COLUMN origin ENUM('lernito', 'generated') NOT NULL DEFAULT 'lernito' AFTER account,
  ADD KEY idx_lernito_shelves_origin (origin, is_active);

-- 2. Generated exam blueprints, drafts, finalized references, and warning snapshots.
CREATE TABLE IF NOT EXISTS generated_exams (
  id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  title                  VARCHAR(180)    NOT NULL,
  student_id             INT             DEFAULT NULL,
  exam_date              DATE            NOT NULL,
  created_via            ENUM('panel', 'mcp') NOT NULL DEFAULT 'panel',
  created_by_user_id     INT             DEFAULT NULL,
  status                 ENUM('draft', 'finalized', 'archived') NOT NULL DEFAULT 'draft',
  shelf_id               BIGINT UNSIGNED DEFAULT NULL,
  exam_session_id        BIGINT UNSIGNED DEFAULT NULL,
  online_exam_id         BIGINT UNSIGNED DEFAULT NULL,
  blueprint_json         JSON            NOT NULL,
  selection_options_json JSON            NOT NULL,
  selected_units_json    JSON            NOT NULL,
  warnings_json          JSON            NOT NULL,
  answer_sync_json       JSON            DEFAULT NULL,
  requested_count        INT UNSIGNED    NOT NULL DEFAULT 0,
  actual_count           INT UNSIGNED    NOT NULL DEFAULT 0,
  difficulty_index       DECIMAL(4,2)    DEFAULT NULL,
  created_at             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ge_status_created (status, created_at),
  KEY idx_ge_student (student_id, exam_date),
  KEY idx_ge_shelf (shelf_id),
  CONSTRAINT fk_ge_student
    FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE SET NULL,
  CONSTRAINT fk_ge_created_by
    FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_ge_shelf
    FOREIGN KEY (shelf_id) REFERENCES lernito_shelves (id) ON DELETE SET NULL,
  CONSTRAINT fk_ge_exam_session
    FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id) ON DELETE SET NULL,
  CONSTRAINT fk_ge_online_exam
    FOREIGN KEY (online_exam_id) REFERENCES online_exams (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS generated_exams;
-- ALTER TABLE lernito_shelves
--   DROP INDEX idx_lernito_shelves_origin,
--   DROP COLUMN origin;
-- -----------------------------------------------------------------------------
