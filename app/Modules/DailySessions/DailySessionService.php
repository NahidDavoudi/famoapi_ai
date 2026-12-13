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

        // Active students in this daily session + computed report_card_ready
        $stStmt = $db->prepare(
            'SELECT dss.id, dss.student_id, dss.source, dss.added_by,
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
              ORDER BY s.name ASC, dss.student_id ASC'
        );
        $stStmt->execute([
            'exam_date_res' => $sessionDate,
            'exam_date_inc' => $sessionDate,
            'dsid'          => $dailySessionId,
        ]);

        $students = [];
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hasResults = (int) ($row['has_exam_results'] ?? 0) === 1;
            $hasIncomplete = (int) ($row['has_incomplete_exam'] ?? 0) === 1;
            $students[] = [
                'id'                => (int) $row['id'],
                'student_id'        => (int) $row['student_id'],
                'name'              => $row['name'],
                'grade'             => $row['grade'] !== null ? (int) $row['grade'] : null,
                'field'             => $row['field'],
                'source'            => (string) $row['source'],
                'added_by'          => $row['added_by'] !== null ? (int) $row['added_by'] : null,
                'report_card_ready' => $hasResults && !$hasIncomplete,
            ];
        }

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
        foreach ($clStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $classrooms[] = [
                'id'             => (int) $row['id'],
                'field'          => (string) $row['field'],
                'classroom_id'   => (int) $row['classroom_id'],
                'sort_order'     => (int) $row['sort_order'],
                'classroom_name' => $row['classroom_name'],
                'instructor_id'  => $row['instructor_id'] !== null ? (int) $row['instructor_id'] : null,
                'teacher_name'   => (string) ($row['teacher_name'] ?? ''),
                'teacher_status' => $row['teacher_status'],
            ];
        }

        // Referrals (incremental by updated_at when ?since= is provided — captures closed/cancelled/completed/no_show too)
        $refSql = 'SELECT r.id, r.daily_session_id, r.student_id, r.classroom_id, r.status,
                          r.referred_by, r.referred_at, r.tutoring_session_id,
                          r.cancelled_by, r.cancelled_at, r.no_show_at, r.updated_at,
                          s.name AS student_name, s.grade AS student_grade, s.field AS student_field,
                          c.name AS classroom_name, c.instructor_id,
                          ts.entered_at, ts.ended_at, ts.needs_review
                     FROM remedial_referrals r
                     LEFT JOIN students s ON s.id = r.student_id
                     LEFT JOIN tutoring_classrooms c ON c.id = r.classroom_id
                     LEFT JOIN tutoring_sessions ts ON ts.id = r.tutoring_session_id
                    WHERE r.daily_session_id = :dsid';
        $refParams = ['dsid' => $dailySessionId];
        if ($sinceUtc !== null) {
            $refSql .= ' AND r.updated_at >= :since';
            $refParams['since'] = $sinceUtc;
        }
        $refSql .= ' ORDER BY r.updated_at ASC, r.id ASC';

        $refStmt = $db->prepare($refSql);
        $refStmt->execute($refParams);
        $referrals = [];
        foreach ($refStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $referrals[] = [
                'id'                  => (int) $r['id'],
                'daily_session_id'    => (int) $r['daily_session_id'],
                'student_id'          => (int) $r['student_id'],
                'student_name'        => $r['student_name'],
                'student_grade'       => $r['student_grade'] !== null ? (int) $r['student_grade'] : null,
                'student_field'       => $r['student_field'],
                'classroom_id'        => (int) $r['classroom_id'],
                'classroom_name'      => $r['classroom_name'],
                'instructor_id'       => $r['instructor_id'] !== null ? (int) $r['instructor_id'] : null,
                'status'              => (string) $r['status'],
                'referred_by'         => $r['referred_by'] !== null ? (int) $r['referred_by'] : null,
                'referred_at'         => $r['referred_at'],
                'tutoring_session_id' => $r['tutoring_session_id'] !== null ? (int) $r['tutoring_session_id'] : null,
                'entered_at'          => $r['entered_at'],
                'ended_at'            => $r['ended_at'],
                'needs_review'        => $r['needs_review'] !== null ? (bool) $r['needs_review'] : false,
                'cancelled_by'        => $r['cancelled_by'] !== null ? (int) $r['cancelled_by'] : null,
                'cancelled_at'        => $r['cancelled_at'],
                'no_show_at'          => $r['no_show_at'],
                'updated_at'          => $r['updated_at'],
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
                        SET removed_at = NULL, removed_by = NULL, source = 'manual', added_by = :added_by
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
            'entry'   => [
                'id'               => $entryId,
                'daily_session_id' => $dailySessionId,
                'student_id'       => $studentId,
                'name'             => $student['name'],
                'grade'            => $student['grade'] !== null ? (int) $student['grade'] : null,
                'field'            => $student['field'],
                'source'           => 'manual',
                'added_by'         => $actorUserId > 0 ? $actorUserId : null,
            ],
        ];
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

            // 4. Mark daily session closed with real actor user_id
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
