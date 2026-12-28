<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use Throwable;

final class NotificationService
{
    private NotificationRepository $repo;

    public function __construct(?NotificationRepository $repo = null)
    {
        $this->repo = $repo ?? new NotificationRepository();
    }

    /**
     * @param array<string, mixed> $referral Detailed referral array from ReferralService
     */
    public function notifyReferralCreated(array $referral): void
    {
        $instructorId = isset($referral['instructor_id']) ? (int) $referral['instructor_id'] : 0;
        if ($instructorId <= 0) {
            return;
        }
        try {
            $userIds = $this->repo->findTeacherUserIdsByInstructor($instructorId);
            if ($userIds === []) {
                return;
            }
            $studentName = trim((string) ($referral['student_name'] ?? 'دانش‌آموز'));
            $classroomName = trim((string) ($referral['classroom_name'] ?? 'کلاس رفع اشکال'));
            $title = 'ارجاع شاگرد جدید';
            $body = "دانش‌آموز «{$studentName}» به کلاس «{$classroomName}» ارجاع شد.";
            $payload = [
                'referral_id'      => (int) ($referral['id'] ?? 0),
                'daily_session_id' => (int) ($referral['daily_session_id'] ?? 0),
                'student_id'       => (int) ($referral['student_id'] ?? 0),
                'student_name'     => $studentName,
                'classroom_id'     => (int) ($referral['classroom_id'] ?? 0),
                'classroom_name'   => $classroomName,
                'exam_session_id'  => isset($referral['exam_session_id']) && $referral['exam_session_id'] !== null
                    ? (int) $referral['exam_session_id']
                    : null,
            ];
            foreach ($userIds as $uid) {
                $this->repo->create($uid, 'referral_created', $title, $body, $payload);
            }
        } catch (Throwable $e) {
            error_log('[NotificationService::notifyReferralCreated] ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $referral Detailed referral array from ReferralService
     */
    public function notifyReferralCancelled(array $referral): void
    {
        $instructorId = isset($referral['instructor_id']) ? (int) $referral['instructor_id'] : 0;
        if ($instructorId <= 0) {
            return;
        }
        try {
            $userIds = $this->repo->findTeacherUserIdsByInstructor($instructorId);
            if ($userIds === []) {
                return;
            }
            $studentName = trim((string) ($referral['student_name'] ?? 'دانش‌آموز'));
            $classroomName = trim((string) ($referral['classroom_name'] ?? 'کلاس رفع اشکال'));
            $title = 'لغو ارجاع';
            $body = "ارجاع دانش‌آموز «{$studentName}» به کلاس «{$classroomName}» لغو شد.";
            $payload = [
                'referral_id'      => (int) ($referral['id'] ?? 0),
                'daily_session_id' => (int) ($referral['daily_session_id'] ?? 0),
                'student_id'       => (int) ($referral['student_id'] ?? 0),
                'student_name'     => $studentName,
                'classroom_id'     => (int) ($referral['classroom_id'] ?? 0),
                'classroom_name'   => $classroomName,
            ];
            foreach ($userIds as $uid) {
                $this->repo->create($uid, 'referral_cancelled', $title, $body, $payload);
            }
        } catch (Throwable $e) {
            error_log('[NotificationService::notifyReferralCancelled] ' . $e->getMessage());
        }
    }

    /**
     * @return array{notifications: array<int, array<string, mixed>>, unread_count: int, latest_id: int}
     */
    public function listForUser(int $userId, bool $unreadOnly = false, int $sinceId = 0, int $limit = 30): array
    {
        return $this->repo->listForUser($userId, $unreadOnly, $sinceId, $limit);
    }

    public function markRead(int $notificationId, int $userId): bool
    {
        return $this->repo->markRead($notificationId, $userId);
    }

    public function markAllRead(int $userId): int
    {
        return $this->repo->markAllRead($userId);
    }
}
