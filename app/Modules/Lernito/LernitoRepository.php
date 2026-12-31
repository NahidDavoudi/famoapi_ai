<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\Database;
use App\Core\RedisClient;
use App\Modules\Exams\ExamSessionRepository;
use PDO;
use Throwable;

/**
 * PDO persistence layer for Migration 017 Lernito Question Bank tables.
 */
final class LernitoRepository
{
    /** Redis set of lernito question IDs that exist fully committed in MySQL. */
    public const QUESTIONS_READY_SET = 'lernito:questions:ready';

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    public function getPdo(): PDO
    {
        return $this->db;
    }

    /**
     * Upsert a shelf and transactionally replace its lernito_shelf_questions links ONLY
     * when the shelf is new or unfetched (`fetched_at IS NULL`) and its `records_hash`
     * changed (or `$forceLinks` is true).
     *
     * Already-fetched shelves (`fetched_at IS NOT NULL`) NEVER have their local
     * `records_hash` or `lernito_shelf_questions` altered by bulk shelf-list sync;
     * remote hash changes are only noted in `remote_records_hash` until an explicit
     * admin refresh runs.
     *
     * @param array<string, mixed> $shelfRow
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $records
     * @return array{shelf_id: int, is_new: bool, records_changed: bool, remote_records_changed?: bool}
     */
    public function upsertShelfWithRecords(array $shelfRow, array $records, bool $forceLinks = false, bool $invalidateCache = true): array
    {
        $existingMap = $this->preloadShelvesByLernitoIds([(string) $shelfRow['lernito_id']]);
        $existing = $existingMap[(string) $shelfRow['lernito_id']] ?? null;
        return $this->upsertShelfUsingPreloaded($shelfRow, $records, $existing, $forceLinks, $invalidateCache);
    }

