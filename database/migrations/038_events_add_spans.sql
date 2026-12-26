-- =============================================================================
-- Migration 038: Add multi-day and multi-slot span columns to planner events
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 002_academic_and_planner.sql
-- Additive & backward-compatible: existing rows default to span_days=1, span_slots=1.
-- =============================================================================

ALTER TABLE events ADD COLUMN span_days TINYINT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE events ADD COLUMN span_slots TINYINT UNSIGNED NOT NULL DEFAULT 1;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- ALTER TABLE events DROP COLUMN span_slots;
-- ALTER TABLE events DROP COLUMN span_days;
-- -----------------------------------------------------------------------------
