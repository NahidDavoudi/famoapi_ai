<?php

namespace App\Modules\Tutoring;

use App\Core\ApiException;
use App\Modules\Auth\User;
use App\Modules\Bot\IranDay;
use App\Modules\Exams\StandardLessonCatalog;
use DateTimeImmutable;
use DateTimeZone;

class TutoringService
{
    public const STATUSES = ['absent', 'ready', 'break'];

    /**
     * @param array<string, mixed> $params
     * @return array{classroom: array<string, mixed>, status: ?array<string, mixed>, open_session: ?array<string, mixed>}
     */
    public function me(object $user, array $params = []): array
    {
        $classroom = $this->resolveClassroom($user, $params);
        $instructorId = (int) ($classroom['instructor_id'] ?? $this->resolveInstructorId($user, $params));

        $status = Tutoring::currentStatus($instructorId, IranDay::today());
        unset($classroom['instructor_id']);

        return [
            'classroom'    => $classroom,
            'status'       => $status === null ? null : [
                'status'      => $status['status'],
                'started_at'  => $status['started_at'],
                'status_date' => $status['status_date'],
            ],
            'open_session' => Tutoring::openSession($instructorId),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function setStatus(object $user, mixed $status, array $data = []): array
    {
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            throw new ApiException('وضعیت نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        return Tutoring::setStatus($this->resolveInstructorId($user, $data), $status, IranDay::today());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function students(object $user, ?string $query): array
    {
        $trimmed = trim((string) $query);
        if (strtolower((string) ($user->role ?? '')) === 'teacher') {
            return Tutoring::searchStudents($trimmed, IranDay::today());
        }

        return Tutoring::searchStudents($trimmed);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{session: array<string, mixed>, created: bool}
     */
    public function startSession(object $user, array $data): array
    {
        $classroom = $this->resolveClassroom($user, $data);

        $studentId = (int) ($data['student_id'] ?? 0);
        if ($studentId <= 0) {
            throw new ApiException('شناسه دانش‌آموز الزامی است', 422, 'VALIDATION_ERROR');
        }

        $clientUuid = $data['client_uuid'] ?? null;
        if ($clientUuid !== null && (!is_string($clientUuid) || $clientUuid === '')) {
            throw new ApiException('شناسه یکتا نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        if ($clientUuid !== null) {
            $existing = Tutoring::findSessionByClientUuid($clientUuid);
            if ($existing !== null) {
                return ['session' => $existing, 'created' => false];
            }
        }

        if (!Tutoring::isActiveStudent($studentId)) {
            throw new ApiException('دانش‌آموز فعال یافت نشد', 422, 'VALIDATION_ERROR');
        }

        $today = IranDay::today();
        $instructorId = (int) ($classroom['instructor_id'] ?? $this->resolveInstructorId($user, $data));
        if (strtolower((string) ($user->role ?? '')) === 'teacher') {
            if (!$this->isStudentAllowedForTeacher($instructorId, $studentId, $today)) {
                throw new ApiException('این دانش‌آموز در لیست مجاز امروز نیست', 403, 'FORBIDDEN');
            }
        }

        if (Tutoring::hasOpenSessionWithOtherInstructor($studentId, $instructorId)) {
            throw new ApiException('این دانش‌آموز هم‌اکنون در کلاس مدرس دیگری جلسه باز دارد', 409, 'CONFLICT');
        }

        $enteredAt = $this->normalizeTime($data['entered_at'] ?? $data['started_at'] ?? null) ?? IranDay::nowUtc();

        $session = Tutoring::startSession(
            $classroom['id'],
            $studentId,
            $today,
            $enteredAt,
            (int) ($user->sub ?? 0),
            $clientUuid
        );

        return ['session' => $session, 'created' => true];
    }

    /**
     * Determines whether the student is in this teacher's allowed list for the given day.
     * Currently checks today's active present daily_attendance; isolated here so it can
     * later be replaced by a referral/assignment table without changing callers.
     */
    private function isStudentAllowedForTeacher(int $instructorId, int $studentId, string $date): bool
    {
        return Tutoring::isStudentPresentOnDate($studentId, $date);
    }

    /**
     * @return array<string, mixed>
     */
    public function endSession(object $user, int $sessionId, mixed $endedAt): array
    {
        $isAdmin = ($user->role ?? '') === 'admin';
        $instructorId = $isAdmin ? null : $this->resolveInstructorId($user);
        $value = $this->normalizeTime($endedAt) ?? IranDay::nowUtc();

        return Tutoring::endSession($instructorId, $sessionId, $value);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function board(?string $since): array
    {
        $normalized = null;
        if ($since !== null && trim($since) !== '') {
            $normalized = $this->normalizeTime($since);
        }

        return Tutoring::board($normalized);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listClassrooms(): array
    {
        return Tutoring::listClassrooms();
    }

    /**
     * @return array<int, string>
     */
    public function listStandardLessons(): array
    {
        return (new StandardLessonCatalog())->allStandardLessons();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createClassroom(array $data, ?object $actor = null): array
    {
        $name = trim((string) ($data['name'] ?? $data['class_name'] ?? $data['classroom_name'] ?? $data['teacher_name'] ?? ''));
        if ($name === '') {
            throw new ApiException('نام کلاس الزامی است', 422, 'VALIDATION_ERROR');
        }

        return Tutoring::createClassroom($data, $this->enrichActor($actor));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateClassroom(int $classroomId, array $data, ?object $actor = null): array
    {
        return Tutoring::updateClassroom($classroomId, $data, $this->enrichActor($actor));
    }

    public function deleteClassroom(int $classroomId, ?object $actor = null): void
    {
        Tutoring::deleteClassroom($classroomId, $this->enrichActor($actor));
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listClassroomAuditLogs(array $filters = []): array
    {
        return Tutoring::listClassroomAuditLogs($filters);
    }

    private function enrichActor(?object $user): ?object
    {
        if ($user === null) {
            return null;
        }

        $userId = (int) ($user->sub ?? $user->id ?? 0);
        $role = (string) ($user->role ?? '');
        $instructorId = (int) ($user->instructor_id ?? 0);

        if ($instructorId <= 0 && $userId > 0 && in_array($role, ['teacher', 'admin'], true)) {
            $record = User::findById($userId);
            if ($record !== null && (int) ($record['linked_id'] ?? 0) > 0 && ($record['role'] ?? '') === 'teacher') {
                $instructorId = (int) $record['linked_id'];
            }
        }

        return (object) [
            'sub'           => $userId > 0 ? $userId : null,
            'id'            => $userId > 0 ? $userId : null,
            'role'          => $role !== '' ? $role : null,
            'instructor_id' => $instructorId > 0 ? $instructorId : null,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function resolveClassroom(object $user, array $data = []): array
    {
        $isAdmin = ($user->role ?? '') === 'admin';

        if ($isAdmin) {
            if (!empty($data['classroom_id']) && (int) $data['classroom_id'] > 0) {
                $classroom = Tutoring::classroomById((int) $data['classroom_id']);
                if ($classroom === null) {
                    throw new ApiException('کلاس درس یافت نشد', 404, 'NOT_FOUND');
                }
                return $classroom;
            }

            if (!empty($data['instructor_id']) && (int) $data['instructor_id'] > 0) {
                $classroom = Tutoring::classroomForInstructor((int) $data['instructor_id']);
                if ($classroom === null) {
                    throw new ApiException('کلاس درس یافت نشد', 404, 'NOT_FOUND');
                }
                return $classroom;
            }

            $claim = $user->instructor_id ?? null;
            if ($claim !== null && (int) $claim > 0) {
                $classroom = Tutoring::classroomForInstructor((int) $claim);
                if ($classroom !== null) {
                    return $classroom;
                }
            }

            $classroom = Tutoring::firstActiveClassroom();
            if ($classroom !== null) {
                return $classroom;
            }

            throw new ApiException('کلاس درس یافت نشد', 404, 'NOT_FOUND');
        }

        $instructorId = $this->resolveInstructorId($user, $data);

        if (!empty($data['classroom_id']) && (int) $data['classroom_id'] > 0) {
            $requested = Tutoring::classroomById((int) $data['classroom_id']);
            if ($requested === null || !$requested['is_active']) {
                throw new ApiException('کلاس درس یافت نشد', 404, 'NOT_FOUND');
            }
            if ((int) $requested['instructor_id'] !== $instructorId) {
                throw new ApiException('دسترسی به کلاس مدرس دیگر مجاز نیست', 403, 'FORBIDDEN');
            }
            return $requested;
        }

        $classroom = Tutoring::classroomForInstructor($instructorId);
        if ($classroom === null) {
            throw new ApiException('کلاس درس یافت نشد', 404, 'NOT_FOUND');
        }

        return $classroom;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function resolveInstructorId(object $user, array $data = []): int
    {
        $isAdmin = ($user->role ?? '') === 'admin';

        if ($isAdmin) {
            if (!empty($data['instructor_id']) && (int) $data['instructor_id'] > 0) {
                return (int) $data['instructor_id'];
            }
            if (!empty($data['classroom_id']) && (int) $data['classroom_id'] > 0) {
                $classroom = Tutoring::classroomById((int) $data['classroom_id']);
                if ($classroom !== null && (int) $classroom['instructor_id'] > 0) {
                    return (int) $classroom['instructor_id'];
                }
            }
        }

        $claim = $user->instructor_id ?? null;
        if ($claim !== null && (int) $claim > 0) {
            return (int) $claim;
        }

        $userId = (int) ($user->sub ?? 0);
        $record = $userId > 0 ? User::findById($userId) : null;
        if ($record !== null && ($record['role'] ?? null) === 'teacher' && (int) ($record['linked_id'] ?? 0) > 0) {
            return (int) $record['linked_id'];
        }

        if ($isAdmin) {
            $classroom = Tutoring::firstActiveClassroom();
            if ($classroom !== null && (int) $classroom['instructor_id'] > 0) {
                return (int) $classroom['instructor_id'];
            }
            throw new ApiException('کلاس درس یافت نشد', 404, 'NOT_FOUND');
        }

        throw new ApiException('دسترسی غیرمجاز', 403, 'FORBIDDEN');
    }

    private function normalizeTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            throw new ApiException('مقدار زمان نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        try {
            $moment = new DateTimeImmutable($value);
        } catch (\Exception $e) {
            throw new ApiException('مقدار زمان نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
