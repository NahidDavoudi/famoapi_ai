<?php

declare(strict_types=1);

namespace App\Modules\TeacherQuestions;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class TeacherQuestionController
{
    public function __construct(private TeacherQuestionService $service)
    {
    }

    #[OA\Get(
        path: '/api/v1/teacher/question-mark-tags',
        tags: ['TeacherQuestions'],
        summary: 'List active question-mark reason tags',
        operationId: 'teacherQuestionMarkTagsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Active tag catalog', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function listTags(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->service->listActiveTags());
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/teacher/students/{student_id}/exams',
        tags: ['TeacherQuestions'],
        summary: 'List exams for a referred student with finalized/draft/manual classification',
        operationId: 'teacherStudentExamsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'student_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'referral_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', description: 'Admin only.', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Student exam list and classroom availability', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function listStudentExams(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        if (!$user) {
            return ResponseHelper::error($response, 'FORBIDDEN', 'دسترسی غیرمجاز', 403);
        }

        try {
            $data = $this->service->listStudentExams($user, (int) ($args['student_id'] ?? 0), $request->getQueryParams());
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Get(
        path: '/api/v1/teacher/exam-sessions/{exam_session_id}/questions',
        tags: ['TeacherQuestions'],
        summary: 'List lesson-filtered finalized electronic questions for a referred student exam session',
        operationId: 'teacherExamQuestionsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'exam_session_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'referral_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', description: 'Admin only.', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Filtered question units with marks and tag catalog', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function getExamQuestions(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        if (!$user) {
            return ResponseHelper::error($response, 'FORBIDDEN', 'دسترسی غیرمجاز', 403);
        }

        try {
            $data = $this->service->getExamQuestions($user, (int) ($args['exam_session_id'] ?? 0), $request->getQueryParams());
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Put(
        path: '/api/v1/teacher/exam-sessions/{exam_session_id}/question-marks',
        tags: ['TeacherQuestions'],
        summary: 'Create or update a question mark and optional tags (idempotent)',
        operationId: 'teacherQuestionMarksUpsert',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'exam_session_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['lernito_question_id'],
                properties: [
                    new OA\Property(property: 'lernito_question_id', type: 'string'),
                    new OA\Property(property: 'sub_part_index', type: 'integer', nullable: true),
                    new OA\Property(property: 'referral_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'tag_ids', type: 'array', items: new OA\Items(type: 'integer')),
                    new OA\Property(property: 'instructor_id', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Mark updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 201, description: 'Mark created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, ref: '#/components/responses/Conflict'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function upsertMark(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        if (!$user) {
            return ResponseHelper::error($response, 'FORBIDDEN', 'دسترسی غیرمجاز', 403);
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->upsertMark($user, (int) ($args['exam_session_id'] ?? 0), $body);
            $status = $result['created'] ? 201 : 200;
            return ResponseHelper::json($response, $result['mark'], null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Delete(
        path: '/api/v1/teacher/exam-sessions/{exam_session_id}/question-marks',
        tags: ['TeacherQuestions'],
        summary: 'Remove a question mark (idempotent)',
        operationId: 'teacherQuestionMarksDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'exam_session_id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'lernito_question_id', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'sub_part_index', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'referral_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'instructor_id', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Mark removed', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, ref: '#/components/responses/Conflict'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function deleteMark(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        if (!$user) {
            return ResponseHelper::error($response, 'FORBIDDEN', 'دسترسی غیرمجاز', 403);
        }

        $body = $request->getParsedBody();
        $payload = array_merge($request->getQueryParams(), is_array($body) ? $body : []);

        try {
            $result = $this->service->deleteMark($user, (int) ($args['exam_session_id'] ?? 0), $payload);
            return ResponseHelper::json($response, $result);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }
}
