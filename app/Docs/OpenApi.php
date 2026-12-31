<?php

declare(strict_types=1);

namespace App\Docs;

use OpenApi\Attributes as OA;

// Root OpenAPI document: metadata, servers and security schemes.
//
// The spec is generated from PHP attributes by swagger-php — `openapi.yaml`
// is a build artifact and must never be edited by hand.
//
// Regenerate with: composer docs:generate
#[OA\Info(
    version: '1.0.0',
    title: 'Famo Unified API',
    description: <<<'MD'
    REST API for Famo Academy — the unified backend serving the admin panel,
    public website, student dashboard, appointments, and the Telegram bot gateway.

    ## Authentication
    Protected routes accept a JWT in **either** of these forms:
    - `Authorization: Bearer <token>`
    - the `famo_jwt` HttpOnly cookie (sent automatically by browsers)

    Telegram bot gateway routes (`/api/v1/bot/*`) are **not** JWT-protected. They
    use the `X-Bot-Key` service key, and actor routes additionally identify the
    acting account through `X-Bot-Role` / `X-Bot-Account-Id` headers.

    ## Response envelope
    Every JSON response shares the same envelope: `success`, `data`,
    `pagination`, `error`.
    MD,
    contact: new OA\Contact(name: 'Famo Academy', url: 'https://famoacademy.ir')
)]
#[OA\Server(url: 'https://api.famoacademy.ir', description: 'Production')]
#[OA\SecurityScheme(
    securityScheme: 'bearerAuth',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'JWT',
    description: 'JWT access token (HS256) sent as `Authorization: Bearer <token>`.'
)]
#[OA\SecurityScheme(
    securityScheme: 'cookieAuth',
    type: 'apiKey',
    in: 'cookie',
    name: 'famo_jwt',
    description: 'HttpOnly JWT cookie set on `.famoacademy.ir`.'
)]
#[OA\SecurityScheme(
    securityScheme: 'botKey',
    type: 'apiKey',
    in: 'header',
    name: 'X-Bot-Key',
    description: 'Shared service key for the Telegram bot gateway (`/api/v1/bot/*`).'
)]
#[OA\SecurityScheme(
    securityScheme: 'internalServiceKey',
    type: 'apiKey',
    in: 'header',
    name: 'X-Internal-Service-Key',
    description: 'Shared service key for internal service-to-service calls (Node shelf service → PHP API).'
)]
#[OA\SecurityScheme(
    securityScheme: 'mcpServiceKey',
    type: 'apiKey',
    in: 'header',
    name: 'X-Mcp-Key',
    description: 'Dedicated read-only service key for the Python FastMCP analytics server (`/api/v1/mcp/*`).'
)]
#[OA\SecurityScheme(
    securityScheme: 'mcpWriteServiceKey',
    type: 'apiKey',
    in: 'header',
    name: 'X-Mcp-Write-Key',
    description: 'Dedicated write-scoped service key for MCP exam-builder write routes (`/api/v1/mcp-write/*`).'
)]
final class OpenApi
{
}
