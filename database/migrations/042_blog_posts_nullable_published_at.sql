-- =============================================================================
-- Migration 042: Allow NULL published_at on blog_posts for draft posts
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 003 (blog_posts)
-- =============================================================================

ALTER TABLE blog_posts
    MODIFY COLUMN published_at DATETIME DEFAULT NULL;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- UPDATE blog_posts SET published_at = CURRENT_TIMESTAMP WHERE published_at IS NULL;
-- ALTER TABLE blog_posts MODIFY COLUMN published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;
-- -----------------------------------------------------------------------------
