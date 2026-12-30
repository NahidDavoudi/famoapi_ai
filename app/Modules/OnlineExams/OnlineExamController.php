<?php

declare(strict_types=1);

namespace App\Modules\OnlineExams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

final class OnlineExamController
{
    private ?OnlineExamService $service;

    public function __construct(?OnlineExamService $service = null)
    {
        $this->service = $service;
    }

    private function service(): OnlineExamService
    {
        return $this->service ??= new OnlineExamService();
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

    // ── Admin endpoints ──────────────────────────────────────────────────────

    public function listAdmin(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, ['exams' => $this->service()->listForAdmin()]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::listAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'دریافت فهرست آزمون‌های آنلاین ناموفق بود.', 500);
        }
    }

    public function getAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            return ResponseHelper::json($response, $this->service()->getForAdmin((int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function createAdmin(Request $request, Response $response): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $files = $request->getUploadedFiles();
            $created = $this->service()->createExam($body, $files, $this->actorUserId($request));
            return ResponseHelper::json($response, $created, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::createAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'ایجاد آزمون آنلاین ناموفق بود.', 500);
        }
    }

    public function updateAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $files = $request->getUploadedFiles();
            $updated = $this->service()->updateExam((int) ($args['id'] ?? 0), $body, $files);
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::updateAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'ویرایش آزمون آنلاین ناموفق بود.', 500);
        }
    }

    public function toggleRelease(Request $request, Response $response, array $args): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $released = !empty($body['answers_released']);
            $updated = $this->service()->setAnswersReleased((int) ($args['id'] ?? 0), $released, $this->actorUserId($request));
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function assignStudents(Request $request, Response $response, array $args): Response
    {
        try {
            $body = (array) ($request->getParsedBody() ?? []);
            $ids = $body['student_ids'] ?? [];
            $updated = $this->service()->assignStudents((int) ($args['id'] ?? 0), is_array($ids) ? $ids : [], $this->actorUserId($request));
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function removeStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $updated = $this->service()->removeStudent((int) ($args['id'] ?? 0), (int) ($args['studentId'] ?? 0));
            return ResponseHelper::json($response, $updated);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function deleteAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            $this->service()->deleteExam((int) ($args['id'] ?? 0));
            return ResponseHelper::json($response, ['deleted' => true]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function downloadPdfAdmin(Request $request, Response $response, array $args): Response
    {
        try {
            $pdf = $this->service()->downloadPdf((int) ($args['id'] ?? 0), (string) ($args['kind'] ?? 'question'), null);
            return $this->streamPdf($response, $pdf['bytes'], $pdf['file_name']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::downloadPdfAdmin] ' . $e->getMessage());
            return ResponseHelper::error($response, 'PDF_DOWNLOAD_FAILED', 'دریافت PDF موقتاً ممکن نیست.', 502);
        }
    }

    // ── Student endpoints ────────────────────────────────────────────────────

    public function listStudent(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, ['exams' => $this->service()->listForStudent($studentId)]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::listStudent] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'فهرست آزمون‌های آنلاین در دسترس نیست.', 500);
        }
    }

    public function getStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, $this->service()->getForStudent($studentId, (int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function startStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $mode = isset($body['mode']) ? (string) $body['mode'] : null;
            return ResponseHelper::json($response, $this->service()->startForStudent($studentId, (int) ($args['id'] ?? 0), $mode));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function questionsStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            return ResponseHelper::json($response, $this->service()->getInteractiveQuestions($studentId, (int) ($args['id'] ?? 0)));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function saveDraftStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $answers = is_array($body['answers'] ?? null) ? $body['answers'] : [];
            $flagged = is_array($body['flagged'] ?? null) ? $body['flagged'] : [];
            return ResponseHelper::json($response, $this->service()->saveDraft($studentId, (int) ($args['id'] ?? 0), $answers, $flagged));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function submitStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $body = (array) ($request->getParsedBody() ?? []);
            $answers = array_key_exists('answers', $body) && is_array($body['answers']) ? $body['answers'] : null;
            $flagged = array_key_exists('flagged', $body) && is_array($body['flagged']) ? $body['flagged'] : null;
            return ResponseHelper::json($response, $this->service()->submitForStudent($studentId, (int) ($args['id'] ?? 0), $answers, $flagged));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::submitStudent] ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'ثبت نهایی آزمون ناموفق بود.', 500);
        }
    }

    public function downloadPdfStudent(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $pdf = $this->service()->downloadPdf((int) ($args['id'] ?? 0), (string) ($args['kind'] ?? 'question'), $studentId);
            return $this->streamPdf($response, $pdf['bytes'], $pdf['file_name']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[OnlineExamController::downloadPdfStudent] ' . $e->getMessage());
            return ResponseHelper::error($response, 'PDF_DOWNLOAD_FAILED', 'دریافت PDF موقتاً ممکن نیست.', 502);
        }
    }

    private function streamPdf(Response $response, string $bytes, string $fileName): Response
    {
        $clean = str_replace(["\r", "\n", '"'], '', basename($fileName !== '' ? $fileName : 'exam.pdf'));
        $ascii = trim((string) preg_replace('/[^\x20-\x7E]/', '_', $clean));
        if ($ascii === '' || $ascii === '_.pdf') {
            $ascii = 'exam.pdf';
        }
        $response->getBody()->write($bytes);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($clean))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
