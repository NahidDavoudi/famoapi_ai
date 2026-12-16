<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class SessionTemplateController
{
    public function __construct(private SessionTemplateService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/session-templates',
        tags: ['SessionTemplates'],
        summary: 'List session templates',
        operationId: 'sessionTemplatesList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'weekday', in: 'query', description: 'Filter by ISO weekday (1-7).', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 7)),
            new OA\Parameter(name: 'is_active', in: 'query', description: 'Filter by active flag.', schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List of session templates', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $weekday = isset($params['weekday']) && $params['weekday'] !== '' ? (int) $params['weekday'] : null;
        $activeOnly = null;
        if (isset($params['is_active']) && $params['is_active'] !== '') {
            $activeOnly = filter_var($params['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }

        return $this->json($response, 200, true, $this->service->list($weekday, $activeOnly));
    }

    #[OA\Get(
        path: '/api/v1/session-templates/{id}',
        tags: ['SessionTemplates'],
        summary: 'Get a session template',
        operationId: 'sessionTemplatesGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The session template', content: new OA\JsonContent(ref: '#/components/schemas/SessionTemplate')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function get(Request $request, Response $response, array $args): Response
    {
        try {
            $result = $this->service->get((int) $args['id']);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    #[OA\Post(
        path: '/api/v1/session-templates',
        tags: ['SessionTemplates'],
        summary: 'Create a session template',
        operationId: 'sessionTemplatesCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name', 'weekday'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', example: 'الگوی شنبه'),
                    new OA\Property(property: 'weekday', type: 'integer', minimum: 1, maximum: 7, description: 'ISO weekday (1=Monday .. 7=Sunday).'),
                    new OA\Property(property: 'is_active', type: 'boolean', default: true),
                    new OA\Property(property: 'student_ids', type: 'array', items: new OA\Items(type: 'integer')),
                    new OA\Property(property: 'classrooms', type: 'array', items: new OA\Items(
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'classroom_id', type: 'integer'),
                            new OA\Property(property: 'field', type: 'string'),
                            new OA\Property(property: 'sort_order', type: 'integer'),
                        ]
                    )),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Template created', content: new OA\JsonContent(ref: '#/components/schemas/SessionTemplate')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function create(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->create($body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 201, true, $result);
    }

    #[OA\Put(
        path: '/api/v1/session-templates/{id}',
        tags: ['SessionTemplates'],
        summary: 'Update a session template',
        operationId: 'sessionTemplatesUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'weekday', type: 'integer', minimum: 1, maximum: 7),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                    new OA\Property(property: 'student_ids', type: 'array', items: new OA\Items(type: 'integer')),
                    new OA\Property(property: 'classrooms', type: 'array', items: new OA\Items(
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'classroom_id', type: 'integer'),
                            new OA\Property(property: 'field', type: 'string'),
                            new OA\Property(property: 'sort_order', type: 'integer'),
                        ]
                    )),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Template updated', content: new OA\JsonContent(ref: '#/components/schemas/SessionTemplate')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/session-templates/{id}',
        tags: ['SessionTemplates'],
        summary: 'Partially update a session template',
        operationId: 'sessionTemplatesPatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'weekday', type: 'integer', minimum: 1, maximum: 7),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                    new OA\Property(property: 'student_ids', type: 'array', items: new OA\Items(type: 'integer')),
                    new OA\Property(property: 'classrooms', type: 'array', items: new OA\Items(
                        type: 'object',
                        properties: [
                            new OA\Property(property: 'classroom_id', type: 'integer'),
                            new OA\Property(property: 'field', type: 'string'),
                            new OA\Property(property: 'sort_order', type: 'integer'),
                        ]
                    )),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Template updated', content: new OA\JsonContent(ref: '#/components/schemas/SessionTemplate')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function update(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->update((int) $args['id'], $body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    #[OA\Delete(
        path: '/api/v1/session-templates/{id}',
        tags: ['SessionTemplates'],
        summary: 'Delete a session template',
        operationId: 'sessionTemplatesDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Template deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service->delete((int) $args['id']);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, null);
    }

    private function json(Response $response, int $status, bool $success, mixed $data, ?array $error = null): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => $success,
            'data'       => $data,
            'pagination' => null,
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
