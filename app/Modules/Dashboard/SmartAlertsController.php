<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * HTTP controller for proactive early-warning alerts and student smart insights.
 */
class SmartAlertsController
{
    private ?SmartAlertsService $service;

    public function __construct(?SmartAlertsService $service = null)
    {
        $this->service = $service;
    }

    private function service(): SmartAlertsService
    {
        if ($this->service === null) {
            $this->service = new SmartAlertsService();
        }
        return $this->service;
    }

    /**
     * GET /api/v1/dashboard/smart-alerts (admin, supporter, internal_manager)
     */
    public function adminAlerts(Request $request, Response $response): Response
    {
        try {
            $user = $request->getAttribute('user');
            $role = is_object($user) ? strtolower((string) ($user->role ?? '')) : '';
            $supporterId = null;
            if ($role === 'supporter') {
                $supporterId = isset($user->supporter_id) ? (int) $user->supporter_id : (int) ($user->linked_id ?? 0);
                if ($supporterId <= 0) {
                    $supporterId = null;
                }
            }

            $q = $request->getQueryParams();
            $limit = isset($q['limit']) ? (int) $q['limit'] : 30;
            $data = $this->service()->getAdminAlerts($supporterId, $limit);
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/student/smart-insights (student_only)
     */
    public function studentInsights(Request $request, Response $response): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }
            $data = $this->service()->getStudentInsights($studentId);
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * GET /api/v1/mcp/smart-alerts (X-Mcp-Key protected read-only analytics endpoint)
     */
    public function mcpAlerts(Request $request, Response $response): Response
    {
        try {
            $q = $request->getQueryParams();
            $limit = isset($q['limit']) ? (int) $q['limit'] : 25;
            $actorRole = strtolower(trim($request->getHeaderLine('X-Mcp-Actor-Role')));
            $actorId = (int) trim($request->getHeaderLine('X-Mcp-Actor-Id'));
            $supporterId = ($actorRole === 'supporter' && $actorId > 0) ? $actorId : null;

            $data = $this->service()->getAdminAlerts($supporterId, $limit);
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
