<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use App\Core\Database;
use PDO;

class SessionTemplateService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(?int $weekday = null, ?bool $activeOnly = null): array
    {
        $db = Database::getConnection();
        $sql = 'SELECT id, name, weekday, is_active, created_at, updated_at FROM session_templates WHERE 1 = 1';
        $params = [];

        if ($weekday !== null) {
            $sql .= ' AND weekday = :weekday';
            $params['weekday'] = $weekday;
        }
        if ($activeOnly !== null) {
            $sql .= ' AND is_active = :is_active';
            $params['is_active'] = $activeOnly ? 1 : 0;
        }

        $sql .= ' ORDER BY weekday ASC, id ASC';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => $this->hydrateTemplate($db, $row), $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $id): array
    {
        $db = Database::getConnection();
        $row = $this->findRowOrFail($db, $id);

        return $this->hydrateTemplate($db, $row);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw new ApiException('نام الگو الزامی است و نباید بیش از ۱۵۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
        }

        $weekday = isset($data['weekday']) && is_numeric($data['weekday']) ? (int) $data['weekday'] : 0;
        if ($weekday < 1 || $weekday > 7) {
            throw new ApiException('روز هفته (ISO 1 تا 7) نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        $isActive = array_key_exists('is_active', $data)
            ? (($data['is_active'] === true || $data['is_active'] === 1 || $data['is_active'] === '1') ? 1 : 0)
            : 1;

        $studentIds = $this->parseStudentIds($data['student_ids'] ?? null);
        $classrooms = $this->parseClassrooms($data['classrooms'] ?? null);

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'INSERT INTO session_templates (name, weekday, is_active) VALUES (:name, :weekday, :is_active)'
            );
            $stmt->execute([
                'name'      => $name,
                'weekday'   => $weekday,
                'is_active' => $isActive,
            ]);
            $templateId = (int) $db->lastInsertId();

            if ($studentIds !== null) {
                $this->replaceStudents($db, $templateId, $studentIds);
            }
            if ($classrooms !== null) {
                $this->replaceClassrooms($db, $templateId, $classrooms);
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->get($templateId);
    }

    /**
     * Update template metadata and optionally replace students/classrooms.
     * Never affects any already-opened daily_sessions (snapshots are isolated).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $db = Database::getConnection();
        $this->findRowOrFail($db, $id);

        $sets = [];
        $params = ['id' => $id];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '' || mb_strlen($name) > 150) {
                throw new ApiException('نام الگو نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $sets[] = 'name = :name';
            $params['name'] = $name;
        }

        if (array_key_exists('weekday', $data)) {
            $weekday = is_numeric($data['weekday']) ? (int) $data['weekday'] : 0;
            if ($weekday < 1 || $weekday > 7) {
                throw new ApiException('روز هفته (ISO 1 تا 7) نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $sets[] = 'weekday = :weekday';
            $params['weekday'] = $weekday;
        }

        if (array_key_exists('is_active', $data)) {
            $raw = $data['is_active'];
            $sets[] = 'is_active = :is_active';
            $params['is_active'] = ($raw === true || $raw === 1 || $raw === '1') ? 1 : 0;
        }

        $studentIds = array_key_exists('student_ids', $data) ? $this->parseStudentIds($data['student_ids']) : null;
        $classrooms = array_key_exists('classrooms', $data) ? $this->parseClassrooms($data['classrooms']) : null;

        if ($sets === [] && $studentIds === null && $classrooms === null) {
            throw new ApiException('حداقل یک فیلد برای ویرایش الگو الزامی است', 422, 'VALIDATION_ERROR');
        }

        $db->beginTransaction();
        try {
            if ($sets !== []) {
                $stmt = $db->prepare('UPDATE session_templates SET ' . implode(', ', $sets) . ' WHERE id = :id');
                $stmt->execute($params);
            }
            if ($studentIds !== null) {
                $this->replaceStudents($db, $id, $studentIds);
            }
            if ($classrooms !== null) {
                $this->replaceClassrooms($db, $id, $classrooms);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->get($id);
    }

    public function delete(int $id): void
    {
        $db = Database::getConnection();
        $this->findRowOrFail($db, $id);

        $stmt = $db->prepare('DELETE FROM session_templates WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateTemplate(PDO $db, array $row): array
    {
        $id = (int) $row['id'];

        $stStmt = $db->prepare(
            'SELECT ts.student_id, s.name, s.grade, s.field, s.is_active
               FROM template_students ts
               LEFT JOIN students s ON s.id = ts.student_id
              WHERE ts.template_id = :id
              ORDER BY s.name ASC, ts.student_id ASC'
        );
        $stStmt->execute(['id' => $id]);
        $students = [];
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $students[] = [
                'student_id' => (int) $s['student_id'],
                'name'       => $s['name'],
                'grade'      => $s['grade'] !== null ? (int) $s['grade'] : null,
                'field'      => $s['field'],
                'is_active'  => $s['is_active'] !== null ? (bool) $s['is_active'] : false,
            ];
        }

        $clStmt = $db->prepare(
            'SELECT tc.id, tc.field, tc.classroom_id, tc.sort_order,
                    c.name AS classroom_name, c.instructor_id,
                    COALESCE(i.name, \'\') AS teacher_name
               FROM template_classrooms tc
               LEFT JOIN tutoring_classrooms c ON c.id = tc.classroom_id
               LEFT JOIN instructors i ON i.id = c.instructor_id
              WHERE tc.template_id = :id
              ORDER BY tc.sort_order ASC, tc.id ASC'
        );
        $clStmt->execute(['id' => $id]);
        $classrooms = [];
        foreach ($clStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $classrooms[] = [
                'id'             => (int) $c['id'],
                'field'          => (string) $c['field'],
                'classroom_id'   => (int) $c['classroom_id'],
                'sort_order'     => (int) $c['sort_order'],
                'classroom_name' => $c['classroom_name'],
                'instructor_id'  => $c['instructor_id'] !== null ? (int) $c['instructor_id'] : null,
                'teacher_name'   => (string) ($c['teacher_name'] ?? ''),
            ];
        }

        return [
            'id'          => $id,
            'name'        => (string) $row['name'],
            'weekday'     => (int) $row['weekday'],
            'is_active'   => (bool) $row['is_active'],
            'students'    => $students,
            'classrooms'  => $classrooms,
            'created_at'  => $row['created_at'],
            'updated_at'  => $row['updated_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function findRowOrFail(PDO $db, int $id): array
    {
        $stmt = $db->prepare(
            'SELECT id, name, weekday, is_active, created_at, updated_at FROM session_templates WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('الگوی جلسه یافت نشد', 404, 'NOT_FOUND');
        }

        return $row;
    }

    /**
     * @return array<int, int>|null
     */
    private function parseStudentIds(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            throw new ApiException('لیست دانش‌آموزان الگو نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        $ids = [];
        foreach ($raw as $item) {
            $sid = is_array($item) ? (int) ($item['student_id'] ?? $item['id'] ?? 0) : (int) $item;
            if ($sid <= 0) {
                throw new ApiException('شناسه دانش‌آموز در الگو نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $ids[$sid] = $sid;
        }

        return array_values($ids);
    }

    /**
     * @return array<int, array{field: string, classroom_id: int, sort_order: int}>|null
     */
    private function parseClassrooms(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            throw new ApiException('لیست کلاس‌های الگو نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        $parsed = [];
        $seen = [];
        foreach ($raw as $idx => $item) {
            if (!is_array($item)) {
                throw new ApiException('ساختار کلاس در الگو نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $classroomId = (int) ($item['classroom_id'] ?? $item['id'] ?? 0);
            if ($classroomId <= 0) {
                throw new ApiException('شناسه کلاس در الگو نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $field = mb_substr(trim((string) ($item['field'] ?? '')), 0, 64);
            $sortOrder = isset($item['sort_order']) && is_numeric($item['sort_order']) ? (int) $item['sort_order'] : (int) $idx;

            $dedupeKey = $field . '|' . $classroomId;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $parsed[] = [
                'field'        => $field,
                'classroom_id' => $classroomId,
                'sort_order'   => $sortOrder,
            ];
        }

        return $parsed;
    }

    /**
     * @param array<int, int> $studentIds
     */
    private function replaceStudents(PDO $db, int $templateId, array $studentIds): void
    {
        $del = $db->prepare('DELETE FROM template_students WHERE template_id = :id');
        $del->execute(['id' => $templateId]);

        if ($studentIds === []) {
            return;
        }

        $ins = $db->prepare(
            'INSERT INTO template_students (template_id, student_id) VALUES (:template_id, :student_id)'
        );
        foreach ($studentIds as $studentId) {
            $check = $db->prepare('SELECT 1 FROM students WHERE id = :id LIMIT 1');
            $check->execute(['id' => $studentId]);
            if ($check->fetchColumn() === false) {
                throw new ApiException("دانش‌آموز #{$studentId} یافت نشد", 422, 'VALIDATION_ERROR');
            }

            $ins->execute([
                'template_id' => $templateId,
                'student_id'  => $studentId,
            ]);
        }
    }

    /**
     * @param array<int, array{field: string, classroom_id: int, sort_order: int}> $classrooms
     */
    private function replaceClassrooms(PDO $db, int $templateId, array $classrooms): void
    {
        $del = $db->prepare('DELETE FROM template_classrooms WHERE template_id = :id');
        $del->execute(['id' => $templateId]);

        if ($classrooms === []) {
            return;
        }

        $ins = $db->prepare(
            'INSERT INTO template_classrooms (template_id, field, classroom_id, sort_order)
             VALUES (:template_id, :field, :classroom_id, :sort_order)'
        );
        foreach ($classrooms as $entry) {
            $check = $db->prepare('SELECT 1 FROM tutoring_classrooms WHERE id = :id LIMIT 1');
            $check->execute(['id' => $entry['classroom_id']]);
            if ($check->fetchColumn() === false) {
                throw new ApiException("کلاس #{$entry['classroom_id']} یافت نشد", 422, 'VALIDATION_ERROR');
            }

            $ins->execute([
                'template_id'  => $templateId,
                'field'        => $entry['field'],
                'classroom_id' => $entry['classroom_id'],
                'sort_order'   => $entry['sort_order'],
            ]);
        }
    }
}
