<?php

declare(strict_types=1);

namespace App\Modules\WeeklyPlans;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use App\Modules\Bot\IranDay;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Student-facing read-only weekly plan viewer.
 * GET /api/v1/student/weekly-plan?week_start=YYYY-MM-DD
 */
class StudentWeeklyPlanController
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

    public function show(Request $request, Response $response): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }

            $q = $request->getQueryParams();
            $requestedWeek = isset($q['week_start']) && is_string($q['week_start']) && IranDay::isValidDate(trim($q['week_start']))
                ? trim($q['week_start'])
                : null;

            // List available weeks for navigation dropdown.
            $weeksStmt = $this->db()->prepare(
                'SELECT week_date, updated_at
                 FROM weekly_plans
                 WHERE student_id = :student_id
                 ORDER BY week_date DESC
                 LIMIT 24'
            );
            $weeksStmt->execute([':student_id' => $studentId]);
            $weekRows = $weeksStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $availableWeeks = array_map(static fn (array $r): string => (string) $r['week_date'], $weekRows);

            if (empty($availableWeeks)) {
                return ResponseHelper::json($response, [
                    'plan'            => null,
                    'available_weeks' => [],
                    'events'          => [],
                ]);
            }

            $targetWeek = $requestedWeek !== null ? $requestedWeek : $availableWeeks[0];

            $planStmt = $this->db()->prepare(
                'SELECT id, student_id, week_date, weekly_notes, times_json, created_at, updated_at
                 FROM weekly_plans
                 WHERE student_id = :student_id AND week_date = :week_date
                 LIMIT 1'
            );
            $planStmt->execute([
                ':student_id' => $studentId,
                ':week_date'  => $targetWeek,
            ]);
            $plan = $planStmt->fetch(PDO::FETCH_ASSOC);

            if (!$plan) {
                return ResponseHelper::json($response, [
                    'plan'            => null,
                    'available_weeks' => $availableWeeks,
                    'events'          => [],
                ]);
            }

            $eventsStmt = $this->db()->prepare(
                'SELECT id, day_index, day_name, time_index, time_label,
                        subject_name, topic_label, topic_path_short,
                        title, notes, color, created_at, updated_at
                 FROM events
                 WHERE plan_id = :plan_id AND student_id = :student_id
                 ORDER BY day_index ASC, time_index ASC, id ASC'
            );
            $eventsStmt->execute([
                ':plan_id'    => (int) $plan['id'],
                ':student_id' => $studentId,
            ]);
            $eventRows = $eventsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $nowTs = time();
            $recentWindow = 72 * 3600; // 72 hours
            $events = [];
            foreach ($eventRows as $ev) {
                $updatedAt = (string) ($ev['updated_at'] ?? '');
                $createdAt = (string) ($ev['created_at'] ?? '');
                $updatedTs = $updatedAt !== '' ? strtotime($updatedAt) : false;
                $createdTs = $createdAt !== '' ? strtotime($createdAt) : false;
                $isUpdated = $updatedTs !== false
                    && $createdTs !== false
                    && $updatedTs > $createdTs + 60
                    && ($nowTs - $updatedTs) <= $recentWindow;

                $events[] = [
                    'id'                  => (int) $ev['id'],
                    'day_index'           => (int) $ev['day_index'],
                    'day_name'            => (string) $ev['day_name'],
                    'time_index'          => (int) $ev['time_index'],
                    'time_label'          => $ev['time_label'] !== null ? (string) $ev['time_label'] : null,
                    'subject_name'        => $ev['subject_name'] !== null ? (string) $ev['subject_name'] : null,
                    'topic_label'         => $ev['topic_label'] !== null ? (string) $ev['topic_label'] : null,
                    'topic_path_short'    => $ev['topic_path_short'] !== null ? (string) $ev['topic_path_short'] : null,
                    'title'               => $ev['title'] !== null ? (string) $ev['title'] : null,
                    'notes'               => $ev['notes'] !== null ? (string) $ev['notes'] : null,
                    'color'               => (string) ($ev['color'] ?? 'green'),
                    'updated_at'          => $updatedAt,
                    'is_recently_updated' => $isUpdated,
                ];
            }

            $times = null;
            if (!empty($plan['times_json'])) {
                $decoded = json_decode((string) $plan['times_json'], true);
                if (is_array($decoded)) {
                    $times = $decoded;
                }
            }

            return ResponseHelper::json($response, [
                'plan' => [
                    'id'           => (int) $plan['id'],
                    'week_date'    => (string) $plan['week_date'],
                    'weekly_notes' => $plan['weekly_notes'] !== null ? (string) $plan['weekly_notes'] : null,
                    'times'        => $times,
                    'updated_at'   => (string) ($plan['updated_at'] ?? ''),
                ],
                'available_weeks' => $availableWeeks,
                'events'          => $events,
            ]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
