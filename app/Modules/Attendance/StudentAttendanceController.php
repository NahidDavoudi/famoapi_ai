<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use App\Modules\Bot\IranDay;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Student-facing read-only attendance & remedial session history.
 * GET /api/v1/student/attendance?from=YYYY-MM-DD&to=YYYY-MM-DD
 */
class StudentAttendanceController
{
    private ?PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db;
    }

    private function db(): PDO
    {
        if ($this->db === null) {
            $this->db = Database::getConnection();
        }
        return $this->db;
    }

    public function list(Request $request, Response $response): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }

            $q = $request->getQueryParams();
            $from = isset($q['from']) && is_string($q['from']) && IranDay::isValidDate(trim($q['from']))
                ? trim($q['from'])
                : null;
            $to = isset($q['to']) && is_string($q['to']) && IranDay::isValidDate(trim($q['to']))
                ? trim($q['to'])
                : null;

            $where = ['student_id = :student_id', 'removed_at IS NULL'];
            $params = [':student_id' => $studentId];
            if ($from !== null) {
                $where[] = 'attendance_date >= :from_date';
                $params[':from_date'] = $from;
            }
            if ($to !== null) {
                $where[] = 'attendance_date <= :to_date';
                $params[':to_date'] = $to;
            }

            $sql = 'SELECT id, attendance_date, status, arrived_at, exam_started_at, exam_ended_at, departed_at
                    FROM daily_attendance
                    WHERE ' . implode(' AND ', $where) . '
                    ORDER BY attendance_date DESC, id DESC
                    LIMIT 180';

            $stmt = $this->db()->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $present = 0;
            $absent = 0;
            $excused = 0;
            $records = [];
            foreach ($rows as $row) {
                $status = (string) $row['status'];
                if ($status === 'present') {
                    $present++;
                } elseif ($status === 'absent') {
                    $absent++;
                } elseif ($status === 'excused') {
                    $excused++;
                }
                $records[] = [
                    'id'              => (int) $row['id'],
                    'attendance_date' => (string) $row['attendance_date'],
                    'status'          => $status,
                    'arrived_at'      => $row['arrived_at'] ?? null,
                    'exam_started_at' => $row['exam_started_at'] ?? null,
                    'exam_ended_at'   => $row['exam_ended_at'] ?? null,
                    'departed_at'     => $row['departed_at'] ?? null,
                ];
            }

            // Remedial / tutoring sessions history (non-sensitive fields only).
            $sessWhere = ['ts.student_id = :student_id'];
            $sessParams = [':student_id' => $studentId];
            if ($from !== null) {
                $sessWhere[] = 'ts.session_date >= :from_date';
                $sessParams[':from_date'] = $from;
            }
            if ($to !== null) {
                $sessWhere[] = 'ts.session_date <= :to_date';
                $sessParams[':to_date'] = $to;
            }

            $sessSql = 'SELECT ts.id, ts.session_date, ts.entered_at, ts.ended_at,
                               tc.name AS classroom_name
                        FROM tutoring_sessions ts
                        LEFT JOIN tutoring_classrooms tc ON tc.id = ts.classroom_id
                        WHERE ' . implode(' AND ', $sessWhere) . '
                        ORDER BY ts.session_date DESC, ts.entered_at DESC
                        LIMIT 100';

            $sessStmt = $this->db()->prepare($sessSql);
            $sessStmt->execute($sessParams);
            $sessRows = $sessStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $remedialSessions = [];
            foreach ($sessRows as $s) {
                $remedialSessions[] = [
                    'id'             => (int) $s['id'],
                    'session_date'   => (string) $s['session_date'],
                    'classroom_name' => $s['classroom_name'] !== null ? (string) $s['classroom_name'] : 'کلاس رفع اشکال',
                    'entered_at'     => (string) $s['entered_at'],
                    'ended_at'       => $s['ended_at'] ?? null,
                ];
            }

            $total = count($records);
            $countable = $present + $absent;
            $rate = $countable > 0 ? round(($present / $countable) * 100, 1) : ($total > 0 ? 100.0 : 0.0);

            return ResponseHelper::json($response, [
                'summary' => [
                    'total'           => $total,
                    'present'         => $present,
                    'absent'          => $absent,
                    'excused'         => $excused,
                    'attendance_rate' => $rate,
                    'remedial_count'  => count($remedialSessions),
                ],
                'records'           => $records,
                'remedial_sessions' => $remedialSessions,
            ]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
