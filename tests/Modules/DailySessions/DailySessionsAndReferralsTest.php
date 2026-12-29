<?php

declare(strict_types=1);

namespace Tests\Modules\DailySessions;

use App\Core\Auth;
use App\Modules\Bot\IranDay;
use App\Modules\DailySessions\CheckinService;
use DateTimeImmutable;
use Psr\Http\Message\ServerRequestInterface;
use Tests\TestCase;

class DailySessionsAndReferralsTest extends TestCase
{
    private const FIELD = 'DS_TST_FIELD';
    private const TAG = 'DS_TST_';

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
        $this->db->exec("DELETE FROM remedial_referrals WHERE student_id IN (SELECT id FROM students WHERE field = '" . self::FIELD . "')");
        $this->db->exec("DELETE FROM teacher_checkins WHERE instructor_id IN (SELECT id FROM instructors WHERE name LIKE '" . self::TAG . "%')");
        $this->db->exec("DELETE FROM daily_session_students WHERE student_id IN (SELECT id FROM students WHERE field = '" . self::FIELD . "')");
        $this->db->exec("DELETE FROM daily_session_classrooms WHERE classroom_id IN (SELECT id FROM tutoring_classrooms WHERE name LIKE '" . self::TAG . "%')");
        $this->db->exec("DELETE FROM daily_sessions WHERE session_date IN ('2035-05-10', '2035-05-11', '" . IranDay::today() . "')");
        $this->db->exec("DELETE FROM session_templates WHERE name LIKE '" . self::TAG . "%'");
        $this->db->exec("DELETE FROM tutoring_sessions WHERE classroom_id IN (SELECT id FROM tutoring_classrooms WHERE name LIKE '" . self::TAG . "%')");
        $this->db->exec("DELETE FROM tutoring_classrooms WHERE name LIKE '" . self::TAG . "%'");
        $this->db->exec("DELETE FROM daily_attendance WHERE student_id IN (SELECT id FROM students WHERE field = '" . self::FIELD . "')");
        $this->db->exec("DELETE FROM exam_results WHERE student_id IN (SELECT id FROM students WHERE field = '" . self::FIELD . "')");
        $this->db->exec("DELETE FROM users WHERE username LIKE '09987766%' OR username LIKE 'ds_tst_%'");
        $this->db->exec("DELETE FROM students WHERE field = '" . self::FIELD . "'");
        $this->db->exec("DELETE FROM instructors WHERE name LIKE '" . self::TAG . "%'");
    }

    private function seedInstructor(string $name, ?string $phone = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO instructors (name, phone, title, display_order, is_active)
             VALUES (:name, :phone, :title, 0, 1)'
        );
        $stmt->execute([
            'name'  => self::TAG . $name,
            'phone' => $phone,
            'title' => 'ادبیات',
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @return array{user_id:int,instructor_id:int}
     */
    private function seedTeacherUser(string $name, string $phone): array
    {
        $instructorId = $this->seedInstructor($name, $phone);
        $stmt = $this->db->prepare(
            "INSERT INTO users (full_name, username, phone, password_hash, role, linked_id, is_active, created_at)
             VALUES (:full_name, :username, :phone, :password_hash, 'teacher', :linked_id, 1, NOW())"
        );
        $stmt->execute([
            'full_name'     => self::TAG . $name,
            'username'      => $phone,
            'phone'         => $phone,
            'password_hash' => password_hash('TmpPass#99', PASSWORD_DEFAULT),
            'linked_id'     => $instructorId,
        ]);

        return ['user_id' => (int) $this->db->lastInsertId(), 'instructor_id' => $instructorId];
    }

    private function seedInternalManager(string $phone = '09987766001'): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO users (full_name, username, phone, password_hash, role, is_active, created_at)
             VALUES (:full_name, :username, :phone, :password_hash, 'internal_manager', 1, NOW())"
        );
        $stmt->execute([
            'full_name'     => self::TAG . 'InternalMgr',
            'username'      => $phone,
            'phone'         => $phone,
            'password_hash' => password_hash('TmpPass#99', PASSWORD_DEFAULT),
        ]);

        return (int) $this->db->lastInsertId();
    }

    private function seedClassroom(int $instructorId, string $name): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tutoring_classrooms (name, instructor_id, sort_order, is_active, created_at)
             VALUES (:name, :instructor_id, 1, 1, NOW())'
        );
        $stmt->execute([
            'name'          => self::TAG . $name,
            'instructor_id' => $instructorId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $query
     */
    private function roleRequest(
        string $method,
        string $uri,
        int $userId,
        string $role,
        array $data = [],
        array $query = [],
        ?int $instructorId = null
    ): ServerRequestInterface {
        $claims = [
            'id'              => $userId,
            'role'            => $role,
            'two_fa_verified' => true,
        ];
        if ($instructorId !== null) {
            $claims['instructor_id'] = $instructorId;
        }
        $token = Auth::encode($claims);

        $request = $this->jsonRequest($method, $uri, $data, ['Origin' => 'http://localhost']);
        if ($query !== []) {
            $request = $request->withQueryParams($query);
        }

        return $request->withCookieParams(['famo_jwt' => $token]);
    }

    public function testSameInstructorDualClassroomConcurrencyAllowedAndOtherInstructorRejectedWith409(): void
    {
        $internalUserId = $this->seedInternalManager('09987766010');
        $teacherA = $this->seedTeacherUser('TeacherA', '09987766011');
        $teacherB = $this->seedTeacherUser('TeacherB', '09987766012');

        // Same instructor owns two classrooms: ادبیات and عربی
        $roomAdabiat = $this->seedClassroom($teacherA['instructor_id'], 'ادبیات');
        $roomArabi = $this->seedClassroom($teacherA['instructor_id'], 'عربی');
        // Different instructor owns فیزیک
        $roomPhysics = $this->seedClassroom($teacherB['instructor_id'], 'فیزیک');

        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'Student1']);

        // Open today's daily session
        $openRes = $this->handleRequest(
            $this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager')
        );
        $openData = $this->assertJsonResponse($openRes, 201);
        $dsId = (int) $openData['data']['id'];

        // Add student & all 3 classrooms to daily session
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students", $internalUserId, 'internal_manager', ['student_id' => $studentId])),
            201
        );
        foreach ([$roomAdabiat, $roomArabi, $roomPhysics] as $cid) {
            $this->assertJsonResponse(
                $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/classrooms", $internalUserId, 'internal_manager', ['classroom_id' => $cid, 'field' => 'تجربی'])),
                201
            );
        }

        // Refer student to all 3 classrooms
        $refAdabiat = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $studentId,
                'classroom_id' => $roomAdabiat,
            ])),
            201
        )['data'];
        $refArabi = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $studentId,
                'classroom_id' => $roomArabi,
            ])),
            201
        )['data'];
        $refPhysics = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $studentId,
                'classroom_id' => $roomPhysics,
            ])),
            201
        )['data'];

        // Duplicate active referral in same classroom -> 409
        $dupRef = $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
            'student_id'   => $studentId,
            'classroom_id' => $roomAdabiat,
        ]));
        $this->assertJsonResponse($dupRef, 409, null, 'CONFLICT');

        // Teacher A starts ادبیات -> 200 (in_progress)
        $startAdabiat = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refAdabiat['id']}/start", $teacherA['user_id'], 'teacher', [], [], $teacherA['instructor_id'])
        );
        $startAdabiatData = $this->assertJsonResponse($startAdabiat, 200);
        $this->assertSame('in_progress', $startAdabiatData['data']['status']);
        $this->assertNotNull($startAdabiatData['data']['tutoring_session_id']);

        // Teacher A concurrently starts عربی (SAME instructor!) -> 200 ALLOWED
        $startArabi = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refArabi['id']}/start", $teacherA['user_id'], 'teacher', [], [], $teacherA['instructor_id'])
        );
        $startArabiData = $this->assertJsonResponse($startArabi, 200);
        $this->assertSame('in_progress', $startArabiData['data']['status']);
        $this->assertNotSame($startAdabiatData['data']['tutoring_session_id'], $startArabiData['data']['tutoring_session_id']);

        // Teacher B tries to start فیزیک while student is open with Teacher A -> 409 CONFLICT
        $startPhysicsConflict = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refPhysics['id']}/start", $teacherB['user_id'], 'teacher', [], [], $teacherB['instructor_id'])
        );
        $this->assertJsonResponse($startPhysicsConflict, 409, null, 'CONFLICT');

        // Teacher A ends both ادبیات & عربی -> completed
        $endAdabiat = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refAdabiat['id']}/end", $teacherA['user_id'], 'teacher', [], [], $teacherA['instructor_id'])
        );
        $this->assertSame('completed', $this->assertJsonResponse($endAdabiat, 200)['data']['status']);

        $endArabi = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refArabi['id']}/end", $teacherA['user_id'], 'teacher', [], [], $teacherA['instructor_id'])
        );
        $this->assertSame('completed', $this->assertJsonResponse($endArabi, 200)['data']['status']);

        // Now Teacher B can start فیزیک -> 200
        $startPhysicsOk = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refPhysics['id']}/start", $teacherB['user_id'], 'teacher', [], [], $teacherB['instructor_id'])
        );
        $this->assertSame('in_progress', $this->assertJsonResponse($startPhysicsOk, 200)['data']['status']);
    }

    public function testTeacherCannotStartOrEndAnotherTeachersReferralAndSeesOnlyOwnReferrals(): void
    {
        $internalUserId = $this->seedInternalManager('09987766020');
        $teacherA = $this->seedTeacherUser('OwnerTeacher', '09987766021');
        $teacherB = $this->seedTeacherUser('OtherTeacher', '09987766022');
        $roomA = $this->seedClassroom($teacherA['instructor_id'], 'RoomA');
        $roomB = $this->seedClassroom($teacherB['instructor_id'], 'RoomB');
        $studentId = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'Student2']);

        $dsId = (int) $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager')),
            201
        )['data']['id'];

        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students", $internalUserId, 'internal_manager', ['student_id' => $studentId]));
        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/classrooms", $internalUserId, 'internal_manager', ['classroom_id' => $roomA]));
        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/classrooms", $internalUserId, 'internal_manager', ['classroom_id' => $roomB]));

        $refA = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $studentId,
                'classroom_id' => $roomA,
            ])),
            201
        )['data'];

        // Teacher B tries to start Teacher A's referral -> 403 FORBIDDEN
        $intrudeStart = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refA['id']}/start", $teacherB['user_id'], 'teacher', [], [], $teacherB['instructor_id'])
        );
        $this->assertJsonResponse($intrudeStart, 403, null, 'FORBIDDEN');

        // Teacher B's GET /teacher/referrals does NOT include Teacher A's referral
        $listB = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', '/api/v1/teacher/referrals', $teacherB['user_id'], 'teacher', [], [], $teacherB['instructor_id'])),
            200
        )['data'];
        $this->assertCount(0, $listB['referrals']);

        // Teacher A starts own referral, then Teacher B tries to end it -> 403 FORBIDDEN
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/referrals/{$refA['id']}/start", $teacherA['user_id'], 'teacher', [], [], $teacherA['instructor_id'])),
            200
        );
        $intrudeEnd = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/referrals/{$refA['id']}/end", $teacherB['user_id'], 'teacher', [], [], $teacherB['instructor_id'])
        );
        $this->assertJsonResponse($intrudeEnd, 403, null, 'FORBIDDEN');
    }

    public function testIdempotentDailySessionAndTemplateSnapshotIsolation(): void
    {
        $internalUserId = $this->seedInternalManager('09987766030');
        $teacher = $this->seedTeacherUser('TplTeacher', '09987766031');
        $room1 = $this->seedClassroom($teacher['instructor_id'], 'TplRoom1');
        $room2 = $this->seedClassroom($teacher['instructor_id'], 'TplRoom2');
        $student1 = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'TplStu1']);
        $student2 = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'TplStu2']);
        $student3 = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'TplStu3']);

        // 2035-05-10 is a Thursday (ISO weekday = 4)
        $targetDate = '2035-05-10';
        $isoWeekday = (int) (new DateTimeImmutable($targetDate . ' 12:00:00', IranDay::timezone()))->format('N');

        // Create weekday template with student1 + room1
        $tplRes = $this->handleRequest(
            $this->roleRequest('POST', '/api/v1/session-templates', $internalUserId, 'internal_manager', [
                'name'        => self::TAG . 'Thursday Template',
                'weekday'     => $isoWeekday,
                'is_active'   => true,
                'student_ids' => [$student1],
                'classrooms'  => [['field' => 'تجربی', 'classroom_id' => $room1, 'sort_order' => 1]],
            ])
        );
        $tplId = (int) $this->assertJsonResponse($tplRes, 201)['data']['id'];

        // Open daily session (1st call -> 201)
        $firstOpen = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [
                'session_date' => $targetDate,
            ])),
            201
        )['data'];
        $dsId = (int) $firstOpen['id'];
        $this->assertSame($tplId, $firstOpen['template_id']);

        // Second call -> 200 idempotent, exact same ID
        $secondOpen = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [
                'session_date' => $targetDate,
            ])),
            200
        )['data'];
        $this->assertSame($dsId, (int) $secondOpen['id']);

        // Mutate daily session: add student2, remove student1, add room2
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students", $internalUserId, 'internal_manager', ['student_id' => $student2])),
            201
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('DELETE', "/api/v1/daily-sessions/{$dsId}/students/{$student1}", $internalUserId, 'internal_manager')),
            200
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/classrooms", $internalUserId, 'internal_manager', ['classroom_id' => $room2, 'field' => 'ریاضی'])),
            201
        );

        // Template MUST remain untouched (still only student1 and room1)
        $tplAfterSessionEdit = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', "/api/v1/session-templates/{$tplId}", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertSame([$student1], array_column($tplAfterSessionEdit['students'], 'student_id'));
        $this->assertSame([$room1], array_column($tplAfterSessionEdit['classrooms'], 'classroom_id'));

        // Now mutate the template to have student3 only
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('PUT', "/api/v1/session-templates/{$tplId}", $internalUserId, 'internal_manager', [
                'student_ids' => [$student3],
            ])),
            200
        );

        // Already-opened daily session MUST remain untouched (still only student2, not student3)
        $board = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', "/api/v1/daily-sessions/{$dsId}/board", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertSame([$student2], array_column($board['students'], 'student_id'));
        $this->assertSame([$room1, $room2], array_column($board['classrooms'], 'classroom_id'));
    }

    public function testCloseSessionQrCheckinManualAuditAndInstructorAccounts(): void
    {
        $internalUserId = $this->seedInternalManager('09987766040');

        // Instructor without phone -> POST /instructors/{id}/account returns 422
        $noPhoneInstId = $this->seedInstructor('NoPhoneTeacher', null);
        $noPhoneRes = $this->handleRequest(
            $this->adminRequest('POST', "/api/v1/instructors/{$noPhoneInstId}/account", [], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($noPhoneRes, 422, null, 'VALIDATION_ERROR');

        // Set phone on instructor & create teacher account -> 201 with random 8-char password
        $this->assertJsonResponse(
            $this->handleRequest($this->adminRequest('PATCH', "/api/v1/instructors/{$noPhoneInstId}", ['phone' => '09987766041'], ['Origin' => 'http://localhost'])),
            200
        );
        $acctRes = $this->handleRequest(
            $this->adminRequest('POST', "/api/v1/instructors/{$noPhoneInstId}/account", [], ['Origin' => 'http://localhost'])
        );
        $acctData = $this->assertJsonResponse($acctRes, 201)['data'];
        $this->assertSame('09987766041', $acctData['username']);
        $this->assertSame(8, strlen($acctData['password']));
        $this->assertNotSame('1234', $acctData['password']);

        // Duplicate account -> 409
        $dupAcct = $this->handleRequest(
            $this->adminRequest('POST', "/api/v1/instructors/{$noPhoneInstId}/account", [], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($dupAcct, 409, null, 'CONFLICT');

        // Sync phone update to users table
        $this->assertJsonResponse(
            $this->handleRequest($this->adminRequest('PATCH', "/api/v1/instructors/{$noPhoneInstId}", ['phone' => '09987766042', 'name' => self::TAG . 'RenamedTeacher'], ['Origin' => 'http://localhost'])),
            200
        );
        $linkedUser = $this->fetchOne('users', ['id' => $acctData['user_id']]);
        $this->assertSame('09987766042', $linkedUser['phone']);
        $this->assertSame(self::TAG . 'RenamedTeacher', $linkedUser['full_name']);

        // QR & Manual check-in + Close session
        $room = $this->seedClassroom($noPhoneInstId, 'CloseRoom');
        $student = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'CloseStudent']);

        $dsId = (int) $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', ['session_date' => '2035-05-11'])),
            201
        )['data']['id'];
        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students", $internalUserId, 'internal_manager', ['student_id' => $student]));
        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/classrooms", $internalUserId, 'internal_manager', ['classroom_id' => $room]));

        // QR token verification & check-in
        $qrData = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', "/api/v1/daily-sessions/{$dsId}/checkin-qr", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertNotEmpty($qrData['token']);

        // Invalid QR token -> 422
        $badQr = $this->handleRequest(
            $this->roleRequest('POST', '/api/v1/checkin', (int) $acctData['user_id'], 'teacher', [
                'daily_session_id' => $dsId,
                'token'            => 'invalid-token',
            ], [], $noPhoneInstId)
        );
        $this->assertJsonResponse($badQr, 422, null, 'INVALID_QR_TOKEN');

        // Valid QR token -> 201
        $goodQr = $this->handleRequest(
            $this->roleRequest('POST', '/api/v1/checkin', (int) $acctData['user_id'], 'teacher', [
                'daily_session_id' => $dsId,
                'token'            => $qrData['token'],
            ], [], $noPhoneInstId)
        );
        $this->assertSame('qr', $this->assertJsonResponse($goodQr, 201)['data']['method']);

        // Manual check-in for a second instructor (by admin acting as internal, recording real admin user id)
        $inst2 = $this->seedInstructor('ManualCheckinTeacher', '09987766049');
        $manualRes = $this->handleRequest(
            $this->adminRequest('POST', "/api/v1/daily-sessions/{$dsId}/checkins/manual", [
                'instructor_id' => $inst2,
                'reason'        => 'گوشی خاموش بود',
            ], ['Origin' => 'http://localhost'])
        );
        $manualData = $this->assertJsonResponse($manualRes, 201)['data'];
        $this->assertSame('manual', $manualData['method']);
        $this->assertSame(1, $manualData['recorded_by']);

        // Admin GET /api/v1/checkins?method=manual returns manual check-in; internal_manager gets 403
        $adminList = $this->assertJsonResponse(
            $this->handleRequest($this->adminRequest('GET', '/api/v1/checkins')->withQueryParams([
                'method'    => 'manual',
                'date_from' => '2035-05-11',
                'date_to'   => '2035-05-11',
            ])),
            200
        )['data'];
        $this->assertCount(1, $adminList);
        $this->assertSame($inst2, $adminList[0]['instructor_id']);

        $internalBlocked = $this->handleRequest(
            $this->roleRequest('GET', '/api/v1/checkins', $internalUserId, 'internal_manager')
        );
        $this->assertJsonResponse($internalBlocked, 403, null, 'FORBIDDEN');

        // Pending referral becomes no_show on close
        $pendingRef = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $student,
                'classroom_id' => $room,
            ])),
            201
        )['data'];

        $closeRes = $this->handleRequest(
            $this->adminRequest('POST', "/api/v1/daily-sessions/{$dsId}/close", [], ['Origin' => 'http://localhost'])
        );
        $closeData = $this->assertJsonResponse($closeRes, 200)['data'];
        $this->assertSame('closed', $closeData['daily_session']['status']);
        $this->assertSame(1, $closeData['daily_session']['closed_by']);
        $this->assertSame(1, $closeData['no_show_count']);

        $refRow = $this->fetchOne('remedial_referrals', ['id' => $pendingRef['id']]);
        $this->assertSame('no_show', $refRow['status']);
        $this->assertNotNull($refRow['no_show_at']);

        // Deleting instructor deactivates users row (is_active = 0) instead of deleting it
        $this->assertJsonResponse(
            $this->handleRequest($this->adminRequest('DELETE', "/api/v1/instructors/{$noPhoneInstId}", [], ['Origin' => 'http://localhost'])),
            200
        );
        $deactivatedUser = $this->fetchOne('users', ['id' => $acctData['user_id']]);
        $this->assertNotNull($deactivatedUser);
        $this->assertSame(0, (int) $deactivatedUser['is_active']);
    }

    public function testCheckinQrAcceptsPrevious60SecondBucketAndRejectsOlder(): void
    {
        $service = new CheckinService();
        $period = CheckinService::QR_PERIOD_SECONDS;
        $now = 1_800_000_065; // bucket = 30,000,001
        $currentToken = $service->computeToken(42, intdiv($now, $period));
        $prevToken = $service->computeToken(42, intdiv($now, $period) - 1);
        $expiredToken = $service->computeToken(42, intdiv($now, $period) - 2);

        $this->assertTrue($service->verifyToken(42, $currentToken, $now));
        $this->assertTrue($service->verifyToken(42, $prevToken, $now));
        $this->assertFalse($service->verifyToken(42, $expiredToken, $now));
    }

    public function testStudentAbsenceSortingAndExamLifecycleInsideDailySession(): void
    {
        $internalUserId = $this->seedInternalManager('09987766050');
        $teacher = $this->seedTeacherUser('ExamTeacher', '09987766051');
        $room = $this->seedClassroom($teacher['instructor_id'], 'ExamRoom');

        $studentAlpha = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'Alpha']);
        $studentBeta = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'Beta']);

        $dsId = (int) $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager')),
            201
        )['data']['id'];

        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students", $internalUserId, 'internal_manager', ['student_id' => $studentAlpha]));
        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students", $internalUserId, 'internal_manager', ['student_id' => $studentBeta]));
        $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/classrooms", $internalUserId, 'internal_manager', ['classroom_id' => $room]));

        // Finish before start -> 409 INVALID_STATE
        $finishEarly = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentBeta}/exam/finish", $internalUserId, 'internal_manager')
        );
        $this->assertJsonResponse($finishEarly, 409, null, 'INVALID_STATE');

        // Start exam for Beta
        $startRes = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentBeta}/exam/start", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertNotNull($startRes['exam_started_at']);
        $this->assertNull($startRes['exam_ended_at']);

        // Cannot mark Beta absent while exam is in progress -> 409 CONFLICT
        $absentInExam = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentBeta}/absent", $internalUserId, 'internal_manager')
        );
        $this->assertJsonResponse($absentInExam, 409, null, 'CONFLICT');

        // Finish exam for Beta
        $finishRes = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentBeta}/exam/finish", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertNotNull($finishRes['exam_ended_at']);

        // Reset Beta back to in_progress, then back to not_started
        $reopenRes = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentBeta}/exam/reset", $internalUserId, 'internal_manager', ['target' => 'in_progress'])),
            200
        )['data'];
        $this->assertNotNull($reopenRes['exam_started_at']);
        $this->assertNull($reopenRes['exam_ended_at']);

        $resetRes = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentBeta}/exam/reset", $internalUserId, 'internal_manager', ['target' => 'not_started'])),
            200
        )['data'];
        $this->assertNull($resetRes['exam_started_at']);
        $this->assertNull($resetRes['exam_ended_at']);

        // Mark Alpha absent: stays in board, ordered AFTER Beta, blocks referrals & exam actions
        $absentAlpha = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentAlpha}/absent", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertSame('absent', $absentAlpha['attendance_status']);
        $this->assertNotNull($absentAlpha['absent_at']);

        $boardAfterAbsent = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', "/api/v1/daily-sessions/{$dsId}/board", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertCount(2, $boardAfterAbsent['students']);
        $this->assertSame([$studentBeta, $studentAlpha], array_column($boardAfterAbsent['students'], 'student_id'));

        $referAbsent = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $studentAlpha,
                'classroom_id' => $room,
            ])
        );
        $this->assertJsonResponse($referAbsent, 409, null, 'STUDENT_ABSENT');

        $examAbsent = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentAlpha}/exam/start", $internalUserId, 'internal_manager')
        );
        $this->assertJsonResponse($examAbsent, 409, null, 'STUDENT_ABSENT');

        // Restore Alpha to present -> returns before Beta and allows referral
        $presentAlpha = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentAlpha}/present", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertSame('present', $presentAlpha['attendance_status']);
        $this->assertNull($presentAlpha['absent_at']);

        $boardAfterPresent = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', "/api/v1/daily-sessions/{$dsId}/board", $internalUserId, 'internal_manager')),
            200
        )['data'];
        $this->assertSame([$studentAlpha, $studentBeta], array_column($boardAfterPresent['students'], 'student_id'));

        // Cannot mark student absent while actively in an in_progress classroom referral
        $refAlpha = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $studentAlpha,
                'classroom_id' => $room,
            ])),
            201
        )['data'];
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/referrals/{$refAlpha['id']}/start", $teacher['user_id'], 'teacher', [], [], $teacher['instructor_id'])),
            200
        );
        $absentInClass = $this->handleRequest(
            $this->roleRequest('POST', "/api/v1/daily-sessions/{$dsId}/students/{$studentAlpha}/absent", $internalUserId, 'internal_manager')
        );
        $this->assertJsonResponse($absentInClass, 409, null, 'CONFLICT');
    }

    public function testListDailySessionsReturnsHistoryWithCountsAndFilters(): void
    {
        $internalUserId = $this->seedInternalManager('09987766020');
        $teacher = $this->seedTeacherUser('HistoryTeacher', '09987766021');
        $room = $this->seedClassroom($teacher['instructor_id'], 'HistoryRoom');
        $studentA = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'HistA']);
        $studentB = $this->seedStudent(['field' => self::FIELD, 'name' => self::TAG . 'HistB']);

        $tpl = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/session-templates', $internalUserId, 'internal_manager', [
                'name'        => self::TAG . 'TplHist',
                'weekday'     => 4,
                'is_active'   => 1,
                'student_ids' => [$studentA, $studentB],
                'classrooms'  => [['classroom_id' => $room, 'field' => self::FIELD, 'sort_order' => 1]],
            ])),
            201
        )['data'];

        $pastSession = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [
                'session_date' => '2035-05-10',
                'template_id'  => (int) $tpl['id'],
            ])),
            201
        )['data'];
        $pastId = (int) $pastSession['id'];

        $newerSession = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [
                'session_date' => '2035-05-11',
                'template_id'  => (int) $tpl['id'],
            ])),
            201
        )['data'];
        $newerId = (int) $newerSession['id'];

        // Mark studentA absent and studentB exam started on past session; create referral & complete it
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$pastId}/students/{$studentA}/absent", $internalUserId, 'internal_manager')),
            200
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$pastId}/students/{$studentB}/exam/start", $internalUserId, 'internal_manager')),
            200
        );
        $ref = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$pastId}/referrals", $internalUserId, 'internal_manager', [
                'student_id'   => $studentB,
                'classroom_id' => $room,
            ])),
            201
        )['data'];
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/referrals/{$ref['id']}/start", $teacher['user_id'], 'teacher', [], [], $teacher['instructor_id'])),
            200
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/referrals/{$ref['id']}/end", $teacher['user_id'], 'teacher', [], [], $teacher['instructor_id'])),
            200
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$pastId}/checkins/manual", $internalUserId, 'internal_manager', [
                'instructor_id' => $teacher['instructor_id'],
                'reason'        => 'test history',
            ])),
            201
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('POST', "/api/v1/daily-sessions/{$pastId}/close", $internalUserId, 'internal_manager')),
            200
        );

        // Date range returns newest first
        $listBody = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [], [
                'from'     => '2035-05-10',
                'to'       => '2035-05-11',
                'per_page' => 10,
            ])),
            200
        );
        $this->assertSame([$newerId, $pastId], array_column($listBody['data'], 'id'));
        $this->assertSame(2, $listBody['pagination']['total']);
        $this->assertSame(1, $listBody['pagination']['total_pages']);

        $pastSummary = $listBody['data'][1];
        $this->assertSame(self::TAG . 'TplHist', $pastSummary['template_name']);
        $this->assertSame('closed', $pastSummary['status']);
        $this->assertSame(2, $pastSummary['student_count']);
        $this->assertSame(1, $pastSummary['present_count']);
        $this->assertSame(1, $pastSummary['absent_count']);
        $this->assertSame(1, $pastSummary['exam_entered_count']);
        $this->assertSame(1, $pastSummary['classroom_count']);
        $this->assertSame(1, $pastSummary['referral_count']);
        $this->assertSame(1, $pastSummary['completed_referral_count']);
        $this->assertSame(0, $pastSummary['no_show_count']);
        $this->assertSame(1, $pastSummary['teacher_checkin_count']);

        // Status filter returns only closed sessions
        $closedOnly = $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [], [
                'from'   => '2035-05-10',
                'to'     => '2035-05-11',
                'status' => 'closed',
            ])),
            200
        );
        $this->assertSame([$pastId], array_column($closedOnly['data'], 'id'));

        // Validation rejects bad status / bad date
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [], ['status' => 'invalid'])),
            422,
            null,
            'VALIDATION_ERROR'
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', '/api/v1/daily-sessions', $internalUserId, 'internal_manager', [], ['from' => '1405-01-01'])),
            422,
            null,
            'VALIDATION_ERROR'
        );

        // Non-internal role is forbidden
        $this->assertJsonResponse(
            $this->handleRequest($this->roleRequest('GET', '/api/v1/daily-sessions', $teacher['user_id'], 'teacher', [], [], $teacher['instructor_id'])),
            403
        );
    }
}
