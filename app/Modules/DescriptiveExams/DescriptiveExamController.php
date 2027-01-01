<?php

declare(strict_types=1);

namespace App\Modules\DescriptiveExams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DescriptiveExamController
{
    private DescriptiveExamService $service;

    public function __construct(?DescriptiveExamService $service = null)
    {
        $this->service = $service ?? new DescriptiveExamService();
    }

    public function list(Request $request, Response $response): Response
    {
        try {
            $query = $request->getQueryParams();
            $result = $this->service->list($query);
            return ResponseHelper::json($response, $result['items'], 200, $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[DescriptiveExamController] list failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در دریافت نمرات تشریحی.', 500);
        }
    }

    public function listSubjects(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, ['subjects' => $this->service->listSubjects()]);
        } catch (\Throwable $e) {
            error_log('[DescriptiveExamController] listSubjects failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در دریافت لیست دروس.', 500);
        }
    }

    public function create(Request $request, Response $response): Response
    {
        try {
            $body = $this->parseBody($request);
            $userId = $this->currentUserId($request);
            $item = $this->service->create($body, $userId);
            return ResponseHelper::json($response, $item, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[DescriptiveExamController] create failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ثبت نمره تشریحی.', 500);
        }
    }

    public function createBulk(Request $request, Response $response): Response
    {
        try {
            $body = $this->parseBody($request);
            $userId = $this->currentUserId($request);
            $result = $this->service->createBulk($body, $userId);
            return ResponseHelper::json($response, $result, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[DescriptiveExamController] createBulk failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ثبت گروهی نمرات تشریحی.', 500);
        }
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        try {
            $id = (int) ($args['id'] ?? 0);
            $body = $this->parseBody($request);
            $item = $this->service->update($id, $body);
            return ResponseHelper::json($response, $item);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[DescriptiveExamController] update failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در ویرایش نمره تشریحی.', 500);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            $id = (int) ($args['id'] ?? 0);
            $this->service->delete($id);
            return ResponseHelper::json($response, ['deleted' => true, 'id' => $id]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[DescriptiveExamController] delete failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در حذف نمره تشریحی.', 500);
        }
    }

    public function listStudent(Request $request, Response $response): Response
    {
        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $query = $request->getQueryParams();
            $result = $this->service->listForStudent($studentId, $query);
            return ResponseHelper::json($response, $result);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (\Throwable $e) {
            error_log('[DescriptiveExamController] listStudent failed: ' . $e->getMessage());
            return ResponseHelper::error($response, 'INTERNAL_ERROR', 'خطا در دریافت نمرات تشریحی.', 500);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseBody(Request $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }
        $raw = (string) $request->getBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function currentUserId(Request $request): ?int
    {
        $user = $request->getAttribute('user');
        if (is_object($user) && isset($user->sub) && is_numeric($user->sub)) {
            return (int) $user->sub;
        }
        if (is_object($user) && isset($user->id) && is_numeric($user->id)) {
            return (int) $user->id;
        }
        return null;
    }
}
