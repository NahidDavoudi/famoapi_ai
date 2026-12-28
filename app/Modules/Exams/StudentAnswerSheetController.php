<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use App\Modules\Lernito\QuestionHtmlSanitizer;
use OpenApi\Attributes as OA;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Read-only, ownership-scoped answer reports for finalized electronic sheets. */
final class StudentAnswerSheetController
{
    private ?PDO $db;
    private ?string $appliedSelectCache = null;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db;
    }

    private function appliedAtSelectSql(): string
    {
        if ($this->appliedSelectCache !== null) {
            return $this->appliedSelectCache;
        }
        try {
            $driver = strtolower((string) $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $cols = $this->db()->query('PRAGMA table_info(exam_answer_sheets)')?->fetchAll(PDO::FETCH_ASSOC) ?? [];
                $names = array_column($cols, 'name');
                if (in_array('applied_at', $names, true)) {
                    return $this->appliedSelectCache = 'eas.applied_at,';
                }
                if (in_array('updated_at', $names, true)) {
                    return $this->appliedSelectCache = 'eas.updated_at AS applied_at,';
                }
                return $this->appliedSelectCache = 'es.created_at AS applied_at,';
            }
            $stmt = $this->db()->query("SHOW COLUMNS FROM exam_answer_sheets LIKE 'applied_at'");
            if ($stmt && $stmt->fetch() !== false) {
                return $this->appliedSelectCache = 'eas.applied_at,';
            }
            return $this->appliedSelectCache = 'eas.updated_at AS applied_at,';
        } catch (\Throwable) {
            return $this->appliedSelectCache = 'es.created_at AS applied_at,';
        }
    }

    /**
     * List finalized electronic answer sheets belonging to the current student.
     * Before the shelf visibility time, only date/name/availability are exposed.
     */
    #[OA\Get(
        path: '/api/v1/student/answer-sheets',
        tags: ['StudentAnswerSheets'],
        summary: 'List the current student’s finalized electronic answer sheets',
        operationId: 'studentAnswerSheetsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Finalized answer sheets', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $appliedSelect = $this->appliedAtSelectSql();
            $stmt = $this->db()->prepare(
                "SELECT es.id, es.exam_date, es.shelf_name_snapshot, es.created_at,
                        {$appliedSelect}
                        COALESCE(ss.assigned_at, es.created_at) AS assigned_at
                 FROM exam_sessions es
                 INNER JOIN exam_answer_sheets eas
                    ON eas.exam_session_id = es.id
                   AND eas.student_id = es.student_id
                   AND eas.status = 'applied'
                 LEFT JOIN student_shelves ss
                    ON ss.student_id = es.student_id AND ss.shelf_id = es.shelf_id
                 WHERE es.student_id = :student_id
                 ORDER BY es.exam_date DESC, es.id DESC"
            );
            $stmt->execute([':student_id' => $studentId]);

            $items = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $appliedAt = $row['applied_at'] !== null ? (string) $row['applied_at'] : null;
                $items[] = [
                    'exam_session_id' => (int) $row['id'],
                    'exam_date' => (string) $row['exam_date'],
                    'shelf_name' => (string) $row['shelf_name_snapshot'],
                    'applied_at' => $appliedAt,
                    'available_at' => $appliedAt ?? (string) ($row['created_at'] ?? ''),
                    'is_available' => true,
                ];
            }

            return ResponseHelper::json($response, ['answer_sheets' => $items]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentAnswerSheetController] list failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'فهرست پاسخ‌برگ‌ها در دسترس نیست.', 500);
        }
    }

    /**
     * Get one finalized report. The SQL query binds the session to the student
     * claim before reading grading_json or any answer keys.
     */
    #[OA\Get(
        path: '/api/v1/student/answer-sheets/{id}',
        tags: ['StudentAnswerSheets'],
        summary: 'Get a finalized per-question answer report for the current student',
        operationId: 'studentAnswerSheetsGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Per-question answer report', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function get(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $sessionId = (int) ($args['id'] ?? 0);
            if ($sessionId <= 0) {
                throw new ApiException('شناسه جلسه آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
            }

            $sheet = $this->findFinalizedSheet($studentId, $sessionId);
            if ($sheet === null) {
                // Do not disclose whether another student's session or sheet exists.
                throw new ApiException('پاسخ‌برگ نهایی برای این آزمون پیدا نشد.', 404, 'NOT_FOUND');
            }

            $grading = $this->decodeJsonArray($sheet['grading_json'] ?? null);
            $perQuestion = is_array($grading['per_question'] ?? null) ? $grading['per_question'] : [];
            $questions = $this->loadQuestionContent($perQuestion);

            $items = [];
            $counts = ['correct' => 0, 'wrong' => 0, 'blank' => 0];
            foreach ($perQuestion as $graded) {
                if (!is_array($graded)) {
                    continue;
                }
                $outcome = (string) ($graded['outcome'] ?? '');
                if (!in_array($outcome, ['correct', 'wrong', 'blank'], true)) {
                    // no_key and excluded are deliberately not student-visible.
                    continue;
                }

                $questionId = (string) ($graded['question_id'] ?? '');
                $question = $questions[$questionId] ?? null;
                $subPartIndex = isset($graded['sub_part_index']) ? (int) $graded['sub_part_index'] : null;
                $unit = $this->resolveUnitContent($question, $subPartIndex);
                if ($unit === null) {
                    continue;
                }

                $choices = $unit['choices'];
                $studentChoice = isset($graded['choice']) ? (int) $graded['choice'] : null;
                $correctChoice = isset($graded['correct']) ? (int) $graded['correct'] : null;
                $items[] = [
                    'position' => (int) ($graded['position'] ?? 0),
                    'parent_position' => (int) ($graded['parent_position'] ?? 0),
                    'sub_part_index' => $subPartIndex,
                    'outcome' => $outcome,
                    'parent_question_html' => $unit['parent_question_html'],
                    'question_html' => $unit['question_html'],
                    'choices' => $choices,
                    'student_choice' => $studentChoice,
                    'student_answer' => $studentChoice !== null ? ($choices[$studentChoice] ?? null) : null,
                    'correct_choice' => $correctChoice,
                    'correct_answer' => $correctChoice !== null ? ($choices[$correctChoice] ?? null) : null,
                    'answer_html' => $unit['answer_html'],
                    'lesson' => isset($graded['lesson']) ? (string) $graded['lesson'] : null,
                    'chapter' => isset($graded['chapter']) ? (string) $graded['chapter'] : null,
                ];
                $counts[$outcome]++;
            }

            return ResponseHelper::json($response, [
                'exam_session_id' => $sessionId,
                'exam_date' => (string) $sheet['exam_date'],
                'shelf_name' => (string) $sheet['shelf_name_snapshot'],
                'applied_at' => $sheet['applied_at'] !== null ? (string) $sheet['applied_at'] : null,
                'status' => 'applied',
                'counts' => $counts,
                'questions' => $items,
            ]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentAnswerSheetController] detail failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'گزارش پاسخ‌برگ در دسترس نیست.', 500);
        }
    }

    private function findFinalizedSheet(int $studentId, int $sessionId): ?array
    {
        $appliedSelect = $this->appliedAtSelectSql();
        $stmt = $this->db()->prepare(
            "SELECT es.id, es.student_id, es.shelf_id, es.exam_date, es.shelf_name_snapshot,
                    es.created_at, COALESCE(ss.assigned_at, es.created_at) AS assigned_at,
                    eas.grading_json, eas.answer_key_snapshot_json, eas.status, {$appliedSelect} es.created_at AS fallback_ts
             FROM exam_sessions es
             INNER JOIN exam_answer_sheets eas
                ON eas.exam_session_id = es.id
               AND eas.student_id = es.student_id
               AND eas.status = 'applied'
             LEFT JOIN student_shelves ss
                ON ss.student_id = es.student_id AND ss.shelf_id = es.shelf_id
             WHERE es.id = :session_id AND es.student_id = :student_id
             LIMIT 1"
        );
        $stmt->execute([':session_id' => $sessionId, ':student_id' => $studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<int, mixed> $perQuestion @return array<string, array<string, mixed>> */
    private function loadQuestionContent(array $perQuestion): array
    {
        $ids = [];
        foreach ($perQuestion as $item) {
            if (is_array($item) && isset($item['question_id'])) {
                $id = trim((string) $item['question_id']);
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
        }
        if ($ids === []) {
            return [];
        }

        $ids = array_keys($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db()->prepare(
            "SELECT lernito_id, question_html, choices_json, sub_questions_json, answer_html, answer_key_json
             FROM lernito_questions WHERE lernito_id IN ({$placeholders})"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(string) $row['lernito_id']] = $row;
        }
        return $map;
    }

    /** @return ?array{parent_question_html: string, question_html: string, choices: array<int, mixed>, answer_html: ?string} */
    private function resolveUnitContent(?array $question, ?int $subPartIndex): ?array
    {
        if (!is_array($question)) {
            return null;
        }
        $parentHtml = QuestionHtmlSanitizer::sanitizeHtml((string) ($question['question_html'] ?? ''));
        $choices = $this->decodeJsonArray($question['choices_json'] ?? null) ?? [];
        $questionHtml = $parentHtml;
        $answerHtmlRaw = is_string($question['answer_html'] ?? null) ? trim((string) $question['answer_html']) : '';

        if ($subPartIndex !== null) {
            $parts = $this->decodeJsonArray($question['sub_questions_json'] ?? null) ?? [];
            $part = $parts[$subPartIndex] ?? null;
            if (!is_array($part)) {
                return null;
            }
            $questionHtml = QuestionHtmlSanitizer::sanitizeHtml((string) ($part['question'] ?? ''));
            $choices = is_array($part['choices'] ?? null) ? $part['choices'] : [];

            $answerKeyData = $this->decodeJsonArray($question['answer_key_json'] ?? null) ?? [];
            $subAnswers = is_array($answerKeyData['sub_questions'] ?? null) ? $answerKeyData['sub_questions'] : [];
            $subAns = is_array($subAnswers[$subPartIndex] ?? null) ? $subAnswers[$subPartIndex] : [];
            $subHtml = isset($subAns['answer_html']) && is_string($subAns['answer_html'])
                ? trim($subAns['answer_html'])
                : (isset($part['answer']) && is_string($part['answer']) ? trim($part['answer']) : '');
            $answerHtmlRaw = $subHtml;
        }

        $answerHtml = $answerHtmlRaw !== ''
            ? QuestionHtmlSanitizer::sanitizeHtml($answerHtmlRaw)
            : null;
        if ($answerHtml !== null && trim($answerHtml) === '') {
            $answerHtml = null;
        }

        return [
            'parent_question_html' => $parentHtml,
            'question_html' => $questionHtml,
            'choices' => array_values(QuestionHtmlSanitizer::sanitizeChoices($choices) ?? []),
            'answer_html' => $answerHtml,
        ];
    }

    /** @return array<int|string, mixed>|null */
    private function decodeJsonArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function availableAt(string $assignedAt): \DateTimeImmutable
    {
        try {
            $assigned = new \DateTimeImmutable($assignedAt, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            $assigned = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
        $tehran = $assigned->setTimezone(new \DateTimeZone('Asia/Tehran'));
        $hour = max(0, min(23, (int) ($_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] ?? getenv('STUDENT_SHELF_VISIBILITY_HOUR') ?: 23)));
        $visible = $tehran->setTime($hour, 0, 0);
        if ($tehran >= $visible) {
            $visible = $visible->modify('+1 day');
        }
        return $visible;
    }

    private function db(): PDO
    {
        return $this->db ?? Database::getConnection();
    }
}
