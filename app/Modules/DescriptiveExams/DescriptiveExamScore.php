<?php

declare(strict_types=1);

namespace App\Modules\DescriptiveExams;

use App\Core\Database;
use PDO;

final class DescriptiveExamScore
{
    public const VALID_TERMS = ['first', 'second'];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function list(array $filters, int $page, int $perPage): array
    {
        [$whereSql, $params] = $this->buildWhere($filters);

        $countStmt = $this->db->prepare(
            "SELECT COUNT(*)
             FROM descriptive_exam_scores d
             INNER JOIN students s ON s.id = d.student_id
             {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $sql = "SELECT d.id, d.student_id, s.name AS student_name, s.grade, s.field,
                       d.subject, d.term, d.score, d.max_score, d.exam_date, d.note,
                       d.created_by_user_id, d.created_at, d.updated_at
                FROM descriptive_exam_scores d
                INNER JOIN students s ON s.id = d.student_id
                {$whereSql}
                ORDER BY d.exam_date DESC, d.id DESC
                LIMIT {$perPage} OFFSET {$offset}";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items' => array_map([self::class, 'formatRow'], $rows),
            'total' => $total,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function listForStudent(int $studentId, array $filters = []): array
    {
        $filters['student_id'] = $studentId;
        [$whereSql, $params] = $this->buildWhere($filters);

        $sql = "SELECT d.id, d.student_id, d.subject, d.term, d.score, d.max_score,
                       d.exam_date, d.note, d.created_at, d.updated_at
                FROM descriptive_exam_scores d
                {$whereSql}
                ORDER BY d.exam_date DESC, d.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([self::class, 'formatRow'], $rows);
    }

    /**
     * @return list<string>
     */
    public function listDistinctSubjects(): array
    {
        $stmt = $this->db->query(
            "SELECT DISTINCT subject
             FROM descriptive_exam_scores
             WHERE TRIM(subject) <> ''
             ORDER BY subject ASC"
        );
        return array_values(array_filter(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT d.id, d.student_id, s.name AS student_name, s.grade, s.field,
                    d.subject, d.term, d.score, d.max_score, d.exam_date, d.note,
                    d.created_by_user_id, d.created_at, d.updated_at
             FROM descriptive_exam_scores d
             INNER JOIN students s ON s.id = d.student_id
             WHERE d.id = ?"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? self::formatRow($row) : null;
    }

    public function studentExists(int $studentId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM students WHERE id = ? LIMIT 1');
        $stmt->execute([$studentId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param list<int> $studentIds
     * @return list<int>
     */
    public function existingStudentIds(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
        $stmt = $this->db->prepare("SELECT id FROM students WHERE id IN ({$placeholders})");
        $stmt->execute($studentIds);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param array{student_id:int,subject:string,term:string,score:float,max_score:float,exam_date:string,note:?string,created_by_user_id:?int} $data
     */
    public function create(array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO descriptive_exam_scores
                (student_id, subject, term, score, max_score, exam_date, note, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['student_id'],
            $data['subject'],
            $data['term'],
            $data['score'],
            $data['max_score'],
            $data['exam_date'],
            $data['note'],
            $data['created_by_user_id'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * @param list<array{student_id:int,subject:string,term:string,score:float,max_score:float,exam_date:string,note:?string,created_by_user_id:?int}> $rows
     * @return list<int>
     */
    public function createBulk(array $rows): array
    {
        $startedTx = false;
        if (!$this->db->inTransaction()) {
            $this->db->beginTransaction();
            $startedTx = true;
        }

        try {
            $stmt = $this->db->prepare(
                'INSERT INTO descriptive_exam_scores
                    (student_id, subject, term, score, max_score, exam_date, note, created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ids = [];
            foreach ($rows as $data) {
                $stmt->execute([
                    $data['student_id'],
                    $data['subject'],
                    $data['term'],
                    $data['score'],
                    $data['max_score'],
                    $data['exam_date'],
                    $data['note'],
                    $data['created_by_user_id'],
                ]);
                $ids[] = (int) $this->db->lastInsertId();
            }
            if ($startedTx) {
                $this->db->commit();
            }
            return $ids;
        } catch (\Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function update(int $id, array $fields): bool
    {
        if ($fields === []) {
            return false;
        }
        $sets = [];
        $params = [];
        foreach ($fields as $col => $val) {
            $sets[] = "{$col} = ?";
            $params[] = $val;
        }
        $params[] = $id;
        $stmt = $this->db->prepare(
            'UPDATE descriptive_exam_scores SET ' . implode(', ', $sets) . ' WHERE id = ?'
        );
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM descriptive_exam_scores WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildWhere(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['student_id'])) {
            $where[] = 'd.student_id = ?';
            $params[] = (int) $filters['student_id'];
        }
        if (!empty($filters['subject'])) {
            $where[] = 'd.subject = ?';
            $params[] = (string) $filters['subject'];
        }
        if (!empty($filters['term']) && in_array($filters['term'], self::VALID_TERMS, true)) {
            $where[] = 'd.term = ?';
            $params[] = (string) $filters['term'];
        }
        if (!empty($filters['exam_date'])) {
            $where[] = 'd.exam_date = ?';
            $params[] = (string) $filters['exam_date'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'd.exam_date >= ?';
            $params[] = (string) $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'd.exam_date <= ?';
            $params[] = (string) $filters['date_to'];
        }
        if (!empty($filters['search'])) {
            $like = '%' . (string) $filters['search'] . '%';
            $where[] = '(d.subject LIKE ? OR COALESCE(d.note, \'\') LIKE ? OR s.name LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        return [$sql, $params];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formatRow(array $row): array
    {
        $score = (float) $row['score'];
        $maxScore = (float) $row['max_score'];
        $normalized20 = $maxScore > 0 ? round(($score / $maxScore) * 20, 2) : null;

        $out = [
            'id' => (int) $row['id'],
            'student_id' => (int) $row['student_id'],
            'subject' => (string) $row['subject'],
            'term' => (string) $row['term'],
            'term_label' => $row['term'] === 'second' ? 'نوبت دوم' : 'نوبت اول',
            'score' => $score,
            'max_score' => $maxScore,
            'normalized_score_20' => $normalized20,
            'exam_date' => (string) $row['exam_date'],
            'note' => isset($row['note']) && $row['note'] !== null ? (string) $row['note'] : null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];

        if (array_key_exists('student_name', $row)) {
            $out['student_name'] = (string) ($row['student_name'] ?? '');
        }
        if (array_key_exists('grade', $row)) {
            $out['grade'] = $row['grade'] !== null ? (int) $row['grade'] : null;
        }
        if (array_key_exists('field', $row)) {
            $out['field'] = $row['field'] !== null ? (string) $row['field'] : null;
        }
        if (array_key_exists('created_by_user_id', $row)) {
            $out['created_by_user_id'] = $row['created_by_user_id'] !== null ? (int) $row['created_by_user_id'] : null;
        }

        return $out;
    }
}
