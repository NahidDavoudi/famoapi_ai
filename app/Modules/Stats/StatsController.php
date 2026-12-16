<?php

namespace App\Modules\Stats;

use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Module 6: admin statistics. Protected by the existing admin JWT. The
 * content-reading endpoint additionally requires the content permission.
 */
class StatsController
{
    public function __construct(private StatsService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/admin/stats/reports/overview',
        tags: ['Stats'],
        summary: 'Reports overview statistics',
        operationId: 'statsReportsOverview',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Reports overview', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function overview(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        return ResponseHelper::json($response, $this->service->reportsOverview(
            $query['from'] ?? null,
            $query['to'] ?? null
        ));
    }

    #[OA\Get(
        path: '/api/v1/admin/stats/reports/by-major',
        tags: ['Stats'],
        summary: 'Reports grouped by major',
        operationId: 'statsReportsByMajor',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Reports grouped by major', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function byMajor(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        return ResponseHelper::json($response, $this->service->reportsByMajor(
            $query['from'] ?? null,
            $query['to'] ?? null
        ));
    }

    #[OA\Get(
        path: '/api/v1/admin/stats/reports/by-supporter',
        tags: ['Stats'],
        summary: 'Reports grouped by supporter',
        operationId: 'statsReportsBySupporter',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Reports grouped by supporter', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function bySupporter(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        return ResponseHelper::json($response, $this->service->reportsBySupporter(
            $query['from'] ?? null,
            $query['to'] ?? null
        ));
    }

    #[OA\Get(
        path: '/api/v1/admin/stats/students/no-report',
        tags: ['Stats'],
        summary: 'Students with no report in the given window',
        operationId: 'statsStudentsNoReport',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'days', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, default: 7)),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Students with no report', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function noReport(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $days = (int) ($query['days'] ?? 7);
        $page = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['perPage'] ?? 20);
        $search = isset($query['search']) ? (string) $query['search'] : null;

        $result = $this->service->studentsWithNoReport($days, $page, $perPage, $search);

        return ResponseHelper::json($response, $result['data'], $result['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/admin/stats/supporters/performance',
        tags: ['Stats'],
        summary: 'Supporter performance statistics',
        operationId: 'statsSupportersPerformance',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Supporter performance', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function performance(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        return ResponseHelper::json($response, $this->service->supporterPerformance(
            $query['from'] ?? null,
            $query['to'] ?? null
        ));
    }

    #[OA\Get(
        path: '/api/v1/admin/stats/students/{id}/history',
        tags: ['Stats'],
        summary: 'Report history for a student',
        operationId: 'statsStudentHistory',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student report history', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function history(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();

        return ResponseHelper::json($response, $this->service->studentHistory(
            (int) $args['id'],
            $query['from'] ?? null,
            $query['to'] ?? null
        ));
    }

    #[OA\Get(
        path: '/api/v1/admin/stats/students/{id}/thread',
        tags: ['Stats'],
        summary: 'Student thread content for a day',
        operationId: 'statsStudentThread',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'day', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student thread content', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function thread(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();
        $day = (string) ($query['day'] ?? $this->today());
        $page = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['perPage'] ?? 50);

        $result = $this->service->studentThreadContent((int) $args['id'], $day, $page, $perPage);

        return ResponseHelper::json($response, $result['data'], $result['pagination']);
    }

    private function today(): string
    {
        return \App\Modules\Bot\IranDay::today();
    }
}
