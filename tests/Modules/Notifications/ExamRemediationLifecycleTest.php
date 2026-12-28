<?php

declare(strict_types=1);

namespace Tests\Modules\Notifications;

use App\Core\Database;
use App\Modules\Exams\ExamResult;
use App\Modules\Lernito\LernitoGeneratedPdfRepository;
use App\Modules\Notifications\NotificationRepository;
use App\Modules\Notifications\NotificationService;
use App\Modules\TeacherQuestions\TeacherQuestionService;
use PDO;
use PHPUnit\Framework\TestCase;

final class ExamRemediationLifecycleTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, role TEXT NOT NULL, linked_id INTEGER NULL, full_name TEXT NULL, username TEXT NULL)');
        $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, grade INTEGER, field TEXT)');
        $this->db->exec('CREATE TABLE instructors (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE tutoring_classrooms (id INTEGER PRIMARY KEY, name TEXT NOT NULL, instructor_id INTEGER)');
        $this->db->exec('CREATE TABLE classroom_lessons (id INTEGER PRIMARY KEY AUTOINCREMENT, classroom_id INTEGER, standard_lesson TEXT)');
        $this->db->exec('CREATE TABLE daily_sessions (id INTEGER PRIMARY KEY, session_date TEXT, status TEXT)');
        $this->db->exec('CREATE TABLE remedial_referrals (id INTEGER PRIMARY KEY, daily_session_id INTEGER, student_id INTEGER, classroom_id INTEGER, exam_session_id INTEGER NULL, status TEXT, teacher_comment TEXT NULL, comment_updated_at TEXT NULL, comment_updated_by INTEGER NULL)');
        $this->db->exec('CREATE TABLE exam_sessions (id INTEGER PRIMARY KEY, student_id INTEGER, shelf_id INTEGER, exam_date TEXT, shelf_name_snapshot TEXT, shelf_account_snapshot TEXT, total_questions INTEGER DEFAULT 0, skipped_descriptive INTEGER DEFAULT 0, missing_question_count INTEGER DEFAULT 0, is_incomplete INTEGER DEFAULT 0, has_unclassified_topics INTEGER DEFAULT 0, created_at TEXT)');
        $this->db->exec('CREATE TABLE exam_answer_sheets (exam_session_id INTEGER, student_id INTEGER, status TEXT, grading_json TEXT)');
        $this->db->exec('CREATE TABLE exam_results (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER, exam_date TEXT, exam_session_id INTEGER NULL, exam_session_topic_id INTEGER NULL, subject_id INTEGER NULL, topic_ids_json TEXT NULL, subject TEXT, chapter TEXT NULL, total_q INTEGER, correct INTEGER, wrong INTEGER, skipped INTEGER, percentage REAL, result_source TEXT)');
        $this->db->exec('CREATE TABLE exam_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER, exam_date TEXT, teacher_user_id INTEGER, body TEXT, created_at TEXT, updated_at TEXT)');
        $this->db->exec('CREATE TABLE question_mark_tags (id INTEGER PRIMARY KEY, slug TEXT, label TEXT, sort_order INTEGER DEFAULT 0)');
        $this->db->exec('CREATE TABLE teacher_question_marks (id INTEGER PRIMARY KEY, student_id INTEGER, exam_session_id INTEGER, lernito_question_id TEXT, sub_part_index INTEGER NULL, unit_key TEXT, standard_lesson_snapshot TEXT, instructor_id INTEGER, classroom_id INTEGER, referral_id INTEGER)');
        $this->db->exec('CREATE TABLE teacher_question_mark_tags (mark_id INTEGER, tag_id INTEGER)');
        $this->db->exec('CREATE TABLE notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, recipient_user_id INTEGER NOT NULL, type TEXT NOT NULL, title TEXT NOT NULL, body TEXT NULL, payload_json TEXT NULL, read_at TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $this->db->exec('CREATE TABLE lernito_generated_pdfs (id INTEGER PRIMARY KEY AUTOINCREMENT, artifact_id TEXT UNIQUE, shelf_id INTEGER, kind TEXT, student_id INTEGER NULL, student_name TEXT NULL, display_title TEXT NULL, file_name TEXT, download_file_name TEXT NULL, size_bytes INTEGER DEFAULT 0, sha256 TEXT NULL, records_hash TEXT NULL, cache_key TEXT NULL, duration_label TEXT NULL, exam_date_label TEXT NULL, published_to_students INTEGER DEFAULT 0, linked_students_json TEXT NULL, generated_by_user_id INTEGER NULL, generated_at TEXT)');
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    public function testNotificationsRespectOwnershipAndTriggerOnReferralEvents(): void
    {
        $this->db->exec("INSERT INTO users (id, role, linked_id) VALUES (501, 'teacher', 11), (502, 'teacher', 12)");
        $repo = new NotificationRepository($this->db);
        $svc = new NotificationService($repo);

        $svc->notifyReferralCreated([
            'id' => 77,
            'daily_session_id' => 3,
            'student_id' => 10,
            'student_name' => 'علی رضایی',
            'classroom_id' => 5,
            'classroom_name' => 'فیزیک',
            'instructor_id' => 11,
            'exam_session_id' => 41,
        ]);

        $t1 = $svc->listForUser(501);
        $t2 = $svc->listForUser(502);

        self::assertSame(1, $t1['unread_count']);
        self::assertStringContainsString('علی رضایی', (string) $t1['notifications'][0]['body']);
        self::assertSame(41, $t1['notifications'][0]['payload']['exam_session_id']);
        self::assertSame(0, $t2['unread_count']);
        self::assertSame([], $t2['notifications']);

        // Other teacher cannot mark teacher 1's notification read
        $notifId = $t1['notifications'][0]['id'];
        self::assertFalse($svc->markRead($notifId, 502));
        self::assertTrue($svc->markRead($notifId, 501));
        self::assertSame(0, $svc->listForUser(501)['unread_count']);
    }

    public function testExamDetailsReturnsPreliminaryThenFinalStageWithRemedialFeedbacksAndMarks(): void
    {
        $this->db->exec("INSERT INTO students VALUES (10, 'سارا احمدی', 12, 'تجربی')");
        $this->db->exec("INSERT INTO instructors VALUES (11, 'استاد محمدی')");
        $this->db->exec("INSERT INTO tutoring_classrooms VALUES (5, 'فیزیک کنکور', 11)");
        $this->db->exec("INSERT INTO classroom_lessons (classroom_id, standard_lesson) VALUES (5, 'فیزیک')");
        $this->db->exec("INSERT INTO daily_sessions VALUES (1, '2026-12-28', 'open')");
        $this->db->exec("INSERT INTO exam_sessions VALUES (41, 10, 7, '2026-12-28', 'آزمون هفته', 'motevasete2', 10, 0, 0, 0, 0, '2026-12-28 08:00:00')");
        $grading = json_encode([
            'per_question' => [
                ['position' => 12, 'question_id' => 'q_12', 'sub_part_index' => null, 'chapter' => 'حرکت‌شناسی'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $this->db->exec("INSERT INTO exam_answer_sheets VALUES (41, 10, 'applied', '{$grading}')");
        $this->db->exec("INSERT INTO exam_results (student_id, exam_date, exam_session_id, subject, chapter, total_q, correct, wrong, skipped, percentage, result_source) VALUES (10, '2026-12-28', 41, 'فیزیک', 'حرکت‌شناسی', 20, 12, 4, 4, 53.3, 'electronic')");

        // Preliminary stage (no teacher comments, no counselor comments)
        $prelim = ExamResult::findDetails('2026-12-28', 10, 41);
        self::assertSame('preliminary', $prelim['report_card_stage']);
        self::assertSame([], $prelim['remedial_feedbacks']);

        // Add completed referral with teacher opinion and marked question + tag
        $this->db->exec("INSERT INTO remedial_referrals VALUES (90, 1, 10, 5, 41, 'completed', 'تمرین بیشتر روی نمودار سرعت-زمان', '2026-12-28 11:00:00', 501)");
        $this->db->exec("INSERT INTO question_mark_tags VALUES (1, 'carelessness', 'بی‌دقتی', 1)");
        $this->db->exec("INSERT INTO teacher_question_marks VALUES (200, 10, 41, 'q_12', NULL, 'single', 'فیزیک', 11, 5, 90)");
        $this->db->exec("INSERT INTO teacher_question_mark_tags VALUES (200, 1)");

        $final = ExamResult::findDetails('2026-12-28', 10, 41);
        self::assertSame('final', $final['report_card_stage']);
        self::assertCount(1, $final['remedial_feedbacks']);
        self::assertSame('استاد محمدی', $final['remedial_feedbacks'][0]['instructor_name']);
        self::assertSame(['فیزیک'], $final['remedial_feedbacks'][0]['lessons']);
        self::assertSame('تمرین بیشتر روی نمودار سرعت-زمان', $final['remedial_feedbacks'][0]['teacher_comment']);
        self::assertSame(12, $final['remedial_feedbacks'][0]['marked_questions'][0]['position']);
        self::assertSame(['بی‌دقتی'], $final['remedial_feedbacks'][0]['marked_questions'][0]['tags']);
    }

    public function testPersonalizedStudentQuestionPdfLookupIsStrictlyStudentScoped(): void
    {
        $repo = new LernitoGeneratedPdfRepository($this->db);
        $repo->upsert([
            'artifact_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'shelf_id' => 7,
            'kind' => 'question',
            'student_id' => 10,
            'student_name' => 'علی رضایی',
            'file_name' => 'علی رضایی - 1405-10-07 - aaaaaaaa.pdf',
            'download_file_name' => 'علی رضایی - 1405-10-07.pdf',
            'published_to_students' => true,
            'generated_at' => '2026-12-28T10:00:00Z',
        ]);

        $mine = $repo->findStudentQuestionPdf(7, 10);
        $other = $repo->findStudentQuestionPdf(7, 99);

        self::assertNotNull($mine);
        self::assertSame('علی رضایی - 1405-10-07.pdf', $mine['download_file_name']);
        self::assertNull($other);
    }

    public function testListStudentExamsScopesStrictlyToReferredExamSessionOrDate(): void
    {
        $this->db->exec('CREATE TABLE tutoring_teacher_status_log (id INTEGER PRIMARY KEY AUTOINCREMENT, instructor_id INTEGER, status TEXT, status_date TEXT, ended_at TEXT NULL)');
        $this->db->exec("INSERT INTO users (id, role, linked_id) VALUES (501, 'teacher', 11)");
        $this->db->exec("INSERT INTO students VALUES (10, 'سارا احمدی', 12, 'تجربی')");
        $this->db->exec("INSERT INTO instructors VALUES (11, 'استاد محمدی')");
        $this->db->exec("INSERT INTO tutoring_classrooms VALUES (5, 'علوم و فیزیک', 11)");
        $this->db->exec("INSERT INTO classroom_lessons (classroom_id, standard_lesson) VALUES (5, 'فیزیک')");
        $this->db->exec("INSERT INTO daily_sessions VALUES (1, '2026-12-28', 'open'), (2, '2026-12-20', 'closed')");

        // Session 41: exact session linked to referral 90 (on 2026-12-28)
        // Session 42: another shelf on the SAME date (must NOT appear when referral 90 links to 41)
        // Session 43: older shelf from 2026-12-20 (must NOT appear for referral 90 or fallback referral 91)
        $this->db->exec("INSERT INTO exam_sessions VALUES
            (41, 10, 7, '2026-12-28', 'شلف جلسه امروز', 'motevasete2', 10, 0, 0, 0, 0, '2026-12-28 08:00:00'),
            (42, 10, 8, '2026-12-28', 'راهنمایی پایه 8 علوم', 'motevasete1', 10, 0, 0, 0, 0, '2026-12-28 07:00:00'),
            (43, 10, 9, '2026-12-20', 'شلف هفته قبل', 'motevasete2', 10, 0, 0, 0, 0, '2026-12-20 08:00:00')");
        $this->db->exec("INSERT INTO exam_answer_sheets VALUES (41, 10, 'applied', '{}'), (42, 10, 'applied', '{}'), (43, 10, 'applied', '{}')");
        $this->db->exec("INSERT INTO remedial_referrals VALUES
            (90, 1, 10, 5, 41, 'referred', NULL, NULL, NULL),
            (91, 1, 10, 5, NULL, 'referred', NULL, NULL, NULL)");

        $svc = new TeacherQuestionService($this->db);
        $teacher = (object) ['id' => 501, 'sub' => 501, 'role' => 'teacher', 'instructor_id' => 11];

        // Linked exam_session_id -> ONLY session 41
        $linked = $svc->listStudentExams($teacher, 10, ['referral_id' => 90]);
        self::assertSame([41], array_column($linked['exams'], 'exam_session_id'));

        // Unlinked referral -> falls back to daily_session.session_date (2026-12-28), excludes 2026-12-20
        $fallback = $svc->listStudentExams($teacher, 10, ['referral_id' => 91]);
        self::assertSame([42, 41], array_column($fallback['exams'], 'exam_session_id'));

        // Direct access to a different exam_session_id under linked referral 90 -> 403
        $this->expectException(\App\Core\ApiException::class);
        $this->expectExceptionCode(403);
        $svc->getExamQuestions($teacher, 42, ['referral_id' => 90]);
    }
}
