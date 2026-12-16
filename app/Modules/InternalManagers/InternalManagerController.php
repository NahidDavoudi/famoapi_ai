<?php

declare(strict_types=1);

namespace App\Modules\InternalManagers;

use App\Core\ApiException;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class InternalManagerController
{
    public function __construct(private InternalManagerService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/admin/internal-managers',
        tags: ['InternalManagers'],
        summary: 'List internal manager accounts',
        operationId: 'internalManagersList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'List of internal manager accounts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        return $this->json($response, 200, true, $this->service->list());
    }

    #[OA\Post(
        path: '/api/v1/admin/internal-managers',
        tags: ['InternalManagers'],
        summary: 'Create an internal manager account',
        operationId: 'internalManagersCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['full_name', 'phone'],
                properties: [
                    new OA\Property(property: 'full_name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Internal manager created; initial password returned once', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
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
        path: '/api/v1/admin/internal-managers/{id}',
        tags: ['InternalManagers'],
        summary: 'Update an internal manager account',
        operationId: 'internalManagersUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'full_name', type: 'string', nullable: true),
                    new OA\Property(property: 'phone', type: 'string', nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Internal manager updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/admin/internal-managers/{id}',
        tags: ['InternalManagers'],
        summary: 'Partially update an internal manager account',
        operationId: 'internalManagersUpdatePatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'full_name', type: 'string', nullable: true),
                    new OA\Property(property: 'phone', type: 'string', nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Internal manager updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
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

    #[OA\Post(
        path: '/api/v1/admin/internal-managers/{id}/reset-password',
        tags: ['InternalManagers'],
        summary: 'Reset an internal manager password',
        operationId: 'internalManagersResetPassword',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'password', type: 'string', format: 'password', nullable: true, minLength: 6, maxLength: 100),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Password reset; new password returned once', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function resetPassword(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        $customPassword = isset($body['password']) && is_string($body['password']) ? $body['password'] : null;

        try {
            $result = $this->service->resetPassword((int) $args['id'], $customPassword);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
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
