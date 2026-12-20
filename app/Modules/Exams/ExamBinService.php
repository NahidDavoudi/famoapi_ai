<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\Database;
use PDO;

final class ExamBinService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /** @return array<int, array<string, mixed>> */
    public function listActive(): array
    {
        $stmt = $this->db->query(
            "SELECT id, record_type, original_id, deleted_by, deleted_at, restore_until
             FROM exam_bin_records
             WHERE restored_at IS NULL AND purged_at IS NULL
             ORDER BY deleted_at DESC, id DESC"
        );
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'record_type' => (string) $row['record_type'],
            'original_id' => (int) $row['original_id'],
            'deleted_by' => $row['deleted_by'] !== null ? (int) $row['deleted_by'] : null,
            'deleted_at' => (string) $row['deleted_at'],
            'restore_until' => (string) $row['restore_until'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function deleteResult(int $resultId, int $actorId): array
    {
        if ($resultId <= 0 || $actorId <= 0) {
            throw new ApiException('شناسه نتیجه یا کاربر نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $this->db->beginTransaction();
        try {
            $resultStmt = $this->db->prepare('SELECT * FROM exam_results WHERE id = ? FOR UPDATE');
            $resultStmt->execute([$resultId]);
            $result = $resultStmt->fetch(PDO::FETCH_ASSOC);
            if (!$result) {
                $this->db->rollBack();
                throw new ApiException('ردیف نتیجه آزمون پیدا نشد.', 404, 'NOT_FOUND');
            }

            $topicsStmt = $this->db->prepare(
                'SELECT topic_id, position FROM exam_result_topics WHERE exam_result_id = ? ORDER BY position, topic_id'
            );
            $topicsStmt->execute([$resultId]);
            $payload = json_encode([
                'schema_version' => 1,
                'result' => $result,
                'topics' => $topicsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $binStmt = $this->db->prepare(
                "INSERT INTO exam_bin_records (record_type, original_id, payload, deleted_by, restore_until)
                 VALUES ('result', ?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 60 DAY))"
            );
            $binStmt->execute([$resultId, $payload, $actorId]);
            $binId = (int) $this->db->lastInsertId();

            $this->db->prepare('DELETE FROM exam_results WHERE id = ?')->execute([$resultId]);
            $this->db->commit();
            return ['bin_id' => $binId, 'result_id' => $resultId, 'restore_days' => 60];
        } catch (ApiException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function restore(int $binId, int $actorId): array
    {
        if ($binId <= 0 || $actorId <= 0) {
            throw new ApiException('شناسه Bin یا کاربر نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT id, record_type, original_id, payload, restore_until
                 FROM exam_bin_records
                 WHERE id = ? AND restored_at IS NULL AND purged_at IS NULL
                 FOR UPDATE'
            );
            $stmt->execute([$binId]);
            $bin = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bin) {
                $this->db->rollBack();
                throw new ApiException('مورد فعالی در Bin با این شناسه پیدا نشد.', 404, 'NOT_FOUND');
            }
            if ((string) $bin['record_type'] !== 'result') {
                $this->db->rollBack();
                throw new ApiException('نوع این مورد در این نسخه قابل‌بازیابی نیست.', 409, 'RESTORE_CONFLICT');
            }
            $expiry = strtotime((string) $bin['restore_until']);
            if ($expiry !== false && $expiry < time()) {
                $this->db->rollBack();
                throw new ApiException('مهلت بازیابی این مورد به پایان رسیده است.', 409, 'RESTORE_EXPIRED');
            }

            $payload = json_decode((string) $bin['payload'], true);
            $result = is_array($payload) ? ($payload['result'] ?? null) : null;
            $topics = is_array($payload) ? ($payload['topics'] ?? []) : [];
            if (!is_array($result) || !is_array($topics)) {
                $this->db->rollBack();
                throw new ApiException('snapshot این نتیجه معتبر نیست.', 409, 'RESTORE_CONFLICT');
            }

            $exists = $this->db->prepare('SELECT 1 FROM exam_results WHERE id = ? LIMIT 1');
            $exists->execute([(int) $bin['original_id']]);
            if ($exists->fetchColumn()) {
                $this->db->rollBack();
                throw new ApiException('شناسه نتیجه‌ی اصلی اکنون توسط رکورد دیگری استفاده می‌شود.', 409, 'RESTORE_CONFLICT');
            }

            $columns = [
                'id', 'file_id', 'student_id', 'exam_date', 'subject_id', 'topic_ids_json',
                'exam_session_id', 'exam_event_id', 'exam_session_topic_id', 'subject', 'chapter',
                'total_q', 'correct', 'wrong', 'skipped', 'result_source', 'created_at',
            ];
            $values = [];
            foreach ($columns as $column) {
                $values[] = $column === 'id'
                    ? (int) $bin['original_id']
                    : ($result[$column] ?? null);
            }
            $quotedColumns = implode(', ', $columns);
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $insert = $this->db->prepare("INSERT INTO exam_results ({$quotedColumns}) VALUES ({$placeholders})");
            $insert->execute($values);

            if ($topics !== []) {
                $topicInsert = $this->db->prepare(
                    'INSERT INTO exam_result_topics (exam_result_id, topic_id, position) VALUES (?, ?, ?)'
                );
                foreach ($topics as $topic) {
                    if (!is_array($topic) || (int) ($topic['topic_id'] ?? 0) <= 0) continue;
                    $topicInsert->execute([
                        (int) $bin['original_id'],
                        (int) $topic['topic_id'],
                        max(0, (int) ($topic['position'] ?? 0)),
                    ]);
                }
            }

            $this->db->prepare(
                'UPDATE exam_bin_records SET restored_by = ?, restored_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute([$actorId, $binId]);
            $this->db->commit();
            return ['bin_id' => $binId, 'result_id' => (int) $bin['original_id'], 'restored' => true];
        } catch (ApiException $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw new ApiException('بازیابی انجام نشد؛ داده یا ارتباط وابسته با وضعیت فعلی سازگار نیست.', 409, 'RESTORE_CONFLICT');
        }
    }

    public function purge(int $binId, int $actorId): array
    {
        if ($binId <= 0 || $actorId <= 0) {
            throw new ApiException('شناسه Bin یا کاربر نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        $stmt = $this->db->prepare(
            'UPDATE exam_bin_records
             SET payload = JSON_OBJECT(), purged_by = ?, purged_at = CURRENT_TIMESTAMP
             WHERE id = ? AND restored_at IS NULL AND purged_at IS NULL
               AND restore_until <= CURRENT_TIMESTAMP'
        );
        $stmt->execute([$actorId, $binId]);
        if ($stmt->rowCount() !== 1) {
            throw new ApiException('مورد پیدا نشد، بازیابی شده یا هنوز در دوره نگهداری است.', 409, 'PURGE_NOT_ALLOWED');
        }
        return ['bin_id' => $binId, 'purged' => true];
    }
}
