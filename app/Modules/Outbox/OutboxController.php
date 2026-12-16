<?php

namespace App\Modules\Outbox;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Module 4: outbox pull/report endpoints for the bot host. Service-key
 * protected (the bot worker is a trusted transport, not an acting user).
 */
class OutboxController
{
    public function __construct(private OutboxService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/bot/outbox/claim',
        tags: ['BotOutbox'],
        summary: 'Claim a batch of pending outbox items for a worker',
        operationId: 'botOutboxClaim',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'limit', type: 'integer', minimum: 1, maximum: 50, default: 10),
                    new OA\Property(property: 'worker_id', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The worker id and the claimed items', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function claim(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        if (isset($body['limit']) && $body['limit'] !== '') {
            $validator->positiveInt('limit', 'تعداد آیتم‌ها', $body['limit']);
        }
        if (isset($body['worker_id']) && $body['worker_id'] !== null) {
            $validator->string('worker_id', 'شناسه کارگر', $body['worker_id']);
        }
        $validator->validateOrThrow();

        $limit = (int) ($body['limit'] ?? 10);
        $workerId = isset($body['worker_id']) ? (string) $body['worker_id'] : null;

        return ResponseHelper::json($response, $this->service->claim($limit, $workerId));
    }

    #[OA\Post(
        path: '/api/v1/bot/outbox/report',
        tags: ['BotOutbox'],
        summary: 'Report send results for claimed outbox items',
        operationId: 'botOutboxReport',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['worker_id', 'results'],
                properties: [
                    new OA\Property(property: 'worker_id', type: 'string'),
                    new OA\Property(
                        property: 'results',
                        type: 'array',
                        items: new OA\Items(
                            properties: [
                                new OA\Property(property: 'id', type: 'integer'),
                                new OA\Property(property: 'status', type: 'string', enum: ['sent', 'blocked', 'failed']),
                                new OA\Property(property: 'telegram_message_id', type: 'string', nullable: true),
                                new OA\Property(property: 'error', type: 'string', nullable: true),
                            ],
                            type: 'object'
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Per-item processing results', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function report(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('worker_id', 'شناسه کارگر', $body['worker_id'] ?? null)
            ->string('worker_id', 'شناسه کارگر', $body['worker_id'] ?? null);

        if (!array_key_exists('results', $body) || !is_array($body['results'])) {
            $validator->addError('results', 'فهرست نتایج نامعتبر است');
        }
        $validator->validateOrThrow();

        $workerId = trim((string) $body['worker_id']);
        $results = $body['results'];

        return ResponseHelper::json($response, $this->service->report($workerId, $results));
    }
}
