<?php
declare(strict_types=1);

namespace App\Modules\Testimonials;

use App\Core\ApiException;
use App\Core\ClientIp;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class TestimonialController
{
    public function __construct(private TestimonialService $service)
    {
    }

    /**
     * GET /api/v1/public/testimonials
     */
    #[OA\Get(
        path: '/api/v1/public/testimonials',
        tags: ['Testimonials'],
        summary: 'List approved public testimonials',
        operationId: 'testimonialsListPublic',
        security: [],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
            new OA\Parameter(name: 'role', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['student', 'parent', 'graduate', 'other'])),
            new OA\Parameter(name: 'featured', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'course_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Approved testimonials with summary', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listPublic(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = (int) ($params['per_page'] ?? $params['perPage'] ?? 20);

        try {
            $result = $this->service->listPublic($params, $page, $perPage);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $result['data'], $result['pagination']);
    }

    /**
     * POST /api/v1/public/testimonials
     */
    #[OA\Post(
        path: '/api/v1/public/testimonials',
        tags: ['Testimonials'],
        summary: 'Submit a testimonial from the public website',
        operationId: 'testimonialsSubmitPublic',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['author_name', 'rating', 'content'],
                properties: [
                    new OA\Property(property: 'author_name', type: 'string'),
                    new OA\Property(property: 'author_role', type: 'string', enum: ['student', 'parent', 'graduate', 'other'], nullable: true),
                    new OA\Property(property: 'author_meta', type: 'string', nullable: true),
                    new OA\Property(property: 'rating', type: 'integer', minimum: 1, maximum: 5),
                    new OA\Property(property: 'content', type: 'string', minLength: 10, maxLength: 1500),
                    new OA\Property(property: 'website', type: 'string', nullable: true, description: 'Honeypot field; must be left empty.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Testimonial submitted (pending moderation)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 409, description: 'Duplicate submission detected', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function submitPublic(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $data = is_array($body) ? $body : [];
        $clientIp = ClientIp::fromRequest($request) ?? ($_SERVER['REMOTE_ADDR'] ?? 'unknown');

        try {
            $created = $this->service->submitPublic($data, $clientIp);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $created, null, 201);
    }

    /**
     * GET /api/v1/testimonials (Admin)
     */
    #[OA\Get(
        path: '/api/v1/testimonials',
        tags: ['Testimonials'],
        summary: 'List testimonials (admin)',
        operationId: 'testimonialsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['pending', 'approved', 'rejected'])),
            new OA\Parameter(name: 'source', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['public_form', 'admin'])),
            new OA\Parameter(name: 'role', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['student', 'parent', 'graduate', 'other'])),
            new OA\Parameter(name: 'featured', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'course_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'rating', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 5)),
            new OA\Parameter(name: 'q', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sort', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['created_at', 'rating', 'display_order', 'status', 'author_name'])),
            new OA\Parameter(name: 'order', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Testimonials', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = (int) ($params['per_page'] ?? $params['perPage'] ?? 20);

        try {
            $result = $this->service->listAdmin($params, $page, $perPage, $params);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $result['items'], $result['pagination']);
    }

    /**
     * GET /api/v1/testimonials/{id} (Admin)
     */
    #[OA\Get(
        path: '/api/v1/testimonials/{id}',
        tags: ['Testimonials'],
        summary: 'Get a testimonial (admin)',
        operationId: 'testimonialsGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The testimonial', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function get(Request $request, Response $response, array $args): Response
    {
        try {
            $item = $this->service->get((int) $args['id']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $item);
    }

    /**
     * POST /api/v1/testimonials (Admin direct create, defaults to approved)
     */
    #[OA\Post(
        path: '/api/v1/testimonials',
        tags: ['Testimonials'],
        summary: 'Create a testimonial (admin)',
        operationId: 'testimonialsCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['author_name', 'content'],
                properties: [
                    new OA\Property(property: 'author_name', type: 'string'),
                    new OA\Property(property: 'author_role', type: 'string', enum: ['student', 'parent', 'graduate', 'other'], nullable: true),
                    new OA\Property(property: 'author_meta', type: 'string', nullable: true),
                    new OA\Property(property: 'rating', type: 'integer', minimum: 1, maximum: 5, nullable: true),
                    new OA\Property(property: 'content', type: 'string', minLength: 10, maxLength: 1500),
                    new OA\Property(property: 'course_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'approved', 'rejected'], nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'rejection_reason', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Testimonial created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function create(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $data = is_array($body) ? $body : [];

        try {
            $created = $this->service->createByAdmin($data, $this->actorUserId($request));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $created, null, 201);
    }

    /**
     * PUT / PATCH /api/v1/testimonials/{id} (Admin)
     */
    #[OA\Put(
        path: '/api/v1/testimonials/{id}',
        tags: ['Testimonials'],
        summary: 'Update a testimonial (admin)',
        operationId: 'testimonialsUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'author_name', type: 'string', nullable: true),
                    new OA\Property(property: 'author_role', type: 'string', enum: ['student', 'parent', 'graduate', 'other'], nullable: true),
                    new OA\Property(property: 'author_meta', type: 'string', nullable: true),
                    new OA\Property(property: 'rating', type: 'integer', minimum: 1, maximum: 5, nullable: true),
                    new OA\Property(property: 'content', type: 'string', minLength: 10, maxLength: 1500, nullable: true),
                    new OA\Property(property: 'course_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'approved', 'rejected'], nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'rejection_reason', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Testimonial updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/testimonials/{id}',
        tags: ['Testimonials'],
        summary: 'Partially update a testimonial (admin)',
        operationId: 'testimonialsUpdatePatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'author_name', type: 'string', nullable: true),
                    new OA\Property(property: 'author_role', type: 'string', enum: ['student', 'parent', 'graduate', 'other'], nullable: true),
                    new OA\Property(property: 'author_meta', type: 'string', nullable: true),
                    new OA\Property(property: 'rating', type: 'integer', minimum: 1, maximum: 5, nullable: true),
                    new OA\Property(property: 'content', type: 'string', minLength: 10, maxLength: 1500, nullable: true),
                    new OA\Property(property: 'course_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'approved', 'rejected'], nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'rejection_reason', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Testimonial updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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
        $data = is_array($body) ? $body : [];

        try {
            $updated = $this->service->update((int) $args['id'], $data, $this->actorUserId($request));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $updated);
    }

    /**
     * PATCH / PUT /api/v1/testimonials/{id}/moderate (Admin)
     */
    #[OA\Put(
        path: '/api/v1/testimonials/{id}/moderate',
        tags: ['Testimonials'],
        summary: 'Moderate a testimonial (admin)',
        operationId: 'testimonialsModerate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['status'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'approved', 'rejected']),
                    new OA\Property(property: 'rejection_reason', type: 'string', nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'course_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Testimonial moderated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/testimonials/{id}/moderate',
        tags: ['Testimonials'],
        summary: 'Moderate a testimonial (admin)',
        operationId: 'testimonialsModeratePatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['status'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'approved', 'rejected']),
                    new OA\Property(property: 'rejection_reason', type: 'string', nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'course_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Testimonial moderated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function moderate(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        $data = is_array($body) ? $body : [];

        try {
            $updated = $this->service->moderate((int) $args['id'], $data, $this->actorUserId($request));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $updated);
    }

    /**
     * POST /api/v1/testimonials/bulk-reject (Admin)
     */
    #[OA\Post(
        path: '/api/v1/testimonials/bulk-reject',
        tags: ['Testimonials'],
        summary: 'Bulk reject testimonials (admin)',
        operationId: 'testimonialsBulkReject',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['ids'],
                properties: [
                    new OA\Property(property: 'ids', type: 'array', items: new OA\Items(type: 'integer'), maxItems: 100, description: 'Positive testimonial ids to reject.'),
                    new OA\Property(property: 'rejection_reason', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Bulk rejection result', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function bulkReject(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $data = is_array($body) ? $body : [];

        try {
            $result = $this->service->bulkReject(
                $data['ids'] ?? null,
                $data['rejection_reason'] ?? null,
                $this->actorUserId($request)
            );
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $result);
    }

    /**
     * DELETE /api/v1/testimonials/{id} (Admin)
     */
    #[OA\Delete(
        path: '/api/v1/testimonials/{id}',
        tags: ['Testimonials'],
        summary: 'Delete a testimonial (admin)',
        operationId: 'testimonialsDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Testimonial deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service->delete((int) $args['id']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, null);
    }

    private function actorUserId(Request $request): ?int
    {
        $user = $request->getAttribute('user');
        if (is_object($user) && isset($user->sub)) {
            return (int) $user->sub;
        }
        return null;
    }
}
