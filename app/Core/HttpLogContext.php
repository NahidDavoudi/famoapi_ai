<?php
declare(strict_types=1);

namespace App\Core;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Builds complete, JSON-serializable snapshots of HTTP requests and responses
 * for the Monolog request/error logs.
 */
final class HttpLogContext
{
    private const DEFAULT_BODY_LIMIT = 65536;
    private const BINARY_PREVIEW_LIMIT = 1024;

    /** @return array<string,mixed> */
    public static function request(ServerRequestInterface $request): array
    {
        $uri = $request->getUri();
        $server = $request->getServerParams();
        $headers = self::headers($request->getHeaders());
        $query = $request->getQueryParams();
        if ($query === [] && $uri->getQuery() !== '') {
            parse_str($uri->getQuery(), $query);
        }

        $contentType = $request->getHeaderLine('Content-Type');
        $parsedBody = $request->getParsedBody();
        if (is_object($parsedBody)) {
            $parsedBody = (array) $parsedBody;
        }

        return [
            'request_id' => (string) ($request->getAttribute('request_id') ?? ''),
            'method' => $request->getMethod(),
            'uri' => (string) $uri,
            'scheme' => $uri->getScheme(),
            'host' => $uri->getHost(),
            'port' => $uri->getPort(),
            'path' => $uri->getPath(),
            'query_string' => $uri->getQuery(),
            'query_params' => $query,
            'protocol' => $request->getProtocolVersion(),
            'client_ip' => self::clientIp($request),
            'remote_addr' => $server['REMOTE_ADDR'] ?? null,
            'forwarded_for' => $request->getHeaderLine('X-Forwarded-For'),
            'real_ip' => $request->getHeaderLine('X-Real-IP'),
            'user_agent' => $request->getHeaderLine('User-Agent'),
            'referer' => $request->getHeaderLine('Referer'),
            'origin' => $request->getHeaderLine('Origin'),
            'content_type' => $contentType,
            'content_length' => $request->getHeaderLine('Content-Length'),
            'headers' => $headers,
            'cookies' => $request->getCookieParams(),
            'body' => self::readBody($request->getBody(), $contentType),
            'parsed_body' => $parsedBody,
            'files' => self::files($request->getUploadedFiles()),
        ];
    }

    /** @return array<string,mixed> */
    public static function response(ResponseInterface $response): array
    {
        return [
            'status' => $response->getStatusCode(),
            'reason' => $response->getReasonPhrase(),
            'headers' => self::headers($response->getHeaders()),
            'body' => self::readBody($response->getBody(), $response->getHeaderLine('Content-Type')),
        ];
    }

    public static function bodyLimit(): int
    {
        $raw = $_ENV['HTTP_LOG_BODY_LIMIT'] ?? $_SERVER['HTTP_LOG_BODY_LIMIT'] ?? getenv('HTTP_LOG_BODY_LIMIT');
        if (is_string($raw) || is_numeric($raw)) {
            $value = (int) $raw;
            if ($value >= 0) {
                return $value;
            }
        }

        return self::DEFAULT_BODY_LIMIT;
    }

    public static function enabled(): bool
    {
        $raw = $_ENV['HTTP_LOG_ENABLED'] ?? $_SERVER['HTTP_LOG_ENABLED'] ?? getenv('HTTP_LOG_ENABLED');
        if ($raw === false || $raw === null) {
            return true;
        }
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return true;
            }

