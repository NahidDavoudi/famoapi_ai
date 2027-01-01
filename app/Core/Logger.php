<?php
declare(strict_types=1);

namespace App\Core;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use Throwable;

/**
 * Central API logger backed by Monolog.
 *
 * Writes one single-line record per event to storage/logs/app.log so the file
 * can be followed with `tail -f` and parsed line-by-line. If the log file is
 * not writable the record is sent to PHP's error_log (container stderr) instead
 * of breaking the request.
 */
final class Logger
{
    private static ?MonologLogger $logger = null;

    private static string $path = '';

    public static function boot(?string $path = null): void
    {
        self::$path = $path ?? self::defaultPath();
        self::$logger = null;
    }

    public static function defaultPath(): string
    {
        $configured = $_ENV['LOG_FILE'] ?? $_SERVER['LOG_FILE'] ?? getenv('LOG_FILE');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return dirname(__DIR__, 2) . '/storage/logs/app.log';
    }

    public static function channel(): MonologLogger
    {
        if (self::$logger instanceof MonologLogger) {
            return self::$logger;
        }

        $path = self::$path !== '' ? self::$path : self::defaultPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }

        $handler = new StreamHandler($path, Level::Debug, true, null, true);
        $handler->setFormatter(new LineFormatter(
            "[%datetime%] %channel%.%level_name%: %message% %context%\n",
            'Y-m-d H:i:s',
            false,
            false,
            false
        ));

        return self::$logger = new MonologLogger('api', [$handler]);
    }

    /** @param array<string,mixed> $context */
    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function critical(string $message, array $context = []): void
    {
        self::write('critical', $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function exception(Throwable $exception, array $context = []): void
    {
        $context['exception'] = self::exceptionDetails($exception);
        self::write('error', 'http.exception', $context);
    }

    /** @return array<string,mixed> */
    public static function exceptionDetails(Throwable $exception): array
    {
        $chain = [];
        $current = $exception;
        $depth = 0;

        do {
            $chain[] = [
                'class' => get_class($current),
                'message' => $current->getMessage(),
                'code' => $current->getCode(),
                'file' => $current->getFile(),
                'line' => $current->getLine(),
                'trace' => explode("\n", $current->getTraceAsString()),
            ];
            $current = $current->getPrevious();
            $depth++;
        } while ($current instanceof Throwable && $depth < 5);

        return $chain[0] + ['previous' => array_slice($chain, 1)];
    }

    public static function redact(string $text): string
    {
        return preg_replace('#bot\d+:[A-Za-z0-9_\-]+#', 'bot[REDACTED]', $text) ?? $text;
    }

    /** @param array<string,mixed> $context */
    private static function write(string $level, string $message, array $context): void
    {
        $message = self::redact($message);
        $context = self::scrub($context);
        $timestamp = date('Y-m-d H:i:s');

        try {
            $logger = self::channel();
            $logger->log($level, $message, $context);
            return;
        } catch (Throwable $loggingError) {
            // Never let logging failures break an API response.
            $fallback = sprintf(
                '[%s] api.%s: %s %s',
                $timestamp,
                strtoupper($level),
                $message,
                self::encodeContext($context)
            );
            @error_log($fallback . ' | logger_error=' . $loggingError->getMessage());
        }
    }

    /** @param array<string,mixed> $context */
    private static function encodeContext(array $context): string
    {
        $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return is_string($encoded) ? $encoded : '{}';
    }

    private static function scrub(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::redact($value);
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::scrub($item);
            }

            return $out;
        }

        if ($value instanceof \JsonSerializable) {
            return self::scrub($value->jsonSerialize());
        }

        if ($value instanceof \Stringable) {
            return self::redact((string) $value);
        }

        return $value;
    }
}