    /**
     * Batch-sync normalized shelves for an account:
     *   - Preloads existing shelf rows + `fetched_at` in chunked SELECTs.
     *   - Unchanged shelves skip per-shelf transactions, link writes, and Redis DEL;
     *     only their `last_synced_at` is updated in a single chunked UPDATE.
     *   - New or changed shelves each keep their own short transaction (so one bad shelf
     *     cannot roll back the whole account) and use multi-row batch INSERT for links.
     *   - Does NOT invalidate Redis per shelf; caller rebuilds or invalidates in `finally`.
     *
     * @param array<int, array{
     *   shelf: array<string, mixed>,
     *   records: array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}>
     * }> $normalizedShelves
     * @return array{
     *   shelves_new: int,
     *   shelves_changed: int,
     *   shelves_remote_changed: int,
     *   shelves_unchanged: int,
     *   shelves_mutated: int,
     *   seen_ids: array<int, string>,
     *   timings_ms: array{preload: float, writes: float, touch: float}
     * }
     */
    public function syncShelvesBatch(array $normalizedShelves, bool $forceLinks = false): array
    {
        $tPreload = hrtime(true);
        $lernitoIds = [];
        foreach ($normalizedShelves as $item) {
            $lid = (string) ($item['shelf']['lernito_id'] ?? '');
            if ($lid !== '') {
                $lernitoIds[] = $lid;
            }
        }
        $existingByLernitoId = $this->preloadShelvesByLernitoIds($lernitoIds);
        $preloadMs = (hrtime(true) - $tPreload) / 1e6;

        $hasRemoteHashCol = $this->hasColumn('lernito_shelves', 'remote_records_hash');
        $seenIds = [];
        $processedCounts = [];
        $unchangedIds = [];
        $newCount = 0;
        $changedCount = 0;
        $remoteChangedCount = 0;
        $unchangedCount = 0;
        $mutatedCount = 0;
        $writesNs = 0;

        foreach ($normalizedShelves as $item) {
            $shelfRow = $item['shelf'];
            $records = $item['records'];
            $lid = (string) ($shelfRow['lernito_id'] ?? '');
            if ($lid === '') {
                continue;
            }
            $seenIds[] = $lid;

            // If a duplicate lernito_id appears in the same upstream payload, reload its latest DB state.
            if (isset($processedCounts[$lid])) {
                $reloaded = $this->preloadShelvesByLernitoIds([$lid]);
                $existing = $reloaded[$lid] ?? null;
                if (is_array($existing)) {
                    unset($unchangedIds[(int) $existing['id']]);
                }
            } else {
                $existing = $existingByLernitoId[$lid] ?? null;
            }
            $processedCounts[$lid] = true;

            if (is_array($existing) && !$forceLinks && $this->isShelfMetadataUnchanged($existing, $shelfRow, $hasRemoteHashCol)) {
                $unchangedIds[(int) $existing['id']] = true;
                $unchangedCount++;
                continue;
            }

            $tWrite = hrtime(true);
            $res = $this->upsertShelfUsingPreloaded($shelfRow, $records, $existing, $forceLinks, false);
            $writesNs += hrtime(true) - $tWrite;

            $mutatedCount++;
            if ($res['is_new']) {
                $newCount++;
            }
            if ($res['records_changed']) {
                $changedCount++;
            }
            if (!empty($res['remote_records_changed'])) {
                $remoteChangedCount++;
            }
        }

        $tTouch = hrtime(true);
        if ($unchangedIds !== []) {
            $this->touchShelvesLastSyncedAt(array_keys($unchangedIds));
        }
        $touchMs = (hrtime(true) - $tTouch) / 1e6;

        return [
            'shelves_new'            => $newCount,
            'shelves_changed'        => $changedCount,
            'shelves_remote_changed' => $remoteChangedCount,
            'shelves_unchanged'      => $unchangedCount,
            'shelves_mutated'        => $mutatedCount,
            'seen_ids'               => $seenIds,
            'timings_ms'             => [
                'preload' => $preloadMs,
                'writes'  => $writesNs / 1e6,
                'touch'   => $touchMs,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $shelfRow
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $records
     * @param array<string, mixed>|null $existing
     * @return array{shelf_id: int, is_new: bool, records_changed: bool, remote_records_changed?: bool}
     */
    private function upsertShelfUsingPreloaded(
        array $shelfRow,
        array $records,
        ?array $existing,
        bool $forceLinks,
        bool $invalidateCache
    ): array {
        $now = gmdate('Y-m-d H:i:s');

        $isNew = ($existing === null);
        $oldHash = is_array($existing) ? ($existing['records_hash'] ?? null) : null;
        $newHash = $shelfRow['records_hash'] ?? null;

        $isFetched = false;
        if (!$isNew) {
            $fetchedVal = $existing['fetched_at'] ?? null;
            $isFetched = $fetchedVal !== null && $fetchedVal !== '';
        }

        $hasRemoteHashCol = $this->hasColumn('lernito_shelves', 'remote_records_hash');
        $recordsChanged = !$isFetched && ($isNew || $forceLinks || ($oldHash !== $newHash));
        $remoteChanged = $isFetched && ($oldHash !== $newHash);

        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            if ($isNew) {
                $cols = 'lernito_id, account, name, color, creator_id, record_count, records_hash,
                         is_active, missing_since, lernito_created_at, lernito_modified_at, last_synced_at';
                $vals = ':lernito_id, :account, :name, :color, :creator_id, :record_count, :records_hash,
                         1, NULL, :lernito_created_at, :lernito_modified_at, :last_synced_at';
                $params = [
                    ':lernito_id'          => $shelfRow['lernito_id'],
                    ':account'             => $shelfRow['account'],
                    ':name'                => $shelfRow['name'],
                    ':color'               => $shelfRow['color'],
                    ':creator_id'          => $shelfRow['creator_id'],
                    ':record_count'        => (int) $shelfRow['record_count'],
                    ':records_hash'        => $newHash,
                    ':lernito_created_at'  => $shelfRow['lernito_created_at'],
                    ':lernito_modified_at' => $shelfRow['lernito_modified_at'],
                    ':last_synced_at'      => $now,
                ];
                if ($hasRemoteHashCol) {
                    $cols .= ', remote_records_hash';
                    $vals .= ', NULL';
                }
                $insertStmt = $this->db->prepare("INSERT INTO lernito_shelves ({$cols}) VALUES ({$vals})");
                $insertStmt->execute($params);
                $shelfId = (int) $this->db->lastInsertId();
            } else {
                $shelfId = (int) $existing['id'];
                if ($isFetched) {
                    $remoteSet = $hasRemoteHashCol ? ', remote_records_hash = :remote_records_hash' : '';
                    $updateStmt = $this->db->prepare(
                        "UPDATE lernito_shelves
                         SET account = :account,
                             name = :name,
                             color = :color,
                             creator_id = :creator_id,
                             is_active = 1,
                             missing_since = NULL,
                             lernito_created_at = :lernito_created_at,
                             lernito_modified_at = :lernito_modified_at,
                             last_synced_at = :last_synced_at
                             {$remoteSet}
                         WHERE id = :id"
                    );
                    $params = [
                        ':account'             => $shelfRow['account'],
                        ':name'                => $shelfRow['name'],
                        ':color'               => $shelfRow['color'],
                        ':creator_id'          => $shelfRow['creator_id'],
                        ':lernito_created_at'  => $shelfRow['lernito_created_at'],
                        ':lernito_modified_at' => $shelfRow['lernito_modified_at'],
                        ':last_synced_at'      => $now,
                        ':id'                  => $shelfId,
                    ];
                    if ($hasRemoteHashCol) {
                        $params[':remote_records_hash'] = $remoteChanged ? $newHash : null;
                    }
                    $updateStmt->execute($params);
                } else {
                    $remoteSet = $hasRemoteHashCol ? ', remote_records_hash = NULL' : '';
                    $updateStmt = $this->db->prepare(
                        "UPDATE lernito_shelves
                         SET account = :account,
                             name = :name,
                             color = :color,
                             creator_id = :creator_id,
                             record_count = :record_count,
                             records_hash = :records_hash,
                             is_active = 1,
                             missing_since = NULL,
                             lernito_created_at = :lernito_created_at,
                             lernito_modified_at = :lernito_modified_at,
                             last_synced_at = :last_synced_at
                             {$remoteSet}
                         WHERE id = :id"
                    );
                    $updateStmt->execute([
                        ':account'             => $shelfRow['account'],
                        ':name'                => $shelfRow['name'],
                        ':color'               => $shelfRow['color'],
                        ':creator_id'          => $shelfRow['creator_id'],
                        ':record_count'        => (int) $shelfRow['record_count'],
                        ':records_hash'        => $newHash,
                        ':lernito_created_at'  => $shelfRow['lernito_created_at'],
                        ':lernito_modified_at' => $shelfRow['lernito_modified_at'],
                        ':last_synced_at'      => $now,
                        ':id'                  => $shelfId,
                    ]);
                }
            }

            if ($recordsChanged) {
                $this->replaceShelfQuestionLinks($shelfId, $records, $isNew);
            }

            if ($startedTx) {
                $this->db->commit();
            }

            if ($invalidateCache) {
                ExamSessionRepository::invalidateShelfCatalogCache();
            }

            return [
                'shelf_id'               => $shelfId,
                'is_new'                 => $isNew,
                'records_changed'        => $recordsChanged,
                'remote_records_changed' => $remoteChanged,
            ];
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<int, string> $lernitoIds
     * @return array<string, array<string, mixed>>
     */
    private function preloadShelvesByLernitoIds(array $lernitoIds): array
    {
        $clean = array_values(array_unique(array_filter($lernitoIds, static fn (string $v): bool => $v !== '')));
        if ($clean === []) {
            return [];
        }

        $hasRemoteHashCol = $this->hasColumn('lernito_shelves', 'remote_records_hash');
        $hasFetchedAtCol = $this->hasColumn('lernito_shelf_content', 'fetched_at');
        $remoteCol = $hasRemoteHashCol ? 's.remote_records_hash' : 'NULL AS remote_records_hash';
        $fetchedCol = $hasFetchedAtCol ? 'c.fetched_at' : 'NULL AS fetched_at';
        $contentJoin = $hasFetchedAtCol ? 'LEFT JOIN lernito_shelf_content c ON c.shelf_id = s.id' : '';

        $map = [];
        foreach (array_chunk($clean, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare(
                "SELECT s.id, s.lernito_id, s.account, s.name, s.color, s.creator_id,
                        s.record_count, s.records_hash, {$remoteCol},
                        s.is_active, s.missing_since, s.lernito_created_at, s.lernito_modified_at,
                        {$fetchedCol}
                 FROM lernito_shelves s
                 {$contentJoin}
                 WHERE s.lernito_id IN ({$placeholders})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(string) $row['lernito_id']] = $row;
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $shelfRow
     */
    private function isShelfMetadataUnchanged(array $existing, array $shelfRow, bool $hasRemoteHashCol): bool
    {
        $fetchedVal = $existing['fetched_at'] ?? null;
        $isFetched = $fetchedVal !== null && $fetchedVal !== '';
        $oldHash = $existing['records_hash'] ?? null;
        $newHash = $shelfRow['records_hash'] ?? null;

        if ((int) ($existing['is_active'] ?? 0) !== 1) {
            return false;
        }
        if (($existing['missing_since'] ?? null) !== null) {
            return false;
        }
        if ((string) ($existing['account'] ?? '') !== (string) ($shelfRow['account'] ?? '')) {
            return false;
        }
        if ((string) ($existing['name'] ?? '') !== (string) ($shelfRow['name'] ?? '')) {
            return false;
        }
        if (!self::nullableStringEqual($existing['color'] ?? null, $shelfRow['color'] ?? null)) {
            return false;
        }
        if (!self::nullableStringEqual($existing['creator_id'] ?? null, $shelfRow['creator_id'] ?? null)) {
            return false;
        }
        if (!self::nullableStringEqual($existing['lernito_created_at'] ?? null, $shelfRow['lernito_created_at'] ?? null)) {
            return false;
        }
        if (!self::nullableStringEqual($existing['lernito_modified_at'] ?? null, $shelfRow['lernito_modified_at'] ?? null)) {
            return false;
        }

        if ($isFetched) {
            if ($hasRemoteHashCol) {
                $expectedRemote = ($oldHash !== $newHash) ? $newHash : null;
                if (!self::nullableStringEqual($existing['remote_records_hash'] ?? null, $expectedRemote)) {
                    return false;
                }
            }
            return true;
        }

        if ((int) ($existing['record_count'] ?? 0) !== (int) ($shelfRow['record_count'] ?? 0)) {
            return false;
        }
        if (!self::nullableStringEqual($oldHash, $newHash)) {
            return false;
        }
        if ($hasRemoteHashCol && !self::nullableStringEqual($existing['remote_records_hash'] ?? null, null)) {
            return false;
        }

        return true;
    }

    private static function nullableStringEqual(mixed $a, mixed $b): bool
    {
        $na = $a === null ? null : (string) $a;
        $nb = $b === null ? null : (string) $b;
        return $na === $nb;
    }

    /**
     * @param array<int, int> $shelfIds
     */
    private function touchShelvesLastSyncedAt(array $shelfIds): void
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $shelfIds), static fn (int $v): bool => $v > 0)));
        if ($clean === []) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        foreach (array_chunk($clean, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare(
                "UPDATE lernito_shelves SET last_synced_at = ? WHERE id IN ({$placeholders})"
            );
            $stmt->execute(array_merge([$now], $chunk));
        }
    }

    /**
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $records
     */
    private function replaceShelfQuestionLinks(int $shelfId, array $records, bool $isNewShelf = false): void
    {
        if (!$isNewShelf) {
            $delStmt = $this->db->prepare('DELETE FROM lernito_shelf_questions WHERE shelf_id = :shelf_id');
            $delStmt->execute([':shelf_id' => $shelfId]);
        }

        if ($records === []) {
            return;
        }

        foreach (array_chunk($records, 200) as $chunk) {
            $valueTuples = [];
            $params = [];
            foreach ($chunk as $rec) {
                $valueTuples[] = '(?, ?, ?, ?, ?)';
                $params[] = $shelfId;
                $params[] = $rec['question_lernito_id'];
                $params[] = (int) $rec['position'];
                $params[] = $rec['doc_type'];
                $params[] = $rec['sub_parts'] !== null
                    ? json_encode($rec['sub_parts'], JSON_UNESCAPED_UNICODE)
                    : null;
            }
            $sql = 'INSERT INTO lernito_shelf_questions
                        (shelf_id, question_lernito_id, position, doc_type, sub_parts_json)
                    VALUES ' . implode(', ', $valueTuples);
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
        }
    }

    /** @var array<string, bool> */
    private array $columnCache = [];

    private function hasColumn(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (array_key_exists($key, $this->columnCache)) {
            return $this->columnCache[$key];
        }
        try {
            $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $this->db->query("PRAGMA table_info({$table})");
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($cols as $col) {
                    if (($col['name'] ?? '') === $column) {
                        return $this->columnCache[$key] = true;
                    }
                }
                return $this->columnCache[$key] = false;
            }
            $stmt = $this->db->prepare(
                'SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col
                 LIMIT 1'
            );
            $stmt->execute([':tbl' => $table, ':col' => $column]);
            return $this->columnCache[$key] = (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return $this->columnCache[$key] = false;
        }
    }

    /**
     * Mark active shelves belonging to `$account` that were NOT returned in a successful,
     * non-empty fetch as `is_active = 0` and set `missing_since`.
     *
     * Guard: if `$seenShelfLernitoIds` is empty, deactivates NOTHING.
     *
     * @param array<int, string> $seenShelfLernitoIds
     */
    public function deactivateMissingShelves(string $account, array $seenShelfLernitoIds): int
    {
        $seen = array_values(array_unique(array_filter($seenShelfLernitoIds, static fn (string $v): bool => $v !== '')));
        if ($seen === []) {
            return 0;
        }

        $now = gmdate('Y-m-d H:i:s');
        $seenMap = array_fill_keys($seen, true);

        $stmt = $this->db->prepare(
            'SELECT id, lernito_id FROM lernito_shelves WHERE account = :account AND is_active = 1'
        );
        $stmt->execute([':account' => strtolower(trim($account))]);
        $activeRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $toDeactivate = [];
        foreach ($activeRows as $row) {
            $lid = (string) ($row['lernito_id'] ?? '');
            if ($lid !== '' && !isset($seenMap[$lid])) {
                $toDeactivate[] = (int) $row['id'];
            }
        }

        if ($toDeactivate === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($toDeactivate), '?'));
        $updateStmt = $this->db->prepare(
            "UPDATE lernito_shelves
             SET is_active = 0,
                 missing_since = COALESCE(missing_since, ?)
             WHERE id IN ({$placeholders}) AND is_active = 1"
        );
        $updateStmt->execute(array_merge([$now], $toDeactivate));
        $affected = $updateStmt->rowCount();
        if ($affected > 0) {
            ExamSessionRepository::invalidateShelfCatalogCache();
        }

        return $affected;
    }

    /**
     * Find distinct question IDs referenced by shelves of `$account` that are not yet in `lernito_questions`,
     * excluding IDs blocked by missing-question cooldown (24h) or max attempts (5).
     *
     * @return array<int, string>
     */
    public function findMissingQuestionIdsForAccount(
        string $account,
        int $limit,
        int $cooldownHours,
        int $maxAttempts,
        bool $includeExhausted = false
    ): array {
        $acc = strtolower(trim($account));
        $limit = max(1, $limit);
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, $cooldownHours) * 3600));

