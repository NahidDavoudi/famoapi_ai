<?php

declare(strict_types=1);

namespace App\Docs;

use OpenApi\Attributes as OA;

// Reusable error responses shared by every endpoint.
//
// Referenced from controllers as `new OA\Response(response: 401, ref: '#/components/responses/Unauthorized')`.
#[OA\Response(
    response: 'Unauthorized',
    description: 'Missing, invalid or revoked credentials.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'Forbidden',
    description: 'Authenticated but not allowed to perform this action.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'NotFound',
    description: 'The requested resource does not exist.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'Conflict',
    description: 'Request conflicts with the current state of the resource.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'ValidationError',
    description: 'Request payload failed validation.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'TooManyRequests',
    description: 'Rate limit exceeded. See `Retry-After`.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'ServerError',
    description: 'Unexpected server error.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'ServiceUnavailable',
    description: 'The service is temporarily unavailable. Retry later.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'BotUnauthorized',
    description: 'Missing or invalid `X-Bot-Key` service key.',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
#[OA\Response(
    response: 'BotForbidden',
    description: 'Bot request rejected (IP allow-list or inactive account).',
    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
)]
final class Responses
{
}
