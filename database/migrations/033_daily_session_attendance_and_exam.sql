-- =============================================================================
-- Migration 033: Daily Session Student Absence & Exam Entry/Exit Tracking
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 024_daily_sessions_and_referrals.sql
-- =============================================================================

ALTER TABLE daily_session_students
    ADD COLUMN attendance_status ENUM('present', 'absent') NOT NULL DEFAULT 'present' AFTER added_by,
    ADD COLUMN absent_at DATETIME DEFAULT NULL AFTER attendance_status,
    ADD COLUMN absent_by INT DEFAULT NULL AFTER absent_at,
    ADD COLUMN exam_started_at DATETIME DEFAULT NULL AFTER absent_by,
    ADD COLUMN exam_started_by INT DEFAULT NULL AFTER exam_started_at,
    ADD COLUMN exam_ended_at DATETIME DEFAULT NULL AFTER exam_started_by,
    ADD COLUMN exam_ended_by INT DEFAULT NULL AFTER exam_ended_at,
    ADD KEY idx_dss_session_attendance (daily_session_id, removed_at, attendance_status),
    ADD KEY idx_dss_absent_by (absent_by),
    ADD KEY idx_dss_exam_started_by (exam_started_by),
    ADD KEY idx_dss_exam_ended_by (exam_ended_by);
