<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Internal-manager + admin endpoints for triggering asynchronous Lernito shelf-list sync,
 * inspecting progress, and lazy per-shelf content preparation.
 */
final class LernitoController
{
    private ?LernitoSyncService $service;
    private ?LernitoShelfContentService $contentService;

    public function __construct(
        ?LernitoSyncService $service = null,
        ?LernitoShelfContentService $contentService = null
    ) {
        $this->service = $service;
        $this->contentService = $contentService;
    }

    private function shelfContentService(): LernitoShelfContentService
    {
        return $this->contentService ?? new LernitoShelfContentService();
    }

    /**
     * GET /api/v1/admin/lernito/shelves/{id}/content
     * Lazy per-shelf content preparation: fetches missing question content and
     * answer keys ONLY when this shelf is not prepared yet (or its records
     * changed), otherwise serves everything from MySQL with zero Lernito calls.
     */
    #[OA\Get(
        path: '/api/v1/admin/lernito/shelves/{id}/content',
        tags: ['Lernito'],
        summary: 'Get prepared content for a Lernito shelf',
        operationId: 'lernitoShelfContent',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Lernito shelf id.', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Shelf content', content: new OA\JsonContent(ref: '#/components/schemas/LernitoShelf')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function shelfContent(Request $request, Response $response, array $args): Response
    {
        $shelfId = (int) ($args['id'] ?? 0);
        try {
            $data = $this->shelfContentService()->prepare($shelfId);
            return ResponseHelper::json($response, $data, null, 200);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/admin/lernito/shelves/{id}/content/refresh
     * Explicit operator action: force re-fetch of missing questions + answer
     * keys for ONE shelf. This is the only path that always hits Lernito.
     */
    #[OA\Post(
        path: '/api/v1/admin/lernito/shelves/{id}/content/refresh',
        tags: ['Lernito'],
        summary: 'Force-refresh the content of a Lernito shelf',
        operationId: 'lernitoShelfContentRefresh',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Lernito shelf id.', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Refreshed shelf content', content: new OA\JsonContent(ref: '#/components/schemas/LernitoShelf')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
    public function refreshShelfContent(Request $request, Response $response, array $args): Response
    {
        $shelfId = (int) ($args['id'] ?? 0);
        try {
            $data = $this->shelfContentService()->refresh($shelfId);
            return ResponseHelper::json($response, $data, null, 200);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    /**
     * POST /api/v1/admin/lernito/sync
     * Launches background CLI sync and returns 202 Accepted immediately.
     * Returns 409 Conflict when the Redis sync lock is already active.
     */
    #[OA\Post(
        path: '/api/v1/admin/lernito/sync',
        tags: ['Lernito'],
        summary: 'Enqueue an asynchronous Lernito sync',
        operationId: 'lernitoTriggerSync',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'account', type: ['string', 'array'], items: new OA\Items(type: 'string'), description: 'Account name or list of account names.'),
                    new OA\Property(property: 'accounts', type: ['string', 'array'], items: new OA\Items(type: 'string'), nullable: true, description: 'Alias for `account`.'),
                    new OA\Property(property: 'mode', type: 'string', default: 'sync'),
                    new OA\Property(property: 'force_links', type: 'boolean'),
                    new OA\Property(property: 'retry_missing', type: 'boolean'),
                    new OA\Property(property: 'max_questions', type: 'integer', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 202, description: 'Sync job accepted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function triggerSync(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $user = $request->getAttribute('user');
        $actorId = isset($user->sub) ? (string) $user->sub : (isset($user->id) ? (string) $user->id : 'unknown');

        $requestedAccount = $body['account'] ?? $body['accounts'] ?? null;
        if ($requestedAccount !== null && !is_string($requestedAccount) && !is_array($requestedAccount)) {
            return ResponseHelper::error(
                $response,
                'VALIDATION_ERROR',
                'فیلد account باید رشته یا آرایه‌ای از نام اکانت‌های معتبر باشد.',
                422
            );
        }

        $options = [
            'mode'          => isset($body['mode']) && is_string($body['mode']) ? $body['mode'] : 'sync',
            'force_links'   => !empty($body['force_links']),
            'retry_missing' => !empty($body['retry_missing']),
            'triggered_by'  => 'admin:' . $actorId,
        ];

        if (array_key_exists('max_questions', $body) && $body['max_questions'] !== null && $body['max_questions'] !== '') {
            if (!is_numeric($body['max_questions'])) {
                return ResponseHelper::error(
                    $response,
                    'VALIDATION_ERROR',
                    'مقدار max_questions باید عدد صحیح باشد.',
                    422
                );
            }
            $options['max_questions'] = (int) $body['max_questions'];
        }

        try {
            $result = $this->syncService()->enqueueAsyncSync($requestedAccount, $options);
            return ResponseHelper::json($response, $result, null, 202);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (InvalidArgumentException $e) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', $e->getMessage(), 422);
        }
    }

    /**
     * GET /api/v1/admin/lernito/sync/status
     * Returns current lock status, active/last job progress, last_error, and DB stats.
     */
    #[OA\Get(
        path: '/api/v1/admin/lernito/sync/status',
        tags: ['Lernito'],
        summary: 'Get the current Lernito sync status',
        operationId: 'lernitoSyncStatus',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Sync status', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
        ]
    )]
    public function syncStatus(Request $request, Response $response): Response
    {
        $status = $this->syncService()->getSyncStatus();
        return ResponseHelper::json($response, $status, null, 200);
    }

