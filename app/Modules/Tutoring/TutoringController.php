<?php

namespace App\Modules\Tutoring;

use App\Core\ApiException;
use App\Core\Validator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class TutoringController
{
    public function __construct(private TutoringService $service)
    {
    }

    private function ok(Response $response, mixed $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $data,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function fail(Response $response, ApiException $e): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => $e->getErrorCode(),
                'message' => $e->getMessage(),
            ],
        ], JSON_UNESCAPED_UNICODE));

        return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Get(
        path: '/api/v1/tutoring/me',
        tags: ['Tutoring'],
        summary: 'Get the caller tutoring classroom and status',
        operationId: 'tutoringMe',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'classroom_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Classroom, status and open session for the caller', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function me(Request $request, Response $response): Response
    {
        try {
            return $this->ok($response, $this->service->me($this->caller($request), $request->getQueryParams()));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Put(
        path: '/api/v1/tutoring/status',
        tags: ['Tutoring'],
        summary: 'Set the instructor tutoring status',
        operationId: 'tutoringSetStatus',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['status'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: ['absent', 'ready', 'break']),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'classroom_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The new status row', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function setStatus(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('status', 'وضعیت', $body['status'] ?? null)
            ->inArray('status', 'وضعیت', $body['status'] ?? null, TutoringService::STATUSES)
            ->positiveInt('instructor_id', 'شناسه مدرس', $body['instructor_id'] ?? null)
            ->positiveInt('classroom_id', 'شناسه کلاس', $body['classroom_id'] ?? null);

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->setStatus($this->caller($request), $body['status'], $body));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/tutoring/students',
        tags: ['Tutoring'],
        summary: 'Search tutoring students',
        operationId: 'tutoringStudents',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Matching students', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function students(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();

        try {
            return $this->ok($response, $this->service->students($this->caller($request), $params['q'] ?? null));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/tutoring/sessions',
        tags: ['Tutoring'],
        summary: 'Start a tutoring session',
        operationId: 'tutoringStartSession',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_id'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer'),
                    new OA\Property(property: 'classroom_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'started_at', type: 'string', nullable: true),
                    new OA\Property(property: 'entered_at', type: 'string', nullable: true),
                    new OA\Property(property: 'client_uuid', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Session started', content: new OA\JsonContent(ref: '#/components/schemas/DailySession')),
            new OA\Response(response: 200, description: 'Existing session returned (idempotent client_uuid)', content: new OA\JsonContent(ref: '#/components/schemas/DailySession')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Student already has an open session with another instructor', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function startSession(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->positiveInt('classroom_id', 'شناسه کلاس', $body['classroom_id'] ?? null)
            ->positiveInt('instructor_id', 'شناسه مدرس', $body['instructor_id'] ?? null);

        if (isset($body['started_at']) && $body['started_at'] !== null) {
            $validator->string('started_at', 'زمان شروع', $body['started_at']);
        }
        if (isset($body['entered_at']) && $body['entered_at'] !== null) {
            $validator->string('entered_at', 'زمان ورود', $body['entered_at']);
        }

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            $result = $this->service->startSession($this->caller($request), $body);

            return $this->ok($response, $result['session'], $result['created'] ? 201 : 200);
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/tutoring/sessions/{id}/end',
        tags: ['Tutoring'],
        summary: 'End a tutoring session',
        operationId: 'tutoringEndSession',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'ended_at', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The ended session', content: new OA\JsonContent(ref: '#/components/schemas/DailySession')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function endSession(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        if (isset($body['ended_at']) && $body['ended_at'] !== null) {
            $validator->string('ended_at', 'زمان پایان', $body['ended_at']);
        }
        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->endSession(
                $this->caller($request),
                (int) $args['id'],
                $body['ended_at'] ?? null
            ));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/tutoring/board',
        tags: ['Tutoring'],
        summary: 'Get the tutoring board',
        operationId: 'tutoringBoard',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'since', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Board rows', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function board(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();

        try {
            return $this->ok($response, $this->service->board($params['since'] ?? null));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/tutoring/classrooms',
        tags: ['Tutoring'],
        summary: 'List tutoring classrooms',
        operationId: 'tutoringListClassrooms',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'List of classrooms', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function listClassrooms(Request $request, Response $response): Response
    {
        try {
            return $this->ok($response, $this->service->listClassrooms());
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/tutoring/standard-lessons',
        tags: ['Tutoring'],
        summary: 'List canonical standard lessons from the single backend source of truth',
        operationId: 'tutoringListStandardLessons',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Canonical standard lesson names', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function standardLessons(Request $request, Response $response): Response
    {
        try {
            return $this->ok($response, $this->service->listStandardLessons());
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/tutoring/classrooms',
        tags: ['Tutoring'],
        summary: 'Create a tutoring classroom',
        operationId: 'tutoringCreateClassroom',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 100),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'teacher_name', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'field', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'sort_order', type: 'integer', minimum: 0, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Classroom created', content: new OA\JsonContent(ref: '#/components/schemas/TutoringClassroom')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function createClassroom(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $name = $body['name'] ?? $body['class_name'] ?? $body['classroom_name'] ?? $body['teacher_name'] ?? null;

        $validator = new Validator();
        $validator
            ->required('name', 'نام کلاس', $name)
            ->string('name', 'نام کلاس', $name)
            ->maxLength('name', 'نام کلاس', $name, 100)
            ->positiveInt('instructor_id', 'شناسه مدرس', $body['instructor_id'] ?? null)
            ->integer('sort_order', 'ترتیب نمایش', $body['sort_order'] ?? null, 0);

        if (isset($body['teacher_name']) && $body['teacher_name'] !== null) {
            $validator->string('teacher_name', 'نام مدرس', $body['teacher_name'])
                ->maxLength('teacher_name', 'نام مدرس', $body['teacher_name'], 255);
        }
        if (isset($body['field']) && $body['field'] !== null) {
            $validator->string('field', 'رشته', $body['field'])
                ->maxLength('field', 'رشته', $body['field'], 255);
        }

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->createClassroom($body, $this->caller($request)), 201);
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Put(
        path: '/api/v1/tutoring/classrooms/{id}',
        tags: ['Tutoring'],
        summary: 'Update a tutoring classroom',
        operationId: 'tutoringUpdateClassroom',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 100, nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'teacher_name', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'field', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'sort_order', type: 'integer', minimum: 0, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Classroom updated', content: new OA\JsonContent(ref: '#/components/schemas/TutoringClassroom')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/tutoring/classrooms/{id}',
        tags: ['Tutoring'],
        summary: 'Partially update a tutoring classroom',
        operationId: 'tutoringUpdateClassroomPatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 100, nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'teacher_name', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'field', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'sort_order', type: 'integer', minimum: 0, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Classroom updated', content: new OA\JsonContent(ref: '#/components/schemas/TutoringClassroom')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function updateClassroom(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];
        $name = $body['name'] ?? $body['class_name'] ?? $body['classroom_name'] ?? null;

        $validator = new Validator();
        $validator->requireBody($body);
        if ($name !== null) {
            $validator->string('name', 'نام کلاس', $name)->maxLength('name', 'نام کلاس', $name, 100);
        }
        $validator
            ->positiveInt('instructor_id', 'شناسه مدرس', $body['instructor_id'] ?? null)
            ->integer('sort_order', 'ترتیب نمایش', $body['sort_order'] ?? null, 0);
        if (isset($body['teacher_name']) && $body['teacher_name'] !== null) {
            $validator->string('teacher_name', 'نام مدرس', $body['teacher_name'])
                ->maxLength('teacher_name', 'نام مدرس', $body['teacher_name'], 255);
        }
        if (isset($body['field']) && $body['field'] !== null) {
            $validator->string('field', 'رشته', $body['field'])
                ->maxLength('field', 'رشته', $body['field'], 255);
        }

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->updateClassroom((int) $args['id'], $body, $this->caller($request)));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Delete(
        path: '/api/v1/tutoring/classrooms/{id}',
        tags: ['Tutoring'],
        summary: 'Delete a tutoring classroom',
        operationId: 'tutoringDeleteClassroom',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Classroom deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function deleteClassroom(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service->deleteClassroom((int) $args['id'], $this->caller($request));

            return $this->ok($response, ['id' => (int) $args['id'], 'deleted' => true]);
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/tutoring/classrooms/audit-logs',
        tags: ['Tutoring'],
        summary: 'List tutoring classroom audit logs',
        operationId: 'tutoringListClassroomAuditLogs',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'classroom_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'actor_user_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'action', in: 'query', schema: new OA\Schema(type: 'string', enum: ['created', 'reactivated', 'updated', 'deleted', 'deactivated'])),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Classroom audit-log rows', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/tutoring/classrooms/{id}/audit-logs',
        tags: ['Tutoring'],
        summary: 'List audit logs for a single tutoring classroom',
        operationId: 'tutoringListClassroomAuditLogsById',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'actor_user_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'action', in: 'query', schema: new OA\Schema(type: 'string', enum: ['created', 'reactivated', 'updated', 'deleted', 'deactivated'])),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Classroom audit-log rows', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function listClassroomAuditLogs(Request $request, Response $response, array $args = []): Response
    {
        $params = $request->getQueryParams();
        if (isset($args['id']) && (int) $args['id'] > 0) {
            $params['classroom_id'] = (int) $args['id'];
        }

        $validator = new Validator();
        $validator
            ->positiveInt('classroom_id', 'شناسه کلاس', $params['classroom_id'] ?? null)
            ->positiveInt('instructor_id', 'شناسه مدرس', $params['instructor_id'] ?? null)
            ->positiveInt('actor_user_id', 'شناسه کاربر', $params['actor_user_id'] ?? null)
            ->integer('limit', 'تعداد', $params['limit'] ?? null, 1, 200);

        if (isset($params['action']) && $params['action'] !== '') {
            $validator->inArray('action', 'عملیات', $params['action'], ['created', 'reactivated', 'updated', 'deleted', 'deactivated']);
        }

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->listClassroomAuditLogs($params));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    private function caller(Request $request): object
    {
        $user = $request->getAttribute('user');
        if (!$user) {
            throw new ApiException('دسترسی غیرمجاز', 403, 'FORBIDDEN');
        }

        return $user;
    }
}
