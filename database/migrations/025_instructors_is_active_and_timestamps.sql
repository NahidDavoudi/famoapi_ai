-- =============================================================================
-- Migration 025: Ensure instructors.is_active and timestamp columns exist
-- Target Engine: MySQL 8.0+ / 8.4+
-- =============================================================================
-- Databases bootstrapped from legacy dumps before Migration 001 ran with
-- CREATE TABLE IF NOT EXISTS instructors may be missing is_active, created_at,
-- or updated_at. Each ALTER TABLE is a separate statement so App\Core\Migrator
-- ignores MySQL 1060 (duplicate column) / 1061 (duplicate key) per column.

ALTER TABLE instructors
    ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER display_order;

ALTER TABLE instructors
    ADD COLUMN created_at DATETIME DEFAULT CURRENT_TIMESTAMP;

ALTER TABLE instructors
    ADD COLUMN updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

ALTER TABLE instructors
    ADD KEY idx_instructors_is_active (is_active);
