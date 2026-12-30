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
 * Narrow write-scoped service-key guard for `/api/v1/mcp-write/exam-builder/*`.
 *
 * Strictly separate from read-only `X-Mcp-Key` (`McpServiceMiddleware`):
 * - Allows POST only (405 for any other method).
 * - Requires `X-Mcp-Write-Key` matching `MCP_WRITE_SERVICE_KEY` (fail-closed 500 when empty).
 * - Rejects read-only `X-Mcp-Key` values accidentally sent as write key.
 * - Optional `MCP_IP_ALLOWLIST` restriction + lightweight access log without secrets.
 */
final class McpWriteMiddleware implements MiddlewareInterface
{
    public const HEADER_KEY = 'X-Mcp-Write-Key';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if ($method !== 'POST') {
            return $this->fail('MCP_WRITE_METHOD_NOT_ALLOWED', 'فقط متد POST در مسیر نوشتن MCP مجاز است', 405);
        }

        $configuredKey = trim((string) ($_ENV['MCP_WRITE_SERVICE_KEY'] ?? ''));
        if ($configuredKey === '') {
            return $this->fail('MCP_WRITE_NOT_CONFIGURED', 'کلید نوشتن سرویس MCP (MCP_WRITE_SERVICE_KEY) تنظیم نشده است', 500);
        }

        $readKey = trim((string) ($_ENV['MCP_SERVICE_KEY'] ?? ''));
        if ($readKey !== '' && hash_equals($readKey, $configuredKey)) {
            return $this->fail('MCP_WRITE_KEY_SEPARATION_REQUIRED', 'کلید نوشتن MCP باید مستقل از کلید فقط‌خواندنی باشد', 500);
        }

        $providedKey = trim($request->getHeaderLine(self::HEADER_KEY));
        if ($providedKey === '' || !hash_equals($configuredKey, $providedKey)) {
            return $this->fail('MCP_WRITE_UNAUTHORIZED', 'کلید نوشتن سرویس MCP نامعتبر است', 401);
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

        error_log(sprintf(
            '[mcp-write-api] method=%s path=%s status=%d duration_ms=%.1f ip=%s',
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
