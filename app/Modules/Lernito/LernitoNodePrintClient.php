<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use RuntimeException;

/**
 * Internal HTTP client for the headless Node `shelf` print & asset service.
 * Authenticates strictly via `X-Internal-Key` (never called directly from browsers).
 */
final class LernitoNodePrintClient
{
    private LernitoConfig $config;

    public function __construct(?LernitoConfig $config = null)
    {
        $this->config = $config ?? LernitoConfig::fromEnv();
    }

    /**
     * @return array{accounts: array<int, string>, logoHash: string, templateHashes: array<string, string>}
     */
    public function getRenderMeta(): array
    {
        $res = $this->requestJson('GET', '/internal/render-meta', null, 10);
        return [
            'accounts'       => is_array($res['accounts'] ?? null) ? array_values($res['accounts']) : $this->config->accounts,
            'logoHash'       => (string) ($res['logoHash'] ?? 'none'),
            'templateHashes' => is_array($res['templateHashes'] ?? null) ? $res['templateHashes'] : [],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function renderPdf(array $payload): array
    {
        return $this->requestJson('POST', '/internal/render-pdf', $payload, 120);
    }

    /**
     * @param array<int, string> $artifactIds
     * @return array<string, mixed>
     */
    public function createZip(array $artifactIds, ?string $zipName = null): array
    {
        $payload = ['artifactIds' => array_values($artifactIds)];
        if ($zipName !== null && trim($zipName) !== '') {
            $payload['zipName'] = trim($zipName);
        }
        return $this->requestJson('POST', '/internal/render-zip', $payload, 60);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function getLernitoLink(array $payload): array
    {
        return $this->requestJson('POST', '/internal/lernito-link', $payload, 60);
    }

    /**
     * @return array<string, mixed>
     */
    public function getLogo(): array
    {
        return $this->requestJson('GET', '/internal/logo', null, 10);
    }

    /**
     * @return array<string, mixed>
     */
    public function saveLogo(string $dataUri): array
    {
        return $this->requestJson('POST', '/internal/logo', ['dataUri' => $dataUri], 15);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteLogo(): array
    {
        return $this->requestJson('DELETE', '/internal/logo', null, 10);
    }

    /**
     * @return array<string, mixed>
     */
    public function listUnlinkedArtifacts(): array
    {
        return $this->requestJson('GET', '/internal/artifacts/unlinked', null, 15);
    }

    /**
     * @return array<string, mixed>
     */
    public function attachLegacyFile(string $lernitoShelfId, ?string $account, string $recordsHash, string $fileName): array
    {
        return $this->requestJson('POST', '/internal/artifacts/attach-file', [
            'shelfId'     => $lernitoShelfId,
            'account'     => $account,
            'recordsHash' => $recordsHash,
            'fileName'    => $fileName,
        ], 20);
    }

    /**
     * Download any generated PDF or ZIP artifact binary from Node.
     *
     * @return array{bytes: string, content_type: string, content_disposition: string}
     */
    public function downloadFile(string $artifactId): array
    {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $artifactId)) {
            throw new RuntimeException('شناسه فایل نامعتبر است.');
        }
        $this->assertConfigured();

        $url = $this->config->serviceUrl . '/internal/files/' . rawurlencode($artifactId);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('خطا در اتصال به سرویس چاپ شلف.');
        }

        $disposition = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/pdf, application/zip',
                'X-Internal-Key: ' . $this->config->internalKey,
            ],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$disposition): int {
                if (stripos($header, 'Content-Disposition:') === 0) {
                    $disposition = trim(substr($header, strlen('Content-Disposition:')));
                }
                return strlen($header);
            },
        ]);

        $bytes = curl_exec($ch);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        unset($ch);

        if ($bytes === false || $curlErrno !== 0) {
            throw new RuntimeException('ارتباط با سرویس فایل ناموفق بود: ' . ($curlError ?: 'خطای cURL'));
        }
        if ($status === 404) {
            throw new RuntimeException('فایل مورد نظر در فضای ذخیره‌سازی پیدا نشد.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('دریافت فایل از سرویس چاپ ناموفق بود (HTTP ' . $status . ').');
        }

        return [
            'bytes'               => (string) $bytes,
            'content_type'        => $contentType !== '' ? $contentType : 'application/octet-stream',
            'content_disposition' => $disposition,
        ];
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $path, ?array $body, int $timeoutSeconds): array
    {
        $this->assertConfigured();
        $url = $this->config->serviceUrl . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('خطا در اتصال به سرویس داخلی شلف.');
        }

        $headers = [
            'Accept: application/json',
            'X-Internal-Key: ' . $this->config->internalKey,
        ];

        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeoutSeconds,
        ];

        if ($body !== null) {
            $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new RuntimeException('خطا در آماده‌سازی بدنه درخواست.');
            }
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = $encoded;
        }

        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        if ($raw === false || $curlErrno !== 0) {
            throw new RuntimeException('ارتباط با سرویس چاپ شلف ناموفق بود: ' . ($curlError ?: 'خطای cURL'));
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('پاسخ سرویس چاپ شلف نامعتبر است (HTTP ' . $status . ').');
        }

        if ($status < 200 || $status >= 300 || empty($decoded['ok'])) {
            $errMsg = is_array($decoded['error'] ?? null)
                ? (string) ($decoded['error']['message'] ?? '')
                : '';
            throw new RuntimeException($errMsg !== '' ? $errMsg : ('خطای سرویس چاپ شلف (HTTP ' . $status . ')'));
        }

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }

    private function assertConfigured(): void
    {
        if ($this->config->internalKey === '') {
            throw new RuntimeException('متغیر LERNITO_INTERNAL_KEY تنظیم نشده است.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('افزونه PHP cURL نصب نیست.');
        }
    }
}
