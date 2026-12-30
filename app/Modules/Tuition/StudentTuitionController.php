<?php

declare(strict_types=1);

namespace App\Modules\Tuition;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Stream;

/**
 * Student-facing Tuition endpoints (/api/v1/student/tuition/*).
 * Owner student_id is always derived from the authenticated JWT.
 */
class StudentTuitionController
{
    private ?TuitionReceiptService $receiptService;

    public function __construct(?TuitionReceiptService $receiptService = null)
    {
        $this->receiptService = $receiptService;
    }

    private function service(): TuitionReceiptService
    {
        if ($this->receiptService === null) {
            $this->receiptService = new TuitionReceiptService();
        }
        return $this->receiptService;
    }

    /**
     * GET /api/v1/student/tuition/statement
     */
    public function statement(Request $request, Response $response): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }
            $data = $this->service()->getStudentStatementWithReceipts($studentId);
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/student/tuition/terms/{id}/receipts
     */
    public function submitReceipt(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }
            $termId = (int) ($args['id'] ?? 0);
            if ($termId <= 0) {
                throw new ApiException('شناسه ترم نامعتبر است', 422, 'VALIDATION_ERROR');
            }

            $files = $request->getUploadedFiles();
            $uploaded = $files['receipt'] ?? ($files['file'] ?? null);
            if (!$uploaded instanceof UploadedFileInterface && !is_array($uploaded)) {
                throw new ApiException('فایل رسید (receipt) الزامی است', 422, 'VALIDATION_ERROR');
            }

            $body = $request->getParsedBody();
            $data = $this->service()->submitReceipt(
                $studentId,
                $termId,
                is_array($body) ? $body : [],
                $uploaded
            );
            return ResponseHelper::json($response, $data, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/student/tuition/receipts/{id}/file
     */
    public function downloadReceiptFile(Request $request, Response $response, array $args): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }
            $receiptId = (int) ($args['id'] ?? 0);
            $file = $this->service()->resolveReceiptFile($receiptId, $studentId);

            $stream = fopen($file['path'], 'rb');
            if ($stream === false) {
                throw new ApiException('خطا در خواندن فایل رسید', 500, 'FILE_ERROR');
            }
            return $response
                ->withHeader('Content-Type', $file['mime'])
                ->withHeader('Content-Disposition', 'inline; filename="' . $file['filename'] . '"')
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withBody(new Stream($stream));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
