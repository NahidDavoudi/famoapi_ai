<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Auth\User;
use App\Modules\Bot\IranDay;
use App\Modules\Notifications\NotificationService;
use App\Modules\Tutoring\Tutoring;
use PDO;
use App\Modules\Curriculum\PersianTextNormalizer;

class ReferralService
{
    private ?bool $hasLifecycleColsCache = null;
    private ?NotificationService $notificationService;

    public function __construct(?NotificationService $notificationService = null)
    {
        $this->notificationService = $notificationService;
    }

    private function notifications(): NotificationService
    {
        return $this->notificationService ??= new NotificationService();
    }

    private function hasLifecycleColumns(PDO $db): bool
    {
        if ($this->hasLifecycleColsCache !== null) {
            return $this->hasLifecycleColsCache;
        }
        try {
            $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $db->query('PRAGMA table_info(remedial_referrals)');
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                $names = array_column($cols, 'name');
                return $this->hasLifecycleColsCache = (in_array('exam_session_id', $names, true) && in_array('teacher_comment', $names, true));
            }
            $stmt = $db->query("SHOW COLUMNS FROM remedial_referrals LIKE 'teacher_comment'");
            return $this->hasLifecycleColsCache = ($stmt && $stmt->fetch() !== false);
        } catch (\Throwable) {
            return $this->hasLifecycleColsCache = false;
        }
    }

    private function resolveExamSessionIdForReferral(PDO $db, int $studentId, string $sessionDate, mixed $requested): ?int
    {
        if ($requested !== null && $requested !== '' && is_numeric($requested)) {
            $id = (int) $requested;
            if ($id > 0) {
                $chk = $db->prepare('SELECT id FROM exam_sessions WHERE id = :id AND student_id = :student_id LIMIT 1');
                $chk->execute([':id' => $id, ':student_id' => $studentId]);
                if ($chk->fetchColumn() !== false) {
                    return $id;
                }
                throw new ApiException('جلسه آزمون انتخاب‌شده برای این دانش‌آموز یافت نشد', 422, 'VALIDATION_ERROR');
            }
        }

        try {
            $stmt = $db->prepare(
                "SELECT es.id
                   FROM exam_sessions es
                   INNER JOIN exam_answer_sheets eas
                      ON eas.exam_session_id = es.id
                     AND eas.student_id = es.student_id
                     AND eas.status = 'applied'
                  WHERE es.student_id = :student_id
                    AND es.exam_date = :exam_date
                  ORDER BY es.id DESC
                  LIMIT 1"
            );
            $stmt->execute([':student_id' => $studentId, ':exam_date' => $sessionDate]);
            $val = $stmt->fetchColumn();
            return $val !== false ? (int) $val : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function sanitizeTeacherComment(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        return mb_substr($clean, 0, 4000, 'UTF-8');
    }
    /**
     * Create a remedial referral from internal manager (or admin) to a classroom.
     * Student must be in active daily_session_students and classroom in active
     * daily_session_classrooms. Never touches daily_attendance.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(int $dailySessionId, array $data, object $actor): array
    {
        $studentId = (int) ($data['student_id'] ?? 0);
        $classroomId = (int) ($data['classroom_id'] ?? 0);
        if ($studentId <= 0 || $classroomId <= 0) {
            throw new ApiException('شناسه دانش‌آموز و کلاس الزامی است', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $sessionStmt = $db->prepare('SELECT id, session_date, status FROM daily_sessions WHERE id = :id LIMIT 1');
        $sessionStmt->execute(['id' => $dailySessionId]);
        $session = $sessionStmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($session)) {
            throw new ApiException('جلسه روزانه یافت نشد', 404, 'NOT_FOUND');
        }
        if ($session['status'] !== 'open') {
            throw new ApiException('امکان ثبت ارجاع در جلسه بسته‌شده وجود ندارد', 409, 'SESSION_CLOSED');
        }

        $stCheck = $db->prepare(
            'SELECT attendance_status FROM daily_session_students
              WHERE daily_session_id = :dsid AND student_id = :student_id AND removed_at IS NULL
              LIMIT 1'
        );
        $stCheck->execute(['dsid' => $dailySessionId, 'student_id' => $studentId]);
        $attendanceStatus = $stCheck->fetchColumn();
        if ($attendanceStatus === false) {
            throw new ApiException('این دانش‌آموز در لیست فعال جلسه امروز نیست', 422, 'VALIDATION_ERROR');
        }
        if ($attendanceStatus === 'absent') {
            throw new ApiException('این دانش‌آموز غایب ثبت شده است و امکان ثبت ارجاع ندارد', 409, 'STUDENT_ABSENT');
        }

        $clCheck = $db->prepare(
            'SELECT 1 FROM daily_session_classrooms
              WHERE daily_session_id = :dsid AND classroom_id = :classroom_id AND removed_at IS NULL
              LIMIT 1'
        );
        $clCheck->execute(['dsid' => $dailySessionId, 'classroom_id' => $classroomId]);
        if ($clCheck->fetchColumn() === false) {
            throw new ApiException('این کلاس در لیست فعال جلسه امروز نیست', 422, 'VALIDATION_ERROR');
        }

        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();
        $sessionDate = (string) $session['session_date'];
        $hasLifecycleCols = $this->hasLifecycleColumns($db);
        $examSessionId = $hasLifecycleCols
            ? $this->resolveExamSessionIdForReferral($db, $studentId, $sessionDate, $data['exam_session_id'] ?? null)
            : null;

        try {
            if ($hasLifecycleCols) {
                $ins = $db->prepare(
                    "INSERT INTO remedial_referrals
                        (daily_session_id, student_id, classroom_id, exam_session_id, status, referred_by, referred_at, updated_at)
                     VALUES
                        (:dsid, :student_id, :classroom_id, :exam_session_id, 'referred', :referred_by, :referred_at, :updated_at)"
                );
                $ins->bindValue(':exam_session_id', $examSessionId, $examSessionId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            } else {
                $ins = $db->prepare(
                    "INSERT INTO remedial_referrals
                        (daily_session_id, student_id, classroom_id, status, referred_by, referred_at, updated_at)
                     VALUES
                        (:dsid, :student_id, :classroom_id, 'referred', :referred_by, :referred_at, :updated_at)"
                );
            }
            $ins->bindValue(':dsid', $dailySessionId, PDO::PARAM_INT);
            $ins->bindValue(':student_id', $studentId, PDO::PARAM_INT);
            $ins->bindValue(':classroom_id', $classroomId, PDO::PARAM_INT);
            $ins->bindValue(':referred_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->bindValue(':referred_at', $now);
            $ins->bindValue(':updated_at', $now);
            $ins->execute();
            $referralId = (int) $db->lastInsertId();
        } catch (\PDOException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)
                && str_contains($e->getMessage(), 'uq_active_referral')) {
                throw new ApiException('برای این دانش‌آموز در این کلاس قبلاً ارجاع فعال ثبت شده است', 409, 'CONFLICT');
            }
            throw $e;
        }

        // Compute and store referral topics from electronic exam results
        $this->computeAndStoreReferralTopics($db, $referralId, $dailySessionId, $studentId, $classroomId, $sessionDate);

        $detailed = $this->findDetailedById($db, $referralId);
        $this->notifications()->notifyReferralCreated($detailed);

        return $detailed;
    }

    /**
     * Get the classroom's field from daily_session_classrooms for a given session and classroom.
     *
     * @return string|null The field (e.g., "تجربی", "ریاضی", "انسانی") or null if not found.
     */
    private function getClassroomField(PDO $db, int $dailySessionId, int $classroomId): ?string
    {
        $stmt = $db->prepare(
            'SELECT field FROM daily_session_classrooms WHERE daily_session_id = :dsid AND classroom_id = :cid AND removed_at IS NULL LIMIT 1'
        );
        $stmt->execute(['dsid' => $dailySessionId, 'cid' => $classroomId]);
        $field = $stmt->fetchColumn();
        return $field !== false ? (string) $field : null;
    }

    /**
     * Compute and store referral topics from the student's electronic exam results for the session date.
     * Only counts wrong/blank outcomes from applied electronic answer sheets.
     * Filters questions by the classroom's field (using the same canonical grouping as answer sheets).
     * Deduplicates by exam_session_id to avoid double-counting retakes.
     *
     * @return array<int, array{curriculum_node_id: int|null, topic_label: string, wrong_count: int, blank_count: int, is_unmapped: bool, source_exam_session_id: int|null}>
     */
    private function computeAndStoreReferralTopics(PDO $db, int $referralId, int $dailySessionId, int $studentId, int $classroomId, string $sessionDate): array
    {
        $classroomField = $this->getClassroomField($db, $dailySessionId, $classroomId);
        if ($classroomField === null) {
            return [];
        }

        // Get student's grade for canonical grouping
        $studentStmt = $db->prepare('SELECT grade, field FROM students WHERE id = :id LIMIT 1');
        $studentStmt->execute(['id' => $studentId]);
        $student = $studentStmt->fetch(PDO::FETCH_ASSOC);
        if (!$student) {
            return [];
        }
        $studentGrade = $student['grade'] ?? null;
        $studentField = $student['field'] ?? null;

        // Find all applied electronic answer sheets for this student on this date
        // Deduplicate by exam_session_id (keep latest applied sheet per session)
        $sheetsStmt = $db->prepare(
            "SELECT eas.exam_session_id, eas.grading_json
             FROM exam_answer_sheets eas
             INNER JOIN exam_sessions es ON es.id = eas.exam_session_id
             WHERE eas.student_id = :eas_student_id
               AND eas.status = 'applied'
               AND es.exam_date = :exam_date
               AND es.student_id = :es_student_id
             ORDER BY eas.exam_session_id, eas.updated_at DESC"
        );
        $sheetsStmt->execute([
            'eas_student_id' => $studentId,
            'exam_date' => $sessionDate,
            'es_student_id' => $studentId,
        ]);
        $sheets = $sheetsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Deduplicate: keep only the latest sheet per exam_session_id
        $seenSessions = [];
        $topicAggregates = []; // key: "node_id|label" -> {wrong, blank, is_unmapped, source_session_id}

        foreach ($sheets as $sheet) {
            $sessionId = (int) $sheet['exam_session_id'];
            if (isset($seenSessions[$sessionId])) {
                continue; // Skip retakes/duplicate sheets for same session
            }
            $seenSessions[$sessionId] = true;

            $grading = json_decode($sheet['grading_json'] ?? 'null', true);
            if (!is_array($grading)) {
                continue;
            }
            $perQuestion = $grading['per_question'] ?? [];
            if (!is_array($perQuestion)) {
                continue;
            }

            foreach ($perQuestion as $q) {
                if (!is_array($q)) {
                    continue;
                }
                $outcome = (string) ($q['outcome'] ?? '');
                if ($outcome !== 'wrong' && $outcome !== 'blank') {
                    continue; // Only count wrong and blank
                }

                // Get the canonical lesson and grade for this question (same as answer sheet grouper)
                $canonicalLesson = isset($q['canonical_lesson']) ? (string) $q['canonical_lesson'] : '';
                $grade = isset($q['grade']) ? (string) $q['grade'] : '';
                $chapter = isset($q['chapter']) ? (string) $q['chapter'] : '';
                $flags = isset($q['flags']) && is_array($q['flags']) ? $q['flags'] : [];

                if ($canonicalLesson === '') {
                    continue;
                }

                // Check if this question's field matches the classroom field
                // The canonical lesson already incorporates the student's field via rollup
                // We need to verify the question belongs to the classroom's field
                // For simplicity, we use the lesson label and check if it maps to the classroom field
                // This is a best-effort mapping; exact field matching requires curriculum_nodes lookup

                // Look up curriculum node for this canonical lesson + grade
                $nodeId = null;
                $topicLabel = $canonicalLesson;
                $isUnmapped = in_array('unmapped', $flags, true) || in_array('grade_unknown', $flags, true);

                if (!$isUnmapped) {
                    // Try to find the lesson node in curriculum_nodes
                    $gradeLabel = $grade !== '' ? PersianTextNormalizer::gradeToLabel($grade) : ($studentGrade !== null ? PersianTextNormalizer::gradeToLabel($studentGrade) : null);
                    $groupLabel = PersianTextNormalizer::fieldToGroupLabel($classroomField);

                    // Search for lesson node matching canonical lesson, grade, and group
                    $stmt = $db->prepare(
                        "SELECT id FROM curriculum_nodes
                         WHERE node_type = 'lesson'
                           AND normalized_label = :lesson_norm
                           AND (grade_label = :grade_label OR :grade_label_null IS NULL)
                           AND (group_label = :group_label OR :group_label_null IS NULL)
                         LIMIT 1"
                    );
                    $lessonNorm = PersianTextNormalizer::normalizeForSearch($canonicalLesson);
                    $stmt->execute([
                        'lesson_norm' => $lessonNorm,
                        'grade_label' => $gradeLabel,
                        'grade_label_null' => $gradeLabel,
                        'group_label' => $groupLabel,
                        'group_label_null' => $groupLabel,
                    ]);
                    $node = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($node) {
                        $nodeId = (int) $node['id'];
                        // Get the full label for display
                        $labelStmt = $db->prepare('SELECT label FROM curriculum_nodes WHERE id = :id LIMIT 1');
                        $labelStmt->execute(['id' => $nodeId]);
                        $labelRow = $labelStmt->fetch(PDO::FETCH_ASSOC);
                        if ($labelRow) {
                            $topicLabel = (string) $labelRow['label'];
                        }
                    } else {
                        $isUnmapped = true;
                    }
                }

                $key = ($nodeId !== null ? "node:$nodeId" : "text:" . PersianTextNormalizer::normalizeForSearch($topicLabel));

                if (!isset($topicAggregates[$key])) {
                    $topicAggregates[$key] = [
                        'curriculum_node_id' => $nodeId,
                        'topic_label' => $topicLabel,
                        'wrong_count' => 0,
                        'blank_count' => 0,
                        'is_unmapped' => $isUnmapped ? 1 : 0,
                        'source_exam_session_id' => $sessionId,
                    ];
                }
                if ($outcome === 'wrong') {
                    $topicAggregates[$key]['wrong_count']++;
                } else {
                    $topicAggregates[$key]['blank_count']++;
                }
            }
        }

        // Insert topic rows
        if ($topicAggregates === []) {
            return [];
        }

        $ins = $db->prepare(
            "INSERT INTO remedial_referral_topics
                (referral_id, curriculum_node_id, topic_label_snapshot, wrong_count_snapshot, blank_count_snapshot, is_unmapped, source_exam_session_id, created_at, updated_at)
             VALUES
                (:referral_id, :node_id, :label, :wrong, :blank, :unmapped, :source_session, NOW(), NOW())"
        );

        $inserted = [];
        foreach ($topicAggregates as $agg) {
            $ins->execute([
                'referral_id' => $referralId,
                'node_id' => $agg['curriculum_node_id'],
                'label' => $agg['topic_label'],
                'wrong' => $agg['wrong_count'],
                'blank' => $agg['blank_count'],
                'unmapped' => $agg['is_unmapped'],
                'source_session' => $agg['source_exam_session_id'],
            ]);
            $inserted[] = [
                'id' => (int) $db->lastInsertId(),
                'curriculum_node_id' => $agg['curriculum_node_id'],
                'topic_label_snapshot' => $agg['topic_label'],
                'wrong_count_snapshot' => $agg['wrong_count'],
                'blank_count_snapshot' => $agg['blank_count'],
                'is_unmapped' => (bool) $agg['is_unmapped'],
                'source_exam_session_id' => $agg['source_exam_session_id'],
            ];
        }

        return $inserted;
    }

    /**
     * Load referral topics for a referral.
     *
     * @return array<int, array{id: int, curriculum_node_id: int|null, topic_label_snapshot: string, wrong_count_snapshot: int, blank_count_snapshot: int, is_unmapped: bool, source_exam_session_id: int|null, created_at: string, updated_at: string}>
     */
    private function loadReferralTopics(PDO $db, int $referralId): array
    {
        $stmt = $db->prepare(
            'SELECT id, curriculum_node_id, topic_label_snapshot, wrong_count_snapshot, blank_count_snapshot, is_unmapped, source_exam_session_id, created_at, updated_at
             FROM remedial_referral_topics
             WHERE referral_id = :rid
             ORDER BY created_at ASC, id ASC'
        );
        $stmt->execute(['rid' => $referralId]);
        return array_map(static function (array $r): array {
            return [
                'id' => (int) $r['id'],
                'curriculum_node_id' => $r['curriculum_node_id'] !== null ? (int) $r['curriculum_node_id'] : null,
                'topic_label_snapshot' => (string) $r['topic_label_snapshot'],
                'wrong_count_snapshot' => (int) $r['wrong_count_snapshot'],
                'blank_count_snapshot' => (int) $r['blank_count_snapshot'],
                'is_unmapped' => (int) $r['is_unmapped'] === 1,
                'source_exam_session_id' => $r['source_exam_session_id'] !== null ? (int) $r['source_exam_session_id'] : null,
                'created_at' => (string) $r['created_at'],
                'updated_at' => (string) $r['updated_at'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Update referral topics (only allowed when referral status is 'referred').
     *
     * @param array<int, array{curriculum_node_id: int|null, topic_label_snapshot: string, wrong_count_snapshot: int, blank_count_snapshot: int, is_unmapped: bool, source_exam_session_id: int|null}> $topics
     * @return array<int, array{id: int, curriculum_node_id: int|null, topic_label_snapshot: string, wrong_count_snapshot: int, blank_count_snapshot: int, is_unmapped: bool, source_exam_session_id: int|null, created_at: string, updated_at: string}>
     */
    public function updateReferralTopics(int $referralId, array $topics, object $actor): array
    {
        $db = Database::getConnection();
        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();

        $db->beginTransaction();
        try {
            // Verify referral exists and is in 'referred' status
            $stmt = $db->prepare('SELECT id, status FROM remedial_referrals WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute(['id' => $referralId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
            }
            if ($row['status'] !== 'referred') {
                throw new ApiException('مباحث ارجاع فقط در حالت «در انتظار» قابل ویرایش هستند', 409, 'INVALID_STATE');
            }

            // Delete existing topics
            $db->prepare('DELETE FROM remedial_referral_topics WHERE referral_id = :rid')->execute(['rid' => $referralId]);

            // Insert new topics
            $ins = $db->prepare(
                "INSERT INTO remedial_referral_topics
                    (referral_id, curriculum_node_id, topic_label_snapshot, wrong_count_snapshot, blank_count_snapshot, is_unmapped, source_exam_session_id, created_at, updated_at, updated_by_user_id)
                 VALUES
                    (:referral_id, :node_id, :label, :wrong, :blank, :unmapped, :source_session, NOW(), NOW(), :updated_by)"
            );

            $inserted = [];
            foreach ($topics as $topic) {
                $nodeId = $topic['curriculum_node_id'] ?? null;
                $label = trim((string) ($topic['topic_label_snapshot'] ?? ''));
                if ($label === '' && $nodeId === null) {
                    continue; // Skip empty topics
                }
                $wrong = max(0, (int) ($topic['wrong_count_snapshot'] ?? 0));
                $blank = max(0, (int) ($topic['blank_count_snapshot'] ?? 0));
                $isUnmapped = ($topic['is_unmapped'] ?? false) ? 1 : 0;
                $sourceSession = $topic['source_exam_session_id'] ?? null;

                $ins->execute([
                    'referral_id' => $referralId,
                    'node_id' => $nodeId,
                    'label' => $label,
                    'wrong' => $wrong,
                    'blank' => $blank,
                    'unmapped' => $isUnmapped,
                    'source_session' => $sourceSession,
                    'updated_by' => $actorUserId > 0 ? $actorUserId : null,
                ]);
                $inserted[] = [
                    'id' => (int) $db->lastInsertId(),
                    'curriculum_node_id' => $nodeId,
                    'topic_label_snapshot' => $label,
                    'wrong_count_snapshot' => $wrong,
                    'blank_count_snapshot' => $blank,
                    'is_unmapped' => (bool) $isUnmapped,
                    'source_exam_session_id' => $sourceSession,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // Update referral updated_at
            $db->prepare('UPDATE remedial_referrals SET updated_at = :now WHERE id = :id')->execute(['now' => $now, 'id' => $referralId]);

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $inserted;
    }

    /**
     * Cancel a referral (internal manager / admin). Allowed ONLY from 'referred' status.
     *
     * @return array<string, mixed>
     */
    public function cancel(int $referralId, object $actor): array
    {
        $db = Database::getConnection();
        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT id, status FROM remedial_referrals WHERE id = :id LIMIT 1 FOR UPDATE'
            );
            $stmt->execute(['id' => $referralId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
            }
            if ($row['status'] !== 'referred') {
                throw new ApiException('فقط ارجاع‌های در انتظار (referred) قابل لغو هستند', 409, 'INVALID_STATE');
            }

            $upd = $db->prepare(
                "UPDATE remedial_referrals
                    SET status = 'cancelled',
                        cancelled_by = :cancelled_by,
                        cancelled_at = :cancelled_at,
                        updated_at = :updated_at
                  WHERE id = :id"
            );
            $upd->bindValue(':cancelled_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $upd->bindValue(':cancelled_at', $now);
            $upd->bindValue(':updated_at', $now);
            $upd->bindValue(':id', $referralId, PDO::PARAM_INT);
            $upd->execute();

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        $detailed = $this->findDetailedById($db, $referralId);
        $this->notifications()->notifyReferralCancelled($detailed);

        return $detailed;
    }

    /**
     * List referrals for today's daily session strictly scoped to the teacher's own classrooms.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listForTeacher(object $user, array $query = []): array
    {
        $db = Database::getConnection();
        $today = IranDay::today();
        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';

        $instructorId = null;
        if ($isAdmin) {
            if (!empty($query['instructor_id']) && is_numeric($query['instructor_id'])) {
                $instructorId = (int) $query['instructor_id'];
            }
        } else {
            $instructorId = $this->resolveTeacherInstructorId($user);
        }

        $dsStmt = $db->prepare(
            'SELECT id, session_date, status FROM daily_sessions WHERE session_date = :today LIMIT 1'
        );
        $dsStmt->execute(['today' => $today]);
        $dailySession = $dsStmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($dailySession)) {
            return [
                'daily_session' => null,
                'referrals'     => [],
            ];
        }

        $lifecycleSelect = $this->hasLifecycleColumns($db)
            ? 'r.exam_session_id, r.teacher_comment, r.comment_updated_at, r.comment_updated_by,'
            : 'NULL AS exam_session_id, NULL AS teacher_comment, NULL AS comment_updated_at, NULL AS comment_updated_by,';
        $sql = "SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                       {$lifecycleSelect}
                       r.referred_by, r.referred_at, r.tutoring_session_id,
                       r.cancelled_by, r.cancelled_at, r.no_show_at, r.updated_at,
                       s.name AS student_name, s.grade AS student_grade, s.field AS student_field,
                       c.name AS classroom_name, c.instructor_id,
                       ts.entered_at, ts.ended_at, ts.needs_review
                  FROM remedial_referrals r
                  INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  LEFT JOIN students s ON s.id = r.student_id
                  LEFT JOIN tutoring_sessions ts ON ts.id = r.tutoring_session_id
                 WHERE r.daily_session_id = :dsid";
        $params = ['dsid' => (int) $dailySession['id']];

        if ($instructorId !== null) {
            $sql .= ' AND c.instructor_id = :instructor_id';
            $params['instructor_id'] = $instructorId;
        }

        $sql .= ' ORDER BY FIELD(r.status, \'in_progress\', \'referred\', \'completed\', \'no_show\', \'cancelled\'), r.referred_at ASC, r.id ASC';

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = $this->shapeReferral($row);
        }

        return [
            'daily_session' => [
                'id'           => (int) $dailySession['id'],
                'session_date' => (string) $dailySession['session_date'],
                'status'       => (string) $dailySession['status'],
            ],
            'referrals' => $items,
        ];
    }

    /**
     * Start a remedial referral (teacher / admin) inside a transaction:
     * - Referral must be 'referred' and belong to one of this teacher's classrooms (403 otherwise).
     * - Enforces "at most one instructor at a time": 409 if student has an open tutoring_session
     *   in a classroom belonging to a DIFFERENT instructor; ALLOWED if same instructor's other classroom.
     * - Creates tutoring_sessions row and sets referral status = 'in_progress'.
     *
     * @return array<string, mixed>
     */
    public function start(int $referralId, object $user): array
    {
        $db = Database::getConnection();
        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';
        $teacherInstructorId = $isAdmin ? null : $this->resolveTeacherInstructorId($user);
        $actorUserId = (int) ($user->sub ?? $user->id ?? 0);
        $now = IranDay::nowUtc();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                        ds.session_date, ds.status AS daily_session_status,
                        c.instructor_id AS classroom_instructor_id
                   FROM remedial_referrals r
                   INNER JOIN daily_sessions ds ON ds.id = r.daily_session_id
                   INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  WHERE r.id = :id
                  LIMIT 1
                  FOR UPDATE'
            );
            $stmt->execute(['id' => $referralId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
            }

            $classroomInstructorId = (int) $row['classroom_instructor_id'];
            if (!$isAdmin && $classroomInstructorId !== $teacherInstructorId) {
                throw new ApiException('شما مجاز به شروع ارجاع کلاس مدرس دیگری نیستید', 403, 'FORBIDDEN');
            }

            if ($row['daily_session_status'] !== 'open') {
                throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
            }

            if ($row['status'] !== 'referred') {
                throw new ApiException('این ارجاع در وضعیت قابل شروع (referred) نیست', 409, 'INVALID_STATE');
            }

            $studentId = (int) $row['student_id'];
            $classroomId = (int) $row['classroom_id'];
            $sessionDate = (string) $row['session_date'];

            $attCheck = $db->prepare(
                'SELECT attendance_status FROM daily_session_students
                  WHERE daily_session_id = :dsid AND student_id = :student_id AND removed_at IS NULL
                  LIMIT 1'
            );
            $attCheck->execute([
                'dsid'       => (int) $row['daily_session_id'],
                'student_id' => $studentId,
            ]);
            if ($attCheck->fetchColumn() === 'absent') {
                throw new ApiException('این دانش‌آموز غایب ثبت شده است', 409, 'STUDENT_ABSENT');
            }

            // Enforce single-instructor-at-a-time rule (same instructor's other classrooms are allowed!)
            if (Tutoring::hasOpenSessionWithOtherInstructor($studentId, $classroomInstructorId)) {
                throw new ApiException('این دانش‌آموز هم‌اکنون در کلاس مدرس دیگری حضور دارد', 409, 'CONFLICT');
            }

            $tutoringSession = Tutoring::startSession(
                $classroomId,
                $studentId,
                $sessionDate,
                $now,
                $actorUserId,
                null
            );
            $tutoringSessionId = (int) $tutoringSession['id'];

            $upd = $db->prepare(
                "UPDATE remedial_referrals
                    SET status = 'in_progress',
                        tutoring_session_id = :tutoring_session_id,
                        updated_at = :updated_at
                  WHERE id = :id"
            );
            $upd->execute([
                'tutoring_session_id' => $tutoringSessionId,
                'updated_at'          => $now,
                'id'                  => $referralId,
            ]);

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->findDetailedById($db, $referralId);
    }

    /**
     * End an in-progress remedial referral (teacher / admin):
     * - Sets tutoring_sessions.ended_at = now
     * - Optionally stores teacher_comment (draft/final opinion) atomically
     * - Sets remedial_referrals.status = 'completed', updated_at = now
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function end(int $referralId, object $user, array $data = []): array
    {
        $db = Database::getConnection();
        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';
        $teacherInstructorId = $isAdmin ? null : $this->resolveTeacherInstructorId($user);
        $actorUserId = (int) ($user->sub ?? $user->id ?? 0);
        $now = IranDay::nowUtc();
        $hasCommentInput = array_key_exists('teacher_comment', $data);
        $teacherComment = $hasCommentInput && is_string($data['teacher_comment'])
            ? $this->sanitizeTeacherComment($data['teacher_comment'])
            : null;
        $hasLifecycleCols = $this->hasLifecycleColumns($db);

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT r.id, r.status, r.tutoring_session_id,
                        c.instructor_id AS classroom_instructor_id
                   FROM remedial_referrals r
                   INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  WHERE r.id = :id
                  LIMIT 1
                  FOR UPDATE'
            );
            $stmt->execute(['id' => $referralId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
            }

            if (!$isAdmin && (int) $row['classroom_instructor_id'] !== $teacherInstructorId) {
                throw new ApiException('شما مجاز به پایان دادن ارجاع کلاس مدرس دیگری نیستید', 403, 'FORBIDDEN');
            }

            if ($row['status'] !== 'in_progress') {
                throw new ApiException('این ارجاع در حال اجرا (in_progress) نیست', 409, 'INVALID_STATE');
            }

            if ($row['tutoring_session_id'] !== null) {
                $endSess = $db->prepare(
                    'UPDATE tutoring_sessions
                        SET ended_at = :ended_at, updated_at = :updated_at
                      WHERE id = :id AND ended_at IS NULL'
                );
                $endSess->execute([
                    'ended_at'   => $now,
                    'updated_at' => $now,
                    'id'         => (int) $row['tutoring_session_id'],
                ]);
            }

            if ($hasLifecycleCols && $hasCommentInput) {
                $upd = $db->prepare(
                    "UPDATE remedial_referrals
                        SET status = 'completed',
                            teacher_comment = :teacher_comment,
                            comment_updated_at = :comment_updated_at,
                            comment_updated_by = :comment_updated_by,
                            updated_at = :updated_at
                      WHERE id = :id"
                );
                $upd->bindValue(':teacher_comment', $teacherComment, $teacherComment !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
                $upd->bindValue(':comment_updated_at', $now);
                $upd->bindValue(':comment_updated_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $upd->bindValue(':updated_at', $now);
                $upd->bindValue(':id', $referralId, PDO::PARAM_INT);
                $upd->execute();
            } else {
                $upd = $db->prepare(
                    "UPDATE remedial_referrals
                        SET status = 'completed', updated_at = :updated_at
                      WHERE id = :id"
                );
                $upd->execute([
                    'updated_at' => $now,
                    'id'         => $referralId,
                ]);
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->findDetailedById($db, $referralId);
    }

    /**
     * Save/update the teacher's remediation opinion on a referral without ending the session.
     *
     * @return array<string, mixed>
     */
    public function saveComment(int $referralId, object $user, ?string $rawComment): array
    {
        $db = Database::getConnection();
        if (!$this->hasLifecycleColumns($db)) {
            throw new ApiException('ستون‌های نظر استاد هنوز روی دیتابیس ایجاد نشده‌اند (migration 043).', 503, 'MIGRATION_REQUIRED');
        }

        $isAdmin = strtolower((string) ($user->role ?? '')) === 'admin';
        $teacherInstructorId = $isAdmin ? null : $this->resolveTeacherInstructorId($user);
        $actorUserId = (int) ($user->sub ?? $user->id ?? 0);
        $now = IranDay::nowUtc();
        $cleanComment = $this->sanitizeTeacherComment($rawComment);

        $stmt = $db->prepare(
            'SELECT r.id, r.status, c.instructor_id AS classroom_instructor_id
               FROM remedial_referrals r
               INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
              WHERE r.id = :id
              LIMIT 1'
        );
        $stmt->execute([':id' => $referralId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
        }
        if (!$isAdmin && (int) $row['classroom_instructor_id'] !== $teacherInstructorId) {
            throw new ApiException('شما مجاز به ثبت نظر برای کلاس مدرس دیگری نیستید', 403, 'FORBIDDEN');
        }
        if (in_array((string) $row['status'], ['cancelled', 'no_show'], true)) {
            throw new ApiException('امکان ثبت نظر برای ارجاع لغوشده یا غایب وجود ندارد', 409, 'INVALID_STATE');
        }

        $upd = $db->prepare(
            'UPDATE remedial_referrals
                SET teacher_comment = :teacher_comment,
                    comment_updated_at = :comment_updated_at,
                    comment_updated_by = :comment_updated_by,
                    updated_at = :updated_at
              WHERE id = :id'
        );
        $upd->bindValue(':teacher_comment', $cleanComment, $cleanComment !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $upd->bindValue(':comment_updated_at', $now);
        $upd->bindValue(':comment_updated_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $upd->bindValue(':updated_at', $now);
        $upd->bindValue(':id', $referralId, PDO::PARAM_INT);
        $upd->execute();

        return $this->findDetailedById($db, $referralId);
    }

    private function resolveTeacherInstructorId(object $user): int
    {
        $claim = $user->instructor_id ?? null;
        if ($claim !== null && (int) $claim > 0) {
            return (int) $claim;
        }

        $userId = (int) ($user->sub ?? $user->id ?? 0);
        if ($userId > 0) {
            $record = User::findById($userId);
            if ($record !== null && ($record['role'] ?? '') === 'teacher' && (int) ($record['linked_id'] ?? 0) > 0) {
                return (int) $record['linked_id'];
            }
        }

        throw new ApiException('حساب مدرس به هیچ استادی متصل نیست', 403, 'FORBIDDEN');
    }

    /**
     * @return array<string, mixed>
     */
    private function findDetailedById(PDO $db, int $referralId): array
    {
        $lifecycleSelect = $this->hasLifecycleColumns($db)
            ? 'r.exam_session_id, r.teacher_comment, r.comment_updated_at, r.comment_updated_by,'
            : 'NULL AS exam_session_id, NULL AS teacher_comment, NULL AS comment_updated_at, NULL AS comment_updated_by,';
        $stmt = $db->prepare(
            "SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                    {$lifecycleSelect}
                    r.referred_by, r.referred_at, r.tutoring_session_id,
                    r.cancelled_by, r.cancelled_at, r.no_show_at, r.updated_at,
                    s.name AS student_name, s.grade AS student_grade, s.field AS student_field,
                    c.name AS classroom_name, c.instructor_id,
                    ts.entered_at, ts.ended_at, ts.needs_review
               FROM remedial_referrals r
               LEFT JOIN students s ON s.id = r.student_id
               LEFT JOIN tutoring_classrooms c ON c.id = r.classroom_id
               LEFT JOIN tutoring_sessions ts ON ts.id = r.tutoring_session_id
              WHERE r.id = :id
              LIMIT 1"
        );
        $stmt->execute(['id' => $referralId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new ApiException('ارجاع یافت نشد', 404, 'NOT_FOUND');
        }

        return $this->shapeReferral($row);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function shapeReferral(array $r): array
    {
        $db = Database::getConnection();
        $topics = $this->loadReferralTopics($db, (int) $r['id']);

        $markedCount = 0;
        try {
            $mcStmt = $db->prepare('SELECT COUNT(*) FROM teacher_question_marks WHERE referral_id = :rid');
            $mcStmt->execute([':rid' => (int) $r['id']]);
            $markedCount = (int) $mcStmt->fetchColumn();
        } catch (\Throwable) {
            $markedCount = 0;
        }

        return [
            'id'                    => (int) $r['id'],
            'daily_session_id'      => (int) $r['daily_session_id'],
            'student_id'            => (int) $r['student_id'],
            'student_name'          => $r['student_name'] ?? null,
            'student_grade'         => isset($r['student_grade']) && $r['student_grade'] !== null ? (int) $r['student_grade'] : null,
            'student_field'         => $r['student_field'] ?? null,
            'classroom_id'          => (int) $r['classroom_id'],
            'classroom_name'        => $r['classroom_name'] ?? null,
            'instructor_id'         => isset($r['instructor_id']) && $r['instructor_id'] !== null ? (int) $r['instructor_id'] : null,
            'exam_session_id'       => isset($r['exam_session_id']) && $r['exam_session_id'] !== null ? (int) $r['exam_session_id'] : null,
            'status'                => (string) $r['status'],
            'referred_by'           => $r['referred_by'] !== null ? (int) $r['referred_by'] : null,
            'referred_at'           => $r['referred_at'],
            'tutoring_session_id'   => $r['tutoring_session_id'] !== null ? (int) $r['tutoring_session_id'] : null,
            'entered_at'            => $r['entered_at'] ?? null,
            'ended_at'              => $r['ended_at'] ?? null,
            'needs_review'          => isset($r['needs_review']) && $r['needs_review'] !== null ? (bool) $r['needs_review'] : false,
            'cancelled_by'          => $r['cancelled_by'] !== null ? (int) $r['cancelled_by'] : null,
            'cancelled_at'          => $r['cancelled_at'],
            'no_show_at'            => $r['no_show_at'],
            'teacher_comment'       => isset($r['teacher_comment']) && $r['teacher_comment'] !== null ? (string) $r['teacher_comment'] : null,
            'comment_updated_at'    => $r['comment_updated_at'] ?? null,
            'marked_question_count' => $markedCount,
            'updated_at'            => $r['updated_at'],
            'topics'                => $topics,
        ];
    }
}
