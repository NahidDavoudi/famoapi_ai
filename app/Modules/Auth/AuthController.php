<?php

namespace App\Modules\Auth;

use App\Core\Auth;
use App\Core\AuthCookie;
use App\Core\ClientIp;
use App\Core\JwtRevocation;
use App\Core\RateLimitedException;
use App\Core\RateLimiter;
use App\Core\TrustedDevice;
use App\Core\Validator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AuthController
{
    public function __construct(private AuthService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/auth/login',
        tags: ['Auth'],
        summary: 'Log in with username and password',
        description: 'Returns a JWT, or a 2FA challenge (202) when two-factor auth is required. Admins must complete 2FA before their token is usable.',
        operationId: 'authLogin',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['username', 'password'],
                properties: [
                    new OA\Property(property: 'username', type: 'string', example: 'admin'),
                    new OA\Property(property: 'password', type: 'string', format: 'password'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Authenticated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 202, description: '2FA challenge required', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function login(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('username', 'نام کاربری', $body['username'] ?? null)
            ->string('username', 'نام کاربری', $body['username'] ?? null)
            ->required('password', 'رمز عبور', $body['password'] ?? null)
            ->string('password', 'رمز عبور', $body['password'] ?? null);

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $username = (string) $body['username'];
        $ip = ClientIp::fromRequest($request);
        $window = $this->envInt('AUTH_LOGIN_WINDOW_SECONDS', 900);
        $lockout = $this->envInt('AUTH_LOGIN_LOCKOUT_SECONDS', 900);
        $userIpKey = $ip !== null ? RateLimiter::key('login:user_ip', $username . '|' . $ip) : null;
        $ipKey = $ip !== null ? RateLimiter::key('login:ip', $ip) : null;
        $userKey = RateLimiter::key('login:user', $username);

        try {
            $this->assertLoginAllowed($userIpKey, $ipKey, $userKey, $window);

            $trustedDeviceToken = TrustedDevice::tokenFromRequest($request);
            $result = $this->service->login($username, (string) $body['password'], $ip, $trustedDeviceToken);

            if ($userIpKey !== null) {
                RateLimiter::clear($userIpKey);
            }
            RateLimiter::clear($userKey);
        } catch (RateLimitedException $e) {
            return $this->rateLimitedResponse($response, $e);
        } catch (\App\Core\ApiException $e) {
            if ($e->getErrorCode() !== 'OTP_SERVICE_UNAVAILABLE') {
                if ($userIpKey !== null) {
                    RateLimiter::attempt($userIpKey, $this->envInt('AUTH_LOGIN_MAX_ATTEMPTS', 5), $window, $lockout);
                }
                if ($ipKey !== null) {
                    RateLimiter::attempt($ipKey, $this->envInt('AUTH_LOGIN_IP_MAX_ATTEMPTS', 30), $window, $window);
                }
                RateLimiter::attempt($userKey, $this->envInt('AUTH_LOGIN_USER_SOFT_MAX', 20), $window, $window);
            }

            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $status = !empty($result['requires_2fa']) ? 202 : 200;
        $token = $result['token'] ?? null;
        if (is_string($token) && isset($result['user']) && is_array($result['user'])) {
            $uRole = strtolower((string) ($result['user']['role'] ?? ''));
            if (in_array($uRole, ['admin', 'supporter', 'teacher', 'internal_manager'], true)) {
                try {
                    \App\Modules\ActivityLogs\ActivityLog::record([
                        'actor_user_id'   => (int) ($result['user']['id'] ?? 0),
                        'actor_role'      => $uRole,
                        'actor_linked_id' => isset($result['user']['linked_id']) ? (int) $result['user']['linked_id'] : null,
                        'actor_name'      => $result['user']['name'] ?? $result['user']['username'] ?? null,
                        'module'          => 'auth',
                        'action'          => 'login',
                        'target_type'     => 'session',
                        'target_id'       => isset($result['user']['id']) ? (string) $result['user']['id'] : null,
                        'summary'         => 'ورود موفق به پنل مدیریت/کاربری',
                        'http_method'     => 'POST',
                        'endpoint'        => '/api/v1/auth/login',
                        'status_code'     => 200,
                        'ip_address'      => $ip,
                    ]);
                } catch (\Throwable) {
                }
            }
        }
        $cookieOnly = $request->getHeaderLine('X-Auth-Mode') === 'cookie';
        if ($cookieOnly) {
            unset($result['token']);
        }
        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        $response = $response->withStatus($status)->withHeader('Content-Type', 'application/json; charset=utf-8');
        return is_string($token) ? AuthCookie::issue($response, $request, $token) : $response;
    }

    #[OA\Post(
        path: '/api/v1/auth/verify-2fa',
        tags: ['Auth'],
        summary: 'Verify a two-factor authentication code',
        operationId: 'authVerify2fa',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['user_id', 'code'],
                properties: [
                    new OA\Property(property: 'user_id', type: 'integer'),
                    new OA\Property(property: 'code', type: 'string', example: '123456'),
                    new OA\Property(property: 'challenge_token', type: 'string', nullable: true),
                    new OA\Property(property: 'method', type: 'string', enum: ['sms', 'email', 'totp'], nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Verified; JWT returned', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function verify2fa(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('user_id', 'شناسه کاربر', $body['user_id'] ?? null)
            ->positiveInt('user_id', 'شناسه کاربر', $body['user_id'] ?? null)
            ->required('code', 'کد تأیید', $body['code'] ?? null)
            ->string('code', 'کد تأیید', $body['code'] ?? null);

        if (isset($body['challenge_token']) && $body['challenge_token'] !== null) {
            $validator->string('challenge_token', 'توکن چالش', $body['challenge_token']);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $userId = (int) $body['user_id'];
        $ip = ClientIp::fromRequest($request);
        $maxAttempts = $this->envInt('AUTH_2FA_MAX_ATTEMPTS', 5);
        $defaultWindow = isset($_ENV['AUTH_2FA_CHALLENGE_TTL']) && $_ENV['AUTH_2FA_CHALLENGE_TTL'] !== ''
            ? $this->envInt('AUTH_2FA_CHALLENGE_TTL', 600)
            : 600;
        $window = $this->envInt('AUTH_2FA_WINDOW_SECONDS', $defaultWindow);
        $lockout = $this->envInt('AUTH_2FA_LOCKOUT_SECONDS', $window);

        $twoFaUserKey = RateLimiter::key('2fa:user', (string) $userId);
        $twoFaIpKey = $ip !== null ? RateLimiter::key('2fa:ip', $ip) : null;
        $challengeToken = isset($body['challenge_token']) && is_string($body['challenge_token'])
            ? $body['challenge_token']
            : null;
        $method = isset($body['method']) && is_string($body['method'])
            ? $body['method']
            : (isset($body['channel']) && is_string($body['channel']) ? $body['channel'] : null);

        try {
            $userStatus = RateLimiter::status($twoFaUserKey, $maxAttempts);
            if (!$userStatus['allowed']) {
                throw new RateLimitedException($userStatus['retry_after'] > 0 ? $userStatus['retry_after'] : $lockout);
            }

            if ($twoFaIpKey !== null) {
                $ipStatus = RateLimiter::status($twoFaIpKey, $maxAttempts);
                if (!$ipStatus['allowed']) {
                    throw new RateLimitedException($ipStatus['retry_after'] > 0 ? $ipStatus['retry_after'] : $lockout);
                }
            }

            $result = $this->service->verify2fa($userId, (string) $body['code'], $challengeToken, $method);

            RateLimiter::clear($twoFaUserKey);
        } catch (RateLimitedException $e) {
            return $this->rateLimitedResponse($response, $e);
        } catch (\App\Core\ApiException $e) {
            if ($e->getErrorCode() !== 'OTP_SERVICE_UNAVAILABLE') {
                RateLimiter::attempt($twoFaUserKey, $maxAttempts, $window, $lockout);
                if ($twoFaIpKey !== null) {
                    RateLimiter::attempt($twoFaIpKey, $maxAttempts, $window, $lockout);
                }
            }

            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        // Regenerate session state after successful 2FA: revoke any prior token & rotate PHP session ID if active.
        $priorAuthHeader = $request->getHeaderLine('Authorization');
        $priorToken = str_starts_with($priorAuthHeader, 'Bearer ')
            ? trim(substr($priorAuthHeader, 7))
            : AuthCookie::tokenFromRequest($request);
        if (is_string($priorToken) && $priorToken !== '') {
            JwtRevocation::blacklistToken($priorToken);
        }
        if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $token = $result['token'] ?? null;
        if (is_string($token) && isset($result['user']) && is_array($result['user'])) {
            $uRole = strtolower((string) ($result['user']['role'] ?? ''));
            if (in_array($uRole, ['admin', 'supporter', 'teacher', 'internal_manager'], true)) {
                try {
                    \App\Modules\ActivityLogs\ActivityLog::record([
                        'actor_user_id'   => (int) ($result['user']['id'] ?? $userId),
                        'actor_role'      => $uRole,
                        'actor_linked_id' => isset($result['user']['linked_id']) ? (int) $result['user']['linked_id'] : null,
                        'actor_name'      => $result['user']['name'] ?? $result['user']['username'] ?? null,
                        'module'          => 'auth',
                        'action'          => 'verify_2fa',
                        'target_type'     => 'session',
                        'target_id'       => (string) ($result['user']['id'] ?? $userId),
                        'summary'         => 'تأیید دو مرحله‌ای (2FA) و ورود به پنل',
                        'http_method'     => 'POST',
                        'endpoint'        => '/api/v1/auth/verify-2fa',
                        'status_code'     => 200,
                        'ip_address'      => $ip,
                    ]);
                } catch (\Throwable) {
                }
            }
        }
        $cookieOnly = $request->getHeaderLine('X-Auth-Mode') === 'cookie';
        if ($cookieOnly) {
            unset($result['token']);
        }
        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        $response = $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        if (is_string($token)) {
            $response = AuthCookie::issue($response, $request, $token);
        }
        $verifiedRole = strtolower((string) ($result['user']['role'] ?? ''));
        $verifiedUserId = (int) ($result['user']['id'] ?? $userId);
        if ($verifiedRole === 'student' && TrustedDevice::mode() === TrustedDevice::MODE_NEW_DEVICE) {
            $response = TrustedDevice::issueForUser($verifiedUserId, $response, $request);
        }
        return $response;
    }

    #[OA\Post(
        path: '/api/v1/auth/2fa/resend',
        tags: ['Auth'],
        summary: 'Resend the admin 2FA code on the active channel',
        operationId: 'authResend2fa',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['user_id', 'challenge_token'],
                properties: [
                    new OA\Property(property: 'user_id', type: 'integer'),
                    new OA\Property(property: 'challenge_token', type: 'string'),
                    new OA\Property(property: 'channel', type: 'string', enum: ['sms', 'email', 'totp'], nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Code re-sent', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function resend2fa(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('user_id', 'شناسه کاربر', $body['user_id'] ?? null)
            ->positiveInt('user_id', 'شناسه کاربر', $body['user_id'] ?? null)
            ->required('challenge_token', 'توکن چالش', $body['challenge_token'] ?? null)
            ->string('challenge_token', 'توکن چالش', $body['challenge_token'] ?? null);

        if (isset($body['channel']) && $body['channel'] !== null) {
            $validator->inArray('channel', 'کانال ارسال', strtolower(trim((string) $body['channel'])), ['sms', 'email', 'totp']);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $ip = ClientIp::fromRequest($request);
        $channel = isset($body['channel']) && is_string($body['channel']) ? $body['channel'] : null;

        try {
            $result = $this->service->resendAdmin2fa(
                (int) $body['user_id'],
                (string) $body['challenge_token'],
                $channel,
                $ip
            );
        } catch (RateLimitedException $e) {
            return $this->rateLimitedResponse($response, $e);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(200)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/auth/2fa/switch-channel',
        tags: ['Auth'],
        summary: 'Switch the active admin 2FA channel during login',
        operationId: 'authSwitch2faChannel',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['user_id', 'challenge_token', 'channel'],
                properties: [
                    new OA\Property(property: 'user_id', type: 'integer'),
                    new OA\Property(property: 'challenge_token', type: 'string'),
                    new OA\Property(property: 'channel', type: 'string', enum: ['sms', 'email', 'totp']),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Channel switched', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function switch2faChannel(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('user_id', 'شناسه کاربر', $body['user_id'] ?? null)
            ->positiveInt('user_id', 'شناسه کاربر', $body['user_id'] ?? null)
            ->required('challenge_token', 'توکن چالش', $body['challenge_token'] ?? null)
            ->string('challenge_token', 'توکن چالش', $body['challenge_token'] ?? null)
            ->required('channel', 'کانال احراز هویت', $body['channel'] ?? null)
            ->inArray('channel', 'کانال احراز هویت', is_string($body['channel'] ?? null) ? strtolower(trim($body['channel'])) : null, ['sms', 'email', 'totp']);

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $ip = ClientIp::fromRequest($request);

        try {
            $result = $this->service->switchAdmin2faChannel(
                (int) $body['user_id'],
                (string) $body['challenge_token'],
                (string) $body['channel'],
                $ip
            );
        } catch (RateLimitedException $e) {
            return $this->rateLimitedResponse($response, $e);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(200)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/auth/password/forgot',
        tags: ['Auth'],
        summary: 'Request a password-reset OTP by SMS',
        operationId: 'authForgotPassword',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['phone'],
                properties: [
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                    new OA\Property(property: 'username', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Uniform response (never reveals whether the account exists)', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function forgotPassword(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $username = isset($body['username']) && is_scalar($body['username']) ? (string) $body['username'] : null;

        $validator = new Validator();
        $validator
            ->required('phone', 'شماره تلفن', $body['phone'] ?? null)
            ->phone('phone', 'شماره تلفن', $body['phone'] ?? null);

        if ($username !== null) {
            $validator->maxLength('username', 'نام کاربری', $username, 100);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        try {
            $result = $this->service->forgotPassword((string) $body['phone'], $username);
        } catch (RateLimitedException $e) {
            return $this->rateLimitedResponse($response, $e);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(200)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/auth/password/verify',
        tags: ['Auth'],
        summary: 'Verify a password-reset OTP and obtain a reset token',
        operationId: 'authVerifyPasswordReset',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['phone', 'code'],
                properties: [
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                    new OA\Property(property: 'code', type: 'string', example: '123456'),
                    new OA\Property(property: 'username', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Short-lived reset token issued', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function verifyPasswordReset(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $username = isset($body['username']) && is_scalar($body['username']) ? (string) $body['username'] : null;

        $validator = new Validator();
        $validator
            ->required('phone', 'شماره تلفن', $body['phone'] ?? null)
            ->phone('phone', 'شماره تلفن', $body['phone'] ?? null)
            ->required('code', 'کد تأیید', $body['code'] ?? null)
            ->string('code', 'کد تأیید', $body['code'] ?? null);

        if ($username !== null) {
            $validator->maxLength('username', 'نام کاربری', $username, 100);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        try {
            $result = $this->service->verifyPasswordResetOtp(
                (string) $body['phone'],
                (string) $body['code'],
                $username
            );
        } catch (RateLimitedException $e) {
            return $this->rateLimitedResponse($response, $e);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(200)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/auth/password/reset',
        tags: ['Auth'],
        summary: 'Consume a reset token and set a new password',
        operationId: 'authResetPassword',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['token', 'new_password'],
                properties: [
                    new OA\Property(property: 'token', type: 'string'),
                    new OA\Property(property: 'new_password', type: 'string', format: 'password'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Password updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function resetPassword(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $token = $body['token'] ?? $body['reset_token'] ?? null;
        $newPassword = $body['new_password'] ?? $body['password'] ?? null;

        $validator = new Validator();
        $validator
            ->required('token', 'توکن بازنشانی', $token)
            ->string('token', 'توکن بازنشانی', $token)
            ->required('new_password', 'رمز عبور جدید', $newPassword)
            ->string('new_password', 'رمز عبور جدید', $newPassword)
            ->minLength('new_password', 'رمز عبور جدید', $newPassword, 4);

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        try {
            $result = $this->service->resetPasswordWithToken((string) $token, (string) $newPassword);
        } catch (RateLimitedException $e) {
            return $this->rateLimitedResponse($response, $e);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(200)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/auth/register',
        tags: ['Auth'],
        summary: 'Self-register a student account',
        operationId: 'authRegister',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['phone', 'password', 'nationalId', 'grade', 'field', 'name'],
                properties: [
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                    new OA\Property(property: 'password', type: 'string', format: 'password'),
                    new OA\Property(property: 'nationalId', type: 'string'),
                    new OA\Property(property: 'grade', type: 'integer', enum: [7, 8, 9, 10, 11, 12]),
                    new OA\Property(property: 'field', type: 'string', enum: ['ریاضی', 'تجربی', 'انسانی', 'زبان', 'هنر', 'عمومی', 'راهنمایی']),
                    new OA\Property(property: 'name', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Registered', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function register(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('phone', 'شماره تلفن', $body['phone'] ?? null)
            ->phone('phone', 'شماره تلفن', $body['phone'] ?? null)
            ->required('password', 'رمز عبور', $body['password'] ?? null)
            ->string('password', 'رمز عبور', $body['password'] ?? null)
            ->minLength('password', 'رمز عبور', $body['password'] ?? null, 4)
            ->required('nationalId', 'کد ملی', $body['nationalId'] ?? null)
            ->nationalId('nationalId', 'کد ملی', $body['nationalId'] ?? null)
            ->required('grade', 'پایه تحصیلی', $body['grade'] ?? null)
            ->required('field', 'رشته تحصیلی', $body['field'] ?? null)
            ->inArray('field', 'رشته تحصیلی', $body['field'] ?? null, ['ریاضی', 'تجربی', 'انسانی', 'زبان', 'هنر', 'عمومی', 'راهنمایی'])
            ->required('name', 'نام و نام خانوادگی', $body['name'] ?? null)
            ->string('name', 'نام و نام خانوادگی', $body['name'] ?? null)
            ->minLength('name', 'نام و نام خانوادگی', $body['name'] ?? null, 2)
            ->maxLength('name', 'نام و نام خانوادگی', $body['name'] ?? null, 150);

        if (isset($body['grade'])) {
            $validator->inArray('grade', 'پایه تحصیلی', is_scalar($body['grade']) ? (int) $body['grade'] : null, [7, 8, 9, 10, 11, 12]);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        try {
            $result = $this->service->register($body);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $token = $result['token'] ?? null;
        $cookieOnly = $request->getHeaderLine('X-Auth-Mode') === 'cookie';
        if ($cookieOnly) {
            unset($result['token']);
        }
        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $result,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        $response = $response->withStatus(201)->withHeader('Content-Type', 'application/json; charset=utf-8');
        return is_string($token) ? AuthCookie::issue($response, $request, $token) : $response;
    }

    #[OA\Get(
        path: '/api/v1/auth/me',
        tags: ['Auth'],
        summary: 'Get the authenticated user',
        operationId: 'authMe',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Current user profile', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ]
    )]
    public function me(Request $request, Response $response): Response
    {
        $decoded = $request->getAttribute('user');
        $impersonation = $request->getAttribute('impersonation');

        try {
            $userData = $this->service->me((int) $decoded->sub);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        // Add impersonation info if applicable
        if ($impersonation !== null && is_array($impersonation)) {
            $userData['impersonation'] = true;
            $userData['impersonation_admin_id'] = $impersonation['admin_id'] ?? null;
            $userData['impersonation_target_id'] = $impersonation['target_id'] ?? null;
            $userData['impersonation_target_role'] = $impersonation['target_role'] ?? null;
            $userData['impersonation_scope'] = $impersonation['scope'] ?? 'read_only';
            $userData['impersonation_panel'] = $impersonation['panel'] ?? null;
            // Include token expiry for client-side countdown
            $userData['token_exp'] = $decoded->exp ?? null;
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $userData,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    #[OA\Post(
        path: '/api/v1/auth/logout',
        tags: ['Auth'],
        summary: 'Log out and clear the auth cookie',
        description: 'Blacklists the active JWT and clears the `famo_jwt` cookie. Works for already-expired cookies too.',
        operationId: 'authLogout',
        security: [],
        responses: [
            new OA\Response(response: 200, description: 'Logged out', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function logout(Request $request, Response $response): Response
    {
        $authHeader = $request->getHeaderLine('Authorization');
        $token = str_starts_with($authHeader, 'Bearer ')
            ? trim(substr($authHeader, 7))
            : AuthCookie::tokenFromRequest($request);

        if (is_string($token) && $token !== '') {
            JwtRevocation::blacklistToken($token);
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => null,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return AuthCookie::clear($response->withHeader('Content-Type', 'application/json; charset=utf-8'), $request);
    }

    #[OA\Post(
        path: '/api/v1/auth/change-password',
        tags: ['Auth'],
        summary: 'Change the authenticated user password',
        operationId: 'authChangePassword',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['current_password', 'new_password'],
                properties: [
                    new OA\Property(property: 'current_password', type: 'string', format: 'password'),
                    new OA\Property(property: 'new_password', type: 'string', format: 'password'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Password changed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function changePassword(Request $request, Response $response): Response
    {
        $decoded = $request->getAttribute('user');
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('current_password', 'رمز عبور فعلی', $body['current_password'] ?? null)
            ->string('current_password', 'رمز عبور فعلی', $body['current_password'] ?? null)
            ->required('new_password', 'رمز عبور جدید', $body['new_password'] ?? null)
            ->string('new_password', 'رمز عبور جدید', $body['new_password'] ?? null)
            ->minLength('new_password', 'رمز عبور جدید', $body['new_password'] ?? null, 4);

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        try {
            $session = $this->service->changePassword(
                (int) $decoded->sub,
                (string) $body['current_password'],
                (string) $body['new_password']
            );
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $token = $session['token'] ?? null;
        $payload = [
            'message' => 'رمز عبور با موفقیت تغییر یافت',
            'user'    => $session['user'] ?? null,
        ];
        $cookieOnly = $request->getHeaderLine('X-Auth-Mode') === 'cookie';
        if (!$cookieOnly && is_string($token)) {
            $payload['token'] = $token;
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $payload,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        $response = $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        return is_string($token) ? AuthCookie::issue($response, $request, $token) : $response;
    }

    #[OA\Put(
        path: '/api/v1/auth/profile',
        tags: ['Auth'],
        summary: 'Update the authenticated user profile',
        operationId: 'authUpdateProfile',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['full_name', 'phone'],
                properties: [
                    new OA\Property(property: 'full_name', type: 'string'),
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                    new OA\Property(property: 'current_password', type: 'string', format: 'password', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Profile updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function updateProfile(Request $request, Response $response): Response
    {
        $decoded = $request->getAttribute('user');
        $body = $request->getParsedBody() ?? [];
        $fullName = $body['full_name'] ?? $body['name'] ?? null;

        $validator = new Validator();
        $validator
            ->required('full_name', 'نام و نام خانوادگی', $fullName)
            ->string('full_name', 'نام و نام خانوادگی', $fullName)
            ->minLength('full_name', 'نام و نام خانوادگی', $fullName, 2)
            ->maxLength('full_name', 'نام و نام خانوادگی', $fullName, 150)
            ->required('phone', 'شماره تلفن', $body['phone'] ?? null)
            ->phone('phone', 'شماره تلفن', $body['phone'] ?? null);

        if (isset($body['current_password']) && $body['current_password'] !== null) {
            $validator->string('current_password', 'رمز عبور فعلی', $body['current_password']);
        }

        if (!$validator->passes()) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => $validator->firstError(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        try {
            $profile = $this->service->updateProfile((int) $decoded->sub, $body);
        } catch (\App\Core\ApiException $e) {
            $response->getBody()->write(json_encode([
                'success'    => false,
                'data'       => null,
                'pagination' => null,
                'error'      => [
                    'code'    => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => $profile,
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function assertLoginAllowed(?string $userIpKey, ?string $ipKey, string $userKey, int $window): void
    {
        $checks = [];
        if ($userIpKey !== null) {
            $checks[] = [$userIpKey, $this->envInt('AUTH_LOGIN_MAX_ATTEMPTS', 5)];
        }
        if ($ipKey !== null) {
            $checks[] = [$ipKey, $this->envInt('AUTH_LOGIN_IP_MAX_ATTEMPTS', 30)];
        }
        $checks[] = [$userKey, $this->envInt('AUTH_LOGIN_USER_SOFT_MAX', 20)];

        foreach ($checks as [$key, $max]) {
            $status = RateLimiter::status($key, $max);
            if (!$status['allowed']) {
                throw new RateLimitedException($status['retry_after'] > 0 ? $status['retry_after'] : $window);
            }
        }
    }

    private function rateLimitedResponse(Response $response, RateLimitedException $e): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => $e->getErrorCode(),
                'message' => $e->getMessage(),
            ],
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus($e->getHttpStatus())
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Retry-After', (string) $e->getRetryAfter());
    }

    private function envInt(string $key, int $default): int
    {
        $value = $_ENV[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        return max(1, (int) $value);
    }

    // ─────────────────────────────────────────────────────────────
    // Impersonation
    // ─────────────────────────────────────────────────────────────

    #[OA\Post(
        path: '/api/v1/auth/impersonation/start',
        tags: ['Auth'],
        summary: 'Start impersonation: generate one-time code for target user',
        description: 'Admin only (2FA verified). Returns a one-time code in a URL fragment for secure exchange. Target must not be admin.',
        operationId: 'authImpersonationStart',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['target_id', 'target_panel'],
                properties: [
                    new OA\Property(property: 'target_id', type: 'integer', description: 'Target user ID'),
                    new OA\Property(property: 'target_panel', type: 'string', enum: ['dash', 'teacher', 'manager', 'admin', 'plan', 'shelf'], description: 'Target panel for impersonation'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Code generated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
            new OA\Response(response: 503, ref: '#/components/responses/ServiceUnavailable'),
        ]
    )]
    public function impersonationStart(Request $request, Response $response): Response
    {
        $decoded = $request->getAttribute('user');
        $adminId = (int) ($decoded->sub ?? 0);

        // Check admin allowlist
        if (!\App\Core\ImpersonationService::isAdminAllowed($adminId)) {
            return $this->forbiddenResponse($response, 'شما مجاز به استفاده از ایمپرسونیشن نیستید');
        }

        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('target_id', 'شناسه کاربر هدف', $body['target_id'] ?? null)
            ->positiveInt('target_id', 'شناسه کاربر هدف', $body['target_id'] ?? null)
            ->required('target_panel', 'پنل هدف', $body['target_panel'] ?? null)
            ->inArray('target_panel', 'پنل هدف', $body['target_panel'] ?? '', ['dash', 'teacher', 'manager', 'admin', 'plan', 'shelf']);

        if (!$validator->passes()) {
            return $this->validationFailure($response, $validator->firstError());
        }

        $targetId = (int) $body['target_id'];
        $targetPanel = (string) $body['target_panel'];

        try {
            // Validate target user
            $target = \App\Core\ImpersonationService::validateTarget($targetId);

            // Check if target panel matches target role
            $allowedPanels = \App\Core\ImpersonationService::getAllowedPanelsForRole($target['role']);
            if (!in_array($targetPanel, $allowedPanels, true)) {
                throw new \App\Core\ApiException('پنل هدف با نقش کاربر همخوانی ندارد', 422, 'PANEL_ROLE_MISMATCH');
            }

            // Generate one-time code
            $codeData = \App\Core\ImpersonationService::generateCode($adminId, $targetId, $targetPanel);

            // Audit log
            try {
                \App\Modules\ActivityLogs\ActivityLog::record([
                    'actor_user_id'   => $adminId,
                    'actor_role'      => 'admin',
                    'actor_linked_id' => isset($decoded->linked_id) ? (int) $decoded->linked_id : null,
                    'actor_name'      => $decoded->full_name ?? $decoded->username ?? null,
                    'module'          => 'auth',
                    'action'          => 'impersonation_start',
                    'target_type'     => 'user',
                    'target_id'       => (string) $targetId,
                    'summary'         => "شروع ایمپرسونیشن کاربر {$target['full_name']} (ID: {$targetId}) برای پنل {$targetPanel}",
                    'http_method'     => 'POST',
                    'endpoint'        => '/api/v1/auth/impersonation/start',
                    'status_code'     => 200,
                    'ip_address'      => \App\Core\ClientIp::fromRequest($request),
                    'details'         => [
                        'target_id'     => $targetId,
                        'target_role'   => $target['role'],
                        'target_panel'  => $targetPanel,
                        'code_expires'  => gmdate('Y-m-d H:i:s', time() + 60),
                    ],
                ]);
            } catch (\Throwable) {
            }

            $exchangeBase = $this->getImpersonationExchangeBase($targetPanel);
            $exchangeUrl = $exchangeBase . $codeData['fragment'];

            $response->getBody()->write(json_encode([
                'success'    => true,
                'data'       => [
                    'code'          => $codeData['code'],
                    'fragment'      => $codeData['fragment'],
                    'exchange_url'  => $exchangeUrl,
                    'expires_in'    => 60,
                    'target'        => [
                        'id'   => $targetId,
                        'role' => $target['role'],
                        'name' => $target['full_name'],
                        'panel'=> $targetPanel,
                    ],
                ],
                'pagination' => null,
                'error'      => null,
            ], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json; charset=utf-8');

        } catch (\App\Core\ApiException $e) {
            return $this->failure($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/auth/impersonation/exchange',
        tags: ['Auth'],
        summary: 'Exchange one-time code for impersonation token',
        description: 'Consumes the one-time code atomically and returns a 15-min read-only impersonation JWT. No auth required; uses code from body.',
        operationId: 'authImpersonationExchange',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['code'],
                properties: [
                    new OA\Property(property: 'code', type: 'string', description: 'One-time code from start response'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Impersonation token issued', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 400, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 404, description: 'Code not found, expired, or already used'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 503, ref: '#/components/responses/ServiceUnavailable'),
        ]
    )]
    public function impersonationExchange(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];

        $validator = new Validator();
        $validator
            ->required('code', 'کد یک‌بارمصرف', $body['code'] ?? null)
            ->string('code', 'کد یک‌بارمصرف', $body['code'] ?? null);

        if (!$validator->passes()) {
            return $this->validationFailure($response, $validator->firstError());
        }

        $code = (string) $body['code'];

        try {
            // Atomically consume code
            $codeData = \App\Core\ImpersonationService::consumeCode($code);
            if (!$codeData) {
                throw new \App\Core\ApiException('کد یک‌بارمصرف نامعتبر، منقضی شده، یا قبلاً استفاده شده است', 404, 'CODE_INVALID');
            }

            $adminId = $codeData['admin_id'];
            $targetId = $codeData['target_id'];
            $targetPanel = $codeData['target_panel'];

            // Validate target again (defense in depth)
            $target = \App\Core\ImpersonationService::validateTarget($targetId);

            // Issue impersonation token
            $tokenData = \App\Core\ImpersonationService::issueToken(
                $adminId,
                $targetId,
                $target['role'],
                $target['student_id'],
                $target['instructor_id'],
                $targetPanel
            );

            // Audit log
            try {
                \App\Modules\ActivityLogs\ActivityLog::record([
                    'actor_user_id'   => $adminId,
                    'actor_role'      => 'admin',
                    'actor_linked_id' => null,
                    'actor_name'      => null,
                    'module'          => 'auth',
                    'action'          => 'impersonation_exchange',
                    'target_type'     => 'user',
                    'target_id'       => (string) $targetId,
                    'summary'         => "تبدیل کد ایمپرسونیشن برای کاربر ID {$targetId} در پنل {$targetPanel}",
                    'http_method'     => 'POST',
                    'endpoint'        => '/api/v1/auth/impersonation/exchange',
                    'status_code'     => 200,
                    'ip_address'      => \App\Core\ClientIp::fromRequest($request),
                    'details'         => [
                        'target_id'     => $targetId,
                        'target_role'   => $target['role'],
                        'target_panel'  => $targetPanel,
                        'token_expires' => gmdate('Y-m-d H:i:s', time() + ($tokenData['expires_in'] ?? 900)),
                    ],
                ]);
            } catch (\Throwable) {
            }

            // Return token in body (NO Set-Cookie)
            $response->getBody()->write(json_encode([
                'success'    => true,
                'data'       => [
                    'token'       => $tokenData['token'],
                    'expires_in'  => $tokenData['expires_in'],
                    'target'      => $tokenData['target'],
                    'impersonation' => true,
                ],
                'pagination' => null,
                'error'      => null,
            ], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json; charset=utf-8');

        } catch (\App\Core\ApiException $e) {
            return $this->failure($response, $e);
        }
    }

    #[OA\Post(
        path: '/api/v1/auth/impersonation/exit',
        tags: ['Auth'],
        summary: 'Exit impersonation: revoke the impersonation token',
        description: 'Revokes the current impersonation JWT (blacklists jti). Only works with impersonation token in Bearer header. Returns 200 with no cookie changes.',
        operationId: 'authImpersonationExit',
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Impersonation ended', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, description: 'Not an impersonation session'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function impersonationExit(Request $request, Response $response): Response
    {
        $authHeader = $request->getHeaderLine('Authorization');
        $token = str_starts_with($authHeader, 'Bearer ') ? trim(substr($authHeader, 7)) : null;

        if (!$token) {
            return $this->unauthorized('توکن ایمپرسونیشن ارسال نشده است');
        }

        try {
            $decoded = \App\Core\Auth::decode($token);
        } catch (\Exception) {
            return $this->unauthorized('توکن نامعتبر یا منقضی شده است');
        }

        if (!\App\Core\Auth::isImpersonation($decoded)) {
            return $this->forbiddenResponse($response, 'این نشست ایمپرسونیشن نیست');
        }

        // Revoke token (blacklist jti)
        \App\Core\ImpersonationService::revokeToken($token);

        // Audit log
        $impData = \App\Core\Auth::getImpersonationData($decoded);
        try {
            \App\Modules\ActivityLogs\ActivityLog::record([
                'actor_user_id'   => $impData['admin_id'] ?? 0,
                'actor_role'      => 'admin',
                'actor_linked_id' => null,
                'actor_name'      => null,
                'module'          => 'auth',
                'action'          => 'impersonation_exit',
                'target_type'     => 'user',
                'target_id'       => (string) ($impData['target_id'] ?? 0),
                'summary'         => "خروج از ایمپرسونیشن کاربر ID {$impData['target_id']}",
                'http_method'     => 'POST',
                'endpoint'        => '/api/v1/auth/impersonation/exit',
                'status_code'     => 200,
                'ip_address'      => \App\Core\ClientIp::fromRequest($request),
                'details'         => [
                    'target_id'     => $impData['target_id'] ?? 0,
                    'target_role'   => $impData['target_role'] ?? '',
                    'target_panel'  => $impData['panel'] ?? '',
                ],
            ]);
        } catch (\Throwable) {
        }

        // Return success - NO Set-Cookie (client clears sessionStorage)
        $response->getBody()->write(json_encode([
            'success'    => true,
            'data'       => ['message' => 'ایمپرسونیشن پایان یافت'],
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /**
     * Get the base URL for impersonation exchange for a target panel.
     */
    private function getImpersonationExchangeBase(string $panel): string
    {
        $bases = [
            'dash'      => 'https://dash.famoacademy.ir',
            'teacher'   => 'https://teacher.famoacademy.ir',
            'manager'   => 'https://manager.famoacademy.ir',
            'admin'     => 'https://admin.famoacademy.ir',
            'plan'      => 'https://plan.famoacademy.ir',
            'shelf'     => 'https://shelf.famoacademy.ir',
        ];
        return $bases[$panel] ?? 'https://famoacademy.ir';
    }

    private function forbiddenResponse(Response $response, string $message): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => 'FORBIDDEN',
                'message' => $message,
            ],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(403)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function validationFailure(Response $response, string $message): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => 'VALIDATION_ERROR',
                'message' => $message,
            ],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function failure(Response $response, \App\Core\ApiException $e): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => $e->getErrorCode(),
                'message' => $e->getMessage(),
            ],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus($e->getHttpStatus())->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function unauthorized(string $message): Response
    {
        $response = new \Slim\Psr7\Response();
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => 'UNAUTHORIZED',
                'message' => $message,
            ],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withStatus(401)->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
