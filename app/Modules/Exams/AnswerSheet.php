<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\Database;

/**
 * Persistence for raw electronic answer sheets (one row per exam session).
 *
 * Sheets are never deleted — they survive manual re-submission for audit/debugging
 * (result_source column records which path produced the final exam_results rows).
 */
class AnswerSheet
{
    /**
     * @return ?array<string, mixed>
     */
    public static function findBySessionId(int $sessionId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT * FROM exam_answer_sheets WHERE exam_session_id = :sid LIMIT 1'
        );
        $stmt->execute([':sid' => $sessionId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? self::hydrate($row) : null;
    }

    private static ?bool $hasAppliedAtCol = null;

    private static function hasAppliedAtColumn(): bool
    {
        if (self::$hasAppliedAtCol !== null) {
            return self::$hasAppliedAtCol;
        }
        try {
            $db = Database::getConnection();
            $driver = strtolower((string) $db->getAttribute(\PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $cols = $db->query('PRAGMA table_info(exam_answer_sheets)')?->fetchAll(\PDO::FETCH_ASSOC) ?? [];
                return self::$hasAppliedAtCol = in_array('applied_at', array_column($cols, 'name'), true);
            }
            $stmt = $db->query("SHOW COLUMNS FROM exam_answer_sheets LIKE 'applied_at'");
            return self::$hasAppliedAtCol = ($stmt && $stmt->fetch() !== false);
        } catch (\Throwable) {
            return self::$hasAppliedAtCol = false;
        }
    }

    /**
     * Insert or replace the sheet for a session (called inside an open transaction).
     *
     * @param array<string, mixed> $data pre-validated fields
     */
    public static function upsert(int $sessionId, array $data): void
    {
        $db = Database::getConnection();
        $db->prepare(
            'DELETE FROM exam_answer_sheets WHERE exam_session_id = :sid'
        )->execute([':sid' => $sessionId]);

        $status = (string) $data['status'];
        $params = [
            ':exam_session_id'          => $sessionId,
            ':student_id'               => (int) $data['student_id'],
            ':raw_answers_json'         => json_encode($data['raw_answers'], JSON_UNESCAPED_UNICODE),
            ':answer_key_snapshot_json' => json_encode($data['key_snapshot'], JSON_UNESCAPED_UNICODE),
            ':grading_json'             => json_encode($data['grading'], JSON_UNESCAPED_UNICODE),
            ':excluded_units_json'      => json_encode($data['excluded_units'] ?? [], JSON_UNESCAPED_UNICODE),
            ':warnings_json'            => json_encode($data['warnings'], JSON_UNESCAPED_UNICODE),
            ':question_count'           => (int) $data['question_count'],
            ':correct_count'            => (int) $data['correct_count'],
            ':wrong_count'              => (int) $data['wrong_count'],
            ':blank_count'              => (int) $data['blank_count'],
            ':no_key_count'             => (int) $data['no_key_count'],
            ':status'                   => $status,
        ];

        if (self::hasAppliedAtColumn()) {
            $appliedAt = $status === 'applied'
                ? (isset($data['applied_at']) && is_string($data['applied_at']) ? $data['applied_at'] : gmdate('Y-m-d H:i:s'))
                : null;
            $params[':applied_at'] = $appliedAt;
            $db->prepare(
                'INSERT INTO exam_answer_sheets
                    (exam_session_id, student_id, raw_answers_json, answer_key_snapshot_json, grading_json,
                     excluded_units_json, warnings_json, question_count, correct_count, wrong_count, blank_count, no_key_count, status, applied_at)
                 VALUES
                    (:exam_session_id, :student_id, :raw_answers_json, :answer_key_snapshot_json, :grading_json,
                     :excluded_units_json, :warnings_json, :question_count, :correct_count, :wrong_count, :blank_count, :no_key_count, :status, :applied_at)'
            )->execute($params);
            return;
        }

        $db->prepare(
            'INSERT INTO exam_answer_sheets
                (exam_session_id, student_id, raw_answers_json, answer_key_snapshot_json, grading_json,
                 excluded_units_json, warnings_json, question_count, correct_count, wrong_count, blank_count, no_key_count, status)
             VALUES
                (:exam_session_id, :student_id, :raw_answers_json, :answer_key_snapshot_json, :grading_json,
                 :excluded_units_json, :warnings_json, :question_count, :correct_count, :wrong_count, :blank_count, :no_key_count, :status)'
        )->execute($params);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array
    {
        $decode = static function ($v) {
            if (is_string($v)) {
                $decoded = json_decode($v, true);
                return is_array($decoded) ? $decoded : null;
            }
            return is_array($v) ? $v : null;
        };

        return [
            'id'                       => (int) $row['id'],
            'exam_session_id'          => (int) $row['exam_session_id'],
            'student_id'               => (int) $row['student_id'],
            'raw_answers'              => $decode($row['raw_answers_json']),
            'answer_key_snapshot'      => $decode($row['answer_key_snapshot_json']),
            'grading'                  => $decode($row['grading_json']),
            'excluded_units'           => $decode($row['excluded_units_json'] ?? null) ?? [],
            'warnings'                 => $decode($row['warnings_json']),
            'question_count'           => (int) $row['question_count'],
            'correct_count'            => (int) $row['correct_count'],
            'wrong_count'              => (int) $row['wrong_count'],
            'blank_count'              => (int) $row['blank_count'],
            'no_key_count'             => (int) $row['no_key_count'],
            'status'                   => (string) $row['status'],
            'created_at'               => (string) $row['created_at'],
            'updated_at'               => (string) $row['updated_at'],
        ];
    }
}
