<?php

namespace App\Modules\Blog;

use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class BlogController
{
    private BlogService $service;

    public function __construct()
    {
        $this->service = new BlogService();
    }

    #[OA\Get(
        path: '/api/v1/public/blog/posts',
        tags: ['Blog'],
        summary: 'List published blog posts',
        operationId: 'blogGetPosts',
        security: [],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Published blog posts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getPosts(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();

        $validator = new \App\Core\Validator();
        if (isset($params['page']) && $params['page'] !== '') {
            $validator->positiveInt('page', 'شماره صفحه', $params['page']);
        }
        if (isset($params['per_page']) && $params['per_page'] !== '') {
            $validator->intRange('per_page', 'تعداد در هر صفحه', $params['per_page'], 1, 50);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => $validator->firstError()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422);
        }

        $page = (int) ($params['page'] ?? 1);
        $perPage = (int) ($params['per_page'] ?? 20);

        $result = $this->service->getPublishedPosts($page, $perPage);
        $cacheTtl = $this->service->getPublicCacheTtl(300);

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => ['posts' => $result['posts']],
            'pagination' => $result['pagination'],
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $cacheTtl < 300
            ? $response->withHeader('Cache-Control', "public, max-age={$cacheTtl}")
            : $response;
    }

    #[OA\Get(
        path: '/api/v1/public/blog/categories/{category}/posts',
        tags: ['Blog'],
        summary: 'List published blog posts in a category',
        operationId: 'blogGetPostsByCategory',
        security: [],
        parameters: [
            new OA\Parameter(name: 'category', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Published blog posts in the category', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getPostsByCategory(Request $request, Response $response, array $args): Response
    {
        $params = $request->getQueryParams();
        $category = isset($args['category']) ? trim((string) $args['category']) : '';

        $validator = new \App\Core\Validator();
        $validator
            ->required('category', 'دسته‌بندی', $category)
            ->string('category', 'دسته‌بندی', $category)
            ->maxLength('category', 'دسته‌بندی', $category, 100);

        if (isset($params['page']) && $params['page'] !== '') {
            $validator->positiveInt('page', 'شماره صفحه', $params['page']);
        }
        if (isset($params['per_page']) && $params['per_page'] !== '') {
            $validator->intRange('per_page', 'تعداد در هر صفحه', $params['per_page'], 1, 50);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => $validator->firstError()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422);
        }

        $page = (int) ($params['page'] ?? 1);
        $perPage = (int) ($params['per_page'] ?? 20);

        $result = $this->service->getPostsByCategory($category, $page, $perPage);
        $cacheTtl = $this->service->getPublicCacheTtl(300);

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => ['posts' => $result['posts']],
            'pagination' => $result['pagination'],
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $cacheTtl < 300
            ? $response->withHeader('Cache-Control', "public, max-age={$cacheTtl}")
            : $response;
    }

    #[OA\Get(
        path: '/api/v1/public/blog/posts/{slug}',
        tags: ['Blog'],
        summary: 'Get a published blog post by slug',
        operationId: 'blogGetPost',
        security: [],
        parameters: [
            new OA\Parameter(name: 'slug', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The blog post', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getPost(Request $request, Response $response, array $args): Response
    {
        $slug = isset($args['slug']) ? trim((string) $args['slug']) : '';

        $validator = new \App\Core\Validator();
        $validator
            ->required('slug', 'نامک پست', $slug)
            ->string('slug', 'نامک پست', $slug)
            ->maxLength('slug', 'نامک پست', $slug, 255);

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => $validator->firstError()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422);
        }

        $post = $this->service->getPost($slug);

        if (!$post) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'NOT_FOUND', 'message' => 'پست مورد نظر یافت نشد'],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(404);
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => ['post' => $post],
            'pagination' => null,
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response;
    }

    #[OA\Get(
        path: '/api/v1/public/blog/categories',
        tags: ['Blog'],
        summary: 'List public blog categories',
        operationId: 'blogGetCategories',
        security: [],
        responses: [
            new OA\Response(response: 200, description: 'Blog categories', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    #[OA\Get(
        path: '/api/v1/blog/categories',
        tags: ['Blog'],
        summary: 'List blog categories (admin)',
        operationId: 'blogGetCategoriesAdmin',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Blog categories', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getCategories(Request $request, Response $response): Response
    {
        $result = $this->service->getCategories();
        $cacheTtl = $this->service->getPublicCacheTtl(300);

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $result['categories'],
            'pagination' => null,
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $cacheTtl < 300
            ? $response->withHeader('Cache-Control', "public, max-age={$cacheTtl}")
            : $response;
    }

    #[OA\Get(
        path: '/api/v1/blog/posts',
        tags: ['Blog'],
        summary: 'List all blog posts (admin)',
        operationId: 'blogGetAllPosts',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
            new OA\Parameter(name: 'sort', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['published_at', 'title', 'views', 'status'])),
            new OA\Parameter(name: 'order', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'All blog posts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getAllPosts(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = (int) ($params['page'] ?? 1);
        $perPage = (int) ($params['per_page'] ?? 20);

        $result = $this->service->getAllPosts($page, $perPage, $params);

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => ['posts' => $result['posts']],
            'pagination' => $result['pagination'],
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response;
    }

    #[OA\Get(
        path: '/api/v1/blog/posts/{id}',
        tags: ['Blog'],
        summary: 'Get a blog post by id (admin)',
        operationId: 'blogGetPostById',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The blog post', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getPostById(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $post = $this->service->getPostById($id);

        if (!$post) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'NOT_FOUND', 'message' => 'پست مورد نظر یافت نشد'],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(404);
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => ['post' => $post],
            'pagination' => null,
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response;
    }

    #[OA\Post(
        path: '/api/v1/blog/images',
        tags: ['Blog'],
        summary: 'Upload an image for a blog post cover or body (admin)',
        operationId: 'blogUploadImage',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    required: ['image'],
                    properties: [
                        new OA\Property(property: 'image', type: 'string', format: 'binary'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Image uploaded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 400, description: 'Upload failed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function uploadImage(Request $request, Response $response): Response
    {
        $files = $request->getUploadedFiles();
        $file = $files['image'] ?? $files['file'] ?? null;

        if (!$file instanceof \Psr\Http\Message\UploadedFileInterface) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'انتخاب فایل تصویر الزامی است'],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422);
        }

        try {
            $result = $this->service->uploadImage($file);
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => $result,
                'pagination' => null,
                'error' => null,
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(201);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => $e->getErrorCode(), 'message' => $e->getMessage()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/blog/posts',
        tags: ['Blog'],
        summary: 'Create a blog post (admin)',
        operationId: 'blogCreatePost',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['title'],
                properties: [
                    new OA\Property(property: 'title', type: 'string'),
                    new OA\Property(property: 'slug', type: 'string', nullable: true),
                    new OA\Property(property: 'content', type: 'string', nullable: true),
                    new OA\Property(property: 'excerpt', type: 'string', nullable: true),
                    new OA\Property(property: 'category', type: 'string', nullable: true),
                    new OA\Property(property: 'category_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'author_name', type: 'string', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'scheduled', 'published'], nullable: true),
                    new OA\Property(property: 'is_published', type: 'boolean', nullable: true),
                    new OA\Property(property: 'published_at', type: 'string', format: 'date-time', nullable: true, description: 'ISO-8601 datetime (with offset or UTC) or naive UTC `Y-m-d H:i:s` for immediate or scheduled publication.'),
                    new OA\Property(property: 'cover_image', type: 'string', nullable: true, description: 'Cover image URL or previously uploaded path.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Blog post created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function createPost(Request $request, Response $response): Response
    {
        $data  = $request->getParsedBody() ?? [];
        $files = $request->getUploadedFiles();

        $validator = new \App\Core\Validator();
        $validator
            ->required('title', 'عنوان پست', $data['title'] ?? null)
            ->string('title', 'عنوان پست', $data['title'] ?? null)
            ->maxLength('title', 'عنوان پست', $data['title'] ?? null, 255)
            ->string('slug', 'نامک (Slug)', $data['slug'] ?? null)
            ->string('content', 'محتوای پست', $data['content'] ?? null)
            ->string('excerpt', 'خلاصه پست', $data['excerpt'] ?? null)
            ->string('category', 'دسته‌بندی', $data['category'] ?? null)
            ->string('author_name', 'نام نویسنده', $data['author_name'] ?? null)
            ->maxLength('author_name', 'نام نویسنده', $data['author_name'] ?? null, 150)
            ->string('status', 'وضعیت انتشار', $data['status'] ?? null);

        if (isset($data['category_id']) && $data['category_id'] !== '' && $data['category_id'] !== null) {
            $validator->positiveInt('category_id', 'شناسه دسته‌بندی', $data['category_id']);
        }

        if (isset($data['status']) && $data['status'] !== '') {
            $validator->inArray('status', 'وضعیت انتشار', $data['status'], ['draft', 'scheduled', 'published']);
        }

        if (array_key_exists('published_at', $data) && $data['published_at'] !== null && $data['published_at'] !== '') {
            try {
                $data['published_at'] = BlogPost::normalizePublishedAt($data['published_at']);
            } catch (\InvalidArgumentException $e) {
                $validator->addError($e->getMessage());
            }
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => $validator->firstError()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422);
        }

        if (($files['cover_image_file'] ?? null) instanceof \Psr\Http\Message\UploadedFileInterface) {
            $data['cover_image_file'] = $files['cover_image_file'];
        }

        try {
            $result = $this->service->createPost($data);
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => $result,
                'pagination' => null,
                'error' => null,
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(201);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => $e->getErrorCode(), 'message' => $e->getMessage()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus());
        }
    }

    #[OA\Put(
        path: '/api/v1/blog/posts/{id}',
        tags: ['Blog'],
        summary: 'Update a blog post (admin)',
        operationId: 'blogUpdatePost',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'title', type: 'string', nullable: true),
                    new OA\Property(property: 'slug', type: 'string', nullable: true),
                    new OA\Property(property: 'content', type: 'string', nullable: true),
                    new OA\Property(property: 'excerpt', type: 'string', nullable: true),
                    new OA\Property(property: 'category', type: 'string', nullable: true),
                    new OA\Property(property: 'category_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'author_name', type: 'string', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'scheduled', 'published'], nullable: true),
                    new OA\Property(property: 'is_published', type: 'boolean', nullable: true),
                    new OA\Property(property: 'published_at', type: 'string', format: 'date-time', nullable: true, description: 'ISO-8601 datetime (with offset or UTC) or naive UTC `Y-m-d H:i:s` for immediate or scheduled publication.'),
                    new OA\Property(property: 'cover_image', type: 'string', nullable: true, description: 'Cover image URL or previously uploaded path.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Blog post updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function updatePost(Request $request, Response $response, array $args): Response
    {
        $id    = (int) ($args['id'] ?? 0);
        $data  = $request->getParsedBody() ?? [];
        $files = $request->getUploadedFiles();

        if (($files['cover_image_file'] ?? null) instanceof \Psr\Http\Message\UploadedFileInterface) {
            $data['cover_image_file'] = $files['cover_image_file'];
        }

        $validator = new \App\Core\Validator();
        if (array_key_exists('title', $data)) {
            $validator
                ->required('title', 'عنوان پست', $data['title'])
                ->string('title', 'عنوان پست', $data['title'])
                ->maxLength('title', 'عنوان پست', $data['title'], 255);
        }
        if (array_key_exists('author_name', $data)) {
            $validator
                ->string('author_name', 'نام نویسنده', $data['author_name'])
                ->maxLength('author_name', 'نام نویسنده', $data['author_name'], 150);
        }
        if (array_key_exists('category_id', $data) && $data['category_id'] !== '' && $data['category_id'] !== null) {
            $validator->positiveInt('category_id', 'شناسه دسته‌بندی', $data['category_id']);
        }
        if (array_key_exists('status', $data) && $data['status'] !== null && $data['status'] !== '') {
            $validator->inArray('status', 'وضعیت انتشار', $data['status'], ['draft', 'scheduled', 'published']);
        }
        if (array_key_exists('published_at', $data) && $data['published_at'] !== null && $data['published_at'] !== '') {
            try {
                $data['published_at'] = BlogPost::normalizePublishedAt($data['published_at']);
            } catch (\InvalidArgumentException $e) {
                $validator->addError($e->getMessage());
            }
        }
        if (empty($data)) {
            $validator->addError('body', 'حداقل یک فیلد برای ویرایش پست الزامی است');
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => $validator->firstError()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422);
        }

        try {
            $result = $this->service->updatePost($id, $data);
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => $result,
                'pagination' => null,
                'error' => null,
            ], JSON_UNESCAPED_UNICODE));
            return $response;
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => $e->getErrorCode(), 'message' => $e->getMessage()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus());
        }
    }

    #[OA\Delete(
        path: '/api/v1/blog/posts/{id}',
        tags: ['Blog'],
        summary: 'Delete a blog post (admin)',
        operationId: 'blogDeletePost',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Blog post deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function deletePost(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);

        try {
            $this->service->deletePost($id);
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => null,
                'pagination' => null,
                'error' => null,
            ], JSON_UNESCAPED_UNICODE));
            return $response;
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => ['code' => $e->getErrorCode(), 'message' => $e->getMessage()],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus());
        }
    }
}