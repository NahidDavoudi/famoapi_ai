<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Bot\IranDay;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

class DailySessionService
{
    /**
     * Paginated list of daily sessions (newest first) with aggregate summary counts.
     *
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}
     */
    public function listSessions(int $page = 1, int $perPage = 20, array $filters = []): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = ['1 = 1'];
        $params = [];

        if (isset($filters['status']) && is_string($filters['status']) && trim($filters['status']) !== '') {
            $status = strtolower(trim($filters['status']));
            if (!in_array($status, ['open', 'closed'], true)) {
                throw new ApiException('وضعیت جلسه نامعتبر است (open یا closed)', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'ds.status = :status';
            $params['status'] = $status;
        }

        if (isset($filters['from']) && is_string($filters['from']) && trim($filters['from']) !== '') {
            $from = trim($filters['from']);
            if (!IranDay::isValidDate($from)) {
                throw new ApiException('تاریخ شروع نامعتبر است (YYYY-MM-DD)', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'ds.session_date >= :date_from';
            $params['date_from'] = $from;
        }

        if (isset($filters['to']) && is_string($filters['to']) && trim($filters['to']) !== '') {
            $to = trim($filters['to']);
            if (!IranDay::isValidDate($to)) {
                throw new ApiException('تاریخ پایان نامعتبر است (YYYY-MM-DD)', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'ds.session_date <= :date_to';
            $params['date_to'] = $to;
        }

        $whereSql = implode(' AND ', $where);
        $db = Database::getConnection();

        $countStmt = $db->prepare("SELECT COUNT(*) FROM daily_sessions ds WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        $sql = "SELECT ds.id,
                       ds.session_date,
                       ds.template_id,
                       st.name AS template_name,
                       ds.status,
                       ds.opened_by,
                       ds.opened_at,
                       ds.closed_by,
                       ds.closed_at,
                       (SELECT COUNT(*) FROM daily_session_students dss
                         WHERE dss.daily_session_id = ds.id
                           AND dss.removed_at IS NULL) AS student_count,
                       (SELECT COUNT(*) FROM daily_session_students dss
                         WHERE dss.daily_session_id = ds.id
                           AND dss.removed_at IS NULL
                           AND dss.attendance_status <> 'absent') AS present_count,
                       (SELECT COUNT(*) FROM daily_session_students dss
                         WHERE dss.daily_session_id = ds.id
                           AND dss.removed_at IS NULL
                           AND dss.attendance_status = 'absent') AS absent_count,
                       (SELECT COUNT(*) FROM daily_session_students dss
                         WHERE dss.daily_session_id = ds.id
                           AND dss.removed_at IS NULL
                           AND dss.exam_started_at IS NOT NULL) AS exam_entered_count,
                       (SELECT COUNT(*) FROM daily_session_classrooms dsc
                         WHERE dsc.daily_session_id = ds.id
                           AND dsc.removed_at IS NULL) AS classroom_count,
                       (SELECT COUNT(*) FROM remedial_referrals rr
                         WHERE rr.daily_session_id = ds.id
                           AND rr.status IN ('referred', 'in_progress', 'completed')) AS referral_count,
                       (SELECT COUNT(*) FROM remedial_referrals rr
                         WHERE rr.daily_session_id = ds.id
                           AND rr.status = 'completed') AS completed_referral_count,
                       (SELECT COUNT(*) FROM remedial_referrals rr
                         WHERE rr.daily_session_id = ds.id
                           AND rr.status = 'no_show') AS no_show_count,
                       (SELECT COUNT(*) FROM teacher_checkins tc
                         WHERE tc.daily_session_id = ds.id) AS teacher_checkin_count
                  FROM daily_sessions ds
                  LEFT JOIN session_templates st ON st.id = ds.template_id
                 WHERE {$whereSql}
                 ORDER BY ds.session_date DESC, ds.id DESC
                 LIMIT :limit OFFSET :offset";

        $stmt = $db->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'id'                       => (int) $row['id'],
                'session_date'             => (string) $row['session_date'],
                'template_id'              => $row['template_id'] !== null ? (int) $row['template_id'] : null,
                'template_name'            => $row['template_name'] !== null && trim((string) $row['template_name']) !== ''
                    ? (string) $row['template_name']
                    : null,
                'status'                   => (string) $row['status'],
                'opened_by'                => $row['opened_by'] !== null ? (int) $row['opened_by'] : null,
                'opened_at'                => $row['opened_at'],
                'closed_by'                => $row['closed_by'] !== null ? (int) $row['closed_by'] : null,
                'closed_at'                => $row['closed_at'],
                'student_count'            => (int) ($row['student_count'] ?? 0),
                'present_count'            => (int) ($row['present_count'] ?? 0),
                'absent_count'             => (int) ($row['absent_count'] ?? 0),
                'exam_entered_count'       => (int) ($row['exam_entered_count'] ?? 0),
                'classroom_count'          => (int) ($row['classroom_count'] ?? 0),
                'referral_count'           => (int) ($row['referral_count'] ?? 0),
                'completed_referral_count' => (int) ($row['completed_referral_count'] ?? 0),
                'no_show_count'            => (int) ($row['no_show_count'] ?? 0),
                'teacher_checkin_count'    => (int) ($row['teacher_checkin_count'] ?? 0),
            ];
        }

        return [
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * Read-only lookup for an existing daily session on a given Tehran date (default: today).
     * Never creates a session as a side effect.
     *
     * @return array<string, mixed>|null
     */
    public function getCurrent(?string $sessionDate = null): ?array
    {
        $date = ($sessionDate !== null && trim($sessionDate) !== '') ? trim($sessionDate) : IranDay::today();
        if (!IranDay::isValidDate($date)) {
            throw new ApiException('تاریخ جلسه نامعتبر است (YYYY-MM-DD)', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $existing = $this->findByDate($db, $date);
        return $existing !== null ? $this->shapeSession($existing) : null;
    }

    /**
     * Idempotently open (or return) the daily session for today (or a specified Tehran date).
     * When creating a new session, snapshots students and classrooms from the active
     * weekday template (ISO-8601: Thu=4, Fri=5, etc.).
     *
     * @return array{session: array<string, mixed>, created: bool}
     */
    public function openOrGet(object $actor, ?string $sessionDate = null, ?int $templateId = null): array
    {
        $date = ($sessionDate !== null && trim($sessionDate) !== '') ? trim($sessionDate) : IranDay::today();
        if (!IranDay::isValidDate($date)) {
            throw new ApiException('تاریخ جلسه نامعتبر است (YYYY-MM-DD)', 422, 'VALIDATION_ERROR');
        }

        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $db = Database::getConnection();

        $existing = $this->findByDate($db, $date);
        if ($existing !== null) {
            return ['session' => $this->shapeSession($existing), 'created' => false];
        }

        $now = IranDay::nowUtc();
        $isoWeekday = (int) (new DateTimeImmutable($date . ' 12:00:00', IranDay::timezone()))->format('N');

        $db->beginTransaction();
        try {
            // Re-check inside transaction in case of concurrent creation
            $existing = $this->findByDate($db, $date);
            if ($existing !== null) {
                $db->commit();
                return ['session' => $this->shapeSession($existing), 'created' => false];
            }

            $resolvedTemplateId = null;
            if ($templateId !== null && $templateId > 0) {
                $tStmt = $db->prepare('SELECT id FROM session_templates WHERE id = :id LIMIT 1');
                $tStmt->execute(['id' => $templateId]);
                if ($tStmt->fetchColumn() === false) {
                    throw new ApiException('الگوی جلسه یافت نشد', 404, 'NOT_FOUND');
                }
                $resolvedTemplateId = $templateId;
            } else {
                $tStmt = $db->prepare(
                    'SELECT id FROM session_templates WHERE weekday = :weekday AND is_active = 1 ORDER BY id ASC LIMIT 1'
                );
                $tStmt->execute(['weekday' => $isoWeekday]);
                $foundTpl = $tStmt->fetchColumn();
                if ($foundTpl !== false) {
                    $resolvedTemplateId = (int) $foundTpl;
                }
            }

            $ins = $db->prepare(
                "INSERT INTO daily_sessions (session_date, template_id, status, opened_by, opened_at)
                 VALUES (:session_date, :template_id, 'open', :opened_by, :opened_at)"
            );
            $ins->bindValue(':session_date', $date);
            $ins->bindValue(':template_id', $resolvedTemplateId, $resolvedTemplateId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $ins->bindValue(':opened_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->bindValue(':opened_at', $now);
            $ins->execute();

            $sessionId = (int) $db->lastInsertId();

            if ($resolvedTemplateId !== null) {
                // Snapshot students from template
                $copyStudents = $db->prepare(
                    "INSERT IGNORE INTO daily_session_students (daily_session_id, student_id, source, added_by)
                     SELECT :daily_session_id, ts.student_id, 'template', :added_by
                       FROM template_students ts
                      WHERE ts.template_id = :template_id"
                );
                $copyStudents->bindValue(':daily_session_id', $sessionId, PDO::PARAM_INT);
                $copyStudents->bindValue(':added_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $copyStudents->bindValue(':template_id', $resolvedTemplateId, PDO::PARAM_INT);
                $copyStudents->execute();

                // Snapshot classrooms from template
                $copyClassrooms = $db->prepare(
                    'INSERT IGNORE INTO daily_session_classrooms (daily_session_id, field, classroom_id, sort_order)
                     SELECT :daily_session_id, tc.field, tc.classroom_id, tc.sort_order
                       FROM template_classrooms tc
                      WHERE tc.template_id = :template_id'
                );
                $copyClassrooms->bindValue(':daily_session_id', $sessionId, PDO::PARAM_INT);
                $copyClassrooms->bindValue(':template_id', $resolvedTemplateId, PDO::PARAM_INT);
                $copyClassrooms->execute();
            }

            $createdRow = $this->findByIdOrFail($db, $sessionId);
            $db->commit();

            return ['session' => $this->shapeSession($createdRow), 'created' => true];
        } catch (\PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                $raceRow = $this->findByDate($db, $date);
                if ($raceRow !== null) {
                    return ['session' => $this->shapeSession($raceRow), 'created' => false];
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Full or incremental (?since=) board view for internal manager & admin.
     *
     * @return array<string, mixed>
     */
    public function board(int $dailySessionId, ?string $since = null): array
    {
        $db = Database::getConnection();
        $session = $this->findByIdOrFail($db, $dailySessionId);
        $sessionDate = (string) $session['session_date'];
        $sinceUtc = $this->normalizeSince($since);
        $serverTime = IranDay::nowUtc();

        // Active students in this daily session + computed report_card_ready, attendance & exam timestamps
        $stStmt = $db->prepare(
            "SELECT dss.id, dss.student_id, dss.source, dss.added_by,
                    dss.attendance_status, dss.absent_at, dss.absent_by,
                    dss.exam_started_at, dss.exam_started_by, dss.exam_ended_at, dss.exam_ended_by,
                    s.name, s.grade, s.field,
                    EXISTS (
                        SELECT 1 FROM exam_results er
                         WHERE er.student_id = dss.student_id
                           AND er.exam_date = :exam_date_res
                    ) AS has_exam_results,
                    EXISTS (
                        SELECT 1 FROM exam_sessions es
                         WHERE es.student_id = dss.student_id
                           AND es.exam_date = :exam_date_inc
                           AND es.is_incomplete = 1
                    ) AS has_incomplete_exam
               FROM daily_session_students dss
               LEFT JOIN students s ON s.id = dss.student_id
              WHERE dss.daily_session_id = :dsid
                AND dss.removed_at IS NULL
              ORDER BY CASE WHEN dss.attendance_status = 'absent' THEN 1 ELSE 0 END ASC, s.name ASC, dss.student_id ASC"
        );
        $stStmt->execute([
            'exam_date_res' => $sessionDate,
            'exam_date_inc' => $sessionDate,
            'dsid'          => $dailySessionId,
        ]);

        $students = [];
        $studentIds = [];
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $entry = $this->shapeStudentEntry($row);
            $students[] = $entry;
            $studentIds[] = (int) $entry['student_id'];
        }

        // Enrich students with today's exam sessions, report card issued timestamp, and per-subject wrong/blank alerts
        $sessionsByStudent = [];
        $issuedAtByStudent = [];
        $subjectAlertsByStudent = [];
        if ($studentIds !== []) {
            $ph = implode(',', array_fill(0, count($studentIds), '?'));
            try {
                $esStmt = $db->prepare(
                    "SELECT es.id, es.student_id, es.shelf_id, es.shelf_name_snapshot,
                            eas.status AS answer_sheet_status,
                            eas.updated_at AS sheet_updated_at
                       FROM exam_sessions es
                       LEFT JOIN exam_answer_sheets eas
                         ON eas.exam_session_id = es.id AND eas.student_id = es.student_id
                      WHERE es.exam_date = ?
                        AND es.student_id IN ({$ph})
                      ORDER BY es.id DESC"
                );
                $esStmt->execute(array_merge([$sessionDate], $studentIds));
                $hasAppliedCol = false;
                try {
                    $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
                    if ($driver === 'sqlite') {
                        $cRows = $db->query('PRAGMA table_info(exam_answer_sheets)')?->fetchAll(PDO::FETCH_ASSOC) ?? [];
                        $hasAppliedCol = in_array('applied_at', array_column($cRows, 'name'), true);
                    } else {
                        $cStmt = $db->query("SHOW COLUMNS FROM exam_answer_sheets LIKE 'applied_at'");
                        $hasAppliedCol = ($cStmt && $cStmt->fetch() !== false);
                    }
                } catch (\Throwable) {
                    $hasAppliedCol = false;
                }
                $appliedBySession = [];
                if ($hasAppliedCol) {
                    $apStmt = $db->prepare(
                        "SELECT exam_session_id, applied_at FROM exam_answer_sheets
                          WHERE status = 'applied' AND student_id IN ({$ph})"
                    );
                    $apStmt->execute($studentIds);
                    foreach ($apStmt->fetchAll(PDO::FETCH_ASSOC) as $ap) {
                        $appliedBySession[(int) $ap['exam_session_id']] = $ap['applied_at'];
                    }
                }
                foreach ($esStmt->fetchAll(PDO::FETCH_ASSOC) as $esRow) {
                    $sid = (int) $esRow['student_id'];
                    $esId = (int) $esRow['id'];
                    $status = $esRow['answer_sheet_status'] !== null ? (string) $esRow['answer_sheet_status'] : null;
                    $appliedAt = $status === 'applied'
                        ? ($appliedBySession[$esId] ?? $esRow['sheet_updated_at'] ?? null)
                        : null;
                    $sessionsByStudent[$sid][] = [
                        'id'                  => $esId,
                        'shelf_id'            => (int) $esRow['shelf_id'],
                        'shelf_name'          => (string) ($esRow['shelf_name_snapshot'] ?? ''),
                        'answer_sheet_status' => $status,
                        'applied_at'          => $appliedAt,
                    ];
                    if ($appliedAt !== null && (!isset($issuedAtByStudent[$sid]) || $appliedAt > $issuedAtByStudent[$sid])) {
                        $issuedAtByStudent[$sid] = (string) $appliedAt;
                    }
                }
            } catch (\Throwable) {
                // Backward-compatible when exam_sessions/exam_answer_sheets are absent in minimal test schemas
            }

            try {
                $erStmt = $db->prepare(
                    "SELECT student_id, subject, total_q, correct, wrong, skipped, percentage
                       FROM exam_results
                      WHERE exam_date = ? AND student_id IN ({$ph})
                      ORDER BY id ASC"
                );
                $erStmt->execute(array_merge([$sessionDate], $studentIds));
                foreach ($erStmt->fetchAll(PDO::FETCH_ASSOC) as $er) {
                    $sid = (int) $er['student_id'];
                    $subjectAlertsByStudent[$sid][] = [
                        'subject'    => (string) ($er['subject'] ?? ''),
                        'total_q'    => (int) ($er['total_q'] ?? 0),
                        'correct'    => (int) ($er['correct'] ?? 0),
                        'wrong'      => (int) ($er['wrong'] ?? 0),
                        'skipped'    => (int) ($er['skipped'] ?? 0),
                        'percentage' => isset($er['percentage']) && $er['percentage'] !== null ? (float) $er['percentage'] : null,
                    ];
                }
            } catch (\Throwable) {
                // Ignore if exam_results missing
            }
        }

        foreach ($students as &$stEntry) {
            $sid = (int) $stEntry['student_id'];
            $stEntry['report_card_issued_at'] = $issuedAtByStudent[$sid] ?? null;
            $stEntry['exam_sessions_today'] = $sessionsByStudent[$sid] ?? [];
            $stEntry['subject_alerts'] = $subjectAlertsByStudent[$sid] ?? [];
        }
        unset($stEntry);

        // Active classrooms in this daily session
        $clStmt = $db->prepare(
            'SELECT dsc.id, dsc.field, dsc.classroom_id, dsc.sort_order,
                    c.name AS classroom_name, c.instructor_id,
                    COALESCE(i.name, \'\') AS teacher_name,
                    (SELECT st.status FROM tutoring_teacher_status_log st
                      WHERE st.instructor_id = c.instructor_id
                        AND st.status_date = :status_date
                        AND st.ended_at IS NULL
                      ORDER BY st.id DESC LIMIT 1) AS teacher_status
               FROM daily_session_classrooms dsc
               LEFT JOIN tutoring_classrooms c ON c.id = dsc.classroom_id
               LEFT JOIN instructors i ON i.id = c.instructor_id
              WHERE dsc.daily_session_id = :dsid
                AND dsc.removed_at IS NULL
              ORDER BY dsc.sort_order ASC, dsc.id ASC'
        );
        $clStmt->execute([
            'status_date' => $sessionDate,
            'dsid'        => $dailySessionId,
        ]);

        $classrooms = [];
        $classroomIds = [];
        foreach ($clStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cid = (int) $row['classroom_id'];
            $classroomIds[] = $cid;
            $classrooms[] = [
                'id'             => (int) $row['id'],
                'field'          => (string) $row['field'],
                'classroom_id'   => $cid,
                'sort_order'     => (int) $row['sort_order'],
                'classroom_name' => $row['classroom_name'],
                'instructor_id'  => $row['instructor_id'] !== null ? (int) $row['instructor_id'] : null,
                'teacher_name'   => (string) ($row['teacher_name'] ?? ''),
                'teacher_status' => $row['teacher_status'],
                'lessons'        => [],
            ];
        }
        if ($classroomIds !== []) {
            try {
                $clPh = implode(',', array_fill(0, count($classroomIds), '?'));
                $lesStmt = $db->prepare(
                    "SELECT classroom_id, standard_lesson FROM classroom_lessons WHERE classroom_id IN ({$clPh}) ORDER BY standard_lesson ASC"
                );
                $lesStmt->execute(array_values(array_unique($classroomIds)));
                $lessonsMap = [];
                foreach ($lesStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                    $lessonsMap[(int) $lr['classroom_id']][] = (string) $lr['standard_lesson'];
                }
                foreach ($classrooms as &$clItem) {
                    $clItem['lessons'] = $lessonsMap[(int) $clItem['classroom_id']] ?? [];
                }
                unset($clItem);
            } catch (\Throwable) {
                // Backward-compatible if classroom_lessons table not present
            }
        }

        // Referrals (incremental by updated_at when ?since= is provided — captures closed/cancelled/completed/no_show too)
        $hasRefLifecycleCols = false;
        try {
            $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $rCols = $db->query('PRAGMA table_info(remedial_referrals)')?->fetchAll(PDO::FETCH_ASSOC) ?? [];
                $rNames = array_column($rCols, 'name');
                $hasRefLifecycleCols = in_array('exam_session_id', $rNames, true) && in_array('teacher_comment', $rNames, true);
            } else {
                $rStmt = $db->query("SHOW COLUMNS FROM remedial_referrals LIKE 'teacher_comment'");
                $hasRefLifecycleCols = ($rStmt && $rStmt->fetch() !== false);
            }
        } catch (\Throwable) {
            $hasRefLifecycleCols = false;
        }
        $refLifeSelect = $hasRefLifecycleCols
            ? 'r.exam_session_id, r.teacher_comment, r.comment_updated_at,'
            : 'NULL AS exam_session_id, NULL AS teacher_comment, NULL AS comment_updated_at,';
        $refSql = "SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                          {$refLifeSelect}
                          r.referred_by, r.referred_at, r.tutoring_session_id,
                          r.cancelled_by, r.cancelled_at, r.no_show_at, r.updated_at,
                          s.name AS student_name, s.grade AS student_grade, s.field AS student_field,
                          c.name AS classroom_name, c.instructor_id,
                          ts.entered_at, ts.ended_at, ts.needs_review
                     FROM remedial_referrals r
                     LEFT JOIN students s ON s.id = r.student_id
                     LEFT JOIN tutoring_classrooms c ON c.id = r.classroom_id
                     LEFT JOIN tutoring_sessions ts ON ts.id = r.tutoring_session_id
                    WHERE r.daily_session_id = :dsid";
        $refParams = ['dsid' => $dailySessionId];
        if ($sinceUtc !== null) {
            $refSql .= ' AND r.updated_at >= :since';
            $refParams['since'] = $sinceUtc;
        }
        $refSql .= ' ORDER BY r.updated_at ASC, r.id ASC';

        $refStmt = $db->prepare($refSql);
        $refStmt->execute($refParams);
        $refRows = $refStmt->fetchAll(PDO::FETCH_ASSOC);
        $markedCountByReferral = [];
        if ($refRows !== []) {
            try {
                $rIds = array_map(static fn (array $r): int => (int) $r['id'], $refRows);
                $rPh = implode(',', array_fill(0, count($rIds), '?'));
                $mcStmt = $db->prepare(
                    "SELECT referral_id, COUNT(*) AS cnt FROM teacher_question_marks WHERE referral_id IN ({$rPh}) GROUP BY referral_id"
                );
                $mcStmt->execute($rIds);
                foreach ($mcStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
                    $markedCountByReferral[(int) $mr['referral_id']] = (int) $mr['cnt'];
                }
            } catch (\Throwable) {
                $markedCountByReferral = [];
            }
        }
        $referrals = [];
        foreach ($refRows as $r) {
            $rid = (int) $r['id'];
            $referrals[] = [
                'id'                    => $rid,
                'daily_session_id'      => (int) $r['daily_session_id'],
                'student_id'            => (int) $r['student_id'],
                'student_name'          => $r['student_name'],
                'student_grade'         => $r['student_grade'] !== null ? (int) $r['student_grade'] : null,
                'student_field'         => $r['student_field'],
                'classroom_id'          => (int) $r['classroom_id'],
                'classroom_name'        => $r['classroom_name'],
                'instructor_id'         => $r['instructor_id'] !== null ? (int) $r['instructor_id'] : null,
                'exam_session_id'       => isset($r['exam_session_id']) && $r['exam_session_id'] !== null ? (int) $r['exam_session_id'] : null,
                'status'                => (string) $r['status'],
                'referred_by'           => $r['referred_by'] !== null ? (int) $r['referred_by'] : null,
                'referred_at'           => $r['referred_at'],
                'tutoring_session_id'   => $r['tutoring_session_id'] !== null ? (int) $r['tutoring_session_id'] : null,
                'entered_at'            => $r['entered_at'],
                'ended_at'              => $r['ended_at'],
                'needs_review'          => $r['needs_review'] !== null ? (bool) $r['needs_review'] : false,
                'cancelled_by'          => $r['cancelled_by'] !== null ? (int) $r['cancelled_by'] : null,
                'cancelled_at'          => $r['cancelled_at'],
                'no_show_at'            => $r['no_show_at'],
                'teacher_comment'       => isset($r['teacher_comment']) && $r['teacher_comment'] !== null ? (string) $r['teacher_comment'] : null,
                'comment_updated_at'    => $r['comment_updated_at'] ?? null,
                'marked_question_count' => $markedCountByReferral[$rid] ?? 0,
                'updated_at'            => $r['updated_at'],
            ];
        }

        // Teacher check-ins (incremental by checked_in_at when ?since= is provided)
        $chkSql = 'SELECT tc.id, tc.daily_session_id, tc.instructor_id, tc.checked_in_at,
                          tc.method, tc.recorded_by, tc.reason,
                          COALESCE(i.name, \'\') AS instructor_name
                     FROM teacher_checkins tc
                     LEFT JOIN instructors i ON i.id = tc.instructor_id
                    WHERE tc.daily_session_id = :dsid';
        $chkParams = ['dsid' => $dailySessionId];
        if ($sinceUtc !== null) {
            $chkSql .= ' AND tc.checked_in_at >= :since';
            $chkParams['since'] = $sinceUtc;
        }
        $chkSql .= ' ORDER BY tc.checked_in_at ASC, tc.id ASC';

        $chkStmt = $db->prepare($chkSql);
        $chkStmt->execute($chkParams);
        $checkins = [];
        foreach ($chkStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $checkins[] = [
                'id'               => (int) $c['id'],
                'daily_session_id' => (int) $c['daily_session_id'],
                'instructor_id'    => (int) $c['instructor_id'],
                'instructor_name'  => (string) ($c['instructor_name'] ?? ''),
                'checked_in_at'    => $c['checked_in_at'],
                'method'           => (string) $c['method'],
                'recorded_by'      => $c['recorded_by'] !== null ? (int) $c['recorded_by'] : null,
                'reason'           => $c['reason'],
            ];
        }

        return [
            'daily_session' => $this->shapeSession($session),
            'server_time'   => $serverTime,
            'since'         => $sinceUtc,
            'students'      => $students,
            'classrooms'    => $classrooms,
            'referrals'     => $referrals,
            'checkins'      => $checkins,
        ];
    }

    /**
     * Add (or restore) a student in an open daily session. Never modifies templates.
     *
     * @return array{entry: array<string, mixed>, created: bool}
     */
    public function addStudent(int $dailySessionId, int $studentId, object $actor): array
    {
        if ($studentId <= 0) {
            throw new ApiException('شناسه دانش‌آموز معتبر نیست', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $session = $this->findByIdOrFail($db, $dailySessionId);
        if ($session['status'] !== 'open') {
            throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
        }

        $sStmt = $db->prepare('SELECT id, name, grade, field FROM students WHERE id = :id AND is_active = 1 LIMIT 1');
        $sStmt->execute(['id' => $studentId]);
        $student = $sStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($student)) {
            throw new ApiException('دانش‌آموز فعال یافت نشد', 422, 'VALIDATION_ERROR');
        }

        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);

        $existingStmt = $db->prepare(
            'SELECT id, source, removed_at FROM daily_session_students
              WHERE daily_session_id = :dsid AND student_id = :student_id
              LIMIT 1'
        );
        $existingStmt->execute(['dsid' => $dailySessionId, 'student_id' => $studentId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($existing)) {
            if ($existing['removed_at'] !== null) {
                $upd = $db->prepare(
                    "UPDATE daily_session_students
                        SET removed_at = NULL,
                            removed_by = NULL,
                            attendance_status = 'present',
                            absent_at = NULL,
                            absent_by = NULL,
                            source = 'manual',
                            added_by = :added_by
                      WHERE id = :id"
                );
                $upd->bindValue(':added_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $upd->bindValue(':id', (int) $existing['id'], PDO::PARAM_INT);
                $upd->execute();
                $entryId = (int) $existing['id'];
                $created = true;
            } else {
                $entryId = (int) $existing['id'];
                $created = false;
            }
        } else {
            $ins = $db->prepare(
                "INSERT INTO daily_session_students (daily_session_id, student_id, source, added_by)
                 VALUES (:dsid, :student_id, 'manual', :added_by)"
            );
            $ins->bindValue(':dsid', $dailySessionId, PDO::PARAM_INT);
            $ins->bindValue(':student_id', $studentId, PDO::PARAM_INT);
            $ins->bindValue(':added_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->execute();
            $entryId = (int) $db->lastInsertId();
            $created = true;
        }

        return [
            'created' => $created,
            'entry'   => $this->findStudentEntryOrFail($db, $dailySessionId, $studentId, (string) $session['session_date']) + [
                'daily_session_id' => $dailySessionId,
            ],
        ];
    }

    /**
     * Mark a student present or absent in an open daily session without removing them from the list.
     *
     * @return array<string, mixed>
     */
    public function setStudentAttendance(int $dailySessionId, int $studentId, string $status, object $actor): array
    {
        if (!in_array($status, ['present', 'absent'], true)) {
            throw new ApiException('وضعیت حضور نامعتبر است', 422, 'VALIDATION_ERROR');
        }
        if ($studentId <= 0) {
            throw new ApiException('شناسه دانش‌آموز معتبر نیست', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();
        $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));

        $db->beginTransaction();
        try {
            $session = $this->findByIdOrFail($db, $dailySessionId);
            if ($session['status'] !== 'open') {
                throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
            }

            $sql = 'SELECT id, attendance_status, exam_started_at, exam_ended_at
                      FROM daily_session_students
                     WHERE daily_session_id = :dsid
                       AND student_id = :student_id
                       AND removed_at IS NULL
                     LIMIT 1';
            if ($driver === 'mysql') {
                $sql .= ' FOR UPDATE';
            }
            $stmt = $db->prepare($sql);
            $stmt->execute(['dsid' => $dailySessionId, 'student_id' => $studentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('دانش‌آموز در این جلسه یافت نشد', 404, 'NOT_FOUND');
            }

            if ($status === 'absent') {
                $inProgStmt = $db->prepare(
                    "SELECT 1 FROM remedial_referrals
                      WHERE daily_session_id = :dsid
                        AND student_id = :student_id
                        AND status = 'in_progress'
                      LIMIT 1"
                );
                $inProgStmt->execute(['dsid' => $dailySessionId, 'student_id' => $studentId]);
                if ($inProgStmt->fetchColumn() !== false) {
                    throw new ApiException('این دانش‌آموز هم‌اکنون در کلاس رفع اشکال حضور دارد؛ ابتدا کلاس را پایان دهید', 409, 'CONFLICT');
                }

                if ($row['exam_started_at'] !== null && $row['exam_ended_at'] === null) {
                    throw new ApiException('این دانش‌آموز هم‌اکنون در حال آزمون است؛ ابتدا خروج یا لغو ورود آزمون را ثبت کنید', 409, 'CONFLICT');
                }

                if ($row['attendance_status'] !== 'absent') {
                    $upd = $db->prepare(
                        "UPDATE daily_session_students
                            SET attendance_status = 'absent', absent_at = :absent_at, absent_by = :absent_by
                          WHERE id = :id"
                    );
                    $upd->bindValue(':absent_at', $now);
                    $upd->bindValue(':absent_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
                    $upd->execute();
                }
            } else {
                $upd = $db->prepare(
                    "UPDATE daily_session_students
                        SET attendance_status = 'present', absent_at = NULL, absent_by = NULL
                      WHERE id = :id"
                );
                $upd->execute(['id' => (int) $row['id']]);
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->findStudentEntryOrFail($db, $dailySessionId, $studentId, (string) $session['session_date']);
    }

    /**
     * Record a student's exam entry inside an open daily session.
     *
     * @return array<string, mixed>
     */
    public function startStudentExam(int $dailySessionId, int $studentId, object $actor): array
    {
        return $this->mutateStudentExam($dailySessionId, $studentId, 'start', 'not_started', $actor);
    }

    /**
     * Record a student's exam completion inside an open daily session.
     *
     * @return array<string, mixed>
     */
    public function finishStudentExam(int $dailySessionId, int $studentId, object $actor): array
    {
        return $this->mutateStudentExam($dailySessionId, $studentId, 'finish', 'not_started', $actor);
    }

    /**
     * Reset a student's exam entry/completion state inside an open daily session.
     *
     * @return array<string, mixed>
     */
    public function resetStudentExam(int $dailySessionId, int $studentId, string $target, object $actor): array
    {
        if (!in_array($target, ['not_started', 'in_progress'], true)) {
            throw new ApiException('وضعیت مقصد آزمون نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        return $this->mutateStudentExam($dailySessionId, $studentId, 'reset', $target, $actor);
    }

    /**
     * @return array<string, mixed>
     */
    private function mutateStudentExam(
        int $dailySessionId,
        int $studentId,
        string $action,
        string $resetTarget,
        object $actor
    ): array {
        if ($studentId <= 0) {
            throw new ApiException('شناسه دانش‌آموز معتبر نیست', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();
        $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));

        $db->beginTransaction();
        try {
            $session = $this->findByIdOrFail($db, $dailySessionId);
            if ($session['status'] !== 'open') {
                throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
            }

            $sql = 'SELECT id, attendance_status, exam_started_at, exam_ended_at
                      FROM daily_session_students
                     WHERE daily_session_id = :dsid
                       AND student_id = :student_id
                       AND removed_at IS NULL
                     LIMIT 1';
            if ($driver === 'mysql') {
                $sql .= ' FOR UPDATE';
            }
            $stmt = $db->prepare($sql);
            $stmt->execute(['dsid' => $dailySessionId, 'student_id' => $studentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                throw new ApiException('دانش‌آموز در این جلسه یافت نشد', 404, 'NOT_FOUND');
            }
            if (($row['attendance_status'] ?? 'present') === 'absent') {
                throw new ApiException('این دانش‌آموز غایب ثبت شده است؛ ابتدا وضعیت حضور را به حاضر تغییر دهید', 409, 'STUDENT_ABSENT');
            }

            if ($action === 'start') {
                if ($row['exam_ended_at'] !== null) {
                    throw new ApiException('آزمون این دانش‌آموز قبلاً به پایان رسیده است', 409, 'INVALID_STATE');
                }
                if ($row['exam_started_at'] === null) {
                    $upd = $db->prepare(
                        'UPDATE daily_session_students
                            SET exam_started_at = :started_at, exam_started_by = :started_by
                          WHERE id = :id'
                    );
                    $upd->bindValue(':started_at', $now);
                    $upd->bindValue(':started_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
                    $upd->execute();
                }
            } elseif ($action === 'finish') {
                if ($row['exam_started_at'] === null) {
                    throw new ApiException('ابتدا باید ورود به آزمون ثبت شود', 409, 'INVALID_STATE');
                }
                if ($row['exam_ended_at'] === null) {
                    $upd = $db->prepare(
                        'UPDATE daily_session_students
                            SET exam_ended_at = :ended_at, exam_ended_by = :ended_by
                          WHERE id = :id'
                    );
                    $upd->bindValue(':ended_at', $now);
                    $upd->bindValue(':ended_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $upd->bindValue(':id', (int) $row['id'], PDO::PARAM_INT);
                    $upd->execute();
                }
            } else {
                if ($resetTarget === 'in_progress') {
                    if ($row['exam_started_at'] === null) {
                        throw new ApiException('ابتدا باید ورود به آزمون ثبت شود', 409, 'INVALID_STATE');
                    }
                    $upd = $db->prepare(
                        'UPDATE daily_session_students
                            SET exam_ended_at = NULL, exam_ended_by = NULL
                          WHERE id = :id'
                    );
                    $upd->execute(['id' => (int) $row['id']]);
                } else {
                    $upd = $db->prepare(
                        'UPDATE daily_session_students
                            SET exam_started_at = NULL, exam_started_by = NULL,
                                exam_ended_at = NULL, exam_ended_by = NULL
                          WHERE id = :id'
                    );
                    $upd->execute(['id' => (int) $row['id']]);
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->findStudentEntryOrFail($db, $dailySessionId, $studentId, (string) $session['session_date']);
    }

    /**
     * Soft-remove a student from an open daily session. Never touches daily_attendance or templates.
     */
    public function removeStudent(int $dailySessionId, int $studentId, object $actor): void
    {
        $db = Database::getConnection();
        $session = $this->findByIdOrFail($db, $dailySessionId);
        if ($session['status'] !== 'open') {
            throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
        }

        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $stmt = $db->prepare(
            'UPDATE daily_session_students
                SET removed_at = :removed_at, removed_by = :removed_by
              WHERE daily_session_id = :dsid
                AND student_id = :student_id
                AND removed_at IS NULL'
        );
        $stmt->bindValue(':removed_at', IranDay::nowUtc());
        $stmt->bindValue(':removed_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':dsid', $dailySessionId, PDO::PARAM_INT);
        $stmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
        $stmt->execute();

        if ($stmt->rowCount() === 0) {
            throw new ApiException('دانش‌آموز در این جلسه یافت نشد', 404, 'NOT_FOUND');
        }
    }

    /**
     * Add (or restore) a classroom in an open daily session. Never modifies templates.
     *
     * @param array<string, mixed> $data
     * @return array{entry: array<string, mixed>, created: bool}
     */
    public function addClassroom(int $dailySessionId, array $data): array
    {
        $classroomId = (int) ($data['classroom_id'] ?? 0);
        if ($classroomId <= 0) {
            throw new ApiException('شناسه کلاس معتبر نیست', 422, 'VALIDATION_ERROR');
        }

        $db = Database::getConnection();
        $session = $this->findByIdOrFail($db, $dailySessionId);
        if ($session['status'] !== 'open') {
            throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
        }

        $cStmt = $db->prepare(
            'SELECT c.id, c.name, c.instructor_id, COALESCE(i.name, \'\') AS teacher_name
               FROM tutoring_classrooms c
               LEFT JOIN instructors i ON i.id = c.instructor_id
              WHERE c.id = :id AND c.is_active = 1
              LIMIT 1'
        );
        $cStmt->execute(['id' => $classroomId]);
        $classroom = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($classroom)) {
            throw new ApiException('کلاس درس فعال یافت نشد', 422, 'VALIDATION_ERROR');
        }

        $field = mb_substr(trim((string) ($data['field'] ?? '')), 0, 64);
        if (isset($data['sort_order']) && is_numeric($data['sort_order'])) {
            $sortOrder = (int) $data['sort_order'];
        } else {
            $sortStmt = $db->prepare(
                'SELECT COALESCE(MAX(sort_order), 0) + 1 FROM daily_session_classrooms WHERE daily_session_id = :dsid'
            );
            $sortStmt->execute(['dsid' => $dailySessionId]);
            $sortOrder = (int) $sortStmt->fetchColumn();
        }

        $existingStmt = $db->prepare(
            'SELECT id, removed_at, sort_order FROM daily_session_classrooms
              WHERE daily_session_id = :dsid AND field = :field AND classroom_id = :classroom_id
              LIMIT 1'
        );
        $existingStmt->execute([
            'dsid'         => $dailySessionId,
            'field'        => $field,
            'classroom_id' => $classroomId,
        ]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($existing)) {
            if ($existing['removed_at'] !== null) {
                $upd = $db->prepare(
                    'UPDATE daily_session_classrooms SET removed_at = NULL, sort_order = :sort_order WHERE id = :id'
                );
                $upd->execute(['sort_order' => $sortOrder, 'id' => (int) $existing['id']]);
                $entryId = (int) $existing['id'];
                $created = true;
            } else {
                $entryId = (int) $existing['id'];
                $sortOrder = (int) $existing['sort_order'];
                $created = false;
            }
        } else {
            $ins = $db->prepare(
                'INSERT INTO daily_session_classrooms (daily_session_id, field, classroom_id, sort_order)
                 VALUES (:dsid, :field, :classroom_id, :sort_order)'
            );
            $ins->execute([
                'dsid'         => $dailySessionId,
                'field'        => $field,
                'classroom_id' => $classroomId,
                'sort_order'   => $sortOrder,
            ]);
            $entryId = (int) $db->lastInsertId();
            $created = true;
        }

        return [
            'created' => $created,
            'entry'   => [
                'id'               => $entryId,
                'daily_session_id' => $dailySessionId,
                'field'            => $field,
                'classroom_id'     => $classroomId,
                'classroom_name'   => $classroom['name'],
                'instructor_id'    => (int) $classroom['instructor_id'],
                'teacher_name'     => (string) ($classroom['teacher_name'] ?? ''),
                'sort_order'       => $sortOrder,
            ],
        ];
    }

    /**
     * Soft-remove a classroom from an open daily session. Never modifies templates.
     */
    public function removeClassroom(int $dailySessionId, int $classroomId, ?string $field = null): void
    {
        $db = Database::getConnection();
        $session = $this->findByIdOrFail($db, $dailySessionId);
        if ($session['status'] !== 'open') {
            throw new ApiException('جلسه روزانه بسته شده است', 409, 'SESSION_CLOSED');
        }

        $sql = 'UPDATE daily_session_classrooms
                   SET removed_at = :removed_at
                 WHERE daily_session_id = :dsid
                   AND classroom_id = :classroom_id
                   AND removed_at IS NULL';
        $params = [
            'removed_at'   => IranDay::nowUtc(),
            'dsid'         => $dailySessionId,
            'classroom_id' => $classroomId,
        ];

        if ($field !== null && trim($field) !== '') {
            $sql .= ' AND field = :field';
            $params['field'] = trim($field);
        }

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        if ($stmt->rowCount() === 0) {
            throw new ApiException('کلاس در این جلسه یافت نشد', 404, 'NOT_FOUND');
        }
    }

    /**
     * Close a daily session transactionally:
     * - All 'referred' referrals -> 'no_show' (no_show_at = now, updated_at = now)
     * - All open tutoring_sessions for this session/day -> ended_at = now, needs_review = 1
     * - All 'in_progress' referrals in this session -> 'completed' (updated_at = now)
     * - daily_sessions.status -> 'closed' with real actor users.id in closed_by
     *
     * @return array<string, mixed>
     */
    public function close(int $dailySessionId, object $actor): array
    {
        $actorUserId = (int) ($actor->sub ?? $actor->id ?? 0);
        $now = IranDay::nowUtc();
        $db = Database::getConnection();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'SELECT id, session_date, template_id, status, opened_by, opened_at, closed_by, closed_at
                   FROM daily_sessions
                  WHERE id = :id
                  LIMIT 1
                  FOR UPDATE'
            );
            $stmt->execute(['id' => $dailySessionId]);
            $session = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($session)) {
                throw new ApiException('جلسه روزانه یافت نشد', 404, 'NOT_FOUND');
            }
            if ($session['status'] !== 'open') {
                throw new ApiException('این جلسه روزانه قبلاً بسته شده است', 409, 'SESSION_ALREADY_CLOSED');
            }

            // 1. Mark all still-referred referrals as no_show
            $noShowStmt = $db->prepare(
                "UPDATE remedial_referrals
                    SET status = 'no_show', no_show_at = :now_ns, updated_at = :now_upd
                  WHERE daily_session_id = :dsid
                    AND status = 'referred'"
            );
            $noShowStmt->execute([
                'now_ns'  => $now,
                'now_upd' => $now,
                'dsid'    => $dailySessionId,
            ]);
            $noShowCount = $noShowStmt->rowCount();

            // 2. Close all open tutoring_sessions linked to this daily session (or matching session_date)
            $closeTutoringStmt = $db->prepare(
                'UPDATE tutoring_sessions
                    SET ended_at = :ended_at, needs_review = 1, updated_at = :updated_at
                  WHERE ended_at IS NULL
                    AND (
                        session_date = :session_date
                        OR id IN (
                            SELECT tutoring_session_id FROM remedial_referrals
                             WHERE daily_session_id = :dsid AND tutoring_session_id IS NOT NULL
                        )
                    )'
            );
            $closeTutoringStmt->execute([
                'ended_at'     => $now,
                'updated_at'   => $now,
                'session_date' => $session['session_date'],
                'dsid'         => $dailySessionId,
            ]);
            $autoClosedSessionsCount = $closeTutoringStmt->rowCount();

            // 3. Transition any in_progress referrals in this session to completed so polling sees them closed
            $completeInProgressStmt = $db->prepare(
                "UPDATE remedial_referrals
                    SET status = 'completed', updated_at = :now_upd
                  WHERE daily_session_id = :dsid
                    AND status = 'in_progress'"
            );
            $completeInProgressStmt->execute([
                'now_upd' => $now,
                'dsid'    => $dailySessionId,
            ]);
            $autoCompletedReferralsCount = $completeInProgressStmt->rowCount();

            // 4. Close any open student exam timers in this daily session
            $closeExamStmt = $db->prepare(
                'UPDATE daily_session_students
                    SET exam_ended_at = :ended_at, exam_ended_by = :ended_by
                  WHERE daily_session_id = :dsid
                    AND removed_at IS NULL
                    AND exam_started_at IS NOT NULL
                    AND exam_ended_at IS NULL'
            );
            $closeExamStmt->bindValue(':ended_at', $now);
            $closeExamStmt->bindValue(':ended_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $closeExamStmt->bindValue(':dsid', $dailySessionId, PDO::PARAM_INT);
            $closeExamStmt->execute();

            // 5. Mark daily session closed with real actor user_id
            $closeSessionStmt = $db->prepare(
                "UPDATE daily_sessions
                    SET status = 'closed', closed_by = :closed_by, closed_at = :closed_at
                  WHERE id = :id"
            );
            $closeSessionStmt->bindValue(':closed_by', $actorUserId > 0 ? $actorUserId : null, $actorUserId > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $closeSessionStmt->bindValue(':closed_at', $now);
            $closeSessionStmt->bindValue(':id', $dailySessionId, PDO::PARAM_INT);
            $closeSessionStmt->execute();

            $updated = $this->findByIdOrFail($db, $dailySessionId);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return [
            'daily_session'                  => $this->shapeSession($updated),
            'no_show_count'                  => $noShowCount,
            'auto_closed_sessions_count'     => $autoClosedSessionsCount,
            'auto_completed_referrals_count' => $autoCompletedReferralsCount,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByDate(PDO $db, string $date): ?array
    {
        $stmt = $db->prepare(
            'SELECT id, session_date, template_id, status, opened_by, opened_at, closed_by, closed_at
               FROM daily_sessions
              WHERE session_date = :date
              LIMIT 1'
        );
        $stmt->execute(['date' => $date]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function findByIdOrFail(PDO $db, int $id): array
    {
        $stmt = $db->prepare(
            'SELECT id, session_date, template_id, status, opened_by, opened_at, closed_by, closed_at
               FROM daily_sessions
              WHERE id = :id
              LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new ApiException('جلسه روزانه یافت نشد', 404, 'NOT_FOUND');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function findStudentEntryOrFail(PDO $db, int $dailySessionId, int $studentId, string $sessionDate): array
    {
        $stmt = $db->prepare(
            'SELECT dss.id, dss.student_id, dss.source, dss.added_by,
                    dss.attendance_status, dss.absent_at, dss.absent_by,
                    dss.exam_started_at, dss.exam_started_by, dss.exam_ended_at, dss.exam_ended_by,
                    s.name, s.grade, s.field,
                    EXISTS (
                        SELECT 1 FROM exam_results er
                         WHERE er.student_id = dss.student_id
                           AND er.exam_date = :exam_date_res
                    ) AS has_exam_results,
                    EXISTS (
                        SELECT 1 FROM exam_sessions es
                         WHERE es.student_id = dss.student_id
                           AND es.exam_date = :exam_date_inc
                           AND es.is_incomplete = 1
                    ) AS has_incomplete_exam
               FROM daily_session_students dss
               LEFT JOIN students s ON s.id = dss.student_id
              WHERE dss.daily_session_id = :dsid
                AND dss.student_id = :student_id
                AND dss.removed_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([
            'exam_date_res' => $sessionDate,
            'exam_date_inc' => $sessionDate,
            'dsid'          => $dailySessionId,
            'student_id'    => $studentId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new ApiException('دانش‌آموز در این جلسه یافت نشد', 404, 'NOT_FOUND');
        }

        return $this->shapeStudentEntry($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shapeStudentEntry(array $row): array
    {
        $hasResults = (int) ($row['has_exam_results'] ?? 0) === 1;
        $hasIncomplete = (int) ($row['has_incomplete_exam'] ?? 0) === 1;

        return [
            'id'                => (int) $row['id'],
            'student_id'        => (int) $row['student_id'],
            'name'              => $row['name'],
            'grade'             => $row['grade'] !== null ? (int) $row['grade'] : null,
            'field'             => $row['field'],
            'source'            => (string) $row['source'],
            'added_by'          => $row['added_by'] !== null ? (int) $row['added_by'] : null,
            'attendance_status' => (string) ($row['attendance_status'] ?? 'present'),
            'absent_at'         => $row['absent_at'] ?? null,
            'absent_by'         => isset($row['absent_by']) && $row['absent_by'] !== null ? (int) $row['absent_by'] : null,
            'exam_started_at'   => $row['exam_started_at'] ?? null,
            'exam_started_by'   => isset($row['exam_started_by']) && $row['exam_started_by'] !== null ? (int) $row['exam_started_by'] : null,
            'exam_ended_at'     => $row['exam_ended_at'] ?? null,
            'exam_ended_by'     => isset($row['exam_ended_by']) && $row['exam_ended_by'] !== null ? (int) $row['exam_ended_by'] : null,
            'report_card_ready' => $hasResults && !$hasIncomplete,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shapeSession(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'session_date' => (string) $row['session_date'],
            'template_id'  => $row['template_id'] !== null ? (int) $row['template_id'] : null,
            'status'       => (string) $row['status'],
            'opened_by'    => $row['opened_by'] !== null ? (int) $row['opened_by'] : null,
            'opened_at'    => $row['opened_at'],
            'closed_by'    => $row['closed_by'] !== null ? (int) $row['closed_by'] : null,
            'closed_at'    => $row['closed_at'],
        ];
    }

    private function normalizeSince(?string $since): ?string
    {
        if ($since === null || trim($since) === '') {
            return null;
        }

        try {
            $moment = new DateTimeImmutable(trim($since));
        } catch (\Exception $e) {
            throw new ApiException('پارامتر زمان since نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
