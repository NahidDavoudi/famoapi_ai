<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Core\Database;
use PDO;
use Throwable;

final class NotificationRepository
{
    private ?PDO $db;
    private ?bool $hasTableCache = null;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db;
    }

    public function hasTable(): bool
    {
        if ($this->hasTableCache !== null) {
            return $this->hasTableCache;
        }
        try {
            $this->db()->query('SELECT 1 FROM notifications LIMIT 1');
            return $this->hasTableCache = true;
        } catch (Throwable) {
            return $this->hasTableCache = false;
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    public function create(
        int $recipientUserId,
        string $type,
        string $title,
        ?string $body = null,
        ?array $payload = null
    ): ?int {
        if (!$this->hasTable() || $recipientUserId <= 0) {
            return null;
        }

        $payloadJson = null;
        if ($payload !== null) {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $payloadJson = $encoded !== false ? $encoded : null;
        }

        $stmt = $this->db()->prepare(
            'INSERT INTO notifications (recipient_user_id, type, title, body, payload_json)
             VALUES (:recipient_user_id, :type, :title, :body, :payload_json)'
        );
        $stmt->execute([
            ':recipient_user_id' => $recipientUserId,
            ':type'              => mb_substr(trim($type), 0, 64, 'UTF-8'),
            ':title'             => mb_substr(trim($title), 0, 255, 'UTF-8'),
            ':body'              => $body !== null ? trim($body) : null,
            ':payload_json'      => $payloadJson,
        ]);

        return (int) $this->db()->lastInsertId();
    }

    /**
     * @return array{notifications: array<int, array<string, mixed>>, unread_count: int, latest_id: int}
     */
    public function listForUser(
        int $recipientUserId,
        bool $unreadOnly = false,
        int $sinceId = 0,
        int $limit = 30
    ): array {
        if (!$this->hasTable() || $recipientUserId <= 0) {
            return ['notifications' => [], 'unread_count' => 0, 'latest_id' => 0];
        }

        $limit = max(1, min(100, $limit));
        $where = ['recipient_user_id = :uid'];
        $params = [':uid' => $recipientUserId];
        if ($unreadOnly) {
            $where[] = 'read_at IS NULL';
        }
        if ($sinceId > 0) {
            $where[] = 'id > :since_id';
            $params[':since_id'] = $sinceId;
        }

        $sql = 'SELECT id, recipient_user_id, type, title, body, payload_json, read_at, created_at
                  FROM notifications
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY id DESC
                 LIMIT ' . $limit;
        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $payload = null;
            if (is_string($row['payload_json'] ?? null) && trim($row['payload_json']) !== '') {
                $decoded = json_decode($row['payload_json'], true);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            }
            $items[] = [
                'id'         => (int) $row['id'],
                'type'       => (string) $row['type'],
                'title'      => (string) $row['title'],
                'body'       => $row['body'] !== null ? (string) $row['body'] : null,
                'payload'    => $payload,
                'is_read'    => $row['read_at'] !== null,
                'read_at'    => $row['read_at'] !== null ? (string) $row['read_at'] : null,
                'created_at' => (string) $row['created_at'],
            ];
        }

        $countStmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM notifications WHERE recipient_user_id = :uid AND read_at IS NULL'
        );
        $countStmt->execute([':uid' => $recipientUserId]);
        $unreadCount = (int) $countStmt->fetchColumn();

        $latestStmt = $this->db()->prepare(
            'SELECT COALESCE(MAX(id), 0) FROM notifications WHERE recipient_user_id = :uid'
        );
        $latestStmt->execute([':uid' => $recipientUserId]);
        $latestId = (int) $latestStmt->fetchColumn();

        return [
            'notifications' => $items,
            'unread_count'  => $unreadCount,
            'latest_id'     => $latestId,
        ];
    }

    public function markRead(int $notificationId, int $recipientUserId): bool
    {
        if (!$this->hasTable() || $notificationId <= 0 || $recipientUserId <= 0) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->db()->prepare(
            'UPDATE notifications
                SET read_at = COALESCE(read_at, :read_at)
              WHERE id = :id AND recipient_user_id = :uid'
        );
        $stmt->execute([
            ':read_at' => $now,
            ':id'      => $notificationId,
            ':uid'     => $recipientUserId,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function markAllRead(int $recipientUserId): int
    {
        if (!$this->hasTable() || $recipientUserId <= 0) {
            return 0;
        }
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->db()->prepare(
            'UPDATE notifications
                SET read_at = :read_at
              WHERE recipient_user_id = :uid AND read_at IS NULL'
        );
        $stmt->execute([
            ':read_at' => $now,
            ':uid'     => $recipientUserId,
        ]);
        return $stmt->rowCount();
    }

    /**
     * Find all user accounts linked to an instructor.
     *
     * @return array<int, int>
     */
    public function findTeacherUserIdsByInstructor(int $instructorId): array
    {
        if ($instructorId <= 0) {
            return [];
        }
        try {
            $stmt = $this->db()->prepare(
                "SELECT id FROM users WHERE role = 'teacher' AND linked_id = :instructor_id"
            );
            $stmt->execute([':instructor_id' => $instructorId]);
            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        } catch (Throwable) {
            return [];
        }
    }

    private function db(): PDO
    {
        return $this->db ?? Database::getConnection();
    }
}
