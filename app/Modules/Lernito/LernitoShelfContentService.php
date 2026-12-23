<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\ApiException;
use App\Core\RedisClient;

/**
 * Lazy, shelf-scoped content preparation (the "open/print one shelf" path).
 *
 * Design goals (agreed architecture):
 *  - Listing shelves reads MySQL only: ZERO Lernito requests.
 *  - Content (questions + answer keys) is fetched ONLY when a shelf is opened
 *    for preview/print, ONLY for the missing question IDs of THAT shelf, and
 *    only when this shelf has no persisted successful status yet.
 *  - Redis set `lernito:questions:ready` (question IDs committed in MySQL) is
 *    the fast pre-filter; a batched MySQL existence check is the fallback and
 *    warms the set. MySQL stays the source of truth.
 *  - Per-shelf lock collapses concurrent double-clicks into one fetch.
 *  - A persisted success row (`lernito_shelf_content`) means later opens cost
 *    ZERO Lernito requests until an explicit refresh or a records_hash change.
 */
final class LernitoShelfContentService
{
    private const LOCK_TTL_SECONDS = 300;
    private const QUESTIONS_READY_SET = LernitoRepository::QUESTIONS_READY_SET;

    private LernitoRepository $repository;
    private LernitoSyncService $syncService;
    private LernitoAnswerKeyStore $keyStore;
    private LernitoClientInterface $answersClient;

    public function __construct(
        ?LernitoRepository $repository = null,
        ?LernitoSyncService $syncService = null,
        ?LernitoAnswerKeyStore $keyStore = null,
        ?LernitoClientInterface $answersClient = null
    ) {
        $this->repository = $repository ?? new LernitoRepository();
        $this->syncService = $syncService ?? new LernitoSyncService(
            repository: $this->repository
        );
        $this->keyStore = $keyStore ?? new LernitoAnswerKeyStore($this->repository->getPdo());
        $this->answersClient = $answersClient ?? new LernitoClient();
    }

