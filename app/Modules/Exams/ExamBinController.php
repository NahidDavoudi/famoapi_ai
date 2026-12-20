<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ExamBinController
{
    public function __construct(private ?ExamBinService $service = null) {}

    #[OA\Get(
        path: '/api/v1/exam-bin',
        tags: ['ExamBin'],
        summary: 'List recoverable exam results without exposing snapshot payloads',
        operationId: 'examBinList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Recoverable exam items', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function list(Request $request, Response $response): Response
    {
        return ResponseHelper::json($response, ['items' => $this->service()->listActive()]);
    }

    #[OA\Delete(
        path: '/api/v1/exam-results/{id}',
        tags: ['ExamBin'],
        summary: 'Move one exam result row into the recoverable Bin',
        operationId: 'examResultsDeleteRow',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Exam result moved to Bin', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function deleteResult(Request $request, Response $response, array $args): Response
    {
        $actorId = $this->actorId($request);
        try {
            return ResponseHelper::json(
                $response,
                ['deleted' => $this->service()->deleteResult((int) ($args['id'] ?? 0), $actorId)]
            );
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Post(
        path: '/api/v1/exam-bin/{id}/restore',
        tags: ['ExamBin'],
        summary: 'Restore one exam result from Bin',
        operationId: 'examBinRestore',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Exam result restored', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 409, description: 'Restore conflict'),
        ]
    )]
    public function restore(Request $request, Response $response, array $args): Response
    {
        try {
            return ResponseHelper::json(
                $response,
                ['result' => $this->service()->restore((int) ($args['id'] ?? 0), $this->actorId($request))]
            );
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    #[OA\Delete(
        path: '/api/v1/exam-bin/{id}',
        tags: ['ExamBin'],
        summary: 'Permanently purge an expired exam Bin record (admin only)',
        operationId: 'examBinPurge',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Exam Bin item purged', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 409, description: 'Purge is not allowed yet'),
        ]
    )]
    public function purge(Request $request, Response $response, array $args): Response
    {
        try {
            return ResponseHelper::json(
                $response,
                ['result' => $this->service()->purge((int) ($args['id'] ?? 0), $this->actorId($request))]
            );
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    private function actorId(Request $request): int
    {
        $user = $request->getAttribute('user');
        return is_object($user) && isset($user->sub) ? (int) $user->sub : 0;
    }

    private function service(): ExamBinService
    {
        return $this->service ??= new ExamBinService();
    }
}
