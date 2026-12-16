<?php

namespace App\Modules\ParentContacts;

use App\Core\ApiException;
use App\Core\PhoneNumber;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ParentContactController
{
    private const RELATIONSHIPS = ['father', 'mother', 'guardian', 'other'];

    public function __construct(private ParentContactService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/students/{studentId}/parent-contacts',
        tags: ['ParentContacts'],
        summary: 'List parent contacts for a student',
        operationId: 'parentContactsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Parent contacts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function list(Request $request, Response $response, array $args): Response
    {
        try {
            return $this->success($response, $this->service->list((int) $args['studentId']));
        } catch (ApiException $e) {
            return $this->failure($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/students/{studentId}/parent-contacts',
        tags: ['ParentContacts'],
        summary: 'Create a parent contact for a student',
        operationId: 'parentContactsCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['parent_name', 'relationship', 'phone'],
                properties: [
                    new OA\Property(property: 'parent_name', type: 'string'),
                    new OA\Property(property: 'relationship', type: 'string', enum: ['father', 'mother', 'guardian', 'other']),
                    new OA\Property(property: 'phone', type: 'string', example: '09123456789'),
                    new OA\Property(property: 'is_primary', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Parent contact created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function create(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $error = $this->validate($body, true);
        if ($error !== null) {
            return $this->validationFailure($response, $error);
        }

        try {
            $contact = $this->service->create((int) $args['studentId'], $this->validatedData($body));
            return $this->success($response, $contact, 201);
        } catch (ApiException $e) {
            return $this->failure($response, $e);
        }
    }

    #[OA\Put(
        path: '/api/v1/students/{studentId}/parent-contacts/{id}',
        tags: ['ParentContacts'],
        summary: 'Update a parent contact',
        operationId: 'parentContactsUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'parent_name', type: 'string'),
                    new OA\Property(property: 'relationship', type: 'string', enum: ['father', 'mother', 'guardian', 'other']),
                    new OA\Property(property: 'phone', type: 'string', example: '09123456789'),
                    new OA\Property(property: 'is_primary', type: 'boolean', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Parent contact updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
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
        $body = is_array($body) ? $body : [];
        $error = $this->validate($body, false);
        if ($error !== null) {
            return $this->validationFailure($response, $error);
        }

        try {
            $contact = $this->service->update(
                (int) $args['studentId'],
                (int) $args['id'],
                $this->validatedData($body)
            );
            return $this->success($response, $contact);
        } catch (ApiException $e) {
            return $this->failure($response, $e);
        }
    }

    #[OA\Delete(
        path: '/api/v1/students/{studentId}/parent-contacts/{id}',
        tags: ['ParentContacts'],
        summary: 'Delete a parent contact',
        operationId: 'parentContactsDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Parent contact deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service->delete((int) $args['studentId'], (int) $args['id']);
            return $this->success($response, null);
        } catch (ApiException $e) {
            return $this->failure($response, $e);
        }
    }

    private function validate(array $body, bool $creating): ?string
    {
        if ($creating && (!isset($body['parent_name']) || !is_string($body['parent_name']) || trim($body['parent_name']) === '')) {
            return 'نام والد الزامی است';
        }
        if ($creating && (!isset($body['relationship']) || !in_array($body['relationship'], self::RELATIONSHIPS, true))) {
            return 'نسبت والد نامعتبر است';
        }
        if ($creating && (!isset($body['phone']) || !is_string($body['phone']) || trim($body['phone']) === '')) {
            return 'شماره تماس الزامی است';
        }
        if (!$creating && $body === []) {
            return 'حداقل یک فیلد برای ویرایش الزامی است';
        }

        if (array_key_exists('parent_name', $body) && (!is_string($body['parent_name']) || trim($body['parent_name']) === '')) {
            return 'نام والد نمی‌تواند خالی باشد';
        }
        if (array_key_exists('relationship', $body) && !in_array($body['relationship'], self::RELATIONSHIPS, true)) {
            return 'نسبت والد نامعتبر است';
        }
        if (array_key_exists('phone', $body) && (!is_string($body['phone']) || trim($body['phone']) === '')) {
            return 'شماره تماس نمی‌تواند خالی باشد';
        }
        if (isset($body['phone']) && !PhoneNumber::isValid($body['phone'])) {
            return 'شماره تماس والد معتبر نیست (نمونه صحیح: 09123456789)';
        }
        if (array_key_exists('is_primary', $body) && !in_array($body['is_primary'], [true, false, 0, 1, '0', '1'], true)) {
            return 'مقدار مخاطب اصلی باید بولی باشد';
        }

        foreach (array_keys($body) as $field) {
            if (!in_array($field, ['parent_name', 'relationship', 'phone', 'is_primary'], true)) {
                return 'فیلد ارسالی پشتیبانی نمی‌شود';
            }
        }
        return null;
    }

    private function validatedData(array $body): array
    {
        $data = [];
        foreach (['parent_name', 'relationship', 'phone', 'is_primary'] as $field) {
            if (array_key_exists($field, $body)) {
                if ($field === 'phone') {
                    $data['phone'] = PhoneNumber::normalizeOrFail($body['phone'], 'شماره تماس والد معتبر نیست');
                } elseif ($field === 'parent_name') {
                    $data['parent_name'] = trim($body['parent_name']);
                } else {
                    $data[$field] = $body[$field];
                }
            }
        }
        if (array_key_exists('is_primary', $data)) {
            $data['is_primary'] = (bool) $data['is_primary'];
        }
        return $data;
    }

    private function success(Response $response, mixed $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data,
            'pagination' => null,
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function failure(Response $response, ApiException $exception): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'data' => null,
            'pagination' => null,
            'error' => ['code' => $exception->getErrorCode(), 'message' => $exception->getMessage()],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus($exception->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function validationFailure(Response $response, string $message): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'data' => null,
            'pagination' => null,
            'error' => ['code' => 'VALIDATION_ERROR', 'message' => $message],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
