<?php

namespace App\Modules\Attendance;

use App\Core\ApiException;
use App\Core\Validator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AttendanceController
{
    public function __construct(private AttendanceService $service)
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
        path: '/api/v1/attendance',
        tags: ['Attendance'],
        summary: 'List attendance for a day',
        operationId: 'attendanceList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'date', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'field', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Attendance entries for the day', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();

        try {
            return $this->ok($response, $this->service->listDay($params['date'] ?? null, $params['field'] ?? null));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/attendance/print',
        tags: ['Attendance'],
        summary: 'List attendance for a day for printing',
        operationId: 'attendancePrintList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'date', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'field', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Attendance entries for the day (without timestamp columns)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function printList(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();

        try {
            return $this->ok($response, $this->service->printList($params['date'] ?? null, $params['field'] ?? null));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Put(
        path: '/api/v1/attendance/entries',
        tags: ['Attendance'],
        summary: 'Create or update an attendance entry',
        operationId: 'attendanceUpsertEntry',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['date', 'student_id'],
                properties: [
                    new OA\Property(property: 'date', type: 'string', format: 'date'),
                    new OA\Property(property: 'student_id', type: 'integer'),
                    new OA\Property(property: 'status', type: 'string', enum: ['present', 'absent', 'excused'], nullable: true),
                    new OA\Property(property: 'removed', type: 'boolean', nullable: true),
                    new OA\Property(property: 'client_uuid', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The upserted attendance entry', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function upsertEntry(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('date', 'تاریخ', $body['date'] ?? null)
            ->date('date', 'تاریخ', $body['date'] ?? null)
            ->required('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->inArray('status', 'وضعیت', $body['status'] ?? null, ['present', 'absent', 'excused']);

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            $user = $request->getAttribute('user');
            $actorUserId = (is_object($user) && isset($user->sub) && (int) $user->sub > 0)
                ? (int) $user->sub
                : null;

            return $this->ok($response, $this->service->upsertEntry($body, $actorUserId));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Patch(
        path: '/api/v1/attendance/{id}/times',
        tags: ['Attendance'],
        summary: 'Set one attendance timestamp column',
        operationId: 'attendanceSetTime',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['field'],
                properties: [
                    new OA\Property(property: 'field', type: 'string', enum: ['arrived_at', 'exam_started_at', 'exam_ended_at', 'departed_at']),
                    new OA\Property(property: 'value', type: 'string', nullable: true, example: 'now'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The updated attendance entry', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function setTime(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('field', 'ستون', $body['field'] ?? null)
            ->string('field', 'ستون', $body['field'] ?? null);

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->setTime(
                (int) $args['id'],
                (string) $body['field'],
                $body['value'] ?? null
            ));
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/attendance/guests',
        tags: ['Attendance'],
        summary: 'Add a guest attendance entry',
        operationId: 'attendanceAddGuest',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['date', 'guest_name', 'field'],
                properties: [
                    new OA\Property(property: 'date', type: 'string', format: 'date'),
                    new OA\Property(property: 'guest_name', type: 'string'),
                    new OA\Property(property: 'field', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'The created guest entry', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function addGuest(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('date', 'تاریخ', $body['date'] ?? null)
            ->date('date', 'تاریخ', $body['date'] ?? null)
            ->required('guest_name', 'نام مهمان', $body['guest_name'] ?? null)
            ->string('guest_name', 'نام مهمان', $body['guest_name'] ?? null)
            ->required('field', 'رشته', $body['field'] ?? null)
            ->string('field', 'رشته', $body['field'] ?? null);

        if (!$validator->passes()) {
            return $this->fail($response, new ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->addGuest($body), 201);
        } catch (ApiException $e) {
            return $this->fail($response, $e);
        }
    }
}
