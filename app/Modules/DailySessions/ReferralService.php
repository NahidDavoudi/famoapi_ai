<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Auth\User;
use App\Modules\Bot\IranDay;
use App\Modules\Tutoring\Tutoring;
use PDO;
use App\Modules\Curriculum\PersianTextNormalizer;

class ReferralService
{
    /**
     * Create a remedial referral from internal manager (or admin) to a classroom.
     * Student must be in active daily_session_students and classroom in active
     * daily_session_classrooms. Never touches daily_attendance.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(int $dailySessionId, array $data, object $actor): array
    {
        $studentId = (int) ($data['student_id'] ?? 0);
        $classroomId = (int) ($data['classroom_id'] ?? 0);
        if ($studentId <= 0 || $classroomId <= 0) {
            throw new ApiException('شناسه دانش‌آموز و کلاس الزامی است', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $sessionStmt = $db->prepare('SELECT id, session_date, status FROM daily_sessions WHERE id = :id LIMIT 1');
        $sessionStmt->execute(['id' => $dailySessionId]);
        $session = $sessionStmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($session)) {
            throw new ApiException('جلسه روزانه یافت نشد', 404, 'NOT_FOUND');
        }
        if ($session['status'] !== 'open') {
            throw new ApiException('امکان ثبت ارجاع در جلسه بسته‌شده وجود ندارد', 409, 'SESSION_CLOSED');
        }

        $stCheck = $db->prepare(
            'SELECT 1 FROM daily_session_students
              WHERE daily_session_id = :dsid AND student_id = :student_id AND removed_at IS NULL
              LIMIT 1'
        );
        $stCheck->execute(['dsid' => $dailySessionId, 'student_id' => $studentId]);
        if ($stCheck->fetchColumn() === false) {
            throw new ApiException('این دانش‌آموز در لیست فعال جلسه امروز نیست', 422, 'VALIDATION_ERROR');
        }

        $clCheck = $db->prepare(
            'SELECT 1 FROM daily_session_classrooms
              WHERE daily_session_id = :dsid AND classroom_id = :classroom_id AND removed_at IS NULL
              LIMIT 1'
        );
        $clCheck->execute(['dsid' => $dailySessionId, 'classroom_id' => $classroomId]);
        if ($clCheck->fetchColumn() === false) {
            throw new ApiException('این کلاس در لیست فعال جلسه امروز نیست', 422, 'VALIDATION_ERROR');
        }

        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();

        try {
            $ins = $db->prepare(
                "INSERT INTO remedial_referrals
                    (daily_session_id, student_id, classroom_id, status, referred_by, referred_at, updated_at)
                 VALUES
                    (:dsid, :student_id, :classroom_id, 'referred', :referred_by, :referred_at, :updated_at)"
            );
            $ins->bindValue(':dsid', $dailySessionId, PDO::PARAM_INT);
            $ins->bindValue(':student_id', $studentId, PDO::PARAM_INT);
            $ins->bindValue(':classroom_id', $classroomId, PDO::PARAM_INT);
            $ins->bindValue(':referred_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->bindValue(':referred_at', $now);
            $ins->bindValue(':updated_at', $now);
            $ins->execute();
            $referralId = (int) $db->lastInsertId();
        } catch (\PDOException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)
                && str_contains($e->getMessage(), 'uq_active_referral')) {
                throw new ApiException('برای این دانش‌آموز در این کلاس قبلاً ارجاع فعال ثبت شده است', 409, 'CONFLICT');
            }
            throw $e;
        }

        return $this->findDetailedById($db, $referralId);
    }

    /**
     * Cancel a referral (internal manager / admin). Allowed ONLY from 'referred' status.
     *
     * @return array<string, mixed>
     */
    public function cancel(int $referralId, object $actor): array
    {
        $db = Database::getConnection();
        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT id, status FROM remedial_referrals WHERE id = :id LIMIT 1 FOR UPDATE'
            );
            $stmt->execute(['id' => $referralId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
            }
            if ($row['status'] !== 'referred') {
                throw new ApiException('فقط ارجاع‌های در انتظار (referred) قابل لغو هستند', 409, 'INVALID_STATE');
            }

            $upd = $db->prepare(
                "UPDATE remedial_referrals
                    SET status = 'cancelled',
                        cancelled_by = :cancelled_by,
                        cancelled_at = :cancelled_at,
                        updated_at = :updated_at
                  WHERE id = :id"
            );
            $upd->bindValue(':cancelled_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $upd->bindValue(':cancelled_at', $now);
            $upd->bindValue(':updated_at', $now);
            $upd->bindValue(':id', $referralId, PDO::PARAM_INT);
            $upd->execute();

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->findDetailedById($db, $referralId);
    }

    /**
     * List referrals for today's daily session strictly scoped to the teacher's own classrooms.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listForTeacher(object $user, array $query = []): array
    {
        $db = Database::getConnection();
        $today = IranDay::today();
        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';

        $instructorId = null;
        if ($isAdmin) {
            if (!empty($query['instructor_id']) && is_numeric($query['instructor_id'])) {
                $instructorId = (int) $query['instructor_id'];
            }
        } else {
            $instructorId = $this->resolveTeacherInstructorId($user);
        }

        $dsStmt = $db->prepare(
            'SELECT id, session_date, status FROM daily_sessions WHERE session_date = :today LIMIT 1'
        );
        $dsStmt->execute(['today' => $today]);
        $dailySession = $dsStmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($dailySession)) {
            return [
                'daily_session' => null,
                'referrals'     => [],
            ];
        }

        $sql = 'SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                       r.referred_by, r.referred_at, r.tutoring_session_id,
                       r.cancelled_by, r.cancelled_at, r.no_show_at, r.updated_at,
                       s.name AS student_name, s.grade AS student_grade, s.field AS student_field,
                       c.name AS classroom_name, c.instructor_id,
                       ts.entered_at, ts.ended_at, ts.needs_review
                  FROM remedial_referrals r
                  INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  LEFT JOIN students s ON s.id = r.student_id
                  LEFT JOIN tutoring_sessions ts ON ts.id = r.tutoring_session_id
                 WHERE r.daily_session_id = :dsid';
        $params = ['dsid' => (int) $dailySession['id']];

        if ($instructorId !== null) {
            $sql .= ' AND c.instructor_id = :instructor_id';
            $params['instructor_id'] = $instructorId;
        }

        $sql .= ' ORDER BY FIELD(r.status, \'in_progress\', \'referred\', \'completed\', \'no_show\', \'cancelled\'), r.referred_at ASC, r.id ASC';

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = $this->shapeReferral($row);
        }

        return [
            'daily_session' => [
                'id'           => (int) $dailySession['id'],
                'session_date' => (string) $dailySession['session_date'],
                'status'       => (string) $dailySession['status'],
            ],
            'referrals' => $items,
        ];
    }

    /**
     * Start a remedial referral (teacher / admin) inside a transaction:
     * - Referral must be 'referred' and belong to one of this teacher's classrooms (403 otherwise).
     * - Enforces "at most one instructor at a time": 409 if student has an open tutoring_session
     *   in a classroom belonging to a DIFFERENT instructor; ALLOWED if same instructor's other classroom.
     * - Creates tutoring_sessions row and sets referral status = 'in_progress'.
     *
     * @return array<string, mixed>
     */
    public function start(int $referralId, object $user): array
    {
        $db = Database::getConnection();
        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';
        $teacherInstructorId = $isAdmin ? null : $this->resolveTeacherInstructorId($user);
        $actorUserId = (int) ($user->sub ?? $user->id ?? 0);
        $now = IranDay::nowUtc();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                        ds.session_date, ds.status AS daily_session_status,
                        c.instructor_id AS classroom_instructor_id
                   FROM remedial_referrals r
                   INNER JOIN daily_sessions ds ON ds.id = r.daily_session_id
                   INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  WHERE r.id = :id
                  LIMIT 1
                  FOR UPDATE'
            );
            $stmt->execute(['id' => $referralId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
            }

            $classroomInstructorId = (int) $row['classroom_instructor_id'];
            if (!$isAdmin && $classroomInstructorId !== $teacherInstructorId) {
                throw new ApiException('شما مجاز به شروع ارجاع کلاس مدرس دیگری نیستید', 403, 'FORBIDDEN');
            }

            if ($row['daily_session_status'] !== 'open') {
                throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
            }

            if ($row['status'] !== 'referred') {
                throw new ApiException('این ارجاع در وضعیت قابل شروع (referred) نیست', 409, 'INVALID_STATE');
            }

            $studentId = (int) $row['student_id'];
            $classroomId = (int) $row['classroom_id'];
            $sessionDate = (string) $row['session_date'];

            // Enforce single-instructor-at-a-time rule (same instructor's other classrooms are allowed!)
            if (Tutoring::hasOpenSessionWithOtherInstructor($studentId, $classroomInstructorId)) {
                throw new ApiException('این دانش‌آموز هم‌اکنون در کلاس مدرس دیگری حضور دارد', 409, 'CONFLICT');
            }

            $tutoringSession = Tutoring::startSession(
                $classroomId,
                $studentId,
                $sessionDate,
                $now,
                $actorUserId,
                null
            );
            $tutoringSessionId = (int) $tutoringSession['id'];

            $upd = $db->prepare(
                "UPDATE remedial_referrals
                    SET status = 'in_progress',
                        tutoring_session_id = :tutoring_session_id,
                        updated_at = :updated_at
                  WHERE id = :id"
            );
            $upd->execute([
                'tutoring_session_id' => $tutoringSessionId,
                'updated_at'          => $now,
                'id'                  => $referralId,
            ]);

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->findDetailedById($db, $referralId);
    }

    /**
     * End an in-progress remedial referral (teacher / admin):
     * - Sets tutoring_sessions.ended_at = now
     * - Sets remedial_referrals.status = 'completed', updated_at = now
     *
     * @return array<string, mixed>
     */
    public function end(int $referralId, object $user): array
    {
        $db = Database::getConnection();
        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';
        $teacherInstructorId = $isAdmin ? null : $this->resolveTeacherInstructorId($user);
        $now = IranDay::nowUtc();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT r.id, r.status, r.tutoring_session_id,
                        c.instructor_id AS classroom_instructor_id
                   FROM remedial_referrals r
                   INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  WHERE r.id = :id
                  LIMIT 1
                  FOR UPDATE'
            );
            $stmt->execute(['id' => $referralId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
            }

            if (!$isAdmin && (int) $row['classroom_instructor_id'] !== $teacherInstructorId) {
                throw new ApiException('شما مجاز به پایان دادن ارجاع کلاس مدرس دیگری نیستید', 403, 'FORBIDDEN');
            }

            if ($row['status'] !== 'in_progress') {
                throw new ApiException('این ارجاع در حال اجرا (in_progress) نیست', 409, 'INVALID_STATE');
            }

            if ($row['tutoring_session_id'] !== null) {
                $endSess = $db->prepare(
                    'UPDATE tutoring_sessions
                        SET ended_at = :ended_at, updated_at = :updated_at
                      WHERE id = :id AND ended_at IS NULL'
                );
                $endSess->execute([
                    'ended_at'   => $now,
                    'updated_at' => $now,
                    'id'         => (int) $row['tutoring_session_id'],
                ]);
            }

            $upd = $db->prepare(
                "UPDATE remedial_referrals
                    SET status = 'completed', updated_at = :updated_at
                  WHERE id = :id"
            );
            $upd->execute([
                'updated_at' => $now,
                'id'         => $referralId,
            ]);

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->findDetailedById($db, $referralId);
    }

    private function resolveTeacherInstructorId(object $user): int
    {
        $claim = $user->instructor_id ?? null;
        if ($claim !== null && (int) $claim > 0) {
            return (int) $claim;
        }

        $userId = (int) ($user->sub ?? $user->id ?? 0);
        if ($userId > 0) {
            $record = User::findById($userId);
            if ($record !== null && ($record['role'] ?? '') === 'teacher' && (int) ($record['linked_id'] ?? 0) > 0) {
                return (int) $record['linked_id'];
            }
        }

        throw new ApiException('حساب مدرس به هیچ استادی متصل نیست', 403, 'FORBIDDEN');
    }

    /**
     * @return array<string, mixed>
     */
    private function findDetailedById(PDO $db, int $referralId): array
    {
        $stmt = $db->prepare(
            'SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                    r.referred_by, r.referred_at, r.tutoring_session_id,
                    r.cancelled_by, r.cancelled_at, r.no_show_at, r.updated_at,
                    s.name AS student_name, s.grade AS student_grade, s.field AS student_field,
                    c.name AS classroom_name, c.instructor_id,
                    ts.entered_at, ts.ended_at, ts.needs_review
               FROM remedial_referrals r
               LEFT JOIN students s ON s.id = r.student_id
               LEFT JOIN tutoring_classrooms c ON c.id = r.classroom_id
               LEFT JOIN tutoring_sessions ts ON ts.id = r.tutoring_session_id
              WHERE r.id = :id
              LIMIT 1'
        );
        $stmt->execute(['id' => $referralId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
        }

        return $this->shapeReferral($row);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function shapeReferral(array $r): array
    {
        return [
            'id'                  => (int) $r['id'],
            'daily_session_id'    => (int) $r['daily_session_id'],
            'student_id'          => (int) $r['student_id'],
            'student_name'        => $r['student_name'] ?? null,
            'student_grade'       => isset($r['student_grade']) && $r['student_grade'] !== null ? (int) $r['student_grade'] : null,
            'student_field'       => $r['student_field'] ?? null,
            'classroom_id'        => (int) $r['classroom_id'],
            'classroom_name'      => $r['classroom_name'] ?? null,
            'instructor_id'       => isset($r['instructor_id']) && $r['instructor_id'] !== null ? (int) $r['instructor_id'] : null,
            'status'              => (string) $r['status'],
            'referred_by'         => $r['referred_by'] !== null ? (int) $r['referred_by'] : null,
            'referred_at'         => $r['referred_at'],
            'tutoring_session_id' => $r['tutoring_session_id'] !== null ? (int) $r['tutoring_session_id'] : null,
            'entered_at'          => $r['entered_at'] ?? null,
            'ended_at'            => $r['ended_at'] ?? null,
            'needs_review'        => isset($r['needs_review']) && $r['needs_review'] !== null ? (bool) $r['needs_review'] : false,
            'cancelled_by'        => $r['cancelled_by'] !== null ? (int) $r['cancelled_by'] : null,
            'cancelled_at'        => $r['cancelled_at'],
            'no_show_at'          => $r['no_show_at'],
            'updated_at'          => $r['updated_at'],
        ];
    }
}
