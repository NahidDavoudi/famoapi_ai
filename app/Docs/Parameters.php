<?php

declare(strict_types=1);

namespace App\Docs;

use OpenApi\Attributes as OA;

// Reusable parameters (pagination + bot actor headers).
//
// Referenced from controllers as `new OA\Parameter(ref: '#/components/parameters/PageParam')`.
#[OA\Parameter(
    parameter: 'PageParam',
    name: 'page',
    in: 'query',
    description: '1-based page number.',
    schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)
)]
#[OA\Parameter(
    parameter: 'PerPageParam',
    name: 'per_page',
    in: 'query',
    description: 'Items per page.',
    schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)
)]
#[OA\Parameter(
    parameter: 'BotRole',
    name: 'X-Bot-Role',
    in: 'header',
    required: true,
    description: 'Acting account role for bot actor routes.',
    schema: new OA\Schema(type: 'string', enum: ['student', 'supporter', 'admin'])
)]
#[OA\Parameter(
    parameter: 'BotAccountId',
    name: 'X-Bot-Account-Id',
    in: 'header',
    description: 'Acting account id (preferred over chat id lookup).',
    schema: new OA\Schema(type: 'integer')
)]
#[OA\Parameter(
    parameter: 'TelegramUserId',
    name: 'X-Telegram-User-Id',
    in: 'header',
    description: 'Telegram user id of the caller.',
    schema: new OA\Schema(type: 'integer', format: 'int64')
)]
#[OA\Parameter(
    parameter: 'TelegramChatId',
    name: 'X-Telegram-Chat-Id',
    in: 'header',
    description: 'Telegram chat id, used as a fallback to resolve the account.',
    schema: new OA\Schema(type: 'integer', format: 'int64')
)]
final class Parameters
{
}
