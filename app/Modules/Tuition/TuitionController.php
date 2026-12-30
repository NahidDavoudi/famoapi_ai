<?php

declare(strict_types=1);

namespace App\Modules\Tuition;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * HTTP controller for the Tuition Management System v1 (/api/v1/tuition/*).
 */
class TuitionController
{
    private ?TuitionService $service;

    public function __construct(?TuitionService $service = null)
    {
        $this->service = $service;
    }

    private function service(): TuitionService
    {
        if ($this->service === null) {
            $this->service = new TuitionService();
        }
        return $this->service;
    }

    /**
     * Extract authenticated actor metadata (id, role, client IP) from PSR-7 request.
     *
     * @return array{id: int, role: string, ip_address: ?string}
     */
    private function extractActor(Request $request): array
    {
        $user = $request->getAttribute('user');
        $userId = 0;
        if (isset($user->sub) && is_numeric($user->sub)) {
            $userId = (int) $user->sub;
        } elseif (isset($user->id) && is_numeric($user->id)) {
            $userId = (int) $user->id;
        }

        $role = isset($user->role) ? (string) $user->role : '';
        $serverParams = $request->getServerParams();
        $ip = isset($serverParams['REMOTE_ADDR']) && is_string($serverParams['REMOTE_ADDR'])
            ? substr($serverParams['REMOTE_ADDR'], 0, 45)
            : null;

        return [
            'id'         => $userId,
            'role'       => $role,
            'ip_address' => $ip,
        ];
    }

    /**
     * 1) GET /api/v1/tuition/term-suggestions?within_days=7&search=&page=&per_page=
     */
    #[OA\Get(
        path: '/api/v1/tuition/term-suggestions',
        tags: ['Tuition'],
        summary: 'Suggest the next tuition term for active subscriptions',
        operationId: 'tuitionTermSuggestions',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'within_days', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 0, maximum: 365, default: 7)),
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of suggested terms', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function termSuggestions(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $withinDays = isset($q['within_days']) && $q['within_days'] !== ''
            ? (ctype_digit((string) $q['within_days']) ? (int) $q['within_days'] : -1)
            : 7;
        $search = isset($q['search']) && is_string($q['search']) ? $q['search'] : null;
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 20)));

        try {
            $result = $this->service()->listTermSuggestions($withinDays, $search, $page, $perPage);
            return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 2) POST /api/v1/tuition/terms/bulk
     */
    #[OA\Post(
        path: '/api/v1/tuition/terms/bulk',
        tags: ['Tuition'],
        summary: 'Create multiple tuition terms in one request',
        operationId: 'tuitionCreateTermsBulk',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['items'],
                properties: [
                    new OA\Property(
                        property: 'items',
                        type: 'array',
                        items: new OA\Items(
                            type: 'object',
                            required: ['subscription_id', 'term_number', 'start_date', 'amount'],
                            properties: [
                                new OA\Property(property: 'subscription_id', type: 'integer'),
                                new OA\Property(property: 'term_number', type: 'integer'),
                                new OA\Property(property: 'start_date', type: 'string', format: 'date'),
                                new OA\Property(property: 'due_date', type: 'string', format: 'date', nullable: true),
                                new OA\Property(property: 'amount', type: 'integer', minimum: 0),
                                new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true),
                            ]
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Terms created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 200, description: 'Nothing created (all items skipped)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function createTermsBulk(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['items']) || !is_array($body['items'])) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'فیلد items الزامی و باید یک آرایه باشد', 422);
        }

        try {
            $result = $this->service()->createTermsBulk($body['items'], $this->extractActor($request));
            $status = count($result['created']) > 0 ? 201 : 200;
            return ResponseHelper::json($response, $result, null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 3) GET /api/v1/tuition/terms
     */
    #[OA\Get(
        path: '/api/v1/tuition/terms',
        tags: ['Tuition'],
        summary: 'List tuition terms',
        operationId: 'tuitionListTerms',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'subscription_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'settlement', in: 'query', schema: new OA\Schema(type: 'string', enum: ['paid', 'partial', 'unpaid', 'exempt'])),
            new OA\Parameter(name: 'overdue', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'due_from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'due_to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['open', 'closed', 'cancelled'])),
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sort', in: 'query', schema: new OA\Schema(type: 'string', enum: ['id', 'due_date', 'start_date', 'end_date', 'amount', 'term_number', 'created_at'], default: 'due_date')),
            new OA\Parameter(name: 'order', in: 'query', schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'], default: 'desc')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of tuition terms', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function listTerms(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 20)));
        $sort = isset($q['sort']) && is_string($q['sort']) && $q['sort'] !== '' ? $q['sort'] : 'due_date';
        $order = isset($q['order']) && is_string($q['order']) && $q['order'] !== '' ? $q['order'] : 'desc';

        $filters = [
            'student_id'      => $q['student_id'] ?? null,
            'subscription_id' => $q['subscription_id'] ?? null,
            'settlement'      => $q['settlement'] ?? null,
            'overdue'         => $q['overdue'] ?? null,
            'due_from'        => $q['due_from'] ?? null,
            'due_to'          => $q['due_to'] ?? null,
            'status'          => $q['status'] ?? null,
            'search'          => $q['search'] ?? null,
        ];

        try {
            $result = $this->service()->listTerms($filters, $page, $perPage, $sort, $order);
            return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/tuition/summary
     */
    #[OA\Get(
        path: '/api/v1/tuition/summary',
        tags: ['Tuition'],
        summary: 'Aggregate tuition totals across the filtered term set',
        operationId: 'tuitionSummary',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'subscription_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'settlement', in: 'query', schema: new OA\Schema(type: 'string', enum: ['paid', 'partial', 'unpaid', 'exempt'])),
            new OA\Parameter(name: 'overdue', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'due_from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'due_to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['open', 'closed', 'cancelled'])),
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Tuition totals for the filtered set', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function summary(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $filters = [
            'student_id'      => $q['student_id'] ?? null,
            'subscription_id' => $q['subscription_id'] ?? null,
            'settlement'      => $q['settlement'] ?? null,
            'overdue'         => $q['overdue'] ?? null,
            'due_from'        => $q['due_from'] ?? null,
            'due_to'          => $q['due_to'] ?? null,
            'status'          => $q['status'] ?? null,
            'search'          => $q['search'] ?? null,
        ];

        try {
            $summary = $this->service()->getTermsSummary($filters);
            return ResponseHelper::json($response, $summary);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 4) GET /api/v1/tuition/terms/{id}
     */
    #[OA\Get(
        path: '/api/v1/tuition/terms/{id}',
        tags: ['Tuition'],
        summary: 'Get a single tuition term with its payments',
        operationId: 'tuitionGetTerm',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The tuition term', content: new OA\JsonContent(ref: '#/components/schemas/TuitionTerm')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function getTerm(Request $request, Response $response, array $args): Response
    {
        $termId = (int) ($args['id'] ?? 0);
        try {
            $term = $this->service()->getTermDetail($termId);
            return ResponseHelper::json($response, $term);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 5) PATCH /api/v1/tuition/terms/{id}
     */
    #[OA\Patch(
        path: '/api/v1/tuition/terms/{id}',
        tags: ['Tuition'],
        summary: 'Update a tuition term',
        operationId: 'tuitionUpdateTerm',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'amount', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'start_date', type: 'string', format: 'date', nullable: true),
                    new OA\Property(property: 'due_date', type: 'string', format: 'date', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['cancelled', 'closed'], nullable: true),
                    new OA\Property(property: 'set_as_default', type: 'boolean', nullable: true),
                    new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The updated tuition term', content: new OA\JsonContent(ref: '#/components/schemas/TuitionTerm')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function updateTerm(Request $request, Response $response, array $args): Response
    {
        $termId = (int) ($args['id'] ?? 0);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'بدنه درخواست باید یک شیء JSON معتبر باشد', 422);
        }

        try {
            $term = $this->service()->updateTerm($termId, $body, $this->extractActor($request));
            return ResponseHelper::json($response, $term);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 6) POST /api/v1/tuition/terms/{id}/payments
     */
    #[OA\Post(
        path: '/api/v1/tuition/terms/{id}/payments',
        tags: ['Tuition'],
        summary: 'Record a payment against a tuition term',
        operationId: 'tuitionRecordPayment',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['amount', 'paid_on', 'method', 'client_uuid'],
                properties: [
                    new OA\Property(property: 'amount', type: 'integer', minimum: 1),
                    new OA\Property(property: 'paid_on', type: 'string', format: 'date'),
                    new OA\Property(property: 'method', type: 'string', enum: ['cash', 'card_transfer', 'gateway']),
                    new OA\Property(property: 'client_uuid', type: 'string', maxLength: 36),
                    new OA\Property(property: 'reference', type: 'string', maxLength: 100, nullable: true),
                    new OA\Property(property: 'note', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Payment recorded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 200, description: 'Payment already recorded for this client_uuid', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'client_uuid already used for another term', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function recordPayment(Request $request, Response $response, array $args): Response
    {
        $termId = (int) ($args['id'] ?? 0);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'بدنه درخواست باید یک شیء JSON معتبر باشد', 422);
        }

        try {
            $result = $this->service()->recordPayment($termId, $body, $this->extractActor($request));
            $status = $result['created'] ? 201 : 200;
            return ResponseHelper::json($response, $result['payment'], null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 7) POST /api/v1/tuition/payments/{id}/reverse
     */
    #[OA\Post(
        path: '/api/v1/tuition/payments/{id}/reverse',
        tags: ['Tuition'],
        summary: 'Reverse a recorded payment',
        operationId: 'tuitionReversePayment',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['reason'],
                properties: [
                    new OA\Property(property: 'reason', type: 'string', maxLength: 500),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'The reversal entry', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Payment was already reversed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function reversePayment(Request $request, Response $response, array $args): Response
    {
        $paymentId = (int) ($args['id'] ?? 0);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'بدنه درخواست باید یک شیء JSON معتبر باشد', 422);
        }

        try {
            $reversal = $this->service()->reversePayment($paymentId, $body['reason'] ?? null, $this->extractActor($request));
            return ResponseHelper::json($response, $reversal, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 8) GET /api/v1/tuition/students/{student_id}/statement
     */
    #[OA\Get(
        path: '/api/v1/tuition/students/{student_id}/statement',
        tags: ['Tuition'],
        summary: 'Get a student tuition statement',
        operationId: 'tuitionStudentStatement',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The student tuition statement', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function studentStatement(Request $request, Response $response, array $args): Response
    {
        $studentId = (int) ($args['student_id'] ?? 0);
        try {
            $statement = $this->service()->getStudentStatement($studentId);
            return ResponseHelper::json($response, $statement);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 9) GET /api/v1/tuition/audit-log
     */
    #[OA\Get(
        path: '/api/v1/tuition/audit-log',
        tags: ['Tuition'],
        summary: 'List tuition audit-log entries',
        operationId: 'tuitionAuditLog',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'entity_type', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'entity_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'actor_user_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of audit-log entries', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function auditLog(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 20)));

        $filters = [
            'entity_type'   => $q['entity_type'] ?? null,
            'entity_id'     => $q['entity_id'] ?? null,
            'actor_user_id' => $q['actor_user_id'] ?? null,
            'from'          => $q['from'] ?? null,
            'to'            => $q['to'] ?? null,
        ];

        try {
            $result = $this->service()->listAuditLogs($filters, $page, $perPage);
            return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 10) GET /api/v1/tuition/export?format=xlsx|csv&<same filters as listTerms>
     */
    #[OA\Get(
        path: '/api/v1/tuition/export',
        tags: ['Tuition'],
        summary: 'Export tuition terms as CSV or XLSX',
        operationId: 'tuitionExport',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'format', in: 'query', schema: new OA\Schema(type: 'string', enum: ['csv', 'xlsx'], default: 'csv')),
            new OA\Parameter(name: 'student_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'subscription_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'settlement', in: 'query', schema: new OA\Schema(type: 'string', enum: ['paid', 'partial', 'unpaid', 'exempt'])),
            new OA\Parameter(name: 'overdue', in: 'query', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'due_from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'due_to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['open', 'closed', 'cancelled'])),
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sort', in: 'query', schema: new OA\Schema(type: 'string', enum: ['id', 'due_date', 'start_date', 'end_date', 'amount', 'term_number', 'created_at'], default: 'due_date')),
            new OA\Parameter(name: 'order', in: 'query', schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'], default: 'desc')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The exported CSV or XLSX file', content: new OA\MediaType(mediaType: 'application/octet-stream', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function export(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $format = isset($q['format']) && is_string($q['format']) && $q['format'] !== '' ? $q['format'] : 'csv';
        $sort = isset($q['sort']) && is_string($q['sort']) && $q['sort'] !== '' ? $q['sort'] : 'due_date';
        $order = isset($q['order']) && is_string($q['order']) && $q['order'] !== '' ? $q['order'] : 'desc';

        $filters = [
            'student_id'      => $q['student_id'] ?? null,
            'subscription_id' => $q['subscription_id'] ?? null,
            'settlement'      => $q['settlement'] ?? null,
            'overdue'         => $q['overdue'] ?? null,
            'due_from'        => $q['due_from'] ?? null,
            'due_to'          => $q['due_to'] ?? null,
            'status'          => $q['status'] ?? null,
            'search'          => $q['search'] ?? null,
        ];

        try {
            $exported = $this->service()->exportTerms($format, $filters, $sort, $order);
            $response->getBody()->write($exported['content']);

            return $response
                ->withStatus(200)
                ->withHeader('Content-Type', $exported['content_type'])
                ->withHeader('Content-Disposition', 'attachment; filename="' . $exported['filename'] . '"')
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 11) GET /api/v1/tuition/payments/{id}/receipt
     */
    #[OA\Get(
        path: '/api/v1/tuition/payments/{id}/receipt',
        tags: ['Tuition'],
        summary: 'Get a payment receipt',
        operationId: 'tuitionPaymentReceipt',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The payment receipt', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function paymentReceipt(Request $request, Response $response, array $args): Response
    {
        $paymentId = (int) ($args['id'] ?? 0);
        try {
            $receipt = $this->service()->getPaymentReceipt($paymentId);
            return ResponseHelper::json($response, $receipt);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/tuition/receipts?status=pending
     */
    public function listReceipts(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $status = isset($q['status']) && is_string($q['status']) ? $q['status'] : null;
        $limit = isset($q['limit']) ? (int) $q['limit'] : 100;
        try {
            $receiptService = new TuitionReceiptService(null, $this->service());
            $items = $receiptService->listForAdmin($status, $limit);
            return ResponseHelper::json($response, $items);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/tuition/receipts/{id}/file
     */
    public function downloadReceiptFile(Request $request, Response $response, array $args): Response
    {
        $receiptId = (int) ($args['id'] ?? 0);
        try {
            $receiptService = new TuitionReceiptService(null, $this->service());
            $file = $receiptService->resolveReceiptFile($receiptId, null);
            $stream = fopen($file['path'], 'rb');
            if ($stream === false) {
                throw new ApiException('خطا در خواندن فایل رسید', 500, 'FILE_ERROR');
            }
            return $response
                ->withHeader('Content-Type', $file['mime'])
                ->withHeader('Content-Disposition', 'inline; filename="' . $file['filename'] . '"')
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withBody(new \Slim\Psr7\Stream($stream));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/tuition/receipts/{id}/approve
     */
    public function approveReceipt(Request $request, Response $response, array $args): Response
    {
        $receiptId = (int) ($args['id'] ?? 0);
        try {
            $receiptService = new TuitionReceiptService(null, $this->service());
            $data = $receiptService->approveReceipt($receiptId, $this->extractActor($request));
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/tuition/receipts/{id}/reject
     */
    public function rejectReceipt(Request $request, Response $response, array $args): Response
    {
        $receiptId = (int) ($args['id'] ?? 0);
        $body = $request->getParsedBody();
        $reason = is_array($body) && isset($body['reason']) && is_string($body['reason']) ? $body['reason'] : '';
        try {
            $receiptService = new TuitionReceiptService(null, $this->service());
            $data = $receiptService->rejectReceipt($receiptId, $reason, $this->extractActor($request));
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
