<?php

declare(strict_types=1);

namespace App\Docs;

use OpenApi\Attributes as OA;

// Health endpoints. These two routes are registered with inline closures in
// `routes/api.php` rather than a controller method, so their docs live here.
#[OA\Get(
    path: '/health',
    tags: ['Health'],
    summary: 'Infrastructure health check (database & Redis)',
    operationId: 'healthRoot',
    security: [],
    responses: [
        new OA\Response(
            response: 200,
            description: 'Service is healthy or degraded',
            content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')
        ),
        new OA\Response(
            response: 503,
            description: 'Database is unreachable',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
        ),
    ]
)]
#[OA\Get(
    path: '/api/v1/health',
    tags: ['Health'],
    summary: 'Versioned infrastructure health check',
    operationId: 'healthVersioned',
    security: [],
    responses: [
        new OA\Response(
            response: 200,
            description: 'Service is healthy or degraded',
            content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')
        ),
        new OA\Response(
            response: 503,
            description: 'Database is unreachable',
            content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')
        ),
    ]
)]
final class HealthPaths
{
}
