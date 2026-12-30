<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\ClientIp;
use App\Core\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Service-key authentication and strict read-only guard for /api/v1/mcp/*.
 *
 * Completely separate from user JWT and from Bot/Lernito service keys:
 * - Allows GET/HEAD only (405 for any mutating HTTP method).
 * - Requires X-Mcp-Key matching MCP_SERVICE_KEY via constant-time hash_equals.
 * - Optional MCP_IP_ALLOWLIST restriction.
 * - Forces Cache-Control: no-store on all responses.
 */
final class McpServiceMiddleware implements MiddlewareInterface
{
    public const HEADER_KEY = 'X-Mcp-Key';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return $this->fail('MCP_READ_ONLY', 'سرویس MCP فقط‌خواندنی است و متد ' . $method . ' مجاز نیست', 405);
        }

        $configuredKey = trim((string) ($_ENV['MCP_SERVICE_KEY'] ?? ''));
        if ($configuredKey === '') {
            return $this->fail('MCP_NOT_CONFIGURED', 'کلید سرویس MCP تنظیم نشده است', 500);
        }

        $providedKey = trim($request->getHeaderLine(self::HEADER_KEY));
        if ($providedKey === '' || !hash_equals($configuredKey, $providedKey)) {
            return $this->fail('MCP_UNAUTHORIZED', 'کلید سرویس MCP نامعتبر است', 401);
        }

        $allowList = trim((string) ($_ENV['MCP_IP_ALLOWLIST'] ?? ''));
        if ($allowList !== '') {
            $allowed = array_values(array_filter(
                array_map('trim', explode(',', $allowList)),
                static fn (string $ip): bool => $ip !== ''
            ));
            $clientIp = $this->resolveClientIp($request);
            if ($clientIp === '' || !in_array($clientIp, $allowed, true)) {
                return $this->fail('MCP_IP_FORBIDDEN', 'آی‌پی درخواست‌کننده برای سرویس MCP مجاز نیست', 403);
            }
        }

        $started = microtime(true);
        $response = $handler->handle($request);
        $elapsedMs = round((microtime(true) - $started) * 1000, 1);

        // Lightweight access log without ever recording the raw key value.
        error_log(sprintf(
            '[mcp-api] method=%s path=%s status=%d duration_ms=%.1f ip=%s',
            $method,
            $request->getUri()->getPath(),
            $response->getStatusCode(),
            $elapsedMs,
            $this->resolveClientIp($request) ?: 'unknown'
        ));

        return $response
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function resolveClientIp(ServerRequestInterface $request): string
    {
        $server = $request->getServerParams();
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote !== '') {
            return $remote;
        }

        return (string) (ClientIp::fromRequest($request) ?? '');
    }

    private function fail(string $code, string $message, int $status): ResponseInterface
    {
        return ResponseHelper::error(new Response(), $code, $message, $status)
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
    }
}
