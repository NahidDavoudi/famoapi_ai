<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ExamEventController
{
    public function __construct(private ?ExamEventService $service = null) {}

    #[OA\Get(
        path: '/api/v1/exam-events',
        tags: ['ExamEvents'],
        summary: 'List exam events and participant entry/finish status for a date',
        operationId: 'examEventsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'exam_date', in: 'query', required: false, schema: new OA\Schema(type: 'string', format: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam events', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        try {
            $date = $request->getQueryParams()['exam_date'] ?? null;
            return ResponseHelper::json($response, $this->service()->list(is_string($date) ? $date : null));
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-events',
        tags: ['ExamEvents'],
        summary: 'Create an exam event with its participant roster',
        operationId: 'examEventsCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['exam_date', 'title', 'student_ids'],
                properties: [
                    new OA\Property(property: 'exam_date', type: 'string', format: 'date'),
                    new OA\Property(property: 'title', type: 'string', maxLength: 180),
                    new OA\Property(property: 'student_ids', type: 'array', items: new OA\Items(type: 'integer')),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Exam event created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function create(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $actorId = is_object($user) && isset($user->sub) ? (int) $user->sub : null;
        try {
            $event = $this->service()->create((array) ($request->getParsedBody() ?? []), $actorId);
            return ResponseHelper::json($response, ['event' => $event], null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-events/{eventId}/students/{studentId}/start',
        tags: ['ExamEvents'],
        summary: 'Record a participant entering an exam; no supervisor approval is required',
        operationId: 'examEventsStartParticipant',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'eventId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam start recorded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Invalid participant state'),
        ]
    )]
    public function start(Request $request, Response $response, array $args): Response
    {
        return $this->markTime($request, $response, $args, 'start');
    }

    #[OA\Post(
        path: '/api/v1/exam-events/{eventId}/students/{studentId}/finish',
        tags: ['ExamEvents'],
        summary: 'Record a participant finishing an exam',
        operationId: 'examEventsFinishParticipant',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'eventId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'studentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Exam finish recorded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Invalid participant state'),
        ]
    )]
    public function finish(Request $request, Response $response, array $args): Response
    {
        return $this->markTime($request, $response, $args, 'finish');
    }

    private function markTime(Request $request, Response $response, array $args, string $phase): Response
    {
        $user = $request->getAttribute('user');
        $actorId = is_object($user) && isset($user->sub) ? (int) $user->sub : null;
        try {
            $result = $this->service()->markTime(
                (int) ($args['eventId'] ?? 0),
                (int) ($args['studentId'] ?? 0),
                $phase,
                $actorId
            );
            return ResponseHelper::json($response, ['participant' => $result]);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    private function service(): ExamEventService
    {
        return $this->service ??= new ExamEventService();
    }
}
