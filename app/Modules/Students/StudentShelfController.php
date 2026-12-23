<?php

declare(strict_types=1);

namespace App\Modules\Students;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use App\Modules\Exams\ExamSessionRepository;
use App\Modules\Lernito\LernitoPdfArtifactClient;
use App\Modules\Lernito\LernitoShelfArtifactRepository;
use App\Modules\Lernito\QuestionHtmlSanitizer;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Student-facing endpoints for Lernito shelves.
 * Students can only see shelves assigned to them, with content visibility
 * controlled by a configurable time threshold (default 23:00 Asia/Tehran).
 */
final class StudentShelfController
{
    private ?ExamSessionRepository $sessionRepo;
    private ?LernitoShelfArtifactRepository $artifactRepo;
    private ?LernitoPdfArtifactClient $pdfClient;

    public function __construct(
        ?ExamSessionRepository $sessionRepo = null,
        ?LernitoShelfArtifactRepository $artifactRepo = null,
        ?LernitoPdfArtifactClient $pdfClient = null
    ) {
        $this->sessionRepo = $sessionRepo;
        $this->artifactRepo = $artifactRepo;
        $this->pdfClient = $pdfClient;
    }

    /**
     * Get shelves assigned to the authenticated student.
     *
     * All assigned shelves are returned. Content/download remain gated until
     * the configured visibility time, so students can see pending assignments.
     */
    #[OA\Get(
        path: '/api/v1/student/shelves',
        tags: ['StudentShelves'],
        summary: 'List Lernito shelves assigned to the current student',
        operationId: 'studentShelvesList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Assigned shelves', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listShelves(Request $request, Response $response): Response
    {
        try {
            $studentId = StudentScope::studentId($request, null, true);
            $shelves = $this->sessionRepo()->listStudentShelves($studentId);

            // Build response with allowlisted fields only
            $data = array_map([$this, 'formatShelfForStudent'], $shelves);

            return ResponseHelper::json($response, ['shelves' => $data]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * Get shelf content (questions) for the authenticated student.
     *
     * Content is only visible if past the configured visibility hour.
     * Answer keys are NOT included in the response.
     */
    #[OA\Get(
        path: '/api/v1/student/shelves/{id}/content',
        tags: ['StudentShelves'],
        summary: 'Get shelf content (questions) for the current student',
        operationId: 'studentShelvesGetContent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Local shelf ID (numeric)', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Shelf content', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getShelfContent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = StudentScope::studentId($request, null, true);
            $shelfId = (int) ($args['id'] ?? 0);

            if ($shelfId <= 0) {
                throw new ApiException('شناسه شلف نامعتبر است', 422, 'VALIDATION_ERROR');
            }

            // Verify ownership using the authenticated student's ID.
            $shelf = $this->findAssignedShelf($studentId, $shelfId);

            if ($shelf === null) {
                throw new ApiException('شلف برای این دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
            }

            // Check visibility time
            if (!$this->isShelfVisible($shelf)) {
                throw new ApiException('محتوای این شلف هنوز قابل مشاهده نیست', 403, 'SHELF_NOT_VISIBLE_YET');
            }

            // Load shelf records and questions from Lernito sync tables
            $content = $this->loadShelfContent($shelfId);

            // Format response with allowlisted fields (no answer_key)
            $data = $this->formatShelfContentForStudent($content);

            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/student/shelves/{id}/download
     * Stream the already-generated question PDF through the authenticated API.
     */
    #[OA\Get(
        path: '/api/v1/student/shelves/{id}/download',
        tags: ['StudentShelves'],
        summary: 'Download the published question PDF for an assigned shelf',
        operationId: 'studentShelvesDownloadPdf',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'PDF file', content: new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 502, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function downloadQuestionPdf(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $shelfId = (int) ($args['id'] ?? 0);
            if ($shelfId <= 0) {
                throw new ApiException('شناسه شلف نامعتبر است.', 422, 'VALIDATION_ERROR');
            }

            $shelf = $this->findAssignedShelf($studentId, $shelfId);
            if ($shelf === null) {
                throw new ApiException('شلف برای این دانش‌آموز یافت نشد.', 404, 'NOT_FOUND');
            }
            if (!$this->isShelfVisible($shelf)) {
                throw new ApiException('دانلود این شلف هنوز قابل دسترسی نیست.', 403, 'SHELF_NOT_VISIBLE_YET');
            }

            $artifact = $this->artifactRepo()->findCurrentQuestionPdf($shelfId);
            if ($artifact === null) {
                throw new ApiException('PDF فعلی این شلف هنوز توسط ادمین منتشر نشده است.', 404, 'SHELF_PDF_NOT_FOUND');
            }

            $pdf = $this->pdfClient()->download($artifact['artifact_id']);
            $response->getBody()->write($pdf['bytes']);
            return $response
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Length', (string) strlen($pdf['bytes']))
                ->withHeader('Content-Disposition', 'attachment; filename="shelf-' . $shelfId . '.pdf"')
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', 'private, no-store');
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentShelfController] PDF download failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'PDF_DOWNLOAD_FAILED', 'دریافت PDF موقتاً ممکن نیست.', 502);
        }
    }

    private function sessionRepo(): ExamSessionRepository
    {
        return $this->sessionRepo ?? new ExamSessionRepository();
    }

    private function artifactRepo(): LernitoShelfArtifactRepository
    {
        return $this->artifactRepo ?? new LernitoShelfArtifactRepository();
    }

    private function pdfClient(): LernitoPdfArtifactClient
    {
        return $this->pdfClient ?? new LernitoPdfArtifactClient();
    }

    private function findAssignedShelf(int $studentId, int $shelfId): ?array
    {
        foreach ($this->sessionRepo()->listStudentShelves($studentId) as $shelf) {
            if ((int) ($shelf['shelf_id'] ?? 0) === $shelfId) {
                return $shelf;
            }
        }
        return null;
    }

    /**
     * Check if shelf content is visible based on assignment time and configured hour.
     * Default visibility hour: 23:00 Asia/Tehran.
     * Configurable via STUDENT_SHELF_VISIBILITY_HOUR env var (0-23).
     */
    private function isShelfVisible(array $shelf): bool
    {
        $assignedAt = $shelf['assigned_at'] ?? null;
        if (!$assignedAt) {
            return false;
        }

        $visibilityHour = $this->getVisibilityHour();

        // Parse assignment datetime and convert to Asia/Tehran
        $dt = new \DateTime($assignedAt, new \DateTimeZone('UTC'));
        $dt->setTimezone(new \DateTimeZone('Asia/Tehran'));

        // Content becomes visible at the configured hour on the day AFTER assignment
        // (i.e., first 23:00 after assignment)
        $visibilityDate = clone $dt;
        $visibilityDate->setTime($visibilityHour, 0, 0);

        // If assignment was after the visibility hour, visibility is next day
        if ($dt >= $visibilityDate) {
            $visibilityDate->modify('+1 day');
        }

        $now = new \DateTime('now', new \DateTimeZone('Asia/Tehran'));

        return $now >= $visibilityDate;
    }

    private function getVisibilityHour(): int
    {
        $hour = $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] ?? getenv('STUDENT_SHELF_VISIBILITY_HOUR') ?: '23';
        $hour = (int) $hour;
        return max(0, min(23, $hour));
    }

