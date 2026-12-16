<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * HTTP endpoints for the electronic answer sheet (beta) on exam sessions.
 */
final class AnswerSheetController
{
    private ?AnswerSheetService $service;

    public function __construct(?AnswerSheetService $service = null)
    {
        $this->service = $service;
    }

    /**
     * GET /api/v1/exam-sessions/{id}/answer-sheet
     */
    #[OA\Get(
        path: '/api/v1/exam-sessions/{id}/answer-sheet',
        tags: ['AnswerSheets'],
        summary: 'Get the answer-sheet key preview for an exam session',
        operationId: 'answerSheetsGetKeyPreview',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Answer-sheet key preview', content: new OA\JsonContent(ref: '#/components/schemas/AnswerSheet')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function getKeyPreview(Request $request, Response $response, array $args): Response
    {
        try {
            $sessionId = $this->sessionId($args);
            return ResponseHelper::json($response, $this->service()->getKeyPreview($sessionId));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * PUT /api/v1/exam-sessions/{id}/answer-sheet — validate + grade + persist sheet (draft).
     */
    #[OA\Put(
        path: '/api/v1/exam-sessions/{id}/answer-sheet',
        tags: ['AnswerSheets'],
        summary: 'Validate, grade and persist an answer sheet as a draft',
        operationId: 'answerSheetsSaveSheet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['answers'],
                properties: [
                    new OA\Property(property: 'answers', type: 'array', items: new OA\Items(type: 'object')),
                    new OA\Property(property: 'triggered_by', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Answer sheet saved', content: new OA\JsonContent(ref: '#/components/schemas/AnswerSheet')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function saveSheet(Request $request, Response $response, array $args): Response
    {
        try {
            [$sessionId, $answers, $triggeredBy] = $this->readPayload($request, $args);
            return ResponseHelper::json($response, $this->service()->save($sessionId, $answers, false, $triggeredBy));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/exam-sessions/{id}/answer-sheet/apply — sheet + exam_results in one transaction.
     */
    #[OA\Post(
        path: '/api/v1/exam-sessions/{id}/answer-sheet/apply',
        tags: ['AnswerSheets'],
        summary: 'Apply an answer sheet and write exam results in one transaction',
        operationId: 'answerSheetsApplySheet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['answers'],
                properties: [
                    new OA\Property(property: 'answers', type: 'array', items: new OA\Items(type: 'object')),
                    new OA\Property(property: 'triggered_by', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Answer sheet applied', content: new OA\JsonContent(ref: '#/components/schemas/AnswerSheet')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function applySheet(Request $request, Response $response, array $args): Response
    {
        try {
            [$sessionId, $answers, $triggeredBy] = $this->readPayload($request, $args);
            return ResponseHelper::json($response, $this->service()->save($sessionId, $answers, true, $triggeredBy));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    private function service(): AnswerSheetService
    {
        return $this->service ?? new AnswerSheetService();
    }

    /**
     * @return array<int, mixed>
     */
    private function readPayload(Request $request, array $args): array
    {
        $sessionId = $this->sessionId($args);
        $body = (array) $request->getParsedBody();
        $answers = $body['answers'] ?? null;
        if (!is_array($answers)) {
            throw new ApiException('پاسخبرگ ارسال نشده است.', 422, 'VALIDATION_ERROR');
        }
        $triggeredBy = trim((string) ($body['triggered_by'] ?? 'admin_panel'));
        return [$sessionId, $answers, $triggeredBy];
    }

    private function sessionId(array $args): int
    {
        $sessionId = (int) ($args['id'] ?? 0);
        if ($sessionId <= 0) {
            throw new ApiException('شناسه جلسه آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        return $sessionId;
    }
}