    /**
     * POST /api/v1/admin/lernito/missing/retry
     * Resets cooldown/attempts on exhausted lernito_missing_questions rows for an account,
     * and optionally enqueues an asynchronous sync (`trigger_sync: true`).
     */
    #[OA\Post(
        path: '/api/v1/admin/lernito/missing/retry',
        tags: ['Lernito'],
        summary: 'Reset exhausted missing-question entries and optionally resync',
        operationId: 'lernitoRetryMissing',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['account'],
                properties: [
                    new OA\Property(property: 'account', type: 'string', description: 'Exactly one account name.'),
                    new OA\Property(property: 'lernito_ids', type: 'array', maxItems: 100, items: new OA\Items(type: 'string'), nullable: true),
                    new OA\Property(property: 'trigger_sync', type: 'boolean', description: 'Also enqueue an asynchronous sync.'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Missing entries reset', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 202, description: 'Missing entries reset and sync enqueued', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function retryMissing(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $user = $request->getAttribute('user');
        $actorId = isset($user->sub) ? (string) $user->sub : (isset($user->id) ? (string) $user->id : 'unknown');

        $requestedAccount = $body['account'] ?? null;
        if (!is_string($requestedAccount) || trim($requestedAccount) === '') {
            return ResponseHelper::error(
                $response,
                'VALIDATION_ERROR',
                'فیلد account الزامی است.',
                422
            );
        }

        $service = $this->syncService();
        try {
            $accounts = $service->getConfig()->resolveTargetAccounts($requestedAccount);
            if (count($accounts) !== 1) {
                return ResponseHelper::error(
                    $response,
                    'VALIDATION_ERROR',
                    'برای بازنشانی سوالات غایب، دقیقاً یک اکانت مشخص کنید.',
                    422
                );
            }
            $account = $accounts[0];
        } catch (InvalidArgumentException $e) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', $e->getMessage(), 422);
        }

        $ids = null;
        if (array_key_exists('lernito_ids', $body) && $body['lernito_ids'] !== null) {
            if (!is_array($body['lernito_ids'])) {
                return ResponseHelper::error(
                    $response,
                    'VALIDATION_ERROR',
                    'فیلد lernito_ids باید آرایه باشد.',
                    422
                );
            }
            if (count($body['lernito_ids']) > 100) {
                return ResponseHelper::error(
                    $response,
                    'VALIDATION_ERROR',
                    'حداکثر ۱۰۰ شناسه در هر درخواست مجاز است.',
                    422
                );
            }
            $ids = [];
            foreach ($body['lernito_ids'] as $rawId) {
                $s = trim((string) $rawId);
                if ($s === '' || preg_match(LernitoClient::QUESTION_ID_PATTERN, $s) !== 1) {
                    return ResponseHelper::error(
                        $response,
                        'VALIDATION_ERROR',
                        "شناسه سوال نامعتبر در lernito_ids: {$s}",
                        422
                    );
                }
                $ids[] = $s;
            }
        }

        $resetCount = $service->getRepository()->resetMissingQuestionsForRetry($account, $ids);
        $triggerSync = !empty($body['trigger_sync']);

        if ($triggerSync) {
            try {
                $job = $service->enqueueAsyncSync($account, [
                    'mode'          => 'sync',
                    'retry_missing' => true,
                    'triggered_by'  => 'admin:' . $actorId,
                ]);
                return ResponseHelper::json($response, [
                    'account'     => $account,
                    'reset_count' => $resetCount,
                    'sync_job'    => $job,
                ], null, 202);
            } catch (ApiException $e) {
                return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
            }
        }

        return ResponseHelper::json($response, [
            'account'     => $account,
            'reset_count' => $resetCount,
            'sync_job'    => null,
        ], null, 200);
    }

