-- =============================================================================
-- Migration 039: Shelf local display_name + generated print artifacts history
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (users), 017 (lernito_shelves)
-- =============================================================================

-- Optional local clean Persian display name (never overwritten by Lernito sync)
ALTER TABLE lernito_shelves
  ADD COLUMN IF NOT EXISTS display_name VARCHAR(255) DEFAULT NULL AFTER name;

-- Persistent history & cache-key index of ALL generated shelf outputs:
-- generic question PDFs, personalized student PDFs, answer sheets, and ZIPs.
CREATE TABLE IF NOT EXISTS lernito_generated_pdfs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  artifact_id CHAR(36) NOT NULL,
  shelf_id BIGINT UNSIGNED DEFAULT NULL,
  kind ENUM('question', 'answersheet', 'zip') NOT NULL,
  student_id INT DEFAULT NULL,
  student_name VARCHAR(255) DEFAULT NULL,
  display_title VARCHAR(255) DEFAULT NULL,
  file_name VARCHAR(512) NOT NULL,
  size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256 CHAR(64) DEFAULT NULL,
  records_hash CHAR(64) DEFAULT NULL,
  cache_key CHAR(64) DEFAULT NULL,
  duration_label VARCHAR(64) DEFAULT NULL,
  exam_date_label VARCHAR(32) DEFAULT NULL,
  published_to_students TINYINT(1) NOT NULL DEFAULT 0,
  linked_students_json JSON DEFAULT NULL,
  generated_by_user_id INT DEFAULT NULL,
  generated_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lernito_gen_pdf_artifact (artifact_id),
  KEY idx_lernito_gen_pdf_cache (cache_key),
  KEY idx_lernito_gen_pdf_shelf (shelf_id, kind, generated_at),
  KEY idx_lernito_gen_pdf_created (generated_at),
  CONSTRAINT fk_lernito_gen_pdf_shelf
    FOREIGN KEY (shelf_id) REFERENCES lernito_shelves (id) ON DELETE SET NULL,
  CONSTRAINT fk_lernito_gen_pdf_student
    FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE SET NULL,
  CONSTRAINT fk_lernito_gen_pdf_user
    FOREIGN KEY (generated_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS lernito_generated_pdfs;
-- ALTER TABLE lernito_shelves DROP COLUMN IF EXISTS display_name;
-- -----------------------------------------------------------------------------
