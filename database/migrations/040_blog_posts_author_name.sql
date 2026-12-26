-- =============================================================================
-- Migration 040: Add author_name to blog_posts
-- Target Engine: MySQL 8.0+ / 8.4+
-- =============================================================================

ALTER TABLE blog_posts
    ADD COLUMN author_name VARCHAR(150) DEFAULT NULL AFTER category_id;
