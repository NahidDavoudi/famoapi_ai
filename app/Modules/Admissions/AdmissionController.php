<?php
declare(strict_types=1);

namespace App\Modules\Admissions;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

class AdmissionController
{
    public function __construct(private AdmissionService $service)
    {
    }

    /**
     * GET /api/v1/public/admissions
     */
    #[OA\Get(
        path: '/api/v1/public/admissions',
        tags: ['Admissions'],
        summary: 'List published admissions (achievers)',
        operationId: 'admissionsListPublic',
        security: [],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
            new OA\Parameter(name: 'group_by', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['year'])),
            new OA\Parameter(name: 'year', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1380, maximum: 1450)),
            new OA\Parameter(name: 'exam_type', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['konkur', 'tizhooshan', 'nemoone', 'olympiad', 'other'])),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'featured', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Published admissions (optionally grouped by year)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listPublic(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = (int) ($params['per_page'] ?? $params['perPage'] ?? 50);
        $groupByYear = isset($params['group_by']) && strtolower(trim((string) $params['group_by'])) === 'year';

        try {
            $result = $this->service->listPublic($params, $page, $perPage, $groupByYear);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $result['data'], $result['pagination']);
    }

    /**
     * GET /api/v1/admissions (Admin)
     */
    #[OA\Get(
        path: '/api/v1/admissions',
        tags: ['Admissions'],
        summary: 'List admissions (admin)',
        operationId: 'admissionsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
            new OA\Parameter(name: 'year', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1380, maximum: 1450)),
            new OA\Parameter(name: 'exam_type', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['konkur', 'tizhooshan', 'nemoone', 'olympiad', 'other'])),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'featured', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['draft', 'published'])),
            new OA\Parameter(name: 'consent_confirmed', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'q', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sort', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['jalali_year', 'student_name', 'display_order', 'status', 'created_at', 'published_at'])),
            new OA\Parameter(name: 'order', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['asc', 'desc'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Admissions', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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
            $result = $this->service->list($params, $page, $perPage, $params);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $result['items'], $result['pagination']);
    }

    /**
     * GET /api/v1/admissions/{id} (Admin)
     */
    #[OA\Get(
        path: '/api/v1/admissions/{id}',
        tags: ['Admissions'],
        summary: 'Get an admission (admin)',
        operationId: 'admissionsGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The admission', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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
     * POST /api/v1/admissions (Admin)
     */
    #[OA\Post(
        path: '/api/v1/admissions',
        tags: ['Admissions'],
        summary: 'Create an admission (admin)',
        operationId: 'admissionsCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_name', 'jalali_year', 'result_title'],
                properties: [
                    new OA\Property(property: 'student_name', type: 'string', maxLength: 150),
                    new OA\Property(property: 'jalali_year', type: 'integer', minimum: 1380, maximum: 1450),
                    new OA\Property(property: 'result_title', type: 'string', maxLength: 255),
                    new OA\Property(property: 'exam_type', type: 'string', enum: ['konkur', 'tizhooshan', 'nemoone', 'olympiad', 'other'], nullable: true),
                    new OA\Property(property: 'field', type: 'string', maxLength: 60, nullable: true),
                    new OA\Property(property: 'rank_value', type: 'string', maxLength: 50, nullable: true),
                    new OA\Property(property: 'quote', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'consent_confirmed', type: 'boolean', nullable: true, description: 'Required to publish the record.'),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'published'], nullable: true),
                    new OA\Property(property: 'image', type: 'string', nullable: true, description: 'Image URL or uploaded path.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Admission created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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

        $image = $this->uploadedImageFromRequest($request);
        if ($image !== null) {
            $data['image'] = $image;
        }

        try {
            $created = $this->service->create($data, $this->actorUserId($request));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $created, null, 201);
    }

    /**
     * PUT / PATCH / POST /api/v1/admissions/{id} (Admin)
     */
    #[OA\Put(
        path: '/api/v1/admissions/{id}',
        tags: ['Admissions'],
        summary: 'Update an admission (admin)',
        operationId: 'admissionsUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'student_name', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'jalali_year', type: 'integer', minimum: 1380, maximum: 1450, nullable: true),
                    new OA\Property(property: 'exam_type', type: 'string', enum: ['konkur', 'tizhooshan', 'nemoone', 'olympiad', 'other'], nullable: true),
                    new OA\Property(property: 'field', type: 'string', maxLength: 60, nullable: true),
                    new OA\Property(property: 'result_title', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'rank_value', type: 'string', maxLength: 50, nullable: true),
                    new OA\Property(property: 'quote', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'consent_confirmed', type: 'boolean', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'published'], nullable: true),
                    new OA\Property(property: 'remove_image', type: 'boolean', nullable: true),
                    new OA\Property(property: 'image', type: 'string', nullable: true, description: 'Image URL or uploaded path.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Admission updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/admissions/{id}',
        tags: ['Admissions'],
        summary: 'Partially update an admission (admin)',
        operationId: 'admissionsUpdatePatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'student_name', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'jalali_year', type: 'integer', minimum: 1380, maximum: 1450, nullable: true),
                    new OA\Property(property: 'exam_type', type: 'string', enum: ['konkur', 'tizhooshan', 'nemoone', 'olympiad', 'other'], nullable: true),
                    new OA\Property(property: 'field', type: 'string', maxLength: 60, nullable: true),
                    new OA\Property(property: 'result_title', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'rank_value', type: 'string', maxLength: 50, nullable: true),
                    new OA\Property(property: 'quote', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'consent_confirmed', type: 'boolean', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'published'], nullable: true),
                    new OA\Property(property: 'remove_image', type: 'boolean', nullable: true),
                    new OA\Property(property: 'image', type: 'string', nullable: true, description: 'Image URL or uploaded path.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Admission updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/admissions/{id}',
        tags: ['Admissions'],
        summary: 'Update an admission (admin)',
        operationId: 'admissionsUpdatePost',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'student_name', type: 'string', maxLength: 150, nullable: true),
                    new OA\Property(property: 'jalali_year', type: 'integer', minimum: 1380, maximum: 1450, nullable: true),
                    new OA\Property(property: 'exam_type', type: 'string', enum: ['konkur', 'tizhooshan', 'nemoone', 'olympiad', 'other'], nullable: true),
                    new OA\Property(property: 'field', type: 'string', maxLength: 60, nullable: true),
                    new OA\Property(property: 'result_title', type: 'string', maxLength: 255, nullable: true),
                    new OA\Property(property: 'rank_value', type: 'string', maxLength: 50, nullable: true),
                    new OA\Property(property: 'quote', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'display_order', type: 'integer', nullable: true),
                    new OA\Property(property: 'is_featured', type: 'boolean', nullable: true),
                    new OA\Property(property: 'consent_confirmed', type: 'boolean', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'published'], nullable: true),
                    new OA\Property(property: 'remove_image', type: 'boolean', nullable: true),
                    new OA\Property(property: 'image', type: 'string', nullable: true, description: 'Image URL or uploaded path.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Admission updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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

        $image = $this->uploadedImageFromRequest($request);
        if ($image !== null) {
            $data['image'] = $image;
        }

        try {
            $updated = $this->service->update((int) $args['id'], $data, $this->actorUserId($request));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $updated);
    }

    /**
     * PATCH / PUT /api/v1/admissions/{id}/status (Admin)
     */
    #[OA\Put(
        path: '/api/v1/admissions/{id}/status',
        tags: ['Admissions'],
        summary: 'Update an admission status (admin)',
        operationId: 'admissionsUpdateStatus',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['status'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'published']),
                    new OA\Property(property: 'consent_confirmed', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Admission status updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    #[OA\Patch(
        path: '/api/v1/admissions/{id}/status',
        tags: ['Admissions'],
        summary: 'Update an admission status (admin)',
        operationId: 'admissionsUpdateStatusPatch',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['status'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: ['draft', 'published']),
                    new OA\Property(property: 'consent_confirmed', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Admission status updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function updateStatus(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        $data = is_array($body) ? $body : [];

        if (!isset($data['status']) || !is_string($data['status']) || trim($data['status']) === '') {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'فیلد وضعیت (status) الزامی است', 422);
        }

        $consent = null;
        if (array_key_exists('consent_confirmed', $data)) {
            $raw = $data['consent_confirmed'];
            if (is_bool($raw)) {
                $consent = $raw;
            } elseif ($raw === 1 || $raw === '1' || $raw === 'true') {
                $consent = true;
            } elseif ($raw === 0 || $raw === '0' || $raw === 'false') {
                $consent = false;
            } else {
                return ResponseHelper::error($response, 'VALIDATION_ERROR', 'مقدار consent_confirmed معتبر نیست', 422);
            }
        }

        try {
            $updated = $this->service->updateStatus(
                (int) $args['id'],
                $data['status'],
                $consent,
                $this->actorUserId($request)
            );
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }

        return ResponseHelper::json($response, $updated);
    }

    /**
     * DELETE /api/v1/admissions/{id} (Admin)
     */
    #[OA\Delete(
        path: '/api/v1/admissions/{id}',
        tags: ['Admissions'],
        summary: 'Delete an admission (admin)',
        operationId: 'admissionsDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Admission deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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

    private function uploadedImageFromRequest(Request $request): ?UploadedFileInterface
    {
        $files = $request->getUploadedFiles();
        foreach (['image', 'photo', 'avatar'] as $key) {
            if (($files[$key] ?? null) instanceof UploadedFileInterface && $files[$key]->getError() !== UPLOAD_ERR_NO_FILE) {
                return $files[$key];
            }
        }
        return null;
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
