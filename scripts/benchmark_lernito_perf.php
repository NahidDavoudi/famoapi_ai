#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$rootDir = dirname(__DIR__);
$autoload = $rootDir . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Error: vendor/autoload.php not found. Run `composer install` first.\n");
    exit(1);
}

require_once $autoload;

$dotenv = Dotenv\Dotenv::createImmutable($rootDir);
$dotenv->safeLoad();

foreach ((array) getenv() as $envKey => $envVal) {
    if (!isset($_ENV[$envKey]) && is_string($envVal)) {
        $_ENV[$envKey] = $envVal;
    }
}

date_default_timezone_set('UTC');

use App\Core\Database;
use App\Core\RedisClient;
use App\Modules\Curriculum\CurriculumRepository;
use App\Modules\Curriculum\PersianTextNormalizer;
use App\Modules\Exams\ExamSessionRepository;

$args = array_slice($argv, 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    $usage = <<<'TEXT'
Lernito & Curriculum Performance Benchmark & EXPLAIN Tool (READ-ONLY)

Measures query plans (EXPLAIN) and execution timings (ms) without modifying any user or exam data.
Run once BEFORE Migration 019 / enrich_curriculum_nodes.php and once AFTER to compare numbers.

Usage:
  php scripts/benchmark_lernito_perf.php
  php scripts/benchmark_lernito_perf.php --iterations=10
  php scripts/benchmark_lernito_perf.php --q="شیمی یازدهم" --shelf-q="آزمون"
  php scripts/benchmark_lernito_perf.php --json

TEXT;
    fwrite(STDOUT, $usage);
    exit(0);
}

$asJson = in_array('--json', $args, true);
$iterations = 5;
$sampleCurriculumQ = 'شیمی';
$sampleShelfQ = 'آزمون';

foreach ($args as $arg) {
    if (str_starts_with($arg, '--iterations=')) {
        $iterations = max(1, min(50, (int) substr($arg, 13)));
    } elseif (str_starts_with($arg, '--q=')) {
        $sampleCurriculumQ = trim(substr($arg, 4));
    } elseif (str_starts_with($arg, '--shelf-q=')) {
        $sampleShelfQ = trim(substr($arg, 10));
    }
}

/**
 * @return array{min_ms: float, avg_ms: float, max_ms: float, result_count: int}
 */
function measureLoop(int $iterations, callable $fn): array
{
    $times = [];
    $lastCount = 0;
    for ($i = 0; $i < $iterations; $i++) {
        $t0 = hrtime(true);
        $res = $fn();
        $elapsedMs = (hrtime(true) - $t0) / 1_000_000;
        $times[] = $elapsedMs;
        if (is_int($res)) {
            $lastCount = $res;
        } elseif (is_array($res)) {
            $lastCount = count($res);
        }
    }
    return [
        'min_ms'       => round(min($times), 2),
        'avg_ms'       => round(array_sum($times) / count($times), 2),
        'max_ms'       => round(max($times), 2),
        'result_count' => $lastCount,
    ];
}

/**
 * @param array<string, mixed> $binds
 * @return array<int, array<string, mixed>>
 */
