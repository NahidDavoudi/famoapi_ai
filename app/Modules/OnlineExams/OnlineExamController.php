<?php

declare(strict_types=1);

namespace App\Modules\OnlineExams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

final class OnlineExamController
{
    private ?OnlineExamService $service;

    public function __construct(?OnlineExamService $service = null)
    {
        $this->service = $service;
    }

    private function service(): OnlineExamService
    {
        return $this->service ??= new OnlineExamService();
    }

    private function actorUserId(Request $request): ?int
    {
        $user = $request->getAttribute('user');
        if (!is_object($user)) {
            return null;
        }
        if (isset($user->sub) && is_numeric($user->sub)) {
            return (int) $user->sub;
        }
        if (isset($user->id) && is_numeric($user->id)) {
            return (int) $user->id;
        }
        return null;
    }

    // ── Admin endpoints ──────────────────────────────────────────────────────

    #[OA\Get(
        path: '/api/v1/online-exams',
        tags: ['OnlineExams'],
        summary: 'List online exams (admin)',
        operationId: 'onlineExamsListAdmin',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'All online exams with assignment/submission counts in data.exams', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function listAdmin(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, ['exams' => $this->service()->listForAdmin()]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::listAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'دریافت فهرست آزمون‌های آنلاین ناموفق بود.', 500);
        }
    }

    #[OA\Get(
        path: '/api/v1/online-exams/{id}',
        tags: ['OnlineExams'],
        summary: 'Get an online exam with participants (admin)',
        operationId: 'onlineExamsGetAdmin',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Online exam (admin view) with participants and counts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function getAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->getForAdmin((int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/online-exams',
        tags: ['OnlineExams'],
        summary: 'Create an online exam (admin)',
        description: 'Creates a Lernito-shelf exam (interactive and/or answer sheet) or an uploaded-PDF exam (answer sheet). Answers stay hidden from students until manually released.',
        operationId: 'onlineExamsCreateAdmin',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            description: 'Multipart form when uploading PDFs; a JSON body is accepted for Lernito-shelf exams without files.',
            content: [
                new OA\MediaType(
                    mediaType: 'multipart/form-data',
                    schema: new OA\Schema(
                        required: ['title', 'source_type'],
                        properties: [
                            new OA\Property(property: 'title', type: 'string', maxLength: 180, description: 'Exam title (required).'),
                            new OA\Property(property: 'exam_date', type: 'string', format: 'date', nullable: true, description: 'Tehran date (YYYY-MM-DD); defaults to today.'),
                            new OA\Property(property: 'source_type', type: 'string', enum: ['lernito_shelf', 'uploaded_pdf'], description: 'Required. Lernito shelf or uploaded PDF booklet.'),
                            new OA\Property(property: 'allowed_mode', type: 'string', enum: ['interactive', 'answer_sheet', 'both'], nullable: true, description: 'Defaults to both for Lernito shelves; uploaded PDFs are forced to answer_sheet.'),
                            new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 1, maximum: 600, nullable: true),
                            new OA\Property(property: 'shelf_id', type: 'integer', nullable: true, description: 'Required when source_type is lernito_shelf.'),
                            new OA\Property(property: 'question_pdf', type: 'string', format: 'binary', nullable: true, description: 'Required when source_type is uploaded_pdf.'),
                            new OA\Property(property: 'answer_pdf', type: 'string', format: 'binary', nullable: true, description: 'Optional descriptive answer-key PDF (uploaded_pdf only); hidden until answers are released.'),
                            new OA\Property(property: 'question_count', type: 'integer', minimum: 1, maximum: 300, nullable: true, description: 'Required for uploaded_pdf.'),
                            new OA\Property(property: 'choice_count', type: 'integer', minimum: 2, maximum: 6, nullable: true, description: 'Choices per question; defaults to 4 and is clamped to 2-6.'),
                            new OA\Property(property: 'answer_key', type: 'string', nullable: true, description: 'JSON string (or array in a JSON body): 1-based question position to 0-based correct choice index or null. Alias: answer_key_json.'),
                            new OA\Property(property: 'sections', type: 'string', nullable: true, description: 'JSON string (or array in a JSON body) of lesson ranges: [{subject, chapter?, start_position, end_position}]. Alias: sections_json.'),
                            new OA\Property(property: 'student_ids', type: 'string', nullable: true, description: 'Student IDs to assign: JSON array string, comma-separated string, or array in a JSON body.'),
                        ]
                    )
                ),
                new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        required: ['title', 'source_type'],
                        properties: [
                            new OA\Property(property: 'title', type: 'string', maxLength: 180, description: 'Exam title (required).'),
                            new OA\Property(property: 'exam_date', type: 'string', format: 'date', nullable: true, description: 'Tehran date (YYYY-MM-DD); defaults to today.'),
                            new OA\Property(property: 'source_type', type: 'string', enum: ['lernito_shelf', 'uploaded_pdf'], description: 'Required. Lernito shelf or uploaded PDF booklet.'),
                            new OA\Property(property: 'allowed_mode', type: 'string', enum: ['interactive', 'answer_sheet', 'both'], nullable: true, description: 'Defaults to both for Lernito shelves; uploaded PDFs are forced to answer_sheet.'),
                            new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 1, maximum: 600, nullable: true),
                            new OA\Property(property: 'shelf_id', type: 'integer', nullable: true, description: 'Required when source_type is lernito_shelf.'),
                            new OA\Property(property: 'question_pdf', type: 'string', format: 'binary', nullable: true, description: 'Required when source_type is uploaded_pdf.'),
                            new OA\Property(property: 'answer_pdf', type: 'string', format: 'binary', nullable: true, description: 'Optional descriptive answer-key PDF (uploaded_pdf only); hidden until answers are released.'),
                            new OA\Property(property: 'question_count', type: 'integer', minimum: 1, maximum: 300, nullable: true, description: 'Required for uploaded_pdf.'),
                            new OA\Property(property: 'choice_count', type: 'integer', minimum: 2, maximum: 6, nullable: true, description: 'Choices per question; defaults to 4 and is clamped to 2-6.'),
                            new OA\Property(property: 'answer_key', type: 'string', nullable: true, description: 'JSON string (or array in a JSON body): 1-based question position to 0-based correct choice index or null. Alias: answer_key_json.'),
                            new OA\Property(property: 'sections', type: 'string', nullable: true, description: 'JSON string (or array in a JSON body) of lesson ranges: [{subject, chapter?, start_position, end_position}]. Alias: sections_json.'),
                            new OA\Property(property: 'student_ids', type: 'string', nullable: true, description: 'Student IDs to assign: JSON array string, comma-separated string, or array in a JSON body.'),
                        ]
                    )
                ),
            ]
        ),
        responses: [
            new OA\Response(response: 201, description: 'Created online exam (admin view, including participants)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function createAdmin(Request $request, Response $response): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $files = $request->getUploadedFiles();
            $created = $this->service()->createExam($body, $files, $this->actorUserId($request));
            return ResponseHelper::json($response, $created, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::createAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'ایجاد آزمون آنلاین ناموفق بود.', 500);
        }
    }

    #[OA\Put(
        path: '/api/v1/online-exams/{id}',
        tags: ['OnlineExams'],
        summary: 'Update an online exam (admin)',
        operationId: 'onlineExamsUpdateAdmin',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            description: 'Partial update; only supplied fields change. Multipart form when replacing PDFs (POST is the multipart-friendly alias of PUT), otherwise JSON is accepted.',
            content: [
                new OA\MediaType(
                    mediaType: 'multipart/form-data',
                    schema: new OA\Schema(properties: [
                            new OA\Property(property: 'title', type: 'string', maxLength: 180, nullable: true),
                            new OA\Property(property: 'exam_date', type: 'string', format: 'date', nullable: true),
                            new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 1, maximum: 600, nullable: true, description: 'Null or empty clears the duration.'),
                            new OA\Property(property: 'allowed_mode', type: 'string', enum: ['interactive', 'answer_sheet', 'both'], nullable: true, description: 'Only applied to lernito_shelf exams.'),
                            new OA\Property(property: 'question_count', type: 'integer', minimum: 1, maximum: 300, nullable: true, description: 'Uploaded-PDF exams only.'),
                            new OA\Property(property: 'choice_count', type: 'integer', minimum: 2, maximum: 6, nullable: true, description: 'Uploaded-PDF exams only; clamped to 2-6.'),
                            new OA\Property(property: 'answer_key', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array): 1-based position to 0-based correct choice or null. Alias: answer_key_json.'),
                            new OA\Property(property: 'sections', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array) of lesson ranges. Alias: sections_json.'),
                            new OA\Property(property: 'question_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement question booklet PDF (uploaded_pdf only).'),
                            new OA\Property(property: 'answer_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement answer-key PDF (uploaded_pdf only).'),
                    ])
                ),
                new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(properties: [
                            new OA\Property(property: 'title', type: 'string', maxLength: 180, nullable: true),
                            new OA\Property(property: 'exam_date', type: 'string', format: 'date', nullable: true),
                            new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 1, maximum: 600, nullable: true, description: 'Null or empty clears the duration.'),
                            new OA\Property(property: 'allowed_mode', type: 'string', enum: ['interactive', 'answer_sheet', 'both'], nullable: true, description: 'Only applied to lernito_shelf exams.'),
                            new OA\Property(property: 'question_count', type: 'integer', minimum: 1, maximum: 300, nullable: true, description: 'Uploaded-PDF exams only.'),
                            new OA\Property(property: 'choice_count', type: 'integer', minimum: 2, maximum: 6, nullable: true, description: 'Uploaded-PDF exams only; clamped to 2-6.'),
                            new OA\Property(property: 'answer_key', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array): 1-based position to 0-based correct choice or null. Alias: answer_key_json.'),
                            new OA\Property(property: 'sections', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array) of lesson ranges. Alias: sections_json.'),
                            new OA\Property(property: 'question_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement question booklet PDF (uploaded_pdf only).'),
                            new OA\Property(property: 'answer_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement answer-key PDF (uploaded_pdf only).'),
                    ])
                ),
            ]
        ),
        responses: [
            new OA\Response(response: 200, description: 'Updated online exam (admin view)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/online-exams/{id}',
        tags: ['OnlineExams'],
        summary: 'Update an online exam via POST (admin, multipart-friendly alias)',
        operationId: 'onlineExamsUpdateAdminPost',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            description: 'Partial update; only supplied fields change. Multipart form when replacing PDFs (POST is the multipart-friendly alias of PUT), otherwise JSON is accepted.',
            content: [
                new OA\MediaType(
                    mediaType: 'multipart/form-data',
                    schema: new OA\Schema(properties: [
                            new OA\Property(property: 'title', type: 'string', maxLength: 180, nullable: true),
                            new OA\Property(property: 'exam_date', type: 'string', format: 'date', nullable: true),
                            new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 1, maximum: 600, nullable: true, description: 'Null or empty clears the duration.'),
                            new OA\Property(property: 'allowed_mode', type: 'string', enum: ['interactive', 'answer_sheet', 'both'], nullable: true, description: 'Only applied to lernito_shelf exams.'),
                            new OA\Property(property: 'question_count', type: 'integer', minimum: 1, maximum: 300, nullable: true, description: 'Uploaded-PDF exams only.'),
                            new OA\Property(property: 'choice_count', type: 'integer', minimum: 2, maximum: 6, nullable: true, description: 'Uploaded-PDF exams only; clamped to 2-6.'),
                            new OA\Property(property: 'answer_key', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array): 1-based position to 0-based correct choice or null. Alias: answer_key_json.'),
                            new OA\Property(property: 'sections', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array) of lesson ranges. Alias: sections_json.'),
                            new OA\Property(property: 'question_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement question booklet PDF (uploaded_pdf only).'),
                            new OA\Property(property: 'answer_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement answer-key PDF (uploaded_pdf only).'),
                    ])
                ),
                new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(properties: [
                            new OA\Property(property: 'title', type: 'string', maxLength: 180, nullable: true),
                            new OA\Property(property: 'exam_date', type: 'string', format: 'date', nullable: true),
                            new OA\Property(property: 'duration_minutes', type: 'integer', minimum: 1, maximum: 600, nullable: true, description: 'Null or empty clears the duration.'),
                            new OA\Property(property: 'allowed_mode', type: 'string', enum: ['interactive', 'answer_sheet', 'both'], nullable: true, description: 'Only applied to lernito_shelf exams.'),
                            new OA\Property(property: 'question_count', type: 'integer', minimum: 1, maximum: 300, nullable: true, description: 'Uploaded-PDF exams only.'),
                            new OA\Property(property: 'choice_count', type: 'integer', minimum: 2, maximum: 6, nullable: true, description: 'Uploaded-PDF exams only; clamped to 2-6.'),
                            new OA\Property(property: 'answer_key', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array): 1-based position to 0-based correct choice or null. Alias: answer_key_json.'),
                            new OA\Property(property: 'sections', type: 'string', nullable: true, description: 'Uploaded-PDF exams only. JSON string (or array) of lesson ranges. Alias: sections_json.'),
                            new OA\Property(property: 'question_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement question booklet PDF (uploaded_pdf only).'),
                            new OA\Property(property: 'answer_pdf', type: 'string', format: 'binary', nullable: true, description: 'Replacement answer-key PDF (uploaded_pdf only).'),
                    ])
                ),
            ]
        ),
        responses: [
            new OA\Response(response: 200, description: 'Updated online exam (admin view)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function updateAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $files = $request->getUploadedFiles();
            $updated = $this->service()->updateExam((int) ($args['id'] ?? 0), $body, $files);
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::updateAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'ویرایش آزمون آنلاین ناموفق بود.', 500);
        }
    }

    #[OA\Patch(
        path: '/api/v1/online-exams/{id}/release',
        tags: ['OnlineExams'],
        summary: 'Release or hide exam answers (admin)',
        operationId: 'onlineExamsToggleRelease',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['answers_released'], properties: [
                    new OA\Property(property: 'answers_released', type: 'boolean', description: 'True releases answer keys/review and the answer PDF to submitted students; false or omitted hides them again.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Updated online exam (admin view)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function toggleRelease(Request $request, Response $response, array $args): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $released = !empty($body['answers_released']);
            $updated = $this->service()->setAnswersReleased((int) ($args['id'] ?? 0), $released, $this->actorUserId($request));
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/online-exams/{id}/students',
        tags: ['OnlineExams'],
        summary: 'Assign students to an online exam (admin)',
        operationId: 'onlineExamsAssignStudents',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_ids'], properties: [
                    new OA\Property(property: 'student_ids', type: 'array', description: 'Student IDs to assign (at least one). A JSON-array or comma-separated string is also accepted.', items: new OA\Items(type: 'integer', minimum: 1)),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Updated online exam (admin view) with participants', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function assignStudents(Request $request, Response $response, array $args): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $ids = $body['student_ids'] ?? [];
            $updated = $this->service()->assignStudents((int) ($args['id'] ?? 0), is_array($ids) ? $ids : [], $this->actorUserId($request));
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Delete(
        path: '/api/v1/online-exams/{id}/students/{studentId}',
        tags: ['OnlineExams'],
        summary: 'Remove a student assignment from an online exam (admin)',
        operationId: 'onlineExamsRemoveStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'studentId', in: 'path', required: true, description: 'Student ID to unassign.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Updated online exam (admin view) with participants', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function removeStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $updated = $this->service()->removeStudent((int) ($args['id'] ?? 0), (int) ($args['studentId'] ?? 0));
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Delete(
        path: '/api/v1/online-exams/{id}',
        tags: ['OnlineExams'],
        summary: 'Delete an online exam (admin)',
        operationId: 'onlineExamsDeleteAdmin',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Deleted flag (data.deleted = true)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function deleteAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service()->deleteExam((int) ($args['id'] ?? 0));
            return ResponseHelper::json($response, ['deleted' => true]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/online-exams/{id}/pdf/{kind}',
        tags: ['OnlineExams'],
        summary: 'Download exam question/answer PDF (admin)',
        operationId: 'onlineExamsDownloadPdfAdmin',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'kind', in: 'path', required: true, description: 'Which PDF to download.', schema: new OA\Schema(type: 'string', enum: ['question', 'answer'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'PDF file download (application/pdf attachment).', content: new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function downloadPdfAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            $pdf = $this->service()->downloadPdf((int) ($args['id'] ?? 0), (string) ($args['kind'] ?? 'question'), null);
            return $this->streamPdf($response, $pdf['bytes'], $pdf['file_name']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::downloadPdfAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'PDF_DOWNLOAD_FAILED', 'دریافت PDF موقتاً ممکن نیست.', 502);
        }
    }

    // ── Student endpoints ────────────────────────────────────────────────────

    #[OA\Get(
        path: '/api/v1/student/online-exams',
        tags: ['OnlineExams'],
        summary: 'List online exams assigned to the current student',
        operationId: 'onlineExamsListStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Assigned online exams in data.exams, with status and result summary after submission', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function listStudent(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, ['exams' => $this->service()->listForStudent($studentId)]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::listStudent] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'فهرست آزمون‌های آنلاین در دسترس نیست.', 500);
        }
    }

    #[OA\Get(
        path: '/api/v1/student/online-exams/{id}',
        tags: ['OnlineExams'],
        summary: 'Get an assigned online exam (student)',
        operationId: 'onlineExamsGetStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam detail for the student: question metadata, saved answers/flags, result, and review only after answers are released', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function getStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, $this->service()->getForStudent($studentId, (int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/student/online-exams/{id}/start',
        tags: ['OnlineExams'],
        summary: 'Start (or resume) an online exam (student)',
        operationId: 'onlineExamsStartStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'mode', type: 'string', enum: ['interactive', 'answer_sheet'], nullable: true, description: 'Requested mode; must be allowed for this exam. Defaults to the previously selected mode, or interactive when both are allowed.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Exam detail for the student (same shape as GET student exam); already-submitted exams are returned unchanged', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function startStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $mode = isset($body['mode']) ? (string) $body['mode'] : null;
            return ResponseHelper::json($response, $this->service()->startForStudent($studentId, (int) ($args['id'] ?? 0), $mode));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/student/online-exams/{id}/questions',
        tags: ['OnlineExams'],
        summary: 'Get interactive questions for a Lernito online exam (student)',
        operationId: 'onlineExamsQuestionsStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Sanitized question/choice HTML without answer keys (exam_id, title, questions)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function questionsStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, $this->service()->getInteractiveQuestions($studentId, (int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Put(
        path: '/api/v1/student/online-exams/{id}/answers',
        tags: ['OnlineExams'],
        summary: 'Autosave draft answers (student)',
        operationId: 'onlineExamsSaveDraftStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'answers', type: 'object', nullable: true, description: 'Map of 1-based question position (as string key) to 0-based selected choice index or null for blank.', additionalProperties: new OA\Schema(type: 'integer', nullable: true, minimum: 0, maximum: 5)),
                    new OA\Property(property: 'flagged', type: 'array', nullable: true, description: 'Flagged 1-based question positions.', items: new OA\Items(type: 'integer', minimum: 1)),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Draft saved: saved_at, answered_count and remaining_seconds', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, ref: '#/components/responses/Conflict'),
        ]
    )]
    public function saveDraftStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $answers = is_array($body['answers'] ?? null) ? $body['answers'] : [];
            $flagged = is_array($body['flagged'] ?? null) ? $body['flagged'] : [];
            return ResponseHelper::json($response, $this->service()->saveDraft($studentId, (int) ($args['id'] ?? 0), $answers, $flagged));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/student/online-exams/{id}/submit',
        tags: ['OnlineExams'],
        summary: 'Submit and grade an online exam (student)',
        operationId: 'onlineExamsSubmitStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            description: 'Answers/flags are optional: when omitted, the saved draft is graded. Re-submitting an already-submitted exam returns its current detail unchanged.',
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'answers', type: 'object', nullable: true, description: 'Map of 1-based question position (as string key) to 0-based selected choice index or null for blank.', additionalProperties: new OA\Schema(type: 'integer', nullable: true, minimum: 0, maximum: 5)),
                    new OA\Property(property: 'flagged', type: 'array', nullable: true, description: 'Flagged 1-based question positions.', items: new OA\Items(type: 'integer', minimum: 1)),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Exam detail for the student with graded result; per-question review only after answers are released', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function submitStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $answers = array_key_exists('answers', $body) && is_array($body['answers']) ? $body['answers'] : null;
            $flagged = array_key_exists('flagged', $body) && is_array($body['flagged']) ? $body['flagged'] : null;
            return ResponseHelper::json($response, $this->service()->submitForStudent($studentId, (int) ($args['id'] ?? 0), $answers, $flagged));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::submitStudent] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'ثبت نهایی آزمون ناموفق بود.', 500);
        }
    }

    #[OA\Get(
        path: '/api/v1/student/online-exams/{id}/pdf/{kind}',
        tags: ['OnlineExams'],
        summary: 'Download exam question/answer PDF (student)',
        description: 'The answer PDF is available only after an admin manually releases answers.',
        operationId: 'onlineExamsDownloadPdfStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Online exam ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'kind', in: 'path', required: true, description: 'Which PDF to download.', schema: new OA\Schema(type: 'string', enum: ['question', 'answer'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'PDF file download (application/pdf attachment).', content: new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 502, ref: '#/components/responses/ServiceUnavailable'),
        ]
    )]
    public function downloadPdfStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $pdf = $this->service()->downloadPdf((int) ($args['id'] ?? 0), (string) ($args['kind'] ?? 'question'), $studentId);
            return $this->streamPdf($response, $pdf['bytes'], $pdf['file_name']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::downloadPdfStudent] ' . $e->getMessage());
            return ResponseHelper::error($response, 'PDF_DOWNLOAD_FAILED', 'دریافت PDF موقتاً ممکن نیست.', 502);
        }
    }

    private function streamPdf(Response $response, string $bytes, string $fileName): Response
    {
        $clean = str_replace(["\r", "\n", '"'], '', basename($fileName !== '' ? $fileName : 'exam.pdf'));
        $ascii = trim((string) preg_replace('/[^\x20-\x7E]/', '_', $clean));
        if ($ascii === '' || $ascii === '_.pdf') {
            $ascii = 'exam.pdf';
        }
        $response->getBody()->write($bytes);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($clean))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
