<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\ApiException;
use Throwable;

/**
 * Atomic, DB-locked, shelf-scoped content preparation.
 *
 * Design guarantees:
 *  - Listing shelves reads MySQL only (zero Lernito requests).
 *  - One shelf fetch fetches BOTH questions (sequential chunks of <= batchSize,
 *    no automatic retries) AND answer keys + explanations, stages and validates
 *    everything in memory, then commits everything in ONE DB transaction.
 *  - Concurrency is protected by an atomic DB lock (`fetch_locked_at` +
 *    `fetch_lock_token` on `lernito_shelf_content`) regardless of Redis state,
 *    failing closed with 409 when another worker already holds the lock.
 *  - On any upstream/validation failure, zero staged rows are committed, the
 *    lock is released, `last_error` is recorded, and an ApiException is thrown.
 *  - Once `fetched_at` is set, normal opens and exam-session creation read from
 *    MySQL with zero Lernito calls until an explicit admin refresh.
 */
final class LernitoShelfContentService
{
    public const LOCK_TTL_SECONDS = 300;

    private LernitoRepository $repository;
    private LernitoClientInterface $client;
    private LernitoClientInterface $answersClient;
    private LernitoConfig $config;

    public function __construct(
        ?LernitoRepository $repository = null,
        ?LernitoSyncService $syncService = null,
        ?LernitoAnswerKeyStore $keyStore = null,
        ?LernitoClientInterface $answersClient = null,
        ?LernitoClientInterface $client = null,
        ?LernitoConfig $config = null
    ) {
        $this->repository = $repository ?? ($syncService !== null ? $syncService->getRepository() : new LernitoRepository());
        $this->config = $config ?? ($syncService !== null ? $syncService->getConfig() : LernitoConfig::fromEnv());
        $resolvedClient = $client ?? $answersClient ?? ($syncService !== null ? $syncService->getClient() : new LernitoClient($this->config));
        $this->client = $resolvedClient;
        $this->answersClient = $answersClient ?? $resolvedClient;
        unset($keyStore); // Key persistence happens atomically inside repository transaction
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

        // Locally generated exam shelves never call Lernito upstream.
        $isGeneratedShelf = (($shelf['origin'] ?? 'lernito') === 'generated') || $account === 'famo_local';
        if ($isGeneratedShelf) {
            if ($force) {
                throw new ApiException(
                    'این شلف توسط موتور ساخت آزمون تولید شده است و از لرنیتو قابل بازخوانی نیست.',
                    422,
                    'GENERATED_SHELF_NOT_REFRESHABLE'
                );
            }
            $ids = $this->extractUniqueQuestionIds($records);
            return $this->buildPayload($shelfId, $shelf, $records, $ids, [
                'force'             => false,
                'questions_fetched' => 0,
                'answers_fetched'   => false,
            ]);
        }

        if ($lernitoId === '' || $account === '') {
            throw new ApiException('شناسه یا حساب لرنیتویی شلف موجود نیست', 422, 'SHELF_LERNITO_ID_MISSING');
        }

        $status = $this->repository->findShelfContent($shelfId);
        if (!$force && $this->isStatusUsable($shelf, $status)) {
            $ids = $this->extractUniqueQuestionIds($records);
            return $this->buildPayload($shelfId, $shelf, $records, $ids, [
                'force'             => false,
                'questions_fetched' => 0,
                'answers_fetched'   => false,
            ]);
        }

        // Mandatory atomic DB lock (works even when Redis is down; fail-closed on contention or DB error).
        $lockToken = $this->repository->acquireShelfFetchLock($shelfId, self::LOCK_TTL_SECONDS);
        if ($lockToken === null) {
            throw new ApiException(
                'آماده‌سازی محتوای این شلف در جریان است؛ چند لحظه بعد دوباره تلاش کنید.',
                409,
                'SHELF_CONTENT_PREPARING'
            );
        }

        $lockCleared = false;
        $questionsFetched = 0;
        $answersFetched = false;

        try {
            // Double-check after acquiring lock in case a concurrent worker just committed.
            if (!$force) {
                $loaded = $this->repository->loadShelfForCounting($shelfId);
                $shelf = $loaded['shelf'] ?? $shelf;
                $records = $loaded['records'];
                $status = $this->repository->findShelfContent($shelfId);
                if ($this->isStatusUsable($shelf, $status)) {
                    $this->repository->releaseShelfFetchLock($shelfId, $lockToken);
                    $lockCleared = true;
                    $ids = $this->extractUniqueQuestionIds($records);
                    return $this->buildPayload($shelfId, $shelf, $records, $ids, [
                        'force'             => false,
                        'questions_fetched' => 0,
                        'answers_fetched'   => false,
                    ]);
                }
            }

            $updatedShelfRow = null;
            $updatedShelfRecords = null;
            $targetRecords = $records;
            $targetRecordsHash = $recordsHash !== null ? (string) $recordsHash : null;

            if ($force) {
                $shelfRes = $this->client->fetchShelves($account, true, $this->config->syncTimeoutSeconds);
                $remoteShelves = is_array($shelfRes['shelves'] ?? null) ? $shelfRes['shelves'] : [];
                if ($remoteShelves !== []) {
                    $matchedRaw = null;
                    foreach ($remoteShelves as $rawShelf) {
                        if (is_array($rawShelf) && (string) ($rawShelf['_id'] ?? '') === $lernitoId) {
                            $matchedRaw = $rawShelf;
                            break;
                        }
                    }
                    if ($matchedRaw === null) {
                        throw new ApiException(
                            'این شلف در لرنیتو یافت نشد؛ محتوای ذخیره‌شده تغییر نکرد.',
                            409,
                            'SHELF_NOT_FOUND_UPSTREAM'
                        );
                    }
                    $normalizedShelf = QuestionNormalizer::normalizeShelf($matchedRaw, $account);
                    $updatedShelfRow = $normalizedShelf['shelf'];
                    $updatedShelfRecords = $normalizedShelf['records'];
                    $targetRecords = $updatedShelfRecords;
                    $targetRecordsHash = (string) ($updatedShelfRow['records_hash'] ?? '');
                }
            }

            $ids = $this->extractUniqueQuestionIds($targetRecords);
            $idsToFetch = $force ? $ids : $this->repository->findUncachedQuestionIds($ids);

            // Stage 1: Fetch questions sequentially in chunks (no automatic retries).
            $stagedQuestions = [];
            if ($idsToFetch !== []) {
                $chunks = array_chunk($idsToFetch, $this->config->batchSize);
                foreach ($chunks as $chunk) {
                    $qRes = $this->client->fetchQuestions($chunk, $account, $this->config->syncTimeoutSeconds);
                    $rawQuestions = is_array($qRes['questions'] ?? null) ? $qRes['questions'] : [];
                    $missingIds = is_array($qRes['missingIds'] ?? null) ? $qRes['missingIds'] : [];

                    $returnedById = [];
                    foreach ($rawQuestions as $rawDoc) {
                        if (!is_array($rawDoc) || empty($rawDoc['_id'])) {
                            continue;
                        }
                        $normQ = QuestionNormalizer::normalizeQuestion($rawDoc, $account);
                        $qid = (string) $normQ['question']['lernito_id'];
                        $returnedById[$qid] = $normQ;
                    }

                    foreach ($chunk as $reqId) {
                        if (!isset($returnedById[$reqId]) && !in_array($reqId, $missingIds, true)) {
                            $missingIds[] = $reqId;
                        }
                    }

                    if ($missingIds !== []) {
                        throw new ApiException(
                            'دریافت کامل سوالات این شلف از لرنیتو انجام نشد؛ هیچ تغییری ثبت نشد.',
                            502,
                            'SHELF_FETCH_INCOMPLETE'
                        );
                    }

                    foreach ($chunk as $reqId) {
                        $stagedQuestions[] = $returnedById[$reqId];
                        $questionsFetched++;
                    }
                }
            }

            // Stage 2: Fetch & validate answers for the shelf (when non-empty).
            $answerDocs = [];
            if ($targetRecords !== []) {
                $answerDocs = $this->fetchAndValidateAnswers($lernitoId, $account, $ids, $force);
                $answersFetched = true;
            }

            // Stage 3: Commit staged shelf/links (on refresh), questions+parts, answers, and status in ONE transaction.
            $this->repository->commitPreparedShelfFetch(
                shelfId: $shelfId,
                lockToken: $lockToken,
                updatedShelfRow: $updatedShelfRow,
                updatedShelfRecords: $updatedShelfRecords,
                normalizedQuestions: $stagedQuestions,
                answerDocs: $answerDocs,
                overwriteAnswers: $force,
                effectiveRecords: $targetRecords,
                shelfQuestionIds: $ids,
                recordsHash: $targetRecordsHash
            );
            $lockCleared = true;

            $freshLoaded = $this->repository->loadShelfForCounting($shelfId);
            $freshShelf = $freshLoaded['shelf'] ?? $shelf;
            $freshRecords = $freshLoaded['records'];
            $freshIds = $this->extractUniqueQuestionIds($freshRecords);

            return $this->buildPayload($shelfId, $freshShelf, $freshRecords, $freshIds, [
                'force'             => $force,
                'questions_fetched' => $questionsFetched,
                'answers_fetched'   => $answersFetched,
            ]);
        } catch (ApiException $e) {
            $this->repository->recordShelfFetchFailure($shelfId, $lockToken, $e->getMessage());
            $lockCleared = true;
            throw $e;
        } catch (Throwable $e) {
            error_log('[LernitoShelfContentService] shelf ' . $shelfId . ' fetch failed: ' . $e->getMessage());
            $msg = 'دریافت کامل محتوای شلف از لرنیتو ناموفق بود: ' . $this->redactMessage($e->getMessage());
            $this->repository->recordShelfFetchFailure($shelfId, $lockToken, $msg);
            $lockCleared = true;
            throw new ApiException($msg, 502, 'SHELF_FETCH_FAILED');
        } finally {
            if (!$lockCleared) {
                $this->repository->releaseShelfFetchLock($shelfId, $lockToken);
            }
        }
    }

