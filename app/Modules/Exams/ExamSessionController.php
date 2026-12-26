<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * HTTP endpoints for Lernito shelf browsing, student-shelf assignment, and Exam Sessions (Phase 2).
 */
final class ExamSessionController
{
    private ?ExamSessionService $service;

    public function __construct(?ExamSessionService $service = null)
    {
        $this->service = $service;
    }

    /**
     * GET /api/v1/admin/lernito/shelves
     */
    #[OA\Get(
        path: '/api/v1/admin/lernito/shelves',
        tags: ['ExamSessions'],
        summary: 'List Lernito shelves',
        operationId: 'examSessionsListShelves',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'account', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'q', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'active_only', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'sort', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Lernito shelves', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listShelves(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 30)));

        $activeOnly = true;
        if (isset($q['active_only']) && in_array(strtolower((string) $q['active_only']), ['0', 'false'], true)) {
            $activeOnly = false;
        }
        $unassignedOnly = isset($q['unassigned_only']) && in_array(strtolower((string) $q['unassigned_only']), ['1', 'true'], true);
        $hasChangesOnly = isset($q['has_changes']) && in_array(strtolower((string) $q['has_changes']), ['1', 'true'], true);

        $result = $this->service()->listShelves([
            'account'         => isset($q['account']) ? (string) $q['account'] : null,
            'q'               => isset($q['q']) ? (string) $q['q'] : null,
            'active_only'     => $activeOnly,
            'unassigned_only' => $unassignedOnly,
            'has_changes'     => $hasChangesOnly,
            'student_id'      => isset($q['student_id']) && ctype_digit((string) $q['student_id']) ? (int) $q['student_id'] : null,
            'sort'            => isset($q['sort']) ? (string) $q['sort'] : 'created_desc',
        ], $page, $perPage);

