<?php

namespace App\Modules\Students;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\JwtRevocation;
use App\Core\Pagination;
use App\Core\PasswordGenerator;
use App\Core\PhoneNumber;
use App\Core\Sorting;
use App\Modules\ActivityLogs\ActivityLog;
use App\Modules\ParentContacts\ParentContact;
use App\Modules\Supporters\Supporter;

class StudentService
{
    public function list(array $filters, int $page, int $perPage, array $sortParams = []): array
    {
        $total      = Student::countAll($filters);
        $pagination = Pagination::build($page, $perPage, $total);
        $sort       = Student::resolveSort($sortParams);

        $items = Student::findAll($filters, $pagination['page'], $pagination['per_page'], $sort['order_by']);
        $items = $this->attachParentContactSummaries($items);

        return [
            'items'      => $items,
            'pagination' => Sorting::attachToPagination($pagination, $sort),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function attachParentContactSummaries(array $items): array
    {
        if ($items === []) {
            return $items;
        }

        $studentIds = array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $items);
        $summaries = ParentContact::summarizeByStudentIds($studentIds);

        foreach ($items as &$row) {
            $sid = (int) ($row['id'] ?? 0);
            $summary = $summaries[$sid] ?? [
                'parent_contacts_count' => 0,
                'has_parent_contact'    => false,
                'primary_parent_name'   => null,
                'primary_parent_phone'  => null,
            ];
            $row['parent_contacts_count'] = $summary['parent_contacts_count'];
            $row['has_parent_contact']    = $summary['has_parent_contact'];
            $row['primary_parent_name']   = $summary['primary_parent_name'];
            $row['primary_parent_phone']  = $summary['primary_parent_phone'];
        }
        unset($row);

        return $items;
    }

    public function create(array $data): array
    {
        $data['phone'] = PhoneNumber::normalizeOrFail($data['phone'] ?? null, 'شماره تلفن دانش‌آموز معتبر نیست');
        $isPlaceholderPhone = ($data['phone'] === '09000000000');

        if (!$isPlaceholderPhone && \App\Modules\Auth\User::findByPhone($data['phone'])) {
            throw new ApiException('این شماره تلفن قبلاً ثبت شده است', 409, 'DUPLICATE_PHONE');
        }

        // پشتیبان رو بر اساس (رشته، پایه) از supporter_scopes پیدا کن
        $supporterId = Supporter::findForStudent(
            (string) ($data['field'] ?? ''),
            (int) ($data['grade'] ?? 0)
        );

        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $data['supporter_id'] = $supporterId;

            $studentId = Student::create($data);

            if (!$isPlaceholderPhone) {
                $stmt = $db->prepare(
                    'INSERT INTO users (username, phone, full_name, password_hash, role, linked_id)
                     VALUES (:username, :phone, :full_name, :password_hash, :role, :linked_id)'
                );
                $stmt->execute([
                    'username'      => $data['phone'],
                    'phone'         => $data['phone'],
                    'full_name'     => $data['name'],
                    'password_hash' => password_hash('1234', PASSWORD_DEFAULT),
                    'role'          => 'student',
                    'linked_id'     => $studentId,
                ]);
            }

            $db->commit();
        } catch (ApiException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw new ApiException('خطا در ثبت دانش‌آموز', 500, 'REGISTER_FAILED', $e);
        }

        return $this->get($studentId);
    }

