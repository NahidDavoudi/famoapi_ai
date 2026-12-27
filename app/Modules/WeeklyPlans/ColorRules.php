<?php

declare(strict_types=1);

namespace App\Modules\WeeklyPlans;

use App\Core\ApiException;
use App\Core\Database;

class ColorRules
{
    private const ROW_ID = 1;
    private const HEX_RE = '/^#([0-9a-fA-F]{6})$/';

    /**
     * Validate and normalize a shared planner color-rules payload.
     *
     * @return array{
     *   priority: string,
     *   palette: list<array{id: string, label: string, bg: string, border: string, text: string}>,
     *   activityGroups: list<array{label: string, items: list<array{value: string, label: string}>}>,
     *   activities: array<string, string>,
     *   subjects: array<string, string>
     * }
     */
    public static function validate(mixed $input): array
    {
        if (!is_array($input) || array_is_list($input)) {
            throw new ApiException('ساختار تنظیمات رنگ و فعالیت نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        $priority = ($input['priority'] ?? 'activity') === 'subject' ? 'subject' : 'activity';

        $rawPalette = $input['palette'] ?? null;
        if (!is_array($rawPalette) || $rawPalette === []) {
            throw new ApiException('پالت رنگ نمی‌تواند خالی باشد', 422, 'VALIDATION_ERROR');
        }

        $seenColorIds = [];
        $palette = [];
        foreach ($rawPalette as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = is_string($item['id'] ?? null) ? mb_substr(trim($item['id']), 0, 64) : '';
            $label = is_string($item['label'] ?? null) ? mb_substr(trim($item['label']), 0, 64) : '';
            $bg = is_string($item['bg'] ?? null) ? strtolower(trim($item['bg'])) : '';
            $border = is_string($item['border'] ?? null) ? strtolower(trim($item['border'])) : '';
            $text = is_string($item['text'] ?? null) ? strtolower(trim($item['text'])) : '';

            if ($id === '' || $label === '' || isset($seenColorIds[$id])) {
                continue;
            }
            if (
                preg_match(self::HEX_RE, $bg) !== 1
                || preg_match(self::HEX_RE, $border) !== 1
                || preg_match(self::HEX_RE, $text) !== 1
            ) {
                continue;
            }

            $seenColorIds[$id] = true;
            $palette[] = [
                'id'     => $id,
                'label'  => $label,
                'bg'     => $bg,
                'border' => $border,
                'text'   => $text,
            ];
        }

        if ($palette === []) {
            throw new ApiException('حداقل یک رنگ معتبر در پالت الزامی است', 422, 'VALIDATION_ERROR');
        }

        $activityGroups = [];
        $seenActivityValues = [];
        if (isset($input['activityGroups']) && is_array($input['activityGroups'])) {
            foreach ($input['activityGroups'] as $grp) {
                if (!is_array($grp)) {
                    continue;
                }
                $groupLabel = is_string($grp['label'] ?? null) ? mb_substr(trim($grp['label']), 0, 64) : '';
                if ($groupLabel === '' || !isset($grp['items']) || !is_array($grp['items'])) {
                    continue;
                }

                $items = [];
                foreach ($grp['items'] as $act) {
                    if (!is_array($act) || !empty($act['custom'])) {
                        continue;
                    }
                    $label = is_string($act['label'] ?? null) ? mb_substr(trim($act['label']), 0, 200) : '';
                    $value = is_string($act['value'] ?? null) ? mb_substr(trim($act['value']), 0, 200) : $label;
                    if ($value === '' || $label === '' || $value === '__custom__' || isset($seenActivityValues[$value])) {
                        continue;
                    }
                    $seenActivityValues[$value] = true;
                    $items[] = [
                        'value' => $value,
                        'label' => $label,
                    ];
                }

                if ($items !== []) {
                    $activityGroups[] = [
                        'label' => $groupLabel,
                        'items' => $items,
                    ];
                }
            }
        }

        $cleanMap = static function (mixed $rawMap) use ($seenColorIds): array {
            if (!is_array($rawMap) || array_is_list($rawMap)) {
                return [];
            }
            $out = [];
            foreach ($rawMap as $key => $val) {
                if (!is_string($key) && !is_int($key)) {
                    continue;
                }
                $cleanKey = mb_substr(trim((string) $key), 0, 200);
                if ($cleanKey !== '' && is_string($val) && isset($seenColorIds[$val])) {
                    $out[$cleanKey] = $val;
                }
            }
            return $out;
        };

        return [
            'priority'       => $priority,
            'palette'        => $palette,
            'activityGroups' => $activityGroups,
            'activities'     => $cleanMap($input['activities'] ?? null),
            'subjects'       => $cleanMap($input['subjects'] ?? null),
        ];
    }

    /**
     * @return array{rules: ?array, updated_at: ?string}
     */
    public static function get(): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT rules_json, updated_at FROM planner_color_rules WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => self::ROW_ID]);
        $row = $stmt->fetch();

        if (!$row || empty($row['rules_json'])) {
            return ['rules' => null, 'updated_at' => null];
        }

        $decoded = json_decode((string) $row['rules_json'], true);
        if (!is_array($decoded)) {
            return ['rules' => null, 'updated_at' => $row['updated_at'] ?? null];
        }

        try {
            $validated = self::validate($decoded);
        } catch (ApiException) {
            return ['rules' => null, 'updated_at' => $row['updated_at'] ?? null];
        }

        return [
            'rules'      => $validated,
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }

    /**
     * @return array{rules: array, updated_at: string}
     */
    public static function save(mixed $rawRules, ?int $updatedBy = null): array
    {
        $validated = self::validate($rawRules);
        $encoded = json_encode($validated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $now = gmdate('Y-m-d H:i:s');

        $db = Database::getConnection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $existsStmt = $db->prepare('SELECT id FROM planner_color_rules WHERE id = :id LIMIT 1');
            $existsStmt->execute(['id' => self::ROW_ID]);
            $exists = (bool) $existsStmt->fetchColumn();

            if ($exists) {
                $stmt = $db->prepare(
                    'UPDATE planner_color_rules
                     SET rules_json = :rules_json, updated_by = :updated_by, updated_at = :updated_at
                     WHERE id = :id'
                );
                $stmt->execute([
                    'rules_json' => $encoded,
                    'updated_by' => $updatedBy,
                    'updated_at' => $now,
                    'id'         => self::ROW_ID,
                ]);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO planner_color_rules (id, rules_json, updated_by, created_at, updated_at)
                     VALUES (:id, :rules_json, :updated_by, :created_at, :updated_at)'
                );
                $stmt->execute([
                    'id'         => self::ROW_ID,
                    'rules_json' => $encoded,
                    'updated_by' => $updatedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($startedTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return [
            'rules'      => $validated,
            'updated_at' => $now,
        ];
    }

    /**
     * @return array{deleted: bool, updated_at: string}
     */
    public static function reset(): array
    {
        $stmt = Database::getConnection()->prepare('DELETE FROM planner_color_rules WHERE id = :id');
        $stmt->execute(['id' => self::ROW_ID]);

        return [
            'deleted'    => true,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
    }
}
