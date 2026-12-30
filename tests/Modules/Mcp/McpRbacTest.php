<?php

declare(strict_types=1);

namespace Tests\Modules\Mcp;

use App\Core\ApiException;
use App\Modules\Mcp\McpActorContext;
use App\Modules\Mcp\McpAnalyticsService;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class McpRbacTest extends TestCase
{
    private PDO $pdo;
    private ServerRequestFactory $requestFactory;

    protected function setUp(): void
    {
        $this->requestFactory = new ServerRequestFactory();
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY,
                role TEXT NOT NULL,
                is_active INTEGER DEFAULT 1,
                linked_id INTEGER
            );
            CREATE TABLE supporters (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                is_active INTEGER DEFAULT 1
            );
            CREATE TABLE students (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                grade INTEGER NOT NULL,
                field TEXT,
                is_active INTEGER DEFAULT 1,
                supporter_id TEXT,
                created_at TEXT
            );
            CREATE TABLE student_supporter_assignments (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                supporter_id INTEGER NOT NULL,
                is_active INTEGER DEFAULT 1
            );
            CREATE TABLE exam_results (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                exam_session_id INTEGER,
                exam_date TEXT NOT NULL,
                subject TEXT NOT NULL,
                chapter TEXT,
                total_q INTEGER NOT NULL,
                correct INTEGER NOT NULL,
                wrong INTEGER NOT NULL,
                skipped INTEGER NOT NULL,
                result_source TEXT DEFAULT 'electronic',
                percentage REAL
            );
            CREATE TABLE exam_sessions (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                shelf_id INTEGER NOT NULL,
                shelf_name_snapshot TEXT,
                exam_date TEXT NOT NULL,
                total_questions INTEGER DEFAULT 10,
                skipped_descriptive INTEGER DEFAULT 0,
                missing_question_count INTEGER DEFAULT 0,
                is_incomplete INTEGER DEFAULT 0,
                has_unclassified_topics INTEGER DEFAULT 0
            );
            CREATE TABLE lernito_shelves (
                id INTEGER PRIMARY KEY,
                lernito_id TEXT,
                account TEXT,
                name TEXT,
                record_count INTEGER DEFAULT 0
            );
            CREATE TABLE lernito_questions (
                id INTEGER PRIMARY KEY,
                lernito_id TEXT,
                difficulty INTEGER,
                primary_ref_type TEXT,
                primary_ref_kind TEXT,
                has_bug_report INTEGER DEFAULT 0,
                is_buggy INTEGER DEFAULT 0
            );
            CREATE TABLE student_shelves (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                shelf_id INTEGER NOT NULL
            );
            CREATE TABLE online_exams (
                id INTEGER PRIMARY KEY,
                title TEXT NOT NULL,
                exam_date TEXT NOT NULL,
                source_type TEXT DEFAULT 'lernito_shelf',
                allowed_mode TEXT DEFAULT 'both',
                question_count INTEGER DEFAULT 10,
                duration_minutes INTEGER DEFAULT 30,
                answers_released INTEGER DEFAULT 1,
                answers_released_at TEXT
            );
            CREATE TABLE online_exam_assignments (
                id INTEGER PRIMARY KEY,
                online_exam_id INTEGER NOT NULL,
                student_id INTEGER NOT NULL,
                status TEXT NOT NULL,
                selected_mode TEXT,
                started_at TEXT,
                submitted_at TEXT,
                correct_count INTEGER DEFAULT 0,
                wrong_count INTEGER DEFAULT 0,
                blank_count INTEGER DEFAULT 0,
                percentage REAL,
                exam_session_id INTEGER
            );
            CREATE TABLE daily_sessions (
                id INTEGER PRIMARY KEY,
                session_date TEXT NOT NULL,
                template_id INTEGER,
                status TEXT DEFAULT 'closed',
                opened_at TEXT,
                closed_at TEXT
            );
            CREATE TABLE daily_session_students (
                id INTEGER PRIMARY KEY,
                daily_session_id INTEGER NOT NULL,
                student_id INTEGER NOT NULL,
                attendance_status TEXT DEFAULT 'present',
                exam_started_at TEXT,
                removed_at TEXT
            );
            CREATE TABLE remedial_referrals (
                id INTEGER PRIMARY KEY,
                daily_session_id INTEGER NOT NULL,
                student_id INTEGER NOT NULL,
                classroom_id INTEGER NOT NULL,
                exam_session_id INTEGER,
                tutoring_session_id INTEGER,
                status TEXT NOT NULL,
                referred_at TEXT,
                no_show_at TEXT,
                teacher_comment TEXT
            );
            CREATE TABLE daily_attendance (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                attendance_date TEXT NOT NULL,
                field TEXT,
                status TEXT NOT NULL,
                removed_at TEXT
            );
            CREATE TABLE tuition_terms (
                id INTEGER PRIMARY KEY,
                subscription_id INTEGER NOT NULL,
                course_id INTEGER,
                term_number INTEGER DEFAULT 1,
                start_date TEXT,
                end_date TEXT,
                due_date TEXT NOT NULL,
                amount INTEGER NOT NULL,
                status TEXT DEFAULT 'open',
                adjustment_reason TEXT
            );
            CREATE TABLE subscriptions (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                course_id INTEGER DEFAULT 1
            );
            CREATE TABLE tuition_payments (
                id INTEGER PRIMARY KEY,
                term_id INTEGER NOT NULL,
                amount INTEGER NOT NULL,
                paid_on TEXT NOT NULL,
                method TEXT DEFAULT 'card',
                kind TEXT DEFAULT 'payment'
            );
            CREATE TABLE appointments (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                appointment_date TEXT NOT NULL,
                start_time TEXT NOT NULL,
                end_time TEXT,
                status TEXT DEFAULT 'scheduled',
                type TEXT,
                description TEXT
            );
            CREATE TABLE sms_log (
                id INTEGER PRIMARY KEY,
                purpose TEXT NOT NULL,
                segments INTEGER DEFAULT 1,
                provider TEXT NOT NULL,
                status TEXT NOT NULL,
                provider_cost REAL DEFAULT 0,
                created_at TEXT NOT NULL
            );
            CREATE TABLE staff_activity_logs (
                id INTEGER PRIMARY KEY,
                actor_user_id INTEGER NOT NULL,
                actor_role TEXT NOT NULL,
                actor_name TEXT,
                module TEXT NOT NULL,
                action TEXT NOT NULL,
                target_type TEXT,
                target_id TEXT,
                summary TEXT NOT NULL,
                http_method TEXT NOT NULL,
                endpoint TEXT NOT NULL,
                status_code INTEGER NOT NULL,
                details TEXT,
                created_at TEXT NOT NULL
            );
            CREATE TABLE teacher_checkins (
                id INTEGER PRIMARY KEY,
                daily_session_id INTEGER NOT NULL,
                instructor_id INTEGER NOT NULL,
                checked_in_at TEXT,
                method TEXT DEFAULT 'qr',
                reason TEXT
            );
            CREATE TABLE instructors (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL
            );
            CREATE TABLE teacher_question_marks (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                instructor_id INTEGER NOT NULL,
                standard_lesson_snapshot TEXT,
                created_at TEXT NOT NULL
            );
            CREATE TABLE question_mark_tags (
                id INTEGER PRIMARY KEY,
                slug TEXT NOT NULL,
                label TEXT NOT NULL
            );
            CREATE TABLE teacher_question_mark_tags (
                mark_id INTEGER NOT NULL,
                tag_id INTEGER NOT NULL
            );
        ");

        $this->pdo->exec("
            INSERT INTO users (id, role, is_active, linked_id) VALUES
              (1, 'admin', 1, NULL),
              (2, 'internal_manager', 1, NULL),
              (3, 'supporter', 1, 10),
              (4, 'supporter', 1, 20),
              (5, 'supporter', 0, 10),
              (6, 'supporter', 1, 30),
              (7, 'student', 1, 101),
              (8, 'teacher', 1, 1),
              (9, 'student', 1, 105),
              (10, 'student', 1, NULL);

            INSERT INTO supporters (id, name, is_active) VALUES
              (10, 'پشتیبان اول', 1),
              (20, 'پشتیبان دوم', 1),
              (30, 'پشتیبان غیرفعال', 0);

            -- Student 101: assigned to supporter 10 via active assignment
            -- Student 102: legacy students.supporter_id='10', NO assignment row (belongs to 10)
            -- Student 103: legacy students.supporter_id='10', OVERRIDDEN by active assignment to supporter 20 (belongs ONLY to 20)
            -- Student 104: assigned to supporter 20 via active assignment
            INSERT INTO students (id, name, grade, field, is_active, supporter_id, created_at) VALUES
              (101, 'دانش‌آموز الف', 12, 'تجربی', 1, '10', '2026-10-01'),
              (102, 'دانش‌آموز ب', 11, 'ریاضی', 1, '10', '2026-10-02'),
              (103, 'دانش‌آموز ج', 12, 'تجربی', 1, '10', '2026-10-03'),
              (104, 'دانش‌آموز د', 10, 'انسانی', 1, '20', '2026-10-04'),
              (105, 'دانش‌آموز غیرفعال', 12, 'تجربی', 0, NULL, '2026-10-05');

            INSERT INTO student_supporter_assignments (id, student_id, supporter_id, is_active) VALUES
              (1, 101, 10, 1),
              (2, 103, 20, 1),
              (3, 104, 20, 1);

            INSERT INTO exam_results (id, student_id, exam_date, subject, total_q, correct, wrong, skipped, percentage) VALUES
              (1, 101, '2026-12-10', 'فیزیک', 10, 6, 1, 3, 56.67),
              (2, 102, '2026-12-11', 'ریاضی', 10, 5, 2, 3, 43.33),
              (3, 103, '2026-12-12', 'شیمی', 10, 9, 0, 1, 90.00),
              (4, 104, '2026-12-12', 'ادبیات', 10, 4, 3, 3, 30.00);

            INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count) VALUES
              (50, 'l50', 'acc', 'شلف ۱', 10),
              (60, 'l60', 'acc', 'شلف ۲', 10);

            INSERT INTO exam_sessions (id, student_id, shelf_id, shelf_name_snapshot, exam_date) VALUES
              (501, 101, 50, 'شلف ۱', '2026-12-10'),
              (502, 104, 60, 'شلف ۲', '2026-12-12');

            INSERT INTO online_exams (id, title, exam_date) VALUES
              (701, 'آزمون مشترک', '2026-12-10'),
              (702, 'آزمون فقط پشتیبان ۲', '2026-12-11');

            INSERT INTO online_exam_assignments (id, online_exam_id, student_id, status, percentage) VALUES
              (1, 701, 101, 'submitted', 60.0),
              (2, 701, 104, 'submitted', 90.0),
              (3, 702, 104, 'submitted', 80.0);

            INSERT INTO daily_sessions (id, session_date, status) VALUES
              (801, '2026-12-10', 'closed'),
              (802, '2026-12-11', 'closed');

            INSERT INTO daily_session_students (id, daily_session_id, student_id, attendance_status) VALUES
              (1, 801, 101, 'present'),
              (2, 801, 104, 'absent'),
              (3, 802, 104, 'present');

            INSERT INTO remedial_referrals (id, daily_session_id, student_id, classroom_id, status, teacher_comment) VALUES
              (1, 801, 101, 1, 'completed', 'مبحث دینامیک نیاز به تمرین بیشتر دارد 09121234567'),
              (2, 801, 104, 1, 'no_show', 'غیبت'),
              (3, 802, 104, 1, 'referred', 'ارجاع جدید');

            INSERT INTO daily_attendance (id, student_id, attendance_date, field, status) VALUES
              (1, 101, '2026-12-10', 'تجربی', 'present'),
              (2, 104, '2026-12-10', 'انسانی', 'absent');

            INSERT INTO subscriptions (id, student_id) VALUES (1, 101), (2, 104);
            INSERT INTO tuition_terms (id, subscription_id, due_date, amount, status) VALUES
              (1, 1, '2026-12-15', 1000000, 'open'),
              (2, 2, '2026-12-15', 2000000, 'open');
            INSERT INTO tuition_payments (id, term_id, amount, paid_on) VALUES (1, 1, 500000, '2026-12-10');

            INSERT INTO appointments (id, student_id, appointment_date, start_time, status) VALUES
              (1, 101, '2026-12-12', '10:00', 'scheduled');

            INSERT INTO sms_log (id, purpose, segments, provider, status, provider_cost, created_at) VALUES
              (1, 'otp', 1, 'kavenegar', 'sent', 100, '2026-12-10 08:00:00');

            INSERT INTO staff_activity_logs (id, actor_user_id, actor_role, module, action, summary, http_method, endpoint, status_code, created_at) VALUES
              (1, 1, 'admin', 'auth', 'login', 'ok', 'POST', '/login', 200, '2026-12-10 08:00:00');

            INSERT INTO teacher_checkins (id, daily_session_id, instructor_id, checked_in_at, method) VALUES
              (1, 801, 1, '2026-12-10 08:00:00', 'qr');

            INSERT INTO instructors (id, name) VALUES (1, 'دبیر نمونه');
            INSERT INTO question_mark_tags (id, slug, label) VALUES (1, 'carelessness', 'بی‌دقتی');
            INSERT INTO teacher_question_marks (id, student_id, instructor_id, standard_lesson_snapshot, created_at) VALUES
              (1, 101, 1, 'فیزیک', '2026-12-10 09:00:00'),
              (2, 104, 1, 'ریاضی', '2026-12-10 09:00:00');
            INSERT INTO teacher_question_mark_tags (mark_id, tag_id) VALUES (1, 1), (2, 1);
        ");
    }

    private function req(?string $actorId = null, ?string $actorRole = null)
    {
        $r = $this->requestFactory->createServerRequest('GET', '/api/v1/mcp/overview');
        if ($actorId !== null) {
            $r = $r->withHeader(McpActorContext::HEADER_ACTOR_ID, $actorId);
        }
        if ($actorRole !== null) {
            $r = $r->withHeader(McpActorContext::HEADER_ACTOR_ROLE, $actorRole);
        }
        return $r;
    }

    private function serviceFor(string $actorId, string $actorRole): McpAnalyticsService
    {
        $actor = McpActorContext::resolve($this->req($actorId, $actorRole), $this->pdo);
        return new McpAnalyticsService($this->pdo, null, $actor);
    }

    private function assertForbidden(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected ApiException 403 FORBIDDEN');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getHttpStatus());
        }
    }

    public function testActorResolutionAndSupporterOverride(): void
    {
        // Absent header -> unrestricted service admin
        $svcAdmin = McpActorContext::resolve($this->req(), $this->pdo);
        $this->assertTrue($svcAdmin->isAdmin());
        $this->assertNull($svcAdmin->allowedStudentIds);

        // Supporter 1 (linked_id=10): gets 101 (assignment) + 102 (legacy), NOT 103 (overridden to 20) or 104
        $sup1 = McpActorContext::resolve($this->req('3', 'supporter'), $this->pdo);
        $this->assertTrue($sup1->isSupporter());
        $this->assertSame(10, $sup1->supporterId);
        $this->assertSame([101, 102], $sup1->allowedStudentIds);

        // Supporter 2 (linked_id=20): gets 103 (override) + 104
        $sup2 = McpActorContext::resolve($this->req('4', 'supporter'), $this->pdo);
        $this->assertSame([103, 104], $sup2->allowedStudentIds);

        // Supporter linked to inactive supporters row gets empty scope []
        $supInactiveRow = McpActorContext::resolve($this->req('6', 'supporter'), $this->pdo);
        $this->assertSame([], $supInactiveRow->allowedStudentIds);

        // Active student 7 -> linked to student 101 only
        $st = McpActorContext::resolve($this->req('7', 'student'), $this->pdo);
        $this->assertTrue($st->isStudent());
        $this->assertSame(101, $st->studentId);
        $this->assertSame([101], $st->allowedStudentIds);
        $this->assertFalse($st->canAccessExamBuilder());
        $this->assertFalse($st->canAccessStaffAnalytics());

        // Negative cases
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('abc', 'admin'), $this->pdo));
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('0', 'admin'), $this->pdo));
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('', 'admin'), $this->pdo));
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('999', 'admin'), $this->pdo));
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('5', 'supporter'), $this->pdo)); // inactive user
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('8', 'teacher'), $this->pdo));   // teacher role
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('9', 'student'), $this->pdo));   // inactive student row
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('10', 'student'), $this->pdo));  // unlinked student user
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('3', 'admin'), $this->pdo));     // role spoofing header
        $this->assertForbidden(fn () => McpActorContext::resolve($this->req('7', 'admin'), $this->pdo));     // student spoofing admin
    }

    public function testAdminHasFullAccessIncludingTuition(): void
    {
        $svc = $this->serviceFor('1', 'admin');
        $ov = $svc->overview(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame(4, $ov['students']['active']);
        $this->assertNotNull($ov['tuition']);
        $this->assertSame(3000000, $ov['tuition']['total_billed']);

        $profile = $svc->studentProfile(104, ['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertNotNull($profile['tuition']);
        $this->assertSame(2000000, $profile['tuition']['total_amount']);

        $this->assertArrayHasKey('total_messages', $svc->smsStats(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertArrayHasKey('total_logs', $svc->activityLogs(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertArrayHasKey('records', $svc->teacherAttendance(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertArrayHasKey('items', $svc->appointments(['from' => '2026-12-01', 'to' => '2026-12-20']));
    }

    public function testInternalManagerScopeAndDeniedEndpoints(): void
    {
        $svc = $this->serviceFor('2', 'internal_manager');

        // Sees all students & appointments, NO tuition snapshot
        $ov = $svc->overview(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame(4, $ov['students']['active']);
        $this->assertNull($ov['tuition']);

        $profile = $svc->studentProfile(104, ['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertNull($profile['tuition']);
        $this->assertSame(104, $profile['student']['id']);

        $appts = $svc->appointments(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertCount(1, $appts['items']);

        // Denied admin-only endpoints
        $this->assertForbidden(fn () => $svc->tuitionSummary(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->tuitionTerms([]));
        $this->assertForbidden(fn () => $svc->smsStats(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->activityLogs(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->teacherAttendance(['from' => '2026-12-01', 'to' => '2026-12-20']));
    }

    public function testSupporterStrictIsolationAndDeniedEndpoints(): void
    {
        $svc = $this->serviceFor('3', 'supporter');

        // Overview scoped to [101, 102], tuition null
        $ov = $svc->overview(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame(2, $ov['students']['active']);
        $this->assertSame(2, $ov['exams']['rows_count']);
        $this->assertSame(1, $ov['remedial']['sessions_count']);
        $this->assertSame(1, $ov['remedial']['total_referrals']);
        $this->assertNull($ov['tuition']);

        // Student list strictly [101, 102]; querying another supporter_id -> 403
        $students = $svc->listStudents([]);
        $sIds = array_column($students['data'], 'id');
        sort($sIds);
        $this->assertSame([101, 102], $sIds);
        $this->assertForbidden(fn () => $svc->listStudents(['supporter_id' => 20]));

        // Own student profile works (with tuition=null); other supporter's student -> 403
        $p101 = $svc->studentProfile(101, ['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertNull($p101['tuition']);
        $this->assertForbidden(fn () => $svc->studentProfile(103, ['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->studentProfile(104, ['from' => '2026-12-01', 'to' => '2026-12-20']));

        // Exam results & analytics strictly scoped; foreign student_id -> 403
        $er = $svc->examResults(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $erSids = array_column($er['data'], 'student_id');
        sort($erSids);
        $this->assertSame([101, 102], $erSids);
        $this->assertForbidden(fn () => $svc->examResults(['student_id' => 104, 'from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->examSubjectAnalytics(['student_id' => 104, 'from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->examSessions(['student_id' => 104, 'from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->referrals(['student_id' => 104, 'from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->studentAttendance(['student_id' => 104, 'from' => '2026-12-01', 'to' => '2026-12-20']));

        // Online exams: sees only 701 with scoped counts (1 assigned, avg 60.0 NOT 75.0)
        $oe = $svc->onlineExams(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertCount(1, $oe['data']);
        $this->assertSame(701, $oe['data'][0]['id']);
        $this->assertSame(1, $oe['data'][0]['assigned_count']);
        $this->assertSame(60.0, $oe['data'][0]['avg_percentage']);

        // Online exam detail: 701 shows only student 101; 702 -> 403
        $oed = $svc->onlineExamDetail(701);
        $this->assertSame([101], array_column($oed['participants'], 'student_id'));
        $this->assertSame(60.0, $oed['stats']['avg_percentage']);
        $this->assertForbidden(fn () => $svc->onlineExamDetail(702));

        // Daily sessions: only 801, counts scoped to student 101 only
        $ds = $svc->dailySessions(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertCount(1, $ds['data']);
        $this->assertSame(801, $ds['data'][0]['id']);
        $this->assertSame(1, $ds['data'][0]['student_count']);
        $this->assertSame(1, $ds['data'][0]['present_count']);
        $this->assertSame(0, $ds['data'][0]['absent_count']);
        $this->assertSame(1, $ds['data'][0]['referral_count']);
        $this->assertSame(0, $ds['data'][0]['no_show_count']);

        // Shelf difficulty profile: allowed for own session/shelf, 403 for foreign
        $this->assertSame(501, $svc->shelfDifficultyProfile(['exam_session_id' => 501])['exam_session']['id']);
        $this->assertSame(50, $svc->shelfDifficultyProfile(['shelf_id' => 50])['shelf']['id']);
        $this->assertForbidden(fn () => $svc->shelfDifficultyProfile(['exam_session_id' => 502]));
        $this->assertForbidden(fn () => $svc->shelfDifficultyProfile(['shelf_id' => 60]));

        // Student attendance & referrals scoped
        $att = $svc->studentAttendance(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame([101], array_column($att['by_student'], 'student_id'));
        $refs = $svc->referrals(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame([101], array_column($refs['data'], 'student_id'));

        // All restricted endpoints -> 403
        $this->assertForbidden(fn () => $svc->tuitionSummary(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->tuitionTerms([]));
        $this->assertForbidden(fn () => $svc->smsStats(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->activityLogs(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->teacherAttendance(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->appointments(['from' => '2026-12-01', 'to' => '2026-12-20']));
    }

    public function testStudentStrictSelfOnlyIsolationAndDeniedEndpoints(): void
    {
        $svc = $this->serviceFor('7', 'student');

        // adminStatus reflects students.is_active=0 as is_active=false for revocation
        $this->assertTrue($svc->adminStatus(7)['is_active']);
        $this->assertFalse($svc->adminStatus(9)['is_active']);
        $this->assertFalse($svc->adminStatus(10)['is_active']);

        // me() returns minimal self identity
        $me = $svc->me();
        $this->assertSame(7, $me['user_id']);
        $this->assertSame('student', $me['role']);
        $this->assertSame(101, $me['student_id']);
        $this->assertSame('دانش‌آموز الف', $me['name']);

        // Denied staff/academy/ops/financial endpoints
        $this->assertForbidden(fn () => $svc->overview(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->listStudents([]));
        $this->assertForbidden(fn () => $svc->examCohortAnalytics(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->dailySessions(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->referralEffectiveness(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->appointments(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->tuitionSummary(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->tuitionTerms([]));
        $this->assertForbidden(fn () => $svc->smsStats(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->activityLogs(['from' => '2026-12-01', 'to' => '2026-12-20']));
        $this->assertForbidden(fn () => $svc->teacherAttendance(['from' => '2026-12-01', 'to' => '2026-12-20']));

        // Own profile succeeds with tuition=null; foreign profile -> 403
        $p101 = $svc->studentProfile(101, ['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame(101, $p101['student']['id']);
        $this->assertNull($p101['tuition']);
        $this->assertForbidden(fn () => $svc->studentProfile(102, ['from' => '2026-12-01', 'to' => '2026-12-20']));

        // Exam results & attendance strictly self only; foreign student_id -> 403
        $er = $svc->examResults(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame([101], array_column($er['data'], 'student_id'));
        $this->assertForbidden(fn () => $svc->examResults(['student_id' => 104, 'from' => '2026-12-01', 'to' => '2026-12-20']));

        $att = $svc->studentAttendance(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame([101], array_column($att['by_student'], 'student_id'));

        // Online exams strictly self only
        $oe = $svc->onlineExams(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertCount(1, $oe['data']);
        $this->assertSame(701, $oe['data'][0]['id']);
        $this->assertSame(1, $oe['data'][0]['assigned_count']);
        $this->assertSame(60.0, $oe['data'][0]['avg_percentage']);
        $oed = $svc->onlineExamDetail(701);
        $this->assertSame([101], array_column($oed['participants'], 'student_id'));
        $this->assertForbidden(fn () => $svc->onlineExamDetail(702));

        // Referrals: own only WITH scrubbed teacher_comment (phone masked)
        $refs = $svc->referrals(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame([101], array_column($refs['data'], 'student_id'));
        $this->assertStringContainsString('دینامیک', (string) $refs['data'][0]['teacher_comment']);
        $this->assertStringNotContainsString('09121234567', (string) $refs['data'][0]['teacher_comment']);

        // Teacher marks: own tags & lessons allowed, by_instructor MUST be empty, instructor_id filter -> 403
        $tm = $svc->teacherMarksAnalytics(['from' => '2026-12-01', 'to' => '2026-12-20']);
        $this->assertSame(1, $tm['total_marks']);
        $this->assertSame('carelessness', $tm['by_tag'][0]['slug']);
        $this->assertSame('فیزیک', $tm['by_lesson'][0]['lesson']);
        $this->assertSame([], $tm['by_instructor']);
        $this->assertForbidden(fn () => $svc->teacherMarksAnalytics(['instructor_id' => 1, 'from' => '2026-12-01', 'to' => '2026-12-20']));

        // Shelf difficulty profile: allowed for own session/shelf, 403 for foreign
        $this->assertSame(501, $svc->shelfDifficultyProfile(['exam_session_id' => 501])['exam_session']['id']);
        $this->assertForbidden(fn () => $svc->shelfDifficultyProfile(['exam_session_id' => 502]));
        $this->assertForbidden(fn () => $svc->shelfDifficultyProfile(['shelf_id' => 60]));
    }
}
