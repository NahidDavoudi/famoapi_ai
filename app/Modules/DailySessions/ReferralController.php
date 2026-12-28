<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ReferralController
{
    public function __construct(private ReferralService $service)
    {
    }

    #[OA\Post(
        path: '/api/v1/daily-sessions/{id}/referrals',
        tags: ['Referrals'],
        summary: 'Create a remedial referral from a daily session',
        operationId: 'referralsCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Daily session id.', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['student_id', 'classroom_id'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer'),
                    new OA\Property(property: 'classroom_id', type: 'integer'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Referral created', content: new OA\JsonContent(ref: '#/components/schemas/Referral')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function create(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->create((int) $args['id'], $body, $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 201, true, $result);
    }

    #[OA\Post(
        path: '/api/v1/referrals/{id}/cancel',
        tags: ['Referrals'],
        summary: 'Cancel a pending referral',
        operationId: 'referralsCancel',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Referral cancelled', content: new OA\JsonContent(ref: '#/components/schemas/Referral')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function cancel(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $result = $this->service->cancel((int) $args['id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    #[OA\Get(
        path: '/api/v1/teacher/referrals',
        tags: ['Referrals'],
        summary: 'List today\'s referrals for the authenticated teacher',
        operationId: 'referralsTeacherList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'instructor_id', in: 'query', description: 'Admin only: restrict to a single instructor.', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Referrals for today\'s session', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function teacherReferrals(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $query = $request->getQueryParams();

        try {
            $result = $this->service->listForTeacher($user, $query);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    #[OA\Post(
        path: '/api/v1/referrals/{id}/start',
        tags: ['Referrals'],
        summary: 'Start an in-progress referral',
        operationId: 'referralsStart',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Referral started', content: new OA\JsonContent(ref: '#/components/schemas/Referral')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function start(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $result = $this->service->start((int) $args['id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    #[OA\Post(
        path: '/api/v1/referrals/{id}/end',
        tags: ['Referrals'],
        summary: 'End an in-progress referral',
        operationId: 'referralsEnd',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Referral completed', content: new OA\JsonContent(ref: '#/components/schemas/Referral')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function end(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->end((int) $args['id'], $user, $body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    public function saveComment(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }
        $comment = array_key_exists('teacher_comment', $body) && is_string($body['teacher_comment'])
            ? $body['teacher_comment']
            : null;

        try {
            $result = $this->service->saveComment((int) $args['id'], $user, $comment);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    /**
     * @OA\Patch(
     *     path: '/api/v1/referrals/{id}/topics',
     *     tags: ['Referrals'],
     *     summary: 'Update referral topics (only while status is referred)',
     *     operationId: 'referralsUpdateTopics',
     *     security: [['bearerAuth' => []], ['cookieAuth' => []]],
     *     parameters: [
     *         new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
     *     ],
     *     requestBody: new OA\RequestBody(
     *         required: true,
     *         content: new OA\JsonContent(
     *             required: ['topics'],
     *             properties: [
     *                 new OA\Property(
     *                     property: 'topics',
     *                     type: 'array',
     *                     items: new OA\Items(
     *                         type: 'object',
     *                         properties: [
     *                             new OA\Property(property: 'curriculum_node_id', type: 'integer', nullable: true),
     *                             new OA\Property(property: 'topic_label_snapshot', type: 'string'),
     *                             new OA\Property(property: 'wrong_count_snapshot', type: 'integer'),
     *                             new OA\Property(property: 'blank_count_snapshot', type: 'integer'),
     *                             new OA\Property(property: 'is_unmapped', type: 'boolean'),
     *                             new OA\Property(property: 'source_exam_session_id', type: 'integer', nullable: true),
     *                         ]
     *                     )
     *                 ),
     *             ]
     *         )
     *     ),
     *     responses: [
     *         new OA\Response(response: 200, description: 'Topics updated', content: new OA\JsonContent(ref: '#/components/schemas/Referral')),
     *         new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
     *         new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
     *         new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
     *         new OA\Response(response: 409, ref: '#/components/responses/Conflict'),
     *         new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
     *     ]
     * )
     */
    public function updateTopics(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }
        $topics = $body['topics'] ?? [];

        try {
            $result = $this->service->updateReferralTopics((int) $args['id'], $topics, $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        // Return the full updated referral
        $updated = $this->service->findDetailedById(Database::getConnection(), (int) $args['id']);
        return $this->json($response, 200, true, $updated);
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
