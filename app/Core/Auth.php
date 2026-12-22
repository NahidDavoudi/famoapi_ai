<?php

namespace App\Core;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class Auth
{
    private static string $algorithm = 'HS256';

    public static function encode(array $user): string
    {
        $secret = $_ENV['JWT_SECRET'] ?? '';
        if ($secret === '') {
            throw new \RuntimeException('JWT_SECRET is not configured', 500);
        }
        $ttl = (int) ($_ENV['JWT_TTL'] ?? 86400);
        $now = time();

        // Each issued session token carries a unique `jti` for Redis blacklisting on logout,
        // `typ` ('access'), and `two_fa_verified` (true only after passing the 2FA verification step).
        $payload = [
            'jti'             => $user['jti'] ?? bin2hex(random_bytes(16)),
            'typ'             => $user['typ'] ?? 'access',
            'sub'             => $user['id'],
            'role'            => $user['role'],
            'student_id'      => isset($user['student_id']) ? (int) $user['student_id'] : null,
            'instructor_id'   => isset($user['instructor_id']) ? (int) $user['instructor_id'] : null,
            'two_fa_verified' => (bool) ($user['two_fa_verified'] ?? false),
            'iat'             => $now,
            'exp'             => $now + $ttl,
        ];

        if (isset($user['amr']) && is_array($user['amr'])) {
            $payload['amr'] = array_values($user['amr']);
        }

        return JWT::encode($payload, $secret, self::$algorithm);
    }

    /**
     * Encode an impersonation token (15 min TTL, read-only, typ=impersonation).
     * @param array{
     *     admin_id: int,
     *     target_id: int,
     *     target_role: string,
     *     target_student_id?: int|null,
     *     target_instructor_id?: int|null,
     *     scope: string,
     *     panel: string
     * } $data
     */
    public static function encodeImpersonation(array $data): string
    {
        $secret = $_ENV['JWT_SECRET'] ?? '';
        if ($secret === '') {
            throw new \RuntimeException('JWT_SECRET is not configured', 500);
        }
        $ttl = (int) ($_ENV['JWT_IMP_TTL'] ?? 900); // 15 minutes default
        $now = time();

        $payload = [
            'jti'             => bin2hex(random_bytes(16)),
            'typ'             => 'impersonation',
            'sub'             => $data['target_id'],
            'role'            => $data['target_role'],
            'student_id'      => $data['target_student_id'] ?? null,
            'instructor_id'   => $data['target_instructor_id'] ?? null,
            'two_fa_verified' => true,
            'imp'             => [
                'admin_id'    => $data['admin_id'],
                'target_id'   => $data['target_id'],
                'target_role' => $data['target_role'],
                'scope'       => $data['scope'] ?? 'read_only',
                'panel'       => $data['panel'] ?? '',
            ],
            'iat'             => $now,
            'exp'             => $now + $ttl,
        ];

        return JWT::encode($payload, $secret, self::$algorithm);
    }

    public static function decode(string $token): object
    {
        $secret = $_ENV['JWT_SECRET'] ?? '';
        if ($secret === '') {
            throw new \RuntimeException('JWT_SECRET is not configured', 500);
        }
        return JWT::decode($token, new Key($secret, self::$algorithm));
    }

    public static function encodeWithKey(array $claims, string $key, int $ttlSeconds): string
    {
        $payload = $claims + ['iat' => time(), 'exp' => time() + $ttlSeconds];
        return JWT::encode($payload, $key, self::$algorithm);
    }

    public static function decodeWithKey(string $token, string $key): object
    {
        return JWT::decode($token, new Key($key, self::$algorithm));
    }

    /**
     * Check if decoded token is an impersonation token.
     */
    public static function isImpersonation(object $claims): bool
    {
        return ($claims->typ ?? '') === 'impersonation';
    }

    /**
     * Get impersonation data from token claims.
     * @return array{admin_id: int, target_id: int, target_role: string, scope: string, panel: string}|null
     */
    public static function getImpersonationData(object $claims): ?array
    {
        if (!self::isImpersonation($claims)) {
            return null;
        }
        $imp = $claims->imp ?? null;
        if (!is_object($imp)) {
            return null;
        }
        return [
            'admin_id'    => (int) ($imp->admin_id ?? 0),
            'target_id'   => (int) ($imp->target_id ?? 0),
            'target_role' => (string) ($imp->target_role ?? ''),
            'scope'       => (string) ($imp->scope ?? 'read_only'),
            'panel'       => (string) ($imp->panel ?? ''),
        ];
    }
}