<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Core\ResponseHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class NotificationController
{
    private NotificationService $service;

    public function __construct(?NotificationService $service = null)
    {
        $this->service = $service ?? new NotificationService();
    }

    public function list(Request $request, Response $response): Response
    {
        $userId = $this->resolveUserId($request);
        if ($userId <= 0) {
            return ResponseHelper::error($response, 'UNAUTHORIZED', 'احراز هویت نامعتبر است.', 401);
        }

        $q = $request->getQueryParams();
        $unreadOnly = !empty($q['unread_only']) && $q['unread_only'] !== '0' && $q['unread_only'] !== 'false';
        $sinceId = isset($q['since_id']) && ctype_digit((string) $q['since_id']) ? (int) $q['since_id'] : 0;
        $limit = isset($q['limit']) && ctype_digit((string) $q['limit']) ? (int) $q['limit'] : 30;

        $data = $this->service->listForUser($userId, $unreadOnly, $sinceId, $limit);
        return ResponseHelper::json($response, $data);
    }

    public function markRead(Request $request, Response $response, array $args): Response
    {
        $userId = $this->resolveUserId($request);
        if ($userId <= 0) {
            return ResponseHelper::error($response, 'UNAUTHORIZED', 'احراز هویت نامعتبر است.', 401);
        }

        $notificationId = (int) ($args['id'] ?? 0);
        if ($notificationId <= 0) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'شناسه اعلان نامعتبر است.', 422);
        }

        $updated = $this->service->markRead($notificationId, $userId);
        return ResponseHelper::json($response, ['id' => $notificationId, 'marked' => $updated]);
    }

    public function markAllRead(Request $request, Response $response): Response
    {
        $userId = $this->resolveUserId($request);
        if ($userId <= 0) {
            return ResponseHelper::error($response, 'UNAUTHORIZED', 'احراز هویت نامعتبر است.', 401);
        }

        $count = $this->service->markAllRead($userId);
        return ResponseHelper::json($response, ['marked_count' => $count]);
    }

    private function resolveUserId(Request $request): int
    {
        $user = $request->getAttribute('user');
        if (!is_object($user)) {
            return 0;
        }
        return (int) ($user->sub ?? $user->id ?? 0);
    }
}
