-- =============================================================================
-- Migration 037: Teacher Question Marking, Tags & Classroom-to-Lesson Mapping
-- Target Engine: MySQL 8.0+ / 8.4+
-- Depends on: 004_attendance_and_tutoring.sql, 018_exam_sessions.sql, 025_electronic_answer_sheets.sql
-- =============================================================================

-- 1. Normalized mapping between tutoring classrooms and backend canonical standard lesson names.
--    No curriculum_node_id or subject_id coupling: access checks match standard_lesson names.
CREATE TABLE IF NOT EXISTS classroom_lessons (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    classroom_id    INT             NOT NULL,
    standard_lesson VARCHAR(100)    NOT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_classroom_lesson (classroom_id, standard_lesson),
    KEY idx_classroom_lessons_lesson (standard_lesson),
    KEY idx_classroom_lessons_classroom (classroom_id),
    CONSTRAINT fk_classroom_lessons_classroom
        FOREIGN KEY (classroom_id) REFERENCES tutoring_classrooms (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Editable vocabulary of optional reason tags for marked questions.
--    Tags can be added, renamed, reordered, or deactivated without schema changes.
CREATE TABLE IF NOT EXISTS question_mark_tags (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(64)  NOT NULL,
    label      VARCHAR(100) NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_question_mark_tags_slug (slug),
    KEY idx_question_mark_tags_active_sort (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Idempotent seed of initial tags (preserves any later edits/deactivations).
INSERT IGNORE INTO question_mark_tags (slug, label, sort_order, is_active) VALUES
    ('conceptual_weakness',  'ضعف مفهومی',         1, 1),
    ('carelessness',         'بی‌دقتی',            2, 1),
    ('calculation',          'محاسبه',             3, 1),
    ('formula_memorization', 'فرمول/حفظی',         4, 1),
    ('misread_question',     'نفهمیدن صورت سؤال',  5, 1),
    ('time_shortage',        'کمبود وقت',          6, 1);

-- 3. Teacher-marked questions keyed by stable exam/question/sub-question identity.
--    Deliberately NOT referencing exam_answer_sheets.id because AnswerSheet::upsert()
--    replaces answer-sheet rows; referencing exam_session_id + lernito_question_id +
--    non-empty unit_key keeps marks intact across answer-sheet edits and prevents duplicates.
CREATE TABLE IF NOT EXISTS teacher_question_marks (
    id                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id               INT             NOT NULL,
    exam_session_id          BIGINT UNSIGNED NOT NULL,
    lernito_question_id      VARCHAR(64)     NOT NULL,
    sub_part_index           INT             DEFAULT NULL,
    unit_key                 VARCHAR(64)     NOT NULL COMMENT 'Non-empty stable key: single or part:<index>',
    standard_lesson_snapshot VARCHAR(100)    DEFAULT NULL,
    instructor_id            INT             NOT NULL,
    classroom_id             INT             DEFAULT NULL,
    referral_id              BIGINT UNSIGNED DEFAULT NULL,
    created_at               DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tqm_student_session_unit (student_id, exam_session_id, lernito_question_id, unit_key),
    KEY idx_tqm_student_created (student_id, created_at),
    KEY idx_tqm_student_lesson (student_id, standard_lesson_snapshot),
    KEY idx_tqm_session (exam_session_id),
    KEY idx_tqm_instructor (instructor_id, created_at),
    KEY idx_tqm_question (lernito_question_id, unit_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Many-to-many join between marks and tags.
CREATE TABLE IF NOT EXISTS teacher_question_mark_tags (
    mark_id    BIGINT UNSIGNED NOT NULL,
    tag_id     INT UNSIGNED    NOT NULL,
    created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (mark_id, tag_id),
    KEY idx_tqmt_tag (tag_id),
    CONSTRAINT fk_tqmt_mark
        FOREIGN KEY (mark_id) REFERENCES teacher_question_marks (id) ON DELETE CASCADE,
    CONSTRAINT fk_tqmt_tag
        FOREIGN KEY (tag_id) REFERENCES question_mark_tags (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOWN (manual rollback):
-- DROP TABLE IF EXISTS teacher_question_mark_tags;
-- DROP TABLE IF EXISTS teacher_question_marks;
-- DROP TABLE IF EXISTS question_mark_tags;
-- DROP TABLE IF EXISTS classroom_lessons;
-- -----------------------------------------------------------------------------
