<?php

namespace App\Modules\Courses;

use App\Core\Validator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class CourseController
{
    public function __construct(private CourseService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/courses',
        tags: ['Courses'],
        summary: 'List courses',
        operationId: 'coursesList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of courses', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = (int) ($params['page'] ?? 1);
        $perPage = (int) ($params['perPage'] ?? 20);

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
        path: '/api/v1/courses',
        tags: ['Courses'],
        summary: 'Create a course',
        operationId: 'coursesCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'icon', type: 'string', nullable: true),
                    new OA\Property(property: 'gradient_color_from', type: 'string', nullable: true),
                    new OA\Property(property: 'gradient_color_to', type: 'string', nullable: true),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'price', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', minimum: 0, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Course created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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
            ->required('name', 'نام دوره', $body['name'] ?? null)
            ->string('name', 'نام دوره', $body['name'] ?? null)
            ->maxLength('name', 'نام دوره', $body['name'] ?? null, 150)
            ->string('icon', 'آیکون', $body['icon'] ?? null)
            ->string('gradient_color_from', 'رنگ شروع گرادیان', $body['gradient_color_from'] ?? null)
            ->string('gradient_color_to', 'رنگ پایان گرادیان', $body['gradient_color_to'] ?? null)
            ->string('description', 'توضیحات', $body['description'] ?? null)
            ->integer('price', 'قیمت دوره', $body['price'] ?? null, 0)
            ->integer('display_order', 'ترتیب نمایش', $body['display_order'] ?? null, 0);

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
        $backgroundImage = null;
        if (($files['background_image'] ?? null) instanceof \Psr\Http\Message\UploadedFileInterface) {
            $backgroundImage = $files['background_image'];
        }

        try {
            $result = $this->service->create([
                'name'                => $body['name'],
                'icon'                => $body['icon'] ?? null,
                'gradient_color_from' => $body['gradient_color_from'] ?? null,
                'gradient_color_to'   => $body['gradient_color_to'] ?? null,
                'background_image'    => $backgroundImage,
                'description'         => $body['description'] ?? null,
                'price'               => isset($body['price']) && $body['price'] !== '' ? (int) $body['price'] : 0,
                'display_order'       => isset($body['display_order']) && $body['display_order'] !== '' ? (int) $body['display_order'] : 0,
            ]);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'CREATION_ERROR',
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
        path: '/api/v1/courses/{id}',
        tags: ['Courses'],
        summary: 'Get a single course',
        operationId: 'coursesGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The course', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function get(Request $request, Response $response, array $args): Response
    {
        try {
            $result = $this->service->get((int) $args['id']);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'NOT_FOUND',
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
        path: '/api/v1/courses/{id}',
        tags: ['Courses'],
        summary: 'Update a course',
        operationId: 'coursesUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'icon', type: 'string', nullable: true),
                    new OA\Property(property: 'gradient_color_from', type: 'string', nullable: true),
                    new OA\Property(property: 'gradient_color_to', type: 'string', nullable: true),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'price', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', minimum: 0, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Course updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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
                ->required('name', 'نام دوره', $body['name'])
                ->string('name', 'نام دوره', $body['name'])
                ->maxLength('name', 'نام دوره', $body['name'], 150);
            $data['name'] = $body['name'];
        }
        if (array_key_exists('icon', $body)) {
            $validator->string('icon', 'آیکون', $body['icon']);
            $data['icon'] = $body['icon'];
        }
        if (array_key_exists('gradient_color_from', $body)) {
            $validator->string('gradient_color_from', 'رنگ شروع گرادیان', $body['gradient_color_from']);
            $data['gradient_color_from'] = $body['gradient_color_from'];
        }
        if (array_key_exists('gradient_color_to', $body)) {
            $validator->string('gradient_color_to', 'رنگ پایان گرادیان', $body['gradient_color_to']);
            $data['gradient_color_to'] = $body['gradient_color_to'];
        }
        if (array_key_exists('description', $body)) {
            $validator->string('description', 'توضیحات', $body['description']);
            $data['description'] = $body['description'];
        }
        if (array_key_exists('price', $body) && $body['price'] !== null && $body['price'] !== '') {
            $validator->integer('price', 'قیمت دوره', $body['price'], 0);
            $data['price'] = (int) $body['price'];
        }
        if (array_key_exists('display_order', $body) && $body['display_order'] !== null && $body['display_order'] !== '') {
            $validator->integer('display_order', 'ترتیب نمایش', $body['display_order'], 0);
            $data['display_order'] = (int) $body['display_order'];
        }
        if (($files['background_image'] ?? null) instanceof \Psr\Http\Message\UploadedFileInterface) {
            $data['background_image'] = $files['background_image'];
        }

        if (empty($data)) {
            $validator->addError('body', 'حداقل یک فیلد معتبر برای ویرایش دوره الزامی است');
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
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'UPDATE_ERROR',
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
        path: '/api/v1/courses/{id}',
        tags: ['Courses'],
        summary: 'Delete a course',
        operationId: 'coursesDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Course deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service->delete((int) $args['id']);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'DELETE_ERROR',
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
}
