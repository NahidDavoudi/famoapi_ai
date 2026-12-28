-- =============================================================================
-- Migration 043: Exam-to-Remediation Lifecycle
-- - Track preliminary report card issuance time (exam_answer_sheets.applied_at)
-- - Link remedial referrals to exam_session_id and store teacher opinion
-- - In-app notifications table (for teacher referral alerts)
-- - Clean download filename on lernito_generated_pdfs (without UUID suffix)
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 001 (users), 018 (exam_sessions), 024 (remedial_referrals),
--             025 (exam_answer_sheets), 039 (lernito_generated_pdfs)
-- =============================================================================

-- 1. Timestamp of preliminary report card issuance (electronic answer sheet applied)
ALTER TABLE exam_answer_sheets
  ADD COLUMN applied_at DATETIME DEFAULT NULL AFTER status;

UPDATE exam_answer_sheets
  SET applied_at = updated_at
  WHERE status = 'applied' AND applied_at IS NULL;

-- 2. Link remedial referrals to exact exam session + store teacher opinion directly
ALTER TABLE remedial_referrals
  ADD COLUMN exam_session_id BIGINT UNSIGNED DEFAULT NULL AFTER classroom_id,
  ADD COLUMN teacher_comment TEXT DEFAULT NULL AFTER no_show_at,
  ADD COLUMN comment_updated_at DATETIME DEFAULT NULL AFTER teacher_comment,
  ADD COLUMN comment_updated_by INT DEFAULT NULL AFTER comment_updated_at,
  ADD KEY idx_referrals_exam_session (exam_session_id),
  ADD CONSTRAINT fk_referrals_exam_session
    FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_referrals_comment_by
    FOREIGN KEY (comment_updated_by) REFERENCES users (id) ON DELETE SET NULL;

-- 3. In-app notifications (initially used for teacher referral alerts)
CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  recipient_user_id INT NOT NULL,
  type VARCHAR(64) NOT NULL,
  title VARCHAR(255) NOT NULL,
  body TEXT DEFAULT NULL,
  payload_json JSON DEFAULT NULL,
  read_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notifications_recipient_unread (recipient_user_id, read_at, id),
  KEY idx_notifications_recipient_created (recipient_user_id, created_at),
  CONSTRAINT fk_notifications_recipient
    FOREIGN KEY (recipient_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Optional clean download filename (without internal UUID suffix)
ALTER TABLE lernito_generated_pdfs
  ADD COLUMN download_file_name VARCHAR(512) DEFAULT NULL AFTER file_name;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- ALTER TABLE lernito_generated_pdfs DROP COLUMN download_file_name;
-- DROP TABLE IF EXISTS notifications;
-- ALTER TABLE remedial_referrals
--   DROP FOREIGN KEY fk_referrals_comment_by,
--   DROP FOREIGN KEY fk_referrals_exam_session,
--   DROP INDEX idx_referrals_exam_session,
--   DROP COLUMN comment_updated_by,
--   DROP COLUMN comment_updated_at,
--   DROP COLUMN teacher_comment,
--   DROP COLUMN exam_session_id;
-- ALTER TABLE exam_answer_sheets DROP COLUMN applied_at;
-- -----------------------------------------------------------------------------
