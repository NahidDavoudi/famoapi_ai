<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Central SMS and OTP dispatch service backed by the Famo SMS & URL Shortener API.
 *
 * Gateway endpoint: POST https://dlp.irteem.ir/m/api.php (application/x-www-form-urlencoded)
 * Supported modes:
 * - otp   : receptor (09XXXXXXXXX), code (1-8 ASCII digits)
 * - nobat : receptor (09XXXXXXXXX), name (Persian/spaces/ZWNJ, 1-50 chars), day (1-10 chars), time (1-10 chars)
 * - res   : receptor (09XXXXXXXXX), name (Persian/spaces/ZWNJ, 1-50 chars), url (valid HTTP/HTTPS URI)
 */
class SmsService
{
    public const DEFAULT_GATEWAY_URL = 'https://dlp.irteem.ir/m/api.php';

    public const MODE_OTP = 'otp';
    public const MODE_NOBAT = 'nobat';
    public const MODE_RES = 'res';

    private const DEFAULT_PERSIAN_NAME = 'دانش‌آموز';

    private string $apiKey;
    private string $sender;
    private string $gatewayUrl;
    /** @var callable|null */
    private $httpTransport = null;
    private ?int $overrideAppointmentBodyId = null;
    private ?int $overrideExamBodyId = null;
    private ?int $requestTimeoutOverride = null;
    private ?string $lastError = null;
    /** @var array<string,mixed>|null */
    private ?array $lastResponseData = null;

    /**
     * @param callable|null $httpTransport Optional HTTP transport for testing:
     *                                     fn(string $url, array<string,string> $fields, int $timeout, int $connectTimeout): array{http_code: int, body: string, curl_error: string}
     * @param string|null   $gatewayUrl    Optional override for the Famo SMS API endpoint URL.
     */
    public function __construct(?callable $httpTransport = null, ?string $gatewayUrl = null)
    {
        $this->apiKey = self::env('SMS_API_KEY');
        $this->sender = self::env('SMS_SENDER') ?: '100001';
        $configuredUrl = $gatewayUrl !== null ? trim($gatewayUrl) : self::env('FAMO_SMS_API_URL');
        $this->gatewayUrl = $configuredUrl !== '' ? $configuredUrl : self::DEFAULT_GATEWAY_URL;
        $this->httpTransport = $httpTransport;
    }

    public function setAppointmentBodyId(?int $bodyId): void
    {
        $this->overrideAppointmentBodyId = ($bodyId !== null && $bodyId > 0) ? $bodyId : null;
    }

    public function setExamBodyId(?int $bodyId): void
    {
        $this->overrideExamBodyId = ($bodyId !== null && $bodyId > 0) ? $bodyId : null;
    }

