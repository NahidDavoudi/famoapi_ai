<?php
declare(strict_types=1);

namespace App\Modules\Bot;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves and normalizes the bot service key(s).
 *
 * Keys are accepted from:
 *  - the live `.env` file on disk (bind-mounted in Docker, so edits apply
 *    without recreating the container even when `env_file` injected a stale
 *    value into the process environment),
 *  - the runtime environment (`BOT_SERVICE_KEY`).
 *
 * Multiple comma-separated keys are allowed to support key rotation: the new
 * key can be added while the old one is still in use.
 */
final class BotServiceKey
{
    /** @return list<string> */
    public static function configured(): array
    {
        $keys = [];

        foreach (self::fromEnvFile() as $key) {
            $keys[] = $key;
        }

        $envValue = $_ENV['BOT_SERVICE_KEY'] ?? $_SERVER['BOT_SERVICE_KEY'] ?? getenv('BOT_SERVICE_KEY');
        if (is_string($envValue)) {
            foreach (self::split($envValue) as $key) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    public static function fromRequest(ServerRequestInterface $request): string
    {
        $candidates = [
            $request->getHeaderLine('X-Bot-Key'),
            $request->getHeaderLine('X-Bot-Service-Key'),
        ];

        $authorization = trim($request->getHeaderLine('Authorization'));
        if ($authorization !== '' && stripos($authorization, 'Bearer ') === 0) {
            $candidates[] = substr($authorization, 7);
        }

        foreach ($candidates as $candidate) {
            $normalized = self::normalize($candidate);
            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '';
    }

    public static function normalize(string $value): string
    {
        $value = trim($value);
        $length = strlen($value);
        if ($length >= 2) {
            $first = $value[0];
            $last = $value[$length - 1];
            if (($first === '"' || $first === "'") && $first === $last) {
                $value = trim(substr($value, 1, -1));
            }
        }

        return $value;
    }

    /**
     * Safe diagnostic identifier for a key (never reveals the key itself).
     */
    public static function fingerprint(string $key): string
    {
        $key = self::normalize($key);
        if ($key === '') {
            return 'empty';
        }

        return strlen($key) . ':' . substr(hash('sha256', $key), 0, 12);
    }

    /** @return list<string> */
    private static function fromEnvFile(): array
    {
        $envFile = dirname(__DIR__, 3) . '/.env';
        if (!is_file($envFile) || !is_readable($envFile) || !class_exists(\Dotenv\Dotenv::class)) {
            return [];
        }

        try {
            $parsed = \Dotenv\Dotenv::parse((string) file_get_contents($envFile));
        } catch (\Throwable) {
            return [];
        }

        $raw = $parsed['BOT_SERVICE_KEY'] ?? null;

        return is_string($raw) ? self::split($raw) : [];
    }

    /** @return list<string> */
    private static function split(string $raw): array
    {
        $keys = [];
        foreach (explode(',', $raw) as $part) {
            $normalized = self::normalize($part);
            if ($normalized !== '') {
                $keys[] = $normalized;
            }
        }

        return $keys;
    }
}
