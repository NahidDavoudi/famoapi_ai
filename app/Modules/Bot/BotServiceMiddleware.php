<?php
declare(strict_types=1);

namespace App\Modules\Bot;

use App\Core\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Service-key auth for the external bot host.
 * Completely separate from user JWT: the key grants access only to /api/v1/bot/*.
 */
final class BotServiceMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $configuredKeys = BotServiceKey::configured();
        if ($configuredKeys === []) {
            return $this->fail('BOT_NOT_CONFIGURED', 'کلید سرویس ربات تنظیم نشده است', 500);
        }

        $providedKey = BotServiceKey::fromRequest($request);
        $authorized = false;
        if ($providedKey !== '') {
            foreach ($configuredKeys as $configuredKey) {
                if (hash_equals($configuredKey, $providedKey)) {
                    $authorized = true;
                    break;
                }
            }
        }

        if (!$authorized) {
            $this->logAuthFailure($request, $providedKey, $configuredKeys);
            return $this->fail('BOT_UNAUTHORIZED', 'کلید سرویس ربات نامعتبر است', 401);
        }

        $allowList = trim((string) ($_ENV['BOT_IP_ALLOWLIST'] ?? ''));
        if ($allowList !== '') {
            $allowed = array_values(array_filter(
                array_map('trim', explode(',', $allowList)),
                static fn ($ip) => $ip !== ''
            ));
            if (!in_array($this->clientIp($request), $allowed, true)) {
                return $this->fail('BOT_IP_FORBIDDEN', 'آی‌پی درخواست‌کننده مجاز نیست', 403);
            }
        }

        return $handler->handle($request);
    }

    private function clientIp(ServerRequestInterface $request): string
    {
        $server = $request->getServerParams();
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote !== '') {
            return $remote;
        }

        $forwarded = $request->getHeaderLine('X-Forwarded-For');
        if ($forwarded !== '') {
            return trim(explode(',', $forwarded)[0]);
        }

        return '';
    }

    /** @param list<string> $configuredKeys */
    private function logAuthFailure(ServerRequestInterface $request, string $providedKey, array $configuredKeys): void
    {
        $headers = [];
        foreach (array_keys($request->getHeaders()) as $name) {
            $lower = strtolower((string) $name);
            if (str_starts_with($lower, 'x-bot') || $lower === 'authorization') {
                $headers[] = (string) $name;
            }
        }

        $line = sprintf(
            '[%s] WARNING BotServiceMiddleware: rejected key path=%s ip=%s provided=%s configured=[%s] headers=[%s]',
            date('Y-m-d H:i:s'),
            $request->getUri()->getPath(),
            $this->clientIp($request),
            BotServiceKey::fingerprint($providedKey),
            implode(',', array_map([BotServiceKey::class, 'fingerprint'], $configuredKeys)),
            implode(',', $headers)
        ) . PHP_EOL;

        $logPath = dirname(__DIR__, 3) . '/storage/logs/app.log';
        $logDirectory = dirname($logPath);
        if (!is_dir($logDirectory)) {
            @mkdir($logDirectory, 0770, true);
        }
        if (@error_log($line, 3, $logPath) === false) {
            error_log(trim($line));
        }
    }

    private function fail(string $code, string $message, int $status): ResponseInterface
    {
        return ResponseHelper::error(new Response(), $code, $message, $status);
    }
}