-- Migration 019: Lernito & Curriculum Read-Path Performance Indexes + Precomputed has_children
-- Compatible with MySQL 8.0+ / 8.4+
-- Additive only: does NOT modify or overwrite any existing user/exam data.
-- Depends on: 017 (lernito_shelves), 018 (curriculum_nodes enrichment columns)

-- 1. Precomputed child flag on curriculum_nodes (eliminates correlated EXISTS subquery in autocomplete)
--    Populated by `php scripts/enrich_curriculum_nodes.php`.
ALTER TABLE curriculum_nodes
  ADD COLUMN has_children TINYINT(1) NOT NULL DEFAULT 0 AFTER normalized_label;

-- 2. Composite index on lernito_shelves matching active filter + newest-first created_at sort (LIMIT n+1)
ALTER TABLE lernito_shelves
  ADD KEY idx_lernito_shelves_active_created_id (is_active, lernito_created_at, id);
