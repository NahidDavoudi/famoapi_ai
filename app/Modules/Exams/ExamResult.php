<?php

namespace App\Modules\Exams;

use App\Core\Database;
use App\Core\Sorting;

class ExamResult
{
    public const LIST_SORT_WHITELIST = [
        'exam_date' => [
            'expr'      => 'er.exam_date',
            'secondary' => [['expr' => 's.name', 'dir' => 'ASC', 'collate' => 'utf8mb4_persian_ci']],
        ],
        'student_name' => ['expr' => 's.name', 'collate' => 'utf8mb4_persian_ci'],
        'percentage'   => ['expr' => 'er.percentage'],
    ];

    public const STUDENTS_BY_DATE_SORT_WHITELIST = [
        'name'           => ['expr' => 's.name', 'collate' => 'utf8mb4_persian_ci'],
        'avg_percentage' => ['expr' => 'ROUND(AVG(er.percentage), 1)'],
    ];

    public static function resolveListSort(array $sortParams = []): array
    {
        return Sorting::resolve($sortParams, self::LIST_SORT_WHITELIST, 'exam_date', 'DESC', 'er.id');
    }

    public static function resolveStudentsByDateSort(array $sortParams = []): array
    {
        return Sorting::resolve($sortParams, self::STUDENTS_BY_DATE_SORT_WHITELIST, 'name', 'ASC', 's.id');
    }
    public static function findDates(?int $studentId, int $page, int $perPage): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $where = $studentId ? 'WHERE student_id = ?' : '';
        $params = $studentId ? [$studentId, $perPage, $offset] : [$perPage, $offset];

        $stmt = Database::getConnection()->prepare(
            "SELECT exam_date, COUNT(DISTINCT student_id) as student_count,
                    COUNT(DISTINCT subject) as subject_count,
                    ROUND(AVG(percentage), 1) as avg_percentage
             FROM exam_results
             {$where}
             GROUP BY exam_date
             ORDER BY exam_date DESC
             LIMIT ? OFFSET ?"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function countDates(?int $studentId): int
    {
        $db = Database::getConnection();
        if ($studentId) {
            $stmt = $db->prepare('SELECT COUNT(DISTINCT exam_date) FROM exam_results WHERE student_id = ?');
            $stmt->execute([$studentId]);
        } else {
            $stmt = $db->query('SELECT COUNT(DISTINCT exam_date) FROM exam_results');
        }
        return (int) $stmt->fetchColumn();
    }

    public static function findStudentsByDate(string $examDate, int $page, int $perPage, ?string $orderBy = null): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $orderSql = ($orderBy !== null && $orderBy !== '') ? $orderBy : self::resolveStudentsByDateSort()['order_by'];
        $stmt = Database::getConnection()->prepare(
            "SELECT s.id as student_id, s.name, s.grade, s.field,
                    COUNT(er.id) as subject_count,
                    ROUND(AVG(er.percentage), 1) as avg_percentage
             FROM students s
             INNER JOIN exam_results er ON s.id = er.student_id
             WHERE er.exam_date = ?
             GROUP BY s.id, s.name, s.grade, s.field
             {$orderSql}
             LIMIT ? OFFSET ?"
        );
        $stmt->execute([$examDate, $perPage, $offset]);
        return $stmt->fetchAll();
    }