            return !in_array(strtolower($trimmed), ['0', 'false', 'off', 'no'], true);
        }

        return true;
    }

    private static function clientIp(ServerRequestInterface $request): string
    {
        $forwarded = trim($request->getHeaderLine('X-Forwarded-For'));
        if ($forwarded !== '') {
            return trim(explode(',', $forwarded)[0]);
        }

        $realIp = trim($request->getHeaderLine('X-Real-IP'));
        if ($realIp !== '') {
            return $realIp;
        }

        $server = $request->getServerParams();

        return trim((string) ($server['REMOTE_ADDR'] ?? ''));
    }

    /**
     * @param array<string,array<int,string>> $headers
     * @return array<string,mixed>
     */
    private static function headers(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $values) {
            $values = array_values(array_map('strval', (array) $values));
            $out[(string) $name] = count($values) === 1 ? $values[0] : $values;
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $files
     * @return array<string,mixed>
     */
    private static function files(array $files): array
    {
        $out = [];
        foreach ($files as $field => $file) {
            $out[(string) $field] = self::file($file);
        }

        return $out;
    }

    /** @return mixed */
    private static function file(mixed $file)
    {
        if (is_array($file)) {
            $nested = [];
            foreach ($file as $key => $item) {
                $nested[$key] = self::file($item);
            }

            return $nested;
        }

        if ($file instanceof UploadedFileInterface) {
            $stream = $file->getStream();
            $size = null;
            try {
                $size = $stream->getSize();
                if ($stream->isSeekable()) {
                    $stream->rewind();
                    $content = $stream->getContents();
                    $content = self::preview($content, $file->getClientMediaType() ?? '');
                    $stream->rewind();
                    $size = $size ?? strlen($content);
                }
            } catch (\Throwable) {
                $content = null;
            }

            return [
                'name' => $file->getClientFilename(),
                'type' => $file->getClientMediaType(),
                'size' => $size,
                'error' => $file->getError(),
                'preview' => $content ?? null,
            ];
        }

        return $file;
    }

    /** @return array<string,mixed> */
    private static function readBody(StreamInterface $stream, string $contentType): array
    {
        $limit = self::bodyLimit();
        $meta = [
            'readable' => false,
            'seekable' => $stream->isSeekable(),
            'length' => self::streamSize($stream),
            'logged_length' => 0,
            'truncated' => false,
            'encoding' => 'utf-8',
            'raw' => null,
        ];

        if ($limit === 0) {
            $meta['reason'] = 'disabled_by_limit';

            return $meta;
        }

        if (!$stream->isSeekable()) {
            $meta['reason'] = 'stream_not_seekable';

            return $meta;
        }

        try {
            $position = $stream->tell();
            $stream->rewind();
            $raw = $stream->read($limit + 1);
            $stream->seek($position);

            $meta['readable'] = true;
            $meta['truncated'] = strlen($raw) > $limit;
            if ($meta['truncated']) {
                $raw = substr($raw, 0, $limit);
            }
            $meta['logged_length'] = strlen($raw);
            $meta['length'] = $meta['length'] ?? $meta['logged_length'];

            $meta['raw'] = self::preview($raw, $contentType, $limit);
            if (str_starts_with((string) $meta['raw'], 'base64:')) {
                $meta['encoding'] = 'base64';
            }

            return $meta;
        } catch (\Throwable $e) {
            $meta['reason'] = 'read_failed: ' . $e->getMessage();

            return $meta;
        }
    }

    private static function streamSize(StreamInterface $stream): ?int
    {
        try {
            $size = $stream->getSize();
            if ($size !== null) {
                return $size;
            }
        } catch (\Throwable) {
            // ignore
        }

        return null;
    }

    private static function preview(string $raw, string $contentType, ?int $limit = null): string
    {
        if ($raw === '') {
            return '';
        }

        $textual = self::isTextualContentType($contentType);
        if (!$textual) {
            $preview = substr($raw, 0, min(strlen($raw), self::BINARY_PREVIEW_LIMIT, $limit ?? self::BINARY_PREVIEW_LIMIT));

            return 'base64:' . base64_encode($preview);
        }

        if (preg_match('//u', $raw) === 1) {
            return $raw;
        }

        return 'base64:' . base64_encode(substr($raw, 0, min(strlen($raw), self::BINARY_PREVIEW_LIMIT)));
    }

    private static function isTextualContentType(string $contentType): bool
    {
        if ($contentType === '') {
            return true;
        }

        $contentType = strtolower($contentType);
        foreach ([
            'application/json',
            'application/ld+json',
            'application/problem+json',
            'application/x-www-form-urlencoded',
            'application/xml',
            'application/javascript',
            'text/',
            '+json',
            '+xml',
        ] as $needle) {
            if (str_contains($contentType, $needle)) {
                return true;
            }
        }

        return false;
    }
}
