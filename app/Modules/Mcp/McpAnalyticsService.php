<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\Pagination;
use App\Modules\Bot\IranDay;
use App\Modules\Exams\QuestionAnalyticsService;
use App\Modules\Exams\StandardLessonCatalog;
use App\Modules\Students\StudentService;
use PDO;

/**
 * Read-only, PII-safe analytics service backing /api/v1/mcp/*.
 *
 * Every query uses explicit column allowlists (never SELECT * on tables that
 * store phone numbers, national IDs, chat IDs, IP addresses, or SMS bodies)
 * and enforces bounded pagination (max 100 rows) and date ranges (max 400 days).
 * Jalali conversions always use IranDay::toJalali().
 */
final class McpAnalyticsService
{
    public const MAX_PER_PAGE = 100;
    public const DEFAULT_PER_PAGE = 50;
    public const DEFAULT_WINDOW_DAYS = 90;
    public const MAX_WINDOW_DAYS = 400;

    private ?PDO $db;
    private StandardLessonCatalog $catalog;
    private ?McpActorContext $actor = null;

    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    public function __construct(?PDO $db = null, ?StandardLessonCatalog $catalog = null, ?McpActorContext $actor = null)
    {
        $this->db = $db;
        $this->catalog = $catalog ?? new StandardLessonCatalog();
        $this->actor = $actor;
    }

    public function setActor(?McpActorContext $actor): self
    {
        $this->actor = $actor;
        return $this;
    }

    private function canAccessAdminOps(): bool
    {
        return $this->actor === null || $this->actor->canAccessAdminOps();
    }

    private function requireAdminOps(): void
    {
        if (!$this->canAccessAdminOps()) {
            throw new ApiException('دسترسی به این بخش فقط برای مدیر کل مجاز است', 403, 'FORBIDDEN');
        }
    }

    private function requireAppointmentsAccess(): void
    {
        if ($this->actor !== null && !$this->actor->canAccessAppointments()) {
            throw new ApiException('دسترسی به نوبت‌های مشاوره برای نقش شما مجاز نیست', 403, 'FORBIDDEN');
        }
    }

    private function isSupporter(): bool
    {
        return $this->actor !== null && $this->actor->isSupporter();
    }

    private function isStudent(): bool
    {
        return $this->actor !== null && $this->actor->isStudent();
    }

    private function isStudentScoped(): bool
    {
        return $this->actor !== null && $this->actor->allowedStudentIds !== null;
    }

    private function requireStaffAnalytics(): void
    {
        if ($this->actor !== null && !$this->actor->canAccessStaffAnalytics()) {
            throw new ApiException('دسترسی به این بخش برای نقش دانش‌آموز مجاز نیست', 403, 'FORBIDDEN');
        }
    }

    private function assertStudentAllowed(int $studentId): void
    {
        if ($this->actor !== null) {
            $this->actor->assertStudentAllowed($studentId);
        }
    }

    private function assertRequestedStudentAllowed(array $params): void
    {
        if ($this->actor !== null && isset($params['student_id']) && is_numeric($params['student_id'])) {
            $this->actor->assertStudentAllowed((int) $params['student_id']);
        }
    }

    /**
     * @param array<int, string> $where
     * @param array<string, mixed> $bind
     */
    private function applyStudentScope(array &$where, array &$bind, string $column, string $prefix = 'scope_sid'): void
    {
        if ($this->actor === null || $this->actor->allowedStudentIds === null) {
            return;
        }
        [$sql, $scopeBind] = $this->actor->sqlInClause($column, $prefix);
        $where[] = $sql;
        foreach ($scopeBind as $k => $v) {
            $bind[$k] = $v;
        }
    }

