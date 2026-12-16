<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use App\Core\ClientIp;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class CheckinController
{
    public function __construct(private CheckinService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/daily-sessions/{id}/checkin-qr',
        tags: ['Checkin'],
        summary: 'Generate the rotating QR token for teacher check-in',
        operationId: 'checkinGetQr',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Daily session id.', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'QR token payload', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function getQr(Request $request, Response $response, array $args): Response
    {
        try {
            $result = $this->service->generateQr((int) $args['id']);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    #[OA\Post(
        path: '/api/v1/checkin',
        tags: ['Checkin'],
        summary: 'Teacher check-in by scanning the session QR token',
        operationId: 'checkinQr',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['daily_session_id', 'token'],
                properties: [
                    new OA\Property(property: 'daily_session_id', type: 'integer'),
                    new OA\Property(property: 'token', type: 'string', description: 'Rotating QR token.'),
                    new OA\Property(property: 'qr_token', type: 'string', nullable: true, description: 'Alternative field name for `token`.'),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true, description: 'Admin only: check in on behalf of an instructor.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Already checked in', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 201, description: 'Check-in recorded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function checkinQr(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->checkinWithQr($user, $body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['checkin']);
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/checkins/manual',
        tags: ['Checkin'],
        summary: 'Manually record a teacher check-in',
        operationId: 'checkinManual',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Daily session id.', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['instructor_id'],
                properties: [
                    new OA\Property(property: 'instructor_id', type: 'integer'),
                    new OA\Property(property: 'reason', type: 'string', nullable: true, maxLength: 500),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Check-in recorded', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function manualCheckin(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->manualCheckin(
                (int) $args['id'],
                $body,
                $user,
                ClientIp::fromRequest($request)
            );
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 201, true, $result);
    }

    #[OA\Get(
        path: '/api/v1/checkins',
        tags: ['Checkin'],
        summary: 'Admin report of teacher check-ins',
        operationId: 'checkinList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'method', in: 'query', description: 'Filter by check-in method.', schema: new OA\Schema(type: 'string', enum: ['qr', 'manual'])),
            new OA\Parameter(name: 'date_from', in: 'query', description: 'Inclusive lower bound (YYYY-MM-DD).', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'date_to', in: 'query', description: 'Inclusive upper bound (YYYY-MM-DD).', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'instructor_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'daily_session_id', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List of teacher check-ins', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        try {
            $result = $this->service->list($query);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    private function json(Response $response, int $status, bool $success, mixed $data, ?array $error = null): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => $success,
            'data'       => $data,
            'pagination' => null,
            'error'      => $error,
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function error(Response $response, ApiException $e): Response
    {
        return $this->json($response, $e->getHttpStatus(), false, null, [
            'code'    => $e->getErrorCode(),
            'message' => $e->getMessage(),
        ]);
    }
}
