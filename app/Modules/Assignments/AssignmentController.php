<?php

namespace App\Modules\Assignments;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Module 2: admin endpoints for canonical student→supporter assignments.
 * Protected by the existing admin JWT + role middleware.
 */
class AssignmentController
{
    public function __construct(private AssignmentService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/assignments/students',
        tags: ['Assignments'],
        summary: 'List students with their supporter assignment',
        operationId: 'assignmentsListStudents',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['all', 'assigned', 'unassigned'])),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'supporter_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of students', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listStudents(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $filters = [
            'status'           => $query['status'] ?? 'all',
            'search'           => $query['search'] ?? null,
            'field'            => $query['field'] ?? null,
            'grade'            => $query['grade'] ?? null,
            'supporter_id'     => $query['supporter_id'] ?? null,
            'include_inactive' => filter_var($query['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
        $page = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['perPage'] ?? 20);

        $result = $this->service->listStudents($filters, $page, $perPage);

        return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
    }

    #[OA\Post(
        path: '/api/v1/assignments',
        tags: ['Assignments'],
        summary: 'Assign a student to a supporter',
        operationId: 'assignmentsAssign',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_id', 'supporter_id'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer'),
                    new OA\Property(property: 'supporter_id', type: 'integer'),
                    new OA\Property(property: 'note', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Assignment created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function assign(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->required('supporter_id', 'شناسه پشتیبان', $body['supporter_id'] ?? null)
            ->positiveInt('supporter_id', 'شناسه پشتیبان', $body['supporter_id'] ?? null)
            ->string('note', 'یادداشت', $body['note'] ?? null)
            ->maxLength('note', 'یادداشت', $body['note'] ?? null, 1000);
        $validator->validateOrThrow();

        $studentId = (int) $body['student_id'];
        $supporterId = (int) $body['supporter_id'];
        $note = isset($body['note']) ? (string) $body['note'] : null;

        $result = $this->service->assign($studentId, $supporterId, $this->actorId($request), $note);

        return ResponseHelper::json($response, $result);
    }

    #[OA\Delete(
        path: '/api/v1/assignments/{studentId}',
        tags: ['Assignments'],
        summary: 'Remove a student supporter assignment',
        operationId: 'assignmentsUnassign',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Assignment removed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function unassign(Request $request, Response $response, array $args): Response
    {
        $result = $this->service->unassign((int) $args['studentId'], $this->actorId($request));

        return ResponseHelper::json($response, $result);
    }

    #[OA\Get(
        path: '/api/v1/assignments/supporters/{supporterId}/students',
        tags: ['Assignments'],
        summary: 'List students assigned to a supporter',
        operationId: 'assignmentsSupporterStudents',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'supporterId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Students assigned to the supporter', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function supporterStudents(Request $request, Response $response, array $args): Response
    {
        return ResponseHelper::json($response, $this->service->supporterStudents((int) $args['supporterId']));
    }

    #[OA\Get(
        path: '/api/v1/assignments/history/{studentId}',
        tags: ['Assignments'],
        summary: 'Get the assignment history of a student',
        operationId: 'assignmentsHistory',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Assignment history', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function history(Request $request, Response $response, array $args): Response
    {
        return ResponseHelper::json($response, $this->service->history((int) $args['studentId']));
    }

    #[OA\Post(
        path: '/api/v1/assignments/initial-fill',
        tags: ['Assignments'],
        summary: 'Run the initial supporter assignment fill',
        operationId: 'assignmentsInitialFill',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'dry_run', type: 'boolean', default: true),
                    new OA\Property(property: 'only_unassigned', type: 'boolean', default: true),
                    new OA\Property(property: 'student_ids', type: 'array', items: new OA\Items(type: 'integer'), nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Initial fill result', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function initialFill(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        if (array_key_exists('dry_run', $body)) {
            $validator->boolean('dry_run', 'اجرای آزمایشی', $body['dry_run']);
        }
        if (array_key_exists('only_unassigned', $body)) {
            $validator->boolean('only_unassigned', 'فقط بدون پشتیبان', $body['only_unassigned']);
        }
        if (array_key_exists('student_ids', $body) && $body['student_ids'] !== null) {
            if (!is_array($body['student_ids'])) {
                $validator->addError('student_ids', 'لیست شناسه دانش‌آموزان باید آرایه باشد');
            }
        }
        $validator->validateOrThrow();

        $dryRun = array_key_exists('dry_run', $body)
            ? filter_var($body['dry_run'], FILTER_VALIDATE_BOOLEAN)
            : true;
        $onlyUnassigned = array_key_exists('only_unassigned', $body)
            ? filter_var($body['only_unassigned'], FILTER_VALIDATE_BOOLEAN)
            : true;

        // Optional scoping: apply only to the given student ids.
        $studentIds = [];
        if (isset($body['student_ids']) && is_array($body['student_ids'])) {
            $studentIds = $body['student_ids'];
        }

        $result = $this->service->initialFill($dryRun, $onlyUnassigned, $this->actorId($request), $studentIds);

        return ResponseHelper::json($response, $result);
    }

    private function actorId(Request $request): ?int
    {
        $user = $request->getAttribute('user');
        $id = $user->sub ?? null;

        return $id !== null ? (int) $id : null;
    }
}