    private function assertExamSessionAllowed(int $examSessionId): void
    {
        if ($this->actor === null || $this->actor->allowedStudentIds === null) {
            return;
        }
        if (!$this->tableExists('exam_sessions')) {
            return;
        }
        $stmt = $this->db()->prepare('SELECT student_id FROM exam_sessions WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $examSessionId]);
        $studentId = $stmt->fetchColumn();
        if ($studentId !== false) {
            $this->assertStudentAllowed((int) $studentId);
        }
    }

    private function assertShelfAllowed(int $shelfId): void
    {
        if ($this->actor === null || $this->actor->allowedStudentIds === null) {
            return;
        }
        if ($this->actor->allowedStudentIds === []) {
            throw new ApiException('دسترسی به این شلف برای شما مجاز نیست', 403, 'FORBIDDEN');
        }

        $db = $this->db();
        if ($this->tableExists('exam_sessions')) {
            [$sql, $bind] = $this->actor->sqlInClause('student_id', 'sh_es_sid');
            $bind['sh_id'] = $shelfId;
            $stmt = $db->prepare("SELECT 1 FROM exam_sessions WHERE shelf_id = :sh_id AND {$sql} LIMIT 1");
            $stmt->execute($bind);
            if ($stmt->fetchColumn() !== false) {
                return;
            }
        }
        if ($this->tableExists('student_shelves')) {
            [$sql, $bind] = $this->actor->sqlInClause('student_id', 'sh_ss_sid');
            $bind['sh_id'] = $shelfId;
            $stmt = $db->prepare("SELECT 1 FROM student_shelves WHERE shelf_id = :sh_id AND {$sql} LIMIT 1");
            $stmt->execute($bind);
            if ($stmt->fetchColumn() !== false) {
                return;
            }
        }

        throw new ApiException('دسترسی به این شلف برای شما مجاز نیست', 403, 'FORBIDDEN');
    }

    private function db(): PDO
    {
        return $this->db ?? Database::getConnection();
    }

    private function isSqlite(): bool
    {
        return strtolower((string) $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }

    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }

        try {
            $db = $this->db();
            if ($this->isSqlite()) {
                $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1");
                $stmt->execute(['t' => $table]);
                $exists = $stmt->fetchColumn() !== false;
            } else {
                $stmt = $db->prepare(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1'
                );
                $stmt->execute(['t' => $table]);
                $exists = $stmt->fetchColumn() !== false;
            }
        } catch (\Throwable) {
            $exists = false;
        }

        $this->tableExistsCache[$table] = $exists;
        return $exists;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(?string $from, ?string $to, int $defaultDays = self::DEFAULT_WINDOW_DAYS): array
    {
        $today = IranDay::today();
        $resolvedTo = $this->validateDate($to, 'to') ?? $today;
        $resolvedFrom = $this->validateDate($from, 'from') ?? IranDay::addDays($resolvedTo, -($defaultDays - 1));

        if ($resolvedFrom > $resolvedTo) {
            [$resolvedFrom, $resolvedTo] = [$resolvedTo, $resolvedFrom];
        }

        $span = (int) round((strtotime($resolvedTo) - strtotime($resolvedFrom)) / 86400) + 1;
        if ($span > self::MAX_WINDOW_DAYS) {
            throw new ApiException('بازهٔ زمانی مجاز حداکثر ۴۰۰ روز است', 422, 'VALIDATION_ERROR');
        }

        return [$resolvedFrom, $resolvedTo];
    }

    private function validateDate(?string $date, string $field): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }
        $trimmed = trim($date);
        if (!IranDay::isValidDate($trimmed)) {
            throw new ApiException("فرمت تاریخ {$field} نامعتبر است (YYYY-MM-DD)", 422, 'VALIDATION_ERROR');
        }
        return $trimmed;
    }

    /**
     * @return array{0: int, 1: int, 2: int} page, per_page, offset
     */
    private function resolvePaging(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = (int) ($params['per_page'] ?? $params['perPage'] ?? self::DEFAULT_PER_PAGE);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        return [$page, $perPage, ($page - 1) * $perPage];
    }

    private function jalali(?string $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }
        $day = substr($date, 0, 10);
        if (!IranDay::isValidDate($day)) {
            return null;
        }
        return IranDay::jalali($day);
    }

    /**
     * Compute Konkur-style percentage using negative marking (3*correct - wrong) / (3*total_q).
     */
    private function computeKonkurPercentage(int $correct, int $wrong, int $totalQ): float
    {
        if ($totalQ <= 0) {
            return 0.0;
        }
        return round((((3 * $correct) - $wrong) * 100.0) / (3.0 * $totalQ), 2);
    }

    /**
     * @return array{accuracy: float|null, attempt_rate: float|null, negative_penalty: float|null}
     */
    private function computeRates(int $correct, int $wrong, int $skipped, int $totalQ): array
    {
        $effectiveTotal = $totalQ > 0 ? $totalQ : ($correct + $wrong + $skipped);
        $attempted = $correct + $wrong;
        return [
            'accuracy'         => $attempted > 0 ? round(($correct / $attempted) * 100, 1) : null,
            'attempt_rate'     => $effectiveTotal > 0 ? round(($attempted / $effectiveTotal) * 100, 1) : null,
            'negative_penalty' => $effectiveTotal > 0 ? round(($wrong / ($effectiveTotal * 3)) * 100, 1) : null,
        ];
    }

    private function canonicalLesson(?string $raw, ?string $studentField = null): string
    {
        $trimmed = trim((string) ($raw ?? ''));
        if ($trimmed === '') {
            return 'سایر';
        }
        $resolved = $this->catalog->resolveQuestionLesson(['lesson' => $trimmed], null, $trimmed, $studentField);
        return $resolved['canonical_lesson'] ?? $trimmed;
    }

    // ------------------------------------------------------------------ Health

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $dbConnected = false;
        try {
            $dbConnected = $this->db()->query('SELECT 1') !== false;
        } catch (\Throwable) {
            $dbConnected = false;
        }

        $today = IranDay::today();
        return [
            'status'       => $dbConnected ? 'healthy' : 'unhealthy',
            'database'     => ['connected' => $dbConnected],
            'read_only'    => true,
            'today_tehran' => $today,
            'today_jalali' => IranDay::jalali($today),
            'version'      => '1.0.0',
        ];
    }

    /**
     * Minimal account status check used by famo-mcp to immediately revoke OAuth
     * tokens when a user is deactivated or their role changes.
     *
     * @return array{id: int, role: string, is_active: bool}
     */
    public function adminStatus(int $userId): array
    {
        if ($userId <= 0 || !$this->tableExists('users')) {
            throw new ApiException('کاربر یافت نشد', 404, 'NOT_FOUND');
        }

        $stmt = $this->db()->prepare(
            'SELECT id, role, is_active FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ApiException('کاربر یافت نشد', 404, 'NOT_FOUND');
        }

        $role = strtolower(trim((string) ($row['role'] ?? '')));
        $isActive = ((int) ($row['is_active'] ?? 0)) === 1;
        if ($isActive && $role === McpActorContext::ROLE_STUDENT) {
            $linkStmt = $this->db()->prepare('SELECT linked_id FROM users WHERE id = :id LIMIT 1');
            $linkStmt->execute(['id' => $userId]);
            $linkedRaw = $linkStmt->fetchColumn();
            $linkedId = is_numeric($linkedRaw) ? (int) $linkedRaw : 0;
            if ($linkedId <= 0) {
                $isActive = false;
            } elseif ($this->tableExists('students')) {
                $stStmt = $this->db()->prepare('SELECT is_active FROM students WHERE id = :id LIMIT 1');
                $stStmt->execute(['id' => $linkedId]);
                $stActive = $stStmt->fetchColumn();
                $isActive = $stActive !== false && ((int) $stActive) === 1;
            }
        }

        return [
            'id'        => (int) $row['id'],
            'role'      => $role,
            'is_active' => $isActive,
        ];
    }

    /**
     * Minimal PII-safe identity of the current MCP actor (especially helpful for students
     * to discover their own `students.id` without calling staff-only `/students`).
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        if ($this->actor === null) {
            return ['user_id' => null, 'role' => McpActorContext::ROLE_ADMIN];
        }

        $out = [
            'user_id'      => $this->actor->userId,
            'role'         => $this->actor->role,
            'supporter_id' => $this->actor->supporterId,
            'student_id'   => $this->actor->studentId,
            'name'         => null,
            'grade'        => null,
            'field'        => null,
        ];

        if ($this->actor->isStudent() && $this->actor->studentId !== null && $this->tableExists('students')) {
            $stmt = $this->db()->prepare(
                'SELECT name, grade, field FROM students WHERE id = :id LIMIT 1'
            );
            $stmt->execute(['id' => $this->actor->studentId]);
            $student = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($student) {
                $out['name'] = (string) $student['name'];
                $out['grade'] = (int) $student['grade'];
                $out['field'] = $student['field'] !== null ? (string) $student['field'] : null;
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- Overview

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function overview(array $params = []): array
    {
        $this->requireStaffAnalytics();
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 30);
        $db = $this->db();

        $studentsByFieldGrade = [];
        $activeStudents = 0;
        $inactiveStudents = 0;
        if ($this->tableExists('students')) {
            $sWhere = ['1 = 1'];
            $sBind = [];
            $this->applyStudentScope($sWhere, $sBind, 'id', 'ov_st');
            $sWhereSql = implode(' AND ', $sWhere);

            $totStmt = $db->prepare(
                "SELECT SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_count,
                        SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS inactive_count
                   FROM students
                  WHERE {$sWhereSql}"
            );
            $totStmt->execute($sBind);
            $totalsRow = $totStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $activeStudents = (int) ($totalsRow['active_count'] ?? 0);
            $inactiveStudents = (int) ($totalsRow['inactive_count'] ?? 0);

            $fgWhere = ['is_active = 1'];
            $fgBind = [];
            $this->applyStudentScope($fgWhere, $fgBind, 'id', 'ov_fg');
            $fgWhereSql = implode(' AND ', $fgWhere);
            $stmt = $db->prepare(
                "SELECT COALESCE(field, \"نامشخص\") AS field, grade, COUNT(*) AS student_count
                   FROM students
                  WHERE {$fgWhereSql}
                  GROUP BY COALESCE(field, \"نامشخص\"), grade
                  ORDER BY grade ASC, field ASC"
            );
            $stmt->execute($fgBind);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $studentsByFieldGrade[] = [
                    'field'         => (string) $r['field'],
                    'grade'         => (int) $r['grade'],
                    'student_count' => (int) $r['student_count'],
                ];
            }
        }

        $examsSummary = [
            'rows_count'     => 0,
            'students_count' => 0,
            'exam_dates'     => 0,
            'avg_percentage' => null,
        ];
        if ($this->tableExists('exam_results')) {
            $eWhere = ['exam_date BETWEEN :from AND :to'];
            $eBind = ['from' => $from, 'to' => $to];
            $this->applyStudentScope($eWhere, $eBind, 'student_id', 'ov_ex');
            $stmt = $db->prepare(
                'SELECT COUNT(*) AS rows_count,
                        COUNT(DISTINCT student_id) AS students_count,
                        COUNT(DISTINCT exam_date) AS exam_dates,
                        ROUND(AVG(percentage), 2) AS avg_percentage
                   FROM exam_results
                  WHERE ' . implode(' AND ', $eWhere)
            );
            $stmt->execute($eBind);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $examsSummary = [
                'rows_count'     => (int) ($row['rows_count'] ?? 0),
                'students_count' => (int) ($row['students_count'] ?? 0),
                'exam_dates'     => (int) ($row['exam_dates'] ?? 0),
                'avg_percentage' => $row['avg_percentage'] !== null ? (float) $row['avg_percentage'] : null,
            ];
        }

        $remedialSummary = [
            'sessions_count' => 0,
            'total_referrals' => 0,
            'by_status'      => [],
        ];
        if ($this->tableExists('daily_sessions')) {
            if ($this->isSupporter()) {
                if ($this->tableExists('remedial_referrals')) {
                    $dsWhere = ['ds.session_date BETWEEN :from AND :to'];
                    $dsBind = ['from' => $from, 'to' => $to];
                    $this->applyStudentScope($dsWhere, $dsBind, 'rr.student_id', 'ov_ds');
                    $stmt = $db->prepare(
                        'SELECT COUNT(DISTINCT ds.id)
                           FROM daily_sessions ds
                           INNER JOIN remedial_referrals rr ON rr.daily_session_id = ds.id
                          WHERE ' . implode(' AND ', $dsWhere)
                    );
                    $stmt->execute($dsBind);
                    $remedialSummary['sessions_count'] = (int) $stmt->fetchColumn();
                }
            } else {
                $stmt = $db->prepare('SELECT COUNT(*) FROM daily_sessions WHERE session_date BETWEEN :from AND :to');
                $stmt->execute(['from' => $from, 'to' => $to]);
                $remedialSummary['sessions_count'] = (int) $stmt->fetchColumn();
            }
        }
        if ($this->tableExists('remedial_referrals') && $this->tableExists('daily_sessions')) {
            $rrWhere = ['ds.session_date BETWEEN :from AND :to'];
            $rrBind = ['from' => $from, 'to' => $to];
            $this->applyStudentScope($rrWhere, $rrBind, 'rr.student_id', 'ov_rr');
            $stmt = $db->prepare(
                'SELECT rr.status, COUNT(*) AS cnt
                   FROM remedial_referrals rr
                   INNER JOIN daily_sessions ds ON ds.id = rr.daily_session_id
                  WHERE ' . implode(' AND ', $rrWhere) . '
                  GROUP BY rr.status'
            );
            $stmt->execute($rrBind);
            $totalRef = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cnt = (int) $r['cnt'];
                $remedialSummary['by_status'][(string) $r['status']] = $cnt;
                $totalRef += $cnt;
            }
            $remedialSummary['total_referrals'] = $totalRef;
        }

        $tuitionSnapshot = null;
        if ($this->canAccessAdminOps() && $this->tableExists('tuition_terms') && $this->tableExists('tuition_payments')) {
            $tuitionSnapshot = $this->tuitionSummary(['from' => $from, 'to' => $to]);
        }

        return [
            'period' => [
                'from'        => $from,
                'from_jalali' => $this->jalali($from),
                'to'          => $to,
                'to_jalali'   => $this->jalali($to),
            ],
            'students' => [
                'active'         => $activeStudents,
                'inactive'       => $inactiveStudents,
                'by_field_grade' => $studentsByFieldGrade,
            ],
            'exams'    => $examsSummary,
            'remedial' => $remedialSummary,
            'tuition'  => $tuitionSnapshot,
        ];
    }

    // ---------------------------------------------------------------- Students

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function listStudents(array $params = []): array
    {
        $this->requireStaffAnalytics();
        if (!$this->tableExists('students')) {
            return ['data' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $db = $this->db();

        $where = ['1 = 1'];
        $bind = [];
        $this->applyStudentScope($where, $bind, 's.id', 'ls_s');

        if (isset($params['search']) && is_string($params['search']) && trim($params['search']) !== '') {
            $where[] = 's.name LIKE :search';
            $bind['search'] = '%' . trim($params['search']) . '%';
        }
        if (isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
            $where[] = 's.field = :field';
            $bind['field'] = trim($params['field']);
        }
        if (isset($params['grade']) && $params['grade'] !== '' && is_numeric($params['grade'])) {
            $where[] = 's.grade = :grade';
            $bind['grade'] = (int) $params['grade'];
        }
        if (isset($params['is_active']) && $params['is_active'] !== '' && $params['is_active'] !== null) {
            $activeVal = filter_var($params['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($activeVal === null) {
                $activeVal = ((int) $params['is_active']) === 1;
            }
            $where[] = 's.is_active = :is_active';
            $bind['is_active'] = $activeVal ? 1 : 0;
        }
        if (isset($params['supporter_id']) && is_numeric($params['supporter_id'])) {
            $reqSupporterId = (int) $params['supporter_id'];
            if ($this->isSupporter() && $reqSupporterId !== (int) ($this->actor?->supporterId ?? 0)) {
                throw new ApiException('دسترسی به دانش‌آموزان پشتیبان دیگر مجاز نیست', 403, 'FORBIDDEN');
            }
            $where[] = 'COALESCE(ssa.supporter_id, s.supporter_id) = :supporter_id';
            $bind['supporter_id'] = $reqSupporterId;
        }

        $whereSql = implode(' AND ', $where);
        $hasAssignments = $this->tableExists('student_supporter_assignments');
        $hasSupporters = $this->tableExists('supporters');

        $joinSql = '';
        $supporterSelect = 'NULL AS supporter_id, NULL AS supporter_name';
        if ($hasAssignments && $hasSupporters) {
            $joinSql = 'LEFT JOIN student_supporter_assignments ssa ON ssa.student_id = s.id AND ssa.is_active = 1
                        LEFT JOIN supporters sp ON sp.id = COALESCE(ssa.supporter_id, s.supporter_id)';
            $supporterSelect = 'COALESCE(ssa.supporter_id, s.supporter_id) AS supporter_id, sp.name AS supporter_name';
        } elseif ($hasSupporters) {
            $joinSql = 'LEFT JOIN supporters sp ON sp.id = s.supporter_id';
            $supporterSelect = 's.supporter_id AS supporter_id, sp.name AS supporter_name';
        }

        $countStmt = $db->prepare("SELECT COUNT(*) FROM students s {$joinSql} WHERE {$whereSql}");
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT s.id, s.name, s.grade, s.field, s.is_active, s.created_at, {$supporterSelect}
                  FROM students s
                  {$joinSql}
                 WHERE {$whereSql}
                 ORDER BY s.is_active DESC, s.name ASC, s.id ASC
                 LIMIT :limit OFFSET :offset";
        $stmt = $db->prepare($sql);
        foreach ($bind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'id'                 => (int) $row['id'],
                'name'               => (string) $row['name'],
                'grade'              => (int) $row['grade'],
                'field'              => $row['field'] !== null ? (string) $row['field'] : null,
                'is_active'          => ((int) ($row['is_active'] ?? 0)) === 1,
                'supporter_id'       => $row['supporter_id'] !== null && $row['supporter_id'] !== '' ? (int) $row['supporter_id'] : null,
                'supporter_name'     => $row['supporter_name'] !== null ? (string) $row['supporter_name'] : null,
                'created_at'         => $row['created_at'] ?? null,
                'created_at_jalali'  => $this->jalali(isset($row['created_at']) ? (string) $row['created_at'] : null),
            ];
        }

        return [
            'data'       => $items,
            'pagination' => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function studentProfile(int $studentId, array $params = []): array
    {
        $this->assertStudentAllowed($studentId);
        if (!$this->tableExists('students')) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 180);
        $subjectFilter = isset($params['subject']) && is_string($params['subject']) ? trim($params['subject']) : null;

        $db = $this->db();
        $stmt = $db->prepare(
            'SELECT id, name, grade, field, is_active, created_at FROM students WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $studentId]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$student) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        $examTrend = null;
        if ($this->tableExists('exam_results')) {
            // Reuse canonical StudentService exam trend logic when available on MySQL;
            // it selects only student_id/exam_date/subject/chapter/total_q/correct/wrong/skipped/percentage.
            if ($this->db === null) {
                $examTrend = (new StudentService())->getAnalyticsExamTrend($studentId, $subjectFilter, $from, $to);
            } else {
                $examTrend = $this->buildExamTrendDirect($studentId, $student, $subjectFilter, $from, $to);
            }
        }

        $notebook = null;
        if ($this->tableExists('student_notebook_progress') || $this->tableExists('student_notebook_quizzes')) {
            $notebook = $this->notebookAnalytics([
                'student_id' => $studentId,
                'from'       => $from,
                'to'         => $to,
            ]);
        }

        $remedial = ['total' => 0, 'by_status' => [], 'recent' => []];
        if ($this->tableExists('remedial_referrals')) {
            $remedialData = $this->referrals([
                'student_id' => $studentId,
                'from'       => $from,
                'to'         => $to,
                'per_page'   => 10,
            ]);
            $remedial['recent'] = $remedialData['data'];
            $remedial['total'] = (int) ($remedialData['pagination']['total'] ?? 0);
            $byStatus = $db->prepare(
                'SELECT status, COUNT(*) AS cnt FROM remedial_referrals WHERE student_id = :sid GROUP BY status'
            );
            $byStatus->execute(['sid' => $studentId]);
            foreach ($byStatus->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $remedial['by_status'][(string) $r['status']] = (int) $r['cnt'];
            }
        }

        $attendance = null;
        if ($this->tableExists('daily_attendance')) {
            $attStmt = $db->prepare(
                'SELECT status, COUNT(*) AS cnt
                   FROM daily_attendance
                  WHERE student_id = :sid
                    AND attendance_date BETWEEN :from AND :to
                    AND removed_at IS NULL
                  GROUP BY status'
            );
            $attStmt->execute(['sid' => $studentId, 'from' => $from, 'to' => $to]);
            $attendance = ['present' => 0, 'absent' => 0, 'excused' => 0];
            foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $attendance[(string) $r['status']] = (int) $r['cnt'];
            }
        }

        $tuition = null;
        if ($this->canAccessAdminOps() && $this->tableExists('tuition_terms') && $this->tableExists('tuition_payments')) {
            $tStmt = $db->prepare(
                "SELECT COUNT(*) AS term_count,
                        COALESCE(SUM(t.amount), 0) AS total_amount,
                        COALESCE(SUM(COALESCE(tp.paid, 0)), 0) AS total_paid
                   FROM tuition_terms t
                   INNER JOIN subscriptions sub ON sub.id = t.subscription_id
                   LEFT JOIN (SELECT term_id, SUM(amount) AS paid FROM tuition_payments GROUP BY term_id) tp ON tp.term_id = t.id
                  WHERE sub.student_id = :sid AND t.status <> 'cancelled'"
            );
            $tStmt->execute(['sid' => $studentId]);
            $tr = $tStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $amount = (int) ($tr['total_amount'] ?? 0);
            $paid = (int) ($tr['total_paid'] ?? 0);
            $tuition = [
                'term_count'   => (int) ($tr['term_count'] ?? 0),
                'total_amount' => $amount,
                'total_paid'   => $paid,
                'remaining'    => $amount - $paid,
            ];
        }

        $difficultyProfile = null;
        if ($this->tableExists('exam_answer_sheets') && $this->tableExists('exam_sessions') && $this->tableExists('lernito_questions')) {
            $diffData = $this->difficultyAnalytics([
                'student_id' => $studentId,
                'from'       => $from,
                'to'         => $to,
            ]);
            if (($diffData['quality_summary']['sheets_count'] ?? 0) > 0) {
                $difficultyProfile = [
                    'buckets'         => $diffData['buckets'],
                    'diagnostic'      => $diffData['diagnostic'],
                    'quality_summary' => $diffData['quality_summary'],
                ];
            }
        }

        return [
            'student' => [
                'id'                => (int) $student['id'],
                'name'              => (string) $student['name'],
                'grade'             => (int) $student['grade'],
                'field'             => $student['field'] !== null ? (string) $student['field'] : null,
                'is_active'         => ((int) ($student['is_active'] ?? 0)) === 1,
                'created_at_jalali' => $this->jalali(isset($student['created_at']) ? (string) $student['created_at'] : null),
            ],
            'period' => [
                'from'        => $from,
                'from_jalali' => $this->jalali($from),
                'to'          => $to,
                'to_jalali'   => $this->jalali($to),
            ],
            'exam_trend'         => $examTrend,
            'difficulty_profile' => $difficultyProfile,
            'notebook'           => $notebook,
            'remedial'           => $remedial,
            'attendance'         => $attendance,
            'tuition'            => $tuition,
        ];
    }

    /**
     * Fallback exam-trend builder for injected PDO connections (unit tests).
     *
     * @param array<string, mixed> $student
     * @return array<string, mixed>
     */
    private function buildExamTrendDirect(int $studentId, array $student, ?string $subjectFilter, string $from, string $to): array
    {
        $stmt = $this->db()->prepare(
            'SELECT exam_date, subject, chapter, total_q, correct, wrong, skipped, percentage
               FROM exam_results
              WHERE student_id = :sid AND exam_date BETWEEN :from AND :to
              ORDER BY exam_date ASC, id ASC'
        );
        $stmt->execute(['sid' => $studentId, 'from' => $from, 'to' => $to]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $field = isset($student['field']) ? (string) $student['field'] : null;
        $byDate = [];
        $bySubject = [];
        foreach ($rows as $row) {
            $date = (string) $row['exam_date'];
            $canon = $this->canonicalLesson((string) ($row['subject'] ?? ''), $field);
            if ($subjectFilter !== null && $subjectFilter !== '' && $canon !== $this->canonicalLesson($subjectFilter, $field)) {
                continue;
            }
            $totalQ = (int) ($row['total_q'] ?? 0);
            $correct = (int) ($row['correct'] ?? 0);
            $wrong = (int) ($row['wrong'] ?? 0);
            $skipped = (int) ($row['skipped'] ?? 0);
            $pct = $row['percentage'] !== null ? (float) $row['percentage'] : $this->computeKonkurPercentage($correct, $wrong, $totalQ);

            $byDate[$date][] = $pct;
            $bySubject[$canon]['pcts'][] = $pct;
            $bySubject[$canon]['total_q'] = ($bySubject[$canon]['total_q'] ?? 0) + $totalQ;
            $bySubject[$canon]['correct'] = ($bySubject[$canon]['correct'] ?? 0) + $correct;
            $bySubject[$canon]['wrong'] = ($bySubject[$canon]['wrong'] ?? 0) + $wrong;
            $bySubject[$canon]['skipped'] = ($bySubject[$canon]['skipped'] ?? 0) + $skipped;
        }

        ksort($byDate);
        $overall = [];
        foreach ($byDate as $date => $pcts) {
            $overall[] = [
                'exam_date'      => $date,
                'jalali_date'    => $this->jalali($date),
                'avg_percentage' => round(array_sum($pcts) / count($pcts), 2),
                'subject_count'  => count($pcts),
            ];
        }

        $subjectsSummary = [];
        foreach ($bySubject as $subject => $agg) {
            $rates = $this->computeRates($agg['correct'], $agg['wrong'], $agg['skipped'], $agg['total_q']);
            $subjectsSummary[] = [
                'subject'          => $subject,
                'exam_count'       => count($agg['pcts']),
                'avg_percentage'   => round(array_sum($agg['pcts']) / count($agg['pcts']), 2),
                'accuracy'         => $rates['accuracy'],
                'attempt_rate'     => $rates['attempt_rate'],
                'negative_penalty' => $rates['negative_penalty'],
            ];
        }

        return [
            'overall_trend'    => $overall,
            'subjects_summary' => $subjectsSummary,
        ];
    }

    // ------------------------------------------------------------------ Exams

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function examResults(array $params = []): array
    {
        if (!$this->tableExists('exam_results') || !$this->tableExists('students')) {
            return ['data' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $this->assertRequestedStudentAllowed($params);
        $db = $this->db();

        $where = ['er.exam_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        $this->applyStudentScope($where, $bind, 'er.student_id', 'er_s');

        if (isset($params['student_id']) && is_numeric($params['student_id'])) {
            $where[] = 'er.student_id = :student_id';
            $bind['student_id'] = (int) $params['student_id'];
        }
        if (isset($params['grade']) && is_numeric($params['grade'])) {
            $where[] = 's.grade = :grade';
            $bind['grade'] = (int) $params['grade'];
        }
        if (isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
            $where[] = 's.field = :field';
            $bind['field'] = trim($params['field']);
        }
        if (isset($params['subject']) && is_string($params['subject']) && trim($params['subject']) !== '') {
            $where[] = 'er.subject LIKE :subject';
            $bind['subject'] = '%' . trim($params['subject']) . '%';
        }
        if (isset($params['source']) && is_string($params['source']) && trim($params['source']) !== '') {
            $src = strtolower(trim($params['source']));
            if (!in_array($src, ['manual', 'electronic'], true)) {
                throw new ApiException('مقدار source باید manual یا electronic باشد', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'er.result_source = :source';
            $bind['source'] = $src;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $db->prepare(
            "SELECT COUNT(*) FROM exam_results er INNER JOIN students s ON s.id = er.student_id WHERE {$whereSql}"
        );
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT er.id, er.student_id, s.name AS student_name, s.grade, s.field,
                    er.exam_session_id, er.exam_date, er.subject, er.chapter,
                    er.total_q, er.correct, er.wrong, er.skipped, er.result_source, er.percentage
               FROM exam_results er
               INNER JOIN students s ON s.id = er.student_id
              WHERE {$whereSql}
              ORDER BY er.exam_date DESC, er.id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $totalQ = (int) ($r['total_q'] ?? 0);
            $correct = (int) ($r['correct'] ?? 0);
            $wrong = (int) ($r['wrong'] ?? 0);
            $skipped = (int) ($r['skipped'] ?? 0);
            $rates = $this->computeRates($correct, $wrong, $skipped, $totalQ);
            $items[] = [
                'id'                => (int) $r['id'],
                'student_id'        => (int) $r['student_id'],
                'student_name'      => (string) $r['student_name'],
                'grade'             => (int) $r['grade'],
                'field'             => $r['field'] !== null ? (string) $r['field'] : null,
                'exam_session_id'   => $r['exam_session_id'] !== null ? (int) $r['exam_session_id'] : null,
                'exam_date'         => (string) $r['exam_date'],
                'exam_date_jalali'  => $this->jalali((string) $r['exam_date']),
                'subject'           => (string) $r['subject'],
                'canonical_subject' => $this->canonicalLesson((string) $r['subject'], $r['field'] !== null ? (string) $r['field'] : null),
                'chapter'           => $r['chapter'] !== null ? (string) $r['chapter'] : null,
                'total_q'           => $totalQ,
                'correct'           => $correct,
                'wrong'             => $wrong,
                'skipped'           => $skipped,
                'percentage'        => $r['percentage'] !== null ? (float) $r['percentage'] : $this->computeKonkurPercentage($correct, $wrong, $totalQ),
                'accuracy'          => $rates['accuracy'],
                'attempt_rate'      => $rates['attempt_rate'],
                'negative_penalty'  => $rates['negative_penalty'],
                'result_source'     => (string) ($r['result_source'] ?? 'manual'),
            ];
        }

        return [
            'data'       => $items,
            'pagination' => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function examSubjectAnalytics(array $params = []): array
    {
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        if (!$this->tableExists('exam_results') || !$this->tableExists('students')) {
            return ['from' => $from, 'to' => $to, 'subjects' => [], 'topics' => []];
        }

        $this->assertRequestedStudentAllowed($params);
        $db = $this->db();
        $where = ['er.exam_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        $this->applyStudentScope($where, $bind, 'er.student_id', 'esa_s');

        if (isset($params['student_id']) && is_numeric($params['student_id'])) {
            $where[] = 'er.student_id = :student_id';
            $bind['student_id'] = (int) $params['student_id'];
        }
        if (isset($params['grade']) && is_numeric($params['grade'])) {
            $where[] = 's.grade = :grade';
            $bind['grade'] = (int) $params['grade'];
        }
        if (isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
            $where[] = 's.field = :field';
            $bind['field'] = trim($params['field']);
        }
        $whereSql = implode(' AND ', $where);

        $stmt = $db->prepare(
            "SELECT er.subject, s.field, er.student_id, er.total_q, er.correct, er.wrong, er.skipped, er.percentage
               FROM exam_results er
               INNER JOIN students s ON s.id = er.student_id
              WHERE {$whereSql}"
        );
        $stmt->execute($bind);

        $buckets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $canon = $this->canonicalLesson((string) ($r['subject'] ?? ''), $r['field'] !== null ? (string) $r['field'] : null);
            if (!isset($buckets[$canon])) {
                $buckets[$canon] = [
                    'subject'     => $canon,
                    'rows'        => 0,
                    'students'    => [],
                    'total_q'     => 0,
                    'correct'     => 0,
                    'wrong'       => 0,
                    'skipped'     => 0,
                    'pct_sum'     => 0.0,
                    'pct_w_sum'   => 0.0,
                    'weight_sum'  => 0,
                ];
            }
            $totalQ = (int) ($r['total_q'] ?? 0);
            $correct = (int) ($r['correct'] ?? 0);
            $wrong = (int) ($r['wrong'] ?? 0);
            $skipped = (int) ($r['skipped'] ?? 0);
            $pct = $r['percentage'] !== null ? (float) $r['percentage'] : $this->computeKonkurPercentage($correct, $wrong, $totalQ);

            $b =& $buckets[$canon];
            $b['rows']++;
            $b['students'][(int) $r['student_id']] = true;
            $b['total_q'] += $totalQ;
            $b['correct'] += $correct;
            $b['wrong'] += $wrong;
            $b['skipped'] += $skipped;
            $b['pct_sum'] += $pct;
            if ($totalQ > 0) {
                $b['weight_sum'] += $totalQ;
                $b['pct_w_sum'] += $pct * $totalQ;
            }
            unset($b);
        }

        $subjects = [];
        foreach ($buckets as $b) {
            $rates = $this->computeRates($b['correct'], $b['wrong'], $b['skipped'], $b['total_q']);
            $weightedAvg = $b['weight_sum'] > 0
                ? round($b['pct_w_sum'] / $b['weight_sum'], 2)
                : round($b['pct_sum'] / max(1, $b['rows']), 2);
            $subjects[] = [
                'subject'          => $b['subject'],
                'exam_rows'        => $b['rows'],
                'students_count'   => count($b['students']),
                'avg_percentage'   => $weightedAvg,
                'total_q'          => $b['total_q'],
                'correct'          => $b['correct'],
                'wrong'            => $b['wrong'],
                'skipped'          => $b['skipped'],
                'accuracy'         => $rates['accuracy'],
                'attempt_rate'     => $rates['attempt_rate'],
                'negative_penalty' => $rates['negative_penalty'],
            ];
        }
        usort($subjects, static fn (array $a, array $b): int => $a['avg_percentage'] <=> $b['avg_percentage']);

        $topics = [];
        if ($this->tableExists('exam_result_topics') && $this->tableExists('curriculum_nodes')) {
            $topicLimit = max(5, min(50, (int) ($params['limit'] ?? 25)));
            $tStmt = $db->prepare(
                "SELECT cn.id AS topic_id, cn.label AS topic_label, cn.full_path,
                        COUNT(DISTINCT er.student_id) AS students_count,
                        COUNT(*) AS exam_rows,
                        ROUND(AVG(er.percentage), 2) AS avg_percentage,
                        SUM(er.correct) AS correct,
                        SUM(er.wrong) AS wrong,
                        SUM(er.skipped) AS skipped,
                        SUM(er.total_q) AS total_q
                   FROM exam_result_topics ert
                   INNER JOIN exam_results er ON er.id = ert.exam_result_id
                   INNER JOIN students s ON s.id = er.student_id
                   INNER JOIN curriculum_nodes cn ON cn.id = ert.topic_id
                  WHERE {$whereSql}
                  GROUP BY cn.id, cn.label, cn.full_path
                  ORDER BY avg_percentage ASC, exam_rows DESC
                  LIMIT :limit"
            );
            foreach ($bind as $k => $v) {
                $tStmt->bindValue(':' . $k, $v);
            }
            $tStmt->bindValue(':limit', $topicLimit, PDO::PARAM_INT);
            $tStmt->execute();
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $rates = $this->computeRates((int) $tr['correct'], (int) $tr['wrong'], (int) $tr['skipped'], (int) $tr['total_q']);
                $topics[] = [
                    'topic_id'       => (int) $tr['topic_id'],
                    'topic_label'    => (string) $tr['topic_label'],
                    'full_path'      => $tr['full_path'] !== null ? (string) $tr['full_path'] : null,
                    'students_count' => (int) $tr['students_count'],
                    'exam_rows'      => (int) $tr['exam_rows'],
                    'avg_percentage' => (float) $tr['avg_percentage'],
                    'total_q'        => (int) $tr['total_q'],
                    'correct'        => (int) $tr['correct'],
                    'wrong'          => (int) $tr['wrong'],
                    'skipped'        => (int) $tr['skipped'],
                    'accuracy'       => $rates['accuracy'],
                    'attempt_rate'   => $rates['attempt_rate'],
                ];
            }
        }

        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
            'subjects'    => $subjects,
            'weak_topics' => $topics,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function examCohortAnalytics(array $params = []): array
    {
        $this->requireStaffAnalytics();
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 120);
        if (!$this->tableExists('exam_results') || !$this->tableExists('students')) {
            return ['from' => $from, 'to' => $to, 'granularity' => 'week', 'buckets' => []];
        }

        $granularity = strtolower(trim((string) ($params['granularity'] ?? 'week')));
        if (!in_array($granularity, ['week', 'month'], true)) {
            throw new ApiException('مقدار granularity باید week یا month باشد', 422, 'VALIDATION_ERROR');
        }

        $where = ['er.exam_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        $this->applyStudentScope($where, $bind, 'er.student_id', 'eca_s');
        if (isset($params['grade']) && is_numeric($params['grade'])) {
            $where[] = 's.grade = :grade';
            $bind['grade'] = (int) $params['grade'];
        }
        if (isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
            $where[] = 's.field = :field';
            $bind['field'] = trim($params['field']);
        }
        $whereSql = implode(' AND ', $where);

        $stmt = $this->db()->prepare(
            "SELECT er.exam_date, s.grade, COALESCE(s.field, 'نامشخص') AS field,
                    er.student_id, er.total_q, er.correct, er.wrong, er.skipped, er.percentage
               FROM exam_results er
               INNER JOIN students s ON s.id = er.student_id
              WHERE {$whereSql}
              ORDER BY er.exam_date ASC"
        );
        $stmt->execute($bind);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $examDate = (string) $r['exam_date'];
            if ($granularity === 'week') {
                $bucketKey = IranDay::weekStart($examDate);
                $bucketLabel = $this->jalali($bucketKey) ?? $bucketKey;
            } else {
                $j = $this->jalali($examDate) ?? $examDate;
                $bucketKey = substr($j, 0, 7); // YYYY/MM Jalali
                $bucketLabel = $bucketKey;
            }

            $groupKey = $bucketKey . '|' . (int) $r['grade'] . '|' . (string) $r['field'];
            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'period_key'   => $bucketKey,
                    'period_label' => $bucketLabel,
                    'grade'        => (int) $r['grade'],
                    'field'        => (string) $r['field'],
                    'students'     => [],
                    'rows'         => 0,
                    'pct_sum'      => 0.0,
                    'correct'      => 0,
                    'wrong'        => 0,
                    'skipped'      => 0,
                    'total_q'      => 0,
                ];
            }
            $totalQ = (int) ($r['total_q'] ?? 0);
            $correct = (int) ($r['correct'] ?? 0);
            $wrong = (int) ($r['wrong'] ?? 0);
            $skipped = (int) ($r['skipped'] ?? 0);
            $pct = $r['percentage'] !== null ? (float) $r['percentage'] : $this->computeKonkurPercentage($correct, $wrong, $totalQ);

            $g =& $grouped[$groupKey];
            $g['students'][(int) $r['student_id']] = true;
            $g['rows']++;
            $g['pct_sum'] += $pct;
            $g['correct'] += $correct;
            $g['wrong'] += $wrong;
            $g['skipped'] += $skipped;
            $g['total_q'] += $totalQ;
            unset($g);
        }

        ksort($grouped);
        $buckets = [];
        foreach ($grouped as $g) {
            $rates = $this->computeRates($g['correct'], $g['wrong'], $g['skipped'], $g['total_q']);
            $buckets[] = [
                'period_key'     => $g['period_key'],
                'period_label'   => $g['period_label'],
                'grade'          => $g['grade'],
                'field'          => $g['field'],
                'students_count' => count($g['students']),
                'exam_rows'      => $g['rows'],
                'avg_percentage' => round($g['pct_sum'] / max(1, $g['rows']), 2),
                'accuracy'       => $rates['accuracy'],
                'attempt_rate'   => $rates['attempt_rate'],
            ];
        }

        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
            'granularity' => $granularity,
            'buckets'     => $buckets,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function examSessions(array $params = []): array
    {
        if (!$this->tableExists('exam_sessions') || !$this->tableExists('students')) {
            return ['data' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $db = $this->db();

        $this->assertRequestedStudentAllowed($params);
        $where = ['es.exam_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        $this->applyStudentScope($where, $bind, 'es.student_id', 'es_s');

        if (isset($params['student_id']) && is_numeric($params['student_id'])) {
            $where[] = 'es.student_id = :student_id';
            $bind['student_id'] = (int) $params['student_id'];
        }
        $hasSheets = $this->tableExists('exam_answer_sheets');
        if ($hasSheets && isset($params['sheet_status']) && is_string($params['sheet_status']) && trim($params['sheet_status']) !== '') {
            $st = strtolower(trim($params['sheet_status']));
            if ($st === 'none') {
                $where[] = 'eas.id IS NULL';
            } elseif (in_array($st, ['draft', 'applied'], true)) {
                $where[] = 'eas.status = :sheet_status';
                $bind['sheet_status'] = $st;
            } else {
                throw new ApiException('وضعیت sheet_status باید none، draft یا applied باشد', 422, 'VALIDATION_ERROR');
            }
        }
        if (isset($params['incomplete_only']) && filter_var($params['incomplete_only'], FILTER_VALIDATE_BOOLEAN)) {
            $where[] = '(es.is_incomplete = 1 OR es.has_unclassified_topics = 1 OR es.missing_question_count > 0)';
        }

        $whereSql = implode(' AND ', $where);
        $sheetJoin = $hasSheets ? 'LEFT JOIN exam_answer_sheets eas ON eas.exam_session_id = es.id' : '';
        $sheetCols = $hasSheets
            ? 'eas.status AS sheet_status, eas.applied_at, eas.correct_count, eas.wrong_count, eas.blank_count, eas.no_key_count'
            : 'NULL AS sheet_status, NULL AS applied_at, NULL AS correct_count, NULL AS wrong_count, NULL AS blank_count, NULL AS no_key_count';

        $countStmt = $db->prepare(
            "SELECT COUNT(*) FROM exam_sessions es {$sheetJoin} WHERE {$whereSql}"
        );
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT es.id, es.student_id, s.name AS student_name, s.grade, s.field,
                    es.shelf_id, es.shelf_name_snapshot, es.exam_date,
                    es.total_questions, es.skipped_descriptive, es.missing_question_count,
                    es.is_incomplete, es.has_unclassified_topics,
                    {$sheetCols}
               FROM exam_sessions es
               INNER JOIN students s ON s.id = es.student_id
               {$sheetJoin}
              WHERE {$whereSql}
              ORDER BY es.exam_date DESC, es.id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items[] = [
                'id'                      => (int) $r['id'],
                'student_id'              => (int) $r['student_id'],
                'student_name'            => (string) $r['student_name'],
                'grade'                   => (int) $r['grade'],
                'field'                   => $r['field'] !== null ? (string) $r['field'] : null,
                'shelf_id'                => (int) $r['shelf_id'],
                'shelf_name'              => (string) $r['shelf_name_snapshot'],
                'exam_date'               => (string) $r['exam_date'],
                'exam_date_jalali'        => $this->jalali((string) $r['exam_date']),
                'total_questions'         => (int) $r['total_questions'],
                'skipped_descriptive'     => (int) $r['skipped_descriptive'],
                'missing_question_count'  => (int) $r['missing_question_count'],
                'is_incomplete'           => ((int) $r['is_incomplete']) === 1,
                'has_unclassified_topics' => ((int) $r['has_unclassified_topics']) === 1,
                'answer_sheet'            => $r['sheet_status'] !== null ? [
                    'status'        => (string) $r['sheet_status'],
                    'applied_at'    => $r['applied_at'] ?? null,
                    'correct_count' => (int) ($r['correct_count'] ?? 0),
                    'wrong_count'   => (int) ($r['wrong_count'] ?? 0),
                    'blank_count'   => (int) ($r['blank_count'] ?? 0),
                    'no_key_count'  => (int) ($r['no_key_count'] ?? 0),
                ] : null,
            ];
        }

        return [
            'data'       => $items,
            'pagination' => Pagination::build($page, $perPage, $total),
        ];
    }

    // --------------------------------------------------- Learning / Notebook

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function notebookAnalytics(array $params = []): array
    {
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        $db = $this->db();

        $this->assertRequestedStudentAllowed($params);
        $progress = ['needs_review' => 0, 'mastered' => 0, 'total' => 0, 'mastery_rate' => 0.0];
        if ($this->tableExists('student_notebook_progress') && $this->tableExists('students')) {
            $where = ['1 = 1'];
            $bind = [];
            $this->applyStudentScope($where, $bind, 'p.student_id', 'nbp_s');
            if (isset($params['student_id']) && is_numeric($params['student_id'])) {
                $where[] = 'p.student_id = :student_id';
                $bind['student_id'] = (int) $params['student_id'];
            }
            if (isset($params['grade']) && is_numeric($params['grade'])) {
                $where[] = 's.grade = :grade';
                $bind['grade'] = (int) $params['grade'];
            }
            if (isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
                $where[] = 's.field = :field';
                $bind['field'] = trim($params['field']);
            }
            $stmt = $db->prepare(
                'SELECT p.status, COUNT(*) AS cnt
                   FROM student_notebook_progress p
                   INNER JOIN students s ON s.id = p.student_id
                  WHERE ' . implode(' AND ', $where) . '
                  GROUP BY p.status'
            );
            $stmt->execute($bind);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $progress[(string) $r['status']] = (int) $r['cnt'];
            }
            $progress['total'] = $progress['needs_review'] + $progress['mastered'];
            $progress['mastery_rate'] = $progress['total'] > 0
                ? round(($progress['mastered'] / $progress['total']) * 100, 1)
                : 0.0;
        }

        $quizzes = [
            'total_quizzes'         => 0,
            'completed_quizzes'     => 0,
            'in_progress_quizzes'   => 0,
            'avg_percentage'        => null,
            'total_recovered'       => 0,
            'total_previous_issues' => 0,
            'recovery_rate'         => 0.0,
            'recent'                => [],
        ];
        if ($this->tableExists('student_notebook_quizzes') && $this->tableExists('students')) {
            $where = ['q.created_at >= :from_dt AND q.created_at < :to_dt'];
            $bind = [
                'from_dt' => IranDay::dayBoundsUtc($from)['start'],
                'to_dt'   => IranDay::dayBoundsUtc($to)['end'],
            ];
            $this->applyStudentScope($where, $bind, 'q.student_id', 'nbq_s');
            if (isset($params['student_id']) && is_numeric($params['student_id'])) {
                $where[] = 'q.student_id = :student_id';
                $bind['student_id'] = (int) $params['student_id'];
            }
            if (isset($params['grade']) && is_numeric($params['grade'])) {
                $where[] = 's.grade = :grade';
                $bind['grade'] = (int) $params['grade'];
            }
            if (isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
                $where[] = 's.field = :field';
                $bind['field'] = trim($params['field']);
            }
            $whereSql = implode(' AND ', $where);

            $aggStmt = $db->prepare(
                "SELECT COUNT(*) AS total_quizzes,
                        SUM(CASE WHEN q.status = 'completed' THEN 1 ELSE 0 END) AS completed_quizzes,
                        SUM(CASE WHEN q.status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_quizzes,
                        ROUND(AVG(CASE WHEN q.status = 'completed' THEN q.percentage END), 2) AS avg_percentage,
                        COALESCE(SUM(q.recovered_count), 0) AS total_recovered,
                        COALESCE(SUM(q.previous_issue_count), 0) AS total_previous_issues
                   FROM student_notebook_quizzes q
                   INNER JOIN students s ON s.id = q.student_id
                  WHERE {$whereSql}"
            );
            $aggStmt->execute($bind);
            $agg = $aggStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $recovered = (int) ($agg['total_recovered'] ?? 0);
            $prevIssues = (int) ($agg['total_previous_issues'] ?? 0);
            $quizzes['total_quizzes'] = (int) ($agg['total_quizzes'] ?? 0);
            $quizzes['completed_quizzes'] = (int) ($agg['completed_quizzes'] ?? 0);
            $quizzes['in_progress_quizzes'] = (int) ($agg['in_progress_quizzes'] ?? 0);
            $quizzes['avg_percentage'] = $agg['avg_percentage'] !== null ? (float) $agg['avg_percentage'] : null;
            $quizzes['total_recovered'] = $recovered;
            $quizzes['total_previous_issues'] = $prevIssues;
            $quizzes['recovery_rate'] = $prevIssues > 0 ? round(($recovered / $prevIssues) * 100, 1) : 0.0;

            $recentStmt = $db->prepare(
                "SELECT q.id, q.student_id, s.name AS student_name, q.title, q.status,
                        q.total_questions, q.correct_count, q.wrong_count, q.blank_count,
                        q.recovered_count, q.previous_issue_count, q.percentage,
                        q.duration_seconds, q.completed_at, q.created_at
                   FROM student_notebook_quizzes q
                   INNER JOIN students s ON s.id = q.student_id
                  WHERE {$whereSql}
                  ORDER BY q.id DESC
                  LIMIT 20"
            );
            $recentStmt->execute($bind);
            foreach ($recentStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $quizzes['recent'][] = [
                    'id'                   => (int) $r['id'],
                    'student_id'           => (int) $r['student_id'],
                    'student_name'         => (string) $r['student_name'],
                    'title'                => (string) $r['title'],
                    'status'               => (string) $r['status'],
                    'total_questions'      => (int) $r['total_questions'],
                    'correct_count'        => (int) $r['correct_count'],
                    'wrong_count'          => (int) $r['wrong_count'],
                    'blank_count'          => (int) $r['blank_count'],
                    'recovered_count'      => (int) $r['recovered_count'],
                    'previous_issue_count' => (int) $r['previous_issue_count'],
                    'percentage'           => $r['percentage'] !== null ? (float) $r['percentage'] : null,
                    'duration_seconds'     => $r['duration_seconds'] !== null ? (int) $r['duration_seconds'] : null,
                    'created_at_jalali'    => $this->jalali((string) $r['created_at']),
                ];
            }
        }

        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
            'progress'    => $progress,
            'quizzes'     => $quizzes,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function onlineExams(array $params = []): array
    {
        if (!$this->tableExists('online_exams')) {
            return ['data' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 180);
        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $db = $this->db();

        $where = ['oe.exam_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];

        if (isset($params['source_type']) && is_string($params['source_type']) && trim($params['source_type']) !== '') {
            $st = trim($params['source_type']);
            if (!in_array($st, ['lernito_shelf', 'uploaded_pdf'], true)) {
                throw new ApiException('مقدار source_type نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'oe.source_type = :source_type';
            $bind['source_type'] = $st;
        }
        $hasAssign = $this->tableExists('online_exam_assignments');
        if ($this->isStudentScoped() && (!$hasAssign || $this->actor?->allowedStudentIds === [])) {
            return ['data' => [], 'pagination' => Pagination::build($page, $perPage, 0)];
        }

        if ($this->isStudentScoped() && $this->actor !== null) {
            [$oeScopeSql, $oeScopeBind] = $this->actor->sqlInClause('a_scope.student_id', 'oe_ex');
            $where[] = "EXISTS (SELECT 1 FROM online_exam_assignments a_scope WHERE a_scope.online_exam_id = oe.id AND {$oeScopeSql})";
            foreach ($oeScopeBind as $k => $v) {
                $bind[$k] = $v;
            }
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $db->prepare("SELECT COUNT(*) FROM online_exams oe WHERE {$whereSql}");
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        $aggBind = [];
        if ($hasAssign) {
            $a1Cond = '';
            $a2Cond = '';
            $a3Cond = '';
            $a4Cond = '';
            if ($this->isStudentScoped() && $this->actor !== null) {
                [$s1, $b1] = $this->actor->sqlInClause('a.student_id', 'oe_a1');
                [$s2, $b2] = $this->actor->sqlInClause('a.student_id', 'oe_a2');
                [$s3, $b3] = $this->actor->sqlInClause('a.student_id', 'oe_a3');
                [$s4, $b4] = $this->actor->sqlInClause('a.student_id', 'oe_a4');
                $a1Cond = " AND {$s1}";
                $a2Cond = " AND {$s2}";
                $a3Cond = " AND {$s3}";
                $a4Cond = " AND {$s4}";
                $aggBind = $b1 + $b2 + $b3 + $b4;
            }
            $aggCols = "(SELECT COUNT(*) FROM online_exam_assignments a WHERE a.online_exam_id = oe.id{$a1Cond}) AS assigned_count,
               (SELECT COUNT(*) FROM online_exam_assignments a WHERE a.online_exam_id = oe.id AND a.status = 'in_progress'{$a2Cond}) AS in_progress_count,
               (SELECT COUNT(*) FROM online_exam_assignments a WHERE a.online_exam_id = oe.id AND a.status = 'submitted'{$a3Cond}) AS submitted_count,
               (SELECT ROUND(AVG(a.percentage), 2) FROM online_exam_assignments a WHERE a.online_exam_id = oe.id AND a.status = 'submitted'{$a4Cond}) AS avg_percentage";
        } else {
            $aggCols = '0 AS assigned_count, 0 AS in_progress_count, 0 AS submitted_count, NULL AS avg_percentage';
        }

        $stmt = $db->prepare(
            "SELECT oe.id, oe.title, oe.exam_date, oe.source_type, oe.allowed_mode,
                    oe.question_count, oe.duration_minutes, oe.answers_released, oe.answers_released_at,
                    {$aggCols}
               FROM online_exams oe
              WHERE {$whereSql}
              ORDER BY oe.exam_date DESC, oe.id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind + $aggBind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $assigned = (int) ($r['assigned_count'] ?? 0);
            $submitted = (int) ($r['submitted_count'] ?? 0);
            $items[] = [
                'id'                  => (int) $r['id'],
                'title'               => (string) $r['title'],
                'exam_date'           => (string) $r['exam_date'],
                'exam_date_jalali'    => $this->jalali((string) $r['exam_date']),
                'source_type'         => (string) $r['source_type'],
                'allowed_mode'        => (string) $r['allowed_mode'],
                'question_count'      => (int) $r['question_count'],
                'duration_minutes'    => $r['duration_minutes'] !== null ? (int) $r['duration_minutes'] : null,
                'answers_released'    => ((int) $r['answers_released']) === 1,
                'answers_released_at' => $r['answers_released_at'] ?? null,
                'assigned_count'      => $assigned,
                'in_progress_count'   => (int) ($r['in_progress_count'] ?? 0),
                'submitted_count'     => $submitted,
                'completion_rate'     => $assigned > 0 ? round(($submitted / $assigned) * 100, 1) : 0.0,
                'avg_percentage'      => $r['avg_percentage'] !== null ? (float) $r['avg_percentage'] : null,
            ];
        }

        return [
            'data'       => $items,
            'pagination' => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function onlineExamDetail(int $examId): array
    {
        if (!$this->tableExists('online_exams')) {
            throw new ApiException('آزمون آنلاین یافت نشد', 404, 'NOT_FOUND');
        }

        $db = $this->db();
        $stmt = $db->prepare(
            'SELECT id, title, exam_date, source_type, allowed_mode, question_count,
                    duration_minutes, answers_released, answers_released_at
               FROM online_exams WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $examId]);
        $exam = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$exam) {
            throw new ApiException('آزمون آنلاین یافت نشد', 404, 'NOT_FOUND');
        }

        $assignments = [];
        $scores = [];
        if ($this->tableExists('online_exam_assignments') && $this->tableExists('students')) {
            $aWhere = ['a.online_exam_id = :eid'];
            $aBind = ['eid' => $examId];
            $this->applyStudentScope($aWhere, $aBind, 'a.student_id', 'oed_s');
            $aStmt = $db->prepare(
                'SELECT a.student_id, s.name AS student_name, s.grade, s.field,
                        a.status, a.selected_mode, a.started_at, a.submitted_at,
                        a.correct_count, a.wrong_count, a.blank_count, a.percentage, a.exam_session_id
                   FROM online_exam_assignments a
                   INNER JOIN students s ON s.id = a.student_id
                  WHERE ' . implode(' AND ', $aWhere) . '
                  ORDER BY a.status DESC, a.percentage DESC, s.name ASC'
            );
            $aStmt->execute($aBind);
            foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $pct = $a['percentage'] !== null ? (float) $a['percentage'] : null;
                if ($a['status'] === 'submitted' && $pct !== null) {
                    $scores[] = $pct;
                }
                $assignments[] = [
                    'student_id'      => (int) $a['student_id'],
                    'student_name'    => (string) $a['student_name'],
                    'grade'           => (int) $a['grade'],
                    'field'           => $a['field'] !== null ? (string) $a['field'] : null,
                    'status'          => (string) $a['status'],
                    'selected_mode'   => $a['selected_mode'] !== null ? (string) $a['selected_mode'] : null,
                    'started_at'      => $a['started_at'] ?? null,
                    'submitted_at'    => $a['submitted_at'] ?? null,
                    'correct_count'   => (int) $a['correct_count'],
                    'wrong_count'     => (int) $a['wrong_count'],
                    'blank_count'     => (int) $a['blank_count'],
                    'percentage'      => $pct,
                    'exam_session_id' => $a['exam_session_id'] !== null ? (int) $a['exam_session_id'] : null,
                ];
            }
        }
        if ($this->isStudentScoped() && $assignments === []) {
            throw new ApiException('دسترسی به این آزمون آنلاین برای شما مجاز نیست', 403, 'FORBIDDEN');
        }

        sort($scores);
        $median = null;
        if ($scores !== []) {
            $n = count($scores);
            $mid = intdiv($n, 2);
            $median = $n % 2 === 1 ? $scores[$mid] : round(($scores[$mid - 1] + $scores[$mid]) / 2, 2);
        }

        return [
            'exam' => [
                'id'                  => (int) $exam['id'],
                'title'               => (string) $exam['title'],
                'exam_date'           => (string) $exam['exam_date'],
                'exam_date_jalali'    => $this->jalali((string) $exam['exam_date']),
                'source_type'         => (string) $exam['source_type'],
                'allowed_mode'        => (string) $exam['allowed_mode'],
                'question_count'      => (int) $exam['question_count'],
                'duration_minutes'    => $exam['duration_minutes'] !== null ? (int) $exam['duration_minutes'] : null,
                'answers_released'    => ((int) $exam['answers_released']) === 1,
                'answers_released_at' => $exam['answers_released_at'] ?? null,
            ],
            'stats' => [
                'assigned_count'  => count($assignments),
                'submitted_count' => count($scores),
                'avg_percentage'  => $scores !== [] ? round(array_sum($scores) / count($scores), 2) : null,
                'median'          => $median,
                'min_percentage'  => $scores !== [] ? min($scores) : null,
                'max_percentage'  => $scores !== [] ? max($scores) : null,
            ],
            'participants' => $assignments,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function teacherMarksAnalytics(array $params = []): array
    {
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        if (!$this->tableExists('teacher_question_marks')) {
            return ['from' => $from, 'to' => $to, 'total_marks' => 0, 'by_tag' => [], 'by_lesson' => [], 'by_instructor' => []];
        }

        $this->assertRequestedStudentAllowed($params);
        $db = $this->db();
        $where = ['m.created_at >= :from_dt AND m.created_at < :to_dt'];
        $bind = [
            'from_dt' => IranDay::dayBoundsUtc($from)['start'],
            'to_dt'   => IranDay::dayBoundsUtc($to)['end'],
        ];
        $this->applyStudentScope($where, $bind, 'm.student_id', 'tm_s');

        $hasStudents = $this->tableExists('students');
        $studentJoin = $hasStudents ? 'INNER JOIN students s ON s.id = m.student_id' : '';
        if (isset($params['student_id']) && is_numeric($params['student_id'])) {
            $where[] = 'm.student_id = :student_id';
            $bind['student_id'] = (int) $params['student_id'];
        }
        if (isset($params['instructor_id']) && is_numeric($params['instructor_id'])) {
            if ($this->isStudent()) {
                throw new ApiException('فیلتر یا مقایسهٔ دبیران برای دانش‌آموز مجاز نیست', 403, 'FORBIDDEN');
            }
            $where[] = 'm.instructor_id = :instructor_id';
            $bind['instructor_id'] = (int) $params['instructor_id'];
        }
        if (isset($params['lesson']) && is_string($params['lesson']) && trim($params['lesson']) !== '') {
            $where[] = 'm.standard_lesson_snapshot = :lesson';
            $bind['lesson'] = trim($params['lesson']);
        }
        if ($hasStudents && isset($params['grade']) && is_numeric($params['grade'])) {
            $where[] = 's.grade = :grade';
            $bind['grade'] = (int) $params['grade'];
        }
        if ($hasStudents && isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
            $where[] = 's.field = :field';
            $bind['field'] = trim($params['field']);
        }
        $whereSql = implode(' AND ', $where);

        $totalStmt = $db->prepare("SELECT COUNT(*) FROM teacher_question_marks m {$studentJoin} WHERE {$whereSql}");
        $totalStmt->execute($bind);
        $totalMarks = (int) $totalStmt->fetchColumn();

        $byTag = [];
        if ($this->tableExists('teacher_question_mark_tags') && $this->tableExists('question_mark_tags')) {
            $tStmt = $db->prepare(
                "SELECT t.slug, t.label, COUNT(*) AS cnt
                   FROM teacher_question_marks m
                   {$studentJoin}
                   INNER JOIN teacher_question_mark_tags mt ON mt.mark_id = m.id
                   INNER JOIN question_mark_tags t ON t.id = mt.tag_id
                  WHERE {$whereSql}
                  GROUP BY t.slug, t.label
                  ORDER BY cnt DESC"
            );
            $tStmt->execute($bind);
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cnt = (int) $r['cnt'];
                $byTag[] = [
                    'slug'    => (string) $r['slug'],
                    'label'   => (string) $r['label'],
                    'count'   => $cnt,
                    'percent' => $totalMarks > 0 ? round(($cnt / $totalMarks) * 100, 1) : 0.0,
                ];
            }
        }

        $lStmt = $db->prepare(
            "SELECT COALESCE(m.standard_lesson_snapshot, 'سایر') AS lesson,
                    COUNT(*) AS marks_count,
                    COUNT(DISTINCT m.student_id) AS students_count
               FROM teacher_question_marks m
               {$studentJoin}
              WHERE {$whereSql}
              GROUP BY COALESCE(m.standard_lesson_snapshot, 'سایر')
              ORDER BY marks_count DESC"
        );
        $lStmt->execute($bind);
        $byLesson = [];
        foreach ($lStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byLesson[] = [
                'lesson'         => (string) $r['lesson'],
                'marks_count'    => (int) $r['marks_count'],
                'students_count' => (int) $r['students_count'],
            ];
        }

        $byInstructor = [];
        if (!$this->isStudent()) {
            $hasInstructors = $this->tableExists('instructors');
            $instJoin = $hasInstructors ? 'LEFT JOIN instructors i ON i.id = m.instructor_id' : '';
            $instName = $hasInstructors ? "COALESCE(i.name, 'نامشخص')" : "'نامشخص'";
            $iStmt = $db->prepare(
                "SELECT m.instructor_id, {$instName} AS instructor_name,
                        COUNT(*) AS marks_count,
                        COUNT(DISTINCT m.student_id) AS students_count
                   FROM teacher_question_marks m
                   {$studentJoin}
                   {$instJoin}
                  WHERE {$whereSql}
                  GROUP BY m.instructor_id, {$instName}
                  ORDER BY marks_count DESC"
            );
            $iStmt->execute($bind);
            foreach ($iStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $byInstructor[] = [
                    'instructor_id'   => (int) $r['instructor_id'],
                    'instructor_name' => (string) $r['instructor_name'],
                    'marks_count'     => (int) $r['marks_count'],
                    'students_count'  => (int) $r['students_count'],
                ];
            }
        }

        return [
            'from'          => $from,
            'from_jalali'   => $this->jalali($from),
            'to'            => $to,
            'to_jalali'     => $this->jalali($to),
            'total_marks'   => $totalMarks,
            'by_tag'        => $byTag,
            'by_lesson'     => $byLesson,
            'by_instructor' => $byInstructor,
        ];
    }

    // --------------------------------------------------- Remedial & Attendance

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function dailySessions(array $params = []): array
    {
        $this->requireStaffAnalytics();
        if (!$this->tableExists('daily_sessions')) {
            return ['data' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $db = $this->db();

        $where = ['ds.session_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        if (isset($params['status']) && is_string($params['status']) && trim($params['status']) !== '') {
            $st = strtolower(trim($params['status']));
            if (!in_array($st, ['open', 'closed'], true)) {
                throw new ApiException('وضعیت جلسه باید open یا closed باشد', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'ds.status = :status';
            $bind['status'] = $st;
        }
        $hasDss = $this->tableExists('daily_session_students');
        $hasRefs = $this->tableExists('remedial_referrals');
        if ($this->isSupporter()) {
            if ($this->actor?->allowedStudentIds === [] || (!$hasDss && !$hasRefs)) {
                return ['data' => [], 'pagination' => Pagination::build($page, $perPage, 0)];
            }
            $exParts = [];
            if ($hasRefs && $this->actor !== null) {
                [$rExSql, $rExBind] = $this->actor->sqlInClause('rr_sc.student_id', 'ds_rr_sc');
                $exParts[] = "EXISTS (SELECT 1 FROM remedial_referrals rr_sc WHERE rr_sc.daily_session_id = ds.id AND {$rExSql})";
                $bind += $rExBind;
            }
            if ($hasDss && $this->actor !== null) {
                [$dExSql, $dExBind] = $this->actor->sqlInClause('dss_sc.student_id', 'ds_dss_sc');
                $exParts[] = "EXISTS (SELECT 1 FROM daily_session_students dss_sc WHERE dss_sc.daily_session_id = ds.id AND dss_sc.removed_at IS NULL AND {$dExSql})";
                $bind += $dExBind;
            }
            $where[] = '(' . implode(' OR ', $exParts) . ')';
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $db->prepare("SELECT COUNT(*) FROM daily_sessions ds WHERE {$whereSql}");
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        $tplJoin = $this->tableExists('session_templates') ? 'LEFT JOIN session_templates st ON st.id = ds.template_id' : '';
        $tplCol = $this->tableExists('session_templates') ? 'st.name AS template_name' : 'NULL AS template_name';
        $aggBind = [];
        if ($hasDss) {
            $d1 = ''; $d2 = ''; $d3 = ''; $d4 = '';
            if ($this->isSupporter() && $this->actor !== null) {
                [$s1, $b1] = $this->actor->sqlInClause('dss.student_id', 'ds_d1');
                [$s2, $b2] = $this->actor->sqlInClause('dss.student_id', 'ds_d2');
                [$s3, $b3] = $this->actor->sqlInClause('dss.student_id', 'ds_d3');
                [$s4, $b4] = $this->actor->sqlInClause('dss.student_id', 'ds_d4');
                $d1 = " AND {$s1}"; $d2 = " AND {$s2}"; $d3 = " AND {$s3}"; $d4 = " AND {$s4}";
                $aggBind += $b1 + $b2 + $b3 + $b4;
            }
            $dssCols = "(SELECT COUNT(*) FROM daily_session_students dss WHERE dss.daily_session_id = ds.id AND dss.removed_at IS NULL{$d1}) AS student_count,
               (SELECT COUNT(*) FROM daily_session_students dss WHERE dss.daily_session_id = ds.id AND dss.removed_at IS NULL AND dss.attendance_status <> 'absent'{$d2}) AS present_count,
               (SELECT COUNT(*) FROM daily_session_students dss WHERE dss.daily_session_id = ds.id AND dss.removed_at IS NULL AND dss.attendance_status = 'absent'{$d3}) AS absent_count,
               (SELECT COUNT(*) FROM daily_session_students dss WHERE dss.daily_session_id = ds.id AND dss.removed_at IS NULL AND dss.exam_started_at IS NOT NULL{$d4}) AS exam_entered_count";
        } else {
            $dssCols = '0 AS student_count, 0 AS present_count, 0 AS absent_count, 0 AS exam_entered_count';
        }
        if ($hasRefs) {
            $r1 = ''; $r2 = ''; $r3 = ''; $r4 = '';
            if ($this->isSupporter() && $this->actor !== null) {
                [$s1, $b1] = $this->actor->sqlInClause('rr.student_id', 'ds_r1');
                [$s2, $b2] = $this->actor->sqlInClause('rr.student_id', 'ds_r2');
                [$s3, $b3] = $this->actor->sqlInClause('rr.student_id', 'ds_r3');
                [$s4, $b4] = $this->actor->sqlInClause('rr.student_id', 'ds_r4');
                $r1 = " AND {$s1}"; $r2 = " AND {$s2}"; $r3 = " AND {$s3}"; $r4 = " AND {$s4}";
                $aggBind += $b1 + $b2 + $b3 + $b4;
            }
            $refCols = "(SELECT COUNT(*) FROM remedial_referrals rr WHERE rr.daily_session_id = ds.id AND rr.status IN ('referred','in_progress','completed'){$r1}) AS referral_count,
               (SELECT COUNT(*) FROM remedial_referrals rr WHERE rr.daily_session_id = ds.id AND rr.status = 'completed'{$r2}) AS completed_count,
               (SELECT COUNT(*) FROM remedial_referrals rr WHERE rr.daily_session_id = ds.id AND rr.status = 'no_show'{$r3}) AS no_show_count,
               (SELECT COUNT(*) FROM remedial_referrals rr WHERE rr.daily_session_id = ds.id AND rr.status = 'cancelled'{$r4}) AS cancelled_count";
        } else {
            $refCols = '0 AS referral_count, 0 AS completed_count, 0 AS no_show_count, 0 AS cancelled_count';
        }

        $stmt = $db->prepare(
            "SELECT ds.id, ds.session_date, {$tplCol}, ds.status, ds.opened_at, ds.closed_at,
                    {$dssCols}, {$refCols}
               FROM daily_sessions ds
               {$tplJoin}
              WHERE {$whereSql}
              ORDER BY ds.session_date DESC, ds.id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind + $aggBind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $students = (int) ($r['student_count'] ?? 0);
            $present = (int) ($r['present_count'] ?? 0);
            $items[] = [
                'id'                  => (int) $r['id'],
                'session_date'        => (string) $r['session_date'],
                'session_date_jalali' => $this->jalali((string) $r['session_date']),
                'template_name'       => $r['template_name'] !== null ? (string) $r['template_name'] : null,
                'status'              => (string) $r['status'],
                'opened_at'           => $r['opened_at'] ?? null,
                'closed_at'           => $r['closed_at'] ?? null,
                'student_count'       => $students,
                'present_count'       => $present,
                'absent_count'        => (int) ($r['absent_count'] ?? 0),
                'attendance_rate'     => $students > 0 ? round(($present / $students) * 100, 1) : 0.0,
                'exam_entered_count'  => (int) ($r['exam_entered_count'] ?? 0),
                'referral_count'      => (int) ($r['referral_count'] ?? 0),
                'completed_count'     => (int) ($r['completed_count'] ?? 0),
                'no_show_count'       => (int) ($r['no_show_count'] ?? 0),
                'cancelled_count'     => (int) ($r['cancelled_count'] ?? 0),
            ];
        }

        return [
            'data'       => $items,
            'pagination' => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function referrals(array $params = []): array
    {
        if (!$this->tableExists('remedial_referrals') || !$this->tableExists('daily_sessions')) {
            return ['data' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $db = $this->db();

        $this->assertRequestedStudentAllowed($params);
        $where = ['ds.session_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        $this->applyStudentScope($where, $bind, 'rr.student_id', 'rf_s');

        if (isset($params['student_id']) && is_numeric($params['student_id'])) {
            $where[] = 'rr.student_id = :student_id';
            $bind['student_id'] = (int) $params['student_id'];
        }
        if (isset($params['classroom_id']) && is_numeric($params['classroom_id'])) {
            $where[] = 'rr.classroom_id = :classroom_id';
            $bind['classroom_id'] = (int) $params['classroom_id'];
        }
        if (isset($params['status']) && is_string($params['status']) && trim($params['status']) !== '') {
            $st = strtolower(trim($params['status']));
            if (!in_array($st, ['referred', 'in_progress', 'completed', 'no_show', 'cancelled'], true)) {
                throw new ApiException('وضعیت ارجاع نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'rr.status = :status';
            $bind['status'] = $st;
        }
        $whereSql = implode(' AND ', $where);

        $countStmt = $db->prepare(
            "SELECT COUNT(*) FROM remedial_referrals rr INNER JOIN daily_sessions ds ON ds.id = rr.daily_session_id WHERE {$whereSql}"
        );
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        $hasStudents = $this->tableExists('students');
        $hasClasses = $this->tableExists('tutoring_classrooms');
        $hasInstructors = $this->tableExists('instructors');
        $hasTutoring = $this->tableExists('tutoring_sessions');

        $joins = 'INNER JOIN daily_sessions ds ON ds.id = rr.daily_session_id';
        $cols = 'rr.id, rr.daily_session_id, ds.session_date, rr.student_id, rr.classroom_id, rr.exam_session_id, rr.status, rr.referred_at, rr.no_show_at, rr.teacher_comment';
        if ($hasStudents) {
            $joins .= ' INNER JOIN students s ON s.id = rr.student_id';
            $cols .= ', s.name AS student_name, s.grade, s.field';
        } else {
            $cols .= ', NULL AS student_name, NULL AS grade, NULL AS field';
        }
        if ($hasClasses) {
            $joins .= ' LEFT JOIN tutoring_classrooms tc ON tc.id = rr.classroom_id';
            $cols .= ', tc.name AS classroom_name, tc.instructor_id';
            if ($hasInstructors) {
                $joins .= ' LEFT JOIN instructors i ON i.id = tc.instructor_id';
                $cols .= ', i.name AS instructor_name';
            } else {
                $cols .= ', NULL AS instructor_name';
            }
        } else {
            $cols .= ', NULL AS classroom_name, NULL AS instructor_id, NULL AS instructor_name';
        }
        if ($hasTutoring) {
            $joins .= ' LEFT JOIN tutoring_sessions ts ON ts.id = rr.tutoring_session_id';
            $cols .= ', ts.entered_at AS session_entered_at, ts.ended_at AS session_ended_at';
        } else {
            $cols .= ', NULL AS session_entered_at, NULL AS session_ended_at';
        }

        $stmt = $db->prepare(
            "SELECT {$cols}
               FROM remedial_referrals rr
               {$joins}
              WHERE {$whereSql}
              ORDER BY ds.session_date DESC, rr.id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $topicsByRef = [];
        if ($rows !== [] && $this->tableExists('remedial_referral_topics')) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $tStmt = $db->prepare(
                "SELECT referral_id, topic_label_snapshot, wrong_count_snapshot, blank_count_snapshot, is_unmapped
                   FROM remedial_referral_topics
                  WHERE referral_id IN ({$placeholders})
                  ORDER BY id ASC"
            );
            $tStmt->execute($ids);
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                $topicsByRef[(int) $tr['referral_id']][] = [
                    'topic'       => (string) $tr['topic_label_snapshot'],
                    'wrong_count' => (int) $tr['wrong_count_snapshot'],
                    'blank_count' => (int) $tr['blank_count_snapshot'],
                    'is_unmapped' => ((int) $tr['is_unmapped']) === 1,
                ];
            }
        }

        $items = [];
        foreach ($rows as $r) {
            $durationMin = null;
            if (!empty($r['session_entered_at']) && !empty($r['session_ended_at'])) {
                $secs = strtotime((string) $r['session_ended_at']) - strtotime((string) $r['session_entered_at']);
                if ($secs >= 0) {
                    $durationMin = round($secs / 60, 1);
                }
            }
            $items[] = [
                'id'                  => (int) $r['id'],
                'daily_session_id'    => (int) $r['daily_session_id'],
                'session_date'        => (string) $r['session_date'],
                'session_date_jalali' => $this->jalali((string) $r['session_date']),
                'student_id'          => (int) $r['student_id'],
                'student_name'        => $r['student_name'] !== null ? (string) $r['student_name'] : null,
                'grade'               => $r['grade'] !== null ? (int) $r['grade'] : null,
                'field'               => $r['field'] !== null ? (string) $r['field'] : null,
                'classroom_id'        => (int) $r['classroom_id'],
                'classroom_name'      => $r['classroom_name'] !== null ? (string) $r['classroom_name'] : null,
                'instructor_id'       => $r['instructor_id'] !== null ? (int) $r['instructor_id'] : null,
                'instructor_name'     => $r['instructor_name'] !== null ? (string) $r['instructor_name'] : null,
                'exam_session_id'     => $r['exam_session_id'] !== null ? (int) $r['exam_session_id'] : null,
                'status'              => (string) $r['status'],
                'referred_at'         => $r['referred_at'] ?? null,
                'no_show_at'          => $r['no_show_at'] ?? null,
                'duration_minutes'    => $durationMin,
                // Approved by admin: keep qualitative teacher comment, mask embedded PII via sanitizer.
                'teacher_comment'     => $r['teacher_comment'] !== null ? McpPiiSanitizer::scrubFreeText((string) $r['teacher_comment']) : null,
                'topics'              => $topicsByRef[(int) $r['id']] ?? [],
            ];
        }

        return [
            'data'       => $items,
            'pagination' => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * Compare completed remedial referrals against student exam performance before vs after.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function referralEffectiveness(array $params = []): array
    {
        $this->requireStaffAnalytics();
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 120);
        if (!$this->tableExists('remedial_referrals') || !$this->tableExists('daily_sessions')) {
            return ['from' => $from, 'to' => $to, 'by_classroom' => [], 'before_after_samples' => []];
        }

        $db = $this->db();
        $hasClasses = $this->tableExists('tutoring_classrooms');
        $hasInstructors = $this->tableExists('instructors');
        $cJoin = $hasClasses ? 'LEFT JOIN tutoring_classrooms tc ON tc.id = rr.classroom_id' : '';
        $iJoin = ($hasClasses && $hasInstructors) ? 'LEFT JOIN instructors i ON i.id = tc.instructor_id' : '';
        $cCol = $hasClasses ? "COALESCE(tc.name, 'نامشخص')" : "'نامشخص'";
        $iCol = ($hasClasses && $hasInstructors) ? "COALESCE(i.name, 'نامشخص')" : "'نامشخص'";

        $rcWhere = ['ds.session_date BETWEEN :from AND :to'];
        $rcBind = ['from' => $from, 'to' => $to];
        $this->applyStudentScope($rcWhere, $rcBind, 'rr.student_id', 're_c');

        $stmt = $db->prepare(
            "SELECT rr.classroom_id, {$cCol} AS classroom_name, {$iCol} AS instructor_name,
                    COUNT(*) AS total,
                    SUM(CASE WHEN rr.status = 'completed' THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN rr.status = 'no_show' THEN 1 ELSE 0 END) AS no_show,
                    SUM(CASE WHEN rr.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled
               FROM remedial_referrals rr
               INNER JOIN daily_sessions ds ON ds.id = rr.daily_session_id
               {$cJoin}
               {$iJoin}
              WHERE " . implode(' AND ', $rcWhere) . "
              GROUP BY rr.classroom_id, {$cCol}, {$iCol}
              ORDER BY total DESC"
        );
        $stmt->execute($rcBind);
        $byClassroom = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tot = (int) $r['total'];
            $comp = (int) $r['completed'];
            $noShow = (int) $r['no_show'];
            $byClassroom[] = [
                'classroom_id'    => (int) $r['classroom_id'],
                'classroom_name'  => (string) $r['classroom_name'],
                'instructor_name' => (string) $r['instructor_name'],
                'total'           => $tot,
                'completed'       => $comp,
                'no_show'         => $noShow,
                'cancelled'       => (int) $r['cancelled'],
                'completion_rate' => $tot > 0 ? round(($comp / $tot) * 100, 1) : 0.0,
                'no_show_rate'    => $tot > 0 ? round(($noShow / $tot) * 100, 1) : 0.0,
            ];
        }

        // Before/after percentage comparison per classroom using classroom_lessons when available
        $samples = [];
        if ($this->tableExists('exam_results') && $this->tableExists('classroom_lessons')) {
            $rsWhere = ['ds.session_date BETWEEN :from AND :to', "rr.status = 'completed'"];
            $rsBind = ['from' => $from, 'to' => $to];
            $this->applyStudentScope($rsWhere, $rsBind, 'rr.student_id', 're_s');

            $refStmt = $db->prepare(
                "SELECT rr.id AS referral_id, rr.student_id, rr.classroom_id, ds.session_date,
                        {$cCol} AS classroom_name, {$iCol} AS instructor_name,
                        cl.standard_lesson
                   FROM remedial_referrals rr
                   INNER JOIN daily_sessions ds ON ds.id = rr.daily_session_id
                   INNER JOIN classroom_lessons cl ON cl.classroom_id = rr.classroom_id
                   {$cJoin}
                   {$iJoin}
                  WHERE " . implode(' AND ', $rsWhere) . "
                  ORDER BY ds.session_date DESC
                  LIMIT 150"
            );
            $refStmt->execute($rsBind);

            $beforeStmt = $db->prepare(
                'SELECT ROUND(AVG(percentage), 2) FROM exam_results
                  WHERE student_id = :sid AND subject = :subj AND exam_date <= :dt'
            );
            $afterStmt = $db->prepare(
                'SELECT ROUND(AVG(percentage), 2) FROM exam_results
                  WHERE student_id = :sid AND subject = :subj AND exam_date > :dt'
            );

            foreach ($refStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                $beforeStmt->execute(['sid' => (int) $rr['student_id'], 'subj' => (string) $rr['standard_lesson'], 'dt' => (string) $rr['session_date']]);
                $afterStmt->execute(['sid' => (int) $rr['student_id'], 'subj' => (string) $rr['standard_lesson'], 'dt' => (string) $rr['session_date']]);
                $before = $beforeStmt->fetchColumn();
                $after = $afterStmt->fetchColumn();
                if ($before !== false && $before !== null && $after !== false && $after !== null) {
                    $bVal = (float) $before;
                    $aVal = (float) $after;
                    $samples[] = [
                        'referral_id'     => (int) $rr['referral_id'],
                        'student_id'      => (int) $rr['student_id'],
                        'classroom_id'    => (int) $rr['classroom_id'],
                        'classroom_name'  => (string) $rr['classroom_name'],
                        'instructor_name' => (string) $rr['instructor_name'],
                        'lesson'          => (string) $rr['standard_lesson'],
                        'session_date'    => (string) $rr['session_date'],
                        'before_pct'      => $bVal,
                        'after_pct'       => $aVal,
                        'delta_pct'       => round($aVal - $bVal, 2),
                    ];
                }
            }
        }

        return [
            'from'                 => $from,
            'from_jalali'          => $this->jalali($from),
            'to'                   => $to,
            'to_jalali'            => $this->jalali($to),
            'by_classroom'         => $byClassroom,
            'before_after_samples' => $samples,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function studentAttendance(array $params = []): array
    {
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        $db = $this->db();
        $summary = ['present' => 0, 'absent' => 0, 'excused' => 0, 'total' => 0, 'attendance_rate' => 0.0];
        $byStudent = [];

        $this->assertRequestedStudentAllowed($params);
        if ($this->tableExists('daily_attendance') && $this->tableExists('students')) {
            $where = ['da.attendance_date BETWEEN :from AND :to', 'da.removed_at IS NULL', 'da.student_id IS NOT NULL'];
            $bind = ['from' => $from, 'to' => $to];
            $this->applyStudentScope($where, $bind, 'da.student_id', 'sa_s');
            if (isset($params['student_id']) && is_numeric($params['student_id'])) {
                $where[] = 'da.student_id = :student_id';
                $bind['student_id'] = (int) $params['student_id'];
            }
            if (isset($params['field']) && is_string($params['field']) && trim($params['field']) !== '') {
                $where[] = 'COALESCE(da.field, s.field) = :field';
                $bind['field'] = trim($params['field']);
            }
            $whereSql = implode(' AND ', $where);

            $stmt = $db->prepare(
                "SELECT da.student_id, s.name AS student_name, s.grade, s.field,
                        SUM(CASE WHEN da.status = 'present' THEN 1 ELSE 0 END) AS present_count,
                        SUM(CASE WHEN da.status = 'absent' THEN 1 ELSE 0 END) AS absent_count,
                        SUM(CASE WHEN da.status = 'excused' THEN 1 ELSE 0 END) AS excused_count
                   FROM daily_attendance da
                   INNER JOIN students s ON s.id = da.student_id
                  WHERE {$whereSql}
                  GROUP BY da.student_id, s.name, s.grade, s.field
                  ORDER BY absent_count DESC, s.name ASC
                  LIMIT 100"
            );
            $stmt->execute($bind);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $p = (int) $r['present_count'];
                $a = (int) $r['absent_count'];
                $e = (int) $r['excused_count'];
                $summary['present'] += $p;
                $summary['absent'] += $a;
                $summary['excused'] += $e;
                $tot = $p + $a + $e;
                $byStudent[] = [
                    'student_id'      => (int) $r['student_id'],
                    'student_name'    => (string) $r['student_name'],
                    'grade'           => (int) $r['grade'],
                    'field'           => $r['field'] !== null ? (string) $r['field'] : null,
                    'present_count'   => $p,
                    'absent_count'    => $a,
                    'excused_count'   => $e,
                    'attendance_rate' => $tot > 0 ? round(($p / $tot) * 100, 1) : 0.0,
                ];
            }
            $summary['total'] = $summary['present'] + $summary['absent'] + $summary['excused'];
            $summary['attendance_rate'] = $summary['total'] > 0
                ? round(($summary['present'] / $summary['total']) * 100, 1)
                : 0.0;
        }

        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
            'summary'     => $summary,
            'by_student'  => $byStudent,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function teacherAttendance(array $params = []): array
    {
        $this->requireAdminOps();
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null);
        if (!$this->tableExists('teacher_checkins') || !$this->tableExists('daily_sessions')) {
            return ['from' => $from, 'to' => $to, 'summary' => ['total' => 0, 'qr' => 0, 'manual' => 0], 'records' => []];
        }

        $db = $this->db();
        $where = ['ds.session_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        if (isset($params['instructor_id']) && is_numeric($params['instructor_id'])) {
            $where[] = 'tc.instructor_id = :instructor_id';
            $bind['instructor_id'] = (int) $params['instructor_id'];
        }
        if (isset($params['method']) && is_string($params['method']) && trim($params['method']) !== '') {
            $m = strtolower(trim($params['method']));
            if (!in_array($m, ['qr', 'manual'], true)) {
                throw new ApiException('مقدار method باید qr یا manual باشد', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'tc.method = :method';
            $bind['method'] = $m;
        }
        $whereSql = implode(' AND ', $where);

        $iJoin = $this->tableExists('instructors') ? 'LEFT JOIN instructors i ON i.id = tc.instructor_id' : '';
        $iCol = $this->tableExists('instructors') ? "COALESCE(i.name, 'نامشخص')" : "'نامشخص'";

        $stmt = $db->prepare(
            "SELECT tc.id, tc.daily_session_id, ds.session_date, tc.instructor_id,
                    {$iCol} AS instructor_name, tc.checked_in_at, tc.method, tc.reason
               FROM teacher_checkins tc
               INNER JOIN daily_sessions ds ON ds.id = tc.daily_session_id
               {$iJoin}
              WHERE {$whereSql}
              ORDER BY ds.session_date DESC, tc.checked_in_at DESC
              LIMIT 100"
        );
        $stmt->execute($bind);

        $qr = 0;
        $manual = 0;
        $records = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['method'] === 'qr') {
                $qr++;
            } else {
                $manual++;
            }
            $records[] = [
                'id'                  => (int) $r['id'],
                'daily_session_id'    => (int) $r['daily_session_id'],
                'session_date'        => (string) $r['session_date'],
                'session_date_jalali' => $this->jalali((string) $r['session_date']),
                'instructor_id'       => (int) $r['instructor_id'],
                'instructor_name'     => (string) $r['instructor_name'],
                'checked_in_at'       => $r['checked_in_at'] ?? null,
                'method'              => (string) $r['method'],
                'reason'              => $r['reason'] !== null ? McpPiiSanitizer::scrubFreeText((string) $r['reason']) : null,
            ];
        }

        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
            'summary'     => ['total' => count($records), 'qr' => $qr, 'manual' => $manual],
            'records'     => $records,
        ];
    }

    // --------------------------------------------------- Financial & Operations

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function tuitionSummary(array $params = []): array
    {
        $this->requireAdminOps();
        if (!$this->tableExists('tuition_terms') || !$this->tableExists('tuition_payments')) {
            return ['terms_count' => 0, 'total_billed' => 0, 'total_paid' => 0, 'total_remaining' => 0, 'overdue_terms_count' => 0, 'overdue_amount' => 0, 'by_method' => []];
        }

        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 180);
        $today = IranDay::today();
        $db = $this->db();

        $termStmt = $db->prepare(
            "SELECT t.id, t.amount, t.due_date, t.status, COALESCE(tp.paid_total, 0) AS paid_total
               FROM tuition_terms t
               LEFT JOIN (SELECT term_id, SUM(amount) AS paid_total FROM tuition_payments GROUP BY term_id) tp
                 ON tp.term_id = t.id
              WHERE t.due_date BETWEEN :from AND :to
                AND t.status <> 'cancelled'"
        );
        $termStmt->execute(['from' => $from, 'to' => $to]);

        $termsCount = 0;
        $totalBilled = 0;
        $totalPaid = 0;
        $overdueCount = 0;
        $overdueAmount = 0;
        foreach ($termStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $termsCount++;
            $amt = (int) $r['amount'];
            $paid = (int) $r['paid_total'];
            $remaining = max(0, $amt - $paid);
            $totalBilled += $amt;
            $totalPaid += $paid;
            if ($remaining > 0 && (string) $r['due_date'] < $today && (string) $r['status'] === 'open') {
                $overdueCount++;
                $overdueAmount += $remaining;
            }
        }

        $methodStmt = $db->prepare(
            "SELECT method,
                    COUNT(*) AS tx_count,
                    COALESCE(SUM(CASE WHEN kind = 'payment' THEN amount ELSE 0 END), 0) AS paid_amount,
                    COALESCE(SUM(CASE WHEN kind = 'reversal' THEN amount ELSE 0 END), 0) AS reversal_amount
               FROM tuition_payments
              WHERE paid_on BETWEEN :from AND :to
              GROUP BY method"
        );
        $methodStmt->execute(['from' => $from, 'to' => $to]);
        $byMethod = [];
        foreach ($methodStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $byMethod[] = [
                'method'          => (string) $m['method'],
                'tx_count'        => (int) $m['tx_count'],
                'paid_amount'     => (int) $m['paid_amount'],
                'reversal_amount' => (int) $m['reversal_amount'],
                'net_amount'      => (int) $m['paid_amount'] + (int) $m['reversal_amount'],
            ];
        }

        return [
            'from'                => $from,
            'from_jalali'         => $this->jalali($from),
            'to'                  => $to,
            'to_jalali'           => $this->jalali($to),
            'currency'            => 'toman',
            'terms_count'         => $termsCount,
            'total_billed'        => $totalBilled,
            'total_paid'          => $totalPaid,
            'total_remaining'     => max(0, $totalBilled - $totalPaid),
            'collection_rate'     => $totalBilled > 0 ? round(($totalPaid / $totalBilled) * 100, 1) : 0.0,
            'overdue_terms_count' => $overdueCount,
            'overdue_amount'      => $overdueAmount,
            'by_method'           => $byMethod,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{data: array<int, array<string, mixed>>, pagination: array<string, mixed>}
     */
    public function tuitionTerms(array $params = []): array
    {
        $this->requireAdminOps();
        if (!$this->tableExists('tuition_terms') || !$this->tableExists('tuition_payments') || !$this->tableExists('subscriptions') || !$this->tableExists('students')) {
            return ['data' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $today = IranDay::today();
        $db = $this->db();

        $where = ['1 = 1'];
        $bind = [];
        if (isset($params['student_id']) && is_numeric($params['student_id'])) {
            $where[] = 'sub.student_id = :student_id';
            $bind['student_id'] = (int) $params['student_id'];
        }
        if (isset($params['course_id']) && is_numeric($params['course_id'])) {
            $where[] = 'sub.course_id = :course_id';
            $bind['course_id'] = (int) $params['course_id'];
        }
        if (isset($params['status']) && is_string($params['status']) && trim($params['status']) !== '') {
            $st = strtolower(trim($params['status']));
            if (!in_array($st, ['open', 'closed', 'cancelled'], true)) {
                throw new ApiException('وضعیت ترم نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $where[] = 't.status = :status';
            $bind['status'] = $st;
        }
        if (isset($params['from']) && is_string($params['from']) && trim($params['from']) !== '') {
            $where[] = 't.due_date >= :from';
            $bind['from'] = $this->validateDate($params['from'], 'from');
        }
        if (isset($params['to']) && is_string($params['to']) && trim($params['to']) !== '') {
            $where[] = 't.due_date <= :to';
            $bind['to'] = $this->validateDate($params['to'], 'to');
        }
        $overdueOnly = isset($params['overdue_only']) && filter_var($params['overdue_only'], FILTER_VALIDATE_BOOLEAN);
        if ($overdueOnly) {
            $where[] = "t.status = 'open'";
            $where[] = 't.due_date < :today';
            $where[] = '(t.amount - COALESCE(tp.paid_total, 0)) > 0';
            $bind['today'] = $today;
        }
        $whereSql = implode(' AND ', $where);
        $courseJoin = $this->tableExists('courses') ? 'LEFT JOIN courses c ON c.id = sub.course_id' : '';
        $courseCol = $this->tableExists('courses') ? "COALESCE(c.name, 'نامشخص')" : "'نامشخص'";

        $baseFrom = "FROM tuition_terms t
                     INNER JOIN subscriptions sub ON sub.id = t.subscription_id
                     INNER JOIN students s ON s.id = sub.student_id
                     {$courseJoin}
                     LEFT JOIN (SELECT term_id, SUM(amount) AS paid_total FROM tuition_payments GROUP BY term_id) tp
                       ON tp.term_id = t.id";

        $countStmt = $db->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($bind);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT t.id, sub.student_id, s.name AS student_name, s.grade, s.field,
                    sub.course_id, {$courseCol} AS course_name,
                    t.term_number, t.start_date, t.end_date, t.due_date,
                    t.amount, COALESCE(tp.paid_total, 0) AS paid_total, t.status, t.adjustment_reason
               {$baseFrom}
              WHERE {$whereSql}
              ORDER BY t.due_date ASC, t.id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $amount = (int) $r['amount'];
            $paid = (int) $r['paid_total'];
            $remaining = $amount - $paid;
            $dueDate = (string) $r['due_date'];
            $items[] = [
                'id'                => (int) $r['id'],
                'student_id'        => (int) $r['student_id'],
                'student_name'      => (string) $r['student_name'],
                'grade'             => (int) $r['grade'],
                'field'             => $r['field'] !== null ? (string) $r['field'] : null,
                'course_id'         => (int) $r['course_id'],
                'course_name'       => (string) $r['course_name'],
                'term_number'       => (int) $r['term_number'],
                'start_date'        => (string) $r['start_date'],
                'end_date'          => (string) $r['end_date'],
                'due_date'          => $dueDate,
                'due_date_jalali'   => $this->jalali($dueDate),
                'amount'            => $amount,
                'paid_total'        => $paid,
                'remaining'         => $remaining,
                'is_overdue'        => $remaining > 0 && $dueDate < $today && $r['status'] === 'open',
                'status'            => (string) $r['status'],
                'adjustment_reason' => $r['adjustment_reason'] !== null ? McpPiiSanitizer::scrubFreeText((string) $r['adjustment_reason']) : null,
            ];
        }

        return [
            'data'       => $items,
            'pagination' => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function appointments(array $params = []): array
    {
        $this->requireAppointmentsAccess();
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 30);
        if (!$this->tableExists('appointments') || !$this->tableExists('students')) {
            return ['from' => $from, 'to' => $to, 'by_status' => [], 'items' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $db = $this->db();

        $where = ['a.appointment_date BETWEEN :from AND :to'];
        $bind = ['from' => $from, 'to' => $to];
        if (isset($params['student_id']) && is_numeric($params['student_id'])) {
            $where[] = 'a.student_id = :student_id';
            $bind['student_id'] = (int) $params['student_id'];
        }
        if (isset($params['status']) && is_string($params['status']) && trim($params['status']) !== '') {
            $where[] = 'a.status = :status';
            $bind['status'] = trim($params['status']);
        }
        $whereSql = implode(' AND ', $where);

        $stStmt = $db->prepare(
            "SELECT a.status, COUNT(*) AS cnt FROM appointments a WHERE {$whereSql} GROUP BY a.status"
        );
        $stStmt->execute($bind);
        $byStatus = [];
        $total = 0;
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $cnt = (int) $sr['cnt'];
            $byStatus[(string) $sr['status']] = $cnt;
            $total += $cnt;
        }

        $stmt = $db->prepare(
            "SELECT a.id, a.student_id, s.name AS student_name, s.grade, s.field,
                    a.appointment_date, a.start_time, a.end_time, a.status, a.type, a.description
               FROM appointments a
               INNER JOIN students s ON s.id = a.student_id
              WHERE {$whereSql}
              ORDER BY a.appointment_date DESC, a.start_time DESC, a.id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items[] = [
                'id'               => (int) $r['id'],
                'student_id'       => (int) $r['student_id'],
                'student_name'     => (string) $r['student_name'],
                'grade'            => (int) $r['grade'],
                'field'            => $r['field'] !== null ? (string) $r['field'] : null,
                'appointment_date' => (string) $r['appointment_date'],
                'date_jalali'      => $this->jalali((string) $r['appointment_date']),
                'start_time'       => (string) $r['start_time'],
                'end_time'         => $r['end_time'] !== null ? (string) $r['end_time'] : null,
                'status'           => (string) $r['status'],
                'type'             => $r['type'] !== null ? (string) $r['type'] : null,
                'description'      => $r['description'] !== null ? McpPiiSanitizer::scrubFreeText((string) $r['description']) : null,
            ];
        }

        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
            'by_status'   => $byStatus,
            'items'       => $items,
            'pagination'  => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function activityLogs(array $params = []): array
    {
        $this->requireAdminOps();
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 30);
        if (!$this->tableExists('staff_activity_logs')) {
            return ['from' => $from, 'to' => $to, 'total_logs' => 0, 'by_role' => [], 'by_module' => [], 'recent' => [], 'pagination' => Pagination::build(1, self::DEFAULT_PER_PAGE, 0)];
        }

        [$page, $perPage, $offset] = $this->resolvePaging($params);
        $db = $this->db();

        $where = ['created_at >= :from_dt AND created_at < :to_dt'];
        $bind = [
            'from_dt' => IranDay::dayBoundsUtc($from)['start'],
            'to_dt'   => IranDay::dayBoundsUtc($to)['end'],
        ];
        if (isset($params['role']) && is_string($params['role']) && trim($params['role']) !== '') {
            $role = strtolower(trim($params['role']));
            if (!in_array($role, ['admin', 'supporter', 'teacher', 'internal_manager'], true)) {
                throw new ApiException('نقش نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $where[] = 'actor_role = :role';
            $bind['role'] = $role;
        }
        if (isset($params['module']) && is_string($params['module']) && trim($params['module']) !== '') {
            $where[] = 'module = :module';
            $bind['module'] = strtolower(trim($params['module']));
        }
        $whereSql = implode(' AND ', $where);

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM staff_activity_logs WHERE {$whereSql}");
        $cntStmt->execute($bind);
        $total = (int) $cntStmt->fetchColumn();

        $rStmt = $db->prepare("SELECT actor_role, COUNT(*) AS cnt FROM staff_activity_logs WHERE {$whereSql} GROUP BY actor_role");
        $rStmt->execute($bind);
        $byRole = [];
        foreach ($rStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byRole[(string) $r['actor_role']] = (int) $r['cnt'];
        }

        $mStmt = $db->prepare("SELECT module, COUNT(*) AS cnt FROM staff_activity_logs WHERE {$whereSql} GROUP BY module ORDER BY cnt DESC");
        $mStmt->execute($bind);
        $byModule = [];
        foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $byModule[] = ['module' => (string) $m['module'], 'count' => (int) $m['cnt']];
        }

        // Explicitly omit ip_address; scrub summary and details JSON via McpPiiSanitizer.
        $lStmt = $db->prepare(
            "SELECT id, actor_user_id, actor_role, actor_name, module, action,
                    target_type, target_id, summary, http_method, endpoint, status_code, details, created_at
               FROM staff_activity_logs
              WHERE {$whereSql}
              ORDER BY id DESC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($bind as $k => $v) {
            $lStmt->bindValue(':' . $k, $v);
        }
        $lStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $lStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $lStmt->execute();

        $recent = [];
        foreach ($lStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $details = null;
            if (!empty($row['details']) && is_string($row['details'])) {
                $decoded = json_decode($row['details'], true);
                if (is_array($decoded)) {
                    $details = McpPiiSanitizer::sanitizeActivityDetails($decoded);
                }
            }
            $recent[] = [
                'id'                => (int) $row['id'],
                'actor_user_id'     => (int) $row['actor_user_id'],
                'actor_role'        => (string) $row['actor_role'],
                'actor_name'        => $row['actor_name'] !== null ? (string) $row['actor_name'] : null,
                'module'            => (string) $row['module'],
                'action'            => (string) $row['action'],
                'target_type'       => $row['target_type'] !== null ? (string) $row['target_type'] : null,
                'target_id'         => $row['target_id'] !== null ? (string) $row['target_id'] : null,
                'summary'           => (string) McpPiiSanitizer::scrubFreeText((string) $row['summary']),
                'http_method'       => (string) $row['http_method'],
                'endpoint'          => (string) $row['endpoint'],
                'status_code'       => (int) $row['status_code'],
                'details'           => $details,
                'created_at'        => (string) $row['created_at'],
                'created_at_jalali' => $this->jalali((string) $row['created_at']),
            ];
        }

        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
            'total_logs'  => $total,
            'by_role'     => $byRole,
            'by_module'   => $byModule,
            'recent'      => $recent,
            'pagination'  => Pagination::build($page, $perPage, $total),
        ];
    }

    /**
     * Aggregate SMS delivery stats without ever reading receptor, text, or provider_msg_id.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function smsStats(array $params = []): array
    {
        $this->requireAdminOps();
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, 30);
        if (!$this->tableExists('sms_log')) {
            return ['from' => $from, 'to' => $to, 'total_messages' => 0, 'total_segments' => 0, 'total_cost' => 0.0, 'by_status' => [], 'by_purpose' => [], 'by_provider' => []];
        }

        $db = $this->db();
        $where = ['created_at >= :from_dt AND created_at < :to_dt'];
        $bind = [
            'from_dt' => IranDay::dayBoundsUtc($from)['start'],
            'to_dt'   => IranDay::dayBoundsUtc($to)['end'],
        ];
        if (isset($params['purpose']) && is_string($params['purpose']) && trim($params['purpose']) !== '') {
            $where[] = 'purpose = :purpose';
            $bind['purpose'] = trim($params['purpose']);
        }
        $whereSql = implode(' AND ', $where);

        $totStmt = $db->prepare(
            "SELECT COUNT(*) AS total_messages,
                    COALESCE(SUM(segments), 0) AS total_segments,
                    COALESCE(SUM(provider_cost), 0) AS total_cost
               FROM sms_log
              WHERE {$whereSql}"
        );
        $totStmt->execute($bind);
        $tot = $totStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $stStmt = $db->prepare(
            "SELECT status, COUNT(*) AS cnt, COALESCE(SUM(segments), 0) AS segments
               FROM sms_log WHERE {$whereSql} GROUP BY status"
        );
        $stStmt->execute($bind);
        $byStatus = [];
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byStatus[(string) $r['status']] = [
                'count'    => (int) $r['cnt'],
                'segments' => (int) $r['segments'],
            ];
        }

        $pStmt = $db->prepare(
            "SELECT purpose, COUNT(*) AS cnt, COALESCE(SUM(segments), 0) AS segments,
                    COALESCE(SUM(provider_cost), 0) AS cost,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count
               FROM sms_log WHERE {$whereSql}
              GROUP BY purpose ORDER BY cnt DESC"
        );
        $pStmt->execute($bind);
        $byPurpose = [];
        foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byPurpose[] = [
                'purpose'      => (string) $r['purpose'],
                'count'        => (int) $r['cnt'],
                'segments'     => (int) $r['segments'],
                'cost'         => (float) $r['cost'],
                'failed_count' => (int) $r['failed_count'],
            ];
        }

        $prStmt = $db->prepare(
            "SELECT provider, COUNT(*) AS cnt, COALESCE(SUM(provider_cost), 0) AS cost
               FROM sms_log WHERE {$whereSql} GROUP BY provider ORDER BY cnt DESC"
        );
        $prStmt->execute($bind);
        $byProvider = [];
        foreach ($prStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byProvider[] = [
                'provider' => (string) $r['provider'],
                'count'    => (int) $r['cnt'],
                'cost'     => (float) $r['cost'],
            ];
        }

        return [
            'from'           => $from,
            'from_jalali'    => $this->jalali($from),
            'to'             => $to,
            'to_jalali'      => $this->jalali($to),
            'total_messages' => (int) ($tot['total_messages'] ?? 0),
            'total_segments' => (int) ($tot['total_segments'] ?? 0),
            'total_cost'     => (float) ($tot['total_cost'] ?? 0),
            'by_status'      => $byStatus,
            'by_purpose'     => $byPurpose,
            'by_provider'    => $byProvider,
        ];
    }

    // ------------------------------------------- Lernito Question Analytics

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function difficultyAnalytics(array $params = []): array
    {
        $this->assertRequestedStudentAllowed($params);
        if (isset($params['exam_session_id']) && is_numeric($params['exam_session_id'])) {
            $this->assertExamSessionAllowed((int) $params['exam_session_id']);
        }
        if ($this->actor !== null && $this->actor->allowedStudentIds !== null) {
            $params['allowed_student_ids'] = $this->actor->allowedStudentIds;
        }
        return (new QuestionAnalyticsService($this->db, $this->catalog))->difficultyBreakdown($params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function referenceAnalytics(array $params = []): array
    {
        $this->assertRequestedStudentAllowed($params);
        if (isset($params['exam_session_id']) && is_numeric($params['exam_session_id'])) {
            $this->assertExamSessionAllowed((int) $params['exam_session_id']);
        }
        if ($this->actor !== null && $this->actor->allowedStudentIds !== null) {
            $params['allowed_student_ids'] = $this->actor->allowedStudentIds;
        }
        return (new QuestionAnalyticsService($this->db, $this->catalog))->referenceBreakdown($params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function shelfDifficultyProfile(array $params = []): array
    {
        if (isset($params['exam_session_id']) && is_numeric($params['exam_session_id'])) {
            $this->assertExamSessionAllowed((int) $params['exam_session_id']);
        } elseif (isset($params['shelf_id']) && is_numeric($params['shelf_id'])) {
            $this->assertShelfAllowed((int) $params['shelf_id']);
        }
        return (new QuestionAnalyticsService($this->db, $this->catalog))->shelfDifficultyProfile($params);
    }
}
