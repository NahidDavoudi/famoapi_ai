<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\Database;
use PDO;

final class ExamEventRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /** @return array<int, array<string, mixed>> */
    public function listByDate(string $date): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, exam_date, title, status, created_by, created_at, updated_at
             FROM exam_events
             WHERE exam_date = ?
             ORDER BY id ASC'
        );
        $stmt->execute([$date]);
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($events === []) {
            return [];
        }

        $eventIds = array_map(static fn(array $event): int => (int) $event['id'], $events);
        $placeholders = implode(',', array_fill(0, count($eventIds), '?'));
        $participantsStmt = $this->db->prepare(
            "SELECT ees.id AS participant_id, ees.event_id, ees.student_id, s.name AS student_name,
                    s.grade, s.field, ees.status AS attendance_status, ees.started_at, ees.started_by,
                    ees.ended_at, ees.ended_by
             FROM exam_event_students ees
             INNER JOIN students s ON s.id = ees.student_id
             WHERE ees.event_id IN ({$placeholders})
             ORDER BY s.field, s.grade, s.name COLLATE utf8mb4_persian_ci, s.id"
        );
        $participantsStmt->execute($eventIds);
        $byEvent = [];
        foreach ($participantsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $eventId = (int) $row['event_id'];
            $byEvent[$eventId][] = [
                'participant_id' => (int) $row['participant_id'],
                'student_id' => (int) $row['student_id'],
                'student_name' => (string) $row['student_name'],
                'grade' => $row['grade'] !== null ? (int) $row['grade'] : null,
                'field' => $row['field'] !== null ? (string) $row['field'] : null,
                'status' => (string) $row['attendance_status'],
                'started_at' => $row['started_at'] !== null ? (string) $row['started_at'] : null,
                'started_by' => $row['started_by'] !== null ? (int) $row['started_by'] : null,
                'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
                'ended_by' => $row['ended_by'] !== null ? (int) $row['ended_by'] : null,
            ];
        }

        return array_map(static function (array $event) use ($byEvent): array {
            $eventId = (int) $event['id'];
            return [
                'id' => $eventId,
                'exam_date' => (string) $event['exam_date'],
                'title' => (string) $event['title'],
                'status' => (string) $event['status'],
                'created_by' => $event['created_by'] !== null ? (int) $event['created_by'] : null,
                'created_at' => $event['created_at'] !== null ? (string) $event['created_at'] : null,
                'updated_at' => $event['updated_at'] !== null ? (string) $event['updated_at'] : null,
                'participants' => $byEvent[$eventId] ?? [],
            ];
        }, $events);
    }

    /** @param int[] $studentIds */
    public function create(string $date, string $title, array $studentIds, ?int $actorId): array
    {
        $studentIds = array_values(array_unique(array_map('intval', $studentIds)));
        if ($studentIds === []) {
            throw new \InvalidArgumentException('حداقل یک دانش‌آموز باید به آزمون اضافه شود.');
        }

        $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
        $studentsStmt = $this->db->prepare("SELECT id FROM students WHERE id IN ({$placeholders})");
        $studentsStmt->execute($studentIds);
        $found = array_map('intval', $studentsStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        sort($found);
        $expected = $studentIds;
        sort($expected);
        if ($found !== $expected) {
            throw new \DomainException('یک یا چند دانش‌آموز پیدا نشدند.');
        }

        $this->db->beginTransaction();
        try {
            $eventStmt = $this->db->prepare(
                'INSERT INTO exam_events (exam_date, title, created_by) VALUES (:exam_date, :title, :created_by)'
            );
            $eventStmt->execute([
                'exam_date' => $date,
                'title' => $title,
                'created_by' => $actorId,
            ]);
            $eventId = (int) $this->db->lastInsertId();

            $participantStmt = $this->db->prepare(
                'INSERT INTO exam_event_students (event_id, student_id) VALUES (:event_id, :student_id)'
            );
            foreach ($studentIds as $studentId) {
                $participantStmt->execute(['event_id' => $eventId, 'student_id' => $studentId]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $this->find($eventId) ?? throw new \RuntimeException('رویداد آزمون پس از ساخت پیدا نشد.');
    }

    public function find(int $eventId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, exam_date, title, status, created_by, created_at, updated_at
             FROM exam_events WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$eventId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) {
            return null;
        }
        $events = $this->listByDate((string) $event['exam_date']);
        foreach ($events as $candidate) {
            if ((int) $candidate['id'] === $eventId) {
                return $candidate;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public function setParticipantTime(int $eventId, int $studentId, string $phase, int $actorId): ?array
    {
        $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->db->beginTransaction();
        try {
            $sql = 'SELECT id, status, started_at, started_by, ended_at, ended_by
                    FROM exam_event_students WHERE event_id = ? AND student_id = ? LIMIT 1';
            if ($driver === 'mysql') {
                $sql .= ' FOR UPDATE';
            }
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$eventId, $studentId]);
            $participant = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$participant) {
                $this->db->rollBack();
                return null;
            }

            if ($phase === 'start') {
                if ($participant['started_at'] !== null) {
                    if ($participant['ended_at'] !== null) {
                        throw new \DomainException('آزمون این دانش‌آموز قبلاً به پایان رسیده است.');
                    }
                    $this->db->commit();
                    return $this->participantSnapshot($participant);
                }
                $update = $this->db->prepare(
                    "UPDATE exam_event_students
                     SET started_at = CURRENT_TIMESTAMP, started_by = ?, status = 'in_progress'
                     WHERE id = ? AND started_at IS NULL"
                );
                $update->execute([$actorId, (int) $participant['id']]);
                $this->db->prepare(
                    "UPDATE exam_events SET status = 'in_progress' WHERE id = ? AND status = 'scheduled'"
                )->execute([$eventId]);
            } else {
                if ($participant['started_at'] === null) {
                    throw new \DomainException('ابتدا باید ورود به آزمون ثبت شود.');
                }
                if ($participant['ended_at'] !== null) {
                    $this->db->commit();
                    return $this->participantSnapshot($participant);
                }
                $update = $this->db->prepare(
                    "UPDATE exam_event_students
                     SET ended_at = CURRENT_TIMESTAMP, ended_by = ?, status = 'completed'
                     WHERE id = ? AND ended_at IS NULL"
                );
                $update->execute([$actorId, (int) $participant['id']]);
                $remaining = $this->db->prepare(
                    "SELECT COUNT(*) FROM exam_event_students WHERE event_id = ? AND status <> 'completed'"
                );
                $remaining->execute([$eventId]);
                if ((int) $remaining->fetchColumn() === 0) {
                    $this->db->prepare(
                        "UPDATE exam_events SET status = 'completed' WHERE id = ? AND status = 'in_progress'"
                    )->execute([$eventId]);
                }
            }

            $fetch = $this->db->prepare(
                'SELECT id, status, started_at, started_by, ended_at, ended_by
                 FROM exam_event_students WHERE id = ? LIMIT 1'
            );
            $fetch->execute([(int) $participant['id']]);
            $updated = $fetch->fetch(PDO::FETCH_ASSOC) ?: $participant;
            $this->db->commit();
            return $this->participantSnapshot($updated);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function participantSnapshot(array $row): array
    {
        return [
            'participant_id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'started_at' => $row['started_at'] !== null ? (string) $row['started_at'] : null,
            'started_by' => $row['started_by'] !== null ? (int) $row['started_by'] : null,
            'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
            'ended_by' => $row['ended_by'] !== null ? (int) $row['ended_by'] : null,
        ];
    }
}
