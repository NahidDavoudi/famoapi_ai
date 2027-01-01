<?php
declare(strict_types=1);

namespace App\Core;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Logs every API request and its response (status, headers, body, duration)
 * through Monolog. Exceptions are logged with full request/exception context
 * and then re-thrown so Slim's ErrorMiddleware can format the response.
 */
final class RequestLoggingMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $requestId = (string) ($request->getAttribute('request_id') ?? '');
        if ($requestId === '') {
            try {
                $requestId = bin2hex(random_bytes(8));
            } catch (Throwable) {
                $requestId = uniqid('req', true);
            }
            $request = $request->withAttribute('request_id', $requestId);
        }

        if (!HttpLogContext::enabled()) {
            return $handler->handle($request);
        }

        $started = microtime(true);
        $requestData = HttpLogContext::request($request);

        try {
            $response = $handler->handle($request);
        } catch (Throwable $exception) {
            Logger::error('http.request.failed', [
                'request_id' => $requestId,
                'duration_ms' => round((microtime(true) - $started) * 1000, 2),
                'request' => $requestData,
                'exception' => Logger::exceptionDetails($exception),
            ]);
            throw $exception;
        }

        $status = $response->getStatusCode();
        $context = [
            'request_id' => $requestId,
            'duration_ms' => round((microtime(true) - $started) * 1000, 2),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'request' => $requestData,
            'response' => HttpLogContext::response($response),
        ];

        if ($status >= 500) {
            Logger::error('http.request.completed', $context);
        } elseif ($status >= 400) {
            Logger::warning('http.request.completed', $context);
        } else {
            Logger::info('http.request.completed', $context);
        }

        return $response;
    }
}