        if ($includeExhausted) {
            $sql = 'SELECT DISTINCT sq.question_lernito_id
                    FROM lernito_shelf_questions sq
                    INNER JOIN lernito_shelves s ON s.id = sq.shelf_id
                    LEFT JOIN lernito_questions q ON q.lernito_id = sq.question_lernito_id
                    WHERE s.account = :account
                      AND q.id IS NULL
                    LIMIT :lim';
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':account', $acc, PDO::PARAM_STR);
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $sql = 'SELECT DISTINCT sq.question_lernito_id
                    FROM lernito_shelf_questions sq
                    INNER JOIN lernito_shelves s ON s.id = sq.shelf_id
                    LEFT JOIN lernito_questions q ON q.lernito_id = sq.question_lernito_id
                    LEFT JOIN lernito_missing_questions m
                           ON m.lernito_id = sq.question_lernito_id
                          AND m.account = :m_account
                          AND m.resolved_at IS NULL
                    WHERE s.account = :s_account
                      AND q.id IS NULL
                      AND (
                          m.id IS NULL
                          OR (
                              m.attempts < :max_attempts
                              AND (m.last_attempt_at IS NULL OR m.last_attempt_at <= :cutoff)
                          )
                      )
                    LIMIT :lim';
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':m_account', $acc, PDO::PARAM_STR);
            $stmt->bindValue(':s_account', $acc, PDO::PARAM_STR);
            $stmt->bindValue(':max_attempts', max(1, $maxAttempts), PDO::PARAM_INT);
            $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
        }

        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_map('strval', $rows ?: []));
    }

    /**
     * Filter a list of Lernito question IDs down to those NOT yet present in `lernito_questions`.
     *
     * @param array<int, string> $lernitoIds
     * @return array<int, string>
     */
    public function findUncachedQuestionIds(array $lernitoIds): array
    {
        $clean = array_values(array_unique(array_filter(
            array_map(static fn ($v): string => trim((string) $v), $lernitoIds),
            static fn (string $v): bool => $v !== ''
        )));
        if ($clean === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare("SELECT lernito_id FROM lernito_questions WHERE lernito_id IN ({$placeholders})");
        $stmt->execute($clean);
        $cached = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $cachedMap = array_fill_keys(array_map('strval', $cached), true);

        $uncached = [];
        foreach ($clean as $id) {
            if (!isset($cachedMap[$id])) {
                $uncached[] = $id;
            }
        }
        return $uncached;
    }

    /**
     * Upsert a normalized question into `lernito_questions` AND transactionally rebuild its
     * `lernito_question_parts` rows (DELETE + INSERT). Also marks any pending `lernito_missing_questions`
     * row for this lernito_id as resolved.
     *
     * @param array<string, mixed> $questionRow
     * @param array<int, array<string, mixed>> $parts
     * @return int question_id
     */
    public function upsertQuestionWithParts(array $questionRow, array $parts, bool $warmRedis = true): int
    {
        $now = gmdate('Y-m-d H:i:s');

        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $existingStmt = $this->db->prepare(
                'SELECT id FROM lernito_questions WHERE lernito_id = :lernito_id LIMIT 1'
            );
            $existingStmt->execute([':lernito_id' => $questionRow['lernito_id']]);
            $existingId = $existingStmt->fetchColumn();

            if ($existingId === false) {
                $insertStmt = $this->db->prepare(
                    'INSERT INTO lernito_questions
                        (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                         difficulty, question_html, choices_json, sub_questions_json, topics_json,
                         references_json, flags_json, primary_ref_kind, primary_ref_type, primary_ref_year,
                         is_buggy, has_bug_report, num_of_expand, exam_score, has_topic, primary_segment,
                         primary_group, primary_grade, primary_lesson, primary_chapter, primary_subject,
                         lernito_version, lernito_created_by, lernito_created_at, raw_json, last_synced_at)
                     VALUES
                        (:lernito_id, :source_account, :question_type, :is_multipart, :is_descriptive, :part_count,
                         :difficulty, :question_html, :choices_json, :sub_questions_json, :topics_json,
                         :references_json, :flags_json, :primary_ref_kind, :primary_ref_type, :primary_ref_year,
                         :is_buggy, :has_bug_report, :num_of_expand, :exam_score, :has_topic, :primary_segment,
                         :primary_group, :primary_grade, :primary_lesson, :primary_chapter, :primary_subject,
                         :lernito_version, :lernito_created_by, :lernito_created_at, :raw_json, :last_synced_at)'
                );
                $insertStmt->execute([
                    ':lernito_id'         => $questionRow['lernito_id'],
                    ':source_account'     => $questionRow['source_account'],
                    ':question_type'      => $questionRow['question_type'],
                    ':is_multipart'       => (int) $questionRow['is_multipart'],
                    ':is_descriptive'     => (int) $questionRow['is_descriptive'],
                    ':part_count'         => (int) $questionRow['part_count'],
                    ':difficulty'         => $questionRow['difficulty'],
                    ':question_html'      => $questionRow['question_html'],
                    ':choices_json'       => $questionRow['choices_json'],
                    ':sub_questions_json' => $questionRow['sub_questions_json'],
                    ':topics_json'        => $questionRow['topics_json'],
                    ':references_json'    => $questionRow['references_json'],
                    ':flags_json'         => $questionRow['flags_json'],
                    ':primary_ref_kind'   => $questionRow['primary_ref_kind'] ?? null,
                    ':primary_ref_type'   => $questionRow['primary_ref_type'] ?? null,
                    ':primary_ref_year'   => $questionRow['primary_ref_year'] ?? null,
                    ':is_buggy'           => (int) ($questionRow['is_buggy'] ?? 0),
                    ':has_bug_report'     => (int) ($questionRow['has_bug_report'] ?? 0),
                    ':num_of_expand'      => $questionRow['num_of_expand'] ?? null,
                    ':exam_score'         => $questionRow['exam_score'] ?? null,
                    ':has_topic'          => (int) $questionRow['has_topic'],
                    ':primary_segment'    => $questionRow['primary_segment'],
                    ':primary_group'      => $questionRow['primary_group'],
                    ':primary_grade'      => $questionRow['primary_grade'],
                    ':primary_lesson'     => $questionRow['primary_lesson'],
                    ':primary_chapter'    => $questionRow['primary_chapter'],
                    ':primary_subject'    => $questionRow['primary_subject'],
                    ':lernito_version'    => $questionRow['lernito_version'],
                    ':lernito_created_by' => $questionRow['lernito_created_by'],
                    ':lernito_created_at' => $questionRow['lernito_created_at'],
                    ':raw_json'           => $questionRow['raw_json'],
                    ':last_synced_at'     => $now,
                ]);
                $questionId = (int) $this->db->lastInsertId();
            } else {
                $questionId = (int) $existingId;
                $updateStmt = $this->db->prepare(
                    'UPDATE lernito_questions
                     SET source_account = COALESCE(:source_account, source_account),
                         question_type = :question_type,
                         is_multipart = :is_multipart,
                         is_descriptive = :is_descriptive,
                         part_count = :part_count,
                         difficulty = :difficulty,
                         question_html = :question_html,
                         choices_json = :choices_json,
                         sub_questions_json = :sub_questions_json,
                         topics_json = :topics_json,
                         references_json = :references_json,
                         flags_json = :flags_json,
                         primary_ref_kind = :primary_ref_kind,
                         primary_ref_type = :primary_ref_type,
                         primary_ref_year = :primary_ref_year,
                         is_buggy = :is_buggy,
                         has_bug_report = :has_bug_report,
                         num_of_expand = :num_of_expand,
                         exam_score = :exam_score,
                         has_topic = :has_topic,
                         primary_segment = :primary_segment,
                         primary_group = :primary_group,
                         primary_grade = :primary_grade,
                         primary_lesson = :primary_lesson,
                         primary_chapter = :primary_chapter,
                         primary_subject = :primary_subject,
                         lernito_version = :lernito_version,
                         lernito_created_by = :lernito_created_by,
                         lernito_created_at = :lernito_created_at,
                         raw_json = :raw_json,
                         last_synced_at = :last_synced_at
                     WHERE id = :id'
                );
                $updateStmt->execute([
                    ':source_account'     => $questionRow['source_account'],
                    ':question_type'      => $questionRow['question_type'],
                    ':is_multipart'       => (int) $questionRow['is_multipart'],
                    ':is_descriptive'     => (int) $questionRow['is_descriptive'],
                    ':part_count'         => (int) $questionRow['part_count'],
                    ':difficulty'         => $questionRow['difficulty'],
                    ':question_html'      => $questionRow['question_html'],
                    ':choices_json'       => $questionRow['choices_json'],
                    ':sub_questions_json' => $questionRow['sub_questions_json'],
                    ':topics_json'        => $questionRow['topics_json'],
                    ':references_json'    => $questionRow['references_json'],
                    ':flags_json'         => $questionRow['flags_json'],
                    ':primary_ref_kind'   => $questionRow['primary_ref_kind'] ?? null,
                    ':primary_ref_type'   => $questionRow['primary_ref_type'] ?? null,
                    ':primary_ref_year'   => $questionRow['primary_ref_year'] ?? null,
                    ':is_buggy'           => (int) ($questionRow['is_buggy'] ?? 0),
                    ':has_bug_report'     => (int) ($questionRow['has_bug_report'] ?? 0),
                    ':num_of_expand'      => $questionRow['num_of_expand'] ?? null,
                    ':exam_score'         => $questionRow['exam_score'] ?? null,
                    ':has_topic'          => (int) $questionRow['has_topic'],
                    ':primary_segment'    => $questionRow['primary_segment'],
                    ':primary_group'      => $questionRow['primary_group'],
                    ':primary_grade'      => $questionRow['primary_grade'],
                    ':primary_lesson'     => $questionRow['primary_lesson'],
                    ':primary_chapter'    => $questionRow['primary_chapter'],
                    ':primary_subject'    => $questionRow['primary_subject'],
                    ':lernito_version'    => $questionRow['lernito_version'],
                    ':lernito_created_by' => $questionRow['lernito_created_by'],
                    ':lernito_created_at' => $questionRow['lernito_created_at'],
                    ':raw_json'           => $questionRow['raw_json'],
                    ':last_synced_at'     => $now,
                    ':id'                 => $questionId,
                ]);
            }

            // Rebuild lernito_question_parts transactionally (DELETE + INSERT)
            $delParts = $this->db->prepare('DELETE FROM lernito_question_parts WHERE question_id = :qid');
            $delParts->execute([':qid' => $questionId]);

            if ($parts !== []) {
                $insPart = $this->db->prepare(
                    'INSERT INTO lernito_question_parts
                        (question_id, part_index, part_type, is_descriptive, difficulty, segment, grade,
                         group_name, lesson, chapter, subject, subject1, subject2, branch_string,
                         has_topic, topics_json)
                     VALUES
                        (:question_id, :part_index, :part_type, :is_descriptive, :difficulty, :segment, :grade,
                         :group_name, :lesson, :chapter, :subject, :subject1, :subject2, :branch_string,
                         :has_topic, :topics_json)'
                );
                foreach ($parts as $part) {
                    $insPart->execute([
                        ':question_id'    => $questionId,
                        ':part_index'     => (int) $part['part_index'],
                        ':part_type'      => $part['part_type'],
                        ':is_descriptive' => (int) $part['is_descriptive'],
                        ':difficulty'     => $part['difficulty'] ?? null,
                        ':segment'        => $part['segment'],
                        ':grade'          => $part['grade'],
                        ':group_name'     => $part['group_name'],
                        ':lesson'         => $part['lesson'],
                        ':chapter'        => $part['chapter'],
                        ':subject'        => $part['subject'],
                        ':subject1'       => $part['subject1'] ?? null,
                        ':subject2'       => $part['subject2'] ?? null,
                        ':branch_string'  => $part['branch_string'] ?? null,
                        ':has_topic'      => (int) $part['has_topic'],
                        ':topics_json'    => $part['topics_json'],
                    ]);
                }
            }

            // Resolve any pending missing-question record for this ID
            $resolveStmt = $this->db->prepare(
                'UPDATE lernito_missing_questions
                 SET resolved_at = :now
                 WHERE lernito_id = :lernito_id AND resolved_at IS NULL'
            );
            $resolveStmt->execute([
                ':now'        => $now,
                ':lernito_id' => $questionRow['lernito_id'],
            ]);

            if ($startedTx) {
                $this->db->commit();
            }

            if ($warmRedis) {
                // Mark this question as present-and-committed in the Redis ready set
                // (fast pre-filter for lazy shelf preparation). MySQL stays the
                // source of truth; if Redis is down this call is a no-op and the
                // caller falls back to a batched MySQL existence check.
                RedisClient::sAdd(self::QUESTIONS_READY_SET, (string) $questionRow['lernito_id']);
            }

            return $questionId;
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Record missing/failed question IDs for an account (increment attempts & update last_attempt_at).
     *
     * @param array<int, string> $lernitoIds
     */
    public function recordMissingQuestions(array $lernitoIds, string $account, ?string $lastError = 'NOT_FOUND_IN_LERNITO'): void
    {
        $clean = array_values(array_unique(array_filter(
            array_map(static fn ($v): string => trim((string) $v), $lernitoIds),
            static fn (string $v): bool => $v !== ''
        )));
        if ($clean === []) {
            return;
        }

        $acc = strtolower(trim($account));
        $now = gmdate('Y-m-d H:i:s');
        $err = $lastError !== null ? mb_substr(trim($lastError), 0, 255, 'UTF-8') : null;

        $stmt = $this->db->prepare(
            'INSERT INTO lernito_missing_questions (lernito_id, account, attempts, last_attempt_at, last_error, resolved_at)
             VALUES (:lernito_id, :account, 1, :last_attempt_at, :last_error, NULL)
             ON DUPLICATE KEY UPDATE
                attempts = IF(resolved_at IS NOT NULL, 1, attempts + 1),
                last_attempt_at = VALUES(last_attempt_at),
                last_error = VALUES(last_error),
                resolved_at = NULL'
        );

        foreach ($clean as $lid) {
            $stmt->execute([
                ':lernito_id'      => $lid,
                ':account'         => $acc,
                ':last_attempt_at' => $now,
                ':last_error'      => $err,
            ]);
        }
    }

    /**
     * Reset missing-question cooldown/attempts so manual admin retry can re-fetch them.
     *
     * @param array<int, string>|null $lernitoIds Optional explicit IDs; null resets all exhausted/pending rows for account.
     */
    public function resetMissingQuestionsForRetry(string $account, ?array $lernitoIds = null): int
    {
        $acc = strtolower(trim($account));

        if ($lernitoIds !== null && $lernitoIds !== []) {
            $clean = array_values(array_unique(array_filter(
                array_map(static fn ($v): string => trim((string) $v), $lernitoIds),
                static fn (string $v): bool => $v !== ''
            )));
            if ($clean === []) {
                return 0;
            }
            $placeholders = implode(',', array_fill(0, count($clean), '?'));
            $stmt = $this->db->prepare(
                "UPDATE lernito_missing_questions
                 SET attempts = 0, last_attempt_at = NULL, last_error = NULL, resolved_at = NULL
                 WHERE account = ? AND lernito_id IN ({$placeholders})"
            );
            $stmt->execute(array_merge([$acc], $clean));
            return $stmt->rowCount();
        }

        $stmt = $this->db->prepare(
            'UPDATE lernito_missing_questions
             SET attempts = 0, last_attempt_at = NULL, last_error = NULL
             WHERE account = :account AND resolved_at IS NULL'
        );
        $stmt->execute([':account' => $acc]);
        return $stmt->rowCount();
    }

    /**
     * Monthly version refresh source (Phase 2):
     * Prefers question IDs referenced by `exam_session_questions` for exams created within the last
     * `$days` days (default 60). Falls back cleanly to active `lernito_shelf_questions` when
     * `exam_sessions` has no rows yet for `$account` (or before Migration 018 is applied).
     *
     * @return array<string, ?int> Map of lernito_id => current lernito_version
     */
    public function findQuestionsForVersionRefresh(string $account, int $days = 60, int $limit = 1000): array
    {
        $acc = strtolower(trim($account));
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, $days) * 86400));
        $lim = max(1, $limit);

        try {
            $sessionStmt = $this->db->prepare(
                'SELECT q.lernito_id, q.lernito_version
                 FROM lernito_questions q
                 INNER JOIN (
                     SELECT DISTINCT esq.question_lernito_id
                     FROM exam_session_questions esq
                     INNER JOIN exam_sessions es ON es.id = esq.exam_session_id
                     WHERE es.shelf_account_snapshot = :account
                       AND es.created_at >= :cutoff
                 ) recent ON recent.question_lernito_id = q.lernito_id
                 ORDER BY q.last_synced_at ASC
                 LIMIT :lim'
            );
            $sessionStmt->bindValue(':account', $acc, PDO::PARAM_STR);
            $sessionStmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
            $sessionStmt->bindValue(':lim', $lim, PDO::PARAM_INT);
            $sessionStmt->execute();
            $sessionRows = $sessionStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($sessionRows !== []) {
                $map = [];
                foreach ($sessionRows as $row) {
                    $lid = (string) $row['lernito_id'];
                    $map[$lid] = $row['lernito_version'] !== null ? (int) $row['lernito_version'] : null;
                }
                return $map;
            }
        } catch (Throwable) {
            // exam_sessions may not exist yet before Migration 018; fall back to active shelves
        }

        $stmt = $this->db->prepare(
            'SELECT q.lernito_id, q.lernito_version
             FROM lernito_questions q
             INNER JOIN (
                 SELECT DISTINCT sq.question_lernito_id
                 FROM lernito_shelf_questions sq
                 INNER JOIN lernito_shelves s ON s.id = sq.shelf_id
                 WHERE s.account = :account
                   AND s.is_active = 1
                   AND s.last_synced_at >= :cutoff
             ) recent ON recent.question_lernito_id = q.lernito_id
             ORDER BY q.last_synced_at ASC
             LIMIT :lim'
        );
        $stmt->bindValue(':account', $acc, PDO::PARAM_STR);
        $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $lim, PDO::PARAM_INT);
        $stmt->execute();

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lid = (string) $row['lernito_id'];
            $map[$lid] = $row['lernito_version'] !== null ? (int) $row['lernito_version'] : null;
        }
        return $map;
    }

    /**
     * Touch `last_synced_at` for unchanged questions during monthly version refresh.
     *
     * @param array<int, string> $lernitoIds
     */
    public function touchQuestionSyncTimestamps(array $lernitoIds): void
    {
        $clean = array_values(array_unique(array_filter($lernitoIds, static fn (string $v): bool => $v !== '')));
        if ($clean === []) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare(
            "UPDATE lernito_questions SET last_synced_at = ? WHERE lernito_id IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$now], $clean));
    }

    /**
     * Load normalized shelf records + question parts for a shelf (for ExamTopicCounter).
     *
     * @return array{
     *   shelf: ?array<string, mixed>,
     *   records: array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}>,
     *   questions: array<string, array{is_multipart: bool, parts: array<int, array<string, mixed>>}>
     * }
     */
    public function loadShelfForCounting(int $shelfId): array
    {
        $shelfStmt = $this->db->prepare('SELECT * FROM lernito_shelves WHERE id = :id LIMIT 1');
        $shelfStmt->execute([':id' => $shelfId]);
        $shelf = $shelfStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($shelf)) {
            return ['shelf' => null, 'records' => [], 'questions' => []];
        }

        $recStmt = $this->db->prepare(
            'SELECT position, question_lernito_id, doc_type, sub_parts_json
             FROM lernito_shelf_questions
             WHERE shelf_id = :shelf_id
             ORDER BY position ASC'
        );
        $recStmt->execute([':shelf_id' => $shelfId]);
        $rawRecords = $recStmt->fetchAll(PDO::FETCH_ASSOC);

        $records = [];
        $qids = [];
        foreach ($rawRecords as $r) {
            $qid = (string) $r['question_lernito_id'];
            $qids[] = $qid;
            $records[] = [
                'position'            => (int) $r['position'],
                'question_lernito_id' => $qid,
                'doc_type'            => (string) $r['doc_type'],
                'sub_parts'           => QuestionNormalizer::normalizeSubParts($r['sub_parts_json'] ?? null),
            ];
        }

        $questions = $this->loadQuestionPartsMap($qids);

        return [
            'shelf'     => $shelf,
            'records'   => $records,
            'questions' => $questions,
        ];
    }

    /**
     * Load `is_multipart` + normalized `lernito_question_parts` rows keyed by `lernito_id`.
     *
     * @param array<int, string> $lernitoIds
     * @return array<string, array{is_multipart: bool, parts: array<int, array<string, mixed>>}>
     */
    public function loadQuestionPartsMap(array $lernitoIds): array
    {
        $clean = array_values(array_unique(array_filter($lernitoIds, static fn (string $v): bool => $v !== '')));
        if ($clean === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare(
            "SELECT q.lernito_id, q.is_multipart,
                    p.part_index, p.part_type, p.is_descriptive, p.difficulty,
                    p.segment, p.grade, p.group_name, p.lesson, p.chapter,
                    p.subject, p.subject1, p.subject2, p.branch_string, p.has_topic,
                    p.topics_json
             FROM lernito_questions q
             LEFT JOIN lernito_question_parts p ON p.question_id = q.id
             WHERE q.lernito_id IN ({$placeholders})
             ORDER BY q.id ASC, p.part_index ASC"
        );
        $stmt->execute($clean);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lid = (string) $row['lernito_id'];
            if (!isset($map[$lid])) {
                $map[$lid] = [
                    'is_multipart' => (int) $row['is_multipart'] === 1,
                    'parts'        => [],
                ];
            }
            if ($row['part_index'] !== null) {
                $map[$lid]['parts'][] = [
                    'part_index'     => (int) $row['part_index'],
                    'part_type'      => (string) $row['part_type'],
                    'is_descriptive' => (int) $row['is_descriptive'],
                    'difficulty'     => $row['difficulty'] !== null ? (int) $row['difficulty'] : null,
                    'segment'        => $row['segment'],
                    'grade'          => $row['grade'],
                    'group_name'     => $row['group_name'],
                    'lesson'         => $row['lesson'],
                    'chapter'        => $row['chapter'],
                    'subject'        => $row['subject'],
                    'subject1'       => $row['subject1'] ?? null,
                    'subject2'       => $row['subject2'] ?? null,
                    'branch_string'  => $row['branch_string'] ?? null,
                    'has_topic'      => (int) $row['has_topic'],
                    'topics_json'    => $row['topics_json'],
                ];
            }
        }

        return $map;
    }

    /**
     * Lightweight summary counts for GET /api/v1/admin/lernito/sync/status.
     *
     * @return array<string, mixed>
     */
    public function getSyncSummaryStats(int $maxAttempts = 5): array
    {
        $shelfRows = $this->db->query(
            'SELECT account,
                    SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_shelves,
                    SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS inactive_shelves,
                    MAX(last_synced_at) AS last_synced_at
             FROM lernito_shelves
             GROUP BY account'
        )->fetchAll(PDO::FETCH_ASSOC);

        $accounts = [];
        foreach ($shelfRows as $row) {
            $accounts[(string) $row['account']] = [
                'active_shelves'   => (int) ($row['active_shelves'] ?? 0),
                'inactive_shelves' => (int) ($row['inactive_shelves'] ?? 0),
                'last_synced_at'   => $row['last_synced_at'],
            ];
        }

        $totalQuestions = (int) $this->db->query('SELECT COUNT(*) FROM lernito_questions')->fetchColumn();
        $totalParts = (int) $this->db->query('SELECT COUNT(*) FROM lernito_question_parts')->fetchColumn();
        $descriptiveParts = (int) $this->db->query('SELECT COUNT(*) FROM lernito_question_parts WHERE is_descriptive = 1')->fetchColumn();

        $missingStmt = $this->db->prepare(
            'SELECT COUNT(*) AS pending_total,
                    SUM(CASE WHEN attempts >= :max_attempts THEN 1 ELSE 0 END) AS exhausted_total
             FROM lernito_missing_questions
             WHERE resolved_at IS NULL'
        );
        $missingStmt->execute([':max_attempts' => max(1, $maxAttempts)]);
        $missingRow = $missingStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'accounts'          => $accounts,
            'total_questions'   => $totalQuestions,
            'total_parts'       => $totalParts,
            'descriptive_parts' => $descriptiveParts,
            'missing_pending'   => (int) ($missingRow['pending_total'] ?? 0),
            'missing_exhausted' => (int) ($missingRow['exhausted_total'] ?? 0),
        ];
    }

    // ---------------------------------------------------------------------
    // Shelf content cache status (lazy per-shelf preparation, Migration 026)
    // ---------------------------------------------------------------------

    /**
     * Load the per-shelf content cache status row (or null when never prepared).
     *
     * @return array<string, mixed>|null
     */
    public function findShelfContent(int $shelfId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM lernito_shelf_content WHERE shelf_id = :id LIMIT 1');
        $stmt->execute([':id' => $shelfId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Acquire an atomic DB lock on `lernito_shelf_content` for one shelf fetch.
     * Returns the unique lock token on success, or null if another worker holds
     * an unexpired lock (fail-closed).
     */
    public function acquireShelfFetchLock(int $shelfId, int $ttlSeconds = 300): ?string
    {
        $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
        $insertSql = $driver === 'sqlite'
            ? 'INSERT OR IGNORE INTO lernito_shelf_content (shelf_id) VALUES (:shelf_id)'
            : 'INSERT IGNORE INTO lernito_shelf_content (shelf_id) VALUES (:shelf_id)';
        $this->db->prepare($insertSql)->execute([':shelf_id' => $shelfId]);

        $token = 'shelf_' . bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d H:i:s');
        $staleBefore = gmdate('Y-m-d H:i:s', time() - max(30, $ttlSeconds));

        $stmt = $this->db->prepare(
            'UPDATE lernito_shelf_content
             SET fetch_locked_at = :now,
                 fetch_lock_token = :token
             WHERE shelf_id = :shelf_id
               AND (fetch_locked_at IS NULL OR fetch_locked_at < :stale_before)'
        );
        $stmt->execute([
            ':now'          => $now,
            ':token'        => $token,
            ':shelf_id'     => $shelfId,
            ':stale_before' => $staleBefore,
        ]);

        return $stmt->rowCount() === 1 ? $token : null;
    }

    /**
     * Release the DB shelf fetch lock only if still owned by `$lockToken`.
     */
    public function releaseShelfFetchLock(int $shelfId, string $lockToken): void
    {
        $stmt = $this->db->prepare(
            'UPDATE lernito_shelf_content
             SET fetch_locked_at = NULL,
                 fetch_lock_token = NULL
             WHERE shelf_id = :shelf_id
               AND fetch_lock_token = :lock_token'
        );
        $stmt->execute([
            ':shelf_id'   => $shelfId,
            ':lock_token' => $lockToken,
        ]);
    }

    /**
     * Record a shelf fetch failure without altering cached shelf content, and release the lock.
     */
    public function recordShelfFetchFailure(int $shelfId, string $lockToken, string $errorMessage): void
    {
        $stmt = $this->db->prepare(
            'UPDATE lernito_shelf_content
             SET last_error = :last_error,
                 fetch_locked_at = NULL,
                 fetch_lock_token = NULL
             WHERE shelf_id = :shelf_id
               AND fetch_lock_token = :lock_token'
        );
        $stmt->execute([
            ':last_error' => mb_substr(trim($errorMessage), 0, 2000, 'UTF-8'),
            ':shelf_id'   => $shelfId,
            ':lock_token' => $lockToken,
        ]);
    }

    /**
     * Persist a completely staged & validated shelf fetch (optional shelf/link update on
     * explicit refresh, all newly fetched questions + parts, answer keys + explanations,
     * and the `lernito_shelf_content` completion status) in a SINGLE DB transaction,
     * clearing the lock on commit.
     *
     * @param array<string, mixed>|null $updatedShelfRow
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}>|null $updatedShelfRecords
     * @param array<int, array{question: array<string, mixed>, parts: array<int, array<string, mixed>>}> $normalizedQuestions
     * @param array<int, array<string, mixed>> $answerDocs
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $effectiveRecords
     * @param array<int, string> $shelfQuestionIds
     */
    public function commitPreparedShelfFetch(
        int $shelfId,
        string $lockToken,
        ?array $updatedShelfRow,
        ?array $updatedShelfRecords,
        array $normalizedQuestions,
        array $answerDocs,
        bool $overwriteAnswers,
        array $effectiveRecords,
        array $shelfQuestionIds,
        ?string $recordsHash
    ): void {
        $now = gmdate('Y-m-d H:i:s');
        $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));

        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $lockQuery = $driver === 'mysql'
                ? 'SELECT fetch_lock_token FROM lernito_shelf_content WHERE shelf_id = :shelf_id FOR UPDATE'
                : 'SELECT fetch_lock_token FROM lernito_shelf_content WHERE shelf_id = :shelf_id';
            $lockStmt = $this->db->prepare($lockQuery);
            $lockStmt->execute([':shelf_id' => $shelfId]);
            $currentToken = $lockStmt->fetchColumn();
            if ($currentToken !== $lockToken) {
                throw new \RuntimeException('قفل آماده‌سازی شلف پیش از ثبت تراکنش منقضی یا آزاد شده است.');
            }

            if ($updatedShelfRow !== null && $updatedShelfRecords !== null) {
                $hasRemoteHashCol = $this->hasColumn('lernito_shelves', 'remote_records_hash');
                $remoteSet = $hasRemoteHashCol ? ', remote_records_hash = NULL' : '';
                $updShelf = $this->db->prepare(
                    "UPDATE lernito_shelves
                     SET account = :account,
                         name = :name,
                         color = :color,
                         creator_id = :creator_id,
                         record_count = :record_count,
                         records_hash = :records_hash,
                         is_active = 1,
                         missing_since = NULL,
                         lernito_created_at = :lernito_created_at,
                         lernito_modified_at = :lernito_modified_at,
                         last_synced_at = :last_synced_at
                         {$remoteSet}
                     WHERE id = :id"
                );
                $updShelf->execute([
                    ':account'             => $updatedShelfRow['account'],
                    ':name'                => $updatedShelfRow['name'],
                    ':color'               => $updatedShelfRow['color'],
                    ':creator_id'          => $updatedShelfRow['creator_id'],
                    ':record_count'        => (int) $updatedShelfRow['record_count'],
                    ':records_hash'        => $recordsHash,
                    ':lernito_created_at'  => $updatedShelfRow['lernito_created_at'],
                    ':lernito_modified_at' => $updatedShelfRow['lernito_modified_at'],
                    ':last_synced_at'      => $now,
                    ':id'                  => $shelfId,
                ]);
                $this->replaceShelfQuestionLinks($shelfId, $updatedShelfRecords);
            }

            foreach ($normalizedQuestions as $normQ) {
                $this->upsertQuestionWithParts($normQ['question'], $normQ['parts'], false);
            }

            if ($answerDocs !== []) {
                (new LernitoAnswerKeyStore($this->db))->persist($answerDocs, $overwriteAnswers, true);
            }

            $keyCount = $this->countSyncedAnswerKeys($shelfQuestionIds);
            $effectiveCount = $this->computeEffectiveQuestionCount($effectiveRecords, $shelfQuestionIds);

            $updStatus = $this->db->prepare(
                'UPDATE lernito_shelf_content
                 SET records_hash = :records_hash,
                     fetched_at = :fetched_at,
                     questions_ready_at = :questions_ready_at,
                     answers_synced_at = :answers_synced_at,
                     question_count = :question_count,
                     effective_question_count = :effective_question_count,
                     answer_key_count = :answer_key_count,
                     missing_question_count = 0,
                     last_error = NULL,
                     fetch_locked_at = NULL,
                     fetch_lock_token = NULL
                 WHERE shelf_id = :shelf_id
                   AND fetch_lock_token = :lock_token'
            );
            $updStatus->execute([
                ':records_hash'             => $recordsHash,
                ':fetched_at'               => $now,
                ':questions_ready_at'       => $now,
                ':answers_synced_at'        => $now,
                ':question_count'           => count($shelfQuestionIds),
                ':effective_question_count' => $effectiveCount,
                ':answer_key_count'         => $keyCount,
                ':shelf_id'                 => $shelfId,
                ':lock_token'               => $lockToken,
            ]);
            if ($updStatus->rowCount() !== 1) {
                throw new \RuntimeException('به‌روزرسانی وضعیت شلف تحت قفل ناموفق بود.');
            }

            if ($startedTx) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        ExamSessionRepository::invalidateShelfCatalogCache();
        if ($shelfQuestionIds !== []) {
            $this->warmQuestionsReadySet($shelfQuestionIds);
        }
    }

    /**
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $records
     * @param array<int, string> $ids
     */
    private function computeEffectiveQuestionCount(array $records, array $ids): int
    {
        if ($records === [] || $ids === []) {
            return 0;
        }
        $questionRows = $this->findQuestionsByLernitoIds($ids);
        $partsMap = $this->loadQuestionPartsMap($ids);
        $questionMap = [];
        foreach ($questionRows as $qid => $row) {
            $questionMap[$qid] = $row;
            $questionMap[$qid]['is_multipart'] = $partsMap[$qid]['is_multipart'] ?? ((int) $row['is_multipart'] === 1);
            $questionMap[$qid]['parts'] = $partsMap[$qid]['parts'] ?? [];
        }
        $effective = EffectiveQuestionUnits::effectiveUnits($records, $questionMap);
        return count($effective['units']);
    }

    /**
     * Insert-or-update the per-shelf content cache status row.
     *
     * @param array{
     *   records_hash?: ?string,
     *   fetched_at?: ?string,
     *   questions_ready_at?: ?string,
     *   answers_synced_at?: ?string,
     *   question_count?: int,
     *   answer_key_count?: int,
     *   missing_question_count?: int,
     *   effective_question_count?: ?int,
     *   last_error?: ?string
     * } $fields
     */
    public function upsertShelfContent(int $shelfId, array $fields): void
    {
        $hasFetchedAt = $this->hasColumn('lernito_shelf_content', 'fetched_at');
        $effectiveCount = ($fields['effective_question_count'] ?? null) !== null
            ? (int) $fields['effective_question_count']
            : null;

        if ($hasFetchedAt) {
            $stmt = $this->db->prepare(
                'INSERT INTO lernito_shelf_content
                    (shelf_id, records_hash, fetched_at, questions_ready_at, answers_synced_at,
                     question_count, answer_key_count, missing_question_count, effective_question_count, last_error)
                 VALUES
                    (:shelf_id, :records_hash, :fetched_at, :questions_ready_at, :answers_synced_at,
                     :question_count, :answer_key_count, :missing_question_count, :effective_question_count, :last_error)
                 ON DUPLICATE KEY UPDATE
                    records_hash = VALUES(records_hash),
                    fetched_at = VALUES(fetched_at),
                    questions_ready_at = VALUES(questions_ready_at),
                    answers_synced_at = VALUES(answers_synced_at),
                    question_count = VALUES(question_count),
                    answer_key_count = VALUES(answer_key_count),
                    missing_question_count = VALUES(missing_question_count),
                    effective_question_count = VALUES(effective_question_count),
                    last_error = VALUES(last_error)'
            );
            $stmt->execute([
                ':shelf_id'                 => $shelfId,
                ':records_hash'             => $fields['records_hash'] ?? null,
                ':fetched_at'               => $fields['fetched_at'] ?? null,
                ':questions_ready_at'       => $fields['questions_ready_at'] ?? null,
                ':answers_synced_at'        => $fields['answers_synced_at'] ?? null,
                ':question_count'           => (int) ($fields['question_count'] ?? 0),
                ':answer_key_count'         => (int) ($fields['answer_key_count'] ?? 0),
                ':missing_question_count'   => (int) ($fields['missing_question_count'] ?? 0),
                ':effective_question_count' => $effectiveCount,
                ':last_error'               => $fields['last_error'] ?? null,
            ]);
            return;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO lernito_shelf_content
                (shelf_id, records_hash, questions_ready_at, answers_synced_at,
                 question_count, answer_key_count, missing_question_count, effective_question_count, last_error)
             VALUES
                (:shelf_id, :records_hash, :questions_ready_at, :answers_synced_at,
                 :question_count, :answer_key_count, :missing_question_count, :effective_question_count, :last_error)
             ON DUPLICATE KEY UPDATE
                records_hash = VALUES(records_hash),
                questions_ready_at = VALUES(questions_ready_at),
                answers_synced_at = VALUES(answers_synced_at),
                question_count = VALUES(question_count),
                answer_key_count = VALUES(answer_key_count),
                missing_question_count = VALUES(missing_question_count),
                effective_question_count = VALUES(effective_question_count),
                last_error = VALUES(last_error)'
        );
        $stmt->execute([
            ':shelf_id'                 => $shelfId,
            ':records_hash'             => $fields['records_hash'] ?? null,
            ':questions_ready_at'       => $fields['questions_ready_at'] ?? null,
            ':answers_synced_at'        => $fields['answers_synced_at'] ?? null,
            ':question_count'           => (int) ($fields['question_count'] ?? 0),
            ':answer_key_count'         => (int) ($fields['answer_key_count'] ?? 0),
            ':missing_question_count'   => (int) ($fields['missing_question_count'] ?? 0),
            ':effective_question_count' => $effectiveCount,
            ':last_error'               => $fields['last_error'] ?? null,
        ]);
    }

    /**
     * Update only the effective_question_count for a shelf.
     * Only updates if the provided records_hash matches the current shelf's records_hash.
     * Returns true if updated, false if hash mismatch or shelf not found.
     */
    public function updateEffectiveQuestionCount(int $shelfId, string $recordsHash, int $effectiveCount): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE lernito_shelf_content c
             INNER JOIN lernito_shelves s ON s.id = c.shelf_id
             SET c.effective_question_count = :count
             WHERE c.shelf_id = :shelf_id
               AND s.records_hash = :records_hash'
        );
        $stmt->execute([
            ':shelf_id'     => $shelfId,
            ':records_hash' => $recordsHash,
            ':count'        => $effectiveCount,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Count how many of the given lernito question IDs have a synced answer key
     * (`answer_synced_at IS NOT NULL`).
     *
     * @param array<int, string> $lernitoIds
     */
    public function countSyncedAnswerKeys(array $lernitoIds): int
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            $lernitoIds
        ), static fn (string $v): bool => $v !== '')));
        if ($clean === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM lernito_questions
             WHERE lernito_id IN ({$placeholders}) AND answer_synced_at IS NOT NULL"
        );
        $stmt->execute($clean);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Load full question rows (content for preview/print) by lernito IDs,
     * keyed by lernito_id. Missing IDs are simply absent from the result.
     *
     * @param array<int, string> $lernitoIds
     * @return array<string, array<string, mixed>>
     */
    public function findQuestionsByLernitoIds(array $lernitoIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            $lernitoIds
        ), static fn (string $v): bool => $v !== '')));
        if ($clean === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare(
            "SELECT id, lernito_id, source_account, question_type, is_multipart, is_descriptive,
                    part_count, difficulty, primary_ref_kind, primary_ref_type, primary_ref_year,
                    is_buggy, has_bug_report, num_of_expand, exam_score,
                    question_html, choices_json, sub_questions_json,
                    topics_json, primary_lesson, primary_chapter, answer_key_json, answer_synced_at
             FROM lernito_questions
             WHERE lernito_id IN ({$placeholders})"
        );
        $stmt->execute($clean);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(string) $row['lernito_id']] = $row;
        }
        return $rows;
    }

    /**
     * Warm the Redis `questions:ready` set with IDs verified present in MySQL.
     *
     * @param array<int, string> $lernitoIds
     * @return int number of members actually added (0 when Redis unavailable)
     */
    public function warmQuestionsReadySet(array $lernitoIds): int
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            $lernitoIds
        ), static fn (string $v): bool => $v !== '')));
        if ($clean === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare(
            "SELECT lernito_id FROM lernito_questions WHERE lernito_id IN ({$placeholders})"
        );
        $stmt->execute($clean);
        $found = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($found === []) {
            return 0;
        }
        return RedisClient::sAdd(self::QUESTIONS_READY_SET, ...$found);
    }
}
