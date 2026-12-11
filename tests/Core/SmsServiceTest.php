<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\SmsService;
use PHPUnit\Framework\TestCase;

final class SmsServiceTest extends TestCase
{
    public function testSendVerificationCodeDispatchesOtpPayloadAndNormalizesPhoneAndDigits(): void
    {
        $captured = null;
        $transport = static function (string $url, array $fields, int $timeout, int $connectTimeout) use (&$captured): array {
            $captured = compact('url', 'fields', 'timeout', 'connectTimeout');
            return [
                'http_code'  => 200,
                'body'       => json_encode([
                    'ok'      => true,
                    'message' => 'SMS sent',
                    'data'    => ['messageid' => 123456],
                ], JSON_UNESCAPED_UNICODE),
                'curl_error' => '',
            ];
        };

        $sms = new SmsService($transport);
        $sms->setRequestTimeoutOverride(4);

        $ok = $sms->sendVerificationCode('+98 912-345-6789', '۱۲۳۴۵۶');

        $this->assertTrue($ok);
        $this->assertNull($sms->getLastError());
        $this->assertSame(['messageid' => 123456], $sms->getLastResponseData());
        $this->assertNotNull($captured);
        $this->assertSame(SmsService::DEFAULT_GATEWAY_URL, $captured['url']);
        $this->assertSame([
            'mode'     => 'otp',
            'receptor' => '09123456789',
            'code'     => '123456',
        ], $captured['fields']);
        $this->assertSame(4, $captured['timeout']);
        $this->assertSame(4, $captured['connectTimeout']);
    }

    public function testSendVerificationCodeRejectsInvalidMobileAndInvalidCodeLengthsWithoutCallingGateway(): void
    {
        $called = false;
        $transport = static function () use (&$called): array {
            $called = true;
            return ['http_code' => 200, 'body' => '{"ok":true}', 'curl_error' => ''];
        };

        $sms = new SmsService($transport);

        $this->assertFalse($sms->sendVerificationCode('02188888888', '123456'));
        $this->assertNotNull($sms->getLastError());

        $this->assertFalse($sms->sendVerificationCode('09123456789', '123456789')); // 9 digits > 8 max
        $this->assertNotNull($sms->getLastError());

        $this->assertFalse($sms->sendVerificationCode('09123456789', 'abc123'));
        $this->assertNotNull($sms->getLastError());

        $this->assertFalse($sms->sendVerificationCode('09123456789', ''));
        $this->assertNotNull($sms->getLastError());

        $this->assertFalse($called, 'Gateway transport must not be called for invalid OTP inputs');
    }

    public function testSendVerificationCodeRedactsOtpFromErrorMessages(): void
    {
        $transport = static function (): array {
            return [
                'http_code'  => 400,
                'body'       => json_encode([
                    'ok'      => false,
                    'message' => 'Invalid code 847291 rejected',
                ]),
                'curl_error' => '',
            ];
        };

        $sms = new SmsService($transport);
        $this->assertFalse($sms->sendVerificationCode('09123456789', '847291'));
        $error = (string) $sms->getLastError();
        $this->assertStringNotContainsString('847291', $error);
        $this->assertStringContainsString('[REDACTED]', $error);
    }

    public function testSendAppointmentReminderDispatchesNobatPayloadAndEnforcesFieldConstraints(): void
    {
        $captured = null;
        $transport = static function (string $url, array $fields) use (&$captured): array {
            $captured = compact('url', 'fields');
            return [
                'http_code'  => 200,
                'body'       => json_encode([
                    'ok'      => true,
                    'message' => 'SMS sent',
                    'data'    => ['status' => 'queued'],
                ]),
                'curl_error' => '',
            ];
        };

        $sms = new SmsService($transport);
        $ok = $sms->sendAppointmentReminder(
            '۰۹۱۲۳۴۵۶۷۸۹',
            'علی رضایی (تجربی) 12',
            'دوشنبه 1405/09/20',
            '۱۶:۳۰'
        );

        $this->assertTrue($ok);
        $this->assertNotNull($captured);
        $this->assertSame('nobat', $captured['fields']['mode']);
        $this->assertSame('09123456789', $captured['fields']['receptor']);
        $this->assertSame('علی رضایی تجربی', $captured['fields']['name']);
        $this->assertSame('1405/09/20', $captured['fields']['day']);
        $this->assertSame('16:30', $captured['fields']['time']);
        $this->assertMatchesRegularExpression('/^[\x{0600}-\x{06FF}\x{200C}\s]+$/u', $captured['fields']['name']);
        $this->assertLessThanOrEqual(50, mb_strlen($captured['fields']['name'], 'UTF-8'));
        $this->assertLessThanOrEqual(10, mb_strlen($captured['fields']['day'], 'UTF-8'));
        $this->assertLessThanOrEqual(10, mb_strlen($captured['fields']['time'], 'UTF-8'));
    }

