<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\Database;
use App\Core\RedisClient;
use App\Modules\Curriculum\PersianTextNormalizer;
use App\Modules\Lernito\QuestionNormalizer;
use App\Modules\Lernito\ShelfDisplayNameHelper;
use PDO;
use Throwable;

/**
 * PDO repository for Phase 2 tables:
 *   student_shelves, exam_sessions, exam_session_questions, exam_session_topics,
 *   and shelf lookup from lernito_shelves.
 */
final class ExamSessionRepository
{
    public const SHELF_CATALOG_REDIS_KEY = 'lernito:shelves:catalog:v1';
    public const SHELF_CATALOG_TTL_SECONDS = 14400; // 4 hours safety-net TTL

    private PDO $db;
    private ?bool $hasDisplayNameCol = null;
    private ?bool $hasRemoteHashCol = null;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    private function hasShelfColumn(string $column): bool
    {
        if ($column === 'display_name' && $this->hasDisplayNameCol !== null) {
            return $this->hasDisplayNameCol;
        }
        if ($column === 'remote_records_hash' && $this->hasRemoteHashCol !== null) {
            return $this->hasRemoteHashCol;
        }
        $found = false;
        try {
            $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $this->db->query('PRAGMA table_info(lernito_shelves)');
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($cols as $c) {
                    if (($c['name'] ?? '') === $column) {
                        $found = true;
                        break;
                    }
                }
            } else {
                $stmt = $this->db->query("SHOW COLUMNS FROM lernito_shelves LIKE '{$column}'");
                $found = $stmt !== false && $stmt->fetch() !== false;
            }
        } catch (Throwable) {
            $found = false;
        }
        if ($column === 'display_name') {
            $this->hasDisplayNameCol = $found;
        } elseif ($column === 'remote_records_hash') {
            $this->hasRemoteHashCol = $found;
        }
        return $found;
    }

    /**
     * Invalidate the lightweight Redis shelf catalog on every shelf write / deactivation.
     */
    public static function invalidateShelfCatalogCache(): void
    {
        if (RedisClient::isAvailable()) {
            RedisClient::del(self::SHELF_CATALOG_REDIS_KEY);
        }
    }

    /**
     * Build and store the compact shelf catalog in a SINGLE Redis key as compressed JSON.
     * Stores minimal fields needed for search, filter, and sort:
     *   id, name, normalized_name, is_active, lernito_created_at, question_count, effective_question_count.
     *
     * @return array<int, array{id: int, name: string, normalized_name: string, is_active: bool, lernito_created_at: ?string, question_count: int, effective_question_count: ?int}>
     */
    public function rebuildShelfCatalogCache(): array
    {
        $displaySelect = $this->hasShelfColumn('display_name') ? 's.display_name,' : 'NULL AS display_name,';
        $stmt = $this->db->query(
            "SELECT s.id, s.name, {$displaySelect} s.is_active, s.lernito_created_at,
                    COALESCE(c.question_count, 0) AS question_count,
                    c.effective_question_count
             FROM lernito_shelves s
             LEFT JOIN lernito_shelf_content c ON c.shelf_id = s.id
             ORDER BY s.is_active DESC, s.lernito_created_at DESC, s.id DESC"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $catalog = [];
        foreach ($rows as $r) {
            $name = (string) ($r['name'] ?? '');
            $displayName = trim((string) ($r['display_name'] ?? ''));
            $searchText = $displayName !== '' ? ($displayName . ' ' . $name) : $name;
            $effectiveCount = $r['effective_question_count'] !== null ? (int) $r['effective_question_count'] : null;
            $catalog[] = [
                'id'                      => (int) $r['id'],
                'name'                    => $name,
                'normalized_name'         => PersianTextNormalizer::normalizeForSearch($searchText),
                'is_active'               => (int) ($r['is_active'] ?? 0) === 1,
                'lernito_created_at'      => $r['lernito_created_at'] !== null ? (string) $r['lernito_created_at'] : null,
                'question_count'          => (int) ($r['question_count'] ?? 0),
                'effective_question_count' => $effectiveCount,
            ];
        }

        if (RedisClient::isAvailable()) {
            $encoded = self::encodeCatalogPayload($catalog);
            if ($encoded !== null) {
                RedisClient::setex(self::SHELF_CATALOG_REDIS_KEY, self::SHELF_CATALOG_TTL_SECONDS, $encoded);
            }
        }

        return $catalog;
    }

    /**
     * Load compact shelf catalog from Redis (or rebuild once on miss).
     *
     * @return array<int, array{id: int, name: string, normalized_name: string, is_active: bool, lernito_created_at: ?string}>
     */
    public function getShelfCatalogFromCache(): array
    {
        if (RedisClient::isAvailable()) {
            $raw = RedisClient::get(self::SHELF_CATALOG_REDIS_KEY);
            if (is_string($raw) && $raw !== '') {
                $decoded = self::decodeCatalogPayload($raw);
                if ($decoded !== null) {
                    return $decoded;
                }
            }
        }

        return $this->rebuildShelfCatalogCache();
    }

    /**
     * Search/list Lernito shelves for admin selection dropdowns using LIMIT n+1 (`has_more`, no COUNT(*)).
     *
     * Fast path (Redis available, no account filter, non-ObjectId query):
     *   Searches and sorts the compact 5-field Redis catalog in PHP, slices LIMIT n+1,
     *   and hydrates full display columns ONLY for the final page's IDs (`WHERE id IN (...)`).
     *
     * Fallback path (Redis unavailable, or `account` filter, or 24-hex Lernito ID query):
     *   Single indexed SQL query using `(is_active, lernito_created_at, id)` with LIMIT n+1.
     *
     * @param array{account?: ?string, q?: ?string, active_only?: bool, student_id?: ?int, sort?: ?string} $filters
     * @return array{items: array<int, array<string, mixed>>, has_more: bool, page: int, per_page: int}
     */
    public function listShelves(array $filters, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $account = isset($filters['account']) ? strtolower(trim((string) $filters['account'])) : '';
        $activeOnly = !isset($filters['active_only']) || (bool) $filters['active_only'];
        $unassignedOnly = !empty($filters['unassigned_only']);
        $hasChangesOnly = !empty($filters['has_changes']);
        $rawQ = isset($filters['q']) ? trim((string) $filters['q']) : '';
        $studentId = !empty($filters['student_id']) ? (int) $filters['student_id'] : null;
        $sortKey = strtolower(trim((string) ($filters['sort'] ?? 'created_desc')));

        $isObjectIdQuery = $rawQ !== '' && preg_match('/^[a-f0-9]{24}$/i', $rawQ) === 1;

        if (RedisClient::isAvailable() && $account === '' && !$isObjectIdQuery && !$unassignedOnly && !$hasChangesOnly) {
            return $this->listShelvesFromRedisCatalog($rawQ, $activeOnly, $studentId, $sortKey, $page, $perPage, $offset);
        }

        return $this->listShelvesFromSql($account, $rawQ, $activeOnly, $studentId, $sortKey, $page, $perPage, $offset, $unassignedOnly, $hasChangesOnly);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, has_more: bool, page: int, per_page: int}
     */
    private function listShelvesFromRedisCatalog(
        string $rawQ,
        bool $activeOnly,
        ?int $studentId,
        string $sortKey,
        int $page,
        int $perPage,
        int $offset
    ): array {
        $catalog = $this->getShelfCatalogFromCache();

        $tokens = [];
        if ($rawQ !== '') {
            $normQ = PersianTextNormalizer::normalizeForSearch($rawQ);
            if ($normQ !== '') {
                $parts = preg_split('/\s+/u', $normQ) ?: [];
                foreach ($parts as $p) {
                    if ($p !== '') {
                        $tokens[] = $p;
                    }
                }
            }
        }

        $assignedMap = $studentId !== null ? $this->loadAssignedShelfIdsMap($studentId) : [];

        $filtered = [];
        foreach ($catalog as $entry) {
            if ($activeOnly && empty($entry['is_active'])) {
                continue;
            }
            if ($tokens !== []) {
                $haystack = (string) ($entry['normalized_name'] ?? '');
                $allMatched = true;
                foreach ($tokens as $tok) {
                    if (!str_contains($haystack, $tok)) {
                        $allMatched = false;
                        break;
                    }
                }
                if (!$allMatched) {
                    continue;
                }
            }
            $filtered[] = $entry;
        }

        // Catalog is already pre-sorted by (is_active DESC, lernito_created_at DESC, id DESC).
        // Only re-sort when student assignment boost or non-default sort order is requested.
        $needsSort = ($assignedMap !== []) || ($sortKey !== 'created_desc');
        if ($needsSort && count($filtered) > 1) {
            usort($filtered, static function (array $a, array $b) use ($assignedMap, $sortKey): int {
                $aAssigned = isset($assignedMap[(int) $a['id']]) ? 1 : 0;
                $bAssigned = isset($assignedMap[(int) $b['id']]) ? 1 : 0;
                if ($aAssigned !== $bAssigned) {
                    return $bAssigned <=> $aAssigned;
                }

                $aActive = !empty($a['is_active']) ? 1 : 0;
                $bActive = !empty($b['is_active']) ? 1 : 0;
                if ($aActive !== $bActive) {
                    return $bActive <=> $aActive;
                }

                $aCreated = $a['lernito_created_at'] ?? null;
                $bCreated = $b['lernito_created_at'] ?? null;

                if ($sortKey === 'name_asc') {
                    $cmp = strcmp((string) ($a['normalized_name'] ?? ''), (string) ($b['normalized_name'] ?? ''));
                    if ($cmp !== 0) {
                        return $cmp;
                    }
                    return self::compareNullableTimestampsDesc($aCreated, $bCreated) ?: ((int) $b['id'] <=> (int) $a['id']);
                }

                if ($sortKey === 'created_asc') {
                    $aNull = $aCreated === null ? 1 : 0;
                    $bNull = $bCreated === null ? 1 : 0;
                    if ($aNull !== $bNull) {
                        return $aNull <=> $bNull;
                    }
                    if ($aCreated !== $bCreated) {
                        return strcmp((string) $aCreated, (string) $bCreated);
                    }
                    return (int) $a['id'] <=> (int) $b['id'];
                }

                return self::compareNullableTimestampsDesc($aCreated, $bCreated) ?: ((int) $b['id'] <=> (int) $a['id']);
            });
        }

        $total = count($filtered);
        $slice = array_slice($filtered, $offset, $perPage + 1);
        $hasMore = count($slice) > $perPage;
        if ($hasMore) {
            $slice = array_slice($slice, 0, $perPage);
        }

        if ($slice === []) {
            return [
                'items'    => [],
                'has_more' => false,
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $total,
            ];
        }

        $pageIds = array_map(static fn (array $e): int => (int) $e['id'], $slice);
        $hydratedById = $this->hydrateShelvesByIds($pageIds, $assignedMap);

        $items = [];
        foreach ($pageIds as $sid) {
            if (isset($hydratedById[$sid])) {
                $items[] = $hydratedById[$sid];
            }
        }

        return [
            'items'    => $items,
            'has_more' => $hasMore,
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
        ];
    }

    /**
     * Indexed SQL fallback using LIMIT n+1 (no separate COUNT(*)).
     *
     * @return array{items: array<int, array<string, mixed>>, has_more: bool, page: int, per_page: int}
     */
    private function listShelvesFromSql(
        string $account,
        string $rawQ,
        bool $activeOnly,
        ?int $studentId,
        string $sortKey,
        int $page,
        int $perPage,
        int $offset,
        bool $unassignedOnly = false,
        bool $hasChangesOnly = false
    ): array {
        $hasDisplayName = $this->hasShelfColumn('display_name');
        $hasRemoteHash = $this->hasShelfColumn('remote_records_hash');
        $where = [];
        $binds = [];

        if ($activeOnly) {
            $where[] = 's.is_active = 1';
        }
        if ($account !== '') {
            $where[] = 's.account = :account';
            $binds[':account'] = $account;
        }
        if ($rawQ !== '') {
            if ($hasDisplayName) {
                $where[] = '(s.name LIKE :q_name OR s.display_name LIKE :q_display OR s.lernito_id LIKE :q_id)';
                $like = '%' . $rawQ . '%';
                $binds[':q_name'] = $like;
                $binds[':q_display'] = $like;
                $binds[':q_id'] = $like;
            } else {
                $where[] = '(s.name LIKE :q_name OR s.lernito_id LIKE :q_id)';
                $like = '%' . $rawQ . '%';
                $binds[':q_name'] = $like;
                $binds[':q_id'] = $like;
            }
        }
        if ($unassignedOnly) {
            $where[] = 'NOT EXISTS (SELECT 1 FROM student_shelves ss_any WHERE ss_any.shelf_id = s.id)';
        }
        if ($hasChangesOnly && $hasRemoteHash) {
            $where[] = "s.remote_records_hash IS NOT NULL AND s.remote_records_hash <> '' AND s.remote_records_hash <> COALESCE(s.records_hash, '')";
        } elseif ($hasChangesOnly) {
            $where[] = '1 = 0';
        }

        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';

        $studentJoin = '';
        $assignedSelect = '0 AS is_assigned';
        $orderParts = [];
        if ($studentId !== null) {
            $studentJoin = 'LEFT JOIN student_shelves ss ON ss.shelf_id = s.id AND ss.student_id = :st_id';
            $assignedSelect = 'CASE WHEN ss.id IS NOT NULL THEN 1 ELSE 0 END AS is_assigned';
            $binds[':st_id'] = $studentId;
            $orderParts[] = 'is_assigned DESC';
        }

        // Order matches composite index (is_active, lernito_created_at, id) without filesort on default created_desc.
        // Note: In MySQL/SQLite, DESC naturally places NULLs last.
        if (!$activeOnly) {
            $orderParts[] = 's.is_active DESC';
        }
        $orderParts[] = match ($sortKey) {
            'created_asc' => 's.lernito_created_at IS NULL ASC, s.lernito_created_at ASC, s.id ASC',
            'name_asc'    => ($hasDisplayName ? "COALESCE(NULLIF(s.display_name, ''), s.name) ASC" : 's.name ASC') . ', s.lernito_created_at DESC, s.id DESC',
            default       => 's.lernito_created_at DESC, s.id DESC',
        };
        $orderSql = implode(', ', $orderParts);

        $displaySelect = $hasDisplayName ? 's.display_name,' : 'NULL AS display_name,';
        $remoteSelect = $hasRemoteHash ? 's.remote_records_hash,' : 'NULL AS remote_records_hash,';

        $sql = "SELECT s.id, s.lernito_id, s.account, s.name, {$displaySelect} s.color, s.record_count,
                       s.records_hash, {$remoteSelect}
                       s.is_active, s.missing_since, s.lernito_created_at, s.lernito_modified_at,
                       s.last_synced_at,
                       COALESCE(c.question_count, 0) AS question_count,
                       c.effective_question_count AS effective_question_count,
                       {$assignedSelect}
                FROM lernito_shelves s
                LEFT JOIN lernito_shelf_content c ON c.shelf_id = s.id
                {$studentJoin}
                {$whereSql}
                ORDER BY {$orderSql}
                LIMIT :lim OFFSET :off";

        $stmt = $this->db->prepare($sql);
        foreach ($binds as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $perPage + 1, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > $perPage;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $perPage);
        }

        $pageIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $assignedStudentsMap = $this->loadAssignedStudentsByShelfIds($pageIds);
        $publishedPdfMap = $this->loadPublishedQuestionPdfMap($pageIds);
        $items = array_map(
            static fn (array $r): array => self::formatShelfRow(
                $r,
                $assignedStudentsMap[(int) $r['id']] ?? [],
                isset($publishedPdfMap[(int) $r['id']])
            ),
            $rows
        );

        return [
            'items'    => $items,
            'has_more' => $hasMore,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @return array<int, true>
     */
    private function loadAssignedShelfIdsMap(int $studentId): array
    {
        $stmt = $this->db->prepare('SELECT shelf_id FROM student_shelves WHERE student_id = :student_id');
        $stmt->execute([':student_id' => $studentId]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $map = [];
        foreach ($ids as $id) {
            $map[(int) $id] = true;
        }
        return $map;
    }

    /**
     * Hydrate full shelf rows ONLY for the final page IDs via `WHERE id IN (...)`.
     *
     * @param array<int, int> $ids
     * @param array<int, true> $assignedMap
     * @return array<int, array<string, mixed>>
     */
    /**
     * Batch-load assigned students for the current page of shelves (zero N+1).
     *
     * @param array<int, int> $shelfIds
     * @return array<int, array<int, array{id: int, name: string, grade: ?int, field: ?string}>>
     */
    private function loadAssignedStudentsByShelfIds(array $shelfIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $shelfIds), static fn (int $v): bool => $v > 0)));
        if ($clean === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $map = [];
        try {
            $stmt = $this->db->prepare(
                "SELECT ss.shelf_id, st.id, st.name, st.grade, st.field
                 FROM student_shelves ss
                 INNER JOIN students st ON st.id = ss.student_id
                 WHERE ss.shelf_id IN ({$placeholders})
                 ORDER BY st.name ASC"
            );
            $stmt->execute($clean);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sid = (int) $row['shelf_id'];
                $map[$sid][] = [
                    'id'    => (int) $row['id'],
                    'name'  => (string) ($row['name'] ?? ''),
                    'grade' => $row['grade'] !== null ? (int) $row['grade'] : null,
                    'field' => $row['field'] !== null ? (string) $row['field'] : null,
                ];
            }
        } catch (Throwable) {
            return [];
        }
        return $map;
    }

    /**
     * Batch-load which shelves currently have an active published generic question PDF.
     *
     * @param array<int, int> $shelfIds
     * @return array<int, true>
     */
    private function loadPublishedQuestionPdfMap(array $shelfIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $shelfIds), static fn (int $v): bool => $v > 0)));
        if ($clean === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $map = [];
        try {
            $stmt = $this->db->prepare(
                "SELECT DISTINCT shelf_id
                 FROM lernito_shelf_artifacts
                 WHERE shelf_id IN ({$placeholders})
                   AND artifact_type = 'question_pdf'
                   AND is_active = 1"
            );
            $stmt->execute($clean);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                $map[(int) $sid] = true;
            }
        } catch (Throwable) {
            return [];
        }
        return $map;
    }

    private function hydrateShelvesByIds(array $ids, array $assignedMap): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0)));
        if ($clean === []) {
            return [];
        }

        $displaySelect = $this->hasShelfColumn('display_name') ? 's.display_name,' : 'NULL AS display_name,';
        $remoteSelect = $this->hasShelfColumn('remote_records_hash') ? 's.remote_records_hash,' : 'NULL AS remote_records_hash,';
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare(
            "SELECT s.id, s.lernito_id, s.account, s.name, {$displaySelect} s.color, s.record_count,
                    s.records_hash, {$remoteSelect}
                    s.is_active, s.missing_since, s.lernito_created_at, s.lernito_modified_at,
                    s.last_synced_at,
                    COALESCE(c.question_count, 0) AS question_count,
                    c.effective_question_count AS effective_question_count
             FROM lernito_shelves s
             LEFT JOIN lernito_shelf_content c ON c.shelf_id = s.id
             WHERE s.id IN ({$placeholders})"
        );
        $stmt->execute($clean);

        $assignedStudentsMap = $this->loadAssignedStudentsByShelfIds($clean);
        $publishedPdfMap = $this->loadPublishedQuestionPdfMap($clean);

        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $row['is_assigned'] = isset($assignedMap[$id]) ? 1 : 0;
            $byId[$id] = self::formatShelfRow(
                $row,
                $assignedStudentsMap[$id] ?? [],
                isset($publishedPdfMap[$id])
            );
        }

        return $byId;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<int, array{id: int, name: string, grade: ?int, field: ?string}> $assignedStudents
     * @return array<string, mixed>
     */
    private static function formatShelfRow(array $r, array $assignedStudents = [], bool $hasQuestionPdf = false): array
    {
        $effectiveCount = $r['effective_question_count'] !== null ? (int) $r['effective_question_count'] : null;
        $recordsHash = isset($r['records_hash']) && $r['records_hash'] !== null ? (string) $r['records_hash'] : null;
        $remoteHash = isset($r['remote_records_hash']) && $r['remote_records_hash'] !== null ? (string) $r['remote_records_hash'] : null;
        $displayName = isset($r['display_name']) && $r['display_name'] !== null && trim((string) $r['display_name']) !== ''
            ? trim((string) $r['display_name'])
            : null;
        $rawName = (string) $r['name'];
        $hasRemoteChanges = $remoteHash !== null && $remoteHash !== '' && $remoteHash !== $recordsHash;
        return [
            'id'                       => (int) $r['id'],
            'lernito_id'               => (string) $r['lernito_id'],
            'account'                  => (string) $r['account'],
            'name'                     => $displayName ?? $rawName,
            'original_name'            => $rawName,
            'display_name'             => $displayName,
            'color'                    => $r['color'],
            'record_count'             => (int) $r['record_count'],
            'question_count'           => (int) ($r['question_count'] ?? 0),
            'effective_question_count' => $effectiveCount,
            'is_active'                => (int) $r['is_active'] === 1,
            'is_assigned'              => (int) ($r['is_assigned'] ?? 0) === 1,
            'assigned_students'        => $assignedStudents,
            'has_remote_changes'       => $hasRemoteChanges,
            'has_question_pdf'         => $hasQuestionPdf,
            'missing_since'            => $r['missing_since'],
            'lernito_created_at'       => $r['lernito_created_at'],
            'lernito_modified_at'      => $r['lernito_modified_at'],
            'last_synced_at'           => $r['last_synced_at'],
        ];
    }

    private static function compareNullableTimestampsDesc(?string $a, ?string $b): int
    {
        $aNull = $a === null || $a === '' ? 1 : 0;
        $bNull = $b === null || $b === '' ? 1 : 0;
        if ($aNull !== $bNull) {
            return $aNull <=> $bNull; // Non-null first, NULL last
        }
        if ($a === $b) {
            return 0;
        }
        return strcmp((string) $b, (string) $a);
    }

    /**
     * Encode shelf catalog to compressed JSON (`gz:` prefix when zlib is available).
     *
     * @param array<int, array{id: int, name: string, normalized_name: string, is_active: bool, lernito_created_at: ?string}> $catalog
     */
    private static function encodeCatalogPayload(array $catalog): ?string
    {
        $json = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return null;
        }
        if (function_exists('gzencode') && function_exists('gzdecode')) {
            $compressed = @gzencode($json, 6);
            if (is_string($compressed) && $compressed !== '') {
                return 'gz:' . $compressed;
            }
        }
        return $json;
    }

    /**
     * Decode shelf catalog from compressed or raw JSON (never uses PHP unserialize).
     *
     * @return ?array<int, array{id: int, name: string, normalized_name: string, is_active: bool, lernito_created_at: ?string}>
     */
    private static function decodeCatalogPayload(string $raw): ?array
    {
        $json = $raw;
        if (str_starts_with($raw, 'gz:')) {
            if (!function_exists('gzdecode')) {
                return null;
            }
            $decompressed = @gzdecode(substr($raw, 3));
            if (!is_string($decompressed) || $decompressed === '') {
                return null;
            }
            $json = $decompressed;
        }

        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function findShelfById(int $shelfId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM lernito_shelves WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $shelfId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Fetch student's academic field and grade for cross-field subject rollup.
     *
     * @return ?array{id: int, field: ?string, grade: ?int}
     */
    public function findStudentFieldAndGrade(int $studentId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, field, grade FROM students WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'    => (int) $row['id'],
            'field' => isset($row['field']) && is_string($row['field']) && trim($row['field']) !== ''
                ? trim($row['field'])
                : null,
            'grade' => isset($row['grade']) && $row['grade'] !== null && $row['grade'] !== ''
                ? (int) $row['grade']
                : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listStudentShelves(int $studentId): array
    {
        $hasReleaseCols = $this->hasReleaseColumns();
        $releaseSelect = $hasReleaseCols
            ? ', ss.question_release_at, ss.answer_release_at'
            : '';
        $displaySelect = $this->hasShelfColumn('display_name')
            ? 's.display_name'
            : 'NULL AS display_name';
        $stmt = $this->db->prepare(
            "SELECT ss.id AS assignment_id, ss.student_id, ss.shelf_id, ss.notes, ss.assigned_at{$releaseSelect},
                    st.name AS student_name,
                    s.lernito_id, s.account, s.name, {$displaySelect}, s.color, s.record_count, s.is_active,
                    s.lernito_created_at, s.lernito_modified_at, s.last_synced_at,
                    COALESCE(c.question_count, 0) AS question_count,
                    c.effective_question_count AS effective_question_count
             FROM student_shelves ss
             INNER JOIN students st ON st.id = ss.student_id
             INNER JOIN lernito_shelves s ON s.id = ss.shelf_id
             LEFT JOIN lernito_shelf_content c ON c.shelf_id = s.id
             WHERE ss.student_id = :student_id
             ORDER BY s.lernito_created_at IS NULL ASC, s.lernito_created_at DESC, ss.assigned_at DESC, ss.id DESC"
        );
        $stmt->execute([':student_id' => $studentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $shelfIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['shelf_id'], $rows)));
        $countsByShelf = $this->countAssignedStudentsByShelfIds($shelfIds);

        return array_map(static function (array $r) use ($countsByShelf): array {
            $effectiveCount = $r['effective_question_count'] !== null ? (int) $r['effective_question_count'] : null;
            $assignedAt = (string) $r['assigned_at'];
            $defaultRelease = self::computeDefaultReleaseUtc($assignedAt);
            $shelfId = (int) $r['shelf_id'];
            $rawName = (string) $r['name'];
            $displayName = isset($r['display_name']) && $r['display_name'] !== null && trim((string) $r['display_name']) !== ''
                ? trim((string) $r['display_name'])
                : null;
            $assignedCount = $countsByShelf[$shelfId] ?? 1;
            $effectiveName = ShelfDisplayNameHelper::resolveEffectiveName(
                ['name' => $rawName, 'display_name' => $displayName],
                isset($r['student_name']) ? (string) $r['student_name'] : null,
                $assignedAt,
                $assignedCount
            );
            return [
                'assignment_id'            => (int) $r['assignment_id'],
                'student_id'               => (int) $r['student_id'],
                'shelf_id'                 => $shelfId,
                'lernito_id'               => (string) $r['lernito_id'],
                'account'                  => (string) $r['account'],
                'name'                     => $effectiveName,
                'original_name'            => $rawName,
                'display_name'             => $assignedCount === 1 ? ($displayName ?? $effectiveName) : $effectiveName,
                'color'                    => $r['color'],
                'record_count'             => (int) $r['record_count'],
                'question_count'           => (int) ($r['question_count'] ?? 0),
                'effective_question_count' => $effectiveCount,
                'is_active'                => (int) $r['is_active'] === 1,
                'notes'                    => $r['notes'],
                'assigned_at'              => $assignedAt,
                'question_release_at'      => $r['question_release_at'] ?? $defaultRelease,
                'answer_release_at'        => $r['answer_release_at'] ?? $defaultRelease,
                'lernito_created_at'       => $r['lernito_created_at'],
                'lernito_modified_at'      => $r['lernito_modified_at'],
                'last_synced_at'           => $r['last_synced_at'],
            ];
        }, $rows);
    }

    /**
     * Batch-count assigned students per shelf ID (zero N+1).
     *
     * @param array<int, int> $shelfIds
     * @return array<int, int>
     */
    public function countAssignedStudentsByShelfIds(array $shelfIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $shelfIds), static fn (int $v): bool => $v > 0)));
        if ($clean === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->db->prepare(
            "SELECT shelf_id, COUNT(DISTINCT student_id) AS cnt
             FROM student_shelves
             WHERE shelf_id IN ({$placeholders})
             GROUP BY shelf_id"
        );
        $stmt->execute($clean);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['shelf_id']] = (int) $row['cnt'];
        }
        return $map;
    }

    public function countAssignedStudents(int $shelfId): int
    {
        $map = $this->countAssignedStudentsByShelfIds([$shelfId]);
        return $map[$shelfId] ?? 0;
    }

    /**
     * @return array<int, array{id: int, name: string, grade: ?int, field: ?string}>
     */
    public function getAssignedStudentsForShelf(int $shelfId): array
    {
        $map = $this->loadAssignedStudentsByShelfIds([$shelfId]);
        return $map[$shelfId] ?? [];
    }

    /**
     * Resolve the canonical shelf display name for a specific student (or fallback to shelf display/raw name).
     */
    public function resolveStudentShelfName(int $studentId, int $shelfId, ?string $jalaliDateOverride = null): string
    {
        $shelf = $this->findShelfById($shelfId);
        if ($shelf === null) {
            return '';
        }
        $stStmt = $this->db->prepare('SELECT name FROM students WHERE id = :id LIMIT 1');
        $stStmt->execute([':id' => $studentId]);
        $studentName = trim((string) ($stStmt->fetchColumn() ?: ''));

        $asStmt = $this->db->prepare(
            'SELECT assigned_at FROM student_shelves WHERE student_id = :student_id AND shelf_id = :shelf_id LIMIT 1'
        );
        $asStmt->execute([':student_id' => $studentId, ':shelf_id' => $shelfId]);
        $assignedAt = $asStmt->fetchColumn();
        $assignedAtStr = is_string($assignedAt) && trim($assignedAt) !== '' ? trim($assignedAt) : null;

        $assignedCount = $this->countAssignedStudents($shelfId);
        $rawName = trim((string) ($shelf['name'] ?? ''));
        $displayName = isset($shelf['display_name']) && is_string($shelf['display_name'])
            ? trim($shelf['display_name'])
            : '';

        if ($studentName !== '') {
            if ($assignedCount === 1 && $displayName !== '' && $displayName !== $rawName) {
                return $displayName;
            }
            return ShelfDisplayNameHelper::formatForAssignment($studentName, $assignedAtStr, $jalaliDateOverride);
        }

        return $displayName !== '' ? $displayName : $rawName;
    }

    /**
     * Update `exam_sessions.shelf_name_snapshot` for a shelf (optionally scoped to one student
     * and/or only when the snapshot still matches `$onlyIfEquals`).
     */
    public function syncExamSessionSnapshotsForShelf(
        int $shelfId,
        ?int $studentId,
        string $newName,
        ?string $onlyIfEquals = null
    ): int {
        $cleanName = mb_substr(trim($newName), 0, 255, 'UTF-8');
        if ($shelfId <= 0 || $cleanName === '') {
            return 0;
        }
        $where = ['shelf_id = :shelf_id'];
        $binds = [
            ':new_name' => $cleanName,
            ':shelf_id' => $shelfId,
        ];
        if ($studentId !== null && $studentId > 0) {
            $where[] = 'student_id = :student_id';
            $binds[':student_id'] = $studentId;
        }
        if ($onlyIfEquals !== null && trim($onlyIfEquals) !== '') {
            $where[] = 'shelf_name_snapshot = :old_name';
            $binds[':old_name'] = trim($onlyIfEquals);
        }
        $stmt = $this->db->prepare(
            'UPDATE exam_sessions SET shelf_name_snapshot = :new_name WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($binds);
        return $stmt->rowCount();
    }

    public function assignStudentShelf(
        int $studentId,
        int $shelfId,
        ?int $assignedByUserId,
        ?string $notes = null,
        ?string $jalaliDateOverride = null,
        bool $autoRename = true
    ): void {
        $cleanNotes = $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 255, 'UTF-8') : null;

        $existingStmt = $this->db->prepare(
            'SELECT id, assigned_at FROM student_shelves WHERE student_id = :student_id AND shelf_id = :shelf_id LIMIT 1'
        );
        $existingStmt->execute([':student_id' => $studentId, ':shelf_id' => $shelfId]);
        $existingRow = $existingStmt->fetch(PDO::FETCH_ASSOC);
        $wasInserted = !is_array($existingRow);
        $existingAssignedAt = is_array($existingRow) ? (string) ($existingRow['assigned_at'] ?? '') : '';

        $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
        $assignedAt = gmdate('Y-m-d H:i:s');
        if (!$this->hasReleaseColumns()) {
            if ($driver === 'sqlite') {
                $stmt = $this->db->prepare(
                    'INSERT INTO student_shelves (student_id, shelf_id, assigned_by_user_id, notes, assigned_at)
                     VALUES (:student_id, :shelf_id, :assigned_by, :notes, :assigned_at)
                     ON CONFLICT(student_id, shelf_id) DO UPDATE SET
                        notes = COALESCE(excluded.notes, student_shelves.notes)'
                );
                $stmt->execute([
                    ':student_id'  => $studentId,
                    ':shelf_id'    => $shelfId,
                    ':assigned_by' => $assignedByUserId,
                    ':notes'       => $cleanNotes,
                    ':assigned_at' => $assignedAt,
                ]);
            } else {
                $stmt = $this->db->prepare(
                    'INSERT INTO student_shelves (student_id, shelf_id, assigned_by_user_id, notes)
                     VALUES (:student_id, :shelf_id, :assigned_by, :notes)
                     ON DUPLICATE KEY UPDATE
                        notes = COALESCE(VALUES(notes), notes)'
                );
                $stmt->execute([
                    ':student_id'  => $studentId,
                    ':shelf_id'    => $shelfId,
                    ':assigned_by' => $assignedByUserId,
                    ':notes'       => $cleanNotes,
                ]);
            }
            $effectiveAssignedAt = $existingAssignedAt !== '' ? $existingAssignedAt : $assignedAt;
        } else {
            $defaultRelease = self::computeDefaultReleaseUtc($assignedAt);
            if ($driver === 'sqlite') {
                $stmt = $this->db->prepare(
                    'INSERT INTO student_shelves
                        (student_id, shelf_id, assigned_by_user_id, notes, assigned_at, question_release_at, answer_release_at)
                     VALUES
                        (:student_id, :shelf_id, :assigned_by, :notes, :assigned_at, :question_release_at, :answer_release_at)
                     ON CONFLICT(student_id, shelf_id) DO UPDATE SET
                        notes = COALESCE(excluded.notes, student_shelves.notes)'
                );
            } else {
                $stmt = $this->db->prepare(
                    'INSERT INTO student_shelves
                        (student_id, shelf_id, assigned_by_user_id, notes, assigned_at, question_release_at, answer_release_at)
                     VALUES
                        (:student_id, :shelf_id, :assigned_by, :notes, :assigned_at, :question_release_at, :answer_release_at)
                     ON DUPLICATE KEY UPDATE
                        notes = COALESCE(VALUES(notes), notes)'
                );
            }
            $stmt->execute([
                ':student_id'          => $studentId,
                ':shelf_id'            => $shelfId,
                ':assigned_by'         => $assignedByUserId,
                ':notes'               => $cleanNotes,
                ':assigned_at'         => $assignedAt,
                ':question_release_at' => $defaultRelease,
                ':answer_release_at'   => $defaultRelease,
            ]);
            $effectiveAssignedAt = $existingAssignedAt !== '' ? $existingAssignedAt : $assignedAt;
        }

        // Canonical naming: auto-update single-student shelf display_name & sync session snapshots
        $shelf = $this->findShelfById($shelfId);
        if ($shelf === null) {
            return;
        }
        $rawShelfName = trim((string) ($shelf['name'] ?? ''));
        $existingDisplayName = isset($shelf['display_name']) && is_string($shelf['display_name'])
            ? trim($shelf['display_name'])
            : '';

        $stStmt = $this->db->prepare('SELECT name FROM students WHERE id = :id LIMIT 1');
        $stStmt->execute([':id' => $studentId]);
        $studentName = trim((string) ($stStmt->fetchColumn() ?: ''));
        if ($studentName === '') {
            return;
        }

        $canonicalName = ShelfDisplayNameHelper::formatForAssignment($studentName, $effectiveAssignedAt, $jalaliDateOverride);
        if ($canonicalName === '') {
            return;
        }

        $assignedCount = $this->countAssignedStudents($shelfId);
        $snapshotTarget = $canonicalName;

        if ($assignedCount === 1 && $this->hasShelfColumn('display_name')) {
            if ($autoRename && ($wasInserted || $existingDisplayName === '' || $existingDisplayName === $rawShelfName)) {
                $upd = $this->db->prepare('UPDATE lernito_shelves SET display_name = :display_name WHERE id = :id');
                $upd->execute([
                    ':display_name' => $canonicalName,
                    ':id'           => $shelfId,
                ]);
                self::invalidateShelfCatalogCache();
            } elseif (!$autoRename && $existingDisplayName !== '' && $existingDisplayName !== $rawShelfName) {
                $snapshotTarget = $existingDisplayName;
            } elseif ($existingDisplayName !== '' && $existingDisplayName !== $rawShelfName) {
                $snapshotTarget = $existingDisplayName;
            }
        }

        // Keep existing exam_sessions for this (student, shelf) off the old raw Lernito name
        if ($rawShelfName !== '' && $snapshotTarget !== $rawShelfName) {
            $this->syncExamSessionSnapshotsForShelf($shelfId, $studentId, $snapshotTarget, $rawShelfName);
        }
    }

    /**
     * Compute the first configurable release hour (default 23:00 Asia/Tehran) after
     * the UTC assignment timestamp, returned as UTC `Y-m-d H:i:s`.
     */
    public static function computeDefaultReleaseUtc(?string $assignedAtUtc = null, ?int $visibilityHour = null): string
    {
        $hour = $visibilityHour ?? (int) ($_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] ?? getenv('STUDENT_SHELF_VISIBILITY_HOUR') ?: 23);
        $hour = max(0, min(23, $hour));

        try {
            $utc = $assignedAtUtc !== null && trim($assignedAtUtc) !== ''
                ? new \DateTimeImmutable($assignedAtUtc, new \DateTimeZone('UTC'))
                : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            $utc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        $tehran = $utc->setTimezone(new \DateTimeZone('Asia/Tehran'));
        $release = $tehran->setTime($hour, 0, 0);
        if ($tehran >= $release) {
            $release = $release->modify('+1 day');
        }
        return $release->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @var ?bool Cached check for release columns (migration 035) */
    private ?bool $hasReleaseCols = null;

    private function hasReleaseColumns(): bool
    {
        if ($this->hasReleaseCols !== null) {
            return $this->hasReleaseCols;
        }
        try {
            $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $this->db->query('PRAGMA table_info(student_shelves)');
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($cols as $col) {
                    if (($col['name'] ?? '') === 'question_release_at') {
                        return $this->hasReleaseCols = true;
                    }
                }
                return $this->hasReleaseCols = false;
            }
            $stmt = $this->db->query(
                "SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'student_shelves'
                   AND COLUMN_NAME = 'question_release_at'
                 LIMIT 1"
            );
            return $this->hasReleaseCols = $stmt !== false && (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return $this->hasReleaseCols = false;
        }
    }

    public function unassignStudentShelf(int $studentId, int $shelfId): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM student_shelves WHERE student_id = :student_id AND shelf_id = :shelf_id'
        );
        $stmt->execute([
            ':student_id' => $studentId,
            ':shelf_id'   => $shelfId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function findSessionById(int $sessionId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM exam_sessions WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $sessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrateSessionRow($row) : null;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function findSessionByUniqueKey(int $studentId, int $shelfId, string $examDate): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM exam_sessions
             WHERE student_id = :student_id AND shelf_id = :shelf_id AND exam_date = :exam_date
             LIMIT 1'
        );
        $stmt->execute([
            ':student_id' => $studentId,
            ':shelf_id'   => $shelfId,
            ':exam_date'  => $examDate,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrateSessionRow($row) : null;
    }

    /**
     * @param array{student_id?: ?int, exam_date?: ?string, shelf_id?: ?int} $filters
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listSessions(array $filters, int $page, int $perPage): array
    {
        $where = ['1=1'];
        $binds = [];

        if (!empty($filters['student_id'])) {
            $where[] = 'es.student_id = :student_id';
            $binds[':student_id'] = (int) $filters['student_id'];
        }
        if (!empty($filters['exam_date'])) {
            $where[] = 'es.exam_date = :exam_date';
            $binds[':exam_date'] = trim((string) $filters['exam_date']);
        }
        if (!empty($filters['shelf_id'])) {
            $where[] = 'es.shelf_id = :shelf_id';
            $binds[':shelf_id'] = (int) $filters['shelf_id'];
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM exam_sessions es WHERE {$whereSql}");
        $countStmt->execute($binds);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->db->prepare(
            "SELECT es.*, st.name AS student_name
             FROM exam_sessions es
             LEFT JOIN students st ON st.id = es.student_id
             WHERE {$whereSql}
             ORDER BY es.exam_date DESC, es.id DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($binds as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', max(1, min(100, $perPage)), PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hydrated = $this->hydrateSessionRow($row);
            $hydrated['student_name'] = $row['student_name'] ?? null;
            $items[] = $hydrated;
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Create exam_session + immutable snapshot of exam_session_questions + initial auto topics atomically.
     *
     * @param array<string, mixed> $sessionData
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $records
     * @param array<int, array<string, mixed>> $topicRows
     */
    public function createSessionWithSnapshot(array $sessionData, array $records, array $topicRows): int
    {
        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $stmt = $this->db->prepare(
                'INSERT INTO exam_sessions
                    (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot,
                     total_questions, skipped_descriptive, missing_question_count, is_incomplete,
                     has_unclassified_topics, warnings_json, created_by_user_id)
                 VALUES
                    (:student_id, :shelf_id, :exam_date, :shelf_name, :shelf_account,
                     :total_questions, :skipped_descriptive, :missing_question_count, :is_incomplete,
                     :has_unclassified_topics, :warnings_json, :created_by)'
            );
            $stmt->execute([
                ':student_id'              => (int) $sessionData['student_id'],
                ':shelf_id'                => (int) $sessionData['shelf_id'],
                ':exam_date'               => (string) $sessionData['exam_date'],
                ':shelf_name'              => (string) $sessionData['shelf_name_snapshot'],
                ':shelf_account'           => (string) $sessionData['shelf_account_snapshot'],
                ':total_questions'         => (int) $sessionData['total_questions'],
                ':skipped_descriptive'     => (int) $sessionData['skipped_descriptive'],
                ':missing_question_count'  => (int) $sessionData['missing_question_count'],
                ':is_incomplete'           => !empty($sessionData['is_incomplete']) ? 1 : 0,
                ':has_unclassified_topics' => !empty($sessionData['has_unclassified_topics']) ? 1 : 0,
                ':warnings_json'           => json_encode($sessionData['warnings'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':created_by'              => $sessionData['created_by_user_id'] ?? null,
            ]);
            $sessionId = (int) $this->db->lastInsertId();

            if ($records !== []) {
                $qStmt = $this->db->prepare(
                    'INSERT INTO exam_session_questions
                        (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json, is_important)
                     VALUES
                        (:session_id, :position, :qid, :doc_type, :sub_parts_json, 0)'
                );
                foreach ($records as $rec) {
                    $qStmt->execute([
                        ':session_id'     => $sessionId,
                        ':position'       => (int) $rec['position'],
                        ':qid'            => (string) $rec['question_lernito_id'],
                        ':doc_type'       => (string) ($rec['doc_type'] ?? 'Question'),
                        ':sub_parts_json' => $rec['sub_parts'] !== null
                            ? json_encode($rec['sub_parts'], JSON_UNESCAPED_UNICODE)
                            : null,
                    ]);
                }
            }

            $this->insertTopicRows($sessionId, $topicRows);

            if ($startedTx) {
                $this->db->commit();
            }

            return $sessionId;
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Load the immutable question snapshot for an exam session.
     *
     * @return array<int, array{id: int, position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>, is_important: bool}>
     */
    public function loadSessionQuestions(int $sessionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, position, question_lernito_id, doc_type, sub_parts_json, is_important
             FROM exam_session_questions
             WHERE exam_session_id = :session_id
             ORDER BY position ASC'
        );
        $stmt->execute([':session_id' => $sessionId]);

        return array_map(static function (array $r): array {
            return [
                'id'                  => (int) $r['id'],
                'position'            => (int) $r['position'],
                'question_lernito_id' => (string) $r['question_lernito_id'],
                'doc_type'            => (string) $r['doc_type'],
                'sub_parts'           => QuestionNormalizer::normalizeSubParts($r['sub_parts_json'] ?? null),
                'is_important'        => (int) $r['is_important'] === 1,
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadSessionTopics(int $sessionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM exam_session_topics
             WHERE exam_session_id = :session_id
             ORDER BY display_order ASC, id ASC'
        );
        $stmt->execute([':session_id' => $sessionId]);

        return array_map(static function (array $r): array {
            $topicIds = [];
            if (is_string($r['topic_ids_json']) && $r['topic_ids_json'] !== '') {
                $dec = json_decode($r['topic_ids_json'], true);
                if (is_array($dec)) {
                    $topicIds = array_values(array_map('intval', $dec));
                }
            }
            $topicLabels = [];
            if (is_string($r['topic_labels_json']) && $r['topic_labels_json'] !== '') {
                $decL = json_decode($r['topic_labels_json'], true);
                if (is_array($decL)) {
                    $topicLabels = array_values(array_map('strval', $decL));
                }
            }
            $mergedSources = [];
            if (isset($r['merged_sources_json']) && is_string($r['merged_sources_json']) && $r['merged_sources_json'] !== '') {
                $decM = json_decode($r['merged_sources_json'], true);
                if (is_array($decM)) {
                    $mergedSources = self::sanitizeMergedSources($decM);
                }
            }
            $hasTopic = (int) $r['has_topic'] === 1;

            return [
                'id'              => (int) $r['id'],
                'exam_session_id' => (int) $r['exam_session_id'],
                'subject_id'      => $r['subject_id'] !== null ? (int) $r['subject_id'] : null,
                'lesson'          => (string) $r['lesson'],
                'topic_ids'       => $topicIds,
                'topic_labels'    => $topicLabels,
                'topic'           => $r['topic'],
                'auto_count'      => (int) $r['auto_count'],
                'final_count'     => (int) $r['final_count'],
                'is_manual'       => (int) $r['is_manual'] === 1,
                'has_topic'       => $hasTopic,
                'is_unclassified' => !$hasTopic,
                'display_order'   => (int) $r['display_order'],
                'merged_sources'  => $mergedSources,
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Recalculate: update session stats and replace ONLY rows with `is_manual = 0`,
     * leaving admin-edited rows (`is_manual = 1`) completely untouched.
     *
     * @param array<string, mixed> $stats
     * @param array<int, array<string, mixed>> $autoTopicRows
     */
    public function updateStatsAndReplaceAutoTopics(int $sessionId, array $stats, array $autoTopicRows): void
    {
        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $upd = $this->db->prepare(
                'UPDATE exam_sessions
                 SET total_questions = :total_questions,
                     skipped_descriptive = :skipped_descriptive,
                     missing_question_count = :missing_question_count,
                     is_incomplete = :is_incomplete,
                     has_unclassified_topics = :has_unclassified_topics,
                     warnings_json = :warnings_json
                 WHERE id = :id'
            );
            $upd->execute([
                ':total_questions'         => (int) $stats['total_questions'],
                ':skipped_descriptive'     => (int) $stats['skipped_descriptive'],
                ':missing_question_count'  => (int) $stats['missing_question_count'],
                ':is_incomplete'           => !empty($stats['is_incomplete']) ? 1 : 0,
                ':has_unclassified_topics' => !empty($stats['has_unclassified_topics']) ? 1 : 0,
                ':warnings_json'           => json_encode($stats['warnings'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':id'                      => $sessionId,
            ]);

            // Preserve all manual rows; delete only auto rows (is_manual = 0)
            $manualStmt = $this->db->prepare(
                'SELECT subject_id, lesson FROM exam_session_topics WHERE exam_session_id = :id AND is_manual = 1'
            );
            $manualStmt->execute([':id' => $sessionId]);
            $manualRows = $manualStmt->fetchAll(PDO::FETCH_ASSOC);
            $manualSubjectIds = [];
            $manualLessons = [];
            foreach ($manualRows as $mr) {
                if ($mr['subject_id'] !== null) {
                    $manualSubjectIds[(int) $mr['subject_id']] = true;
                }
                $manualLessons[(string) $mr['lesson']] = true;
            }

            $this->db->prepare('DELETE FROM exam_session_topics WHERE exam_session_id = :id AND is_manual = 0')
                ->execute([':id' => $sessionId]);

            $filteredAuto = [];
            foreach ($autoTopicRows as $row) {
                $sid = $row['subject_id'] ?? null;
                if ($sid !== null && isset($manualSubjectIds[(int) $sid])) {
                    continue;
                }
                if ($sid === null && isset($manualLessons[(string) $row['lesson']])) {
                    continue;
                }
                $filteredAuto[] = $row;
            }

            $this->insertTopicRows($sessionId, $filteredAuto);

            if ($startedTx) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Save admin-edited topic suggestions for an exam session (marks edited rows `is_manual = 1`).
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function replaceSessionTopics(int $sessionId, array $rows): void
    {
        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $this->db->prepare('DELETE FROM exam_session_topics WHERE exam_session_id = :id')
                ->execute([':id' => $sessionId]);

            $this->insertTopicRows($sessionId, $rows);

            if ($startedTx) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function loadSavedResultsForSession(int $sessionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, exam_session_id, exam_session_topic_id, subject_id, topic_ids_json,
                    subject, chapter, total_q, correct, wrong, skipped, percentage,
                    COALESCE(result_source, \'manual\') AS result_source
             FROM exam_results
             WHERE exam_session_id = :session_id
             ORDER BY id ASC'
        );
        $stmt->execute([':session_id' => $sessionId]);

        return array_map(static function (array $r): array {
            $topicIds = [];
            if (is_string($r['topic_ids_json']) && $r['topic_ids_json'] !== '') {
                $dec = json_decode($r['topic_ids_json'], true);
                if (is_array($dec)) {
                    $topicIds = array_values(array_map('intval', $dec));
                }
            }
            return [
                'id'                    => (int) $r['id'],
                'exam_session_id'       => (int) $r['exam_session_id'],
                'exam_session_topic_id' => $r['exam_session_topic_id'] !== null ? (int) $r['exam_session_topic_id'] : null,
                'subject_id'            => $r['subject_id'] !== null ? (int) $r['subject_id'] : null,
                'topic_ids'             => $topicIds,
                'subject'               => (string) $r['subject'],
                'chapter'               => $r['chapter'],
                'total_q'               => (int) $r['total_q'],
                'correct'               => (int) $r['correct'],
                'wrong'                 => (int) $r['wrong'],
                'skipped'               => (int) $r['skipped'],
                'percentage'            => (float) $r['percentage'],
                'result_source'         => (string) ($r['result_source'] ?? 'manual'),
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @var ?bool Cached check for `exam_session_topics.merged_sources_json` (migration 021) */
    private ?bool $hasMergedSourcesColumn = null;

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function insertTopicRows(int $sessionId, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $storeMergedSources = $this->hasMergedSourcesColumn();

        $sql = $storeMergedSources
            ? 'INSERT INTO exam_session_topics
                (exam_session_id, subject_id, lesson, topic_ids_json, topic_labels_json, merged_sources_json, topic,
                 auto_count, final_count, is_manual, has_topic, display_order)
               VALUES
                (:session_id, :subject_id, :lesson, :topic_ids_json, :topic_labels_json, :merged_sources_json, :topic,
                 :auto_count, :final_count, :is_manual, :has_topic, :display_order)'
            : 'INSERT INTO exam_session_topics
                (exam_session_id, subject_id, lesson, topic_ids_json, topic_labels_json, topic,
                 auto_count, final_count, is_manual, has_topic, display_order)
               VALUES
                (:session_id, :subject_id, :lesson, :topic_ids_json, :topic_labels_json, :topic,
                 :auto_count, :final_count, :is_manual, :has_topic, :display_order)';

        $stmt = $this->db->prepare($sql);

        foreach ($rows as $idx => $row) {
            $topicIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($row['topic_ids'] ?? [])),
                static fn (int $v): bool => $v > 0
            )));
            $topicLabels = array_values(array_map('strval', (array) ($row['topic_labels'] ?? [])));

            $params = [
                ':session_id'        => $sessionId,
                ':subject_id'        => isset($row['subject_id']) && $row['subject_id'] !== null ? (int) $row['subject_id'] : null,
                ':lesson'            => mb_substr((string) $row['lesson'], 0, 128, 'UTF-8'),
                ':topic_ids_json'    => json_encode($topicIds, JSON_UNESCAPED_UNICODE),
                ':topic_labels_json' => json_encode($topicLabels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':topic'             => isset($row['topic']) && $row['topic'] !== null && trim((string) $row['topic']) !== ''
                    ? mb_substr(trim((string) $row['topic']), 0, 255, 'UTF-8')
                    : null,
                ':auto_count'        => max(0, (int) ($row['auto_count'] ?? 0)),
                ':final_count'       => max(0, (int) ($row['final_count'] ?? ($row['auto_count'] ?? 0))),
                ':is_manual'         => !empty($row['is_manual']) ? 1 : 0,
                ':has_topic'         => array_key_exists('has_topic', $row) ? ($row['has_topic'] ? 1 : 0) : 1,
                ':display_order'     => isset($row['display_order']) ? (int) $row['display_order'] : (int) $idx,
            ];

            if ($storeMergedSources) {
                $mergedSources = self::sanitizeMergedSources((array) ($row['merged_sources'] ?? []));
                $params[':merged_sources_json'] = json_encode($mergedSources, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            $stmt->execute($params);
        }
    }

    /**
     * Pure read check (safe inside transactions) for whether migration 021 has been applied.
     */
    private function hasMergedSourcesColumn(): bool
    {
        if ($this->hasMergedSourcesColumn !== null) {
            return $this->hasMergedSourcesColumn;
        }

        try {
            $stmt = $this->db->query(
                "SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'exam_session_topics'
                   AND COLUMN_NAME = 'merged_sources_json'
                 LIMIT 1"
            );
            $this->hasMergedSourcesColumn = $stmt !== false && (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            $this->hasMergedSourcesColumn = false;
        }

        return $this->hasMergedSourcesColumn;
    }

    /**
     * @param array<int, mixed> $items
     * @return array<int, array{subject_id: ?int, lesson: string, count: int}>
     */
    public static function sanitizeMergedSources(array $items): array
    {
        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $lesson = isset($item['lesson']) && is_string($item['lesson']) ? trim($item['lesson']) : '';
            $count = isset($item['count']) && is_numeric($item['count']) ? (int) $item['count'] : 0;
            if ($lesson === '' || $count <= 0) {
                continue;
            }
            $sid = isset($item['subject_id']) && $item['subject_id'] !== null && is_numeric($item['subject_id'])
                ? (int) $item['subject_id']
                : null;
            $clean[] = [
                'subject_id' => $sid,
                'lesson'     => $lesson,
                'count'      => $count,
            ];
        }
        return $clean;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateSessionRow(array $row): array
    {
        $warnings = [];
        if (is_string($row['warnings_json'] ?? null) && $row['warnings_json'] !== '') {
            $dec = json_decode($row['warnings_json'], true);
            if (is_array($dec)) {
                $warnings = $dec;
            }
        }

        return [
            'id'                      => (int) $row['id'],
            'student_id'              => (int) $row['student_id'],
            'shelf_id'                => (int) $row['shelf_id'],
            'exam_date'               => (string) $row['exam_date'],
            'shelf_name_snapshot'     => (string) $row['shelf_name_snapshot'],
            'shelf_account_snapshot'  => (string) $row['shelf_account_snapshot'],
            'total_questions'         => (int) $row['total_questions'],
            'skipped_descriptive'     => (int) $row['skipped_descriptive'],
            'missing_question_count'  => (int) $row['missing_question_count'],
            'is_incomplete'           => (int) $row['is_incomplete'] === 1,
            'has_unclassified_topics' => (int) ($row['has_unclassified_topics'] ?? 0) === 1,
            'warnings'                => $warnings,
            'created_by_user_id'      => $row['created_by_user_id'] !== null ? (int) $row['created_by_user_id'] : null,
            'created_at'              => $row['created_at'] ?? null,
            'updated_at'              => $row['updated_at'] ?? null,
        ];
    }
}