function runExplain(PDO $db, string $sql, array $binds = []): array
{
    $stmt = $db->prepare('EXPLAIN ' . $sql);
    foreach ($binds as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

try {
    $db = Database::getConnection();
    $report = [
        'captured_at' => gmdate('c'),
        'iterations'  => $iterations,
        'environment' => [],
        'benchmarks'  => [],
    ];

    // 0. Environment & schema inspection (strictly read-only)
    $curriculumCount = (int) $db->query('SELECT COUNT(*) FROM curriculum_nodes')->fetchColumn();
    $shelfCount = (int) $db->query('SELECT COUNT(*) FROM lernito_shelves')->fetchColumn();
    $activeShelfCount = (int) $db->query('SELECT COUNT(*) FROM lernito_shelves WHERE is_active = 1')->fetchColumn();

    $hasChildrenCol = (int) $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'curriculum_nodes'
           AND COLUMN_NAME = 'has_children'"
    )->fetchColumn() > 0;

    $hasShelfCompositeIdx = (int) $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'lernito_shelves'
           AND INDEX_NAME = 'idx_lernito_shelves_active_created'"
    )->fetchColumn() > 0;

    $slowLogVars = [];
    foreach (['slow_query_log', 'slow_query_log_file', 'long_query_time'] as $var) {
        $row = $db->query("SHOW VARIABLES LIKE '{$var}'")->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $slowLogVars[$var] = $row['Value'] ?? null;
        }
    }

    $treeCachePath = $rootDir . '/storage/cache/curriculum_tree.php';
    $treeCacheExists = is_file($treeCachePath);
    $redisAvailable = RedisClient::isAvailable();

    $report['environment'] = [
        'curriculum_nodes_count'            => $curriculumCount,
        'lernito_shelves_count'             => $shelfCount,
        'lernito_shelves_active_count'      => $activeShelfCount,
        'has_children_column_exists'        => $hasChildrenCol,
        'shelf_composite_index_exists'      => $hasShelfCompositeIdx,
        'opcache_tree_cache_file_exists'    => $treeCacheExists,
        'opcache_tree_cache_bytes'          => $treeCacheExists ? (int) filesize($treeCachePath) : 0,
        'opcache_cli_enabled'               => function_exists('opcache_get_status') && (bool) @opcache_get_status(false),
        'redis_available'                   => $redisAvailable,
        'mysql_slow_query_log'              => $slowLogVars,
    ];

    // -------------------------------------------------------------------------
    // Benchmark 1: CurriculumRepository::ensureTreeLoaded() (MySQL vs PHP file)
    // -------------------------------------------------------------------------
    $dbTreeTiming = measureLoop($iterations, static function () use ($db): int {
        $rows = $db->query(
            'SELECT id, parent_id, label, level, sort_order, node_type, segment_id, lesson_id, grade_label, group_label, full_path, normalized_label
             FROM curriculum_nodes
             ORDER BY level ASC, sort_order ASC, id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        return count($rows);
    });

    $phpFileTiming = null;
    if ($treeCacheExists) {
        $phpFileTiming = measureLoop($iterations, static function () use ($treeCachePath): int {
            $data = require $treeCachePath;
            return is_array($data) && isset($data['nodes']) ? count($data['nodes']) : 0;
        });
    }

    $report['benchmarks']['1_ensure_tree_loaded'] = [
        'mysql_full_read'      => $dbTreeTiming,
        'php_opcache_file'     => $phpFileTiming,
        'note'                 => $treeCacheExists
            ? 'In PHP-FPM with OPcache enabled, require() serves the immutable array from shared memory without disk I/O or parsing.'
            : 'Run `php scripts/enrich_curriculum_nodes.php` to generate storage/cache/curriculum_tree.php.',
    ];

    // -------------------------------------------------------------------------
    // Benchmark 2: GET /api/v1/curriculum/autocomplete
    // -------------------------------------------------------------------------
    $normQ = PersianTextNormalizer::normalizeForSearch($sampleCurriculumQ);
    $likeParam = '%' . $normQ . '%';

    $legacyAutocompleteSql =
        "SELECT cn.id, cn.parent_id, cn.label, cn.level, cn.node_type, cn.lesson_id,
                cn.grade_label, cn.group_label, cn.full_path,
                EXISTS(SELECT 1 FROM curriculum_nodes c2 WHERE c2.parent_id = cn.id) AS has_children
         FROM curriculum_nodes cn
         WHERE (cn.normalized_label LIKE :q_norm OR cn.full_path LIKE :q_full)
           AND cn.node_type IN ('lesson', 'chapter', 'subtopic', 'detail')
         ORDER BY CASE WHEN cn.normalized_label LIKE :q_prefix THEN 0 ELSE 1 END,
                  cn.level ASC, cn.sort_order ASC, cn.id ASC
         LIMIT :lim";

    $acBinds = [
        ':q_norm'   => $likeParam,
        ':q_full'   => $likeParam,
        ':q_prefix' => $normQ . '%',
        ':lim'      => 20,
    ];

    $legacyAcExplain = runExplain($db, $legacyAutocompleteSql, $acBinds);
    $legacyAcTiming = measureLoop($iterations, static function () use ($db, $legacyAutocompleteSql, $acBinds): int {
        $stmt = $db->prepare($legacyAutocompleteSql);
        foreach ($acBinds as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return count($stmt->fetchAll(PDO::FETCH_ASSOC));
    });

    $optimizedAcExplain = null;
    $optimizedAcTiming = null;
    if ($hasChildrenCol) {
        $optimizedAutocompleteSql =
            "SELECT cn.id, cn.parent_id, cn.label, cn.level, cn.node_type, cn.lesson_id,
                    cn.grade_label, cn.group_label, cn.full_path, cn.has_children
             FROM curriculum_nodes cn
             WHERE (cn.normalized_label LIKE :q_norm OR cn.full_path LIKE :q_full)
               AND cn.node_type IN ('lesson', 'chapter', 'subtopic', 'detail')
             ORDER BY CASE WHEN cn.normalized_label LIKE :q_prefix THEN 0 ELSE 1 END,
                      cn.level ASC, cn.sort_order ASC, cn.id ASC
             LIMIT :lim";

        $optimizedAcExplain = runExplain($db, $optimizedAutocompleteSql, $acBinds);
        $optimizedAcTiming = measureLoop($iterations, static function () use ($db, $optimizedAutocompleteSql, $acBinds): int {
            $stmt = $db->prepare($optimizedAutocompleteSql);
            foreach ($acBinds as $k => $v) {
                $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->execute();
            return count($stmt->fetchAll(PDO::FETCH_ASSOC));
        });
    }

    $acAvg = $optimizedAcTiming['avg_ms'] ?? $legacyAcTiming['avg_ms'];
    $report['benchmarks']['2_curriculum_autocomplete'] = [
        'sample_query'             => $sampleCurriculumQ,
        'normalized_query'         => $normQ,
        'legacy_exists_subquery'   => [
            'timing'  => $legacyAcTiming,
            'explain' => $legacyAcExplain,
        ],
        'optimized_has_children'   => $hasChildrenCol ? [
            'timing'  => $optimizedAcTiming,
            'explain' => $optimizedAcExplain,
        ] : null,
        'fulltext_ngram_verdict'   => $acAvg > 50.0
            ? sprintf('AVG %.2f ms (>50ms): LIKE "%%..%%" scan IS a bottleneck; consider adding FULLTEXT(normalized_label, full_path) WITH PARSER ngram.', $acAvg)
            : sprintf('AVG %.2f ms (<=50ms on %d rows): LIKE on normalized_label is fast enough; FULLTEXT ngram is NOT required right now.', $acAvg, $curriculumCount),
    ];

    // -------------------------------------------------------------------------
    // Benchmark 3: GET /api/v1/admin/lernito/shelves
    // -------------------------------------------------------------------------
    $legacyShelfCountSql = 'SELECT COUNT(*) FROM lernito_shelves s WHERE s.is_active = 1 AND (s.name LIKE :q_name OR s.lernito_id LIKE :q_id)';
    $legacyShelfListSql =
        'SELECT s.id, s.lernito_id, s.account, s.name, s.color, s.record_count,
                s.is_active, s.missing_since, s.lernito_created_at, s.lernito_modified_at,
                s.last_synced_at, 0 AS is_assigned
         FROM lernito_shelves s
         WHERE s.is_active = 1 AND (s.name LIKE :q_name OR s.lernito_id LIKE :q_id)
         ORDER BY s.is_active DESC, s.lernito_created_at IS NULL ASC, s.lernito_created_at DESC, s.id DESC
         LIMIT :lim OFFSET :off';

    $shelfLike = '%' . $sampleShelfQ . '%';
    $legacyShelfSearchTiming = measureLoop($iterations, static function () use ($db, $legacyShelfCountSql, $legacyShelfListSql, $shelfLike): int {
        $cStmt = $db->prepare($legacyShelfCountSql);
        $cStmt->execute([':q_name' => $shelfLike, ':q_id' => $shelfLike]);
        $cStmt->fetchColumn();

        $lStmt = $db->prepare($legacyShelfListSql);
        $lStmt->bindValue(':q_name', $shelfLike, PDO::PARAM_STR);
        $lStmt->bindValue(':q_id', $shelfLike, PDO::PARAM_STR);
        $lStmt->bindValue(':lim', 30, PDO::PARAM_INT);
        $lStmt->bindValue(':off', 0, PDO::PARAM_INT);
        $lStmt->execute();
        return count($lStmt->fetchAll(PDO::FETCH_ASSOC));
    });

    $newShelfDefaultSql =
        'SELECT s.id, s.lernito_id, s.account, s.name, s.color, s.record_count,
                s.is_active, s.missing_since, s.lernito_created_at, s.lernito_modified_at,
                s.last_synced_at, 0 AS is_assigned
         FROM lernito_shelves s
         WHERE s.is_active = 1
         ORDER BY s.lernito_created_at DESC, s.id DESC
         LIMIT :lim OFFSET :off';

    $newShelfDefaultExplain = runExplain($db, $newShelfDefaultSql, [':lim' => 31, ':off' => 0]);
    $newShelfDefaultTiming = measureLoop($iterations, static function () use ($db, $newShelfDefaultSql): int {
        $stmt = $db->prepare($newShelfDefaultSql);
        $stmt->bindValue(':lim', 31, PDO::PARAM_INT);
        $stmt->bindValue(':off', 0, PDO::PARAM_INT);
        $stmt->execute();
        return count($stmt->fetchAll(PDO::FETCH_ASSOC));
    });

    $legacyShelfExplain = runExplain($db, $legacyShelfListSql, [
        ':q_name' => $shelfLike,
        ':q_id'   => $shelfLike,
        ':lim'    => 30,
        ':off'    => 0,
    ]);

    $redisShelfTiming = null;
    $redisPayloadBytes = null;
    if ($redisAvailable) {
        $examSessionRepo = new ExamSessionRepository($db);
        // Warm cache once (does not touch any DB table)
        $examSessionRepo->getShelfCatalogFromCache();
        $rawCached = RedisClient::get(ExamSessionRepository::SHELF_CATALOG_REDIS_KEY);
        $redisPayloadBytes = is_string($rawCached) ? strlen($rawCached) : 0;

        $redisShelfTiming = measureLoop($iterations, static function () use ($examSessionRepo, $sampleShelfQ): int {
            $res = $examSessionRepo->listShelves(['q' => $sampleShelfQ, 'active_only' => true], 1, 30);
            return count($res['items']);
        });
    }

    $report['benchmarks']['3_admin_lernito_shelves'] = [
        'sample_query'               => $sampleShelfQ,
        'legacy_count_plus_search'   => [
            'timing'  => $legacyShelfSearchTiming,
            'explain' => $legacyShelfExplain,
        ],
        'optimized_sql_limit_n_plus_1_default_list' => [
            'timing'  => $newShelfDefaultTiming,
            'explain' => $newShelfDefaultExplain,
        ],
        'optimized_redis_compact_catalog_search' => $redisAvailable ? [
            'timing'             => $redisShelfTiming,
            'redis_key'          => ExamSessionRepository::SHELF_CATALOG_REDIS_KEY,
            'payload_bytes'      => $redisPayloadBytes,
            'payload_kb'         => round(((int) $redisPayloadBytes) / 1024, 2),
        ] : null,
    ];

    if ($asJson) {
        fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
        exit(0);
    }

    fwrite(STDOUT, "=== Lernito & Curriculum Performance Benchmark (READ-ONLY) ===\n");
    fwrite(STDOUT, sprintf(
        "Rows: curriculum_nodes=%d | lernito_shelves=%d (active=%d)\n",
        $curriculumCount,
        $shelfCount,
        $activeShelfCount
    ));
    fwrite(STDOUT, sprintf(
        "Schema/Cache: has_children=%s | idx_shelves_active_created=%s | opcache_tree_file=%s (%.1f KB) | redis=%s\n\n",
        $hasChildrenCol ? 'YES' : 'NO',
        $hasShelfCompositeIdx ? 'YES' : 'NO',
        $treeCacheExists ? 'YES' : 'NO',
        $treeCacheExists ? filesize($treeCachePath) / 1024 : 0.0,
        $redisAvailable ? 'CONNECTED' : 'UNAVAILABLE'
    ));

    fwrite(STDOUT, "[1] CurriculumRepository::ensureTreeLoaded()\n");
    fwrite(STDOUT, sprintf("    MySQL full read   : avg=%.2f ms (min=%.2f, max=%.2f, rows=%d)\n",
        $dbTreeTiming['avg_ms'], $dbTreeTiming['min_ms'], $dbTreeTiming['max_ms'], $dbTreeTiming['result_count']));
    if ($phpFileTiming !== null) {
        fwrite(STDOUT, sprintf("    PHP OPcache file  : avg=%.2f ms (min=%.2f, max=%.2f, nodes=%d)\n",
            $phpFileTiming['avg_ms'], $phpFileTiming['min_ms'], $phpFileTiming['max_ms'], $phpFileTiming['result_count']));
    } else {
        fwrite(STDOUT, "    PHP OPcache file  : NOT GENERATED YET (run php scripts/enrich_curriculum_nodes.php)\n");
    }

    fwrite(STDOUT, "\n[2] GET /api/v1/curriculum/autocomplete (q=\"{$sampleCurriculumQ}\")\n");
    fwrite(STDOUT, sprintf("    Legacy (EXISTS)   : avg=%.2f ms (min=%.2f, max=%.2f, hits=%d)\n",
        $legacyAcTiming['avg_ms'], $legacyAcTiming['min_ms'], $legacyAcTiming['max_ms'], $legacyAcTiming['result_count']));
    foreach ($legacyAcExplain as $ex) {
        fwrite(STDOUT, sprintf("      EXPLAIN [%s]: type=%s key=%s rows=%s Extra=%s\n",
            $ex['select_type'] ?? '', $ex['type'] ?? '', $ex['key'] ?? 'NULL', $ex['rows'] ?? '', $ex['Extra'] ?? ''));
    }
    if ($optimizedAcTiming !== null && $optimizedAcExplain !== null) {
        fwrite(STDOUT, sprintf("    New (has_children): avg=%.2f ms (min=%.2f, max=%.2f, hits=%d)\n",
            $optimizedAcTiming['avg_ms'], $optimizedAcTiming['min_ms'], $optimizedAcTiming['max_ms'], $optimizedAcTiming['result_count']));
        foreach ($optimizedAcExplain as $ex) {
            fwrite(STDOUT, sprintf("      EXPLAIN [%s]: type=%s key=%s rows=%s Extra=%s\n",
                $ex['select_type'] ?? '', $ex['type'] ?? '', $ex['key'] ?? 'NULL', $ex['rows'] ?? '', $ex['Extra'] ?? ''));
        }
    }
    fwrite(STDOUT, "    Verdict: {$report['benchmarks']['2_curriculum_autocomplete']['fulltext_ngram_verdict']}\n");

    fwrite(STDOUT, "\n[3] GET /api/v1/admin/lernito/shelves (q=\"{$sampleShelfQ}\")\n");
    fwrite(STDOUT, sprintf("    Legacy (COUNT+SQL): avg=%.2f ms (min=%.2f, max=%.2f, rows=%d)\n",
        $legacyShelfSearchTiming['avg_ms'], $legacyShelfSearchTiming['min_ms'], $legacyShelfSearchTiming['max_ms'], $legacyShelfSearchTiming['result_count']));
    foreach ($legacyShelfExplain as $ex) {
        fwrite(STDOUT, sprintf("      EXPLAIN legacy  : type=%s key=%s rows=%s Extra=%s\n",
            $ex['type'] ?? '', $ex['key'] ?? 'NULL', $ex['rows'] ?? '', $ex['Extra'] ?? ''));
    }
    fwrite(STDOUT, sprintf("    New SQL LIMIT n+1 : avg=%.2f ms (min=%.2f, max=%.2f, rows=%d) [default list]\n",
        $newShelfDefaultTiming['avg_ms'], $newShelfDefaultTiming['min_ms'], $newShelfDefaultTiming['max_ms'], $newShelfDefaultTiming['result_count']));
    foreach ($newShelfDefaultExplain as $ex) {
        fwrite(STDOUT, sprintf("      EXPLAIN new SQL : type=%s key=%s rows=%s Extra=%s\n",
            $ex['type'] ?? '', $ex['key'] ?? 'NULL', $ex['rows'] ?? '', $ex['Extra'] ?? ''));
    }
    if ($redisShelfTiming !== null) {
        fwrite(STDOUT, sprintf("    Redis 5-field cat : avg=%.2f ms (min=%.2f, max=%.2f, rows=%d, payload=%.2f KB)\n",
            $redisShelfTiming['avg_ms'], $redisShelfTiming['min_ms'], $redisShelfTiming['max_ms'],
            $redisShelfTiming['result_count'], ((int) $redisPayloadBytes) / 1024));
    }

    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "Benchmark error: {$e->getMessage()}\n");
    exit(1);
}
