-- =============================================================================
-- Migration 041: Planner shared color rules + widen events columns + indexes
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 002_academic_and_planner.sql, 038_events_add_spans.sql
-- =============================================================================

CREATE TABLE IF NOT EXISTS planner_color_rules (
    id         TINYINT UNSIGNED NOT NULL,
    rules_json LONGTEXT         NOT NULL,
    updated_by INT              DEFAULT NULL,
    created_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE events
    MODIFY COLUMN color VARCHAR(64) DEFAULT 'green';

ALTER TABLE events
    MODIFY COLUMN topic_path_short VARCHAR(255) DEFAULT NULL;

-- Ensure planner lookup indexes exist (Migrator ignores duplicate key error 1061)
ALTER TABLE events
    ADD KEY idx_events_plan (plan_id, day_index, time_index);

ALTER TABLE events
    ADD KEY idx_events_student (student_id);

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS planner_color_rules;
-- ALTER TABLE events MODIFY COLUMN color VARCHAR(20) DEFAULT 'green';
-- ALTER TABLE events MODIFY COLUMN topic_path_short VARCHAR(200) DEFAULT NULL;
-- -----------------------------------------------------------------------------