    public function setRequestTimeoutOverride(?int $timeoutSeconds): void
    {
        $this->requestTimeoutOverride = ($timeoutSeconds !== null && $timeoutSeconds > 0) ? $timeoutSeconds : null;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getLastResponseData(): ?array
    {
        return $this->lastResponseData;
    }

    public function getGatewayUrl(): string
    {
        return $this->gatewayUrl;
    }

    private static function env(string $key): string
    {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if (!is_string($val) && !is_numeric($val)) {
            return '';
        }
        return trim((string) $val);
    }

    public function send(string $phone, string $message): bool
    {
        $this->lastError = null;
        $this->lastResponseData = null;
        $normalized = PhoneNumber::normalize($phone);
        if ($normalized === null) {
            $this->lastError = 'فرمت شماره موبایل معتبر نیست.';
            return false;
        }

        if ($this->httpTransport === null && LocalDevAuth::shouldBlockOutboundSms()) {
            $this->lastError = 'ارسال پیامک واقعی در محیط لوکال مسدود شده است.';
            error_log('SmsService [LOCAL DEV]: Blocked outbound Kavenegar SMS.');
            return false;
        }

        if ($this->apiKey === '') {
            $this->lastError = 'کلید API ارسال پیامک متنی تنظیم نشده است.';
            return false;
        }

        $url = "https://api.kavenegar.com/v1/{$this->apiKey}/sms/send.json";

        $postData = http_build_query([
            'receptor' => $normalized,
            'sender'   => $this->sender,
            'message'  => $message,
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS     => $postData,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error !== '') {
            $cleanErr = self::redact($error, [$this->apiKey]);
            $this->lastError = 'خطا در برقراری ارتباط با درگاه پیامک: ' . $cleanErr;
            error_log("SmsService cURL error: {$cleanErr}");
            return false;
        }

        if ($httpCode !== 200) {
            $this->lastError = "خطای HTTP {$httpCode} از درگاه پیامک";
            error_log("SmsService HTTP {$httpCode}: " . self::redact((string) $response, [$this->apiKey]));
            return false;
        }

        return true;
    }

    /**
     * Dispatches a weekly appointment reminder to the primary parent via Famo SMS API (mode=nobat).
     */
    public function sendAppointmentReminder(string $mobile, string $studentName, string $dayAndDate, string $time): bool
    {
        $this->lastError = null;
        $this->lastResponseData = null;
        $logPath = self::logPath();

        $normalized = PhoneNumber::normalize($mobile);
        if ($normalized === null || !preg_match('/^09[0-9]{9}$/', $normalized)) {
            $this->lastError = 'فرمت شماره موبایل والد معتبر نیست.';
            self::writeLog($logPath, 'SmsService: Invalid parent mobile format for appointment reminder.');
            return false;
        }

        $safeName = self::normalizePersianName($studentName);
        $safeDay  = self::normalizeAppointmentDay($dayAndDate);
        $safeTime = self::normalizeAppointmentTime($time);

        if ($safeDay === '') {
            $this->lastError = 'تاریخ نوبت برای ارسال پیامک معتبر نیست.';
            self::writeLog($logPath, 'SmsService: Invalid appointment day for nobat SMS.');
            return false;
        }

        if ($safeTime === '') {
            $this->lastError = 'ساعت نوبت برای ارسال پیامک معتبر نیست.';
            self::writeLog($logPath, 'SmsService: Invalid appointment time for nobat SMS.');
            return false;
        }

        return $this->postToFamoGateway([
            'mode'     => self::MODE_NOBAT,
            'receptor' => $normalized,
            'name'     => $safeName,
            'day'      => $safeDay,
            'time'     => $safeTime,
        ], 'Appointment reminder', $this->requestTimeoutOverride);
    }

    public function sendAbsenceReminder(string $phone, string $studentName, string $parentName): bool
    {
        $message = "سلام {$parentName} عزیز، فرزند شما {$studentName} هنوز برای هفته جاری نوبت رزرو نکرده است. لطفاً هرچه سریعتر اقدام کنید.";
        return $this->send($phone, $message);
    }

    /**
     * Dispatches an OTP verification code via Famo SMS API (mode=otp).
     */
    public function sendVerificationCode(string $mobile, string $code): bool
    {
        $this->lastError = null;
        $this->lastResponseData = null;
        $logPath = self::logPath();

        $normalized = PhoneNumber::normalize($mobile);
        if ($normalized === null || !preg_match('/^09[0-9]{9}$/', $normalized)) {
            $this->lastError = 'فرمت شماره موبایل معتبر نیست.';
            self::writeLog($logPath, 'SmsService: Invalid mobile format for OTP.');
            return false;
        }

        $safeCode = trim(PhoneNumber::toEnglishDigits($code));
        if (preg_match('/^\d{1,8}$/', $safeCode) !== 1) {
            $this->lastError = 'فرمت کد تأیید معتبر نیست (کد باید عددی و بین ۱ تا ۸ رقم باشد).';
            self::writeLog($logPath, 'SmsService: Invalid OTP code format.');
            return false;
        }

        return $this->postToFamoGateway([
            'mode'     => self::MODE_OTP,
            'receptor' => $normalized,
            'code'     => $safeCode,
        ], 'OTP code', $this->requestTimeoutOverride, [$safeCode]);
    }

    /**
     * Dispatches a parent shareable exam result link via Famo SMS API (mode=res).
     * The gateway automatically shortens $shareUrl to a 5-character code.
     */
    public function sendExamResultLink(string $mobile, string $studentName, string $examDate, string $shareUrl): bool
    {
        $this->lastError = null;
        $this->lastResponseData = null;
        $logPath = self::logPath();

        $normalized = PhoneNumber::normalize($mobile);
        if ($normalized === null || !preg_match('/^09[0-9]{9}$/', $normalized)) {
            $this->lastError = 'فرمت شماره موبایل والد معتبر نیست.';
            self::writeLog($logPath, 'SmsService: Invalid parent mobile format for exam result link.');
            return false;
        }

        $safeName = self::normalizePersianName($studentName);
        $safeUrl  = trim(str_replace(["\r", "\n"], '', $shareUrl));
        if (!self::isValidHttpUrl($safeUrl)) {
            $this->lastError = 'آدرس لینک کارنامه برای ارسال پیامک معتبر نیست.';
            self::writeLog($logPath, 'SmsService: Invalid exam result share URL.');
            return false;
        }

        return $this->postToFamoGateway([
            'mode'     => self::MODE_RES,
            'receptor' => $normalized,
            'name'     => $safeName,
            'url'      => $safeUrl,
        ], 'Exam result link', $this->requestTimeoutOverride);
    }

    /**
     * Normalize student name to strictly match Famo SMS API rule:
     * Persian characters, spaces, and ZWNJ only (`^[\u0600-\u06FF\u200C\s]+$`), 1 to 50 chars.
     */
    public static function normalizePersianName(string $raw): string
    {
        $clean = str_replace(["\r", "\n", "\t"], ' ', $raw);
        $clean = (string) preg_replace('/[^\x{0600}-\x{06FF}\x{200C}\s]+/u', ' ', $clean);
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);
        $clean = trim($clean);

        if ($clean === '') {
            return self::DEFAULT_PERSIAN_NAME;
        }

        if (mb_strlen($clean, 'UTF-8') > 50) {
            $clean = trim(mb_substr($clean, 0, 50, 'UTF-8'));
        }

        return $clean !== '' ? $clean : self::DEFAULT_PERSIAN_NAME;
    }

    /**
     * Normalize appointment day parameter to fit Famo SMS API rule (1 to 10 characters, e.g. "1405/09/20").
     * If a longer string containing a date (e.g. "دوشنبه 1405/09/20") is provided, extracts the date portion.
     */
    public static function normalizeAppointmentDay(string $dayAndDate): string
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', str_replace(["\r", "\n", "\t"], ' ', PhoneNumber::toEnglishDigits($dayAndDate))));
        if ($normalized === '') {
            return '';
        }

        if (mb_strlen($normalized, 'UTF-8') <= 10) {
            return $normalized;
        }

        if (preg_match('/\b\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}\b/', $normalized, $matches) === 1) {
            return substr($matches[0], 0, 10);
        }

        return trim(mb_substr($normalized, 0, 10, 'UTF-8'));
    }

