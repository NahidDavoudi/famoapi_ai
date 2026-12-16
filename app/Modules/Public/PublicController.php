<?php

namespace App\Modules\Public;

use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class PublicController
{
    private PublicService $service;

    public function __construct()
    {
        $this->service = new PublicService();
    }

    #[OA\Get(
        path: '/api/v1/public/courses',
        tags: ['Public'],
        summary: 'List published courses',
        operationId: 'publicGetCourses',
        security: [],
        responses: [
            new OA\Response(response: 200, description: 'Published courses', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getCourses(Request $request, Response $response): Response
    {
        $data = $this->service->getCourses();
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data['courses'],
            'pagination' => null,
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response;
    }

    #[OA\Get(
        path: '/api/v1/public/instructors',
        tags: ['Public'],
        summary: 'List active instructors',
        operationId: 'publicGetInstructors',
        security: [],
        responses: [
            new OA\Response(response: 200, description: 'Active instructors', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getInstructors(Request $request, Response $response): Response
    {
        $data = $this->service->getInstructors();
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data['instructors'],
            'pagination' => null,
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response;
    }

    #[OA\Get(
        path: '/api/v1/public/supporters',
        tags: ['Public'],
        summary: 'List active supporters',
        operationId: 'publicGetSupporters',
        security: [],
        responses: [
            new OA\Response(response: 200, description: 'Active supporters', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getSupporters(Request $request, Response $response): Response
    {
        $data = $this->service->getSupporters();
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data['supporters'],
            'pagination' => null,
            'error' => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response;
    }
}