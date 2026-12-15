<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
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
