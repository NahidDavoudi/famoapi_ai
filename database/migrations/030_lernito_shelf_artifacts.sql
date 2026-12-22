-- =============================================================================
-- Migration 030: Published Lernito shelf PDF artifacts
-- Stores metadata only; PDF bytes remain in the private Node-generated-pdfs
-- volume and are served through the PHP student-ownership endpoint.
-- =============================================================================

CREATE TABLE IF NOT EXISTS lernito_shelf_artifacts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  shelf_id BIGINT UNSIGNED NOT NULL,
  artifact_id CHAR(36) NOT NULL,
  artifact_type ENUM('question_pdf') NOT NULL DEFAULT 'question_pdf',
  records_hash CHAR(64) NOT NULL,
  generated_by_user_id INT DEFAULT NULL,
  generated_at DATETIME NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lernito_shelf_artifact_id (artifact_id),
  KEY idx_lernito_shelf_artifact_active (shelf_id, artifact_type, is_active, generated_at),
  CONSTRAINT fk_lernito_shelf_artifact_shelf
    FOREIGN KEY (shelf_id) REFERENCES lernito_shelves (id) ON DELETE CASCADE,
  CONSTRAINT fk_lernito_shelf_artifact_generated_by
    FOREIGN KEY (generated_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
