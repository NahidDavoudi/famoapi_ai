<?php

declare(strict_types=1);

namespace App\Modules\Tuition;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * HTTP controller for the Tuition Management System v1 (/api/v1/tuition/*).
 */
class TuitionController
{
    private ?TuitionService $service;

    public function __construct(?TuitionService $service = null)
    {
        $this->service = $service;
    }

    private function service(): TuitionService
    {
        if ($this->service === null) {
            $this->service = new TuitionService();
        }
        return $this->service;
    }

    /**
     * Extract authenticated actor metadata (id, role, client IP) from PSR-7 request.
     *
     * @return array{id: int, role: string, ip_address: ?string}
     */
    private function extractActor(Request $request): array
    {
        $user = $request->getAttribute('user');
        $userId = 0;
        if (isset($user->sub) && is_numeric($user->sub)) {
            $userId = (int) $user->sub;
        } elseif (isset($user->id) && is_numeric($user->id)) {
            $userId = (int) $user->id;
        }

        $role = isset($user->role) ? (string) $user->role : '';
        $serverParams = $request->getServerParams();
        $ip = isset($serverParams['REMOTE_ADDR']) && is_string($serverParams['REMOTE_ADDR'])
            ? substr($serverParams['REMOTE_ADDR'], 0, 45)
            : null;

        return [
            'id'         => $userId,
            'role'       => $role,
            'ip_address' => $ip,
        ];
    }

    /**
     * 1) GET /api/v1/tuition/term-suggestions?within_days=7&search=&page=&per_page=
     */
    public function termSuggestions(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $withinDays = isset($q['within_days']) && $q['within_days'] !== ''
            ? (ctype_digit((string) $q['within_days']) ? (int) $q['within_days'] : -1)
            : 7;
        $search = isset($q['search']) && is_string($q['search']) ? $q['search'] : null;
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 20)));

        try {
            $result = $this->service()->listTermSuggestions($withinDays, $search, $page, $perPage);
            return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 2) POST /api/v1/tuition/terms/bulk
     */
    public function createTermsBulk(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['items']) || !is_array($body['items'])) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'فیلد items الزامی و باید یک آرایه باشد', 422);
        }

        try {
            $result = $this->service()->createTermsBulk($body['items'], $this->extractActor($request));
            $status = count($result['created']) > 0 ? 201 : 200;
            return ResponseHelper::json($response, $result, null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 3) GET /api/v1/tuition/terms
     */
    public function listTerms(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 20)));
        $sort = isset($q['sort']) && is_string($q['sort']) && $q['sort'] !== '' ? $q['sort'] : 'due_date';
        $order = isset($q['order']) && is_string($q['order']) && $q['order'] !== '' ? $q['order'] : 'desc';

        $filters = [
            'student_id'      => $q['student_id'] ?? null,
            'subscription_id' => $q['subscription_id'] ?? null,
            'settlement'      => $q['settlement'] ?? null,
            'overdue'         => $q['overdue'] ?? null,
            'due_from'        => $q['due_from'] ?? null,
            'due_to'          => $q['due_to'] ?? null,
            'status'          => $q['status'] ?? null,
            'search'          => $q['search'] ?? null,
        ];

        try {
            $result = $this->service()->listTerms($filters, $page, $perPage, $sort, $order);
            return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/tuition/summary
     */
    public function summary(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $filters = [
            'student_id'      => $q['student_id'] ?? null,
            'subscription_id' => $q['subscription_id'] ?? null,
            'settlement'      => $q['settlement'] ?? null,
            'overdue'         => $q['overdue'] ?? null,
            'due_from'        => $q['due_from'] ?? null,
            'due_to'          => $q['due_to'] ?? null,
            'status'          => $q['status'] ?? null,
            'search'          => $q['search'] ?? null,
        ];

        try {
            $summary = $this->service()->getTermsSummary($filters);
            return ResponseHelper::json($response, $summary);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 4) GET /api/v1/tuition/terms/{id}
     */
    public function getTerm(Request $request, Response $response, array $args): Response
    {
        $termId = (int) ($args['id'] ?? 0);
        try {
            $term = $this->service()->getTermDetail($termId);
            return ResponseHelper::json($response, $term);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 5) PATCH /api/v1/tuition/terms/{id}
     */
    public function updateTerm(Request $request, Response $response, array $args): Response
    {
        $termId = (int) ($args['id'] ?? 0);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'بدنه درخواست باید یک شیء JSON معتبر باشد', 422);
        }

        try {
            $term = $this->service()->updateTerm($termId, $body, $this->extractActor($request));
            return ResponseHelper::json($response, $term);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 6) POST /api/v1/tuition/terms/{id}/payments
     */
    public function recordPayment(Request $request, Response $response, array $args): Response
    {
        $termId = (int) ($args['id'] ?? 0);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'بدنه درخواست باید یک شیء JSON معتبر باشد', 422);
        }

        try {
            $result = $this->service()->recordPayment($termId, $body, $this->extractActor($request));
            $status = $result['created'] ? 201 : 200;
            return ResponseHelper::json($response, $result['payment'], null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 7) POST /api/v1/tuition/payments/{id}/reverse
     */
    public function reversePayment(Request $request, Response $response, array $args): Response
    {
        $paymentId = (int) ($args['id'] ?? 0);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'بدنه درخواست باید یک شیء JSON معتبر باشد', 422);
        }

        try {
            $reversal = $this->service()->reversePayment($paymentId, $body['reason'] ?? null, $this->extractActor($request));
            return ResponseHelper::json($response, $reversal, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 8) GET /api/v1/tuition/students/{student_id}/statement
     */
    public function studentStatement(Request $request, Response $response, array $args): Response
    {
        $studentId = (int) ($args['student_id'] ?? 0);
        try {
            $statement = $this->service()->getStudentStatement($studentId);
            return ResponseHelper::json($response, $statement);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 9) GET /api/v1/tuition/audit-log
     */
    public function auditLog(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($q['per_page'] ?? 20)));

        $filters = [
            'entity_type'   => $q['entity_type'] ?? null,
            'entity_id'     => $q['entity_id'] ?? null,
            'actor_user_id' => $q['actor_user_id'] ?? null,
            'from'          => $q['from'] ?? null,
            'to'            => $q['to'] ?? null,
        ];

        try {
            $result = $this->service()->listAuditLogs($filters, $page, $perPage);
            return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 10) GET /api/v1/tuition/export?format=xlsx|csv&<same filters as listTerms>
     */
    public function export(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $format = isset($q['format']) && is_string($q['format']) && $q['format'] !== '' ? $q['format'] : 'csv';
        $sort = isset($q['sort']) && is_string($q['sort']) && $q['sort'] !== '' ? $q['sort'] : 'due_date';
        $order = isset($q['order']) && is_string($q['order']) && $q['order'] !== '' ? $q['order'] : 'desc';

        $filters = [
            'student_id'      => $q['student_id'] ?? null,
            'subscription_id' => $q['subscription_id'] ?? null,
            'settlement'      => $q['settlement'] ?? null,
            'overdue'         => $q['overdue'] ?? null,
            'due_from'        => $q['due_from'] ?? null,
            'due_to'          => $q['due_to'] ?? null,
            'status'          => $q['status'] ?? null,
            'search'          => $q['search'] ?? null,
        ];

        try {
            $exported = $this->service()->exportTerms($format, $filters, $sort, $order);
            $response->getBody()->write($exported['content']);

            return $response
                ->withStatus(200)
                ->withHeader('Content-Type', $exported['content_type'])
                ->withHeader('Content-Disposition', 'attachment; filename="' . $exported['filename'] . '"')
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * 11) GET /api/v1/tuition/payments/{id}/receipt
     */
    public function paymentReceipt(Request $request, Response $response, array $args): Response
    {
        $paymentId = (int) ($args['id'] ?? 0);
        try {
            $receipt = $this->service()->getPaymentReceipt($paymentId);
            return ResponseHelper::json($response, $receipt);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