    public function get(int $id): array
    {
        $student = Student::findById($id);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }
        $attached = $this->attachParentContactSummaries([$student]);
        return $attached[0];
    }

    public function update(int $id, array $data, ?array $actor = null): array
    {
        $student = Student::findById($id);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        if (array_key_exists('phone', $data)) {
            $data['phone'] = PhoneNumber::normalizeOrFail($data['phone'], 'شماره تلفن دانش‌آموز معتبر نیست');
        }

        Student::update($id, $data);

        $phoneChanged = isset($data['phone']) && $data['phone'] !== $student['phone'];
        $syncedUserRows = 0;
        if ($phoneChanged) {
            $stmt = Database::getConnection()->prepare(
                'UPDATE users SET username = :username, phone = :phone WHERE linked_id = :linked_id AND role = :role'
            );
            $stmt->execute([
                'username'  => $data['phone'],
                'phone'     => $data['phone'],
                'linked_id' => $id,
                'role'      => 'student',
            ]);
            $syncedUserRows = $stmt->rowCount();
        }

        $updated = $this->get($id);

        $actorUserId = isset($actor['id']) ? (int) $actor['id'] : 0;
        $actorRole = strtolower(trim((string) ($actor['role'] ?? '')));
        if ($actorUserId > 0 && in_array($actorRole, ['admin', 'supporter', 'teacher', 'internal_manager'], true)) {
            $trackedFields = ['name', 'phone', 'grade', 'field', 'national_id'];
            $before = [];
            $after = [];
            foreach ($trackedFields as $field) {
                if (array_key_exists($field, $data)) {
                    $before[$field] = $student[$field] ?? null;
                    $after[$field] = $updated[$field] ?? $data[$field];
                }
            }
            try {
                ActivityLog::record([
                    'actor_user_id'   => $actorUserId,
                    'actor_role'      => $actorRole,
                    'actor_linked_id' => $actor['linked_id'] ?? null,
                    'module'          => 'students',
                    'action'          => $phoneChanged ? 'update_phone_synced' : 'update',
                    'target_type'     => 'student',
                    'target_id'       => (string) $id,
                    'summary'         => sprintf(
                        'ویرایش اطلاعات دانش‌آموز #%d%s%s',
                        $id,
                        !empty($updated['name']) ? ' (' . $updated['name'] . ')' : '',
                        $phoneChanged ? ' + همگام‌سازی شماره کاربری' : ''
                    ),
                    'http_method'     => (string) ($actor['http_method'] ?? 'PUT'),
                    'endpoint'        => (string) ($actor['endpoint'] ?? ('/api/v1/students/' . $id)),
                    'status_code'     => 200,
                    'ip_address'      => $actor['ip_address'] ?? null,
                    'details'         => [
                        'before'            => $before,
                        'after'             => $after,
                        'synced_user_phone' => $phoneChanged,
                        'synced_user_rows'  => $syncedUserRows,
                    ],
                ]);
                ActivityLog::markRequestRecorded();
            } catch (\Throwable) {
                // Never fail student updates if activity log storage is unavailable in unit tests
            }
        }

        return $updated;
    }

    public function delete(int $id): void
    {
        $student = Student::findById($id);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        Student::delete($id);
    }

    public function createUserAccount(int $studentId): array
    {
        $student = Student::findById($studentId);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        if (!empty($student['user_id'])) {
            throw new ApiException('این دانش‌آموز قبلاً حساب کاربری دارد', 409, 'ACCOUNT_ERROR');
        }

        $phone = PhoneNumber::normalizeOrFail($student['phone'] ?? null, 'شماره تلفن دانش‌آموز معتبر نیست');

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO users (username, phone, full_name, password_hash, role, linked_id)
             VALUES (:username, :phone, :full_name, :password_hash, :role, :linked_id)'
        );
        $stmt->execute([
            'username'      => $phone,
            'phone'         => $phone,
            'full_name'     => $student['name'],
            'password_hash' => password_hash('1234', PASSWORD_DEFAULT),
            'role'          => 'student',
            'linked_id'     => $studentId,
        ]);

        return $this->get($studentId);
    }

    public function resetPassword(int $studentId, ?string $customPassword = null): array
    {
        $student = Student::findById($studentId);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        if (empty($student['user_id'])) {
            throw new ApiException('این دانش‌آموز حساب کاربری ندارد', 400, 'RESET_ERROR');
        }

        if ($customPassword !== null && $customPassword !== '') {
            $trimmed = trim($customPassword);
            if ($trimmed === '' || mb_strlen($trimmed) < 6 || mb_strlen($trimmed) > 100) {
                throw new ApiException('رمز عبور باید بین ۶ تا ۱۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
            $newPassword = $trimmed;
        } else {
            $newPassword = PasswordGenerator::generate(10);
        }

        $userId = (int) $student['user_id'];

        $stmt = Database::getConnection()->prepare(
            'UPDATE users SET password_hash = :password WHERE id = :id'
        );
        $stmt->execute([
            'password' => password_hash($newPassword, PASSWORD_DEFAULT),
            'id'       => $userId,
        ]);

        JwtRevocation::revokeAllForUser($userId);

        $updated = $this->get($studentId);
        $updated['temporary_password'] = $newPassword;

        return $updated;
    }

    public function getList(): array
    {
        return Student::getList();
    }

    public function getPlannerOverview(): array
    {
        return Student::plannerOverview();
    }

    public function toggleStatus(int $id): array
    {
        $student = Student::findById($id);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        $newActive = ((int) ($student['is_active'] ?? 1) === 1) ? 0 : 1;

        $db = Database::getConnection();
        $startedTransaction = !$db->inTransaction();
        if ($startedTransaction) {
            $db->beginTransaction();
        }

        try {
            $stmtStudent = $db->prepare('UPDATE students SET is_active = :is_active WHERE id = :id');
            $stmtStudent->execute([
                'is_active' => $newActive,
                'id'        => $id,
            ]);

            $stmtUser = $db->prepare(
                'UPDATE users SET is_active = :is_active WHERE linked_id = :linked_id AND role = :role'
            );
            $stmtUser->execute([
                'is_active' => $newActive,
                'linked_id' => $id,
                'role'      => 'student',
            ]);

            if ($startedTransaction) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        if ($newActive === 0 && !empty($student['user_id'])) {
            JwtRevocation::revokeAllForUser((int) $student['user_id']);
        }

        return $this->get($id);
    }

    public function getAnalyticsSummary(int $studentId): array
    {
        $student = Student::findById($studentId);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        $db = Database::getConnection();

        $stmt = $db->prepare('SELECT COUNT(*) FROM events WHERE student_id = ?');
        $stmt->execute([$studentId]);
        $planCount = (int) $stmt->fetchColumn();

        $stmt = $db->prepare('SELECT COUNT(*) FROM exam_results WHERE student_id = ?');
        $stmt->execute([$studentId]);
        $examCount = (int) $stmt->fetchColumn();

        $stmt = $db->prepare('SELECT ROUND(AVG(percentage), 1) FROM exam_results WHERE student_id = ?');
        $stmt->execute([$studentId]);
        $avgPercentage = (float) ($stmt->fetchColumn() ?: 0);

        $stmt = $db->prepare(
            'SELECT er.*, s.name AS student_name
             FROM exam_results er
             JOIN students s ON er.student_id = s.id
             WHERE er.student_id = ?
             ORDER BY er.exam_date DESC
             LIMIT 5'
        );
        $stmt->execute([$studentId]);
        $recentExams = $stmt->fetchAll();

        $stmt = $db->prepare(
            'SELECT subject, ROUND(AVG(percentage), 1) AS avg_percentage, COUNT(*) AS total_exams
             FROM exam_results
             WHERE student_id = ?
             GROUP BY subject
             ORDER BY avg_percentage ASC
             LIMIT 1'
        );
        $stmt->execute([$studentId]);
        $weakest = $stmt->fetch();

        $stmt = $db->prepare(
            'SELECT subject, ROUND(AVG(percentage), 1) AS avg_percentage, COUNT(*) AS total_exams
             FROM exam_results
             WHERE student_id = ?
             GROUP BY subject
             ORDER BY avg_percentage DESC
             LIMIT 1'
        );
        $stmt->execute([$studentId]);
        $strongest = $stmt->fetch();

        return [
            'student' => [
                'id'    => $student['id'],
                'name'  => $student['name'],
                'grade' => $student['grade'],
                'field' => $student['field'],
            ],
            'plan_count'        => $planCount,
            'exam_count'        => $examCount,
            'avg_percentage'    => $avgPercentage,
            'recent_exams'      => $recentExams,
            'weakest_subject'   => $weakest ?: null,
            'strongest_subject' => $strongest ?: null,
        ];
    }

    public function getAnalyticsWeekDetail(int $studentId): array
    {
        $student = Student::findById($studentId);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        $db = Database::getConnection();
        $planStmt = $db->prepare(
            'SELECT id, week_date FROM weekly_plans WHERE student_id = ? ORDER BY week_date DESC, id DESC LIMIT 1'
        );
        $planStmt->execute([$studentId]);
        $latestPlan = $planStmt->fetch();

        if ($latestPlan && !empty($latestPlan['id'])) {
            $stmt = $db->prepare(
                'SELECT * FROM events WHERE plan_id = ? ORDER BY day_index ASC, time_index ASC'
            );
            $stmt->execute([(int) $latestPlan['id']]);
            $events = $stmt->fetchAll();
        } else {
            $stmt = $db->prepare(
                'SELECT * FROM events WHERE student_id = ? ORDER BY day_index ASC, time_index ASC'
            );
            $stmt->execute([$studentId]);
            $events = $stmt->fetchAll();
        }

        $topicsByEvent = [];
        if (!empty($events)) {
            $ids = array_map('intval', array_column($events, 'id'));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $topicStmt = $db->prepare(
                "SELECT event_id, topic_id, topic_label, topic_path, topic_path_short
                 FROM event_topics
                 WHERE event_id IN ({$placeholders})
                 ORDER BY event_id ASC, position ASC"
            );
            $topicStmt->execute($ids);
            foreach ($topicStmt->fetchAll() as $topic) {
                $topicsByEvent[(int) $topic['event_id']][] = [
                    'id'        => $topic['topic_id'],
                    'label'     => $topic['topic_label'],
                    'path'      => $topic['topic_path'],
                    'pathShort' => $topic['topic_path_short'],
                ];
            }
        }

        $DAY_NAMES = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
        $schedule = [];
        foreach ($DAY_NAMES as $day) {
            $schedule[$day] = [];
        }
        foreach ($events as $ev) {
            $dayName = $ev['day_name'];
            if (!isset($schedule[$dayName])) {
                continue;
            }
            $schedule[$dayName][] = [
                'time'             => $ev['time_label'],
                'subject'          => $ev['subject_name'],
                'topic'            => $ev['topic_label'],
                'topic_path_short' => $ev['topic_path_short'] ?? null,
                'topics'           => $topicsByEvent[(int) ($ev['id'] ?? 0)] ?? [],
                'activity'         => $ev['title'],
                'notes'            => $ev['notes'],
                'color'            => $ev['color'],
                'span_days'        => max(1, (int) ($ev['span_days'] ?? 1)),
                'span_slots'       => max(1, (int) ($ev['span_slots'] ?? 1)),
            ];
        }

        return [
            'student'   => ['id' => $student['id'], 'name' => $student['name']],
            'plan_id'   => $latestPlan ? (int) $latestPlan['id'] : null,
            'week_date' => $latestPlan ? ($latestPlan['week_date'] ?? null) : null,
            'schedule'  => $schedule,
            'total'     => count($events),
        ];
    }

    public function getAnalyticsSubjectStats(int $studentId): array
    {
        $student = Student::findById($studentId);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT subject, ROUND(AVG(percentage), 1) AS avg_percentage, COUNT(*) AS total_exams
             FROM exam_results
             WHERE student_id = ?
             GROUP BY subject
             ORDER BY avg_percentage DESC'
        );
        $stmt->execute([$studentId]);
        $subjects = $stmt->fetchAll();

        return [
            'student'  => ['id' => $student['id'], 'name' => $student['name']],
            'subjects' => $subjects,
        ];
    }

    public function getAnalyticsExamTrend(int $studentId): array
    {
        $student = Student::findById($studentId);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT exam_date, ROUND(AVG(percentage), 1) AS avg_percentage
             FROM exam_results
             WHERE student_id = ?
             GROUP BY exam_date
             ORDER BY exam_date ASC'
        );
        $stmt->execute([$studentId]);
        $trend = $stmt->fetchAll();

        return [
            'student' => ['id' => $student['id'], 'name' => $student['name']],
            'trend'   => $trend,
        ];
    }
}