<?php

namespace App\Modules\ParentContacts;

use App\Core\Database;
use App\Core\PhoneNumber;

class ParentContact
{
    public static function findAllForStudent(int $studentId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, student_id, parent_name, relationship, phone, is_primary, created_at, updated_at
             FROM parent_contacts WHERE student_id = :student_id
             ORDER BY is_primary DESC, id ASC'
        );
        $stmt->execute(['student_id' => $studentId]);
        return $stmt->fetchAll();
    }

    /**
     * Batch-summarize parent contacts for a list of student IDs in one query,
     * matching `is_primary DESC, id ASC` primary-contact ordering.
     *
     * @param int[] $studentIds
     * @return array<int, array{
     *   parent_contacts_count: int,
     *   has_parent_contact: bool,
     *   primary_parent_name: ?string,
     *   primary_parent_phone: ?string
     * }>
     */
    public static function summarizeByStudentIds(array $studentIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $studentIds),
            static fn (int $id): bool => $id > 0
        )));

        $summary = [];
        foreach ($cleanIds as $id) {
            $summary[$id] = [
                'parent_contacts_count' => 0,
                'has_parent_contact'    => false,
                'primary_parent_name'   => null,
                'primary_parent_phone'  => null,
            ];
        }

        if ($cleanIds === []) {
            return $summary;
        }

        $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
        $stmt = Database::getConnection()->prepare(
            "SELECT student_id, parent_name, phone, is_primary, id
             FROM parent_contacts
             WHERE student_id IN ({$placeholders})
             ORDER BY student_id ASC, is_primary DESC, id ASC"
        );
        $stmt->execute($cleanIds);

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $sid = (int) $row['student_id'];
            if (!isset($summary[$sid])) {
                continue;
            }
            if ($summary[$sid]['parent_contacts_count'] === 0) {
                $summary[$sid]['primary_parent_name']  = $row['parent_name'] !== null ? (string) $row['parent_name'] : null;
                $summary[$sid]['primary_parent_phone'] = $row['phone'] !== null ? (string) $row['phone'] : null;
            }
            $summary[$sid]['parent_contacts_count']++;
            $summary[$sid]['has_parent_contact'] = true;
        }

        return $summary;
    }

    public static function findForStudent(int $studentId, int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, student_id, parent_name, relationship, phone, is_primary, created_at, updated_at
             FROM parent_contacts WHERE student_id = :student_id AND id = :id LIMIT 1'
        );
        $stmt->execute(['student_id' => $studentId, 'id' => $id]);
        $contact = $stmt->fetch();
        return $contact ?: null;
    }

    public static function countForStudent(int $studentId): int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(*) FROM parent_contacts WHERE student_id = :student_id'
        );
        $stmt->execute(['student_id' => $studentId]);
        return (int) $stmt->fetchColumn();
    }

    public static function create(int $studentId, array $data): int
    {
        $phone = PhoneNumber::normalizeOrFail($data['phone'] ?? null, 'شماره تماس والد معتبر نیست');

        $stmt = Database::getConnection()->prepare(
            'INSERT INTO parent_contacts (student_id, parent_name, relationship, phone, is_primary)
             VALUES (:student_id, :parent_name, :relationship, :phone, :is_primary)'
        );
        $stmt->execute([
            'student_id' => $studentId,
            'parent_name' => $data['parent_name'],
            'relationship' => $data['relationship'],
            'phone' => $phone,
            'is_primary' => (int) $data['is_primary'],
        ]);
        return (int) Database::getConnection()->lastInsertId();
    }

    public static function clearPrimaryForStudent(int $studentId, ?int $exceptId = null): void
    {
        $sql = 'UPDATE parent_contacts SET is_primary = 0 WHERE student_id = :student_id';
        $params = ['student_id' => $studentId];
        if ($exceptId !== null) {
            $sql .= ' AND id <> :except_id';
            $params['except_id'] = $exceptId;
        }
        Database::getConnection()->prepare($sql)->execute($params);
    }

    public static function updateForStudent(int $studentId, int $id, array $data): int
    {
        if (array_key_exists('phone', $data)) {
            $data['phone'] = PhoneNumber::normalizeOrFail($data['phone'], 'شماره تماس والد معتبر نیست');
        }

        $fields = ['parent_name', 'relationship', 'phone', 'is_primary'];
        $sets = [];
        $params = ['student_id' => $studentId, 'id' => $id];

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $sets[] = "{$field} = :{$field}";
                $params[$field] = $field === 'is_primary' ? (int) $data[$field] : $data[$field];
            }
        }
        if ($sets === []) {
            return 0;
        }

        $stmt = Database::getConnection()->prepare(
            'UPDATE parent_contacts SET ' . implode(', ', $sets) .
            ' WHERE student_id = :student_id AND id = :id'
        );
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public static function deleteForStudent(int $studentId, int $id): bool
    {
        $stmt = Database::getConnection()->prepare(
            'DELETE FROM parent_contacts WHERE student_id = :student_id AND id = :id'
        );
        $stmt->execute(['student_id' => $studentId, 'id' => $id]);
        return $stmt->rowCount() > 0;
    }
}
