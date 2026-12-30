<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Staff-only REST controller for Lernito-enriched question-level analytics.
 * Protected by Authorization('staff') — admin, supporter, and teacher roles only.
 */
final class QuestionAnalyticsController
{
    private ?QuestionAnalyticsService $service;

    public function __construct(?QuestionAnalyticsService $service = null)
    {
        $this->service = $service;
    }

    private function service(): QuestionAnalyticsService
    {
        return $this->service ?? new QuestionAnalyticsService();
    }

    #[OA\Get(
        path: '/api/v1/exams/analytics/difficulty',
        tags: ['Exams'],
        summary: 'Question-level performance analytics by Lernito difficulty tier (staff only)',
        operationId: 'examDifficultyAnalytics',
        security: [['bearerAuth' => []]],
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
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function difficulty(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->difficultyBreakdown($request->getQueryParams()));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/exams/analytics/references',
        tags: ['Exams'],
        summary: 'Question-level performance analytics by Lernito reference group, type, year, and popularity (staff only)',
        operationId: 'examReferenceAnalytics',
        security: [['bearerAuth' => []]],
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
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function references(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->referenceBreakdown($request->getQueryParams()));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/exams/analytics/shelf-profile',
        tags: ['Exams'],
        summary: 'Difficulty & reference mix profile for an exam session or Lernito shelf (staff only)',
        operationId: 'examShelfDifficultyProfile',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'exam_session_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'shelf_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Shelf/session difficulty profile', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function shelfProfile(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->shelfDifficultyProfile($request->getQueryParams()));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/students/{id}/analytics/difficulty',
        tags: ['Students'],
        summary: 'Student difficulty, reference, and diagnostic analytics (staff only)',
        operationId: 'studentDifficultyAnalytics',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'subject', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'exclude_bug_reported', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'from', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student difficulty and reference analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function studentDifficulty(Request $request, Response $response, array $args): Response
    {
        $studentId = (int) ($args['id'] ?? 0);
        if ($studentId <= 0) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'شناسه دانش‌آموز نامعتبر است.', 422);
        }

        $params = $request->getQueryParams();
        $params['student_id'] = $studentId;

        try {
            $svc = $this->service();
            return ResponseHelper::json($response, [
                'student_id' => $studentId,
                'difficulty' => $svc->difficultyBreakdown($params),
                'references' => $svc->referenceBreakdown($params),
            ]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/exam-sessions/{id}/analytics',
        tags: ['Exams'],
        summary: 'Single exam session difficulty profile, expected cohort score, and reference breakdown (staff only)',
        operationId: 'examSessionAnalytics',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'exclude_bug_reported', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam session analytics', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function sessionAnalytics(Request $request, Response $response, array $args): Response
    {
        $sessionId = (int) ($args['id'] ?? 0);
        if ($sessionId <= 0) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'شناسه جلسه آزمون نامعتبر است.', 422);
        }

        $query = $request->getQueryParams();
        $params = [
            'exam_session_id'      => $sessionId,
            'exclude_bug_reported' => $query['exclude_bug_reported'] ?? false,
            'unbounded'            => true,
        ];

        try {
            $svc = $this->service();
            $profile = $svc->shelfDifficultyProfile(['exam_session_id' => $sessionId]);
            return ResponseHelper::json($response, [
                'profile'    => $profile,
                'difficulty' => $svc->difficultyBreakdown($params),
                'references' => $svc->referenceBreakdown($params),
            ]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