    /**
     * Explicit operator action: fetch latest shelf links, questions, and answers atomically.
     *
     * @return array<string, mixed>
     */
    public function refresh(int $shelfId): array
    {
        return $this->prepare($shelfId, true);
    }

    /**
     * @param array<string, mixed> $shelf
     * @param array<string, mixed>|null $status
     */
    private function isStatusUsable(array $shelf, ?array $status): bool
    {
        if (!is_array($status)) {
            return false;
        }
        if (($status['fetched_at'] ?? null) === null) {
            return false;
        }
        if ((int) ($status['missing_question_count'] ?? 1) !== 0) {
            return false;
        }
        if (($status['last_error'] ?? null) !== null) {
            return false;
        }
        return (string) ($status['records_hash'] ?? '') === (string) ($shelf['records_hash'] ?? '');
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @return array<int, string>
     */
    private function extractUniqueQuestionIds(array $records): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (array $r): string => trim((string) ($r['question_lernito_id'] ?? '')), $records),
            static fn (string $v): bool => $v !== ''
        )));
    }

    /**
     * @param array<int, string> $shelfQuestionIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchAndValidateAnswers(
        string $lernitoId,
        string $account,
        array $shelfQuestionIds,
        bool $force
    ): array {
        $answers = $this->answersClient instanceof LernitoClient
            ? $this->answersClient->fetchShelfAnswers($lernitoId, $account, $this->config->syncTimeoutSeconds, $force)
            : $this->answersClient->fetchShelfAnswers($lernitoId, $account, $this->config->syncTimeoutSeconds);

        if (!is_array($answers) || $answers === []) {
            throw new ApiException(
                'پاسخنامه‌ای از لرنیتو برای این شلف برگشت داده نشد؛ هیچ تغییری ثبت نشد.',
                502,
                'SHELF_ANSWERS_EMPTY'
            );
        }

        $shelfIdMap = array_fill_keys($shelfQuestionIds, true);
        $validDocs = [];
        $matchedShelfQuestion = false;

        foreach ($answers as $doc) {
            if (!is_array($doc)) {
                throw new ApiException('ساختار پاسخ دریافتی از لرنیتو نامعتبر است.', 502, 'SHELF_ANSWERS_INVALID');
            }
            $docId = trim((string) ($doc['_id'] ?? ''));
            if ($docId === '') {
                throw new ApiException('یکی از اسناد پاسخ دریافتی فاقد شناسه _id است.', 502, 'SHELF_ANSWERS_INVALID');
            }
            if (isset($shelfIdMap[$docId])) {
                $matchedShelfQuestion = true;
            }
            $validDocs[] = $doc;
        }

        if ($shelfQuestionIds !== [] && !$matchedShelfQuestion) {
            throw new ApiException(
                'پاسخ‌های دریافت‌شده از لرنیتو با سوالات این شلف تطابق ندارد.',
                502,
                'SHELF_ANSWERS_MISMATCH'
            );
        }

        return $validDocs;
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
                'position'            => (int) $record['position'],
                'display_number'      => (int) $record['position'] + 1,
                'question_lernito_id' => $qid,
                'doc_type'            => (string) $record['doc_type'],
                'sub_parts'           => $record['sub_parts'],
                'question'            => $row === null ? null : [
                    'question_type'   => (string) $row['question_type'],
                    'is_multipart'    => (int) $row['is_multipart'] === 1,
                    'is_descriptive'  => (int) $row['is_descriptive'] === 1,
                    'question_html'   => QuestionHtmlSanitizer::sanitizeHtml((string) $row['question_html']),
                    'choices'         => QuestionHtmlSanitizer::sanitizeChoices($this->decodeJsonArray($row['choices_json'] ?? null)),
                    'sub_questions'   => QuestionHtmlSanitizer::sanitizeSubQuestions($this->decodeJsonArray($row['sub_questions_json'] ?? null)),
                    'primary_lesson'  => $row['primary_lesson'],
                    'primary_chapter' => $row['primary_chapter'],
                ],
                'answer_key'          => $key,
                'answer_synced_at'    => $row['answer_synced_at'] ?? null,
                'missing'             => $row === null,
            ];
        }

        $effective = EffectiveQuestionUnits::effectiveUnits($records, $questionMap);
        $effectiveUnits = array_map(static fn (array $unit): array => [
            'position'             => (int) $unit['position'],
            'display_number'       => (int) $unit['position'],
            'parent_position'      => (int) $unit['parent_position'],
            'sub_part_index'       => $unit['sub_part_index'],
            'question_lernito_id'  => (string) $unit['question_id'],
            'question_html'        => QuestionHtmlSanitizer::sanitizeHtml((string) $unit['question_html']),
            'parent_question_html' => QuestionHtmlSanitizer::sanitizeHtml((string) $unit['parent_question_html']),
            'answer_key'           => $unit['correct'],
            'gradeable'            => (bool) $unit['gradeable'],
            'choice_count'         => (int) $unit['choice_count'],
            'warning_code'         => $unit['warning_code'],
        ], $effective['units']);
        $gradeableUnitCount = count(array_filter(
            $effective['units'],
            static fn (array $unit): bool => (bool) $unit['gradeable']
        ));

        $contentHash = is_array($status) ? ($status['records_hash'] ?? null) : null;
        $shelfHash = $shelf['records_hash'] ?? null;
        $hashMatches = $contentHash !== null && $shelfHash !== null && $contentHash === $shelfHash;
        $remoteHash = $shelf['remote_records_hash'] ?? null;

        return [
            'shelf' => [
                'id'                  => $shelfId,
                'lernito_id'          => (string) ($shelf['lernito_id'] ?? ''),
                'account'             => (string) ($shelf['account'] ?? ''),
                'name'                => (string) ($shelf['name'] ?? ''),
                'record_count'        => (int) ($shelf['record_count'] ?? 0),
                'records_hash'        => $shelf['records_hash'],
                'remote_records_hash' => $remoteHash,
                'has_remote_changes'  => $remoteHash !== null && $remoteHash !== '' && $remoteHash !== $shelfHash,
            ],
            'records'                  => $items,
            'record_count'             => count($items),
            'effective_units'          => $effectiveUnits,
            'question_count'           => count($effectiveUnits),
            'answer_key_count'         => $gradeableUnitCount,
            'missing_count'            => is_array($status) ? (int) ($status['missing_question_count'] ?? 0) : 0,
            'fetched_at'               => is_array($status) ? ($status['fetched_at'] ?? null) : null,
            'questions_ready_at'       => is_array($status) ? ($status['questions_ready_at'] ?? null) : null,
            'answers_synced_at'        => is_array($status) ? ($status['answers_synced_at'] ?? null) : null,
            'last_error'               => is_array($status) ? ($status['last_error'] ?? null) : null,
            'fetched_this_call'        => [
                'questions' => (int) ($meta['questions_fetched'] ?? 0),
                'answers'   => (bool) ($meta['answers_fetched'] ?? false),
            ],
            'answers_error'            => null,
            'effective_question_count' => $hashMatches ? count($effectiveUnits) : null,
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

    private function redactMessage(string $message): string
    {
        $clean = trim($message);
        if ($this->config->internalKey !== '') {
            $clean = str_replace($this->config->internalKey, '[REDACTED]', $clean);
        }
        return mb_substr($clean, 0, 500, 'UTF-8');
    }
}
