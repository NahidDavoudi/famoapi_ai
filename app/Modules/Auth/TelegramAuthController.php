<?php
declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\AuthCookie;
use App\Core\ClientIp;
use App\Core\RateLimitedException;
use App\Core\ResponseHelper;
use App\Core\Validator;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class TelegramAuthController
{
    public function __construct(private TelegramAuthService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/auth/telegram/verify',
        tags: ['Auth'],
        summary: 'Verify a Telegram Login Widget payload',
        description: 'Cryptographically verifies the Telegram login hash (HMAC-SHA256) and returns a JWT.',
        operationId: 'authTelegramVerify',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['id', 'auth_date', 'hash'],
                properties: [
                    new OA\Property(property: 'id', type: 'integer', description: 'Telegram user id'),
                    new OA\Property(property: 'auth_date', type: 'integer'),
                    new OA\Property(property: 'hash', type: 'string'),
                    new OA\Property(property: 'first_name', type: 'string', nullable: true),
                    new OA\Property(property: 'last_name', type: 'string', nullable: true),
                    new OA\Property(property: 'username', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Verified', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function verify(Request $request, Response $response): Response
    {
        $body = $this->body($request);

        $validator = new Validator();
        $validator
            ->required('id', 'شناسه تلگرام', $body['id'] ?? null)
            ->positiveInt('id', 'شناسه تلگرام', $body['id'] ?? null)
            ->required('auth_date', 'زمان احراز هویت', $body['auth_date'] ?? null)
            ->positiveInt('auth_date', 'زمان احراز هویت', $body['auth_date'] ?? null)
            ->required('hash', 'امضای دیجیتال تلگرام', $body['hash'] ?? null)
            ->string('hash', 'امضای دیجیتال تلگرام', $body['hash'] ?? null);

        if (!$validator->passes()) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', $validator->firstError(), 422);
        }

        try {
            $result = $this->service->verify($body, ClientIp::fromRequest($request));
        } catch (RateLimitedException $e) {
            return $this->rateLimited($response, $e);
        }

        return ResponseHelper::json($response, $result);
    }

    #[OA\Post(
        path: '/api/v1/auth/telegram/register',
        tags: ['Auth'],
        summary: 'Register a student account from a Telegram ticket',
        operationId: 'authTelegramRegister',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['phone', 'password', 'nationalId', 'grade', 'field', 'name', 'ticket'],
                properties: [
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                    new OA\Property(property: 'password', type: 'string', format: 'password'),
                    new OA\Property(property: 'nationalId', type: 'string'),
                    new OA\Property(property: 'grade', type: 'integer', enum: [7, 8, 9, 10, 11, 12]),
                    new OA\Property(property: 'field', type: 'string'),
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'ticket', type: 'string'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Registered', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function register(Request $request, Response $response): Response
    {
        $body = $this->body($request);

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
            ->required('ticket', 'توکن تلگرام', $body['ticket'] ?? null)
            ->string('ticket', 'توکن تلگرام', $body['ticket'] ?? null);

        if (isset($body['grade'])) {
            $validator->inArray('grade', 'پایه تحصیلی', is_scalar($body['grade']) ? (int) $body['grade'] : null, [7, 8, 9, 10, 11, 12]);
        }

        if (!$validator->passes()) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', $validator->firstError(), 422);
        }

        try {
            $result = $this->service->register(
                $body,
                (string) ($body['ticket'] ?? ''),
                ClientIp::fromRequest($request)
            );
        } catch (RateLimitedException $e) {
            return $this->rateLimited($response, $e);
        }

        return $this->authResponse($response, $request, $result, 201);
    }

    #[OA\Post(
        path: '/api/v1/auth/telegram/link',
        tags: ['Auth'],
        summary: 'Begin linking a Telegram account to an existing user',
        description: 'Returns a JWT on success, or a 2FA challenge (202) when the account requires two-factor auth.',
        operationId: 'authTelegramLink',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['ticket', 'username', 'password'],
                properties: [
                    new OA\Property(property: 'ticket', type: 'string'),
                    new OA\Property(property: 'username', type: 'string'),
                    new OA\Property(property: 'password', type: 'string', format: 'password'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Linked', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 202, description: '2FA challenge required', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function link(Request $request, Response $response): Response
    {
        $body = $this->body($request);

        $validator = new Validator();
        $validator
            ->required('ticket', 'توکن تلگرام', $body['ticket'] ?? null)
            ->string('ticket', 'توکن تلگرام', $body['ticket'] ?? null)
            ->required('username', 'نام کاربری', $body['username'] ?? null)
            ->string('username', 'نام کاربری', $body['username'] ?? null)
            ->required('password', 'رمز عبور', $body['password'] ?? null)
            ->string('password', 'رمز عبور', $body['password'] ?? null);

        if (!$validator->passes()) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', $validator->firstError(), 422);
        }

        try {
            $result = $this->service->beginLink(
                (string) ($body['ticket'] ?? ''),
                (string) ($body['username'] ?? ''),
                (string) ($body['password'] ?? ''),
                ClientIp::fromRequest($request)
            );
        } catch (RateLimitedException $e) {
            return $this->rateLimited($response, $e);
        }

        $status = !empty($result['requires_2fa']) ? 202 : 200;

        return $this->authResponse($response, $request, $result, $status);
    }

    #[OA\Post(
        path: '/api/v1/auth/telegram/verify-2fa',
        tags: ['Auth'],
        summary: 'Complete a Telegram account link with a 2FA code',
        operationId: 'authTelegramVerify2fa',
        security: [],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['ticket', 'challenge_id', 'code'],
                properties: [
                    new OA\Property(property: 'ticket', type: 'string'),
                    new OA\Property(property: 'challenge_id', type: 'string'),
                    new OA\Property(property: 'code', type: 'string'),
                    new OA\Property(property: 'user_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Link completed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function verify2fa(Request $request, Response $response): Response
    {
        $body = $this->body($request);

        $validator = new Validator();
        $validator
            ->required('ticket', 'توکن تلگرام', $body['ticket'] ?? null)
            ->string('ticket', 'توکن تلگرام', $body['ticket'] ?? null)
            ->required('challenge_id', 'شناسه چالش', $body['challenge_id'] ?? null)
            ->string('challenge_id', 'شناسه چالش', $body['challenge_id'] ?? null)
            ->required('code', 'کد تأیید', $body['code'] ?? null)
            ->string('code', 'کد تأیید', $body['code'] ?? null);

        if (isset($body['user_id']) && $body['user_id'] !== '') {
            $validator->positiveInt('user_id', 'شناسه کاربر', $body['user_id']);
        }

        if (!$validator->passes()) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', $validator->firstError(), 422);
        }

        $clientUserId = isset($body['user_id']) && $body['user_id'] !== '' ? (int) $body['user_id'] : null;

        try {
            $result = $this->service->completeLink2fa(
                (string) ($body['ticket'] ?? ''),
                (string) ($body['challenge_id'] ?? ''),
                (string) ($body['code'] ?? ''),
                $clientUserId,
                ClientIp::fromRequest($request)
            );
        } catch (RateLimitedException $e) {
            return $this->rateLimited($response, $e);
        }

        return $this->authResponse($response, $request, $result, 200);
    }

    private function authResponse(Response $response, Request $request, array $result, int $status): Response
    {
        $token = $result['token'] ?? null;
        $cookieOnly = $request->getHeaderLine('X-Auth-Mode') === 'cookie';
        $redirectToBot = !empty($result['bot_redirect_url']);

        if ($cookieOnly || $redirectToBot) {
            unset($result['token']);
        }

        $response = ResponseHelper::json($response, $result, null, $status);

        if (!$redirectToBot && is_string($token)) {
            $response = AuthCookie::issue($response, $request, $token);
        }

        return $response;
    }

    private function body(Request $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }

    private function rateLimited(Response $response, RateLimitedException $e): Response
    {
        return ResponseHelper::error($response, 'RATE_LIMITED', $e->getMessage(), 429)
            ->withHeader('Retry-After', (string) $e->getRetryAfter());
    }
}
