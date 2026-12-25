<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Strictly guarded local-development authentication & outbound-SMS safety helper.
 *
 * Security invariants:
 * - Local fixed OTP is ONLY active when ALL conditions hold simultaneously:
 *   1. APP_ENV is explicitly 'local' or 'development' (empty/unset/production/staging/testing => FALSE).
 *   2. No production domain ('famoacademy.ir') appears in HTTP_HOST, SERVER_NAME, API_URL, or PUBLIC_SITE_URL.
 *   3. LOCAL_DEV_OTP_CODE is explicitly set to exactly 6 ASCII digits.
 * - Outbound SMS is blocked whenever APP_ENV is 'local' or 'development' OR SMS_PROVIDER is 'fake'.
 */
final class LocalDevAuth
{
    private const ALLOWED_LOCAL_ENVS = ['local', 'development'];

    public static function isLocalEnvironment(): bool
    {
        $appEnv = strtolower(self::env('APP_ENV'));
        if (!in_array($appEnv, self::ALLOWED_LOCAL_ENVS, true)) {
            return false;
        }

        // Belt-and-suspenders: never treat a production hostname as local.
        foreach (['HTTP_HOST', 'SERVER_NAME', 'API_URL', 'PUBLIC_SITE_URL'] as $hostKey) {
            $val = strtolower(self::env($hostKey));
            if ($val !== '' && str_contains($val, 'famoacademy.ir')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the configured 6-digit local dev OTP code ONLY in verified local/development environments.
     * Always returns null in production, staging, testing, or when unconfigured.
     */
    public static function fixedOtpCode(): ?string
    {
        if (!self::isLocalEnvironment()) {
            return null;
        }

        $code = self::env('LOCAL_DEV_OTP_CODE');
        if ($code === '' || preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        return $code;
    }

    /**
     * Returns true when real outbound SMS HTTP requests must be hard-blocked.
     */
    public static function shouldBlockOutboundSms(): bool
    {
        $appEnv = strtolower(self::env('APP_ENV'));
        if (in_array($appEnv, self::ALLOWED_LOCAL_ENVS, true)) {
            return true;
        }

        $provider = strtolower(self::env('SMS_PROVIDER'));
        return $provider === 'fake';
    }

    private static function env(string $key): string
    {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if (!is_scalar($val)) {
            return '';
        }
        return trim((string) $val);
    }
}
