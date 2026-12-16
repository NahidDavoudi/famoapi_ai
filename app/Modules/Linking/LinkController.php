<?php

namespace App\Modules\Linking;

use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Module 2: bot identity & linking endpoints. All are service-key protected
 * (mounted under /api/v1/bot). ApiException from the service is turned into the
 * standard error envelope by the global ExceptionHandler.
 */
class LinkController
{
    public function __construct(private LinkService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/bot/identity/lookup',
        tags: ['BotIdentity'],
        summary: 'Look up linkable identities by phone number',
        operationId: 'botIdentityLookup',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['phone'],
                properties: [
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                    new OA\Property(property: 'telegram_user_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Candidate identities for the phone number', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function lookup(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('phone', 'شماره تلفن', $body['phone'] ?? null)
            ->string('phone', 'شماره تلفن', $body['phone'] ?? null);

        if (isset($body['telegram_user_id']) && $body['telegram_user_id'] !== '') {
            $validator->positiveInt('telegram_user_id', 'شناسه کاربر تلگرام', $body['telegram_user_id']);
        }
        $validator->validateOrThrow();

        $phone = (string) ($body['phone'] ?? '');
        $telegramUserId = isset($body['telegram_user_id']) ? (int) $body['telegram_user_id'] : null;

        return ResponseHelper::json($response, $this->service->lookup($phone, $telegramUserId));
    }

    #[OA\Post(
        path: '/api/v1/bot/identity/link',
        tags: ['BotIdentity'],
        summary: 'Create a verified link between a Telegram account and an account',
        operationId: 'botIdentityLink',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['role', 'account_id', 'telegram_user_id', 'chat_id', 'contact_verified'],
                properties: [
                    new OA\Property(property: 'role', type: 'string', enum: ['student', 'supporter', 'admin']),
                    new OA\Property(property: 'account_id', type: 'integer'),
                    new OA\Property(property: 'telegram_user_id', type: 'integer'),
                    new OA\Property(property: 'chat_id', type: 'integer'),
                    new OA\Property(property: 'contact_verified', type: 'boolean'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The created or updated link', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'The account or Telegram user is already linked in this role', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function link(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('role', 'نقش حساب', $body['role'] ?? null)
            ->string('role', 'نقش حساب', $body['role'] ?? null)
            ->required('account_id', 'شناسه حساب', $body['account_id'] ?? null)
            ->positiveInt('account_id', 'شناسه حساب', $body['account_id'] ?? null)
            ->required('telegram_user_id', 'شناسه تلگرام', $body['telegram_user_id'] ?? null)
            ->positiveInt('telegram_user_id', 'شناسه تلگرام', $body['telegram_user_id'] ?? null)
            ->required('chat_id', 'شناسه چت', $body['chat_id'] ?? null)
            ->integer('chat_id', 'شناسه چت', $body['chat_id'] ?? null);
        $validator->validateOrThrow();

        return ResponseHelper::json($response, $this->service->link($body));
    }

    #[OA\Get(
        path: '/api/v1/bot/identity/resolve',
        tags: ['BotIdentity'],
        summary: 'Resolve links by Telegram user id, chat id or role',
        operationId: 'botIdentityResolve',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(name: 'telegram_user_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'chat_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'role', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['student', 'supporter', 'admin'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Matching links', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function resolve(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $telegramUserId = isset($query['telegram_user_id']) ? (int) $query['telegram_user_id'] : null;
        $chatId = isset($query['chat_id']) ? (int) $query['chat_id'] : null;
        $role = isset($query['role']) ? (string) $query['role'] : null;

        return ResponseHelper::json($response, $this->service->resolve($telegramUserId, $chatId, $role));
    }

    #[OA\Post(
        path: '/api/v1/bot/identity/unlink',
        tags: ['BotIdentity'],
        summary: 'Remove links by Telegram user id or account',
        operationId: 'botIdentityUnlink',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'telegram_user_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'role', type: 'string', enum: ['student', 'supporter', 'admin'], nullable: true),
                    new OA\Property(property: 'account_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Number of links removed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function unlink(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        if (isset($body['telegram_user_id']) && $body['telegram_user_id'] !== '') {
            $validator->positiveInt('telegram_user_id', 'شناسه تلگرام', $body['telegram_user_id']);
        }
        if (isset($body['account_id']) && $body['account_id'] !== '') {
            $validator->positiveInt('account_id', 'شناسه حساب', $body['account_id']);
        }
        if (isset($body['role']) && $body['role'] !== null) {
            $validator->string('role', 'نقش حساب', $body['role']);
        }
        $validator->validateOrThrow();

        $telegramUserId = isset($body['telegram_user_id']) ? (int) $body['telegram_user_id'] : null;
        $role = isset($body['role']) ? (string) $body['role'] : null;
        $accountId = isset($body['account_id']) ? (int) $body['account_id'] : null;

        return ResponseHelper::json($response, $this->service->unlink($telegramUserId, $role, $accountId));
    }

    #[OA\Post(
        path: '/api/v1/bot/identity/block',
        tags: ['BotIdentity'],
        summary: 'Block a link (mark the Telegram user as blocked)',
        operationId: 'botIdentityBlock',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'telegram_user_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'chat_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'role', type: 'string', enum: ['student', 'supporter', 'admin'], nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Block result and affected link count', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function block(Request $request, Response $response): Response
    {
        return $this->setBlocked($request, $response, true);
    }

    #[OA\Post(
        path: '/api/v1/bot/identity/unblock',
        tags: ['BotIdentity'],
        summary: 'Unblock a link (clear the blocked flag)',
        operationId: 'botIdentityUnblock',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'telegram_user_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'chat_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'role', type: 'string', enum: ['student', 'supporter', 'admin'], nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Unblock result and affected link count', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function unblock(Request $request, Response $response): Response
    {
        return $this->setBlocked($request, $response, false);
    }

    private function setBlocked(Request $request, Response $response, bool $blocked): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        if (isset($body['telegram_user_id']) && $body['telegram_user_id'] !== '') {
            $validator->positiveInt('telegram_user_id', 'شناسه تلگرام', $body['telegram_user_id']);
        }
        if (isset($body['chat_id']) && $body['chat_id'] !== '') {
            $validator->integer('chat_id', 'شناسه چت', $body['chat_id']);
        }
        if (isset($body['role']) && $body['role'] !== null) {
            $validator->string('role', 'نقش حساب', $body['role']);
        }
        $validator->validateOrThrow();

        $telegramUserId = isset($body['telegram_user_id']) ? (int) $body['telegram_user_id'] : null;
        $chatId = isset($body['chat_id']) ? (int) $body['chat_id'] : null;
        $role = isset($body['role']) ? (string) $body['role'] : null;

        return ResponseHelper::json($response, $this->service->setBlocked($blocked, $telegramUserId, $chatId, $role));
    }
}
