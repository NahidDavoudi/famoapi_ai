<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Read-only MCP gateway controller (/api/v1/mcp/*).
 * Protected by McpServiceMiddleware (X-Mcp-Key, GET/HEAD-only) and per-key rate limiting.
 * Every response passes through McpPiiSanitizer::sanitize() before emission.
 */
final class McpController
{
    private McpAnalyticsService $service;

    public function __construct(?McpAnalyticsService $service = null)
    {
        $this->service = $service ?? new McpAnalyticsService();
    }

    private function resolveActor(Request $request): McpActorContext
    {
        return McpActorContext::resolve($request, Database::getConnection());
    }

    private function applyActor(Request $request): McpActorContext
    {
        $actor = $this->resolveActor($request);
        $this->service->setActor($actor);
        return $actor;
    }

    private function extractPositiveStudentId(array $payload): ?int
    {
        $raw = $payload['student_id'] ?? null;
        if ($raw === null || $raw === '' || is_bool($raw)) {
            return null;
        }
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }
        if (is_string($raw) && ctype_digit(trim($raw))) {
            $val = (int) trim($raw);
            return $val > 0 ? $val : null;
        }
        return null;
    }

    /**
     * @param mixed $data
     * @param array<string, mixed>|null $pagination
     */
    private function ok(Response $response, mixed $data, ?array $pagination = null): Response
    {
        return ResponseHelper::json($response, McpPiiSanitizer::sanitize($data), $pagination);
    }

    #[OA\Get(
        path: '/api/v1/mcp/health',
        tags: ['MCP'],
        summary: 'MCP gateway health check',
        operationId: 'mcpHealth',
        security: [['mcpServiceKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Gateway status', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function health(Request $request, Response $response): Response
    {
        return $this->ok($response, $this->service->health());
    }

    #[OA\Get(
        path: '/api/v1/mcp/admins/{id}/status',
        tags: ['MCP'],
        summary: 'Minimal active status check for an MCP user (admin, internal_manager, supporter, or student)',
        operationId: 'mcpAdminStatus',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Admin account status', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function adminStatus(Request $request, Response $response, array $args): Response
    {
        return $this->ok($response, $this->service->adminStatus((int) $args['id']));
    }

    #[OA\Get(
        path: '/api/v1/mcp/me',
        tags: ['MCP'],
        summary: 'Minimal PII-safe identity of the current MCP actor',
        operationId: 'mcpMe',
        security: [['mcpServiceKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Current actor identity', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function me(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->me());
    }

    #[OA\Get(
        path: '/api/v1/mcp/overview',
        tags: ['MCP'],
        summary: 'Academy-wide educational and operational overview',
        operationId: 'mcpOverview',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Overview metrics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function overview(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->overview($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/students',
        tags: ['MCP'],
        summary: 'List students without PII fields',
        operationId: 'mcpStudentsList',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'is_active', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'supporter_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'PII-safe student list', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function listStudents(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->listStudents($request->getQueryParams());
        return $this->ok($response, $res['data'], $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/students/{id}/profile',
        tags: ['MCP'],
        summary: 'Aggregated PII-safe educational profile for a student',
        operationId: 'mcpStudentProfile',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'subject', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student profile', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function studentProfile(Request $request, Response $response, array $args): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->studentProfile((int) $args['id'], $request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/exams/results',
        tags: ['MCP'],
        summary: 'Filtered exam results with Konkur negative-marked percentage',
        operationId: 'mcpExamResults',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'subject', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'source', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['manual', 'electronic'])),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam results', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function examResults(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->examResults($request->getQueryParams());
        return $this->ok($response, $res['data'], $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/exams/analytics/subjects',
        tags: ['MCP'],
        summary: 'Subject and curriculum-topic weakness analytics',
        operationId: 'mcpExamSubjectAnalytics',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Subject and topic analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function examSubjectAnalytics(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->examSubjectAnalytics($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/exams/analytics/cohorts',
        tags: ['MCP'],
        summary: 'Weekly or monthly exam percentage trends by grade and field',
        operationId: 'mcpExamCohortAnalytics',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'granularity', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['week', 'month'])),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Cohort trend buckets', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function examCohortAnalytics(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->examCohortAnalytics($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/exam-sessions',
        tags: ['MCP'],
        summary: 'Exam sessions and electronic answer sheet status',
        operationId: 'mcpExamSessions',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'sheet_status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['none', 'draft', 'applied'])),
            new OA\Parameter(name: 'incomplete_only', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam sessions', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function examSessions(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->examSessions($request->getQueryParams());
        return $this->ok($response, $res['data'], $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/notebook/analytics',
        tags: ['MCP'],
        summary: 'Mistake notebook mastery and practice quiz recovery analytics',
        operationId: 'mcpNotebookAnalytics',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Notebook analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function notebookAnalytics(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->notebookAnalytics($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/online-exams',
        tags: ['MCP'],
        summary: 'Online exams list with completion rates and averages',
        operationId: 'mcpOnlineExams',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'source_type', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['lernito_shelf', 'uploaded_pdf'])),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Online exams', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function onlineExams(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->onlineExams($request->getQueryParams());
        return $this->ok($response, $res['data'], $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/online-exams/{id}',
        tags: ['MCP'],
        summary: 'Detailed analytics for a single online exam',
        operationId: 'mcpOnlineExamDetail',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Online exam analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function onlineExamDetail(Request $request, Response $response, array $args): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->onlineExamDetail((int) $args['id']));
    }

    #[OA\Get(
        path: '/api/v1/mcp/teacher-marks/analytics',
        tags: ['MCP'],
        summary: 'Teacher question mark reason-tag analytics',
        operationId: 'mcpTeacherMarksAnalytics',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'lesson', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Teacher mark analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function teacherMarksAnalytics(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->teacherMarksAnalytics($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/daily-sessions',
        tags: ['MCP'],
        summary: 'Daily remedial sessions summary',
        operationId: 'mcpDailySessions',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['open', 'closed'])),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Daily sessions', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function dailySessions(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->dailySessions($request->getQueryParams());
        return $this->ok($response, $res['data'], $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/referrals',
        tags: ['MCP'],
        summary: 'Remedial referrals with snapshot topics and scrubbed teacher comments',
        operationId: 'mcpReferrals',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'classroom_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['referred', 'in_progress', 'completed', 'no_show', 'cancelled'])),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Remedial referrals', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function referrals(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->referrals($request->getQueryParams());
        return $this->ok($response, $res['data'], $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/referrals/effectiveness',
        tags: ['MCP'],
        summary: 'Remedial classroom completion rates and before/after exam percentage samples',
        operationId: 'mcpReferralEffectiveness',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Referral effectiveness metrics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function referralEffectiveness(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->referralEffectiveness($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/attendance/students',
        tags: ['MCP'],
        summary: 'Student attendance summary',
        operationId: 'mcpStudentAttendance',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student attendance summary', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function studentAttendance(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->studentAttendance($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/attendance/teachers',
        tags: ['MCP'],
        summary: 'Teacher QR and manual check-in logs',
        operationId: 'mcpTeacherAttendance',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'instructor_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'method', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['qr', 'manual'])),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Teacher attendance logs', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function teacherAttendance(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->teacherAttendance($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/tuition/summary',
        tags: ['MCP'],
        summary: 'Tuition billing, payments, overdue terms, and payment method breakdown',
        operationId: 'mcpTuitionSummary',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Tuition summary', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function tuitionSummary(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->tuitionSummary($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/tuition/terms',
        tags: ['MCP'],
        summary: 'Tuition terms list without phone numbers or bank references',
        operationId: 'mcpTuitionTerms',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'course_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['open', 'closed', 'cancelled'])),
            new OA\Parameter(name: 'overdue_only', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Tuition terms', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function tuitionTerms(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->tuitionTerms($request->getQueryParams());
        return $this->ok($response, $res['data'], $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/appointments',
        tags: ['MCP'],
        summary: 'Counseling appointments summary and PII-safe list',
        operationId: 'mcpAppointments',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Appointments', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function appointments(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->appointments($request->getQueryParams());
        return $this->ok($response, $res, $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/activity-logs',
        tags: ['MCP'],
        summary: 'Staff activity logs with IP and PII stripped',
        operationId: 'mcpActivityLogs',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'role', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['admin', 'supporter', 'teacher', 'internal_manager'])),
            new OA\Parameter(name: 'module', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Sanitized activity logs', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function activityLogs(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        $res = $this->service->activityLogs($request->getQueryParams());
        return $this->ok($response, $res, $res['pagination']);
    }

    #[OA\Get(
        path: '/api/v1/mcp/sms/stats',
        tags: ['MCP'],
        summary: 'Aggregate SMS delivery and cost statistics (no receptors or texts)',
        operationId: 'mcpSmsStats',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'purpose', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'SMS statistics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function smsStats(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->smsStats($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/exams/analytics/difficulty',
        tags: ['MCP'],
        summary: 'Question-level performance breakdown by Lernito difficulty tier and cross-tabs',
        operationId: 'mcpExamDifficultyAnalytics',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'exam_session_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'subject', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'ref_type', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'ref_group', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'exclude_bug_reported', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Difficulty analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function examDifficultyAnalytics(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->difficultyAnalytics($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/exams/analytics/references',
        tags: ['MCP'],
        summary: 'Question-level performance breakdown by Lernito reference group, type, year, and popularity',
        operationId: 'mcpExamReferenceAnalytics',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'exam_session_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'grade', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'field', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'subject', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'exclude_bug_reported', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Reference analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function examReferenceAnalytics(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->referenceAnalytics($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/exams/analytics/shelf-profile',
        tags: ['MCP'],
        summary: 'Difficulty & reference mix profile and difficulty-adjusted residual score for an exam session or shelf',
        operationId: 'mcpExamShelfDifficultyProfile',
        security: [['mcpServiceKey' => []]],
        parameters: [
            new OA\Parameter(name: 'exam_session_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'shelf_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Shelf difficulty profile', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function examShelfDifficultyProfile(Request $request, Response $response): Response
    {
        $this->applyActor($request);
        return $this->ok($response, $this->service->shelfDifficultyProfile($request->getQueryParams()));
    }

    #[OA\Get(
        path: '/api/v1/mcp/exam-builder/facets',
        tags: ['MCP'],
        summary: 'Live question-bank facet search directly over lernito_question_parts (read-only)',
        operationId: 'mcpExamBuilderFacets',
        security: [['mcpServiceKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Facet items with live counts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function examBuilderFacets(Request $request, Response $response): Response
    {
        $actor = $this->applyActor($request);
        if (!$actor->canAccessExamBuilder()) {
            throw new ApiException('دسترسی به ساخت آزمون برای نقش دانش‌آموز مجاز نیست', 403, 'FORBIDDEN');
        }
        $params = $request->getQueryParams();
        if (array_key_exists('student_id', $params) && $params['student_id'] !== '' && $params['student_id'] !== null) {
            $sid = $this->extractPositiveStudentId($params);
            if ($sid === null) {
                if ($actor->isSupporter()) {
                    throw new ApiException('شناسه دانش‌آموز نامعتبر است', 403, 'FORBIDDEN');
                }
            } else {
                $actor->assertStudentAllowed($sid);
            }
        }
        return $this->ok($response, (new \App\Modules\ExamBuilder\ExamBuilderService())->listFacets($params));
    }

    #[OA\Post(
        path: '/api/v1/mcp-write/exam-builder/preview',
        tags: ['MCP'],
        summary: 'Dry-run generated exam preview with shortage warnings (X-Mcp-Write-Key)',
        operationId: 'mcpWriteExamBuilderPreview',
        security: [['mcpWriteServiceKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Preview report', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function examBuilderPreview(Request $request, Response $response): Response
    {
        $actor = $this->applyActor($request);
        if (!$actor->canAccessExamBuilder()) {
            throw new ApiException('دسترسی به ساخت آزمون برای نقش دانش‌آموز مجاز نیست', 403, 'FORBIDDEN');
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if ($actor->isSupporter()) {
            $sid = $this->extractPositiveStudentId($body);
            if ($sid === null) {
                throw new ApiException('برای پشتیبان، تعیین student_id مجاز الزامی است', 403, 'FORBIDDEN');
            }
            $actor->assertStudentAllowed($sid);
            $body['student_id'] = $sid;
        }
        return $this->ok($response, (new \App\Modules\ExamBuilder\ExamBuilderService())->preview($body));
    }

    #[OA\Post(
        path: '/api/v1/mcp-write/exam-builder/exams',
        tags: ['MCP'],
        summary: 'Create and directly finalize a generated exam via MCP (X-Mcp-Write-Key)',
        operationId: 'mcpWriteExamBuilderCreate',
        security: [['mcpWriteServiceKey' => []]],
        responses: [
            new OA\Response(response: 201, description: 'Finalized (or draft) generated exam', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function examBuilderCreate(Request $request, Response $response): Response
    {
        $actor = $this->applyActor($request);
        if (!$actor->canAccessExamBuilder()) {
            throw new ApiException('دسترسی به ساخت آزمون برای نقش دانش‌آموز مجاز نیست', 403, 'FORBIDDEN');
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if ($actor->isSupporter()) {
            $sid = $this->extractPositiveStudentId($body);
            if ($sid === null) {
                throw new ApiException('برای پشتیبان، تعیین student_id مجاز الزامی است', 403, 'FORBIDDEN');
            }
            $actor->assertStudentAllowed($sid);
            $body['student_id'] = $sid;
        }
        // MCP defaults to direct finalize (approved design); caller can still pass finalize=false for draft.
        $finalizeNow = !array_key_exists('finalize', $body) || filter_var($body['finalize'], FILTER_VALIDATE_BOOLEAN);
        $exam = (new \App\Modules\ExamBuilder\ExamBuilderService())->createExam($body, $actor->userId, 'mcp', $finalizeNow);
        return ResponseHelper::json($response, McpPiiSanitizer::sanitize($exam), null, 201);
    }
}
