<?php

namespace App\Modules\Broadcasts;

use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Module 5: supporter broadcast endpoints for the bot host. Service-key
 * protected and acting on behalf of the linked supporter.
 */
class BroadcastController
{
    public function __construct(private BroadcastService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/bot/broadcasts/preview',
        tags: ['BotBroadcasts'],
        summary: 'Preview the recipients of a supporter broadcast',
        operationId: 'botBroadcastsPreview',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['audience'],
                properties: [
                    new OA\Property(property: 'audience', type: 'string', enum: ['all_students', 'no_report_today']),
                    new OA\Property(property: 'day', type: 'string', format: 'date', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Recipient list and daily-limit info', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function preview(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('audience', 'جامعه هدف', $body['audience'] ?? null)
            ->string('audience', 'جامعه هدف', $body['audience'] ?? null);

        if (isset($body['day']) && $body['day'] !== '') {
            $validator->date('day', 'تاریخ روز', $body['day']);
        }
        $validator->validateOrThrow();

        return ResponseHelper::json($response, $this->service->preview($actor, $body));
    }

    #[OA\Post(
        path: '/api/v1/bot/broadcasts/confirm',
        tags: ['BotBroadcasts'],
        summary: 'Send a supporter broadcast to the resolved recipients',
        operationId: 'botBroadcastsConfirm',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['audience', 'content'],
                properties: [
                    new OA\Property(property: 'audience', type: 'string', enum: ['all_students', 'no_report_today']),
                    new OA\Property(property: 'day', type: 'string', format: 'date', nullable: true),
                    new OA\Property(property: 'content', type: 'array', items: new OA\Items(type: 'object')),
                    new OA\Property(property: 'text', type: 'string', nullable: true),
                    new OA\Property(
                        property: 'attachments',
                        type: 'array',
                        nullable: true,
                        items: new OA\Items(
                            properties: [
                                new OA\Property(property: 'kind', type: 'string'),
                                new OA\Property(property: 'tg_file_id', type: 'string'),
                                new OA\Property(property: 'file_name', type: 'string', nullable: true),
                                new OA\Property(property: 'mime_type', type: 'string', nullable: true),
                                new OA\Property(property: 'file_size', type: 'integer', nullable: true),
                            ],
                            type: 'object'
                        )
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'The created broadcast and its enqueue summary', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function confirm(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('audience', 'جامعه هدف', $body['audience'] ?? null)
            ->string('audience', 'جامعه هدف', $body['audience'] ?? null);

        if (isset($body['day']) && $body['day'] !== '') {
            $validator->date('day', 'تاریخ روز', $body['day']);
        }
        if (isset($body['text']) && $body['text'] !== null) {
            $validator->string('text', 'متن پیام', $body['text']);
        }
        if (isset($body['attachments']) && $body['attachments'] !== null && !is_array($body['attachments'])) {
            $validator->addError('attachments', 'پیوست‌ها باید آرایه باشند');
        }
        if (isset($body['content']) && $body['content'] !== null && !is_array($body['content'])) {
            $validator->addError('content', 'محتوای پیام همگانی نامعتبر است');
        }
        $hasText = isset($body['text']) && trim((string) $body['text']) !== '';
        $hasAttachments = isset($body['attachments']) && is_array($body['attachments']) && $body['attachments'] !== [];
        $hasContent = isset($body['content']) && is_array($body['content']) && $body['content'] !== [];
        if (!$hasText && !$hasAttachments && !$hasContent) {
            $validator->addError('text', 'متن پیام یا پیوست الزامی است');
        }
        $validator->validateOrThrow();

        return ResponseHelper::json($response, $this->service->confirm($actor, $body), null, 201);
    }

    #[OA\Get(
        path: '/api/v1/bot/broadcasts',
        tags: ['BotBroadcasts'],
        summary: 'List broadcasts created by the acting supporter',
        operationId: 'botBroadcastsList',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of broadcasts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $query = $request->getQueryParams();
        $page = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['perPage'] ?? 20);

        $result = $this->service->list($actor, $page, $perPage);

        return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/bot/broadcasts/{id}',
        tags: ['BotBroadcasts'],
        summary: 'Get a single broadcast with its per-recipient results',
        operationId: 'botBroadcastsGet',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The broadcast, its summary and recipients', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function get(Request $request, Response $response, array $args): Response
    {
        $actor = $request->getAttribute('bot_actor');

        return ResponseHelper::json($response, $this->service->get($actor, (int) $args['id']));
    }
}