    public function testSendExamResultLinkDispatchesResPayloadAndValidatesUrl(): void
    {
        $captured = null;
        $transport = static function (string $url, array $fields) use (&$captured): array {
            $captured = compact('url', 'fields');
            return [
                'http_code'  => 200,
                'body'       => json_encode([
                    'ok'      => true,
                    'message' => 'SMS sent',
                    'data'    => ['short_url' => 'https://dlp.irteem.ir/m/?r=ab12C'],
                ]),
                'curl_error' => '',
            ];
        };

        $sms = new SmsService($transport);

        // Invalid non-HTTP URL is rejected before hitting gateway
        $this->assertFalse($sms->sendExamResultLink('09123456789', 'سارا محمدی', '2026-12-10', 'javascript:alert(1)'));
        $this->assertNull($captured);

        $ok = $sms->sendExamResultLink(
            '09123456789',
            'سارا محمدی',
            '2026-12-10',
            'https://famoacademy.ir/r/tok_abc123'
        );

        $this->assertTrue($ok);
        $this->assertSame([
            'mode'     => 'res',
            'receptor' => '09123456789',
            'name'     => 'سارا محمدی',
            'url'      => 'https://famoacademy.ir/r/tok_abc123',
        ], $captured['fields']);
        $this->assertSame(['short_url' => 'https://dlp.irteem.ir/m/?r=ab12C'], $sms->getLastResponseData());
    }

    public function testNormalizePersianNameHandlesLongNamesAndLatinFallback(): void
    {
        $longName = str_repeat('محمدرضا ', 12);
        $normalizedLong = SmsService::normalizePersianName($longName);
        $this->assertLessThanOrEqual(50, mb_strlen($normalizedLong, 'UTF-8'));
        $this->assertMatchesRegularExpression('/^[\x{0600}-\x{06FF}\x{200C}\s]+$/u', $normalizedLong);

        $fallback = SmsService::normalizePersianName('John Doe 123!');
        $this->assertSame('دانش‌آموز', $fallback);
        $this->assertMatchesRegularExpression('/^[\x{0600}-\x{06FF}\x{200C}\s]+$/u', $fallback);
    }

    /**
     * @dataProvider gatewayErrorProvider
     */
    public function testGatewayErrorStatusCodesAndTransportFailures(int $httpCode, string $body, string $curlError, string $expectedSubstring): void
    {
        $transport = static function () use ($httpCode, $body, $curlError): array {
            return [
                'http_code'  => $httpCode,
                'body'       => $body,
                'curl_error' => $curlError,
            ];
        };

        $sms = new SmsService($transport);
        $this->assertFalse($sms->sendVerificationCode('09123456789', '123456'));
        $this->assertStringContainsString($expectedSubstring, (string) $sms->getLastError());
    }

    /**
     * @return array<string, array{0:int, 1:string, 2:string, 3:string}>
     */
    public static function gatewayErrorProvider(): array
    {
        return [
            '400 validation error' => [400, '{"ok":false,"message":"Invalid receptor"}', '', 'Invalid receptor'],
            '403 ip not allowed'   => [403, '{"ok":false,"message":"IP not whitelisted"}', '', 'IP'],
            '429 rate limited'     => [429, '{"ok":false,"message":"Too many requests"}', '', 'Too many requests'],
            '502 kavenegar error'  => [502, '{"ok":false,"message":"Upstream failure"}', '', 'Upstream failure'],
            '200 ok false'         => [200, '{"ok":false,"message":"Rejected by provider"}', '', 'Rejected by provider'],
            'curl error'           => [0, '', 'Operation timed out', 'Operation timed out'],
        ];
    }

    public function testInvalidCustomGatewayUrlIsRejectedBeforeDispatch(): void
    {
        $called = false;
        $transport = static function () use (&$called): array {
            $called = true;
            return ['http_code' => 200, 'body' => '{"ok":true}', 'curl_error' => ''];
        };

        $sms = new SmsService($transport, 'ftp://invalid-gateway.example/api.php');
        $this->assertFalse($sms->sendVerificationCode('09123456789', '123456'));
        $this->assertFalse($called);
        $this->assertStringContainsString('FAMO_SMS_API_URL', (string) $sms->getLastError());
    }
}
