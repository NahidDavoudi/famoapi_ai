-- =============================================================================
-- Migration 036: PHP-owned shelf PDF files (question & answer key)
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (users), 017 (lernito_shelves)
-- =============================================================================

CREATE TABLE IF NOT EXISTS lernito_shelf_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    shelf_id BIGINT UNSIGNED NOT NULL,
    type ENUM('question', 'answer') NOT NULL,
    file_path VARCHAR(512) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sha256 CHAR(64) DEFAULT NULL,
    records_hash CHAR(64) NOT NULL,
    effective_question_count INT UNSIGNED DEFAULT NULL,
    generated_by_user_id INT DEFAULT NULL,
    generated_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lernito_shelf_files_shelf_type (shelf_id, type),
    KEY idx_lernito_shelf_files_hash (shelf_id, type, records_hash),
    KEY idx_lernito_shelf_files_generated_by (generated_by_user_id),
    CONSTRAINT fk_lernito_shelf_files_shelf
        FOREIGN KEY (shelf_id) REFERENCES lernito_shelves (id) ON DELETE CASCADE,
    CONSTRAINT fk_lernito_shelf_files_generated_by
        FOREIGN KEY (generated_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS lernito_shelf_files;
-- -----------------------------------------------------------------------------
