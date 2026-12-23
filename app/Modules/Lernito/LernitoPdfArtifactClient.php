<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use RuntimeException;

/** Retrieves a registered PDF from the private Node gateway over loopback. */
final class LernitoPdfArtifactClient
{
    private LernitoConfig $config;
    /** @var ?callable */
    private $downloader;

    public function __construct(?LernitoConfig $config = null, ?callable $downloader = null)
    {
        $this->config = $config ?? LernitoConfig::fromEnv();
        $this->downloader = $downloader;
    }

    /** @return array{bytes: string, content_type: string} */
    public function download(string $artifactId): array
    {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $artifactId)) {
            throw new RuntimeException('شناسه فایل PDF نامعتبر است.');
        }
        if ($this->config->internalKey === '') {
            throw new RuntimeException('متغیر LERNITO_INTERNAL_KEY تنظیم نشده است.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('افزونه PHP cURL برای دریافت PDF نصب نیست.');
        }

        $url = $this->config->serviceUrl . '/internal/pdfs/' . rawurlencode($artifactId);
        if ($this->downloader !== null) {
            $result = ($this->downloader)($url, [
                'Accept: application/pdf',
                'X-Internal-Key: ' . $this->config->internalKey,
            ]);
            $status = (int) ($result['status'] ?? 0);
            $bytes = (string) ($result['bytes'] ?? '');
            $contentType = (string) ($result['content_type'] ?? '');
            if ($status !== 200 || $bytes === '') {
                throw new RuntimeException('دریافت فایل PDF از سرویس شلف ناموفق بود (HTTP ' . $status . ').');
            }
            if (stripos($contentType, 'application/pdf') === false && !str_starts_with($bytes, '%PDF-')) {
                throw new RuntimeException('پاسخ دریافتی از سرویس شلف PDF معتبر نیست.');
            }
            return ['bytes' => $bytes, 'content_type' => 'application/pdf'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('خطا در اتصال به سرویس PDF شلف.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => [
                'Accept: application/pdf',
                'X-Internal-Key: ' . $this->config->internalKey,
            ],
        ]);

        $bytes = curl_exec($ch);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        unset($ch);

        if ($bytes === false || $curlErrno !== 0) {
            throw new RuntimeException('ارتباط با سرویس PDF ناموفق بود: ' . ($curlError ?: 'خطای cURL'));
        }
        if ($status === 404) {
            throw new RuntimeException('فایل PDF ثبت‌شده در فضای ذخیره‌سازی پیدا نشد.');
        }
        if ($status < 200 || $status >= 300 || stripos($contentType, 'application/pdf') !== 0) {
            throw new RuntimeException('پاسخ سرویس PDF معتبر نیست.');
        }

        return ['bytes' => (string) $bytes, 'content_type' => 'application/pdf'];
    }
}
