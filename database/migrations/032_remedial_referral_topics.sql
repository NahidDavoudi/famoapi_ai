-- Migration 032: Remedial Referral Topics (topic breakdown per referral)
-- Depends on: 024 (remedial_referrals), 018 (exam_results, curriculum_nodes)
-- =============================================================================

-- Topics attached to a remedial referral, with wrong/blank counts snapshotted at referral time.
-- One row per curriculum node (or unmapped text label) for the referral's classroom field.
CREATE TABLE IF NOT EXISTS remedial_referral_topics (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    referral_id         BIGINT UNSIGNED NOT NULL,
    curriculum_node_id  INT             DEFAULT NULL,
    topic_label_snapshot VARCHAR(255)   NOT NULL,
    wrong_count_snapshot INT UNSIGNED   NOT NULL DEFAULT 0,
    blank_count_snapshot INT UNSIGNED   NOT NULL DEFAULT 0,
    is_unmapped         TINYINT(1)      NOT NULL DEFAULT 0,
    source_exam_session_id BIGINT UNSIGNED DEFAULT NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by_user_id  INT             DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_rrt_referral (referral_id),
    KEY idx_rrt_node (curriculum_node_id),
    UNIQUE KEY uq_rrt_referral_node (referral_id, curriculum_node_id),
    CONSTRAINT fk_rrt_referral
        FOREIGN KEY (referral_id) REFERENCES remedial_referrals (id) ON DELETE CASCADE,
    CONSTRAINT fk_rrt_node
        FOREIGN KEY (curriculum_node_id) REFERENCES curriculum_nodes (id) ON DELETE SET NULL,
    CONSTRAINT fk_rrt_source_session
        FOREIGN KEY (source_exam_session_id) REFERENCES exam_sessions (id) ON DELETE SET NULL,
    CONSTRAINT fk_rrt_updated_by
        FOREIGN KEY (updated_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS remedial_referral_topics;
-- -----------------------------------------------------------------------------