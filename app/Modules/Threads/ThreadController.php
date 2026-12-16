<?php
declare(strict_types=1);

namespace App\Modules\Threads;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ThreadController
{
    public function __construct(private ThreadService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/bot/threads/messages',
        tags: ['BotThreads'],
        summary: 'Send a student message into today\'s thread',
        operationId: 'botThreadsSendMessage',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'text', type: 'string', nullable: true),
                    new OA\Property(
                        property: 'attachments',
                        type: 'array',
                        nullable: true,
                        items: new OA\Items(
                            properties: [
                                new OA\Property(property: 'kind', type: 'string'),
                                new OA\Property(property: 'tg_file_id', type: 'string'),
                                new OA\Property(property: 'file_name', type: 'string', nullable: true),
                                new OA\Property(property: 'mime_type', type: 'string', nullable: true),
                                new OA\Property(property: 'file_size', type: 'integer', nullable: true),
                            ],
                            type: 'object'
                        )
                    ),
                    new OA\Property(property: 'day', type: 'string', format: 'date', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'The stored message', content: new OA\JsonContent(ref: '#/components/schemas/Message')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function sendMessage(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $body = $request->getParsedBody() ?? [];

        if ($body === [] || (!isset($body['text']) && !isset($body['attachments']))) {
            throw new ApiException('متن پیام یا پیوست الزامی است', 422, 'VALIDATION_ERROR');
        }

        $validator = new \App\Core\Validator();
        if (isset($body['text']) && $body['text'] !== null) {
            $validator->string('text', 'متن پیام', $body['text']);
        }
        if (isset($body['attachments']) && $body['attachments'] !== null && !is_array($body['attachments'])) {
            $validator->addError('attachments', 'پیوست‌ها باید آرایه باشند');
        }
        if (isset($body['day']) && $body['day'] !== '') {
            $validator->date('day', 'تاریخ روز', $body['day']);
        }
        $validator->validateOrThrow();

        return ResponseHelper::json($response, $this->service->sendStudentMessage($actor, $body), null, 201);
    }

    #[OA\Get(
        path: '/api/v1/bot/threads/day',
        tags: ['BotThreads'],
        summary: 'Get the thread and messages for a single day',
        operationId: 'botThreadsGetDay',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
            new OA\Parameter(name: 'student_id', in: 'query', required: false, description: 'Required for supporter/admin actors.', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'day', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, default: 50)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The day thread with its messages', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function getDay(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $query = $request->getQueryParams();

        $studentId = isset($query['student_id']) ? (int) $query['student_id'] : null;
        $day       = isset($query['day']) ? (string) $query['day'] : null;
        $page      = (int) ($query['page'] ?? 1);
        $perPage   = (int) ($query['perPage'] ?? 50);

        // دانشجو خودش رو از actor می‌شناسه؛ فقط پشتیبان/ادمین باید student_id بدن
        if ($studentId === null && ($actor['role'] ?? '') !== 'student') {
            throw new ApiException('شناسه دانش‌آموز الزامی است', 422, 'VALIDATION_ERROR');
        }

        return ResponseHelper::json(
            $response,
            $this->service->getDay($actor, $studentId, $day, $page, $perPage)
        );
    }

    #[OA\Get(
        path: '/api/v1/bot/threads/weekly',
        tags: ['BotThreads'],
        summary: 'Get the weekly report status for a student',
        operationId: 'botThreadsWeekly',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
            new OA\Parameter(name: 'student_id', in: 'query', required: false, description: 'Required for supporter/admin actors.', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'week_start', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Per-day report status for the week', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function weekly(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $query = $request->getQueryParams();

        $studentId = isset($query['student_id']) ? (int) $query['student_id'] : null;
        $weekStart = isset($query['week_start']) ? (string) $query['week_start'] : null;

        return ResponseHelper::json(
            $response,
            $this->service->weekly($actor, $studentId, $weekStart)
        );
    }

    #[OA\Post(
        path: '/api/v1/bot/threads/read',
        tags: ['BotThreads'],
        summary: 'Mark thread messages as read',
        operationId: 'botThreadsMarkRead',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer', nullable: true, description: 'Required for supporter/admin actors.'),
                    new OA\Property(property: 'day', type: 'string', format: 'date', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Number of messages marked as read', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function markRead(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        if (isset($body['student_id']) && $body['student_id'] !== '') {
            $validator->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id']);
        }
        if (isset($body['day']) && $body['day'] !== '') {
            $validator->date('day', 'تاریخ روز', $body['day']);
        }
        $validator->validateOrThrow();

        $studentId = isset($body['student_id']) ? (int) $body['student_id'] : null;
        $day       = isset($body['day']) ? (string) $body['day'] : null;

        // دانشجو برای خودش student_id نمی‌فرسته
        if ($studentId === null && ($actor['role'] ?? '') !== 'student') {
            throw new ApiException('شناسه دانش‌آموز الزامی است', 422, 'VALIDATION_ERROR');
        }

        return ResponseHelper::json(
            $response,
            $this->service->markRead($actor, $studentId, $day)
        );
    }
}