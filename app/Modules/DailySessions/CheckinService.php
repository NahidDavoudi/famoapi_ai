<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\ActivityLogs\ActivityLog;
use App\Modules\Auth\User;
use App\Modules\Bot\IranDay;
use PDO;

class CheckinService
{
    public const QR_PERIOD_SECONDS = 30;

    /**
     * Generate a stateless rotating HMAC-SHA256 QR token for teacher check-in.
     * Formula: HMAC-SHA256(key, daily_session_id . '|' . floor(time() / 30))
     *
     * @return array<string, mixed>
     */
    public function generateQr(int $dailySessionId, ?int $nowUnix = null): array
    {
        $db = Database::getConnection();
        $session = $this->findSessionOrFail($db, $dailySessionId);
        if ($session['status'] !== 'open') {
            throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
        }

        $now = $nowUnix ?? time();
        $bucket = intdiv($now, self::QR_PERIOD_SECONDS);
        $token = $this->computeToken($dailySessionId, $bucket);
        $expiresIn = self::QR_PERIOD_SECONDS - ($now % self::QR_PERIOD_SECONDS);

        return [
            'daily_session_id' => $dailySessionId,
            'session_date'     => (string) $session['session_date'],
            'token'            => $token,
            'issued_at'        => gmdate('Y-m-d H:i:s', $now),
            'expires_in'       => $expiresIn,
            'period_seconds'   => self::QR_PERIOD_SECONDS,
        ];
    }

