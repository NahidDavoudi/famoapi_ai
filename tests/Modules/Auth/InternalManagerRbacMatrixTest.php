<?php

declare(strict_types=1);

namespace Tests\Modules\Auth;

use App\Core\Auth;
use App\Core\Authorization;
use App\Core\StudentScope;
use App\Modules\ActivityLogs\ActivityLog;
use App\Modules\Exams\ExamService;
use App\Modules\Students\StudentService;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Full RBAC Matrix + Audit Logging + Non-Regression test suite for the
 * `internal_manager` role across Appointments, Exams, Tuition, Students,
 * and read-only Courses & Subscriptions.
 */
final class InternalManagerRbacMatrixTest extends TestCase
{
    private int $internalManagerUserId = 0;
    private int $supporterUserId = 0;
    private int $teacherUserId = 0;
    private int $adminUserId = 0;
    private int $studentId = 0;
    private int $studentUserId = 0;
    private int $courseId = 0;
    private int $subscriptionId = 0;
    private int $tuitionTermId = 0;
    private int $examResultId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        $this->db->beginTransaction();

        $this->adminUserId = $this->seedUser('admin', '09120001001', 'ادمین تست');
        $this->internalManagerUserId = $this->seedUser('internal_manager', '09120001002', 'مدیر داخلی تست');
        $this->supporterUserId = $this->seedUser('supporter', '09120001003', 'پشتیبان تست');
        $this->teacherUserId = $this->seedUser('teacher', '09120001004', 'مدرس تست');

        $this->studentId = $this->seedStudent([
            'name'        => 'دانش‌آموز ماتریس دسترسی',
            'grade'       => 11,
            'field'       => 'ریاضی',
            'phone'       => '09129998801',
            'national_id' => '0012345679',
        ]);

        $stmt = $this->db->prepare("SELECT id FROM users WHERE linked_id = :sid AND role = 'student' LIMIT 1");
        $stmt->execute([':sid' => $this->studentId]);
        $this->studentUserId = (int) $stmt->fetchColumn();

        $this->db->prepare(
            "INSERT INTO courses (title, slug, price, is_active, created_at)
             VALUES ('دوره تست ماتریس', :slug, 1500000, 1, NOW())"
        )->execute([':slug' => 'matrix-course-' . uniqid()]);
        $this->courseId = (int) $this->db->lastInsertId();

        $this->db->prepare(
            "INSERT INTO course_subscriptions (student_id, course_id, status, is_active, monthly_fee, created_at)
             VALUES (:sid, :cid, 'active', 1, 1500000, NOW())"
        )->execute([':sid' => $this->studentId, ':cid' => $this->courseId]);
        $this->subscriptionId = (int) $this->db->lastInsertId();

        $this->db->prepare(
            "INSERT INTO tuition_terms (subscription_id, student_id, term_number, start_date, end_date, due_date, amount, status, created_by)
             VALUES (:sub_id, :sid, 1, '2026-12-01', '2026-12-28', '2026-12-05', 1500000, 'open', :admin_id)"
        )->execute([
            ':sub_id'   => $this->subscriptionId,
            ':sid'      => $this->studentId,
            ':admin_id' => $this->adminUserId,
        ]);
        $this->tuitionTermId = (int) $this->db->lastInsertId();