    /**
     * Load shelf content from local sync tables (lernito_shelf_questions + lernito_questions).
     */
    private function loadShelfContent(int $shelfId): array
    {
        $db = \App\Core\Database::getConnection();

        // Get shelf records with question order
        $stmt = $db->prepare(
            'SELECT sq.position, sq.question_lernito_id, sq.doc_type, sq.sub_parts_json
             FROM lernito_shelf_questions sq
             WHERE sq.shelf_id = :shelf_id
             ORDER BY sq.position ASC'
        );
        $stmt->execute([':shelf_id' => $shelfId]);
        $records = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if ($records === []) {
            return [
                'shelf_id' => $shelfId,
                'records'  => [],
                'questions' => [],
            ];
        }

        $questionIds = array_values(array_unique(array_map(
            static fn (array $r): string => (string) $r['question_lernito_id'],
            $records
        )));

        // Fetch question details from lernito_questions
        $placeholders = implode(',', array_fill(0, count($questionIds), '?'));
        $stmt = $db->prepare(
            "SELECT q.lernito_id, q.question_type, q.is_multipart, q.is_descriptive,
                    q.question_html, q.choices_json, q.sub_questions_json,
                    q.topics_json, q.primary_lesson, q.primary_chapter,
                    q.primary_subject, q.primary_grade, q.primary_group, q.primary_segment
             FROM lernito_questions q
             WHERE q.lernito_id IN ({$placeholders})"
        );
        $stmt->execute($questionIds);
        $questions = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $questions[(string) $row['lernito_id']] = $row;
        }