    /**
     * Teacher scans QR token and checks into the open daily session.
     * Accepts current and previous 30-second bucket using constant-time hash_equals.
     *
     * @param array<string, mixed> $data
     * @return array{checkin: array<string, mixed>, created: bool}
     */
    public function checkinWithQr(object $user, array $data, ?int $nowUnix = null): array
    {
        $dailySessionId = (int) ($data['daily_session_id'] ?? 0);
        $token = isset($data['token']) && is_string($data['token'])
            ? trim($data['token'])
            : (isset($data['qr_token']) && is_string($data['qr_token']) ? trim($data['qr_token']) : '');

        if ($dailySessionId <= 0 || $token === '') {
            throw new ApiException('شناسه جلسه روزانه و توکن QR الزامی است', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $session = $this->findSessionOrFail($db, $dailySessionId);
        if ($session['status'] !== 'open') {
            throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
        }

        $now = $nowUnix ?? time();
        if (!$this->verifyToken($dailySessionId, $token, $now)) {
            throw new ApiException('کد QR نامعتبر یا منقضی شده است', 422, 'INVALID_QR_TOKEN');
        }

        $instructorId = $this->resolveTeacherInstructorId($user, $data);
        $actorUserId = (int) ($user->sub ?? $user->id ?? 0);
        $checkedInAt = IranDay::nowUtc();

        $existing = $this->findBySessionAndInstructor($db, $dailySessionId, $instructorId);
        if ($existing !== null) {
            return ['checkin' => $this->shapeCheckin($existing), 'created' => false];
        }

        try {
            $ins = $db->prepare(
                "INSERT INTO teacher_checkins
                    (daily_session_id, instructor_id, checked_in_at, method, recorded_by, reason)
                 VALUES
                    (:dsid, :instructor_id, :checked_in_at, 'qr', :recorded_by, NULL)"
            );
            $ins->bindValue(':dsid', $dailySessionId, PDO::PARAM_INT);
            $ins->bindValue(':instructor_id', $instructorId, PDO::PARAM_INT);
            $ins->bindValue(':checked_in_at', $checkedInAt);
            $ins->bindValue(':recorded_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->execute();
            $checkinId = (int) $db->lastInsertId();
        } catch (\PDOException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                $race = $this->findBySessionAndInstructor($db, $dailySessionId, $instructorId);
                if ($race !== null) {
                    return ['checkin' => $this->shapeCheckin($race), 'created' => false];
                }
            }
            throw $e;
        }

        return [
            'checkin' => $this->findDetailedById($db, $checkinId),
            'created' => true,
        ];
    }

    /**
     * Manual teacher check-in by internal manager or admin.
     * Records real actor users.id in recorded_by, optional reason, and writes an ActivityLog entry.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function manualCheckin(int $dailySessionId, array $data, object $actor, ?string $ipAddress = null): array
    {
        $instructorId = (int) ($data['instructor_id'] ?? 0);
        if ($instructorId <= 0) {
            throw new ApiException('شناسه مدرس الزامی است', 422, 'VALIDATION_ERROR');
        }

        $reason = null;
        if (array_key_exists('reason', $data) && $data['reason'] !== null) {
            if (!is_string($data['reason'])) {
                throw new ApiException('دلیل ثبت دستی نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $trimmedReason = trim($data['reason']);
            if (mb_strlen($trimmedReason) > 500) {
                throw new ApiException('دلیل ثبت دستی نباید بیش از ۵۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
            $reason = $trimmedReason !== '' ? $trimmedReason : null;
        }

        $db = Database::getConnection();
        $session = $this->findSessionOrFail($db, $dailySessionId);
        if ($session['status'] !== 'open') {
            throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
        }

        $instStmt = $db->prepare('SELECT id, name FROM instructors WHERE id = :id LIMIT 1');
        $instStmt->execute(['id' => $instructorId]);
        $instructor = $instStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($instructor)) {
            throw new ApiException('مدرس یافت نشد', 404, 'NOT_FOUND');
        }

        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $actorRole = strtolower((string) ($actor->role ?? 'internal_manager'));
        $checkedInAt = IranDay::nowUtc();

        try {
            $ins = $db->prepare(
                "INSERT INTO teacher_checkins
                    (daily_session_id, instructor_id, checked_in_at, method, recorded_by, reason)
                 VALUES
                    (:dsid, :instructor_id, :checked_in_at, 'manual', :recorded_by, :reason)"
            );
            $ins->bindValue(':dsid', $dailySessionId, PDO::PARAM_INT);
            $ins->bindValue(':instructor_id', $instructorId, PDO::PARAM_INT);
            $ins->bindValue(':checked_in_at', $checkedInAt);
            $ins->bindValue(':recorded_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->bindValue(':reason', $reason, $reason === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->execute();
            $checkinId = (int) $db->lastInsertId();
        } catch (\PDOException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                throw new ApiException('ورود این مدرس در این جلسه قبلاً ثبت شده است', 409, 'CONFLICT');
            }
            throw $e;
        }

        // Dedicated ActivityLog entry for admin auditability of manual check-ins
        try {
            ActivityLog::record([
                'actor_user_id' => $actorUserId,
                'actor_role'    => $actorRole,
                'module'        => 'teacher_checkins',
                'action'        => 'manual_checkin',
                'target_type'   => 'teacher_checkin',
                'target_id'     => (string) $checkinId,
                'summary'       => sprintf(
                    'ثبت دستی ورود مدرس «%s» در جلسه روزانه #%d%s',
                    (string) $instructor['name'],
                    $dailySessionId,
                    $reason !== null ? " ({$reason})" : ''
                ),
                'http_method'   => 'POST',
                'endpoint'      => "/api/v1/daily-sessions/{$dailySessionId}/checkins/manual",
                'status_code'   => 201,
                'ip_address'    => $ipAddress,
                'details'       => [
                    'checkin_id'       => $checkinId,
                    'daily_session_id' => $dailySessionId,
                    'session_date'     => $session['session_date'],
                    'instructor_id'    => $instructorId,
                    'instructor_name'  => $instructor['name'],
                    'method'           => 'manual',
                    'reason'           => $reason,
                ],
            ]);
        } catch (\Throwable) {
            // Never fail check-in if activity logging encounters an unexpected issue
        }

        return $this->findDetailedById($db, $checkinId);
    }

    /**
     * Admin query for teacher check-ins with filters: method (qr|manual), date_from, date_to, instructor_id, daily_session_id.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(array $filters = []): array
    {
        $db = Database::getConnection();
        $where = [];
        $params = [];

        if (!empty($filters['method']) && is_string($filters['method'])) {
            $method = strtolower(trim($filters['method']));
            if (!in_array($method, ['qr', 'manual'], true)) {
                throw new ApiException('مقدار method باید qr یا manual باشد', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'tc.method = :method';
            $params['method'] = $method;
        }

        if (!empty($filters['date_from']) && is_string($filters['date_from'])) {
            $df = trim($filters['date_from']);
            if (!IranDay::isValidDate($df)) {
                throw new ApiException('فرمت date_from نامعتبر است (YYYY-MM-DD)', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'ds.session_date >= :date_from';
            $params['date_from'] = $df;
        }

        if (!empty($filters['date_to']) && is_string($filters['date_to'])) {
            $dt = trim($filters['date_to']);
            if (!IranDay::isValidDate($dt)) {
                throw new ApiException('فرمت date_to نامعتبر است (YYYY-MM-DD)', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'ds.session_date <= :date_to';
            $params['date_to'] = $dt;
        }

        if (!empty($filters['instructor_id']) && is_numeric($filters['instructor_id'])) {
            $where[] = 'tc.instructor_id = :instructor_id';
            $params['instructor_id'] = (int) $filters['instructor_id'];
        }

        if (!empty($filters['daily_session_id']) && is_numeric($filters['daily_session_id'])) {
            $where[] = 'tc.daily_session_id = :daily_session_id';
            $params['daily_session_id'] = (int) $filters['daily_session_id'];
        }

        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';

        $sql = "SELECT tc.id, tc.daily_session_id, ds.session_date, tc.instructor_id,
                       COALESCE(i.name, '') AS instructor_name,
                       tc.checked_in_at, tc.method, tc.recorded_by, tc.reason,
                       u.full_name AS recorded_by_name, u.role AS recorded_by_role
                  FROM teacher_checkins tc
                  INNER JOIN daily_sessions ds ON ds.id = tc.daily_session_id
                  LEFT JOIN instructors i ON i.id = tc.instructor_id
                  LEFT JOIN users u ON u.id = tc.recorded_by
                  {$whereSql}
                 ORDER BY ds.session_date DESC, tc.checked_in_at DESC, tc.id DESC";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = $this->shapeCheckin($row);
        }

        return $items;
    }

    public function computeToken(int $dailySessionId, int $bucket): string
    {
        return hash_hmac('sha256', $dailySessionId . '|' . $bucket, $this->hmacKey());
    }

    public function verifyToken(int $dailySessionId, string $token, ?int $nowUnix = null): bool
    {
        $now = $nowUnix ?? time();
        $currentBucket = intdiv($now, self::QR_PERIOD_SECONDS);
        $previousBucket = $currentBucket - 1;

        $expectedCurrent = $this->computeToken($dailySessionId, $currentBucket);
        $expectedPrevious = $this->computeToken($dailySessionId, $previousBucket);

        return hash_equals($expectedCurrent, $token) || hash_equals($expectedPrevious, $token);
    }

    private function hmacKey(): string
    {
        $secret = $_ENV['CHECKIN_QR_SECRET']
            ?? $_SERVER['CHECKIN_QR_SECRET']
            ?? getenv('CHECKIN_QR_SECRET')
            ?: ($_ENV['JWT_SECRET'] ?? $_SERVER['JWT_SECRET'] ?? getenv('JWT_SECRET') ?: '');

        if (!is_string($secret) || trim($secret) === '') {
            throw new \RuntimeException('CHECKIN_QR_SECRET / JWT_SECRET is not configured', 500);
        }

        return hash('sha256', 'famo_teacher_checkin_qr|' . trim($secret), true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolveTeacherInstructorId(object $user, array $data): int
    {
        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';
        if ($isAdmin && !empty($data['instructor_id']) && is_numeric($data['instructor_id'])) {
            return (int) $data['instructor_id'];
        }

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
    private function findSessionOrFail(PDO $db, int $id): array
    {
        $stmt = $db->prepare('SELECT id, session_date, status FROM daily_sessions WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('جلسه روزانه یافت نشد', 404, 'NOT_FOUND');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findBySessionAndInstructor(PDO $db, int $dailySessionId, int $instructorId): ?array
    {
        $stmt = $db->prepare(
            'SELECT tc.id, tc.daily_session_id, ds.session_date, tc.instructor_id,
                    COALESCE(i.name, \'\') AS instructor_name,
                    tc.checked_in_at, tc.method, tc.recorded_by, tc.reason,
                    u.full_name AS recorded_by_name, u.role AS recorded_by_role
               FROM teacher_checkins tc
               INNER JOIN daily_sessions ds ON ds.id = tc.daily_session_id
               LEFT JOIN instructors i ON i.id = tc.instructor_id
               LEFT JOIN users u ON u.id = tc.recorded_by
              WHERE tc.daily_session_id = :dsid AND tc.instructor_id = :instructor_id
              LIMIT 1'
        );
        $stmt->execute(['dsid' => $dailySessionId, 'instructor_id' => $instructorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function findDetailedById(PDO $db, int $id): array
    {
        $stmt = $db->prepare(
            'SELECT tc.id, tc.daily_session_id, ds.session_date, tc.instructor_id,
                    COALESCE(i.name, \'\') AS instructor_name,
                    tc.checked_in_at, tc.method, tc.recorded_by, tc.reason,
                    u.full_name AS recorded_by_name, u.role AS recorded_by_role
               FROM teacher_checkins tc
               INNER JOIN daily_sessions ds ON ds.id = tc.daily_session_id
               LEFT JOIN instructors i ON i.id = tc.instructor_id
               LEFT JOIN users u ON u.id = tc.recorded_by
              WHERE tc.id = :id
              LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('رکورد ورود مدرس یافت نشد', 404, 'NOT_FOUND');
        }

        return $this->shapeCheckin($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shapeCheckin(array $row): array
    {
        return [
            'id'               => (int) $row['id'],
            'daily_session_id' => (int) $row['daily_session_id'],
            'session_date'     => $row['session_date'] ?? null,
            'instructor_id'    => (int) $row['instructor_id'],
            'instructor_name'  => (string) ($row['instructor_name'] ?? ''),
            'checked_in_at'    => $row['checked_in_at'],
            'method'           => (string) $row['method'],
            'recorded_by'      => $row['recorded_by'] !== null ? (int) $row['recorded_by'] : null,
            'recorded_by_name' => $row['recorded_by_name'] ?? null,
            'recorded_by_role' => $row['recorded_by_role'] ?? null,
            'reason'           => $row['reason'],
        ];
    }
}
