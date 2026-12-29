<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class DailySessionController
{
    public function __construct(private DailySessionService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/daily-sessions',
        tags: ['DailySessions'],
        summary: 'List daily sessions (history) with aggregate summary counts',
        operationId: 'dailySessionsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['open', 'closed'])),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'Inclusive start date (YYYY-MM-DD).', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Inclusive end date (YYYY-MM-DD).', schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of daily sessions', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $page = isset($query['page']) && is_numeric($query['page']) ? (int) $query['page'] : 1;
        $perPage = isset($query['per_page']) && is_numeric($query['per_page']) ? (int) $query['per_page'] : 20;

        try {
            $result = $this->service->listSessions($page, $perPage, $query);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result['items'], null, $result['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/daily-sessions/current',
        tags: ['DailySessions'],
        summary: 'Fetch the existing daily session for a date without creating one',
        operationId: 'dailySessionsCurrent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'date', in: 'query', required: false, description: 'Tehran date (YYYY-MM-DD); defaults to today.', schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Existing session or null if not opened yet', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function current(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $sessionDate = isset($query['date']) && is_string($query['date']) ? $query['date'] : null;

        try {
            $session = $this->service->getCurrent($sessionDate);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $session);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions',
        tags: ['DailySessions'],
        summary: 'Open (or fetch) the daily session for a date',
        operationId: 'dailySessionsOpen',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'session_date', type: 'string', format: 'date', nullable: true, description: 'Tehran date (YYYY-MM-DD); defaults to today.'),
                    new OA\Property(property: 'template_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Existing session returned', content: new OA\JsonContent(ref: '#/components/schemas/DailySession')),
            new OA\Response(response: 201, description: 'Session created', content: new OA\JsonContent(ref: '#/components/schemas/DailySession')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function openOrGet(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        $sessionDate = isset($body['session_date']) && is_string($body['session_date']) ? $body['session_date'] : null;
        $templateId = isset($body['template_id']) && is_numeric($body['template_id']) ? (int) $body['template_id'] : null;

        try {
            $result = $this->service->openOrGet($user, $sessionDate, $templateId);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['session']);
    }

    #[OA\Get(
        path: '/api/v1/daily-sessions/{id}/board',
        tags: ['DailySessions'],
        summary: 'Get the live daily session board',
        operationId: 'dailySessionsBoard',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'since', in: 'query', description: 'ISO-8601 timestamp; return only items updated after it.', schema: new OA\Schema(type: 'string', format: 'date-time')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Board state', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function board(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();
        $since = isset($query['since']) && is_string($query['since']) ? $query['since'] : null;

        try {
            $result = $this->service->board((int) $args['id'], $since);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/students',
        tags: ['DailySessions'],
        summary: 'Add (or restore) a student in a daily session',
        operationId: 'dailySessionsAddStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_id'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Student already in the session', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 201, description: 'Student added', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function addStudent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        $studentId = (int) ($body['student_id'] ?? 0);

        try {
            $result = $this->service->addStudent((int) $args['id'], $studentId, $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['entry']);
    }

    #[OA\Delete(
        path: '/api/v1/daily-sessions/{id}/students/{student_id}',
        tags: ['DailySessions'],
        summary: 'Remove a student from a daily session',
        operationId: 'dailySessionsRemoveStudent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student removed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function removeStudent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $this->service->removeStudent((int) $args['id'], (int) $args['student_id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, null);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/students/{student_id}/absent',
        tags: ['DailySessions'],
        summary: 'Mark a student absent in a daily session without removing them',
        operationId: 'dailySessionsMarkStudentAbsent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student marked absent', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Session closed or student currently in active class/exam'),
        ]
    )]
    public function markStudentAbsent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $entry = $this->service->setStudentAttendance((int) $args['id'], (int) $args['student_id'], 'absent', $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $entry);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/students/{student_id}/present',
        tags: ['DailySessions'],
        summary: 'Restore an absent student back to present in a daily session',
        operationId: 'dailySessionsMarkStudentPresent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student marked present', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Session closed'),
        ]
    )]
    public function markStudentPresent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $entry = $this->service->setStudentAttendance((int) $args['id'], (int) $args['student_id'], 'present', $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $entry);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/students/{student_id}/exam/start',
        tags: ['DailySessions'],
        summary: 'Record exam entry for a student in a daily session',
        operationId: 'dailySessionsStartStudentExam',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam start recorded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Invalid student/session state'),
        ]
    )]
    public function startStudentExam(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $entry = $this->service->startStudentExam((int) $args['id'], (int) $args['student_id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $entry);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/students/{student_id}/exam/finish',
        tags: ['DailySessions'],
        summary: 'Record exam exit/completion for a student in a daily session',
        operationId: 'dailySessionsFinishStudentExam',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam finish recorded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Invalid student/session state'),
        ]
    )]
    public function finishStudentExam(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $entry = $this->service->finishStudentExam((int) $args['id'], (int) $args['student_id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $entry);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/students/{student_id}/exam/reset',
        tags: ['DailySessions'],
        summary: 'Reset a student exam state back to not_started or in_progress',
        operationId: 'dailySessionsResetStudentExam',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'target', type: 'string', enum: ['not_started', 'in_progress'], nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Exam state updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Invalid student/session state'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function resetStudentExam(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }
        $target = isset($body['target']) && is_string($body['target']) ? trim($body['target']) : 'not_started';

        try {
            $entry = $this->service->resetStudentExam((int) $args['id'], (int) $args['student_id'], $target, $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $entry);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/classrooms',
        tags: ['DailySessions'],
        summary: 'Add (or restore) a classroom in a daily session',
        operationId: 'dailySessionsAddClassroom',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['classroom_id'],
                properties: [
                    new OA\Property(property: 'classroom_id', type: 'integer'),
                    new OA\Property(property: 'field', type: 'string'),
                    new OA\Property(property: 'sort_order', type: 'integer'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Classroom already in the session', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 201, description: 'Classroom added', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function addClassroom(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->addClassroom((int) $args['id'], $body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['entry']);
    }

    #[OA\Delete(
        path: '/api/v1/daily-sessions/{id}/classrooms/{classroom_id}',
        tags: ['DailySessions'],
        summary: 'Remove a classroom from a daily session',
        operationId: 'dailySessionsRemoveClassroom',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'classroom_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', description: 'Restrict removal to a single field.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Classroom removed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function removeClassroom(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();
        $field = isset($query['field']) && is_string($query['field']) ? $query['field'] : null;

        try {
            $this->service->removeClassroom((int) $args['id'], (int) $args['classroom_id'], $field);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, null);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/close',
        tags: ['DailySessions'],
        summary: 'Close a daily session',
        operationId: 'dailySessionsClose',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Session closed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function close(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $result = $this->service->close((int) $args['id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    private function json(Response $response, int $status, bool $success, mixed $data, ?array $error = null, ?array $pagination = null): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => $success,
            'data'       => $data,
            'pagination' => $pagination,
            'error'      => $error,
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function error(Response $response, ApiException $e): Response
    {
        return $this->json($response, $e->getHttpStatus(), false, null, [
            'code'    => $e->getErrorCode(),
            'message' => $e->getMessage(),
        ]);
    }
}
