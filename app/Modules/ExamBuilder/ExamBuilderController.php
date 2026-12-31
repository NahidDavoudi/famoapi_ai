<?php

declare(strict_types=1);

namespace App\Modules\ExamBuilder;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * REST controller for the Exam Builder Engine (admin + internal_manager).
 */
final class ExamBuilderController
{
    private ?ExamBuilderService $service;

    public function __construct(?ExamBuilderService $service = null)
    {
        $this->service = $service;
    }

    private function service(): ExamBuilderService
    {
        return $this->service ?? new ExamBuilderService();
    }

    private function actorUserId(Request $request): ?int
    {
        $user = $request->getAttribute('user');
        if (!is_object($user)) {
            return null;
        }
        if (isset($user->sub) && is_numeric($user->sub)) {
            return (int) $user->sub;
        }
        if (isset($user->id) && is_numeric($user->id)) {
            return (int) $user->id;
        }
        return null;
    }

    #[OA\Get(
        path: '/api/v1/exam-builder/facets',
        tags: ['ExamBuilder'],
        summary: 'Live question-bank facet search directly over lernito_question_parts',
        operationId: 'examBuilderFacets',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Facet items with live counts', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function facets(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->listFacets($request->getQueryParams()));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-builder/preview',
        tags: ['ExamBuilder'],
        summary: 'Dry-run exam preview with deterministic seed and shortage warnings',
        operationId: 'examBuilderPreview',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Preview report', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function preview(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            return ResponseHelper::json($response, $this->service()->preview($body));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/exam-builder/exams',
        tags: ['ExamBuilder'],
        summary: 'List generated exam drafts and finalized exams',
        operationId: 'examBuilderList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Generated exams', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function listExams(Request $request, Response $response): Response
    {
        return ResponseHelper::json($response, ['exams' => $this->service()->listExams($request->getQueryParams())]);
    }

    #[OA\Post(
        path: '/api/v1/exam-builder/exams',
        tags: ['ExamBuilder'],
        summary: 'Create a generated exam (draft or directly finalized)',
        operationId: 'examBuilderCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 201, description: 'Created exam', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function createExam(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $finalizeNow = filter_var($body['finalize'] ?? false, FILTER_VALIDATE_BOOLEAN);
        try {
            $created = $this->service()->createExam($body, $this->actorUserId($request), 'panel', $finalizeNow);
            return ResponseHelper::json($response, $created, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[ExamBuilderController::createExam] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ساخت آزمون.', 500);
        }
    }

    #[OA\Get(
        path: '/api/v1/exam-builder/exams/{id}',
        tags: ['ExamBuilder'],
        summary: 'Get a generated exam with units and warnings',
        operationId: 'examBuilderGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Generated exam detail', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function getExam(Request $request, Response $response, array $args): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->getExam((int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-builder/exams/{id}/replace-question',
        tags: ['ExamBuilder'],
        summary: 'Swap one question inside a draft generated exam',
        operationId: 'examBuilderReplaceQuestion',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Updated exam draft', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function replaceQuestion(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $position = (int) ($body['position'] ?? 0);
        $preferredDiff = isset($body['preferred_difficulty']) && is_string($body['preferred_difficulty'])
            ? trim($body['preferred_difficulty'])
            : null;
        try {
            return ResponseHelper::json(
                $response,
                $this->service()->replaceQuestion((int) ($args['id'] ?? 0), $position, $preferredDiff ?: null)
            );
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-builder/exams/{id}/finalize',
        tags: ['ExamBuilder'],
        summary: 'Finalize draft into a local generated shelf and lazily fetch missing answer keys',
        operationId: 'examBuilderFinalize',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Finalized exam', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function finalize(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            return ResponseHelper::json(
                $response,
                $this->service()->finalize((int) ($args['id'] ?? 0), $body, $this->actorUserId($request))
            );
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-builder/exams/{id}/sync-answers',
        tags: ['ExamBuilder'],
        summary: 'Retry lazy answer-key sync for unkeyed questions in a generated exam',
        operationId: 'examBuilderSyncAnswers',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Answer sync report', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
        ]
    )]
    public function syncAnswers(Request $request, Response $response, array $args): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->syncMissingAnswerKeysForExam((int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-builder/exams/{id}/pdf',
        tags: ['ExamBuilder'],
        summary: 'Render question or answer-sheet PDF locally via Node shelf service',
        operationId: 'examBuilderRenderPdf',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Rendered PDF metadata', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function renderPdf(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $type = (string) ($body['type'] ?? 'question');
        $duration = isset($body['duration']) && is_string($body['duration']) ? $body['duration'] : null;
        try {
            return ResponseHelper::json($response, $this->service()->renderPdf((int) ($args['id'] ?? 0), $type, $duration));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[ExamBuilderController::renderPdf] ' . $e->getMessage());
            return ResponseHelper::error($response, 'PDF_RENDER_FAILED', 'تولید PDF ناموفق بود: ' . $e->getMessage(), 502);
        }
    }

    #[OA\Delete(
        path: '/api/v1/exam-builder/exams/{id}',
        tags: ['ExamBuilder'],
        summary: 'Archive a draft generated exam',
        operationId: 'examBuilderArchive',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Archived', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function archiveExam(Request $request, Response $response, array $args): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->archiveExam((int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
