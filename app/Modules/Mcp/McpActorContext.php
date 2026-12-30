<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\ApiException;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolved actor context for multi-role MCP requests (admin, internal_manager, supporter, student).
 *
 * Trust boundary:
 * - Service-key middleware verifies that the request comes from `famo-mcp`.
 * - `X-Mcp-Actor-Id` identifies the end-user; `X-Mcp-Actor-Role` is only a consistency check.
 * - Role, active flag, and supporter/student scope are ALWAYS re-loaded from the database
 *   on every request; headers are never trusted blindly for authorization.
 * - When `X-Mcp-Actor-Id` header is absent (e.g. local stdio CLI or legacy unit tests),
 *   defaults to unrestricted service-admin context.
 */
final class McpActorContext
{
    public const HEADER_ACTOR_ID = 'X-Mcp-Actor-Id';
    public const HEADER_ACTOR_ROLE = 'X-Mcp-Actor-Role';

    public const ROLE_ADMIN = 'admin';
    public const ROLE_INTERNAL_MANAGER = 'internal_manager';
    public const ROLE_SUPPORTER = 'supporter';
    public const ROLE_STUDENT = 'student';

    public const ALLOWED_ROLES = [
        self::ROLE_ADMIN,
        self::ROLE_INTERNAL_MANAGER,
        self::ROLE_SUPPORTER,
        self::ROLE_STUDENT,
    ];

    /**
     * @param array<int>|null $allowedStudentIds Null means unrestricted (admin / internal_manager).
     */
    public function __construct(
        public readonly ?int $userId,
        public readonly string $role,
        public readonly ?int $supporterId = null,
        public readonly ?array $allowedStudentIds = null,
        public readonly ?int $studentId = null,
    ) {
    }

    public static function serviceAdmin(): self
    {
        return new self(null, self::ROLE_ADMIN, null, null);
    }

    public static function resolve(ServerRequestInterface $request, PDO $db): self
    {
        if (!$request->hasHeader(self::HEADER_ACTOR_ID)) {
            return self::serviceAdmin();
        }

        $rawId = trim($request->getHeaderLine(self::HEADER_ACTOR_ID));
        if ($rawId === '' || !ctype_digit($rawId)) {
            throw new ApiException('شناسه کاربر MCP نامعتبر است', 403, 'FORBIDDEN');
        }
        $userId = (int) $rawId;
        if ($userId <= 0) {
            throw new ApiException('شناسه کاربر MCP نامعتبر است', 403, 'FORBIDDEN');
        }

        if (!self::tableExists($db, 'users')) {
            throw new ApiException('اعتبارسنجی کاربر MCP امکان‌پذیر نیست', 403, 'FORBIDDEN');
        }

        $stmt = $db->prepare(
            'SELECT id, role, is_active, linked_id FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new ApiException('کاربر MCP یافت نشد', 403, 'FORBIDDEN');
        }

        if (((int) ($user['is_active'] ?? 0)) !== 1) {
            throw new ApiException('حساب کاربر MCP غیرفعال است', 403, 'FORBIDDEN');
        }

        $dbRole = strtolower(trim((string) ($user['role'] ?? '')));
        if (!in_array($dbRole, self::ALLOWED_ROLES, true)) {
            throw new ApiException('نقش کاربر برای دسترسی به MCP مجاز نیست', 403, 'FORBIDDEN');
        }

        $rawHeaderRole = strtolower(trim($request->getHeaderLine(self::HEADER_ACTOR_ROLE)));
        if ($rawHeaderRole !== '' && $rawHeaderRole !== $dbRole) {
            throw new ApiException('نقش ارسالی با نقش ثبت‌شده کاربر همخوانی ندارد', 403, 'FORBIDDEN');
        }

        if ($dbRole === self::ROLE_STUDENT) {
            $linkedId = isset($user['linked_id']) && is_numeric($user['linked_id']) ? (int) $user['linked_id'] : 0;
            if ($linkedId <= 0) {
                throw new ApiException('حساب کاربری دانش‌آموز به پروندهٔ دانش‌آموز متصل نیست', 403, 'FORBIDDEN');
            }
            if (self::tableExists($db, 'students')) {
                $stStmt = $db->prepare('SELECT is_active FROM students WHERE id = :id LIMIT 1');
                $stStmt->execute(['id' => $linkedId]);
                $stActive = $stStmt->fetchColumn();
                if ($stActive === false || ((int) $stActive) !== 1) {
                    throw new ApiException('پروندهٔ دانش‌آموز غیرفعال است', 403, 'FORBIDDEN');
                }
            }
            return new self($userId, self::ROLE_STUDENT, null, [$linkedId], $linkedId);
        }

        if ($dbRole !== self::ROLE_SUPPORTER) {
            return new self($userId, $dbRole, null, null);
        }

        $linkedId = isset($user['linked_id']) && is_numeric($user['linked_id']) ? (int) $user['linked_id'] : 0;
        if ($linkedId <= 0) {
            return new self($userId, self::ROLE_SUPPORTER, null, []);
        }

        if (self::tableExists($db, 'supporters')) {
            $spStmt = $db->prepare('SELECT id FROM supporters WHERE id = :id AND is_active = 1 LIMIT 1');
            $spStmt->execute(['id' => $linkedId]);
            if ($spStmt->fetchColumn() === false) {
                return new self($userId, self::ROLE_SUPPORTER, null, []);
            }
        }

        $studentIds = self::loadSupporterStudentIds($db, $linkedId);
        return new self($userId, self::ROLE_SUPPORTER, $linkedId, $studentIds);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isInternalManager(): bool
    {
        return $this->role === self::ROLE_INTERNAL_MANAGER;
    }

    public function isSupporter(): bool
    {
        return $this->role === self::ROLE_SUPPORTER;
    }

    public function isStudent(): bool
    {
        return $this->role === self::ROLE_STUDENT;
    }

    public function canAccessAdminOps(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function canAccessAppointments(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_INTERNAL_MANAGER], true);
    }