        return ResponseHelper::paginated($response, ['shelves' => $result['shelves']], $result['pagination']);
    }

    /**
     * GET /api/v1/students/{id}/shelves
     */
    #[OA\Get(
        path: '/api/v1/students/{id}/shelves',
        tags: ['ExamSessions'],
        summary: 'List the Lernito shelves assigned to a student',
        operationId: 'examSessionsListStudentShelves',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Assigned shelves', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listStudentShelves(Request $request, Response $response, array $args): Response
    {
        $studentId = (int) ($args['id'] ?? 0);
        try {
            $shelves = $this->service()->listStudentShelves($studentId);
            return ResponseHelper::json($response, ['shelves' => $shelves]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/students/{id}/shelves
     */
    #[OA\Post(
        path: '/api/v1/students/{id}/shelves',
        tags: ['ExamSessions'],
        summary: 'Assign a Lernito shelf to a student',
        operationId: 'examSessionsAssignStudentShelf',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['shelf_id'],
                properties: [
                    new OA\Property(property: 'shelf_id', type: 'integer'),
                    new OA\Property(property: 'notes', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Shelf assigned', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function assignStudentShelf(Request $request, Response $response, array $args): Response
    {
        $studentId = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $shelfId = isset($body['shelf_id']) && is_numeric($body['shelf_id']) ? (int) $body['shelf_id'] : 0;
        if ($shelfId <= 0) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'فیلد shelf_id الزامی و باید عدد صحیح مثبت باشد.', 422);
        }

        $user = $request->getAttribute('user');
        $actorUserId = isset($user->sub) ? (int) $user->sub : (isset($user->id) ? (int) $user->id : null);
        $notes = isset($body['notes']) && is_string($body['notes']) ? $body['notes'] : null;

        try {
            $shelves = $this->service()->assignStudentShelf($studentId, $shelfId, $actorUserId, $notes);
            return ResponseHelper::json($response, ['shelves' => $shelves], null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * DELETE /api/v1/students/{id}/shelves/{shelfId}
     */
    #[OA\Delete(
        path: '/api/v1/students/{id}/shelves/{shelfId}',
        tags: ['ExamSessions'],
        summary: 'Unassign a Lernito shelf from a student',
        operationId: 'examSessionsUnassignStudentShelf',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'shelfId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Shelf unassigned', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function unassignStudentShelf(Request $request, Response $response, array $args): Response
    {
        $studentId = (int) ($args['id'] ?? 0);
        $shelfId = (int) ($args['shelfId'] ?? 0);

        try {
            $removed = $this->service()->unassignStudentShelf($studentId, $shelfId);
            return ResponseHelper::json($response, ['removed' => $removed]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/exam-sessions
     */
    #[OA\Get(
        path: '/api/v1/exam-sessions',
        tags: ['ExamSessions'],
        summary: 'List exam sessions',
        operationId: 'examSessionsListSessions',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'exam_date', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'shelf_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam sessions', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listSessions(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 20)));

        $result = $this->service()->listSessions([
            'student_id' => isset($q['student_id']) && ctype_digit((string) $q['student_id']) ? (int) $q['student_id'] : null,
            'exam_date'  => isset($q['exam_date']) && is_string($q['exam_date']) ? trim($q['exam_date']) : null,
            'shelf_id'   => isset($q['shelf_id']) && ctype_digit((string) $q['shelf_id']) ? (int) $q['shelf_id'] : null,
        ], $page, $perPage);

        return ResponseHelper::paginated($response, ['sessions' => $result['sessions']], $result['pagination']);
    }

    /**
     * POST /api/v1/exam-sessions
     */
    #[OA\Post(
        path: '/api/v1/exam-sessions',
        tags: ['ExamSessions'],
        summary: 'Create or get an exam session for a student and shelf',
        operationId: 'examSessionsCreateSession',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_id', 'shelf_id', 'exam_date'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer'),
                    new OA\Property(property: 'shelf_id', type: 'integer'),
                    new OA\Property(property: 'exam_date', type: 'string', format: 'date'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Existing exam session', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 201, description: 'Exam session created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function createSession(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $studentId = isset($body['student_id']) && is_numeric($body['student_id']) ? (int) $body['student_id'] : 0;
        $shelfId = isset($body['shelf_id']) && is_numeric($body['shelf_id']) ? (int) $body['shelf_id'] : 0;
        $examDate = isset($body['exam_date']) && is_string($body['exam_date']) ? trim($body['exam_date']) : '';

        if ($studentId <= 0 || $shelfId <= 0 || $examDate === '') {
            return ResponseHelper::error(
                $response,
                'VALIDATION_ERROR',
                'فیلدهای student_id، shelf_id و exam_date (به فرمت YYYY-MM-DD) الزامی هستند.',
                422
            );
        }

        $user = $request->getAttribute('user');
        $actorUserId = isset($user->sub) ? (int) $user->sub : (isset($user->id) ? (int) $user->id : null);

        try {
            $result = $this->service()->createOrGetSession($studentId, $shelfId, $examDate, $actorUserId);
            $status = !empty($result['created']) ? 201 : 200;
            return ResponseHelper::json($response, $result, null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/exam-sessions/{id}
     */
    #[OA\Get(
        path: '/api/v1/exam-sessions/{id}',
        tags: ['ExamSessions'],
        summary: 'Get a single exam session',
        operationId: 'examSessionsGetSession',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The exam session', content: new OA\JsonContent(ref: '#/components/schemas/ExamSession')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getSession(Request $request, Response $response, array $args): Response
    {
        $sessionId = (int) ($args['id'] ?? 0);
        try {
            $result = $this->service()->getSession($sessionId);
            return ResponseHelper::json($response, $result);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * PUT /api/v1/exam-sessions/{id}/topics
     */
    #[OA\Put(
        path: '/api/v1/exam-sessions/{id}/topics',
        tags: ['ExamSessions'],
        summary: 'Update the topics of an exam session',
        operationId: 'examSessionsUpdateTopics',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['topics'],
                properties: [
                    new OA\Property(property: 'topics', type: 'array', items: new OA\Items(type: 'object')),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Session topics updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function updateTopics(Request $request, Response $response, array $args): Response
    {
        $sessionId = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $topics = $body['topics'] ?? null;

        if (!is_array($topics)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'فیلد topics باید آرایه باشد.', 422);
        }

        try {
            $result = $this->service()->updateSessionTopics($sessionId, $topics);
            return ResponseHelper::json($response, $result);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/exam-sessions/{id}/recalculate
     */
    #[OA\Post(
        path: '/api/v1/exam-sessions/{id}/recalculate',
        tags: ['ExamSessions'],
        summary: 'Recalculate the topics of an exam session',
        operationId: 'examSessionsRecalculateTopics',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Topics recalculated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function recalculateTopics(Request $request, Response $response, array $args): Response
    {
        $sessionId = (int) ($args['id'] ?? 0);
        try {
            $result = $this->service()->recalculateSessionTopics($sessionId);
            return ResponseHelper::json($response, $result);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    private function service(): ExamSessionService
    {
        return $this->service ?? new ExamSessionService();
    }
}
