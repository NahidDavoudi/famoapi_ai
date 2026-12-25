<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\LocalDevAuth;
use App\Core\SmsService;
use PHPUnit\Framework\TestCase;

final class LocalDevAuthTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $backupEnv = [];
    /** @var array<string, mixed> */
    private array $backupServer = [];

    protected function setUp(): void
    {
        $this->backupEnv = $_ENV;
        $this->backupServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        foreach (['APP_ENV', 'LOCAL_DEV_OTP_CODE', 'SMS_PROVIDER', 'HTTP_HOST', 'SERVER_NAME', 'API_URL', 'PUBLIC_SITE_URL'] as $key) {
            if (array_key_exists($key, $this->backupEnv)) {
                $_ENV[$key] = $this->backupEnv[$key];
                putenv($key . '=' . $this->backupEnv[$key]);
            } else {
                unset($_ENV[$key]);
                putenv($key);
            }
            if (array_key_exists($key, $this->backupServer)) {
                $_SERVER[$key] = $this->backupServer[$key];
            } else {
                unset($_SERVER[$key]);
            }
        }
    }

    public function testDisabledInProductionStagingTestingOrUnset(): void
    {
        $_ENV['LOCAL_DEV_OTP_CODE'] = '123456';
        putenv('LOCAL_DEV_OTP_CODE=123456');

        foreach (['', 'production', 'PRODUCTION', 'staging', 'testing'] as $env) {
            if ($env === '') {
                unset($_ENV['APP_ENV']);
                putenv('APP_ENV');
            } else {
                $_ENV['APP_ENV'] = $env;
                putenv('APP_ENV=' . $env);
            }
            $this->assertFalse(LocalDevAuth::isLocalEnvironment(), "Expected false for APP_ENV={$env}");
            $this->assertNull(LocalDevAuth::fixedOtpCode(), "Expected null OTP for APP_ENV={$env}");
        }
    }

    public function testDisabledWhenProductionDomainPresent(): void
    {
        $_ENV['APP_ENV'] = 'local';
        $_ENV['LOCAL_DEV_OTP_CODE'] = '123456';
        $_SERVER['HTTP_HOST'] = 'api.famoacademy.ir';

        $this->assertFalse(LocalDevAuth::isLocalEnvironment());
        $this->assertNull(LocalDevAuth::fixedOtpCode());

        unset($_SERVER['HTTP_HOST']);
        $_ENV['PUBLIC_SITE_URL'] = 'https://famoacademy.ir';
        $this->assertFalse(LocalDevAuth::isLocalEnvironment());
        $this->assertNull(LocalDevAuth::fixedOtpCode());
    }

    public function testEnabledOnlyInLocalOrDevelopmentWithSixDigitCode(): void
    {
        $_ENV['APP_ENV'] = 'local';
        $_ENV['API_URL'] = 'https://api.famo.localhost';
        $_ENV['PUBLIC_SITE_URL'] = 'https://famo.localhost';
        unset($_SERVER['HTTP_HOST'], $_SERVER['SERVER_NAME']);

        $_ENV['LOCAL_DEV_OTP_CODE'] = '12345';
        $this->assertNull(LocalDevAuth::fixedOtpCode());

        $_ENV['LOCAL_DEV_OTP_CODE'] = 'abcdef';
        $this->assertNull(LocalDevAuth::fixedOtpCode());

        $_ENV['LOCAL_DEV_OTP_CODE'] = '123456';
        $this->assertTrue(LocalDevAuth::isLocalEnvironment());
        $this->assertSame('123456', LocalDevAuth::fixedOtpCode());

        $_ENV['APP_ENV'] = 'development';
        $this->assertSame('123456', LocalDevAuth::fixedOtpCode());
    }

    public function testSmsServiceBlocksRealOutboundCallsInLocalEnv(): void
    {
        $_ENV['APP_ENV'] = 'local';
        $_ENV['SMS_PROVIDER'] = 'fake';

        $sms = new SmsService(null, 'https://dlp.irteem.ir/m/api.php');
        $this->assertTrue(LocalDevAuth::shouldBlockOutboundSms());
        $this->assertFalse($sms->sendVerificationCode('09123456789', '123456'));
        $this->assertStringContainsString('مسدود', (string) $sms->getLastError());
    }
}