    public static function countStudentsByDate(string $examDate): int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(DISTINCT student_id) FROM exam_results WHERE exam_date = ?'
        );
        $stmt->execute([$examDate]);
        return (int) $stmt->fetchColumn();
    }

    public static function findDetails(string $examDate, int $studentId, ?int $examSessionId = null): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT id, name, grade, field FROM students WHERE id = ?');
        $stmt->execute([$studentId]);
        $student = $stmt->fetch();

        if (!$student) {
            return ['student' => null, 'subjects' => [], 'avg_percentage' => 0, 'comments' => [], 'exam_sessions' => []];
        }

        $where = 'student_id = ? AND exam_date = ?';
        $params = [$studentId, $examDate];
        if ($examSessionId !== null && $examSessionId > 0) {
            $where .= ' AND exam_session_id = ?';
            $params[] = $examSessionId;
        }

        $stmt = $db->prepare(
            "SELECT id, exam_session_id, exam_session_topic_id, subject_id, topic_ids_json,
                    subject, chapter, total_q, correct, wrong, skipped, percentage, result_source
             FROM exam_results WHERE {$where} ORDER BY id ASC"
        );
        $stmt->execute($params);
        $subjects = array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['exam_session_id'] = isset($row['exam_session_id']) && $row['exam_session_id'] !== null ? (int) $row['exam_session_id'] : null;
            $row['exam_session_topic_id'] = isset($row['exam_session_topic_id']) && $row['exam_session_topic_id'] !== null ? (int) $row['exam_session_topic_id'] : null;
            $row['subject_id'] = isset($row['subject_id']) && $row['subject_id'] !== null ? (int) $row['subject_id'] : null;
            $row['topic_ids'] = self::decodeTopicIds($row['topic_ids_json'] ?? null);
            unset($row['topic_ids_json']);
            return $row;
        }, $stmt->fetchAll());

        $stmt = $db->prepare(
            "SELECT ROUND(AVG(percentage), 1) as avg FROM exam_results WHERE {$where}"
        );
        $stmt->execute($params);
        $avg = $stmt->fetchColumn();

        $comments = self::findComments($examDate, $studentId);

        $sessions = [];
        try {
            $sStmt = $db->prepare(
                'SELECT id, shelf_id, shelf_name_snapshot, shelf_account_snapshot,
                        total_questions, skipped_descriptive, missing_question_count,
                        is_incomplete, has_unclassified_topics, created_at
                 FROM exam_sessions
                 WHERE student_id = ? AND exam_date = ?
                 ORDER BY id ASC'
            );
            $sStmt->execute([$studentId, $examDate]);
            foreach ($sStmt->fetchAll() as $sr) {
                $sessions[] = [
                    'id'                      => (int) $sr['id'],
                    'shelf_id'                => (int) $sr['shelf_id'],
                    'shelf_name_snapshot'     => (string) $sr['shelf_name_snapshot'],
                    'shelf_account_snapshot'  => (string) $sr['shelf_account_snapshot'],
                    'total_questions'         => (int) $sr['total_questions'],
                    'skipped_descriptive'     => (int) $sr['skipped_descriptive'],
                    'missing_question_count'  => (int) $sr['missing_question_count'],
                    'is_incomplete'           => (int) $sr['is_incomplete'] === 1,
                    'has_unclassified_topics' => (int) ($sr['has_unclassified_topics'] ?? 0) === 1,
                    'created_at'              => $sr['created_at'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            // Backward compatibility if migration 018 has not been applied yet
            $sessions = [];
        }

        $remedialFeedbacks = self::findRemedialFeedbacks($db, $examDate, $studentId, $examSessionId);
        $hasAppliedSheet = false;
        try {
            $asStmt = $db->prepare(
                "SELECT 1 FROM exam_answer_sheets eas
                 INNER JOIN exam_sessions es ON es.id = eas.exam_session_id
                 WHERE eas.student_id = ? AND es.exam_date = ? AND eas.status = 'applied'
                 LIMIT 1"
            );
            $asStmt->execute([$studentId, $examDate]);
            $hasAppliedSheet = $asStmt->fetchColumn() !== false;
        } catch (\Throwable) {
            $hasAppliedSheet = false;
        }
        $hasAnyTeacherComment = false;
        foreach ($remedialFeedbacks as $fb) {
            if (trim((string) ($fb['teacher_comment'] ?? '')) !== '') {
                $hasAnyTeacherComment = true;
                break;
            }
        }
        if ($hasAnyTeacherComment || $comments !== []) {
            $reportCardStage = 'final';
        } elseif ($hasAppliedSheet || $subjects !== []) {
            $reportCardStage = 'preliminary';
        } else {
            $reportCardStage = 'draft';
        }

        return [
            'student'            => $student,
            'subjects'           => $subjects,
            'avg_percentage'     => $avg ?: 0,
            'comments'           => $comments,
            'exam_sessions'      => $sessions,
            'remedial_feedbacks' => $remedialFeedbacks,
            'report_card_stage'  => $reportCardStage,
        ];
    }

    /**
     * Load remedial teacher opinions & marked questions for a student's exam date.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function findRemedialFeedbacks(\PDO $db, string $examDate, int $studentId, ?int $examSessionId = null): array
    {
        try {
            $hasLifecycleCols = false;
            $driver = strtolower((string) $db->getAttribute(\PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $cols = $db->query('PRAGMA table_info(remedial_referrals)')?->fetchAll(\PDO::FETCH_ASSOC) ?? [];
                $hasLifecycleCols = in_array('teacher_comment', array_column($cols, 'name'), true);
            } else {
                $cStmt = $db->query("SHOW COLUMNS FROM remedial_referrals LIKE 'teacher_comment'");
                $hasLifecycleCols = ($cStmt && $cStmt->fetch() !== false);
            }
            if (!$hasLifecycleCols) {
                return [];
            }

            $params = [$studentId, $examDate];
            $sessionFilter = '';
            if ($examSessionId !== null && $examSessionId > 0) {
                $sessionFilter = ' AND (r.exam_session_id = ? OR r.exam_session_id IS NULL)';
                $params[] = $examSessionId;
            }

            $stmt = $db->prepare(
                "SELECT r.id, r.exam_session_id, r.classroom_id, r.status,
                        r.teacher_comment, r.comment_updated_at,
                        c.name AS classroom_name,
                        COALESCE(i.name, '') AS instructor_name
                   FROM remedial_referrals r
                   INNER JOIN daily_sessions ds ON ds.id = r.daily_session_id
                   LEFT JOIN tutoring_classrooms c ON c.id = r.classroom_id
                   LEFT JOIN instructors i ON i.id = c.instructor_id
                  WHERE r.student_id = ?
                    AND ds.session_date = ?
                    AND r.status IN ('referred', 'in_progress', 'completed')
                    {$sessionFilter}
                  ORDER BY r.id ASC"
            );
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                return [];
            }

            $classroomIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['classroom_id'] ?? 0), $rows))));
            $lessonsByClassroom = [];
            if ($classroomIds !== []) {
                $clPh = implode(',', array_fill(0, count($classroomIds), '?'));
                $lStmt = $db->prepare(
                    "SELECT classroom_id, standard_lesson FROM classroom_lessons WHERE classroom_id IN ({$clPh}) ORDER BY standard_lesson ASC"
                );
                $lStmt->execute($classroomIds);
                foreach ($lStmt->fetchAll(\PDO::FETCH_ASSOC) as $lr) {
                    $lessonsByClassroom[(int) $lr['classroom_id']][] = (string) $lr['standard_lesson'];
                }
            }

            $referralIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $marksByReferral = [];
            if ($referralIds !== []) {
                $rPh = implode(',', array_fill(0, count($referralIds), '?'));
                $mStmt = $db->prepare(
                    "SELECT m.id, m.referral_id, m.exam_session_id, m.lernito_question_id,
                            m.sub_part_index, m.standard_lesson_snapshot,
                            eas.grading_json
                       FROM teacher_question_marks m
                       LEFT JOIN exam_answer_sheets eas
                         ON eas.exam_session_id = m.exam_session_id AND eas.student_id = m.student_id
                      WHERE m.referral_id IN ({$rPh})
                      ORDER BY m.id ASC"
                );
                $mStmt->execute($referralIds);
                $markRows = $mStmt->fetchAll(\PDO::FETCH_ASSOC);
                $markIds = array_map(static fn (array $mr): int => (int) $mr['id'], $markRows);
                $tagsByMark = [];
                if ($markIds !== []) {
                    $mPh = implode(',', array_fill(0, count($markIds), '?'));
                    $tStmt = $db->prepare(
                        "SELECT mt.mark_id, t.label
                           FROM teacher_question_mark_tags mt
                           INNER JOIN question_mark_tags t ON t.id = mt.tag_id
                          WHERE mt.mark_id IN ({$mPh})
                          ORDER BY t.sort_order ASC, t.id ASC"
                    );
                    $tStmt->execute($markIds);
                    foreach ($tStmt->fetchAll(\PDO::FETCH_ASSOC) as $tr) {
                        $tagsByMark[(int) $tr['mark_id']][] = (string) $tr['label'];
                    }
                }
                foreach ($markRows as $mr) {
                    $rid = (int) $mr['referral_id'];
                    $pos = null;
                    $chapter = null;
                    $grading = is_string($mr['grading_json'] ?? null) ? json_decode($mr['grading_json'], true) : null;
                    $perQ = is_array($grading['per_question'] ?? null) ? $grading['per_question'] : [];
                    foreach ($perQ as $pq) {
                        if (!is_array($pq)) {
                            continue;
                        }
                        $sameQ = (string) ($pq['question_id'] ?? '') === (string) $mr['lernito_question_id'];
                        $pqSub = array_key_exists('sub_part_index', $pq) && $pq['sub_part_index'] !== null ? (int) $pq['sub_part_index'] : null;
                        $mrSub = $mr['sub_part_index'] !== null ? (int) $mr['sub_part_index'] : null;
                        if ($sameQ && $pqSub === $mrSub) {
                            $pos = isset($pq['position']) ? (int) $pq['position'] : null;
                            $chapter = isset($pq['chapter']) && $pq['chapter'] !== null ? (string) $pq['chapter'] : null;
                            break;
                        }
                    }
                    $marksByReferral[$rid][] = [
                        'position'        => $pos,
                        'standard_lesson' => $mr['standard_lesson_snapshot'] !== null ? (string) $mr['standard_lesson_snapshot'] : null,
                        'chapter'         => $chapter,
                        'tags'            => $tagsByMark[(int) $mr['id']] ?? [],
                    ];
                }
            }

            $out = [];
            foreach ($rows as $row) {
                $rid = (int) $row['id'];
                $marked = $marksByReferral[$rid] ?? [];
                $comment = isset($row['teacher_comment']) && $row['teacher_comment'] !== null ? trim((string) $row['teacher_comment']) : '';
                if ($comment === '' && $marked === [] && $row['status'] !== 'completed') {
                    continue;
                }
                $out[] = [
                    'referral_id'        => $rid,
                    'exam_session_id'    => $row['exam_session_id'] !== null ? (int) $row['exam_session_id'] : null,
                    'classroom_id'       => (int) $row['classroom_id'],
                    'classroom_name'     => (string) ($row['classroom_name'] ?? ''),
                    'instructor_name'    => (string) ($row['instructor_name'] ?? ''),
                    'lessons'            => $lessonsByClassroom[(int) $row['classroom_id']] ?? [],
                    'status'             => (string) $row['status'],
                    'teacher_comment'    => $comment !== '' ? $comment : null,
                    'comment_updated_at' => $row['comment_updated_at'] ?? null,
                    'marked_questions'   => $marked,
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Load persisted per-question answer sheet grading data for staff-only
     * printable A4 back-page rendering.
     *
     * Never expose this payload to `student` role callers (it contains correct keys).
     * If `$examSessionId` is provided, uses that session; otherwise picks the latest
     * session on `($studentId, $examDate)` that has a non-empty `per_question` snapshot.
     */
    public static function findAnswerSheetPrint(string $examDate, int $studentId, ?int $examSessionId = null): ?array
    {
        if ($studentId <= 0 || trim($examDate) === '') {
            return null;
        }

        $db = Database::getConnection();
        try {
            if ($examSessionId !== null && $examSessionId > 0) {
                $stmt = $db->prepare(
                    'SELECT eas.exam_session_id, eas.question_count, eas.correct_count,
                            eas.wrong_count, eas.blank_count, eas.no_key_count,
                            eas.grading_json, eas.excluded_units_json
                     FROM exam_answer_sheets eas
                     INNER JOIN exam_sessions es ON es.id = eas.exam_session_id
                     WHERE eas.exam_session_id = ?
                       AND eas.student_id = ?
                       AND es.exam_date = ?
                       AND eas.grading_json IS NOT NULL
                     LIMIT 1'
                );
                $stmt->execute([$examSessionId, $studentId, $examDate]);
            } else {
                $stmt = $db->prepare(
                    'SELECT eas.exam_session_id, eas.question_count, eas.correct_count,
                            eas.wrong_count, eas.blank_count, eas.no_key_count,
                            eas.grading_json, eas.excluded_units_json
                     FROM exam_answer_sheets eas
                     INNER JOIN exam_sessions es ON es.id = eas.exam_session_id
                     WHERE eas.student_id = ?
                       AND es.exam_date = ?
                       AND eas.grading_json IS NOT NULL
                     ORDER BY CASE WHEN eas.status = \'applied\' THEN 0 ELSE 1 END ASC, eas.id DESC
                     LIMIT 1'
                );
                $stmt->execute([$studentId, $examDate]);
            }
            $row = $stmt->fetch();
        } catch (\Throwable) {
            return null;
        }

        if (!$row) {
            return null;
        }

        $grading = json_decode((string) ($row['grading_json'] ?? ''), true);
        if (!is_array($grading) || empty($grading['per_question']) || !is_array($grading['per_question'])) {
            return null;
        }

        $excludedRaw = json_decode((string) ($row['excluded_units_json'] ?? '[]'), true);
        $excludedKeys = [];
        if (is_array($excludedRaw)) {
            foreach ($excludedRaw as $u) {
                if (!is_array($u)) continue;
                $qid = (string) ($u['question_id'] ?? '');
                $pp = (int) ($u['parent_position'] ?? -1);
                $sp = $u['sub_part_index'] ?? null;
                if ($qid !== '') {
                    $excludedKeys[$qid . ':' . $pp . ':' . ($sp === null ? '' : (string) $sp)] = true;
                }
            }
        }

        $questions = [];
        foreach ($grading['per_question'] as $pq) {
            if (!is_array($pq)) continue;
            $position = isset($pq['position']) ? (int) $pq['position'] : (count($questions) + 1);
            $choice = array_key_exists('choice', $pq) && is_numeric($pq['choice']) ? (int) $pq['choice'] : null;
            $correct = array_key_exists('correct', $pq) && is_numeric($pq['correct']) ? (int) $pq['correct'] : null;
            $outcome = strtolower(trim((string) ($pq['outcome'] ?? 'blank')));
            $flags = is_array($pq['flags'] ?? null) ? $pq['flags'] : [];

            $qid = (string) ($pq['question_id'] ?? '');
            $pp = (int) ($pq['parent_position'] ?? -1);
            $sp = $pq['sub_part_index'] ?? null;
            $unitKey = $qid . ':' . $pp . ':' . ($sp === null ? '' : (string) $sp);
            $isExcluded = isset($excludedKeys[$unitKey])
                || $outcome === 'excluded'
                || in_array('EXCLUDED', $flags, true);

            $choiceCount = 4;
            if (isset($pq['choice_count']) && is_numeric($pq['choice_count'])) {
                $cc = (int) $pq['choice_count'];
                if ($cc >= 2 && $cc <= 10) {
                    $choiceCount = $cc;
                }
            } else {
                $maxIdx = max($choice ?? -1, $correct ?? -1);
                if ($maxIdx >= 4) {
                    $choiceCount = min(10, $maxIdx + 1);
                }
            }

            $questions[] = [
                'position'     => $position,
                'choice'       => $choice,
                'correct'      => $correct,
                'outcome'      => $isExcluded ? 'excluded' : $outcome,
                'choice_count' => $choiceCount,
                'lesson'       => (string) ($pq['canonical_lesson'] ?? $pq['lesson'] ?? ''),
                'excluded'     => $isExcluded,
            ];
        }

        if ($questions === []) {
            return null;
        }

        usort($questions, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return [
            'exam_session_id' => (int) $row['exam_session_id'],
            'question_count'  => (int) $row['question_count'],
            'correct_count'   => (int) $row['correct_count'],
            'wrong_count'     => (int) $row['wrong_count'],
            'blank_count'     => (int) $row['blank_count'],
            'no_key_count'    => (int) $row['no_key_count'],
            'excluded_count'  => count($excludedKeys),
            'questions'       => $questions,
        ];
    }

    public static function findById(int $id): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT er.* FROM exam_results er WHERE er.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['topic_ids'] = self::decodeTopicIds($row['topic_ids_json'] ?? null);
        return $row;
    }

    public static function updateById(int $id, array $data): ?array
    {
        $db = Database::getConnection();
        $allowed = [
            'student_id', 'exam_date', 'exam_session_id', 'exam_session_topic_id',
            'subject_id', 'topic_ids_json', 'subject', 'chapter',
            'total_q', 'correct', 'wrong', 'skipped',
        ];
        $hasTopicIds = array_key_exists('topic_ids', $data);
        $topicIds = [];
        if ($hasTopicIds) {
            $topicIds = self::normalizeTopicIdArray((array) ($data['topic_ids'] ?? []));
            $data['topic_ids_json'] = json_encode($topicIds, JSON_UNESCAPED_UNICODE);
        }

        $sets = [];
        $params = ['id' => $id];

        foreach ($allowed as $col) {
            if (array_key_exists($col, $data)) {
                $sets[] = "{$col} = :{$col}";
                $params[$col] = $data[$col];
            }
        }

        if ($sets !== [] || $hasTopicIds) {
            $startedTx = !$db->inTransaction();
            if ($startedTx) {
                $db->beginTransaction();
            }
            try {
                if ($sets !== []) {
                    $sql = 'UPDATE exam_results SET ' . implode(', ', $sets) . ' WHERE id = :id';
                    $stmt = $db->prepare($sql);
                    $stmt->execute($params);
                }
                if ($hasTopicIds) {
                    self::syncResultTopics($db, $id, $topicIds);
                }
                if ($startedTx) {
                    $db->commit();
                }
            } catch (\Throwable $e) {
                if ($startedTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }

        return self::findById($id);
    }

    public static function studentExists(int $studentId): bool
    {
        $stmt = Database::getConnection()->prepare('SELECT 1 FROM students WHERE id = ? LIMIT 1');
        $stmt->execute([$studentId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function hasExamOnDate(int $studentId, string $examDate): bool
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT 1 FROM exam_results WHERE student_id = ? AND exam_date = ? LIMIT 1'
        );
        $stmt->execute([$studentId, $examDate]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Full subject rows for a student on a date. Used to snapshot an exam before
     * deleting it (audit trail) and to detect "no exam" (empty array -> 404).
     */
    public static function findDetailedByStudentAndDate(int $studentId, string $examDate): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, subject, chapter, total_q, correct, wrong, skipped, percentage
             FROM exam_results
             WHERE student_id = ? AND exam_date = ?
             ORDER BY id ASC'
        );
        $stmt->execute([$studentId, $examDate]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Delete every exam result row for a student on a date, together with the
     * dependent comments and share links so no orphaned data is left behind.
     *
     * `exam_result_topics` rows are removed automatically via the
     * `fk_exam_result_topics_result` foreign key (`ON DELETE CASCADE`).
     *
     * @return array{results: int, comments: int, links: int}
     */
    public static function deleteByStudentAndDate(int $studentId, string $examDate): array
    {
        $db = Database::getConnection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $resultsStmt = $db->prepare(
                'DELETE FROM exam_results WHERE student_id = ? AND exam_date = ?'
            );
            $resultsStmt->execute([$studentId, $examDate]);
            $results = $resultsStmt->rowCount();

            $commentsStmt = $db->prepare(
                'DELETE FROM exam_comments WHERE student_id = ? AND exam_date = ?'
            );
            $commentsStmt->execute([$studentId, $examDate]);
            $comments = $commentsStmt->rowCount();

            $linksStmt = $db->prepare(
                'DELETE FROM exam_result_links WHERE student_id = ? AND exam_date = ?'
            );
            $linksStmt->execute([$studentId, $examDate]);
            $links = $linksStmt->rowCount();

            if ($startedTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return ['results' => $results, 'comments' => $comments, 'links' => $links];
    }

    public static function findComments(string $examDate, int $studentId): array
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT ec.id, ec.student_id, ec.exam_date, ec.teacher_user_id,
                    COALESCE(i.name, u.full_name, u.username) AS author_name,
                    u.role AS author_role,
                    ec.body, ec.created_at, ec.updated_at
             FROM exam_comments ec
             JOIN users u ON ec.teacher_user_id = u.id
             LEFT JOIN instructors i ON u.role = 'teacher' AND u.linked_id = i.id
             WHERE ec.student_id = :student_id AND ec.exam_date = :exam_date
             ORDER BY ec.updated_at DESC, ec.id DESC"
        );
        $stmt->execute([
            'student_id' => $studentId,
            'exam_date'  => $examDate,
        ]);
        return $stmt->fetchAll();
    }

    public static function upsertComment(int $studentId, string $examDate, int $teacherUserId, string $body): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO exam_comments (student_id, exam_date, teacher_user_id, body)
             VALUES (:student_id, :exam_date, :teacher_user_id, :body)
             ON DUPLICATE KEY UPDATE
                 body = :body_upd,
                 updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            'student_id'      => $studentId,
            'exam_date'       => $examDate,
            'teacher_user_id' => $teacherUserId,
            'body'            => $body,
            'body_upd'        => $body,
        ]);

        $fetch = $db->prepare(
            "SELECT ec.id, ec.student_id, ec.exam_date, ec.teacher_user_id,
                    COALESCE(i.name, u.full_name, u.username) AS author_name,
                    u.role AS author_role,
                    ec.body, ec.created_at, ec.updated_at
             FROM exam_comments ec
             JOIN users u ON ec.teacher_user_id = u.id
             LEFT JOIN instructors i ON u.role = 'teacher' AND u.linked_id = i.id
             WHERE ec.student_id = :student_id
               AND ec.exam_date = :exam_date
               AND ec.teacher_user_id = :teacher_user_id
             LIMIT 1"
        );
        $fetch->execute([
            'student_id'      => $studentId,
            'exam_date'       => $examDate,
            'teacher_user_id' => $teacherUserId,
        ]);
        return $fetch->fetch() ?: [];
    }

    public static function getStudentBasicInfo(int $studentId): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT id, name, grade, field FROM students WHERE id = ? LIMIT 1');
        $stmt->execute([$studentId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function createShareLink(
        int $studentId,
        string $examDate,
        string $tokenHash,
        string $expiresAt,
        ?int $createdBy
    ): int {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO exam_result_links (token_hash, student_id, exam_date, expires_at, created_by)
             VALUES (:token_hash, :student_id, :exam_date, :expires_at, :created_by)'
        );
        $stmt->execute([
            'token_hash' => $tokenHash,
            'student_id' => $studentId,
            'exam_date'  => $examDate,
            'expires_at' => $expiresAt,
            'created_by' => $createdBy,
        ]);
        return (int) $db->lastInsertId();
    }

    public static function markShareLinkSmsSent(int $linkId, ?string $sentAt = null): string
    {
        $timestamp = $sentAt ?? gmdate('Y-m-d H:i:s');
        $stmt = Database::getConnection()->prepare(
            'UPDATE exam_result_links SET sms_sent_at = :sms_sent_at WHERE id = :id'
        );
        $stmt->execute([
            'sms_sent_at' => $timestamp,
            'id'          => $linkId,
        ]);
        return $timestamp;
    }

    public static function findShareLinkById(int $linkId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT l.id, l.student_id, s.name AS student_name, l.exam_date,
                    l.expires_at, l.revoked_at, l.sms_sent_at, l.created_by,
                    l.last_viewed_at, l.created_at
             FROM exam_result_links l
             JOIN students s ON l.student_id = s.id
             WHERE l.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $linkId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function listShareLinks(?int $studentId = null, ?string $examDate = null): array
    {
        $conditions = ['1=1'];
        $params = [];

        if ($studentId !== null && $studentId > 0) {
            $conditions[] = 'l.student_id = :student_id';
            $params['student_id'] = $studentId;
        }
        if ($examDate !== null && $examDate !== '') {
            $conditions[] = 'l.exam_date = :exam_date';
            $params['exam_date'] = $examDate;
        }

        $sql = 'SELECT l.id, l.student_id, s.name AS student_name, l.exam_date,
                       l.expires_at, l.revoked_at, l.sms_sent_at, l.created_by,
                       l.last_viewed_at, l.created_at
                FROM exam_result_links l
                JOIN students s ON l.student_id = s.id
                WHERE ' . implode(' AND ', $conditions) . '
                ORDER BY l.created_at DESC, l.id DESC
                LIMIT 100';

        $stmt = Database::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function revokeShareLink(int $linkId): bool
    {
        $stmt = Database::getConnection()->prepare(
            'UPDATE exam_result_links
             SET revoked_at = COALESCE(revoked_at, CURRENT_TIMESTAMP)
             WHERE id = :id'
        );
        $stmt->execute(['id' => $linkId]);
        return $stmt->rowCount() > 0;
    }

    public static function findShareLinkByHash(string $tokenHash): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, token_hash, student_id, exam_date, expires_at, revoked_at, last_viewed_at, created_at,
                    CASE WHEN expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS is_expired
             FROM exam_result_links
             WHERE token_hash = :token_hash
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function findActiveShareLinkByHash(string $tokenHash): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, token_hash, student_id, exam_date, expires_at, revoked_at, last_viewed_at, created_at
             FROM exam_result_links
             WHERE token_hash = :token_hash
               AND revoked_at IS NULL
               AND expires_at > CURRENT_TIMESTAMP
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function touchShareLinkViewed(int $linkId): void
    {
        $stmt = Database::getConnection()->prepare(
            'UPDATE exam_result_links SET last_viewed_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $stmt->execute(['id' => $linkId]);
    }

    public static function findPublicResult(int $studentId, string $examDate): ?array
    {
        $db = Database::getConnection();
        // Explicitly select only non-sensitive student fields (no national_id, no phone, no chat_id)
        $stmt = $db->prepare('SELECT name, grade, field FROM students WHERE id = ? LIMIT 1');
        $stmt->execute([$studentId]);
        $student = $stmt->fetch();
        if (!$student) {
            return null;
        }

        $stmt = $db->prepare(
            'SELECT subject, chapter, total_q, correct, wrong, skipped, percentage
             FROM exam_results
             WHERE student_id = ? AND exam_date = ?
             ORDER BY subject'
        );
        $stmt->execute([$studentId, $examDate]);
        $subjects = $stmt->fetchAll();
        if ($subjects === []) {
            return null;
        }

        $stmt = $db->prepare(
            'SELECT ROUND(AVG(percentage), 1) AS avg FROM exam_results WHERE student_id = ? AND exam_date = ?'
        );
        $stmt->execute([$studentId, $examDate]);
        $avg = $stmt->fetchColumn();

        $cStmt = $db->prepare(
            "SELECT COALESCE(i.name, u.full_name, u.username) AS author_name,
                    u.role AS author_role,
                    ec.body, ec.created_at, ec.updated_at
             FROM exam_comments ec
             JOIN users u ON ec.teacher_user_id = u.id
             LEFT JOIN instructors i ON u.role = 'teacher' AND u.linked_id = i.id
             WHERE ec.student_id = :student_id AND ec.exam_date = :exam_date
             ORDER BY ec.updated_at DESC, ec.id DESC"
        );
        $cStmt->execute([
            'student_id' => $studentId,
            'exam_date'  => $examDate,
        ]);
        $comments = $cStmt->fetchAll();

        return [
            'student_name'   => $student['name'],
            'student'        => [
                'name'  => $student['name'],
                'grade' => isset($student['grade']) ? (int) $student['grade'] : null,
                'field' => $student['field'] ?? null,
            ],
            'exam_date'      => $examDate,
            'subjects'       => $subjects,
            'avg_percentage' => $avg !== false && $avg !== null ? (float) $avg : 0.0,
            'comments'       => $comments,
        ];
    }

    public static function findAll(array $filters, int $page, int $perPage, ?string $orderBy = null): array
    {
        $conditions = ['1=1'];
        $params = [];
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        if (!empty($filters['student_id'])) {
            $conditions[] = 'er.student_id = ?';
            $params[] = (int) $filters['student_id'];
        }
        if (!empty($filters['date_from'])) {
            $conditions[] = 'er.exam_date >= ?';
            $params[] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $conditions[] = 'er.exam_date <= ?';
            $params[] = $filters['date_to'];
        }

        $orderSql = ($orderBy !== null && $orderBy !== '') ? $orderBy : self::resolveListSort()['order_by'];

        $sql = 'SELECT er.*, s.name as student_name, s.field, s.grade, f.file_path
                FROM exam_results er
                JOIN students s ON er.student_id = s.id
                LEFT JOIN files f ON er.file_id = f.id
                WHERE ' . implode(' AND ', $conditions) . "
                {$orderSql}
                LIMIT ? OFFSET ?";

        $stmt = Database::getConnection()->prepare($sql);
        array_push($params, $perPage, $offset);
        $stmt->execute($params);
        return array_map(static function (array $row): array {
            $row['topic_ids'] = self::decodeTopicIds($row['topic_ids_json'] ?? null);
            return $row;
        }, $stmt->fetchAll());
    }

    public static function countAll(array $filters): int
    {
        $conditions = ['1=1'];
        $params = [];

        if (!empty($filters['student_id'])) {
            $conditions[] = 'er.student_id = ?';
            $params[] = (int) $filters['student_id'];
        }
        if (!empty($filters['date_from'])) {
            $conditions[] = 'er.exam_date >= ?';
            $params[] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $conditions[] = 'er.exam_date <= ?';
            $params[] = $filters['date_to'];
        }

        $sql = 'SELECT COUNT(*) FROM exam_results er WHERE ' . implode(' AND ', $conditions);
        $stmt = Database::getConnection()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    private static function hasResultSourceColumn(\PDO $db): bool
    {
        try {
            $driver = strtolower((string) $db->getAttribute(\PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $cols = $db->query('PRAGMA table_info(exam_results)')?->fetchAll(\PDO::FETCH_ASSOC) ?? [];
                return in_array('result_source', array_column($cols, 'name'), true);
            }
            $stmt = $db->query("SHOW COLUMNS FROM exam_results LIKE 'result_source'");
            return $stmt !== false && $stmt->fetch() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function saveBulk(int $studentId, string $examDate, array $subjects, ?int $examSessionId = null): int
    {
        $db = Database::getConnection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            if ($examSessionId !== null && $examSessionId > 0) {
                $db->prepare('DELETE FROM exam_results WHERE student_id = ? AND exam_session_id = ?')
                    ->execute([$studentId, $examSessionId]);
            } else {
                // Preserve electronic results (e.g. uploaded-PDF online exams) when saving manual rows on the same date.
                if (self::hasResultSourceColumn($db)) {
                    $db->prepare("DELETE FROM exam_results WHERE student_id = ? AND exam_date = ? AND exam_session_id IS NULL AND result_source != 'electronic'")
                        ->execute([$studentId, $examDate]);
                } else {
                    $db->prepare('DELETE FROM exam_results WHERE student_id = ? AND exam_date = ? AND exam_session_id IS NULL')
                        ->execute([$studentId, $examDate]);
                }
            }

            $stmt = $db->prepare(
                'INSERT INTO exam_results
                    (student_id, exam_date, exam_session_id, exam_session_topic_id, subject_id, topic_ids_json,
                     subject, chapter, total_q, correct, wrong, skipped)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $inserted = 0;
            foreach ($subjects as $subj) {
                $total = (int) $subj['total_q'];
                $correct = (int) ($subj['correct'] ?? 0);
                $wrong = (int) ($subj['wrong'] ?? 0);
                $skipped = (int) ($subj['skipped'] ?? 0);
                $topicIds = self::normalizeTopicIdArray((array) ($subj['topic_ids'] ?? []));
                $topicIdsJson = json_encode($topicIds, JSON_UNESCAPED_UNICODE);
                $subjectId = isset($subj['subject_id']) && $subj['subject_id'] !== null ? (int) $subj['subject_id'] : null;
                $sessionTopicId = isset($subj['exam_session_topic_id']) && $subj['exam_session_topic_id'] !== null
                    ? (int) $subj['exam_session_topic_id']
                    : null;

                $stmt->execute([
                    $studentId,
                    $examDate,
                    ($examSessionId !== null && $examSessionId > 0) ? $examSessionId : null,
                    $sessionTopicId,
                    $subjectId,
                    $topicIdsJson,
                    trim((string) $subj['subject']),
                    isset($subj['chapter']) && $subj['chapter'] !== null && trim((string) $subj['chapter']) !== ''
                        ? trim((string) $subj['chapter'])
                        : null,
                    $total,
                    $correct,
                    $wrong,
                    $skipped,
                ]);
                $resultId = (int) $db->lastInsertId();
                if ($topicIds !== []) {
                    self::syncResultTopics($db, $resultId, $topicIds);
                }
                $inserted++;
            }
            if ($startedTx) {
                $db->commit();
            }
            return $inserted;
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<int, mixed> $topicIds
     * @return array<int, int>
     */
    public static function normalizeTopicIdArray(array $topicIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $topicIds),
            static fn (int $v): bool => $v > 0
        )));
    }

    /**
     * @return array<int, int>
     */
    public static function decodeTopicIds(mixed $raw): array
    {
        if (is_array($raw)) {
            return self::normalizeTopicIdArray($raw);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? self::normalizeTopicIdArray($decoded) : [];
    }

    /**
     * Keep normalized `exam_result_topics` table synchronized with `exam_results.topic_ids_json`.
     *
     * @param array<int, int> $topicIds
     */
    public static function syncResultTopics(\PDO $db, int $examResultId, array $topicIds): void
    {
        $db->prepare('DELETE FROM exam_result_topics WHERE exam_result_id = ?')
            ->execute([$examResultId]);

        $clean = self::normalizeTopicIdArray($topicIds);
        if ($clean === []) {
            return;
        }

        $ins = $db->prepare('INSERT IGNORE INTO exam_result_topics (exam_result_id, topic_id, position) VALUES (?, ?, ?)');
        foreach ($clean as $pos => $tid) {
            $ins->execute([$examResultId, $tid, $pos]);
        }
    }
}
