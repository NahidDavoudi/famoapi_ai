<?php

namespace App\Modules\WeeklyPlans;

use App\Core\Database;

class PlanTemplate
{
    public static function findAll(): array
    {
        try {
            $stmt = Database::getConnection()->query('SELECT id, name, student_id, week_date, items_json, created_at, updated_at FROM plan_templates ORDER BY id DESC');
            $rows = $stmt->fetchAll();
            foreach ($rows as &$row) {
                $payload = self::decodePayload($row['items_json'] ?? null);
                $row['items'] = $payload['events'];
                $row['events'] = $payload['events'];
                $row['times'] = $payload['times'];
                $row['weekly_notes'] = $payload['weekly_notes'];
                unset($row['items_json']);
            }
            unset($row);
            return $rows;
        } catch (\Exception $e) {
            return [];
        }
    }

    public static function findById(int $id): ?array
    {
        try {
            $stmt = Database::getConnection()->prepare('SELECT * FROM plan_templates WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $result = $stmt->fetch();
            if ($result) {
                $payload = self::decodePayload($result['items_json'] ?? null);
                $result['items'] = $payload['events'];
                $result['events'] = $payload['events'];
                $result['times'] = $payload['times'];
                $result['weekly_notes'] = $payload['weekly_notes'];
                unset($result['items_json']);
            }
            return $result ?: null;
        } catch (\Exception $e) {
            return null;
        }
    }

    public static function create(array $data): int
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO plan_templates (name, student_id, week_date, items_json, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([
            $data['name'],
            $data['student_id'] ?? null,
            $data['week_date'] ?? null,
            self::encodePayload($data),
        ]);
        return (int) $db->lastInsertId();
    }

    public static function update(int $id, array $data): int
    {
        $db = Database::getConnection();
        $fields = [];
        $params = [];
        foreach (['name', 'student_id', 'week_date'] as $col) {
            if (isset($data[$col])) {
                $fields[] = "$col = ?";
                $params[] = $data[$col];
            }
        }
        if (isset($data['items']) || isset($data['events']) || isset($data['times']) || array_key_exists('weekly_notes', $data)) {
            $fields[] = 'items_json = ?';
            $params[] = self::encodePayload($data);
        }
        if (empty($fields)) return 0;
        $params[] = $id;
        $stmt = $db->prepare('UPDATE plan_templates SET ' . implode(', ', $fields) . ', updated_at = NOW() WHERE id = ?');
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public static function delete(int $id): bool
    {
        try {
            $stmt = Database::getConnection()->prepare('DELETE FROM plan_templates WHERE id = ?');
            $stmt->execute([$id]);
            return $stmt->rowCount() > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    public static function applyToStudent(int $templateId, int $studentId): array
    {
        $template = self::findById($templateId);
        if (!$template) {
            throw new \App\Core\ApiException('قالب یافت نشد', 404, 'NOT_FOUND');
        }

        $events = $template['events'] ?? $template['items'] ?? [];
        if (!is_array($events)) {
            throw new \App\Core\ApiException('داده‌های قالب نامعتبر است', 400, 'VALIDATION_ERROR');
        }

        $result = WeeklyPlan::save([
            'student_id'              => $studentId,
            'week_date'               => $template['week_date'] ?? date('Y-m-d'),
            'weekly_notes'            => $template['weekly_notes'] ?? null,
            'times'                   => is_array($template['times'] ?? null) ? $template['times'] : [],
            'events'                  => $events,
            'preserve_existing_spans' => false,
        ]);

        return [
            'inserted'    => $result['saved'],
            'plan_id'     => $result['plan_id'],
            'student_id'  => $studentId,
            'template_id' => $templateId,
        ];
    }

    private static function encodePayload(array $data): string
    {
        $events = $data['events'] ?? $data['items'] ?? [];
        $times = $data['times'] ?? null;
        $weeklyNotes = $data['weekly_notes'] ?? null;

        $validatedEvents = self::validateItems($events);

        if (is_array($times) || $weeklyNotes !== null) {
            $payload = [
                'events' => $validatedEvents,
                'times'  => is_array($times) ? self::validateTimes($times) : [],
            ];
            if ($weeklyNotes !== null) {
                $payload['weekly_notes'] = (string) $weeklyNotes;
            }
            return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return json_encode($validatedEvents, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function validateTimes(array $times): array
    {
        $out = [];
        foreach ($times as $slot) {
            if (is_string($slot)) {
                $out[] = $slot;
            } elseif (is_array($slot)) {
                $out[] = [
                    'start' => (string) ($slot['start'] ?? ''),
                    'end'   => (string) ($slot['end'] ?? ''),
                ];
            } else {
                throw new \App\Core\ApiException('فرمت تایم‌های قالب نامعتبر است', 422, 'VALIDATION_ERROR');
            }
        }
        return $out;
    }

    private static function validateItems(mixed $items): array
    {
        if (!is_array($items)) {
            throw new \App\Core\ApiException('فهرست آیتم‌های قالب نامعتبر است', 422, 'VALIDATION_ERROR');
        }
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new \App\Core\ApiException('هر آیتم قالب باید یک شیء باشد', 422, 'VALIDATION_ERROR');
            }
            foreach ($item as $key => $value) {
                if (is_null($value) || is_scalar($value)) {
                    continue;
                }
                if ($key === 'topics' && is_array($value)) {
                    foreach ($value as $topic) {
                        if (!is_array($topic)) {
                            throw new \App\Core\ApiException('فرمت مباحث آیتم قالب نامعتبر است', 422, 'VALIDATION_ERROR');
                        }
                        foreach ($topic as $tv) {
                            if (!is_null($tv) && !is_scalar($tv)) {
                                throw new \App\Core\ApiException('مقدارهای مبحث قالب باید ساده باشند', 422, 'VALIDATION_ERROR');
                            }
                        }
                    }
                    continue;
                }
                throw new \App\Core\ApiException('مقدارهای آیتم قالب باید ساده باشند', 422, 'VALIDATION_ERROR');
            }
        }
        return array_values($items);
    }

    private static function decodePayload(mixed $encoded): array
    {
        if ($encoded === null || $encoded === '') {
            return ['events' => [], 'times' => [], 'weekly_notes' => null];
        }

        $decoded = json_decode((string) $encoded, true);
        if (!is_array($decoded)) {
            // Existing rows may contain PHP-serialized scalar/array data. Never
            // instantiate classes while providing a controlled read-only fallback.
            $decoded = @unserialize((string) $encoded, ['allowed_classes' => false]);
        }

        if (!is_array($decoded)) {
            throw new \App\Core\ApiException('داده‌های قالب نامعتبر است', 500, 'TEMPLATE_DATA_ERROR');
        }

        // New envelope shape: { events: [...], times: [...], weekly_notes?: string }
        if (!array_is_list($decoded) && (isset($decoded['events']) || isset($decoded['times']))) {
            return [
                'events'       => self::validateItems($decoded['events'] ?? []),
                'times'        => is_array($decoded['times'] ?? null) ? self::validateTimes($decoded['times']) : [],
                'weekly_notes' => isset($decoded['weekly_notes']) ? (string) $decoded['weekly_notes'] : null,
            ];
        }

        return [
            'events'       => self::validateItems($decoded),
            'times'        => [],
            'weekly_notes' => null,
        ];
    }
}