    /**
     * Normalize appointment time parameter to fit Famo SMS API rule (1 to 10 characters, e.g. "16:30").
     */
    public static function normalizeAppointmentTime(string $time): string
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', str_replace(["\r", "\n", "\t"], ' ', PhoneNumber::toEnglishDigits($time))));
        if ($normalized === '') {
            return '';
        }

        if (mb_strlen($normalized, 'UTF-8') <= 10) {
            return $normalized;
        }

        if (preg_match('/\b\d{1,2}:\d{2}\b/', $normalized, $matches) === 1) {
            return $matches[0];
        }

        return trim(mb_substr($normalized, 0, 10, 'UTF-8'));
    }

    /**
     * @param array<string,string> $fields
     * @param string[]             $redactSecrets
     */
    private function postToFamoGateway(
        array $fields,
        string $contextLabel,
        ?int $timeoutSeconds = null,
        array $redactSecrets = []
    ): bool {
        $logPath = self::logPath();

        if ($this->httpTransport === null && LocalDevAuth::shouldBlockOutboundSms()) {
            $this->lastError = 'ارسال پیامک واقعی در محیط لوکال مسدود شده است.';
            self::writeLog($logPath, "SmsService [LOCAL DEV]: Blocked outbound SMS gateway call ({$contextLabel}).");
            return false;
        }

        if (!self::isValidHttpUrl($this->gatewayUrl)) {
            $this->lastError = 'آدرس درگاه پیامک (FAMO_SMS_API_URL) معتبر نیست.';
            self::writeLog($logPath, "SmsService: Invalid FAMO_SMS_API_URL configured ({$contextLabel}).");
            return false;
        }

        $timeout = $timeoutSeconds !== null ? max(1, $timeoutSeconds) : 15;
        $connectTimeout = $timeoutSeconds !== null ? min($timeout, 5) : 10;

        $result = $this->executeHttpPost($this->gatewayUrl, $fields, $timeout, $connectTimeout);
        $httpCode = (int) ($result['http_code'] ?? 0);
        $body = (string) ($result['body'] ?? '');
        $curlError = (string) ($result['curl_error'] ?? '');

        if ($curlError !== '') {
            $safeErr = self::redact($curlError, $redactSecrets);
            $this->lastError = 'خطا در برقراری ارتباط با درگاه پیامک: ' . $safeErr;
            self::writeLog($logPath, "SmsService cURL error ({$contextLabel}): {$safeErr}");
            return false;
        }

        $decoded = json_decode($body, true);
        $apiMessage = '';
        if (is_array($decoded) && isset($decoded['message']) && is_scalar($decoded['message'])) {
            $apiMessage = self::redact(trim((string) $decoded['message']), $redactSecrets);
        }

        if ($httpCode !== 200) {
            $this->lastError = match ($httpCode) {
                400 => $apiMessage !== ''
                    ? "خطای اعتبارسنجی درگاه پیامک: {$apiMessage}"
                    : 'پارامترهای ارسال پیامک نامعتبر است (400).',
                403 => $apiMessage !== ''
                    ? "دسترسی IP به درگاه پیامک مجاز نیست: {$apiMessage}"
                    : 'دسترسی IP سرور به درگاه پیامک مجاز نیست (403).',
                405 => 'متد ارسال به درگاه پیامک مجاز نیست (405).',
                429 => $apiMessage !== ''
                    ? "محدودیت نرخ ارسال پیامک: {$apiMessage}"
                    : 'سقف مجاز ارسال پیامک در بازه زمانی پر شده است (429).',
                502 => $apiMessage !== ''
                    ? "خطای سرویس‌دهنده پیامک: {$apiMessage}"
                    : 'خطا در ارتباط با سرویس‌دهنده پیامک (502).',
                default => $apiMessage !== ''
                    ? "خطای HTTP {$httpCode} از درگاه پیامک: {$apiMessage}"
                    : "خطای HTTP {$httpCode} از درگاه پیامک",
            };
            self::writeLog(
                $logPath,
                "SmsService HTTP {$httpCode} ({$contextLabel}, mode=" . ($fields['mode'] ?? 'unknown') . ')' . ($apiMessage !== '' ? ": {$apiMessage}" : '')
            );
            return false;
        }

        if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            $this->lastError = $apiMessage !== ''
                ? "درگاه پیامک ارسال را رد کرد: {$apiMessage}"
                : 'پاسخ نامعتبر از درگاه پیامک دریافت شد.';
            self::writeLog(
                $logPath,
                "SmsService gateway rejected ({$contextLabel}, mode=" . ($fields['mode'] ?? 'unknown') . '): ' . ($apiMessage !== '' ? $apiMessage : 'invalid JSON response')
            );
            return false;
        }

        $this->lastResponseData = is_array($decoded['data'] ?? null) ? $decoded['data'] : null;

        $maskedReceptor = PhoneNumber::mask($fields['receptor'] ?? '');
        $mode = $fields['mode'] ?? 'unknown';
        self::writeLog($logPath, "SmsService: {$contextLabel} (mode={$mode}) sent to {$maskedReceptor}");

        return true;
    }

    /**
     * @param array<string,string> $fields
     * @return array{http_code: int, body: string, curl_error: string}
     */
    private function executeHttpPost(string $url, array $fields, int $timeout, int $connectTimeout): array
    {
        if ($this->httpTransport !== null) {
            $response = ($this->httpTransport)($url, $fields, $timeout, $connectTimeout);
            return [
                'http_code'  => (int) ($response['http_code'] ?? 0),
                'body'       => (string) ($response['body'] ?? ''),
                'curl_error' => (string) ($response['curl_error'] ?? ''),
            ];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/x-www-form-urlencoded; charset=utf-8',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS     => http_build_query($fields),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        return [
            'http_code'  => $httpCode,
            'body'       => is_string($response) ? $response : '',
            'curl_error' => $curlError,
        ];
    }

    private static function isValidHttpUrl(string $url): bool
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    /**
     * @param string[] $secrets
     */
    private static function redact(string $message, array $secrets): string
    {
        $clean = $message;
        foreach ($secrets as $secret) {
            $trimmed = trim($secret);
            if ($trimmed !== '' && str_contains($clean, $trimmed)) {
                $clean = str_replace($trimmed, '[REDACTED]', $clean);
            }
        }
        return $clean;
    }

    private static function logPath(): string
    {
        return __DIR__ . '/../../storage/logs/app.log';
    }

    private static function writeLog(string $logPath, string $message): void
    {
        $dir = dirname($logPath);
        if (is_dir($dir) && is_writable($dir)) {
            @error_log('[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, 3, $logPath);
        }
    }
}