<?php

namespace Tests\Modules\Tutoring;

use App\Core\Auth;
use App\Core\Authorization;
use App\Modules\Bot\IranDay;
use Psr\Http\Message\ServerRequestInterface;
use Tests\TestCase;

class TutoringTest extends TestCase
{
    private const FIELD = 'TUT_TST_FIELD';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        $this->db->exec(
            "DELETE FROM tutoring_sessions WHERE classroom_id IN (SELECT id FROM tutoring_classrooms WHERE name LIKE 'TUT_TST_%')"
        );
        $this->db->exec(
            "DELETE FROM tutoring_sessions WHERE student_id IN (SELECT id FROM students WHERE field = '" . self::FIELD . "')"
        );
        $this->db->exec(
            "DELETE FROM tutoring_teacher_status_log WHERE instructor_id IN (SELECT id FROM instructors WHERE name LIKE 'TUT_TST_%')"
        );
        $this->db->exec("DELETE FROM tutoring_classrooms WHERE name LIKE 'TUT_TST_%'");
        $this->db->exec(
            "DELETE FROM daily_attendance WHERE student_id IN (SELECT id FROM students WHERE field = '" . self::FIELD . "')"
        );
        $this->db->exec(
            "DELETE FROM users WHERE role = 'student' AND linked_id IN (SELECT id FROM students WHERE field = '" . self::FIELD . "')"
        );
        $this->db->exec("DELETE FROM users WHERE username LIKE 'tut_test_%'");
        $this->db->exec("DELETE FROM students WHERE field = '" . self::FIELD . "'");
        $this->db->exec("DELETE FROM instructors WHERE name LIKE 'TUT_TST_%'");
    }

    /**
     * @return array{user_id:int,instructor_id:int}
     */
    private function seedTeacher(): array
    {
        $instructorId = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) + 1 FROM instructors')->fetchColumn();
        $stmt = $this->db->prepare(
            'INSERT INTO instructors (id, name, title, display_order) VALUES (:id, :name, :title, 0)'
        );
        $stmt->execute([
            'id' => $instructorId,
            'name' => 'TUT_TST_Teacher ' . uniqid(),
            'title' => 'مدرس',
        ]);

        $userId = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) + 1 FROM users')->fetchColumn();
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, username, password_hash, role, linked_id, created_at)
             VALUES (:id, :username, :password_hash, :role, :linked_id, NOW())'
        );
        $stmt->execute([
            'id' => $userId,
            'username' => 'tut_test_' . uniqid(),
            'password_hash' => password_hash('1234', PASSWORD_DEFAULT),
            'role' => 'teacher',
            'linked_id' => $instructorId,
        ]);

        return ['user_id' => $userId, 'instructor_id' => $instructorId];
    }

    private function seedClassroom(int $instructorId, ?string $name = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tutoring_classrooms (name, instructor_id, sort_order, is_active, created_at)
             VALUES (:name, :instructor_id, 0, 1, NOW())'
        );
        $stmt->execute([
            'name' => $name ?? 'TUT_TST_Room ' . uniqid(),
            'instructor_id' => $instructorId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @param array{user_id:int,instructor_id:int} $teacher
     * @param array<string,mixed> $data
     * @param array<string,mixed> $query
     */
    private function teacherRequest(
        string $method,
        string $uri,
        array $teacher,
        array $data = [],
        array $query = []
    ): ServerRequestInterface {
        $token = Auth::encode([
            'id' => $teacher['user_id'],
            'role' => 'teacher',
            'instructor_id' => $teacher['instructor_id'],
        ]);

        $request = $this->jsonRequest($method, $uri, $data, ['Origin' => 'http://localhost']);
        if (!empty($query)) {
            $request = $request->withQueryParams($query);
        }

        return $request->withCookieParams(['famo_jwt' => $token]);
    }

    private function seedInternalManager(): int
    {
        $userId = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) + 1 FROM users')->fetchColumn();
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, username, password_hash, role, linked_id, created_at)
             VALUES (:id, :username, :password_hash, :role, NULL, NOW())'
        );
        $stmt->execute([
            'id' => $userId,
            'username' => 'tut_test_im_' . uniqid(),
            'password_hash' => password_hash('1234', PASSWORD_DEFAULT),
            'role' => 'internal_manager',
        ]);

        return $userId;
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $query
     */
    private function internalManagerRequest(
        string $method,
        string $uri,
        int $userId,
        array $data = [],
        array $query = []
    ): ServerRequestInterface {
        $token = Auth::encode([
            'id' => $userId,
            'role' => 'internal_manager',
        ]);

        $request = $this->jsonRequest($method, $uri, $data, ['Origin' => 'http://localhost']);
        if (!empty($query)) {
            $request = $request->withQueryParams($query);
        }

        return $request->withCookieParams(['famo_jwt' => $token]);
    }

    private function markPresentToday(int $studentId, string $status = 'present', bool $removed = false): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO daily_attendance (attendance_date, student_id, status, removed_at, created_at, updated_at)
             VALUES (:date, :student_id, :status, :removed_at, NOW(), NOW())'
        );
        $stmt->execute([
            'date'       => IranDay::today(),
            'student_id' => $studentId,
            'status'     => $status,
            'removed_at' => $removed ? IranDay::nowUtc() : null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function testMeReturnsClassroomStatusAndOpenSession(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Me']);
        $this->markPresentToday($studentId);

        $status = $this->handleRequest(
            $this->teacherRequest('PUT', '/api/v1/tutoring/status', $teacher, ['status' => 'ready'])
        );
        $this->assertJsonResponse($status, 200);

        $started = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $studentId])
        );
        $startedData = $this->assertJsonResponse($started, 201);

        $response = $this->handleRequest(
            $this->teacherRequest('GET', '/api/v1/tutoring/me', $teacher)
        );
        $data = $this->assertJsonResponse($response, 200, ['classroom', 'status', 'open_session']);

        $this->assertSame($classroomId, $data['data']['classroom']['id']);
        $this->assertArrayHasKey('name', $data['data']['classroom']);
        $this->assertArrayHasKey('sort_order', $data['data']['classroom']);
        $this->assertArrayHasKey('is_active', $data['data']['classroom']);

        $this->assertSame('ready', $data['data']['status']['status']);
        $this->assertSame(IranDay::today(), $data['data']['status']['status_date']);
        $this->assertArrayHasKey('started_at', $data['data']['status']);

        $this->assertSame($startedData['data']['id'], $data['data']['open_session']['id']);
        $this->assertSame($studentId, $data['data']['open_session']['student_id']);
    }

    public function testMeWithoutClassroomReturns404(): void
    {
        $teacher = $this->seedTeacher();

        $response = $this->handleRequest(
            $this->teacherRequest('GET', '/api/v1/tutoring/me', $teacher)
        );

        $this->assertJsonResponse($response, 404, null, 'NOT_FOUND');
    }

    public function testMeWithNullStatusAndOpenSession(): void
    {
        $teacher = $this->seedTeacher();
        $this->seedClassroom($teacher['instructor_id']);

        $response = $this->handleRequest(
            $this->teacherRequest('GET', '/api/v1/tutoring/me', $teacher)
        );
        $data = $this->assertJsonResponse($response, 200, ['classroom', 'status', 'open_session']);

        $this->assertNull($data['data']['status']);
        $this->assertNull($data['data']['open_session']);
    }

    public function testMeFallsBackToLinkedUserForInstructorId(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom($teacher['instructor_id']);

        $token = Auth::encode(['id' => $teacher['user_id'], 'role' => 'teacher']);
        $request = $this->jsonRequest('GET', '/api/v1/tutoring/me')
            ->withCookieParams(['famo_jwt' => $token]);

        $response = $this->handleRequest($request);
        $data = $this->assertJsonResponse($response, 200, ['classroom']);

        $this->assertSame($classroomId, $data['data']['classroom']['id']);
    }

    public function testTeacherWithoutInstructorIdentityIsForbidden(): void
    {
        $userId = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) + 1 FROM users')->fetchColumn();
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, username, password_hash, role, linked_id, created_at)
             VALUES (:id, :username, :password_hash, :role, NULL, NOW())'
        );
        $stmt->execute([
            'id' => $userId,
            'username' => 'tut_test_lonely',
            'password_hash' => password_hash('1234', PASSWORD_DEFAULT),
            'role' => 'teacher',
        ]);

        $token = Auth::encode(['id' => $userId, 'role' => 'teacher']);
        $request = $this->jsonRequest('GET', '/api/v1/tutoring/me')
            ->withCookieParams(['famo_jwt' => $token]);

        $response = $this->handleRequest($request);
        $this->assertJsonResponse($response, 403, null, 'FORBIDDEN');
    }

    public function testSetStatusClosesPreviousRow(): void
    {
        $teacher = $this->seedTeacher();

        $first = $this->handleRequest(
            $this->teacherRequest('PUT', '/api/v1/tutoring/status', $teacher, ['status' => 'ready'])
        );
        $firstData = $this->assertJsonResponse($first, 200);
        $firstId = (int) $firstData['data']['id'];

        $second = $this->handleRequest(
            $this->teacherRequest('PUT', '/api/v1/tutoring/status', $teacher, ['status' => 'break'])
        );
        $secondData = $this->assertJsonResponse($second, 200);
        $secondId = (int) $secondData['data']['id'];

        $this->assertSame('break', $secondData['data']['status']);
        $this->assertNotSame($firstId, $secondId);

        $firstRow = $this->fetchOne('tutoring_teacher_status_log', ['id' => $firstId]);
        $secondRow = $this->fetchOne('tutoring_teacher_status_log', ['id' => $secondId]);

        $this->assertNotNull($firstRow['ended_at']);
        $this->assertNull($secondRow['ended_at']);
        $this->assertSame(IranDay::today(), $secondRow['status_date']);
    }

    public function testSetStatusInvalidReturns422(): void
    {
        $teacher = $this->seedTeacher();

        $response = $this->handleRequest(
            $this->teacherRequest('PUT', '/api/v1/tutoring/status', $teacher, ['status' => 'nope'])
        );

        $this->assertJsonResponse($response, 422, null, 'VALIDATION_ERROR');
    }

    public function testStudentsSearchFiltersActivePresentStudentsForTeacherAndAllActiveForAdmin(): void
    {
        $presentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Ali']);
        $notPresentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_NotPresent']);
        $absentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Absent']);
        $removedId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Removed']);
        $inactiveId = $this->seedStudent([
            'field' => self::FIELD,
            'name' => 'TUT_TST_Inactive',
            'phone' => '09120000001',
        ]);
        $this->db->exec("UPDATE students SET is_active = 0 WHERE id = {$inactiveId}");

        $this->markPresentToday($presentId, 'present', false);
        $this->markPresentToday($absentId, 'absent', false);
        $this->markPresentToday($removedId, 'present', true);
        $this->markPresentToday($inactiveId, 'present', false);

        $teacher = $this->seedTeacher();

        $teacherRes = $this->handleRequest(
            $this->teacherRequest('GET', '/api/v1/tutoring/students', $teacher, [], ['q' => 'TUT_TST'])
        );
        $teacherData = $this->assertJsonResponse($teacherRes, 200);

        $this->assertIsArray($teacherData['data']);
        $this->assertNull($teacherData['pagination']);
        $this->assertCount(1, $teacherData['data']);
        $this->assertSame($presentId, $teacherData['data'][0]['id']);
        $this->assertArrayHasKey('name', $teacherData['data'][0]);
        $this->assertArrayHasKey('grade', $teacherData['data'][0]);
        $this->assertArrayHasKey('field', $teacherData['data'][0]);

        // Admin keeps existing behavior: returns all active students regardless of today's attendance
        $adminReq = $this->adminRequest('GET', '/api/v1/tutoring/students')
            ->withQueryParams(['q' => 'TUT_TST']);
        $adminRes = $this->handleRequest($adminReq);
        $adminData = $this->assertJsonResponse($adminRes, 200);
        $adminIds = array_column($adminData['data'], 'id');
        sort($adminIds);
        $expectedAdminIds = [$presentId, $notPresentId, $absentId, $removedId];
        sort($expectedAdminIds);
        $this->assertSame($expectedAdminIds, $adminIds);
    }

    public function testStudentsSearchByPhone(): void
    {
        $studentId = $this->seedStudent([
            'field' => self::FIELD,
            'name' => 'TUT_TST_PhoneSearch',
            'phone' => '09120000009',
        ]);
        $this->markPresentToday($studentId);
        $teacher = $this->seedTeacher();

        $response = $this->handleRequest(
            $this->teacherRequest('GET', '/api/v1/tutoring/students', $teacher, [], ['q' => '09120000009'])
        );
        $data = $this->assertJsonResponse($response, 200);

        $this->assertCount(1, $data['data']);
        $this->assertSame($studentId, $data['data'][0]['id']);
    }

    public function testStartSessionCreatesOpenSessionAndIsIdempotent(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Start']);
        $this->markPresentToday($studentId);
        $uuid = '22222222-2222-2222-2222-222222222222';

        $first = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, [
                'student_id' => $studentId,
                'client_uuid' => $uuid,
            ])
        );
        $firstData = $this->assertJsonResponse($first, 201);
        $sessionId = (int) $firstData['data']['id'];

        $this->assertSame($classroomId, $firstData['data']['classroom_id']);
        $this->assertSame($studentId, $firstData['data']['student_id']);
        $this->assertSame(IranDay::today(), $firstData['data']['session_date']);
        $this->assertSame('auto', $firstData['data']['entry_source']);
        $this->assertSame($teacher['user_id'], $firstData['data']['created_by']);
        $this->assertNull($firstData['data']['ended_at']);

        $second = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, [
                'student_id' => $studentId,
                'client_uuid' => $uuid,
            ])
        );
        $secondData = $this->assertJsonResponse($second, 200);

        $this->assertSame($sessionId, $secondData['data']['id']);

        $count = (int) $this->db->query(
            "SELECT COUNT(*) FROM tutoring_sessions WHERE classroom_id = {$classroomId} AND student_id = {$studentId}"
        )->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testStartSessionLinksPresentAttendance(): void
    {
        $teacher = $this->seedTeacher();
        $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Linked']);

        $today = IranDay::today();
        $stmt = $this->db->prepare(
            'INSERT INTO daily_attendance (attendance_date, student_id, status, created_at, updated_at)
             VALUES (:date, :student_id, :status, NOW(), NOW())'
        );
        $stmt->execute(['date' => $today, 'student_id' => $studentId, 'status' => 'present']);
        $attendanceId = (int) $this->db->lastInsertId();

        $response = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $studentId])
        );
        $data = $this->assertJsonResponse($response, 201);

        $this->assertSame($attendanceId, $data['data']['attendance_id']);
    }

    public function testStartSessionNormalizesEnteredAtToUtc(): void
    {
        $teacher = $this->seedTeacher();
        $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Time']);
        $this->markPresentToday($studentId);

        $response = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, [
                'student_id' => $studentId,
                'entered_at' => '2031-06-15T10:00:00+03:30',
            ])
        );
        $data = $this->assertJsonResponse($response, 201);

        $this->assertSame('2031-06-15 06:30:00', $data['data']['entered_at']);
    }

    public function testSecondOpenSessionForSameStudentIsRejected(): void
    {
        $teacher = $this->seedTeacher();
        $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Duplicate']);
        $this->markPresentToday($studentId);

        $first = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $studentId])
        );
        $this->assertJsonResponse($first, 201);

        $second = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, [
                'student_id' => $studentId,
                'client_uuid' => '33333333-3333-3333-3333-333333333333',
            ])
        );
        $data = $this->assertJsonResponse($second, 409, null, 'CONFLICT');

        $this->assertNotSame('', $data['error']['message']);
    }

    public function testStartSessionRequiresStudentId(): void
    {
        $teacher = $this->seedTeacher();
        $this->seedClassroom($teacher['instructor_id']);

        $response = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, [])
        );

        $this->assertJsonResponse($response, 422, null, 'VALIDATION_ERROR');
    }

    public function testStartSessionRejectsUnknownOrInactiveStudentWith422(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom($teacher['instructor_id']);

        $unknown = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => 999999999])
        );
        $this->assertJsonResponse($unknown, 422, null, 'VALIDATION_ERROR');

        $inactiveId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_InactiveStart']);
        $this->db->exec("UPDATE students SET is_active = 0 WHERE id = {$inactiveId}");
        $this->markPresentToday($inactiveId);

        $inactiveByTeacher = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $inactiveId])
        );
        $this->assertJsonResponse($inactiveByTeacher, 422, null, 'VALIDATION_ERROR');

        $inactiveByAdmin = $this->handleRequest(
            $this->adminRequest('POST', '/api/v1/tutoring/sessions', [
                'classroom_id' => $classroomId,
                'student_id'   => $inactiveId,
            ], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($inactiveByAdmin, 422, null, 'VALIDATION_ERROR');
    }

    public function testTeacherCannotStartSessionForStudentNotPresentToday(): void
    {
        $teacher = $this->seedTeacher();
        $this->seedClassroom($teacher['instructor_id']);

        $noAttendanceId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_NoAtt']);
        $resNoAtt = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $noAttendanceId])
        );
        $this->assertJsonResponse($resNoAtt, 403, null, 'FORBIDDEN');

        $removedAttendanceId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_RemovedAtt']);
        $this->markPresentToday($removedAttendanceId, 'present', true);
        $resRemoved = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $removedAttendanceId])
        );
        $this->assertJsonResponse($resRemoved, 403, null, 'FORBIDDEN');
    }

    public function testEndSessionClosesOpenSession(): void
    {
        $teacher = $this->seedTeacher();
        $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_End']);
        $this->markPresentToday($studentId);

        $started = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $studentId])
        );
        $startedData = $this->assertJsonResponse($started, 201);
        $sessionId = (int) $startedData['data']['id'];

        $response = $this->handleRequest(
            $this->teacherRequest('POST', "/api/v1/tutoring/sessions/{$sessionId}/end", $teacher)
        );
        $data = $this->assertJsonResponse($response, 200);

        $this->assertNotNull($data['data']['ended_at']);

        $row = $this->fetchOne('tutoring_sessions', ['id' => $sessionId]);
        $this->assertNotNull($row['ended_at']);

        $again = $this->handleRequest(
            $this->teacherRequest('POST', "/api/v1/tutoring/sessions/{$sessionId}/end", $teacher)
        );
        $this->assertJsonResponse($again, 404, null, 'NOT_FOUND');
    }

    public function testEndSessionFromAnotherTeacherReturns404(): void
    {
        $owner = $this->seedTeacher();
        $this->seedClassroom($owner['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Owner']);
        $this->markPresentToday($studentId);

        $started = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $owner, ['student_id' => $studentId])
        );
        $startedData = $this->assertJsonResponse($started, 201);
        $sessionId = (int) $startedData['data']['id'];

        $intruder = $this->seedTeacher();
        $this->seedClassroom($intruder['instructor_id']);

        $response = $this->handleRequest(
            $this->teacherRequest('POST', "/api/v1/tutoring/sessions/{$sessionId}/end", $intruder)
        );
        $this->assertJsonResponse($response, 404, null, 'NOT_FOUND');
    }

    public function testBoardListsClassroomsWithCurrentStudent(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent([
            'field' => self::FIELD,
            'name' => 'TUT_TST_Board',
            'grade' => 11,
        ]);
        $this->markPresentToday($studentId);

        $this->handleRequest(
            $this->teacherRequest('PUT', '/api/v1/tutoring/status', $teacher, ['status' => 'ready'])
        );
        $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $studentId])
        );

        $response = $this->handleRequest(
            $this->supporterRequest('GET', '/api/v1/tutoring/board')
        );
        $data = $this->assertJsonResponse($response, 200);

        $this->assertIsArray($data['data']);
        $entry = $this->findBoardEntry($data['data'], $classroomId);
        $this->assertNotNull($entry, 'Board should include the seeded classroom');
        $this->assertSame('TUT_TST_Board', $entry['student']['name']);
        $this->assertSame($studentId, $entry['student']['id']);
        $this->assertSame('ready', $entry['status']);
        $this->assertNotNull($entry['status_since']);
        $this->assertNotNull($entry['entered_at']);
        $this->assertArrayHasKey('teacher_name', $entry);
        $this->assertArrayHasKey('instructor_id', $entry);
    }

    public function testBoardSinceExcludesIdleClassrooms(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_Since']);
        $this->markPresentToday($studentId);

        $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/sessions', $teacher, ['student_id' => $studentId])
        );

        $boardRequest = $this->supporterRequest('GET', '/api/v1/tutoring/board')
            ->withQueryParams(['since' => '2999-01-01 00:00:00']);

        $response = $this->handleRequest($boardRequest);
        $data = $this->assertJsonResponse($response, 200);

        $this->assertNull($this->findBoardEntry($data['data'], $classroomId));
    }

    public function testNonTeacherGetsForbiddenOnTeacherEndpoints(): void
    {
        $me = $this->handleRequest($this->supporterRequest('GET', '/api/v1/tutoring/me'));
        $this->assertJsonResponse($me, 403, null, 'FORBIDDEN');

        $status = $this->handleRequest(
            $this->supporterRequest('PUT', '/api/v1/tutoring/status', ['status' => 'ready'], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($status, 403, null, 'FORBIDDEN');

        $start = $this->handleRequest(
            $this->supporterRequest('POST', '/api/v1/tutoring/sessions', ['student_id' => 1], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($start, 403, null, 'FORBIDDEN');
    }

    public function testAdminCanStartAndEndClassroomSession(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom($teacher['instructor_id']);
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_AdminSession']);

        $started = $this->handleRequest(
            $this->adminRequest('POST', '/api/v1/tutoring/sessions', [
                'classroom_id' => $classroomId,
                'student_id'   => $studentId,
            ], ['Origin' => 'http://localhost'])
        );
        $startedData = $this->assertJsonResponse($started, 201);
        $sessionId = (int) $startedData['data']['id'];
        $this->assertSame($classroomId, $startedData['data']['classroom_id']);

        $ended = $this->handleRequest(
            $this->adminRequest('POST', "/api/v1/tutoring/sessions/{$sessionId}/end", [], ['Origin' => 'http://localhost'])
        );
        $endedData = $this->assertJsonResponse($ended, 200);
        $this->assertNotNull($endedData['data']['ended_at']);
    }

    public function testInternalManagerCanManageClassroomsAndReadBoardAndAuditLogs(): void
    {
        $teacher = $this->seedTeacher();
        $classroomId = $this->seedClassroom(
            $teacher['instructor_id'],
            'TUT_TST_InternalManagerRead'
        );
        $internalManagerId = $this->seedInternalManager();

        // Shared `staff` and `admin` rules must remain untouched.
        $this->assertSame(['admin', 'supporter', 'teacher'], Authorization::getRule('staff')['roles'] ?? null);
        $this->assertSame(['admin'], Authorization::getRule('admin')['roles'] ?? null);

        // Internal manager can read classroom catalog, board, and classroom audit logs.
        $list = $this->handleRequest(
            $this->internalManagerRequest(
                'GET',
                '/api/v1/tutoring/classrooms',
                $internalManagerId
            )
        );
        $listData = $this->assertJsonResponse($list, 200);
        $classroomIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $listData['data']
        );
        $this->assertContains($classroomId, $classroomIds);

        $board = $this->handleRequest(
            $this->internalManagerRequest(
                'GET',
                '/api/v1/tutoring/board',
                $internalManagerId
            )
        );
        $boardData = $this->assertJsonResponse($board, 200);
        $this->assertNotNull($this->findBoardEntry($boardData['data'], $classroomId));

        $auditAll = $this->handleRequest(
            $this->internalManagerRequest(
                'GET',
                '/api/v1/tutoring/classrooms/audit-logs',
                $internalManagerId
            )
        );
        $this->assertJsonResponse($auditAll, 200);

        $auditSingle = $this->handleRequest(
            $this->internalManagerRequest(
                'GET',
                "/api/v1/tutoring/classrooms/{$classroomId}/audit-logs",
                $internalManagerId
            )
        );
        $this->assertJsonResponse($auditSingle, 200);

        // Teacher-only endpoints remain forbidden to internal_manager.
        $teacherMe = $this->handleRequest(
            $this->internalManagerRequest(
                'GET',
                '/api/v1/tutoring/me',
                $internalManagerId
            )
        );
        $this->assertJsonResponse($teacherMe, 403, null, 'FORBIDDEN');

        // Existing staff readers remain allowed; students remain forbidden.
        $listAsSupporter = $this->handleRequest(
            $this->supporterRequest('GET', '/api/v1/tutoring/classrooms')
        );
        $this->assertJsonResponse($listAsSupporter, 200);

        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => 'TUT_TST_StudentClassrooms']);
        foreach ([
            '/api/v1/tutoring/classrooms',
            '/api/v1/tutoring/board',
            '/api/v1/tutoring/classrooms/audit-logs',
            "/api/v1/tutoring/classrooms/{$classroomId}/audit-logs",
        ] as $studentUri) {
            $res = $this->handleRequest(
                $this->studentRequest('GET', $studentUri, $studentId)
            );
            $this->assertJsonResponse($res, 403, null, 'FORBIDDEN');
        }

        // Internal manager can create, PUT, PATCH, and DELETE classrooms.
        $create = $this->handleRequest(
            $this->internalManagerRequest(
                'POST',
                '/api/v1/tutoring/classrooms',
                $internalManagerId,
                ['name' => 'TUT_TST_InternalManagerCreated']
            )
        );
        $createdData = $this->assertJsonResponse($create, 201);
        $createdId = (int) $createdData['data']['id'];
        $this->assertSame('TUT_TST_InternalManagerCreated', $createdData['data']['name']);

        $put = $this->handleRequest(
            $this->internalManagerRequest(
                'PUT',
                "/api/v1/tutoring/classrooms/{$createdId}",
                $internalManagerId,
                ['name' => 'TUT_TST_InternalManagerPut']
            )
        );
        $putData = $this->assertJsonResponse($put, 200);
        $this->assertSame('TUT_TST_InternalManagerPut', $putData['data']['name']);

        $patch = $this->handleRequest(
            $this->internalManagerRequest(
                'PATCH',
                "/api/v1/tutoring/classrooms/{$createdId}",
                $internalManagerId,
                ['name' => 'TUT_TST_InternalManagerPatched']
            )
        );
        $patchData = $this->assertJsonResponse($patch, 200);
        $this->assertSame('TUT_TST_InternalManagerPatched', $patchData['data']['name']);

        $delete = $this->handleRequest(
            $this->internalManagerRequest(
                'DELETE',
                "/api/v1/tutoring/classrooms/{$createdId}",
                $internalManagerId
            )
        );
        $this->assertJsonResponse($delete, 200);

        $stmt = $this->db->prepare('SELECT is_active FROM tutoring_classrooms WHERE id = :id');
        $stmt->execute(['id' => $createdId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());

        // Audit logs for the created classroom capture internal_manager actor accurately.
        $createdAudit = $this->handleRequest(
            $this->internalManagerRequest(
                'GET',
                "/api/v1/tutoring/classrooms/{$createdId}/audit-logs",
                $internalManagerId
            )
        );
        $createdAuditData = $this->assertJsonResponse($createdAudit, 200);
        $this->assertCount(4, $createdAuditData['data']);
        foreach ($createdAuditData['data'] as $row) {
            $this->assertSame($internalManagerId, (int) $row['actor_user_id']);
            $this->assertSame('internal_manager', $row['actor_role']);
        }
        $this->assertSame('deleted', $createdAuditData['data'][0]['action']);
        $this->assertSame('updated', $createdAuditData['data'][1]['action']);
        $this->assertSame('updated', $createdAuditData['data'][2]['action']);
        $this->assertSame('created', $createdAuditData['data'][3]['action']);
    }

    public function testOnlyAdminAndInternalManagerCanMutateClassroomColumnsWhileStaffCanRead(): void
    {
        $teacher = $this->seedTeacher();

        // Teacher and supporter cannot create classrooms
        $teacherCreate = $this->handleRequest(
            $this->teacherRequest('POST', '/api/v1/tutoring/classrooms', $teacher, [
                'name' => 'TUT_TST_ForbiddenTeacher',
            ])
        );
        $this->assertJsonResponse($teacherCreate, 403, null, 'FORBIDDEN');

        $supporterCreate = $this->handleRequest(
            $this->supporterRequest('POST', '/api/v1/tutoring/classrooms', [
                'name' => 'TUT_TST_ForbiddenSupporter',
            ], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($supporterCreate, 403, null, 'FORBIDDEN');

        $created = $this->handleRequest(
            $this->adminRequest('POST', '/api/v1/tutoring/classrooms', [
                'name'         => 'TUT_TST_Column 1',
                'class_name'   => 'TUT_TST_Column 1',
                'field'        => 'تجربی',
                'teacher_name' => 'TUT_TST_Dr_Mohammadi',
            ], ['Origin' => 'http://localhost'])
        );
        $createdData = $this->assertJsonResponse($created, 201);
        $classroomId = (int) $createdData['data']['id'];
        $this->assertSame('TUT_TST_Column 1', $createdData['data']['name']);
        $this->assertSame('TUT_TST_Dr_Mohammadi', $createdData['data']['teacher_name']);
        $this->assertSame('تجربی', $createdData['data']['field']);

        // Staff (supporter & teacher) can still read GET endpoints
        $board = $this->handleRequest($this->supporterRequest('GET', '/api/v1/tutoring/board'));
        $boardData = $this->assertJsonResponse($board, 200);
        $entry = $this->findBoardEntry($boardData['data'], $classroomId);
        $this->assertNotNull($entry);
        $this->assertSame('TUT_TST_Dr_Mohammadi', $entry['teacher_name']);

        $listAsTeacher = $this->handleRequest($this->teacherRequest('GET', '/api/v1/tutoring/classrooms', $teacher));
        $this->assertJsonResponse($listAsTeacher, 200);

        // Non-admin cannot PUT, PATCH, or DELETE classrooms
        $teacherPut = $this->handleRequest(
            $this->teacherRequest('PUT', "/api/v1/tutoring/classrooms/{$classroomId}", $teacher, [
                'name' => 'TUT_TST_Blocked',
            ])
        );
        $this->assertJsonResponse($teacherPut, 403, null, 'FORBIDDEN');

        $supporterPatch = $this->handleRequest(
            $this->supporterRequest('PATCH', "/api/v1/tutoring/classrooms/{$classroomId}", [
                'name' => 'TUT_TST_Blocked',
            ], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($supporterPatch, 403, null, 'FORBIDDEN');

        $teacherDelete = $this->handleRequest(
            $this->teacherRequest('DELETE', "/api/v1/tutoring/classrooms/{$classroomId}", $teacher)
        );
        $this->assertJsonResponse($teacherDelete, 403, null, 'FORBIDDEN');

        // Admin can update and delete classroom configuration
        $updated = $this->handleRequest(
            $this->adminRequest('PUT', "/api/v1/tutoring/classrooms/{$classroomId}", [
                'name'         => 'TUT_TST_Column 1 Renamed',
                'teacher_name' => 'TUT_TST_Dr_Hosseini',
                'field'        => 'ریاضی',
            ], ['Origin' => 'http://localhost'])
        );
        $updatedData = $this->assertJsonResponse($updated, 200);
        $this->assertSame('TUT_TST_Column 1 Renamed', $updatedData['data']['name']);
        $this->assertSame('TUT_TST_Dr_Hosseini', $updatedData['data']['teacher_name']);
        $this->assertSame('ریاضی', $updatedData['data']['field']);

        $deleted = $this->handleRequest(
            $this->adminRequest('DELETE', "/api/v1/tutoring/classrooms/{$classroomId}", [], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($deleted, 200);

        $boardAfter = $this->handleRequest($this->supporterRequest('GET', '/api/v1/tutoring/board'));
        $boardAfterData = $this->assertJsonResponse($boardAfter, 200);
        $this->assertNull($this->findBoardEntry($boardAfterData['data'], $classroomId));

        // Verify classroom configuration audit logs recorded created, updated, and deleted events
        $auditRes = $this->handleRequest(
            $this->supporterRequest('GET', "/api/v1/tutoring/classrooms/{$classroomId}/audit-logs")
        );
        $auditData = $this->assertJsonResponse($auditRes, 200);
        $this->assertCount(3, $auditData['data']);
        $this->assertSame('deleted', $auditData['data'][0]['action']);
        $this->assertSame(1, $auditData['data'][0]['actor_user_id']);
        $this->assertSame('admin', $auditData['data'][0]['actor_role']);

        $this->assertSame('updated', $auditData['data'][1]['action']);
        $this->assertSame(1, $auditData['data'][1]['actor_user_id']);
        $this->assertSame('TUT_TST_Column 1', $auditData['data'][1]['changes']['diff']['name']['from']);
        $this->assertSame('TUT_TST_Column 1 Renamed', $auditData['data'][1]['changes']['diff']['name']['to']);

        $this->assertSame('created', $auditData['data'][2]['action']);
        $this->assertSame(1, $auditData['data'][2]['actor_user_id']);
        $this->assertNotEmpty($auditData['data'][2]['timestamp']);
    }

    /**
     * @param array<int,array<string,mixed>> $board
     * @return array<string,mixed>|null
     */
    private function findBoardEntry(array $board, int $classroomId): ?array
    {
        foreach ($board as $entry) {
            if ((int) $entry['classroom_id'] === $classroomId) {
                return $entry;
            }
        }

        return null;
    }
}
