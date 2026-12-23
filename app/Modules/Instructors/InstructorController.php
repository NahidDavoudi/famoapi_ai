<?php

namespace App\Modules\Instructors;

use App\Core\ApiException;
use App\Core\Validator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class InstructorController
{
    public function __construct(private InstructorService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/instructors',
        tags: ['Instructors'],
        summary: 'List instructors',
        operationId: 'instructorsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of instructors', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = (int) ($params['page'] ?? 1);
        $perPage = (int) ($params['per_page'] ?? $params['perPage'] ?? 20);

        $result = $this->service->list($page, $perPage);

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result['items'],
            'pagination' => $result['pagination'],
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/instructors',
        tags: ['Instructors'],
        summary: 'Create an instructor',
        operationId: 'instructorsCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'phone', type: 'string', nullable: true),
                    new OA\Property(property: 'title', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', minimum: 0, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Instructor created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function create(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('name', 'نام استاد', $body['name'] ?? null)
            ->string('name', 'نام استاد', $body['name'] ?? null)
            ->maxLength('name', 'نام استاد', $body['name'] ?? null, 150)
            ->string('title', 'عنوان استاد', $body['title'] ?? null)
            ->maxLength('title', 'عنوان استاد', $body['title'] ?? null, 150)
            ->string('description', 'توضیحات', $body['description'] ?? null)
            ->integer('display_order', 'ترتیب نمایش', $body['display_order'] ?? null, 0);

        if (isset($body['phone']) && $body['phone'] !== null && trim((string) $body['phone']) !== '') {
            $validator->phone('phone', 'شماره تلفن', $body['phone']);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $files = $request->getUploadedFiles();
        $image = null;
        if (($files['image'] ?? null) instanceof \Psr\Http\Message\UploadedFileInterface) {
            $image = $files['image'];
        }

        try {
            $result = $this->service->create([
                'name'          => $body['name'],
                'phone'         => $body['phone'] ?? null,
                'title'         => $body['title'] ?? 'مدرس',
                'description'   => $body['description'] ?? null,
                'image'         => $image,
                'display_order' => isset($body['display_order']) && $body['display_order'] !== '' ? (int) $body['display_order'] : 0,
            ]);
        } catch (ApiException $e) {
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

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(201)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Get(
        path: '/api/v1/instructors/{id}',
        tags: ['Instructors'],
        summary: 'Get a single instructor',
        operationId: 'instructorsGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The instructor', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function get(Request $request, Response $response, array $args): Response
    {
        try {
            $result = $this->service->get((int) $args['id']);
        } catch (ApiException $e) {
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

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Put(
        path: '/api/v1/instructors/{id}',
        tags: ['Instructors'],
        summary: 'Update an instructor',
        operationId: 'instructorsUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'phone', type: 'string', nullable: true),
                    new OA\Property(property: 'title', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Instructor updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/instructors/{id}',
        tags: ['Instructors'],
        summary: 'Update an instructor',
        operationId: 'instructorsUpdatePatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'phone', type: 'string', nullable: true),
                    new OA\Property(property: 'title', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Instructor updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/instructors/{id}',
        tags: ['Instructors'],
        summary: 'Update an instructor',
        operationId: 'instructorsUpdatePost',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'phone', type: 'string', nullable: true),
                    new OA\Property(property: 'title', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Instructor updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function update(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];
        $files = $request->getUploadedFiles();

        $validator = new Validator();
        $data = [];

        if (array_key_exists('name', $body)) {
            $validator
                ->required('name', 'نام استاد', $body['name'])
                ->string('name', 'نام استاد', $body['name'])
                ->maxLength('name', 'نام استاد', $body['name'], 150);
            $data['name'] = $body['name'];
        }
        if (array_key_exists('phone', $body)) {
            if ($body['phone'] !== null && trim((string) $body['phone']) !== '') {
                $validator->phone('phone', 'شماره تلفن', $body['phone']);
            }
            $data['phone'] = $body['phone'];
        }
        if (array_key_exists('title', $body)) {
            $validator->string('title', 'عنوان استاد', $body['title'])->maxLength('title', 'عنوان استاد', $body['title'], 150);
            $data['title'] = $body['title'];
        }
        if (array_key_exists('description', $body)) {
            $validator->string('description', 'توضیحات', $body['description']);
            $data['description'] = $body['description'];
        }
        if (array_key_exists('display_order', $body) && $body['display_order'] !== null && $body['display_order'] !== '') {
            $validator->integer('display_order', 'ترتیب نمایش', $body['display_order'], 0);
            $data['display_order'] = (int) $body['display_order'];
        }
        if (array_key_exists('is_active', $body)) {
            $data['is_active'] = $body['is_active'];
        }
        if (($files['image'] ?? null) instanceof \Psr\Http\Message\UploadedFileInterface) {
            $data['image'] = $files['image'];
        }

        if (empty($data)) {
            $validator->addError('body', 'حداقل یک فیلد معتبر برای ویرایش استاد الزامی است');
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        try {
            $result = $this->service->update((int) $args['id'], $data);
        } catch (ApiException $e) {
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

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Delete(
        path: '/api/v1/instructors/{id}',
        tags: ['Instructors'],
        summary: 'Delete an instructor',
        operationId: 'instructorsDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Instructor deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => null,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/instructors/{id}/account',
        tags: ['Instructors'],
        summary: 'Create an instructor account',
        description: 'Creates a login account for the instructor. Requires the instructor to have a phone number.',
        operationId: 'instructorsCreateAccount',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 201, description: 'Account created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function createAccount(Request $request, Response $response, array $args): Response
    {
        try {
            $result = $this->service->createAccount((int) $args['id']);
        } catch (ApiException $e) {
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

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(201)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/instructors/{id}/account/reset-password',
        tags: ['Instructors'],
        summary: 'Reset an instructor account password',
        description: 'Resets the instructor login password, optionally to a caller-supplied value.',
        operationId: 'instructorsResetAccountPassword',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'password', type: 'string', format: 'password', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Password reset', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function resetAccountPassword(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];
        $customPassword = isset($body['password']) && is_string($body['password']) ? $body['password'] : null;

        try {
            $result = $this->service->resetAccountPassword((int) $args['id'], $customPassword);
        } catch (ApiException $e) {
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

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