        return [
            'shelf_id' => $shelfId,
            'records'  => $records,
            'questions' => $questions,
        ];
    }

    /**
     * Format shelf for student list response (allowlisted fields).
     */
    private function formatShelfForStudent(array $shelf): array
    {
        $assignedAt = $shelf['assigned_at'] ?? null;
        $visibilityDate = null;
        if ($assignedAt) {
            $dt = new \DateTime($assignedAt, new \DateTimeZone('UTC'));
            $dt->setTimezone(new \DateTimeZone('Asia/Tehran'));
            $visibilityHour = $this->getVisibilityHour();
            $visibilityDate = clone $dt;
            $visibilityDate->setTime($visibilityHour, 0, 0);
            if ($dt >= $visibilityDate) {
                $visibilityDate->modify('+1 day');
            }
            $visibilityDate = $visibilityDate->format('Y-m-d H:i:s');
        }

        $visible = $this->isShelfVisible($shelf);
        $effectiveCount = $shelf['effective_question_count'] !== null ? (int) $shelf['effective_question_count'] : null;
        return [
            'shelf_id'                  => (int) $shelf['shelf_id'],
            'lernito_id'                => (string) $shelf['lernito_id'],
            'name'                      => (string) $shelf['name'],
            'color'                     => $shelf['color'],
            'record_count'              => (int) $shelf['record_count'],
            'question_count'            => (int) ($shelf['question_count'] ?? 0),
            'effective_question_count'  => $effectiveCount,
            'assigned_at'               => $assignedAt,
            'visibility_at'             => $visibilityDate,
            'is_visible'                => $visible,
            'has_question_pdf'          => $visible && $this->artifactRepo()->hasCurrentQuestionPdf((int) $shelf['shelf_id']),
            'last_synced_at'            => $shelf['last_synced_at'],
        ];
    }

    /**
     * Format shelf content for student (allowlisted fields, NO answer_key).
     */
    private function formatShelfContentForStudent(array $content): array
    {
        $records = $content['records'] ?? [];
        $questionsMap = $content['questions'] ?? [];

        $formattedRecords = [];
        foreach ($records as $record) {
            $qid = (string) $record['question_lernito_id'];
            $question = $questionsMap[$qid] ?? null;

            $formattedRecords[] = [
                'position'           => (int) $record['position'],
                'question_lernito_id' => $qid,
                'doc_type'           => (string) ($record['doc_type'] ?? 'Question'),
                'sub_parts'          => $record['sub_parts_json'] ? json_decode($record['sub_parts_json'], true) : null,
                'question'           => $question ? $this->formatQuestionForStudent($question) : null,
                'missing'            => $question === null,
            ];
        }

        return [
            'shelf_id' => (int) $content['shelf_id'],
            'records'  => $formattedRecords,
            'count'    => count($formattedRecords),
        ];
    }

    /**
     * Format question for student response (allowlisted fields, NO answer_key).
     */
    private function formatQuestionForStudent(array $question): array
    {
        $choices = $question['choices_json'] ? json_decode($question['choices_json'], true) : null;
        $subQuestions = $question['sub_questions_json'] ? json_decode($question['sub_questions_json'], true) : null;
        $topics = $question['topics_json'] ? json_decode($question['topics_json'], true) : null;

        return [
            'question_type'    => (string) ($question['question_type'] ?? 'unknown'),
            'is_multipart'     => (int) ($question['is_multipart'] ?? 0) === 1,
            'is_descriptive'   => (int) ($question['is_descriptive'] ?? 0) === 1,
            'question_html'    => QuestionHtmlSanitizer::sanitizeHtml(isset($question['question_html']) ? (string) $question['question_html'] : ''),
            'choices'          => QuestionHtmlSanitizer::sanitizeChoices(is_array($choices) ? $choices : null),
            'sub_questions'    => QuestionHtmlSanitizer::sanitizeSubQuestions(is_array($subQuestions) ? $subQuestions : null),
            'topics'           => $topics,
            'primary_lesson'   => $question['primary_lesson'],
            'primary_chapter'  => $question['primary_chapter'],
            'primary_subject'  => $question['primary_subject'],
            'primary_grade'    => $question['primary_grade'],
            'primary_group'    => $question['primary_group'],
            'primary_segment'  => $question['primary_segment'],
        ];
    }
}
