<?php

declare(strict_types=1);

namespace App\Modules\Notebook;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Ownership-scoped controller for student mistake notebook, PDF downloads,
 * online practice quizzes, and public read-only quiz share links.
 */
final class StudentNotebookController
{
    private StudentNotebookService $notebook;
    private StudentNotebookPdfService $pdf;
    private StudentNotebookQuizService $quiz;

    public function __construct(
        ?StudentNotebookService $notebook = null,
        ?StudentNotebookPdfService $pdf = null,
        ?StudentNotebookQuizService $quiz = null
    ) {
        $this->notebook = $notebook ?? new StudentNotebookService();
        $this->pdf = $pdf ?? new StudentNotebookPdfService($this->notebook);
        $this->quiz = $quiz ?? new StudentNotebookQuizService($this->notebook);
    }

    public function summary(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, $this->notebook->getSummary($studentId));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] summary failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در بارگذاری خلاصه دفترچه اشتباهات.', 500);
        }
    }

    public function listItems(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $result = $this->notebook->listItems($studentId, $request->getQueryParams());
            return ResponseHelper::json($response, $result['items'], $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] listItems failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در بارگذاری سؤال‌های دفترچه.', 500);
        }
    }

    public function setProgress(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $itemKey = (string) ($body['item_key'] ?? '');
            $status = (string) ($body['status'] ?? '');
            return ResponseHelper::json($response, $this->notebook->setItemProgress($studentId, $itemKey, $status));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] setProgress failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ثبت وضعیت مرور سؤال.', 500);
        }
    }

    public function generatePdf(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $type = (string) ($body['type'] ?? 'question');
            $result = $this->pdf->generateAndDownload($studentId, $body, $type);

            $encodedName = rawurlencode($result['download_file_name']);
            $asciiFallback = 'notebook-' . $studentId . '.pdf';
            $response->getBody()->write($result['bytes']);
            return $response
                ->withStatus(200)
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', "attachment; filename=\"{$asciiFallback}\"; filename*=UTF-8''{$encodedName}")
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', 'no-store');
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] generatePdf failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در تولید فایل PDF دفترچه.', 500);
        }
    }

    public function listQuizzes(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, ['quizzes' => $this->quiz->listQuizzes($studentId)]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] listQuizzes failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در بارگذاری تاریخچه آزمون‌های تمرینی.', 500);
        }
    }

    public function createQuiz(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            return ResponseHelper::json($response, $this->quiz->createQuiz($studentId, $body), null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] createQuiz failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ساخت آزمون تمرینی.', 500);
        }
    }

    public function getQuiz(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $quizId = (int) ($args['id'] ?? 0);
            return ResponseHelper::json($response, $this->quiz->getQuizDetail($studentId, $quizId));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] getQuiz failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در بارگذاری آزمون تمرینی.', 500);
        }
    }

    public function submitQuiz(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $quizId = (int) ($args['id'] ?? 0);
            $body = (array) ($request->getParsedBody() ?? []);
            $answers = is_array($body['answers'] ?? null) ? $body['answers'] : [];
            $duration = isset($body['duration_seconds']) && is_numeric($body['duration_seconds'])
                ? (int) $body['duration_seconds']
                : null;
            return ResponseHelper::json($response, $this->quiz->submitQuiz($studentId, $quizId, $answers, $duration));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] submitQuiz failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ثبت و تصحیح آزمون تمرینی.', 500);
        }
    }

    public function markQuizMastered(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $quizId = (int) ($args['id'] ?? 0);
            return ResponseHelper::json($response, $this->quiz->markCorrectAsMastered($studentId, $quizId));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] markQuizMastered failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ثبت وضعیت یادگیری.', 500);
        }
    }

    public function createShareLink(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $quizId = (int) ($args['id'] ?? 0);
            return ResponseHelper::json($response, $this->quiz->createShareLink($studentId, $quizId), null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] createShareLink failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ساخت لینک اشتراک‌گذاری.', 500);
        }
    }

    public function revokeShareLink(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $quizId = (int) ($args['id'] ?? 0);
            return ResponseHelper::json($response, $this->quiz->revokeShareLinks($studentId, $quizId));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] revokeShareLink failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در لغو لینک اشتراک‌گذاری.', 500);
        }
    }

    public function getPublicSharedQuiz(Request $request, Response $response, array $args): Response
    {
        try {
            $token = (string) ($args['token'] ?? '');
            return ResponseHelper::json($response, $this->quiz->getPublicSharedQuiz($token));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[StudentNotebookController] getPublicSharedQuiz failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'لینک کارنامه آزمون تمرینی در دسترس نیست.', 500);
        }
    }
}
