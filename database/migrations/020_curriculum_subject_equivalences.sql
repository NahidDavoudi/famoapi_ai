-- Migration 020: Empty schema for statistical subject equivalences across branches
-- Compatible with MySQL 8.0+ / 8.4+
-- Depends on: 018 (curriculum_nodes InnoDB)
--
-- IMPORTANT:
--   This migration ONLY creates the empty `curriculum_subject_equivalences` table.
--   It intentionally inserts ZERO rows. Population happens only after reviewing
--   real statistical output from `scripts/analyze_subject_equivalences.php`.

CREATE TABLE IF NOT EXISTS curriculum_subject_equivalences (
  subject_id INT NOT NULL,
  equivalence_group VARCHAR(64) NOT NULL,
  policy ENUM('auto', 'conditional', 'skip') NOT NULL DEFAULT 'skip',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (subject_id),
  KEY idx_cse_group (equivalence_group),
  KEY idx_cse_policy (policy),
  CONSTRAINT fk_cse_subject_node
    FOREIGN KEY (subject_id) REFERENCES curriculum_nodes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
