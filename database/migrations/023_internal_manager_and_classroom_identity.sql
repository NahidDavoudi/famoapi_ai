-- =============================================================================
-- Migration 023: Internal Manager Role, Instructor Phone & Multi-Classroom Identity
-- Target Engine: MySQL 8.0+ / 8.4+
-- =============================================================================
-- Precondition confirmed: tutoring_* and daily_attendance tables are empty in
-- production, so schema changes on tutoring_classrooms and tutoring_sessions
-- require no data migration.

-- 1. Add 'internal_manager' to users.role ENUM
ALTER TABLE users
    MODIFY COLUMN role ENUM('admin','supporter','student','teacher','internal_manager')
    NOT NULL DEFAULT 'student';

-- 2. Add phone column to instructors (used as teacher account login/OTP phone)
ALTER TABLE instructors
    ADD COLUMN phone VARCHAR(20) DEFAULT NULL AFTER name,
    ADD KEY idx_instructors_phone (phone);

-- 3. Allow one instructor to own multiple tutoring classrooms (e.g. ادبیات و عربی)
ALTER TABLE tutoring_classrooms
    DROP INDEX uq_classroom_instructor,
    ADD KEY idx_classroom_instructor (instructor_id);

-- 4. Replace per-student open-session uniqueness with per-(student_id, classroom_id)
--    open-session uniqueness; cross-instructor concurrency is enforced in the service layer.
ALTER TABLE tutoring_sessions
    DROP INDEX uq_sess_one_open_per_student,
    DROP COLUMN open_student_key,
    ADD COLUMN open_student_classroom_key VARCHAR(64)
        GENERATED ALWAYS AS (
            IF(ended_at IS NULL, CONCAT(student_id, ':', classroom_id), NULL)
        ) VIRTUAL,
    ADD UNIQUE KEY uq_sess_one_open_per_student_classroom (open_student_classroom_key);
