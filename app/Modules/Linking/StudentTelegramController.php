<?php

declare(strict_types=1);

namespace App\Modules\Linking;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Student-facing Telegram link status & self-unlink endpoints.
 * GET  /api/v1/student/telegram
 * POST /api/v1/student/telegram/unlink
 */
class StudentTelegramController
{
    private ?PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db;
    }

    private function db(): PDO
    {
        if ($this->db === null) {
            $this->db = Database::getConnection();
        }
        return $this->db;
    }

    public function status(Request $request, Response $response): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }

            $stmt = $this->db()->prepare(
                "SELECT id, telegram_user_id, is_blocked, linked_at, updated_at
                 FROM telegram_links
                 WHERE role = 'student' AND account_id = :student_id
                 LIMIT 1"
            );
            $stmt->execute([':student_id' => $studentId]);
            $link = $stmt->fetch(PDO::FETCH_ASSOC);

            $unreadStmt = $this->db()->prepare(
                "SELECT COUNT(*) AS cnt
                 FROM report_messages
                 WHERE student_id = :student_id
                   AND sender_role IN ('supporter', 'broadcast')
                   AND read_by_student = 0"
            );
            $unreadStmt->execute([':student_id' => $studentId]);
            $unreadCount = (int) ($unreadStmt->fetchColumn() ?: 0);

            $lastReportStmt = $this->db()->prepare(
                "SELECT MAX(rt.day) AS last_day
                 FROM report_threads rt
                 INNER JOIN report_messages rm ON rm.thread_id = rt.id
                 WHERE rt.student_id = :student_id
                   AND rm.sender_role = 'student'"
            );
            $lastReportStmt->execute([':student_id' => $studentId]);
            $lastReportDay = $lastReportStmt->fetchColumn();

            $maskedTelegramId = null;
            if ($link) {
                $rawId = (string) $link['telegram_user_id'];
                $len = strlen($rawId);
                $maskedTelegramId = $len > 4
                    ? str_repeat('*', max(2, $len - 4)) . substr($rawId, -4)
                    : $rawId;
            }

            $botUsername = trim((string) ($_ENV['TELEGRAM_BOT_USERNAME'] ?? ''));

            return ResponseHelper::json($response, [
                'linked'             => (bool) $link,
                'is_blocked'         => $link ? ((int) $link['is_blocked'] === 1) : false,
                'masked_telegram_id' => $maskedTelegramId,
                'linked_at'          => $link ? (string) $link['linked_at'] : null,
                'bot_username'       => $botUsername !== '' ? ltrim($botUsername, '@') : null,
                'unread_replies'     => $unreadCount,
                'last_report_day'    => is_string($lastReportDay) && $lastReportDay !== '' ? $lastReportDay : null,
            ]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function unlink(Request $request, Response $response): Response
    {
        try {
            $studentId = StudentScope::selfId($request);
            if ($studentId <= 0) {
                throw new ApiException('حساب کاربری به دانش‌آموزی متصل نیست', 403, 'FORBIDDEN');
            }

            $stmt = $this->db()->prepare(
                "DELETE FROM telegram_links WHERE role = 'student' AND account_id = :student_id"
            );
            $stmt->execute([':student_id' => $studentId]);

            return ResponseHelper::json($response, [
                'unlinked' => $stmt->rowCount() > 0,
            ]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