    /**
     * Prepare (if needed) and return the full shelf content from MySQL.
     *
     * @return array<string, mixed>
     */
    public function prepare(int $shelfId, bool $force = false): array
    {
        if ($shelfId <= 0) {
            throw new ApiException('شناسه شلف نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $loaded = $this->repository->loadShelfForCounting($shelfId);
        $shelf = $loaded['shelf'];
        if (!is_array($shelf)) {
            throw new ApiException('شلف لرنیتو یافت نشد', 404, 'NOT_FOUND');
        }
        $records = $loaded['records'];
        $lernitoId = (string) ($shelf['lernito_id'] ?? '');
        $account = (string) ($shelf['account'] ?? '');
        $recordsHash = $shelf['records_hash'] ?? null;

        if ($lernitoId === '' || $account === '') {
            throw new ApiException('شناسه یا حساب لرنیتویی شلف موجود نیست', 422, 'SHELF_LERNITO_ID_MISSING');
        }

        $ids = array_values(array_unique(array_map(
            static fn (array $r): string => (string) $r['question_lernito_id'],
            $records
        )));

        $status = $this->repository->findShelfContent($shelfId);
        $statusUsable = is_array($status)
            && (string) ($status['records_hash'] ?? '') === (string) ($recordsHash ?? '')
            && $status['questions_ready_at'] !== null
            && (int) ($status['missing_question_count'] ?? 1) === 0;

        $lockToken = null;
        $ownsLock = false;
        $lockKey = 'lock:lernito:shelf-content:' . $shelfId;
        if (!$statusUsable || $force) {
            // The lock is a best-effort dedupe for concurrent double-clicks.
            // MySQL stays the source of truth: when Redis is unavailable we
            // proceed without it instead of failing every request with 409.
            if (RedisClient::isAvailable()) {
                $lockToken = 'shelfcontent_' . bin2hex(random_bytes(8));
                $ownsLock = RedisClient::acquireLock($lockKey, self::LOCK_TTL_SECONDS, $lockToken);
                if (!$ownsLock) {
                    // Another request is preparing this shelf right now.
                    throw new ApiException(
                        'آماده‌سازی محتوای این شلف در جریان است؛ چند لحظه بعد دوباره تلاش کنید.',
                        409,
                        'SHELF_CONTENT_PREPARING'
                    );
                }
            }
        }

        $ensureResult = null;
        $answersError = null;
        $answersFetched = false;

        try {
            if (!$statusUsable || $force) {
                $ensureResult = $this->ensureQuestionsForShelf($ids, $account, $force);

                // Warm the Redis ready set with IDs verified in MySQL.
                if ($ids !== []) {
                    $this->repository->warmQuestionsReadySet($ids);
                }

                if ($force || !is_array($status) || $status['answers_synced_at'] === null) {
                    $answersError = $this->syncAnswerKeysForShelf($lernitoId, $account, $force);
                    $answersFetched = ($answersError === null);
                }

                // Persist success/error status for this shelf.
                $missingCount = is_array($ensureResult) ? count($ensureResult['missing_ids']) : 0;
                $ensureError = is_array($ensureResult) ? ($ensureResult['error'] ?? null) : null;
                $keyCount = $this->repository->countSyncedAnswerKeys($ids);
                $prevReadyAt = is_array($status) ? ($status['questions_ready_at'] ?? null) : null;
                $questionsReadyAt = ($missingCount === 0 && $ensureError === null)
                    ? gmdate('Y-m-d H:i:s')
                    : $prevReadyAt;
                $this->repository->upsertShelfContent($shelfId, [
                    'records_hash'           => $recordsHash !== null ? (string) $recordsHash : null,
                    'questions_ready_at'     => $questionsReadyAt,
                    'answers_synced_at'      => $answersFetched ? gmdate('Y-m-d H:i:s') : ($status['answers_synced_at'] ?? null),
                    'question_count'         => count($ids),
                    'answer_key_count'       => $keyCount,
                    'missing_question_count' => $missingCount,
                    'last_error'             => $answersError ?? $ensureError,
                ]);
            }
        } finally {
            if ($ownsLock && $lockToken !== null) {
                RedisClient::releaseLock($lockKey, $lockToken);
            }
        }

        return $this->buildPayload($shelfId, $shelf, $records, $ids, [
            'force'           => $force,
            'ensure'          => $ensureResult,
            'answers_fetched' => $answersFetched,
            'answers_error'   => $answersError,
        ]);
    }

    /**
     * Explicit operator action: re-fetch missing questions + answers for one shelf.
     *
     * @return array<string, mixed>
     */
    public function refresh(int $shelfId): array
    {
        return $this->prepare($shelfId, true);
    }

    /**
     * Fetch missing question content in batched chunks (reuses LernitoSyncService).
     *
     * @param array<int, string> $ids
     * @return array{incomplete: bool, fetched: int, missing_ids: array<int, string>, error: ?string}|null
     */
    private function ensureQuestionsForShelf(array $ids, string $account, bool $force): ?array
    {
        if ($ids === []) {
            return null;
        }

        // 1. Redis batch membership check (fast path).
        $flags = RedisClient::sMisMember(self::QUESTIONS_READY_SET, $ids);
        $candidates = [];
        foreach ($ids as $i => $id) {
            if (!($flags[$i] ?? false)) {
                $candidates[] = $id;
            }
        }
        if ($candidates === []) {
            return null; // All known-ready in Redis: zero MySQL, zero Lernito.
        }

        // 2. MySQL truth for candidates Redis did not vouch for (one batched query).
        $uncached = $this->repository->findUncachedQuestionIds($candidates);
        if ($uncached === []) {
            return null;
        }

        // 3. Fetch ONLY the missing IDs through the shared chunked ensure flow.
        return $this->syncService->ensureQuestions($uncached, $account);
    }

    /**
     * Fetch the shelf's answer keys once and persist them. First-sync-wins.
     *
     * @param array<int, string> $ids
     * @return ?string null on success, error message on failure
     */
    private function syncAnswerKeysForShelf(string $lernitoId, string $account, bool $force): ?string
    {
        try {
            $answers = $this->answersClient->fetchShelfAnswers($lernitoId, $account, null, $force);
        } catch (\Throwable $e) {
            error_log('[LernitoShelfContentService] answer fetch failed for shelf ' . $lernitoId . ': ' . $e->getMessage());
            return 'کلید پاسخ از لرنیتو دریافت نشد: ' . $e->getMessage();
        }
        if ($answers === []) {
            // Empty answer set is treated as a failed fetch: never mark the
            // shelf answers-synced on an empty payload.
            return 'پاسخنامه‌ای از لرنیتو برای این شلف برگشت نشد.';
        }
        $this->keyStore->persist($answers);
        return null;
    }

    /**
     * Build the API payload: shelf meta + ordered records + question content
     * (all read from MySQL after preparation).
     *
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $records
     * @param array<int, string> $ids
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function buildPayload(int $shelfId, array $shelf, array $records, array $ids, array $meta): array
    {
        $questionRows = $this->repository->findQuestionsByLernitoIds($ids);
        $partsMap = $this->repository->loadQuestionPartsMap($ids);
        $status = $this->repository->findShelfContent($shelfId);

        $items = [];
        $questionMap = [];
        foreach ($records as $record) {
            $qid = (string) $record['question_lernito_id'];
            $row = $questionRows[$qid] ?? null;
            $key = null;
            if (is_array($row) && $row['answer_key_json'] !== null) {
                $decoded = json_decode((string) $row['answer_key_json'], true);
                $key = is_array($decoded) ? $decoded : null;
            }
            if (is_array($row)) {
                $questionMap[$qid] = $row;
                $questionMap[$qid]['is_multipart'] = $partsMap[$qid]['is_multipart'] ?? ((int) $row['is_multipart'] === 1);
                $questionMap[$qid]['parts'] = $partsMap[$qid]['parts'] ?? [];
            }
            $items[] = [
                'position'          => (int) $record['position'],
                'display_number'    => (int) $record['position'] + 1,
                'question_lernito_id' => $qid,
                'doc_type'          => (string) $record['doc_type'],
                'sub_parts'         => $record['sub_parts'],
                'question'          => $row === null ? null : [
                    'question_type'    => (string) $row['question_type'],
                    'is_multipart'     => (int) $row['is_multipart'] === 1,
                    'is_descriptive'   => (int) $row['is_descriptive'] === 1,
                    'question_html'    => QuestionHtmlSanitizer::sanitizeHtml((string) $row['question_html']),
                    'choices'          => QuestionHtmlSanitizer::sanitizeChoices($this->decodeJsonArray($row['choices_json'] ?? null)),
                    'sub_questions'    => QuestionHtmlSanitizer::sanitizeSubQuestions($this->decodeJsonArray($row['sub_questions_json'] ?? null)),
                    'primary_lesson'   => $row['primary_lesson'],
                    'primary_chapter'  => $row['primary_chapter'],
                ],
                'answer_key'        => $key,
                'answer_synced_at'  => $row['answer_synced_at'] ?? null,
                'missing'           => $row === null,
            ];
        }

        $effective = EffectiveQuestionUnits::effectiveUnits($records, $questionMap);
        $effectiveUnits = array_map(static fn (array $unit): array => [
            'position'            => (int) $unit['position'],
            'display_number'      => (int) $unit['position'],
            'parent_position'     => (int) $unit['parent_position'],
            'sub_part_index'      => $unit['sub_part_index'],
            'question_lernito_id' => (string) $unit['question_id'],
            'question_html'       => QuestionHtmlSanitizer::sanitizeHtml((string) $unit['question_html']),
            'parent_question_html' => QuestionHtmlSanitizer::sanitizeHtml((string) $unit['parent_question_html']),
            'answer_key'          => $unit['correct'],
            'gradeable'           => (bool) $unit['gradeable'],
            'choice_count'        => (int) $unit['choice_count'],
            'warning_code'        => $unit['warning_code'],
        ], $effective['units']);
        $gradeableUnitCount = count(array_filter(
            $effective['units'],
            static fn (array $unit): bool => (bool) $unit['gradeable']
        ));

        $ensure = is_array($meta['ensure'] ?? null) ? $meta['ensure'] : null;

        $contentHash = is_array($status) ? ($status['records_hash'] ?? null) : null;
        $shelfHash   = $shelf['records_hash'] ?? null;
        $hashMatches = $contentHash !== null && $shelfHash !== null && $contentHash === $shelfHash;

        return [
            'shelf' => [
                'id'           => $shelfId,
                'lernito_id'   => (string) ($shelf['lernito_id'] ?? ''),
                'account'      => (string) ($shelf['account'] ?? ''),
                'name'         => (string) ($shelf['name'] ?? ''),
                'record_count' => (int) ($shelf['record_count'] ?? 0),
                'records_hash' => $shelf['records_hash'],
            ],
            'records'                   => $items,
            'record_count'              => count($items),
            'effective_units'           => $effectiveUnits,
            'question_count'            => count($effectiveUnits),
            'answer_key_count'          => $gradeableUnitCount,
            'missing_count'             => is_array($status) ? (int) ($status['missing_question_count'] ?? 0) : 0,
            'questions_ready_at'        => is_array($status) ? ($status['questions_ready_at'] ?? null) : null,
            'answers_synced_at'         => is_array($status) ? ($status['answers_synced_at'] ?? null) : null,
            'last_error'                => is_array($status) ? ($status['last_error'] ?? null) : null,
            'fetched_this_call'         => [
                'questions' => $ensure !== null ? (int) ($ensure['fetched'] ?? 0) : 0,
                'answers'   => (bool) ($meta['answers_fetched'] ?? false),
            ],
            'answers_error'             => $meta['answers_error'] ?? null,
            'effective_question_count'  => $hashMatches ? count($effectiveUnits) : null,
        ];
    }

    /**
     * @return array<int, mixed>|null
     */
    private function decodeJsonArray(mixed $json): ?array
    {
        if ($json === null) {
            return null;
        }
        $decoded = json_decode((string) $json, true);
        return is_array($decoded) ? $decoded : null;
    }
}
