<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\RedisClient;
use App\Modules\Auth\User;

/**
 * Impersonation service: manages one-time codes, token issuance, and validation.
 *
 * - One-time code stored in Redis with short TTL (60s), consumed atomically.
 * - Impersonation JWT: typ=impersonation, 15 min TTL, read-only scope.
 * - Admin allowlist via ADMIN_IMPERSONATION_USER_IDS env var.
 * - Target must not be admin, must exist and be active.
 * - Fail-closed if Redis unavailable.
 */
final class ImpersonationService
{
    private const CODE_TTL_SECONDS = 60;
    private const CODE_PREFIX = 'imp:code:';
    private const ALLOWED_TARGET_ROLES = ['student', 'supporter', 'teacher', 'internal_manager'];

    /**
     * Check if admin user ID is in the impersonation allowlist.
     */
    public static function isAdminAllowed(int $adminId): bool
    {
        $rawAllowList = $_ENV['ADMIN_IMPERSONATION_USER_IDS']
            ?? getenv('ADMIN_IMPERSONATION_USER_IDS')
            ?: '';
        $allowList = array_values(array_filter(array_map(
            'intval',
            explode(',', (string) $rawAllowList)
        ), static fn ($id) => $id > 0));

        if ($allowList === []) {
            return false;
        }

        return in_array($adminId, $allowList, true);
    }

    /**
     * Validate target user for impersonation.
     * @return array{id: int, role: string, student_id: ?int, instructor_id: ?int, full_name: ?string}
     */
    public static function validateTarget(int $targetId): array
    {
        $user = User::findById($targetId);
        if (!$user) {
            throw new ApiException('کاربر هدف یافت نشد', 404, 'TARGET_NOT_FOUND');
        }

        if (isset($user['is_active']) && (int) $user['is_active'] === 0) {
            throw new ApiException('حساب کاربری هدف غیرفعال است', 403, 'TARGET_INACTIVE');
        }

        $role = strtolower((string) ($user['role'] ?? ''));
        if ($role === 'admin') {
            throw new ApiException('ایمپرسونیشن ادمین مجاز نیست', 403, 'TARGET_ADMIN_FORBIDDEN');
        }

        if (!in_array($role, self::ALLOWED_TARGET_ROLES, true)) {
            throw new ApiException('نقش کاربر هدف برای ایمپرسونیشن مجاز نیست', 403, 'TARGET_ROLE_FORBIDDEN');
        }

        return [
            'id'              => (int) $user['id'],
            'role'            => $role,
            'student_id'      => $role === 'student' ? (int) ($user['linked_id'] ?? 0) : null,
            'instructor_id'   => $role === 'teacher' ? (int) ($user['linked_id'] ?? 0) : null,
            'full_name'       => $user['full_name'] ?? null,
        ];
    }

    /**
     * Generate a one-time code for impersonation start.
     * Returns the code and the exchange URL fragment.
     * @return array{code: string, fragment: string}
     */
    public static function generateCode(int $adminId, int $targetId, string $targetPanel): array
    {
        if (!RedisClient::isAvailable()) {
            self::logRedisUnavailable('generateCode');
            throw new ApiException('سرویس ایمپرسونیشن در دسترس نیست (Redis)', 503, 'REDIS_UNAVAILABLE');
        }

        $code = bin2hex(random_bytes(16)); // 32 hex chars
        $key = self::CODE_PREFIX . $code;
        $payload = json_encode([
            'admin_id'     => $adminId,
            'target_id'    => $targetId,
            'target_panel' => $targetPanel,
            'created_at'   => gmdate('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);

        $ok = RedisClient::setex($key, self::CODE_TTL_SECONDS, $payload);
        if (!$ok) {
            throw new ApiException('ذخیره کد یک‌بارمصرف ناموفق بود', 500, 'CODE_STORE_FAILED');
        }

        // Fragment-only URL (not query param) for security
        $fragment = '#/impersonation/exchange?code=' . $code;
        return ['code' => $code, 'fragment' => $fragment];
    }

    /**
     * Atomically consume a one-time code.
     * Returns payload on success, null if not found/expired/already used.
     * @return array{admin_id: int, target_id: int, target_panel: string}|null
     */
    public static function consumeCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        if (!RedisClient::isAvailable()) {
            self::logRedisUnavailable('consumeCode');
            // Fail-closed: treat as unavailable
            throw new ApiException('سرویس ایمپرسونیشن در دسترس نیست (Redis)', 503, 'REDIS_UNAVAILABLE');
        }

        $key = self::CODE_PREFIX . $code;
        // Lua script for atomic get+del
        $script = "
            local val = redis.call('GET', KEYS[1])
            if val then
                redis.call('DEL', KEYS[1])
            end
            return val
        ";
        $result = RedisClient::eval($script, [$key]);

        if ($result === null || $result === false || $result === '') {
            return null;
        }

        $payload = json_decode((string) $result, true);
        if (!is_array($payload)) {
            return null;
        }

        return [
            'admin_id'     => (int) ($payload['admin_id'] ?? 0),
            'target_id'    => (int) ($payload['target_id'] ?? 0),
            'target_panel' => (string) ($payload['target_panel'] ?? ''),
        ];
    }

    /**
     * Issue an impersonation JWT after code exchange.
     * @return array{token: string, expires_in: int, target: array}
     */
    public static function issueToken(int $adminId, int $targetId, string $targetRole, ?int $targetStudentId, ?int $targetInstructorId, string $targetPanel): array
    {
        $token = Auth::encodeImpersonation([
            'admin_id'              => $adminId,
            'target_id'             => $targetId,
            'target_role'           => $targetRole,
            'target_student_id'     => $targetStudentId,
            'target_instructor_id'  => $targetInstructorId,
            'scope'                 => 'read_only',
            'panel'                 => $targetPanel,
        ]);

        $ttl = (int) ($_ENV['JWT_IMP_TTL'] ?? 900);

        return [
            'token'      => $token,
            'expires_in' => $ttl,
            'target'     => [
                'id'   => $targetId,
                'role' => $targetRole,
                'panel'=> $targetPanel,
            ],
        ];
    }

    /**
     * Revoke impersonation token by blacklisting its jti.
     */
    public static function revokeToken(string $token): bool
    {
        try {
            $claims = Auth::decode($token);
        } catch (\Throwable) {
            return false;
        }

        if (!Auth::isImpersonation($claims)) {
            return false;
        }

        $jti = $claims->jti ?? '';
        if ($jti === '') {
            return false;
        }

        if (!RedisClient::isAvailable()) {
            self::logRedisUnavailable('revokeToken');
            return false;
        }

        return JwtRevocation::blacklistClaims($claims);
    }

    /**
     * Get allowed target panels for a role (used by frontend to validate).
     * @return string[]
     */
    public static function getAllowedPanelsForRole(string $role): array
    {
        return match (strtolower($role)) {
            'student'           => ['dash'],
            'teacher'           => ['teacher'],
            'supporter'         => ['admin', 'manager', 'plan'],
            'internal_manager'  => ['manager', 'shelf', 'teacher', 'plan'],
            default             => [],
        };
    }

    private static function logRedisUnavailable(string $context): void
    {
        $line = sprintf(
            '[%s] [CRITICAL] ImpersonationService::%s skipped while Redis unavailable',
            gmdate('Y-m-d H:i:s'),
            $context
        );
        error_log($line . PHP_EOL, 3, __DIR__ . '/../../../storage/logs/app.log');
        RedisClient::writeCriticalLog($line);
    }
}