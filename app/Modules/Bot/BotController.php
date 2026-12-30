<?php

namespace App\Modules\Bot;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Modules\Auth\User;
use App\Modules\Students\Student;
use App\Modules\Students\StudentService;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Core\Logger;

class BotController
{
    private const MAJORS = ['راهنمایی', 'تجربی', 'ریاضی', 'انسانی'];

    #[OA\Get(
        path: '/api/v1/bot/ping',
        tags: ['Bot'],
        summary: 'Bot gateway health check',
        operationId: 'botPing',
        security: [['botKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Service is reachable', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
        ]
    )]
    public function ping(Request $request, Response $response): Response
    {
        return ResponseHelper::json($response, [
            'status'           => 'ok',
            'utc_time'         => IranDay::nowUtc(),
            'iran_date'        => IranDay::today(),
            'iran_date_jalali' => IranDay::jalali(),
        ]);
    }

    #[OA\Get(
        path: '/api/v1/bot/me',
        tags: ['Bot'],
        summary: 'Resolve the acting bot account',
        operationId: 'botMe',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The resolved actor', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
        ]
    )]
    public function me(Request $request, Response $response): Response
    {
        /** @var array $actor */
        $actor = (array) ($request->getAttribute('bot_actor') ?? []);
        $link = isset($actor['link']) && is_array($actor['link']) ? $actor['link'] : [];

        $chatId = (int) ($link['chat_id'] ?? $actor['chat_id'] ?? 0);
        $telegramUserId = (int) ($link['telegram_user_id'] ?? $actor['telegram_user_id'] ?? 0);
        $isBlocked = (int) ($link['is_blocked'] ?? $actor['is_blocked'] ?? 0) === 1;
        $linkedAt = $link['linked_at'] ?? $actor['linked_at'] ?? null;

        $context = [
            'chat_id'    => $chatId,
            'account_id' => (int) ($actor['account_id'] ?? 0),
            'role'       => (string) ($actor['role'] ?? ''),
        ];

        if ($isBlocked) {
            Logger::warning('Bot: me requested by blocked link', $context);
        } else {
            Logger::info('Bot: me', $context);
        }

        return ResponseHelper::json($response, [
            'role'             => $actor['role'] ?? null,
            'account_id'       => $actor['account_id'] ?? null,
            'name'             => $actor['name'] ?? '',
            'telegram_user_id' => $telegramUserId,
            'chat_id'          => $chatId,
            'is_blocked'       => $isBlocked,
            'linked_at'        => $linkedAt,
        ]);
    }

    /** POST /bot/resolve */
    #[OA\Post(
        path: '/api/v1/bot/resolve',
        tags: ['Bot'],
        summary: 'Resolve a chat to its linked account',
        operationId: 'botResolve',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['chat_id'],
                properties: [
                    new OA\Property(property: 'chat_id', type: 'integer'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The linked account for the chat', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function resolve(Request $request, Response $response): Response
    {
        $chatId = $this->chatId($this->body($request));

        $accounts = TelegramLink::findByChatId($chatId);
        if (!$accounts) {
            Logger::debug('Bot: resolve found no link', ['chat_id' => $chatId]);
            throw new ApiException('این چت به حسابی وصل نیست', 404, 'NOT_LINKED');
        }

        Logger::info('Bot: resolve', [
            'chat_id'    => $chatId,
            'account_id' => (int) $accounts[0]['id'],
            'role'       => (string) $accounts[0]['role'],
        ]);

        return ResponseHelper::json($response, [
            'user' => $this->userPayload($accounts[0], $chatId),
        ]);
    }

    /** POST /bot/link-phone */
    #[OA\Post(
        path: '/api/v1/bot/link-phone',
        tags: ['Bot'],
        summary: 'Link a chat to an account by phone number',
        operationId: 'botLinkPhone',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['chat_id', 'phone'],
                properties: [
                    new OA\Property(property: 'chat_id', type: 'integer'),
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The matched account, or `user: null` when no account has that phone', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 409, description: 'The chat or the account is already linked elsewhere', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function linkPhone(Request $request, Response $response): Response
    {
        $body   = $this->body($request);
        $chatId = $this->chatId($body);
        $phone  = $this->phone($body);

        $user = User::findByUsername($phone);
        if (!$user) {
            Logger::debug('Bot: link-phone found no matching account', ['chat_id' => $chatId]);
            return ResponseHelper::json($response, ['user' => null]);
        }

        $context = [
            'chat_id'    => $chatId,
            'account_id' => (int) $user['id'],
            'role'       => (string) $user['role'],
        ];

        $linkedHere = TelegramLink::findByChatId($chatId);
        if ($linkedHere && !$this->containsUsername($linkedHere, $phone)) {
            Logger::warning('Bot: link-phone rejected, chat already linked to another account', $context);
            throw new ApiException('این چت قبلاً به حساب دیگری وصل شده است', 409, 'CHAT_ALREADY_LINKED');
        }

        if (!empty($user['chat_id']) && (int) $user['chat_id'] !== $chatId) {
            Logger::warning('Bot: link-phone rejected, account already linked elsewhere', $context);
            throw new ApiException('این حساب قبلاً به تلگرام دیگری وصل شده است', 409, 'USER_ALREADY_LINKED');
        }

        TelegramLink::attachChatId((int) $user['id'], $chatId);

        Logger::info('Bot: link-phone attached', $context);

        return ResponseHelper::json($response, [
            'user' => $this->userPayload($user, $chatId),
        ]);
    }

    /** POST /bot/register */
    #[OA\Post(
        path: '/api/v1/bot/register',
        tags: ['Bot'],
        summary: 'Self-register a student through the bot and link the chat',
        operationId: 'botRegister',
        security: [['botKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['chat_id', 'phone', 'full_name', 'grade', 'major'],
                properties: [
                    new OA\Property(property: 'chat_id', type: 'integer'),
                    new OA\Property(property: 'phone', type: 'string', example: '09120000000'),
                    new OA\Property(property: 'full_name', type: 'string'),
                    new OA\Property(property: 'grade', type: 'integer', enum: [7, 8, 9, 10, 11, 12]),
                    new OA\Property(property: 'major', type: 'string', enum: ['راهنمایی', 'تجربی', 'ریاضی', 'انسانی']),
                    new OA\Property(property: 'national_id', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'The newly created and linked account', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 409, description: 'The phone or the chat is already registered', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 500, ref: '#/components/responses/ServerError'),
        ]
    )]
    public function register(Request $request, Response $response): Response
    {
        $body     = $this->body($request);
        $chatId   = $this->chatId($body);
        $phone    = $this->phone($body);
        $fullName = trim((string) ($body['full_name'] ?? ''));
        $grade    = (int) ($body['grade'] ?? 0);
        $major    = (string) ($body['major'] ?? '');
        $national_id = $body['national_id'] ?? null;   // ← اصلاح شد

        if (mb_strlen($fullName) < 2 || $grade < 7 || $grade > 12 || !in_array($major, self::MAJORS, true)) {
            Logger::debug('Bot: register validation failed', [
                'chat_id' => $chatId,
                'grade'   => $grade,
                'major'   => $major,
            ]);
            throw new ApiException('اطلاعات ثبت‌نام نامعتبر است', 422, 'VALIDATION_ERROR');
        }
        if ($grade <= 9) {
            $major = 'راهنمایی';
        }

        if (User::findByUsername($phone)) {
            Logger::warning('Bot: register rejected, phone already registered', ['chat_id' => $chatId]);
            throw new ApiException('این شماره قبلاً ثبت شده است', 409, 'PHONE_ALREADY_REGISTERED');
        }
        if (TelegramLink::findByChatId($chatId)) {
            Logger::warning('Bot: register rejected, chat already linked', ['chat_id' => $chatId]);
            throw new ApiException('این چت قبلاً به حسابی وصل شده است', 409, 'CHAT_ALREADY_LINKED');
        }

        // Creates the student AND its users row (username = phone) in one transaction.
        try {
            (new StudentService())->create([
                'name'        => $fullName,
                'grade'       => $grade,
                'field'       => $major,
                'phone'       => $phone,
                'national_id' => $national_id,
                'chat_id'     => $chatId,
            ]);
        } catch (\Throwable $e) {
            Logger::error('Bot: register failed to create student', [
                'chat_id'    => $chatId,
                'grade'      => $grade,
                'major'      => $major,
                'error'      => $e->getMessage(),
                'exception'  => $e::class,
                'file'       => $e->getFile(),
                'line'       => $e->getLine(),
            ]);
            throw new ApiException('خطا در ثبت‌نام دانش‌آموز', 500, 'REGISTER_FAILED');
        }

        $user = User::findByUsername($phone);
        if (!$user) {
            Logger::error('Bot: register could not reload created account', [
                'chat_id' => $chatId,
                'grade'   => $grade,
            ]);
            throw new ApiException('ساخت حساب ناموفق بود', 500, 'REGISTER_FAILED');
        }

        TelegramLink::attachChatId((int) $user['id'], $chatId);

        Logger::info('Bot: register completed', [
            'chat_id'    => $chatId,
            'account_id' => (int) $user['id'],
            'student_id' => (int) $user['linked_id'],
            'grade'      => $grade,
            'major'      => $major,
        ]);

        return ResponseHelper::json($response, [
            'user' => $this->userPayload($user, $chatId),
        ]);
    }

    // ---------------------------------------------------------------- helpers

    private function body(Request $request): array
    {
        $body = $request->getParsedBody();
        return is_array($body) ? $body : [];
    }

    private function chatId(array $body): int
    {
        $chatId = (int) ($body['chat_id'] ?? 0);
        if ($chatId === 0) {
            throw new ApiException('chat_id الزامی است', 422, 'VALIDATION_ERROR');
        }
        return $chatId;
    }

    private function phone(array $body): string
    {
        $phone = $this->normalizePhone((string) ($body['phone'] ?? ''));
        if (!preg_match('/^09\d{9}$/', $phone)) {
            throw new ApiException('شماره موبایل نامعتبر است', 422, 'VALIDATION_ERROR');
        }
        return $phone;
    }


    /** Persian/Arabic digits -> Latin; +98 / 0098 / 98 / 9xxxxxxxxx -> 09xxxxxxxxx */
    private function normalizePhone(string $raw): string
    {
        $raw = strtr($raw, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $d = preg_replace('/\D+/', '', $raw) ?? '';

        if (str_starts_with($d, '0098')) {
            $d = '0' . substr($d, 4);
        } elseif (str_starts_with($d, '98') && strlen($d) === 12) {
            $d = '0' . substr($d, 2);
        } elseif (strlen($d) === 10 && $d[0] === '9') {
            $d = '0' . $d;
        }
        return $d;
    }

    private function containsUsername(array $accounts, string $username): bool
    {
        foreach ($accounts as $a) {
            if (($a['username'] ?? null) === $username) {
                return true;
            }
        }
        return false;
    }

    /** Shape expected by FamoApi::userAsLink(). */
    private function userPayload(array $user, int $chatId): array
    {
        $role = (string) ($user['role'] ?? '');
        $linkedId = (int) ($user['linked_id'] ?? $user['account_id'] ?? 0);
        $name = $user['full_name'] ?? $user['name'] ?? null;

        if (!$name && $linkedId > 0) {
            if ($role === 'student') {
                $student = Student::findById($linkedId);
                $name = $student['name'] ?? '';
            } elseif ($role === 'supporter') {
                $supporter = \App\Modules\Supporters\Supporter::findById($linkedId);
                $name = $supporter['name'] ?? '';
            } elseif ($role === 'admin') {
                $admin = \App\Modules\Admins\Admin::findById($linkedId);
                $name = $admin['name'] ?? '';
            }
        }

        return [
            'id'        => (int) ($user['id'] ?? 0),
            'role'      => $role,
            'linked_id' => $linkedId,
            'full_name' => (string) $name,
            'chat_id'   => $chatId,
        ];
    }
}