    /**
     * POST /api/v1/admin/lernito/shelves/effective-count
     * Internal endpoint for Node shelf service to report the effective question count.
     * Authenticated via X-Internal-Service-Key header (service-to-service).
     * Validates that the provided records_hash matches the shelf's current records_hash.
     * Only updates if hash matches; otherwise returns 409.
     */
    #[OA\Post(
        path: '/api/v1/admin/lernito/shelves/effective-count',
        tags: ['Lernito'],
        summary: 'Store effective question count from Node shelf service',
        operationId: 'lernitoStoreEffectiveCount',
        security: [['internalServiceKey' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['lernito_shelf_id', 'account', 'records_hash', 'effective_question_count'],
                properties: [
                    new OA\Property(property: 'lernito_shelf_id', type: 'string', description: 'Lernito shelf ID (24-hex)'),
                    new OA\Property(property: 'account', type: 'string', description: 'Lernito account name'),
                    new OA\Property(property: 'records_hash', type: 'string', minLength: 64, maxLength: 64, description: 'SHA-256 hash of shelf records'),
                    new OA\Property(property: 'effective_question_count', type: 'integer', minimum: 0, description: 'Effective question count (sub-parts expanded, descriptive removed)'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Effective count stored', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 409, description: 'Hash mismatch - shelf records have changed', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    public function storeEffectiveCount(Request $request, Response $response): Response
    {
        // Verify service key
        $configuredKey = (string) ($_ENV['LERNITO_INTERNAL_SERVICE_KEY'] ?? '');
        if ($configuredKey === '') {
            error_log('[storeEffectiveCount] LERNITO_INTERNAL_SERVICE_KEY not configured');
            return ResponseHelper::error($response, 'SERVICE_NOT_CONFIGURED', 'Internal service not configured', 500);
        }
        $providedKey = $request->getHeaderLine('X-Internal-Service-Key');
        if ($providedKey === '' || !hash_equals($configuredKey, $providedKey)) {
            return ResponseHelper::error($response, 'UNAUTHORIZED', 'Invalid internal service key', 401);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $lernitoShelfId = trim((string) ($body['lernito_shelf_id'] ?? ''));
        $account = isset($body['account']) && is_string($body['account']) ? strtolower(trim($body['account'])) : '';
        $recordsHash = strtolower(trim((string) ($body['records_hash'] ?? '')));
        $effectiveCount = isset($body['effective_question_count']) && is_numeric($body['effective_question_count']) ? (int) $body['effective_question_count'] : -1;

        if (!preg_match('/^[a-f0-9]{24}$/i', $lernitoShelfId)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'شناسه شلف Lernito نامعتبر است.', 422);
        }
        if ($account === '' || !preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $account)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'اکانت Lernito نامعتبر است.', 422);
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $recordsHash)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'هش محتوای شلف نامعتبر است.', 422);
        }
        if ($effectiveCount < 0) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'شمارش مؤثر سؤال نامعتبر است.', 422);
        }

        $repo = new LernitoRepository();
        $shelfStmt = $repo->getPdo()->prepare('SELECT id FROM lernito_shelves WHERE lernito_id = :lernito_id AND account = :account LIMIT 1');
        $shelfStmt->execute([':lernito_id' => $lernitoShelfId, ':account' => $account]);
        $shelf = $shelfStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($shelf)) {
            return ResponseHelper::error($response, 'NOT_FOUND', 'شلف لرنیتو یافت نشد.', 404);
        }
        $shelfId = (int) $shelf['id'];

        $updated = $repo->updateEffectiveQuestionCount($shelfId, $recordsHash, $effectiveCount);
        if (!$updated) {
            return ResponseHelper::error($response, 'HASH_MISMATCH', 'هش محتوای شلف با نسخه فعلی هم‌خوانی ندارد.', 409);
        }

        ExamSessionRepository::invalidateShelfCatalogCache();

        return ResponseHelper::json($response, ['ok' => true, 'shelf_id' => $shelfId, 'effective_question_count' => $effectiveCount], null, 200);
    }

    private function syncService(): LernitoSyncService
    {
        if ($this->service !== null) {
            return $this->service;
        }
        return new LernitoSyncService();
    }
}
