<?php

declare(strict_types=1);

namespace Tests\Modules\Mcp;

use App\Core\ApiException;
use App\Modules\Mcp\McpAnalyticsService;
use PDO;
use PHPUnit\Framework\TestCase;

final class McpAnalyticsServiceTest extends TestCase
{
    private PDO $pdo;
    private McpAnalyticsService $service;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec("
            CREATE TABLE students (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                grade INTEGER NOT NULL,
                field TEXT,
                phone TEXT,
                national_id TEXT,
                chat_id INTEGER,
                is_active INTEGER DEFAULT 1,
                supporter_id INTEGER,
                created_at TEXT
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
            CREATE TABLE daily_sessions (
                id INTEGER PRIMARY KEY,
                session_date TEXT NOT NULL,
                template_id INTEGER,
                status TEXT DEFAULT 'closed',
                opened_at TEXT,
                closed_at TEXT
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
            CREATE TABLE sms_log (
                id INTEGER PRIMARY KEY,
                purpose TEXT NOT NULL,
                receptor TEXT NOT NULL,
                text TEXT NOT NULL,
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
                ip_address TEXT,
                details TEXT,
                created_at TEXT NOT NULL
            );
            CREATE TABLE users (
                id INTEGER PRIMARY KEY,
                role TEXT NOT NULL,
                is_active INTEGER DEFAULT 1,
                phone TEXT,
                password_hash TEXT
            );
        ");

        $this->pdo->exec("
            INSERT INTO users (id, role, is_active, phone, password_hash)
            VALUES (1, 'admin', 1, '09120000000', 'secret-hash'),
                   (2, 'admin', 0, '09120000001', 'secret-hash-2');
            INSERT INTO students (id, name, grade, field, phone, national_id, chat_id, is_active, created_at)
            VALUES (1, 'سارا احمدی', 12, 'تجربی', '09121234567', '0011223344', 555, 1, '2026-10-01 08:00:00');

            INSERT INTO exam_results (id, student_id, exam_date, subject, chapter, total_q, correct, wrong, skipped, result_source, percentage)
            VALUES
              (1, 1, '2026-12-01', 'فیزیک', 'سینماتیک', 30, 15, 6, 9, 'electronic', 43.33),
              (2, 1, '2026-12-15', 'فیزیک', 'دینامیک', 30, 21, 3, 6, 'electronic', 66.67);

            INSERT INTO daily_sessions (id, session_date, status, opened_at)
            VALUES (10, '2026-12-10', 'closed', '2026-12-10 08:00:00');

            INSERT INTO remedial_referrals (id, daily_session_id, student_id, classroom_id, status, teacher_comment)
            VALUES (100, 10, 1, 2, 'completed', 'پیشرفت خوب، تماس با 09129998877');

            INSERT INTO sms_log (id, purpose, receptor, text, segments, provider, status, provider_cost, created_at)
            VALUES (1, 'exam_result', '09121234567', 'متن محرمانه', 2, 'kavenegar', 'delivered', 1200, '2026-12-15 10:00:00');

            INSERT INTO staff_activity_logs (id, actor_user_id, actor_role, actor_name, module, action, summary, http_method, endpoint, status_code, ip_address, details, created_at)
            VALUES (1, 1, 'admin', 'مدیر کل', 'students', 'update', 'ویرایش دانش‌آموز', 'PUT', '/api/v1/students/1', 200, '1.2.3.4', '{\"request\":{\"phone\":\"09121234567\",\"name\":\"سارا\"}}', '2026-12-15 12:00:00');
        ");

        $this->service = new McpAnalyticsService($this->pdo);
    }

    public function testStudentsListExcludesAllPiiColumns(): void
    {
        $res = $this->service->listStudents();
        $this->assertCount(1, $res['data']);
        $student = $res['data'][0];
        $this->assertSame('سارا احمدی', $student['name']);
        $this->assertArrayNotHasKey('phone', $student);
        $this->assertArrayNotHasKey('national_id', $student);
        $this->assertArrayNotHasKey('chat_id', $student);
    }

    public function testReferralsPreserveCommentWithEmbeddedPhoneMasked(): void
    {
        $res = $this->service->referrals(['from' => '2026-12-01', 'to' => '2026-12-30']);
        $this->assertCount(1, $res['data']);
        $comment = $res['data'][0]['teacher_comment'];
        $this->assertStringContainsString('پیشرفت خوب', $comment);
        $this->assertStringNotContainsString('09129998877', $comment);
        $this->assertStringContainsString('[PHONE]', $comment);
    }

    public function testSmsStatsExposesAggregatesOnly(): void
    {
        $res = $this->service->smsStats(['from' => '2026-12-01', 'to' => '2026-12-30']);
        $this->assertSame(1, $res['total_messages']);
        $this->assertSame(2, $res['total_segments']);
        $this->assertSame(1200.0, $res['total_cost']);
        $json = json_encode($res, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('09121234567', (string) $json);
        $this->assertStringNotContainsString('متن محرمانه', (string) $json);
    }

    public function testActivityLogsStripIpAndRedactNestedPhone(): void
    {
        $res = $this->service->activityLogs(['from' => '2026-12-01', 'to' => '2026-12-30']);
        $log = $res['recent'][0];
        $this->assertArrayNotHasKey('ip_address', $log);
        $this->assertSame('[REDACTED]', $log['details']['request']['phone']);
        $this->assertSame('سارا', $log['details']['request']['name']);
    }

    public function testDateRangeOver400DaysIsRejected(): void
    {
        $this->expectException(ApiException::class);
        $this->service->examResults(['from' => '2025-01-01', 'to' => '2026-12-30']);
    }

    public function testAdminStatusReturnsMinimalActiveStateWithoutPii(): void
    {
        $active = $this->service->adminStatus(1);
        $this->assertSame(['id' => 1, 'role' => 'admin', 'is_active' => true], $active);

        $inactive = $this->service->adminStatus(2);
        $this->assertSame(['id' => 2, 'role' => 'admin', 'is_active' => false], $inactive);
    }
}