    public function canAccessStaffAnalytics(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_INTERNAL_MANAGER, self::ROLE_SUPPORTER], true);
    }

    public function canAccessExamBuilder(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_INTERNAL_MANAGER, self::ROLE_SUPPORTER], true);
    }

    public function isStudentAllowed(int $studentId): bool
    {
        if ($this->allowedStudentIds === null) {
            return true;
        }
        return in_array($studentId, $this->allowedStudentIds, true);
    }

    public function assertStudentAllowed(int $studentId): void
    {
        if (!$this->isStudentAllowed($studentId)) {
            throw new ApiException('دسترسی به اطلاعات این دانش‌آموز برای شما مجاز نیست', 403, 'FORBIDDEN');
        }
    }

    /**
     * Build a MySQL native-prepare-safe SQL IN clause with unique named placeholders.
     *
     * @return array{0: string, 1: array<string, int>} [sqlCondition, bindParamsWithoutColon]
     */
    public function sqlInClause(string $column, string $prefix = 'scope_sid'): array
    {
        if ($this->allowedStudentIds === null) {
            return ['1 = 1', []];
        }
        if ($this->allowedStudentIds === []) {
            return ['1 = 0', []];
        }

        $placeholders = [];
        $bind = [];
        foreach ($this->allowedStudentIds as $idx => $sid) {
            $key = "{$prefix}_{$idx}";
            $placeholders[] = ":{$key}";
            $bind[$key] = $sid;
        }
        return ["{$column} IN (" . implode(', ', $placeholders) . ')', $bind];
    }

    /**
     * @return array<int>
     */
    private static function loadSupporterStudentIds(PDO $db, int $supporterId): array
    {
        $hasStudents = self::tableExists($db, 'students');
        $hasAssignments = self::tableExists($db, 'student_supporter_assignments');
        if (!$hasStudents && !$hasAssignments) {
            return [];
        }

        $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
        $textType = $driver === 'sqlite' ? 'TEXT' : 'CHAR';
        $sidStr = (string) $supporterId;

        if ($hasAssignments && $hasStudents) {
            $stmt = $db->prepare(
                "SELECT DISTINCT student_id FROM student_supporter_assignments
                  WHERE supporter_id = :ssa_sid AND is_active = 1
                 UNION
                 SELECT s.id AS student_id FROM students s
                  WHERE s.supporter_id IS NOT NULL
                    AND TRIM(CAST(s.supporter_id AS {$textType})) = :s_sid_str
                    AND NOT EXISTS (
                        SELECT 1 FROM student_supporter_assignments ssa2
                         WHERE ssa2.student_id = s.id AND ssa2.is_active = 1
                    )"
            );
            $stmt->execute([
                'ssa_sid'   => $supporterId,
                's_sid_str' => $sidStr,
            ]);
        } elseif ($hasAssignments) {
            $stmt = $db->prepare(
                'SELECT DISTINCT student_id FROM student_supporter_assignments
                  WHERE supporter_id = :ssa_sid AND is_active = 1'
            );
            $stmt->execute(['ssa_sid' => $supporterId]);
        } else {
            $stmt = $db->prepare(
                "SELECT id AS student_id FROM students
                  WHERE supporter_id IS NOT NULL
                    AND TRIM(CAST(supporter_id AS {$textType})) = :s_sid_str"
            );
            $stmt->execute(['s_sid_str' => $sidStr]);
        }

        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $val = (int) $raw;
            if ($val > 0) {
                $ids[$val] = $val;
            }
        }
        $result = array_values($ids);
        sort($result);
        return $result;
    }

    private static function tableExists(PDO $db, string $table): bool
    {
        try {
            $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1");
            } else {
                $stmt = $db->prepare(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1'
                );
            }
            $stmt->execute(['t' => $table]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }
}
