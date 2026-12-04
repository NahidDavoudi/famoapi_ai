-- Migration 021: Store cross-field subject rollup attribution (`merged_sources_json`) on exam_session_topics
-- Compatible with MySQL 8.0+ / 8.4+
-- Depends on: 018 (exam_session_topics)

ALTER TABLE exam_session_topics
  ADD COLUMN merged_sources_json JSON DEFAULT NULL AFTER topic_labels_json;
