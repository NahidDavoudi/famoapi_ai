<?php

declare(strict_types=1);

namespace Tests\Modules\Mcp;

use App\Modules\Mcp\McpPiiSanitizer;
use PHPUnit\Framework\TestCase;

final class McpPiiSanitizerTest extends TestCase
{
    public function testBlocksSensitivePiiKeysRecursively(): void
    {
        $input = [
            'id' => 42,
            'name' => 'علی رضایی',
            'phone' => '09121234567',
            'national_id' => '0012345678',
            'chat_id' => 999888,
            'password_hash' => '$2y$10$secret',
            'ip_address' => '185.10.20.30',
            'nested' => [
                'parent_phone' => '09129998877',
                'receptor' => '09120001111',
                'text' => 'کد تایید شما 123456 است',
                'safe_metric' => 75.5,
            ],
        ];

        $out = McpPiiSanitizer::sanitize($input);

        $this->assertSame(42, $out['id']);
        $this->assertSame('علی رضایی', $out['name']);
        $this->assertArrayNotHasKey('phone', $out);
        $this->assertArrayNotHasKey('national_id', $out);
        $this->assertArrayNotHasKey('chat_id', $out);
        $this->assertArrayNotHasKey('password_hash', $out);
        $this->assertArrayNotHasKey('ip_address', $out);
        $this->assertSame(['safe_metric' => 75.5], $out['nested']);
    }

    public function testScrubsPhonesEmailsIpsAndNationalIdsInTeacherComment(): void
    {
        $input = [
            'teacher_comment' => 'مبحث سینماتیک نیاز به تمرین دارد. شماره ولی: ۰۹۱۲۳۴۵۶۷۸۹ کد ملی 0012345678 ایمیل test@example.com آی‌پی 192.168.1.5',
        ];

        $out = McpPiiSanitizer::sanitize($input);

        $this->assertStringContainsString('مبحث سینماتیک نیاز به تمرین دارد', $out['teacher_comment']);
        $this->assertStringNotContainsString('09123456789', $out['teacher_comment']);
        $this->assertStringNotContainsString('0012345678', $out['teacher_comment']);
        $this->assertStringNotContainsString('test@example.com', $out['teacher_comment']);
        $this->assertStringNotContainsString('192.168.1.5', $out['teacher_comment']);
        $this->assertStringContainsString('[PHONE]', $out['teacher_comment']);
        $this->assertStringContainsString('[ID]', $out['teacher_comment']);
        $this->assertStringContainsString('[EMAIL]', $out['teacher_comment']);
        $this->assertStringContainsString('[IP]', $out['teacher_comment']);
    }

    public function testRedactsPhoneAndNationalIdInsideActivityLogDetails(): void
    {
        $input = [
            'summary' => 'ویرایش اطلاعات دانش‌آموز #12',
            'details' => [
                'before' => [
                    'name' => 'زهرا محمدی',
                    'phone' => '09121112233',
                    'national_id' => '1234567890',
                ],
                'note' => 'تماس با 021-88776655 انجام شد',
            ],
        ];

        $out = McpPiiSanitizer::sanitize($input);

        $this->assertSame('زهرا محمدی', $out['details']['before']['name']);
        $this->assertSame('[REDACTED]', $out['details']['before']['phone']);
        $this->assertSame('[REDACTED]', $out['details']['before']['national_id']);
        $this->assertStringNotContainsString('88776655', $out['details']['note']);
    }
}
