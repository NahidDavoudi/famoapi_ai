<?php

namespace App\Modules\WeeklyPlans;

use App\Core\Database;

class WeeklyPlan
{
    private const DAY_NAMES = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];

    /** Plans belonging to a student, newest week first, with event counts. */
    public static function listByStudent(int $studentId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT p.id, p.student_id,
                    s.name AS student_name,
                    s.grade AS student_grade,
                    s.field AS student_field,
                    p.week_date, p.weekly_notes, p.times_json,
                    p.created_at, p.updated_at,
                    COUNT(e.id) AS event_count
             FROM weekly_plans p
             JOIN students s ON s.id = p.student_id
             LEFT JOIN events e ON e.plan_id = p.id
             WHERE p.student_id = :student_id
             GROUP BY p.id, p.student_id, s.name, s.grade, s.field, p.week_date, p.weekly_notes, p.times_json, p.created_at, p.updated_at
             ORDER BY p.week_date DESC, p.id DESC'
        );
        $stmt->execute(['student_id' => $studentId]);
        return $stmt->fetchAll();
    }

    /** A single plan joined with its student. */
    public static function findById(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT p.*,
                    s.name AS student_name,
                    s.grade AS student_grade,
                    s.field AS student_field,
                    s.national_id AS student_national_id
             FROM weekly_plans p
             JOIN students s ON s.id = p.student_id
             WHERE p.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** All events of a plan, with their topic chips attached. */
    public static function getEvents(int $planId): array
    {
        $db = Database::getConnection();

        $stmt = $db->prepare(
            'SELECT * FROM events WHERE plan_id = :plan_id ORDER BY day_index ASC, time_index ASC'
        );
        $stmt->execute(['plan_id' => $planId]);
        $events = $stmt->fetchAll();
        if (empty($events)) {
            return [];
        }

        $ids = array_map('intval', array_column($events, 'id'));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $topicStmt = $db->prepare(
            "SELECT * FROM event_topics WHERE event_id IN ($placeholders) ORDER BY event_id ASC, position ASC"
        );
        $topicStmt->execute($ids);

        $topicsByEvent = [];
        foreach ($topicStmt->fetchAll() as $topic) {
            $topicsByEvent[(int) $topic['event_id']][] = [
                'id'        => $topic['topic_id'],
                'label'     => $topic['topic_label'],
                'path'      => $topic['topic_path'],
                'pathShort' => $topic['topic_path_short'],
            ];
        }

        foreach ($events as &$event) {
            $event['span_days'] = max(1, (int) ($event['span_days'] ?? 1));
            $event['span_slots'] = max(1, (int) ($event['span_slots'] ?? 1));
            $event['topics'] = $topicsByEvent[(int) $event['id']] ?? [];
        }
        unset($event);

        return $events;
    }

    /** Parsed times array for a plan row. */
    public static function decodeTimes(?array $plan): array
    {
        if (!$plan || empty($plan['times_json'])) {
            return [];
        }
        $times = json_decode($plan['times_json'], true);
        return is_array($times) ? $times : [];
    }

    /**
     * Create or update a full weekly plan.
     *
     * @param array $data {
     *   plan_id?: int, student_id?: int, week_date?: string,
     *   weekly_notes?: string, times?: array, events?: array,
     *   preserve_existing_spans?: bool,
     *   expected_updated_at?: ?string,
     *   allow_upsert_by_week?: bool
     * }
     */
    public static function save(array $data): array
    {
        $db = Database::getConnection();
        $explicitPlanId = (int) ($data['plan_id'] ?? 0);
        $planId = $explicitPlanId;
        $studentId = (int) ($data['student_id'] ?? 0);
        $weekDate = trim((string) ($data['week_date'] ?? ''));
        $notes = $data['weekly_notes'] ?? null;
        $times = is_array($data['times'] ?? null) ? $data['times'] : [];
        $events = is_array($data['events'] ?? null) ? $data['events'] : [];
        $preserveExistingSpans = ($data['preserve_existing_spans'] ?? true) !== false;
        $expectedUpdatedAt = isset($data['expected_updated_at']) && is_string($data['expected_updated_at'])
            ? trim($data['expected_updated_at'])
            : '';
        $allowUpsertByWeek = ($data['allow_upsert_by_week'] ?? true) !== false;

        if ($studentId <= 0) {
            throw new \App\Core\ApiException('شناسه دانش‌آموز الزامی است', 400, 'VALIDATION_ERROR');
        }

        $db->beginTransaction();
        try {
            $wasUpdate = false;
            // When no plan id is given, look up an existing plan for the same
            // student + week_date (reuse when allowed, otherwise report 409).
            if ($planId <= 0 && $weekDate !== '') {
                $find = $db->prepare(
                    'SELECT id FROM weekly_plans WHERE student_id = :student_id AND week_date = :week_date LIMIT 1'
                );
                $find->execute(['student_id' => $studentId, 'week_date' => $weekDate]);
                $existingWeekPlanId = (int) $find->fetchColumn();
                if ($existingWeekPlanId > 0) {
                    if (!$allowUpsertByWeek) {
                        throw new \App\Core\ApiException(
                            'برای این دانش‌آموز در این تاریخ قبلاً برنامه ثبت شده است. لطفاً ابتدا آن برنامه را بارگذاری کنید یا تاریخ دیگری انتخاب کنید.',
                            409,
                            'PLAN_ALREADY_EXISTS'
                        );
                    }
                    $planId = $existingWeekPlanId;
                }
            }

            $existingSpans = ['by_id' => [], 'by_cell' => []];
            if ($planId > 0) {
                $existing = self::findById($planId);
                if (!$existing) {
                    throw new \App\Core\ApiException('برنامه یافت نشد', 404, 'NOT_FOUND');
                }
                if ($explicitPlanId > 0 && (int) $existing['student_id'] !== $studentId) {
                    throw new \App\Core\ApiException(
                        'این برنامه متعلق به دانش‌آموز دیگری است و نمی‌توان مالکیت آن را تغییر داد.',
                        409,
                        'PLAN_STUDENT_MISMATCH'
                    );
                }
                if (
                    $expectedUpdatedAt !== ''
                    && isset($existing['updated_at'])
                    && !self::timestampsMatch((string) $existing['updated_at'], $expectedUpdatedAt)
                ) {
                    throw new \App\Core\ApiException(
                        'این برنامه در جای دیگری تغییر کرده است. لطفاً دوباره بارگذاری کنید.',
                        409,
                        'CONFLICT'
                    );
                }

                $wasUpdate = true;
                $update = $db->prepare(
                    'UPDATE weekly_plans
                     SET student_id = :student_id, week_date = :week_date,
                         weekly_notes = :weekly_notes, times_json = :times_json,
                         updated_at = NOW()
                     WHERE id = :id'
                );
                $update->execute([
                    'student_id'  => $studentId,
                    'week_date'   => $weekDate !== '' ? $weekDate : ($existing['week_date'] ?? ''),
                    'weekly_notes'=> $notes,
                    'times_json'  => json_encode($times, JSON_UNESCAPED_UNICODE),
                    'id'          => $planId,
                ]);

                // Snapshot existing spans before full replace so requests that
                // omit span fields do not silently reset stored spans to 1.
                // Template apply opts out via preserve_existing_spans=false.
                if ($preserveExistingSpans) {
                    $existingSpans = self::loadExistingSpans($db, $planId);
                }
                $db->prepare('DELETE FROM events WHERE plan_id = :plan_id')->execute(['plan_id' => $planId]);
            } else {
                $insert = $db->prepare(
                    'INSERT INTO weekly_plans (student_id, week_date, weekly_notes, times_json, created_at, updated_at)
                     VALUES (:student_id, :week_date, :weekly_notes, :times_json, NOW(), NOW())'
                );
                $insert->execute([
                    'student_id'  => $studentId,
                    'week_date'   => $weekDate,
                    'weekly_notes'=> $notes,
                    'times_json'  => json_encode($times, JSON_UNESCAPED_UNICODE),
                ]);
                $planId = (int) $db->lastInsertId();
            }

            $count = self::insertEvents($db, $planId, $studentId, $events, $times, $existingSpans);

            $tsStmt = $db->prepare('SELECT updated_at FROM weekly_plans WHERE id = :id LIMIT 1');
            $tsStmt->execute(['id' => $planId]);
            $updatedAt = $tsStmt->fetchColumn();

            $db->commit();

            return [
                'plan_id'    => $planId,
                'student_id' => $studentId,
                'saved'      => $count,
                'action'     => $wasUpdate ? 'updated' : 'created',
                'message'    => $wasUpdate ? 'به‌روزرسانی شد' : 'ذخیره شد',
                'updated_at' => $updatedAt !== false && $updatedAt !== null ? (string) $updatedAt : null,
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private static function timestampsMatch(string $stored, string $expected): bool
    {
        $a = trim($stored);
        $b = trim($expected);
        if ($a === $b) {
            return true;
        }
        try {
            $utc = new \DateTimeZone('UTC');
            $da = new \DateTimeImmutable($a, $utc);
            $db = new \DateTimeImmutable($b, $utc);
            return $da->getTimestamp() === $db->getTimestamp();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function assertMaxLength(mixed $value, int $max, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = (string) $value;
        if (mb_strlen($str) > $max) {
            throw new \App\Core\ApiException("{$label} نمی‌تواند بیشتر از {$max} کاراکتر باشد", 422, 'VALIDATION_ERROR');
        }
        return $str;
    }

    /**
     * Snapshot existing event spans before a full replace so requests omitting
     * span fields preserve stored values instead of silently resetting to 1.
     *
     * @return array{by_id: array<int, array{span_days: int, span_slots: int}>, by_cell: array<string, list<array{span_days: int, span_slots: int}>>}
     */
    private static function loadExistingSpans(\PDO $db, int $planId): array
    {
        $stmt = $db->prepare(
            'SELECT id, day_index, time_index, span_days, span_slots
             FROM events
             WHERE plan_id = :plan_id
             ORDER BY id ASC'
        );
        $stmt->execute(['plan_id' => $planId]);

        $byId = [];
        $byCell = [];
        foreach ($stmt->fetchAll() as $row) {
            $spans = [
                'span_days'  => max(1, (int) ($row['span_days'] ?? 1)),
                'span_slots' => max(1, (int) ($row['span_slots'] ?? 1)),
            ];
            $byId[(int) $row['id']] = $spans;
            $cellKey = ((int) $row['day_index']) . ':' . ((int) $row['time_index']);
            $byCell[$cellKey][] = $spans;
        }

        return ['by_id' => $byId, 'by_cell' => $byCell];
    }

    /**
     * Resolve an incoming span field (snake_case preferred, camelCase accepted
     * temporarily). Returns fallback (or 1) when omitted/null; throws 422 if invalid.
     */
    private static function resolveSpanValue(
        array $event,
        string $snakeKey,
        string $camelKey,
        int $min,
        int $max,
        string $label,
        ?int $fallback
    ): int {
        if (array_key_exists($snakeKey, $event) && $event[$snakeKey] !== null) {
            $raw = $event[$snakeKey];
        } elseif (array_key_exists($camelKey, $event) && $event[$camelKey] !== null) {
            $raw = $event[$camelKey];
        } else {
            return $fallback !== null ? max($min, min($max, $fallback)) : $min;
        }

        if (!is_scalar($raw) || is_bool($raw) || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            throw new \App\Core\ApiException("{$label} باید عدد صحیح بین {$min} تا {$max} باشد", 422, 'VALIDATION_ERROR');
        }

        $value = (int) $raw;
        if ($value < $min || $value > $max) {
            throw new \App\Core\ApiException("{$label} باید عدد صحیح بین {$min} تا {$max} باشد", 422, 'VALIDATION_ERROR');
        }

        return $value;
    }

    private static function insertEvents(\PDO $db, int $planId, int $studentId, array $events, array $times, array $existingSpans = ['by_id' => [], 'by_cell' => []]): int
    {
        $insert = $db->prepare(
            'INSERT INTO events (
                plan_id, student_id,
                day_index, day_name, time_index, time_label,
                span_days, span_slots,
                topic_id, topic_path, topic_path_short, topic_label,
                subject_name, selected_grade,
                title, notes, color, created_at, updated_at
             ) VALUES (
                :plan_id, :student_id,
                :day_index, :day_name, :time_index, :time_label,
                :span_days, :span_slots,
                :topic_id, :topic_path, :topic_path_short, :topic_label,
                :subject_name, :selected_grade,
                :title, :notes, :color, NOW(), NOW()
             )'
        );
        $insertTopic = $db->prepare(
            'INSERT INTO event_topics (event_id, topic_id, topic_label, topic_path, topic_path_short, position)
             VALUES (:event_id, :topic_id, :topic_label, :topic_path, :topic_path_short, :position)'
        );

        $maxSpanSlots = min(127, max(24, count($times)));
        $count = 0;
        foreach ($events as $event) {
            if (!is_array($event)) {
                throw new \App\Core\ApiException('فرمت هر رویداد باید شیء معتبر باشد', 422, 'VALIDATION_ERROR');
            }
            $dayIndex = (int) ($event['day_index'] ?? $event['dayIndex'] ?? 0);
            $timeIndex = (int) ($event['time_index'] ?? $event['timeIndex'] ?? 0);
            if ($dayIndex < 0 || $dayIndex > 6) {
                throw new \App\Core\ApiException('شاخص روز باید بین ۰ تا ۶ باشد', 422, 'VALIDATION_ERROR');
            }
            if ($timeIndex < 0 || $timeIndex > 127) {
                throw new \App\Core\ApiException('شاخص بازه زمانی نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $topics = self::normalizeTopics($event);
            $first = $topics[0] ?? null;

            $hasSpanDays = (array_key_exists('span_days', $event) && $event['span_days'] !== null)
                || (array_key_exists('spanDays', $event) && $event['spanDays'] !== null);
            $hasSpanSlots = (array_key_exists('span_slots', $event) && $event['span_slots'] !== null)
                || (array_key_exists('spanSlots', $event) && $event['spanSlots'] !== null);

            $matchedSpans = null;
            if (!$hasSpanDays || !$hasSpanSlots) {
                $incomingId = isset($event['id']) ? (int) $event['id'] : 0;
                if ($incomingId > 0 && isset($existingSpans['by_id'][$incomingId])) {
                    $matchedSpans = $existingSpans['by_id'][$incomingId];
                    unset($existingSpans['by_id'][$incomingId]);
                } else {
                    $cellKey = $dayIndex . ':' . $timeIndex;
                    if (!empty($existingSpans['by_cell'][$cellKey])) {
                        $matchedSpans = array_shift($existingSpans['by_cell'][$cellKey]);
                    }
                }
            }

            $spanDays = self::resolveSpanValue(
                $event, 'span_days', 'spanDays', 1, 7, 'طول رویداد (روز)', $matchedSpans['span_days'] ?? null
            );
            $spanSlots = self::resolveSpanValue(
                $event, 'span_slots', 'spanSlots', 1, $maxSpanSlots, 'طول رویداد (تایم)', $matchedSpans['span_slots'] ?? null
            );

            $explicitTimeLabel = $event['time_label'] ?? $event['timeLabel'] ?? null;
            if ($explicitTimeLabel !== null && $explicitTimeLabel !== '') {
                $timeLabel = self::assertMaxLength(self::formatTimeLabel($explicitTimeLabel), 30, 'برچسب ساعت');
            } else {
                $startSlot = $times[$timeIndex] ?? null;
                $endSlot = ($spanSlots > 1 && isset($times[$timeIndex + $spanSlots - 1]))
                    ? $times[$timeIndex + $spanSlots - 1]
                    : null;
                $timeLabel = self::formatTimeRangeLabel($startSlot, $endSlot);
            }

            $topicId = self::assertMaxLength($first['id'] ?? null, 20, 'شناسه مبحث');
            $topicPathShort = self::assertMaxLength($first['pathShort'] ?? null, 255, 'مسیر کوتاه مبحث');
            $topicLabel = self::assertMaxLength($first['label'] ?? null, 200, 'عنوان مبحث');
            $subjectName = self::assertMaxLength($event['subject_name'] ?? $event['subjectName'] ?? null, 100, 'نام درس');
            $selectedGrade = self::assertMaxLength($event['selected_grade'] ?? $event['selectedGrade'] ?? null, 10, 'پایه انتخابی');
            $title = self::assertMaxLength($event['title'] ?? null, 200, 'عنوان فعالیت');
            $color = self::assertMaxLength($event['color'] ?? 'green', 64, 'شناسه رنگ');

            $insert->execute([
                'plan_id'         => $planId,
                'student_id'      => $studentId,
                'day_index'       => $dayIndex,
                'day_name'        => self::DAY_NAMES[$dayIndex] ?? 'نامشخص',
                'time_index'      => $timeIndex,
                'time_label'      => $timeLabel,
                'span_days'       => $spanDays,
                'span_slots'      => $spanSlots,
                'topic_id'        => $topicId,
                'topic_path'      => $first['path'] ?? null,
                'topic_path_short'=> $topicPathShort,
                'topic_label'     => $topicLabel,
                'subject_name'    => $subjectName,
                'selected_grade'  => $selectedGrade,
                'title'           => $title,
                'notes'           => $event['notes'] ?? null,
                'color'           => $color !== null && $color !== '' ? $color : 'green',
            ]);

            $eventId = (int) $db->lastInsertId();
            $position = 0;
            foreach ($topics as $topic) {
                $insertTopic->execute([
                    'event_id'        => $eventId,
                    'topic_id'        => self::assertMaxLength($topic['id'] ?? null, 20, 'شناسه مبحث'),
                    'topic_label'     => self::assertMaxLength($topic['label'] ?? null, 200, 'عنوان مبحث'),
                    'topic_path'      => $topic['path'] ?? null,
                    'topic_path_short'=> self::assertMaxLength($topic['pathShort'] ?? null, 255, 'مسیر کوتاه مبحث'),
                    'position'        => $position++,
                ]);
            }

            $count++;
        }

        return $count;
    }

    /** Format a start/end slot range for events.time_label, keeping within VARCHAR(30). */
    private static function formatTimeRangeLabel(mixed $startSlot, mixed $endSlot): ?string
    {
        if ($endSlot !== null && is_array($startSlot) && is_array($endSlot)) {
            $start = trim((string) ($startSlot['start'] ?? ''));
            $end = trim((string) ($endSlot['end'] ?? ''));
            if ($start !== '' && $end !== '') {
                $range = "{$start} - {$end}";
                if (mb_strlen($range) <= 30) {
                    return $range;
                }
            }
        }
        $single = self::formatTimeLabel($startSlot);
        return $single !== null ? mb_substr($single, 0, 30) : null;
    }

    /** Format a time slot (string or {start, end}) for storage in events.time_label. */
    private static function formatTimeLabel(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            return $trimmed !== '' ? $trimmed : null;
        }
        if (is_array($value)) {
            $start = trim((string) ($value['start'] ?? ''));
            $end = trim((string) ($value['end'] ?? ''));
            if ($start !== '' && $end !== '') {
                return "{$start} - {$end}";
            }
            $single = $start !== '' ? $start : $end;
            return $single !== '' ? $single : null;
        }
        return null;
    }

    /** Normalize the topic chips of an event from either payload shape. */
    private static function normalizeTopics(array $event): array
    {
        $topics = $event['topics'] ?? null;
        if (is_array($topics) && count($topics) > 0) {
            $normalized = [];
            foreach ($topics as $topic) {
                $normalized[] = [
                    'id'        => $topic['id'] ?? $topic['topic_id'] ?? null,
                    'label'     => $topic['label'] ?? $topic['topic_label'] ?? null,
                    'path'      => $topic['path'] ?? $topic['topic_path'] ?? null,
                    'pathShort' => $topic['pathShort'] ?? $topic['path_short'] ?? $topic['topic_path_short'] ?? null,
                ];
            }
            return $normalized;
        }

        $hasLegacyTopic = !empty($event['topic_id']) || !empty($event['topicId'])
            || !empty($event['topic_label']) || !empty($event['topicLabel'])
            || !empty($event['topic_path_short']) || !empty($event['topicPathShort']);

        if ($hasLegacyTopic) {
            return [[
                'id'        => $event['topic_id'] ?? $event['topicId'] ?? null,
                'label'     => $event['topic_label'] ?? $event['topicLabel'] ?? null,
                'path'      => $event['topic_path'] ?? $event['topicPath'] ?? null,
                'pathShort' => $event['topic_path_short'] ?? $event['topicPathShort'] ?? null,
            ]];
        }

        return [];
    }

    public static function delete(int $id): bool
    {
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM events WHERE plan_id = :plan_id')->execute(['plan_id' => $id]);
            $stmt = $db->prepare('DELETE FROM weekly_plans WHERE id = :id');
            $stmt->execute(['id' => $id]);
            $deleted = $stmt->rowCount() > 0;
            $db->commit();
            return $deleted;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public static function clearForStudent(int $studentId): int
    {
        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $db->prepare(
                'DELETE FROM events WHERE plan_id IN (SELECT id FROM weekly_plans WHERE student_id = :student_id)'
            )->execute(['student_id' => $studentId]);
            $stmt = $db->prepare('DELETE FROM weekly_plans WHERE student_id = :student_id');
            $stmt->execute(['student_id' => $studentId]);
            $deleted = $stmt->rowCount();
            $db->commit();
            return $deleted;
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }
}
