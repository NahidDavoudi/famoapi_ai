<?php

namespace App\Modules\WeeklyPlans;

use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class PlanController
{
    public function __construct(private PlanService $service) {}

    private function ok(Response $response, mixed $data = null, int $status = 200): Response
    {
        $response->getBody()->write(json_encode([
            'success' => true, 'data' => $data, 'pagination' => null, 'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function fail(Response $response, \App\Core\ApiException $e): Response
    {
        $status = $e->getHttpStatus();
        $message = $e->getMessage();
        $response->getBody()->write(json_encode([
            'success' => false, 'data' => null, 'pagination' => null,
            'error' => ['code' => $e->getErrorCode(), 'message' => $message],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /** GET /plans?student_id=X — list a student's plans */
    #[OA\Get(
        path: '/api/v1/plans',
        tags: ['Plans'],
        summary: "List a student's weekly plans",
        operationId: 'plansGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Plan summaries for the student', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function get(Request $request, Response $response): Response
    {
        $studentId = (int) ($request->getQueryParams()['student_id'] ?? 0);
        try {
            return $this->ok($response, $this->service->listForStudent($studentId));
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    /** GET /plans/{id} — full plan with events and times */
    #[OA\Get(
        path: '/api/v1/plans/{id}',
        tags: ['Plans'],
        summary: 'Get a full plan with its events and times',
        operationId: 'plansGetOne',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The plan with student, times and events', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getOne(Request $request, Response $response, array $args): Response
    {
        try {
            return $this->ok($response, $this->service->getPlan((int) $args['id']));
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    /** POST /plans — create a full plan (or update when plan_id is supplied) */
    #[OA\Post(
        path: '/api/v1/plans',
        tags: ['Plans'],
        summary: 'Create a full weekly plan',
        operationId: 'plansSave',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['week_date'],
                properties: [
                    new OA\Property(property: 'plan_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'student_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'week_date', type: 'string', format: 'date', example: '2026-12-26'),
                    new OA\Property(property: 'weekly_notes', type: 'string', nullable: true),
                    new OA\Property(property: 'times', type: 'array', items: new OA\Items(type: 'object'), nullable: true),
                    new OA\Property(property: 'events', type: 'array', items: new OA\Items(type: 'object'), nullable: true),
                    new OA\Property(property: 'meta', type: 'object', nullable: true),
                    new OA\Property(property: 'expected_updated_at', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Plan updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 201, description: 'Plan created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 409, description: 'Conflict / duplicate week / student mismatch'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    private function validatePlanPayload(array $body): \App\Core\Validator
    {
        $validator = new \App\Core\Validator();

        if (isset($body['student_id']) && $body['student_id'] !== '' && $body['student_id'] !== null) {
            $validator->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id']);
        }
        if (isset($body['plan_id']) && $body['plan_id'] !== '' && $body['plan_id'] !== null) {
            $validator->positiveInt('plan_id', 'شناسه برنامه', $body['plan_id']);
        }

        $weekDate = $body['week_date'] ?? $body['week_start_date'] ?? ($body['meta']['date'] ?? null);
        $validator
            ->required('week_date', 'تاریخ شروع هفته', $weekDate)
            ->string('week_date', 'تاریخ شروع هفته', $weekDate)
            ->date('week_date', 'تاریخ شروع هفته', $weekDate);

        if (array_key_exists('times', $body) && $body['times'] !== null && !is_array($body['times'])) {
            $validator->addError('فهرست بازه‌های زمانی باید آرایه باشد');
        }
        if (array_key_exists('events', $body) && $body['events'] !== null && !is_array($body['events'])) {
            $validator->addError('فهرست رویدادها باید آرایه باشد');
        }
        if (array_key_exists('expected_updated_at', $body) && $body['expected_updated_at'] !== null && !is_string($body['expected_updated_at'])) {
            $validator->addError('مقدار expected_updated_at باید رشته متنی باشد');
        }

        return $validator;
    }

    public function save(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $validator = $this->validatePlanPayload($body);

        if (!$validator->passes()) {
            return $this->fail($response, new \App\Core\ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            $result = $this->service->saveFull($body);
            $status = ($result['action'] ?? 'created') === 'updated' ? 200 : 201;
            return $this->ok($response, $result, $status);
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    /** PUT /plans/{id} — update an existing plan */
    #[OA\Put(
        path: '/api/v1/plans/{id}',
        tags: ['Plans'],
        summary: 'Update an existing weekly plan',
        operationId: 'plansUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['week_date'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'week_date', type: 'string', format: 'date', example: '2026-12-26'),
                    new OA\Property(property: 'weekly_notes', type: 'string', nullable: true),
                    new OA\Property(property: 'times', type: 'array', items: new OA\Items(type: 'object'), nullable: true),
                    new OA\Property(property: 'events', type: 'array', items: new OA\Items(type: 'object'), nullable: true),
                    new OA\Property(property: 'meta', type: 'object', nullable: true),
                    new OA\Property(property: 'expected_updated_at', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Plan updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Conflict / student mismatch'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function update(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];
        $body['plan_id'] = (int) $args['id'];

        $validator = $this->validatePlanPayload($body);

        if (!$validator->passes()) {
            return $this->fail($response, new \App\Core\ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->saveFull($body));
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    /** DELETE /plans/{id} — delete a single plan */
    #[OA\Delete(
        path: '/api/v1/plans/{id}',
        tags: ['Plans'],
        summary: 'Delete a single plan',
        operationId: 'plansDeleteOne',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Plan deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function deleteOne(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service->deletePlan((int) $args['id']);
            return $this->ok($response);
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    /** DELETE /plans?student_id=X — clear every plan of a student */
    #[OA\Delete(
        path: '/api/v1/plans',
        tags: ['Plans'],
        summary: "Clear every plan of a student",
        operationId: 'plansClear',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Number of plans removed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function clear(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $body = $request->getParsedBody() ?? [];
        $studentId = (int) ($params['student_id'] ?? $body['student_id'] ?? 0);

        try {
            $deleted = $this->service->clearForStudent($studentId);
            return $this->ok($response, ['deleted' => $deleted, 'student_id' => $studentId]);
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/plans/templates',
        tags: ['Plans'],
        summary: 'List all plan templates',
        operationId: 'plansGetTemplates',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Plan templates', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getTemplates(Request $request, Response $response): Response
    {
        return $this->ok($response, $this->service->getTemplates());
    }

    #[OA\Get(
        path: '/api/v1/plans/templates/{id}',
        tags: ['Plans'],
        summary: 'Get a single plan template',
        operationId: 'plansGetTemplate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The plan template', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getTemplate(Request $request, Response $response, array $args): Response
    {
        $template = $this->service->getTemplate((int) $args['id']);
        if (!$template) {
            return $this->fail($response, new \App\Core\ApiException('قالب یافت نشد', 404, 'NOT_FOUND'));
        }
        return $this->ok($response, $template);
    }

    #[OA\Post(
        path: '/api/v1/plans/templates',
        tags: ['Plans'],
        summary: 'Create a plan template',
        operationId: 'plansSaveTemplate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'times', type: 'array', items: new OA\Items(type: 'object'), nullable: true),
                    new OA\Property(property: 'events', type: 'array', items: new OA\Items(type: 'object'), nullable: true),
                    new OA\Property(property: 'items', type: 'array', items: new OA\Items(type: 'object'), nullable: true),
                    new OA\Property(property: 'weekly_notes', type: 'string', nullable: true),
                    new OA\Property(property: 'student_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'week_date', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Template created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function saveTemplate(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('name', 'نام قالب', $body['name'] ?? null)
            ->string('name', 'نام قالب', $body['name'] ?? null)
            ->maxLength('name', 'نام قالب', $body['name'] ?? null, 150);

        $hasDays = isset($body['days']) && is_array($body['days']) && !empty($body['days']);
        $hasItems = isset($body['items']) && is_array($body['items']) && !empty($body['items']);
        $hasEvents = isset($body['events']) && is_array($body['events']) && !empty($body['events']);

        if (!$hasDays && !$hasItems && !$hasEvents) {
            $validator->addError('حداقل یک رویداد برای ذخیره قالب الزامی است');
        }

        if (!$validator->passes()) {
            return $this->fail($response, new \App\Core\ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        try {
            return $this->ok($response, $this->service->saveTemplate($body), 201);
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Delete(
        path: '/api/v1/plans/templates/{id}',
        tags: ['Plans'],
        summary: 'Delete a plan template',
        operationId: 'plansDeleteTemplate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Template deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function deleteTemplate(Request $request, Response $response, array $args): Response
    {
        try {
            if (!$this->service->deleteTemplate((int) $args['id'])) {
                return $this->fail($response, new \App\Core\ApiException('قالب یافت نشد', 404, 'NOT_FOUND'));
            }
            return $this->ok($response, ['deleted' => true]);
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/plans/templates/{id}/apply',
        tags: ['Plans'],
        summary: 'Apply a plan template to a student',
        operationId: 'plansApplyTemplate',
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
            new OA\Response(response: 200, description: 'Template applied; new plan created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function applyTemplate(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null);

        if (!$validator->passes()) {
            return $this->fail($response, new \App\Core\ApiException($validator->firstError(), 422, 'VALIDATION_ERROR'));
        }

        $studentId = (int) $body['student_id'];
        try {
            return $this->ok($response, $this->service->applyTemplate((int) $args['id'], $studentId));
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Get(
        path: '/api/v1/color-rules',
        tags: ['Plans'],
        summary: 'Get shared planner color and activity rules',
        operationId: 'colorRulesGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Shared color rules (or null if unset)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getColorRules(Request $request, Response $response): Response
    {
        try {
            return $this->ok($response, $this->service->getColorRules());
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Put(
        path: '/api/v1/color-rules',
        tags: ['Plans'],
        summary: 'Save shared planner color and activity rules',
        operationId: 'colorRulesSave',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['rules'],
                properties: [
                    new OA\Property(property: 'rules', type: 'object'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Shared color rules saved', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function saveColorRules(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $rawRules = array_key_exists('rules', $body) ? $body['rules'] : $body;
        $user = $request->getAttribute('user');
        $userId = is_object($user) && isset($user->sub) ? (int) $user->sub : (is_object($user) && isset($user->id) ? (int) $user->id : null);

        try {
            return $this->ok($response, $this->service->saveColorRules($rawRules, $userId));
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }

    #[OA\Delete(
        path: '/api/v1/color-rules',
        tags: ['Plans'],
        summary: 'Reset shared planner color and activity rules',
        operationId: 'colorRulesReset',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Shared color rules reset', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function resetColorRules(Request $request, Response $response): Response
    {
        try {
            return $this->ok($response, $this->service->resetColorRules());
        } catch (\App\Core\ApiException $e) {
            return $this->fail($response, $e);
        }
    }
}