        $this->db->prepare(
            "INSERT INTO exam_results (student_id, exam_date, subject, chapter, total_q, correct, wrong, skipped)
             VALUES (:sid, '2026-12-10', 'حسابان', 'مشتق', 20, 10, 5, 5)"
        )->execute([':sid' => $this->studentId]);
        $this->examResultId = (int) $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    private function seedUser(string $role, string $phone, string $fullName): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (username, phone, full_name, password_hash, role, is_active, created_at)
             VALUES (:u, :p, :fn, :ph, :r, 1, NOW())'
        );
        $stmt->execute([
            ':u'  => $phone . '_' . substr(uniqid(), -4),
            ':p'  => $phone,
            ':fn' => $fullName,
            ':ph' => password_hash('Secret123!', PASSWORD_DEFAULT),
            ':r'  => $role,
        ]);
        return (int) $this->db->lastInsertId();
    }

    private function roleRequest(
        string $role,
        string $method,
        string $uri,
        array $body = [],
        ?int $userId = null,
        ?int $studentId = null
    ): ServerRequestInterface {
        $resolvedUserId = $userId ?? match ($role) {
            'admin'            => $this->adminUserId,
            'internal_manager' => $this->internalManagerUserId,
            'supporter'        => $this->supporterUserId,
            'teacher'          => $this->teacherUserId,
            'student'          => $this->studentUserId,
            default            => 99999,
        };

        $payload = [
            'id'              => $resolvedUserId,
            'sub'             => $resolvedUserId,
            'role'            => $role,
            'two_fa_verified' => true,
        ];
        if ($role === 'student') {
            $payload['student_id'] = $studentId ?? $this->studentId;
        }

        return $this->authenticatedRequest($method, $uri, $payload, $body, [], false);
    }

    public function testAppointmentsAndParentContactsAndSmsMatrix(): void
    {
        // internal_manager: full access on appointments, weekly SMS, and parent contacts
        $resList = $this->handleRequest($this->roleRequest('internal_manager', 'GET', '/api/v1/appointments'));
        $this->assertNotSame(403, $resList->getStatusCode(), 'internal_manager must read /appointments');

        $resSmsPreview = $this->handleRequest($this->roleRequest('internal_manager', 'GET', '/api/v1/appointments/sms/preview'));
        $this->assertNotSame(403, $resSmsPreview->getStatusCode(), 'internal_manager must access /appointments/sms/preview');

        $resSmsLog = $this->handleRequest($this->roleRequest('internal_manager', 'GET', '/api/v1/appointments/sms/log'));
        $this->assertNotSame(403, $resSmsLog->getStatusCode(), 'internal_manager must access /appointments/sms/log');

        $resParentList = $this->handleRequest($this->roleRequest('internal_manager', 'GET', "/api/v1/students/{$this->studentId}/parent-contacts"));
        $this->assertSame(200, $resParentList->getStatusCode(), 'internal_manager must list parent contacts');

        $resParentCreate = $this->handleRequest($this->roleRequest('internal_manager', 'POST', "/api/v1/students/{$this->studentId}/parent-contacts", [
            'relation' => 'پدر',
            'phone'    => '09123334455',
            'name'     => 'ولی تست',
        ]));
        $this->assertContains($resParentCreate->getStatusCode(), [200, 201], 'internal_manager must create parent contacts');

        // Non-regression: supporter still has appointments & GET parent-contacts, still 403 on SMS & POST parent-contacts
        $resSupAppt = $this->handleRequest($this->roleRequest('supporter', 'GET', '/api/v1/appointments'));
        $this->assertNotSame(403, $resSupAppt->getStatusCode(), 'supporter must keep access to /appointments');

        $resSupSms = $this->handleRequest($this->roleRequest('supporter', 'GET', '/api/v1/appointments/sms/preview'));
        $this->assertSame(403, $resSupSms->getStatusCode(), 'supporter must remain forbidden on /appointments/sms/preview');

        $resSupParentGet = $this->handleRequest($this->roleRequest('supporter', 'GET', "/api/v1/students/{$this->studentId}/parent-contacts"));
        $this->assertSame(200, $resSupParentGet->getStatusCode(), 'supporter must keep read access to parent contacts');

        $resSupParentPost = $this->handleRequest($this->roleRequest('supporter', 'POST', "/api/v1/students/{$this->studentId}/parent-contacts", [
            'relation' => 'مادر',
            'phone'    => '09123334466',
        ]));
        $this->assertSame(403, $resSupParentPost->getStatusCode(), 'supporter must remain forbidden on creating parent contacts');
    }

    public function testExamsMatrixAndBeforeAfterScoreAuditLogging(): void
    {
        // internal_manager: read exams, curriculum, lernito shelves, student shelves, exam sessions
        foreach ([
            '/api/v1/exams',
            '/api/v1/exams/dates',
            '/api/v1/exams/students?exam_date=2026-12-10',
            "/api/v1/exams/details?exam_date=2026-12-10&student_id={$this->studentId}",
            '/api/v1/exams/share-links',
            '/api/v1/exam-sessions',
            '/api/v1/admin/lernito/shelves',
            "/api/v1/students/{$this->studentId}/shelves",
            '/api/v1/curriculum/nodes',
            '/api/v1/curriculum/autocomplete?q=مشتق',
        ] as $uri) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', 'GET', $uri));
            $this->assertNotSame(403, $res->getStatusCode(), "internal_manager must be allowed on GET {$uri}");
        }

        // internal_manager: upsert exam comment allowed
        $resComment = $this->handleRequest($this->roleRequest('internal_manager', 'PUT', '/api/v1/exams/comments', [
            'student_id' => $this->studentId,
            'exam_date'  => '2026-12-10',
            'body'       => 'عملکرد خوب در مبحث مشتق',
        ]));
        $this->assertSame(200, $resComment->getStatusCode(), 'internal_manager must upsert exam comments');

        // internal_manager: PATCH /api/v1/exams/{id} updates score, recomputes DB-generated percentage, and writes before/after ActivityLog
        $resPatch = $this->handleRequest($this->roleRequest('internal_manager', 'PATCH', "/api/v1/exams/{$this->examResultId}", [
            'correct' => 16,
            'wrong'   => 2,
            'skipped' => 2,
        ]));
        $this->assertSame(200, $resPatch->getStatusCode(), 'internal_manager must edit exam scores via PATCH /exams/{id}');
        $patchJson = json_decode((string) $resPatch->getBody(), true);
        $this->assertSame(16, $patchJson['data']['exam']['correct']);
        $this->assertEquals(76.67, (float) $patchJson['data']['exam']['percentage']);

        $logStmt = $this->db->prepare(
            "SELECT * FROM staff_activity_logs
             WHERE module = 'exams' AND action = 'update_exam' AND target_id = :tid AND actor_user_id = :uid
             ORDER BY id DESC LIMIT 1"
        );
        $logStmt->execute([
            ':tid' => (string) $this->examResultId,
            ':uid' => $this->internalManagerUserId,
        ]);
        $logRow = $logStmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($logRow, 'PATCH /exams/{id} must log an ActivityLog row for internal_manager');
        $this->assertSame('internal_manager', $logRow['actor_role']);
        $details = json_decode((string) $logRow['details'], true);
        $this->assertSame(10, $details['before']['correct']);
        $this->assertSame(5, $details['before']['wrong']);
        $this->assertSame(16, $details['after']['correct']);
        $this->assertSame(2, $details['after']['wrong']);
        $this->assertEquals(76.67, (float) $details['after']['percentage']);

        // internal_manager: admin-only Lernito sync endpoints remain 403
        foreach ([
            ['POST', '/api/v1/admin/lernito/sync'],
            ['GET', '/api/v1/admin/lernito/sync/status'],
            ['POST', '/api/v1/admin/lernito/missing/retry'],
        ] as [$method, $uri]) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', $method, $uri));
            $this->assertSame(403, $res->getStatusCode(), "internal_manager must be forbidden on {$method} {$uri}");
        }

        // Files: read allowed, DELETE /api/v1/files/{id} forbidden (403) for internal_manager
        $resFilesList = $this->handleRequest($this->roleRequest('internal_manager', 'GET', '/api/v1/files'));
        $this->assertNotSame(403, $resFilesList->getStatusCode(), 'internal_manager must list files');

        $resFileDel = $this->handleRequest($this->roleRequest('internal_manager', 'DELETE', '/api/v1/files/999999'));
        $this->assertSame(403, $resFileDel->getStatusCode(), 'internal_manager must be forbidden from deleting files');

        // Non-regression: teacher keeps PATCH /exams/{id}, PUT /exams/comments, GET /curriculum/nodes; supporter still 403 on PATCH /exams/{id}
        $resTeacherPatch = $this->handleRequest($this->roleRequest('teacher', 'PATCH', "/api/v1/exams/{$this->examResultId}", [
            'correct' => 17,
            'wrong'   => 1,
            'skipped' => 2,
        ]));
        $this->assertSame(200, $resTeacherPatch->getStatusCode(), 'teacher must retain PATCH /exams/{id}');

        $resSupPatch = $this->handleRequest($this->roleRequest('supporter', 'PATCH', "/api/v1/exams/{$this->examResultId}", [
            'correct' => 18,
        ]));
        $this->assertSame(403, $resSupPatch->getStatusCode(), 'supporter must remain forbidden on PATCH /exams/{id}');

        // DELETE /api/v1/exams (whole exam) is admin/internal_manager only; teacher & supporter stay 403
        $deleteUri = "/api/v1/exams?student_id={$this->studentId}&exam_date=2026-12-10";
        $resSupDelete = $this->handleRequest($this->roleRequest('supporter', 'DELETE', $deleteUri));
        $this->assertSame(403, $resSupDelete->getStatusCode(), 'supporter must be forbidden on DELETE /exams');

        $resTeacherDelete = $this->handleRequest($this->roleRequest('teacher', 'DELETE', $deleteUri));
        $this->assertSame(403, $resTeacherDelete->getStatusCode(), 'teacher must be forbidden on DELETE /exams');

        $resDelete = $this->handleRequest($this->roleRequest('internal_manager', 'DELETE', $deleteUri));
        $this->assertSame(200, $resDelete->getStatusCode(), 'internal_manager must delete a whole exam via DELETE /exams');
        $deleteJson = json_decode((string) $resDelete->getBody(), true);
        $this->assertSame(1, $deleteJson['data']['deleted']);
        $this->assertSame($this->studentId, $deleteJson['data']['student_id']);
        $this->assertSame('2026-12-10', $deleteJson['data']['exam_date']);

        $countStmt = $this->db->prepare(
            "SELECT COUNT(*) FROM exam_results WHERE student_id = :sid AND exam_date = '2026-12-10'"
        );
        $countStmt->execute([':sid' => $this->studentId]);
        $this->assertSame(0, (int) $countStmt->fetchColumn(), 'DELETE /exams must remove every subject row for the exam');

        $delLogStmt = $this->db->prepare(
            "SELECT * FROM staff_activity_logs
             WHERE module = 'exams' AND action = 'delete_exam' AND actor_user_id = :uid
             ORDER BY id DESC LIMIT 1"
        );
        $delLogStmt->execute([':uid' => $this->internalManagerUserId]);
        $delLogRow = $delLogStmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($delLogRow, 'DELETE /exams must log a delete_exam activity row');
        $this->assertSame('internal_manager', $delLogRow['actor_role']);

        // A second DELETE for the now-empty exam returns 404 (no orphan delete)
        $resDeleteAgain = $this->handleRequest($this->roleRequest('internal_manager', 'DELETE', $deleteUri));
        $this->assertSame(404, $resDeleteAgain->getStatusCode(), 'deleting a missing exam must return 404');
    }

    public function testTuitionMatrixPositiveNegativeAndAuditLog(): void
    {
        // internal_manager: allowed read & export endpoints
        foreach ([
            '/api/v1/tuition/terms',
            '/api/v1/tuition/summary',
            "/api/v1/tuition/terms/{$this->tuitionTermId}",
            "/api/v1/tuition/students/{$this->studentId}/statement",
            '/api/v1/tuition/export?format=csv',
        ] as $uri) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', 'GET', $uri));
            $this->assertNotSame(403, $res->getStatusCode(), "internal_manager must be allowed on GET {$uri}");
        }

        // internal_manager: record payment allowed and writes actor_role='internal_manager' in tuition_audit_log
        $clientUuid = '11111111-2222-4333-8444-555555555555';
        $resPay = $this->handleRequest($this->roleRequest('internal_manager', 'POST', "/api/v1/tuition/terms/{$this->tuitionTermId}/payments", [
            'amount'      => 500000,
            'paid_at'     => '2026-12-10',
            'method'      => 'card',
            'client_uuid' => $clientUuid,
        ]));
        $this->assertContains($resPay->getStatusCode(), [200, 201], 'internal_manager must record tuition payments');
        $payJson = json_decode((string) $resPay->getBody(), true);
        $paymentId = (int) ($payJson['data']['payment']['id'] ?? 0);
        $this->assertGreaterThan(0, $paymentId);

        // internal_manager: payment receipt allowed
        $resReceipt = $this->handleRequest($this->roleRequest('internal_manager', 'GET', "/api/v1/tuition/payments/{$paymentId}/receipt"));
        $this->assertSame(200, $resReceipt->getStatusCode(), 'internal_manager must view payment receipt');

        // Verify tuition_audit_log recorded real actor_user_id and actor_role='internal_manager'
        $auditStmt = $this->db->prepare(
            "SELECT actor_user_id, actor_role FROM tuition_audit_log
             WHERE actor_user_id = :uid AND actor_role = 'internal_manager'
             ORDER BY id DESC LIMIT 1"
        );
        $auditStmt->execute([':uid' => $this->internalManagerUserId]);
        $auditRow = $auditStmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($auditRow, 'tuition_audit_log must capture internal_manager actor');

        // internal_manager: forbidden tuition mutations & admin endpoints (403)
        foreach ([
            ['POST', "/api/v1/tuition/payments/{$paymentId}/reverse", ['reason' => 'لغو تست']],
            ['PATCH', "/api/v1/tuition/terms/{$this->tuitionTermId}", ['due_date' => '2026-12-20']],
            ['POST', '/api/v1/tuition/terms/bulk', ['items' => []]],
            ['GET', '/api/v1/tuition/term-suggestions', []],
            ['GET', '/api/v1/tuition/audit-log', []],
        ] as [$method, $uri, $body]) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', $method, $uri, $body));
            $this->assertSame(403, $res->getStatusCode(), "internal_manager must be forbidden (403) on {$method} {$uri}");
        }

        // Non-regression: supporter retains GET /tuition/term-suggestions
        $resSupSuggestions = $this->handleRequest($this->roleRequest('supporter', 'GET', '/api/v1/tuition/term-suggestions'));
        $this->assertNotSame(403, $resSupSuggestions->getStatusCode(), 'supporter must retain /tuition/term-suggestions');
    }

    public function testStudentsMatrixPhoneSyncAuditAndAdminOnlyBlocks(): void
    {
        // internal_manager: GET endpoints allowed
        foreach ([
            '/api/v1/students',
            '/api/v1/students/list',
            '/api/v1/students/overview',
            "/api/v1/students/{$this->studentId}",
            "/api/v1/students/{$this->studentId}/analytics/summary",
        ] as $uri) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', 'GET', $uri));
            $this->assertNotSame(403, $res->getStatusCode(), "internal_manager must be allowed on GET {$uri}");
        }

        // internal_manager: PUT /students/{id} changing phone syncs users.username & users.phone and logs before/after
        $newPhone = '09128887766';
        $resUpdate = $this->handleRequest($this->roleRequest('internal_manager', 'PUT', "/api/v1/students/{$this->studentId}", [
            'phone' => $newPhone,
        ]));
        $this->assertSame(200, $resUpdate->getStatusCode(), 'internal_manager must update student phone');

        $uStmt = $this->db->prepare("SELECT username, phone FROM users WHERE linked_id = :sid AND role = 'student' LIMIT 1");
        $uStmt->execute([':sid' => $this->studentId]);
        $userRow = $uStmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($newPhone, $userRow['username'], 'Student phone update by internal_manager must sync users.username');
        $this->assertSame($newPhone, $userRow['phone'], 'Student phone update by internal_manager must sync users.phone');

        $logStmt = $this->db->prepare(
            "SELECT * FROM staff_activity_logs
             WHERE module = 'students' AND action = 'update_phone_synced' AND target_id = :sid AND actor_user_id = :uid
             ORDER BY id DESC LIMIT 1"
        );
        $logStmt->execute([':sid' => (string) $this->studentId, ':uid' => $this->internalManagerUserId]);
        $logRow = $logStmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertIsArray($logRow, 'Student phone sync by internal_manager must log before/after ActivityLog');
        $this->assertSame('internal_manager', $logRow['actor_role']);
        $details = json_decode((string) $logRow['details'], true);
        $this->assertTrue((bool) ($details['synced_user_phone'] ?? false));
        $this->assertSame('09129998801', $details['before']['phone']);
        $this->assertSame($newPhone, $details['after']['phone']);

        // internal_manager: toggle-status allowed
        $resToggle = $this->handleRequest($this->roleRequest('internal_manager', 'POST', "/api/v1/students/{$this->studentId}/toggle-status"));
        $this->assertSame(200, $resToggle->getStatusCode(), 'internal_manager must toggle student status');

        // internal_manager: DELETE, create-account, reset-password remain admin-only (403)
        foreach ([
            ['DELETE', "/api/v1/students/{$this->studentId}"],
            ['POST', "/api/v1/students/{$this->studentId}/create-account"],
            ['POST', "/api/v1/students/{$this->studentId}/reset-password"],
        ] as [$method, $uri]) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', $method, $uri));
            $this->assertSame(403, $res->getStatusCode(), "internal_manager must be forbidden (403) on {$method} {$uri}");
        }
    }

    public function testCoursesAndSubscriptionsReadOnlyForInternalManager(): void
    {
        // internal_manager: read-only GET allowed
        foreach ([
            '/api/v1/courses',
            "/api/v1/courses/{$this->courseId}",
            '/api/v1/subscriptions',
            "/api/v1/subscriptions/{$this->subscriptionId}",
            "/api/v1/students/{$this->studentId}/subscriptions",
        ] as $uri) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', 'GET', $uri));
            $this->assertNotSame(403, $res->getStatusCode(), "internal_manager must have read-only access to GET {$uri}");
        }

        // internal_manager: ALL writes & deletes on courses and subscriptions forbidden (403)
        foreach ([
            ['POST', '/api/v1/courses', ['title' => 'دوره جدید']],
            ['PUT', "/api/v1/courses/{$this->courseId}", ['title' => 'ویرایش']],
            ['DELETE', "/api/v1/courses/{$this->courseId}", []],
            ['POST', '/api/v1/subscriptions', ['student_id' => $this->studentId, 'course_id' => $this->courseId]],
            ['POST', "/api/v1/courses/{$this->courseId}/enroll", ['student_id' => $this->studentId]],
            ['PUT', "/api/v1/subscriptions/{$this->subscriptionId}", ['note' => 'تست']],
            ['PATCH', "/api/v1/subscriptions/{$this->subscriptionId}/status", ['status' => 'active']],
            ['PUT', "/api/v1/subscriptions/{$this->subscriptionId}/status", ['status' => 'active']],
            ['PATCH', "/api/v1/subscriptions/{$this->subscriptionId}/tuition", ['tuition_notes' => 'تست']],
            ['DELETE', "/api/v1/subscriptions/{$this->subscriptionId}", []],
        ] as [$method, $uri, $body]) {
            $res = $this->handleRequest($this->roleRequest('internal_manager', $method, $uri, $body));
            $this->assertSame(403, $res->getStatusCode(), "internal_manager must be forbidden (403) on {$method} {$uri}");
        }
    }

    public function testUnknownRoleFailsClosedWith403OnStudentScopedRoutes(): void
    {
        foreach ([
            ['GET', "/api/v1/students/{$this->studentId}"],
            ['GET', '/api/v1/exams'],
            ['GET', '/api/v1/files'],
            ['GET', '/api/v1/subscriptions'],
            ['GET', "/api/v1/subscriptions/{$this->subscriptionId}"],
            ['DELETE', "/api/v1/subscriptions/{$this->subscriptionId}"],
            ['DELETE', '/api/v1/files/999999'],
        ] as [$method, $uri]) {
            $res = $this->handleRequest($this->roleRequest('unknown_rogue_role', $method, $uri));
            $this->assertSame(403, $res->getStatusCode(), "Unknown role must fail closed (403) on {$method} {$uri}");
        }
    }
}
