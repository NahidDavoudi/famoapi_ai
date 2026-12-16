<?php

namespace App\Modules\Threads;

use App\Core\ApiException;
use App\Core\Logger;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Module 3: supporter-facing bot endpoints (inbox, student list, unread,
 * reply). Service-key protected and acting on behalf of the linked supporter.
 */
class SupporterThreadController
{
    public function __construct(private ThreadService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/bot/supporter/inbox',
        tags: ['BotSupporterThreads'],
        summary: 'List students with unread messages for the acting supporter',
        operationId: 'botSupporterThreadsInbox',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Students with unread messages', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
        ]
    )]
    public function inbox(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($query['perPage'] ?? 20)));

        return ResponseHelper::json($response, $this->service->inbox($actor, $page, $perPage));
    }

    #[OA\Get(
        path: '/api/v1/bot/supporter/students',
        tags: ['BotSupporterThreads'],
        summary: 'List students assigned to the acting supporter with today\'s status',
        operationId: 'botSupporterThreadsStudents',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The supporter\'s students', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
        ]
    )]
    public function students(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');

        return ResponseHelper::json($response, $this->service->students($actor));
    }

    #[OA\Get(
        path: '/api/v1/bot/supporter/students/{studentId}/unread',
        tags: ['BotSupporterThreads'],
        summary: 'List unread messages from a single student',
        operationId: 'botSupporterThreadsUnread',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 500, default: 200)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Unread messages from the student', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function unread(Request $request, Response $response, array $args): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $query = $request->getQueryParams();
        $limit = max(1, min(500, (int) ($query['limit'] ?? 200)));

        $studentId = (int) ($args['studentId'] ?? 0);
        if ($studentId <= 0) {
            throw new ApiException('شناسه دانش‌آموز الزامی است', 422, 'VALIDATION_ERROR');
        }

        return ResponseHelper::json($response, $this->service->unreadForStudent($actor, $studentId, $limit));
    }

    #[OA\Post(
        path: '/api/v1/bot/supporter/reply',
        tags: ['BotSupporterThreads'],
        summary: 'Send a supporter reply to a student',
        operationId: 'botSupporterThreadsReply',
        security: [['botKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BotRole'),
            new OA\Parameter(ref: '#/components/parameters/BotAccountId'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_id'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer'),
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
            new OA\Response(response: 201, description: 'The stored reply message', content: new OA\JsonContent(ref: '#/components/schemas/Message')),
            new OA\Response(response: 401, ref: '#/components/responses/BotUnauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/BotForbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function reply(Request $request, Response $response): Response
    {
        $actor = $request->getAttribute('bot_actor');
        $body = $request->getParsedBody() ?? [];

        $validator = new \App\Core\Validator();
        $validator
            ->required('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null)
            ->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id'] ?? null);

        if (isset($body['text']) && $body['text'] !== null) {
            $validator->string('text', 'متن پاسخ', $body['text']);
        }
        if (isset($body['attachments']) && $body['attachments'] !== null && !is_array($body['attachments'])) {
            $validator->addError('attachments', 'پیوست‌ها باید آرایه باشند');
        }
        if (isset($body['day']) && $body['day'] !== '') {
            $validator->date('day', 'تاریخ روز', $body['day']);
        }
        $validator->validateOrThrow();

        return ResponseHelper::json($response, $this->service->reply($actor, $body), null, 201);
    }
}
