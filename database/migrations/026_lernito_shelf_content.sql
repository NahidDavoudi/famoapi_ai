-- Migration 026: Lernito shelf content cache status (lazy per-shelf fetch)
-- Tracks, per LOCAL shelf id, whether question content and answer keys have
-- been prepared and stored in MySQL. MySQL stays the source of truth; Redis
-- (`questions:ready` set) is only a fast pre-filter for question presence.
-- A successful row here means: opening/printing this shelf makes ZERO calls
-- to Lernito until the operator explicitly requests a refresh or the shelf's
-- records_hash changes (links edited on Lernito -> content needs re-check).

CREATE TABLE IF NOT EXISTS lernito_shelf_content (
  shelf_id BIGINT UNSIGNED NOT NULL,
  records_hash CHAR(64) DEFAULT NULL,
  questions_ready_at DATETIME DEFAULT NULL,
  answers_synced_at DATETIME DEFAULT NULL,
  question_count INT UNSIGNED NOT NULL DEFAULT 0,
  answer_key_count INT UNSIGNED NOT NULL DEFAULT 0,
  missing_question_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_error TEXT DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (shelf_id),
  CONSTRAINT fk_lernito_shelf_content_shelf
    FOREIGN KEY (shelf_id) REFERENCES lernito_shelves (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
