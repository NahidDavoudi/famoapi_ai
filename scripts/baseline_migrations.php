#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * One-time baseline script for manually-applied migrations 023..033
 * (excluding 025_instructors_is_active_and_timestamps.sql, which is missing idx_instructors_is_active).
 *
 * Guarantees:
 * - Verifies EVERY expected table, column, type/expression, and index in information_schema
 *   BEFORE modifying anything.
 * - If ANY check fails, aborts with exit code 1 and inserts ZERO rows.
 * - Safe to re-run (idempotent via INSERT IGNORE).
 * - Never touches 025_instructors_is_active_and_timestamps.sql, 034, 035, or 036.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$rootDir = dirname(__DIR__);
$autoload = $rootDir . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Error: vendor/autoload.php not found.\n");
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

$args = array_slice($argv, 1);
$showHelp = in_array('--help', $args, true) || in_array('-h', $args, true);
$dryRun = in_array('--dry-run', $args, true) || in_array('--check-only', $args, true);

if ($showHelp) {
    $usage = <<<'TEXT'
FAMO One-Time Migration Baseline Script (scripts/baseline_migrations.php)

Verifies actual MySQL schema in information_schema for migrations 023..033
(excluding 025_instructors_is_active_and_timestamps.sql) and records ONLY
fully-verified migrations in the `migrations` table.

Usage:
  php scripts/baseline_migrations.php             Verify schema and record baseline rows
  php scripts/baseline_migrations.php --dry-run   Verify schema and report without writing
  php scripts/baseline_migrations.php --help      Show this help message

TEXT;
    fwrite(STDOUT, $usage);
    exit(0);
}

$pdo = Database::getConnection();
$driver = strtolower((string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
if ($driver !== 'mysql') {
    fwrite(STDERR, "Error: baseline_migrations.php supports MySQL only (got: {$driver}).\n");
    exit(1);
}

$schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($schema === '') {
    fwrite(STDERR, "Error: No active database selected.\n");
    exit(1);
}

$hasTable = static function (string $table) use ($pdo, $schema): bool {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
    );
    $st->execute([$schema, $table]);
    return (int) $st->fetchColumn() > 0;
};

$getColumn = static function (string $table, string $column) use ($pdo, $schema): ?array {
    $st = $pdo->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, EXTRA, GENERATION_EXPRESSION
         FROM information_schema.columns
         WHERE table_schema = ? AND table_name = ? AND column_name = ?'
    );
    $st->execute([$schema, $table, $column]);
    $row = $st->fetch(\PDO::FETCH_ASSOC);
    return $row ?: null;
};

$hasIndex = static function (string $table, string $indexName, ?bool $mustBeUnique = null) use ($pdo, $schema): bool {
    $st = $pdo->prepare(
        'SELECT NON_UNIQUE FROM information_schema.statistics
         WHERE table_schema = ? AND table_name = ? AND index_name = ? LIMIT 1'
    );
    $st->execute([$schema, $table, $indexName]);
    $val = $st->fetchColumn();
    if ($val === false) {
        return false;
    }
    if ($mustBeUnique === true && (int) $val !== 0) {
        return false;
    }
    if ($mustBeUnique === false && (int) $val === 0) {
        return false;
    }
    return true;
};

$requireTables = static function (array &$errs, array $tables) use ($hasTable): void {
    foreach ($tables as $t) {
        if (!$hasTable($t)) {
            $errs[] = "Missing table: {$t}";
        }
    }
};

$requireColumns = static function (array &$errs, string $table, array $columns) use ($getColumn): void {
    foreach ($columns as $c) {
        if ($getColumn($table, $c) === null) {
            $errs[] = "Missing column: {$table}.{$c}";
        }
    }
};

$requireIndex = static function (array &$errs, string $table, string $index, ?bool $unique = null) use ($hasIndex): void {
    if (!$hasIndex($table, $index, $unique)) {
        $kind = $unique === true ? 'unique index' : 'index';
        $errs[] = "Missing {$kind}: {$table}.{$index}";
    }
};

$forbidIndex = static function (array &$errs, string $table, string $index) use ($hasIndex): void {
    if ($hasIndex($table, $index, null)) {
        $errs[] = "Legacy index still present (should be dropped): {$table}.{$index}";
    }
};

/** @var array<string, callable(): array<int, string>> $checks */
$checks = [
    '023_internal_manager_and_classroom_identity.sql' => static function () use ($getColumn, $requireColumns, $requireIndex, $forbidIndex): array {
        $errs = [];
        $roleCol = $getColumn('users', 'role');
        if ($roleCol === null) {
            $errs[] = 'Missing column: users.role';
        } elseif (!str_contains((string) $roleCol['COLUMN_TYPE'], "'internal_manager'")) {
            $errs[] = "users.role ENUM missing 'internal_manager' (got: {$roleCol['COLUMN_TYPE']})";
        }

        $requireColumns($errs, 'instructors', ['phone']);
        $requireIndex($errs, 'instructors', 'idx_instructors_phone', false);

        $forbidIndex($errs, 'tutoring_classrooms', 'uq_classroom_instructor');
        $requireIndex($errs, 'tutoring_classrooms', 'idx_classroom_instructor', false);

        $forbidIndex($errs, 'tutoring_sessions', 'uq_sess_one_open_per_student');
        if ($getColumn('tutoring_sessions', 'open_student_key') !== null) {
            $errs[] = 'Legacy column still present (should be dropped): tutoring_sessions.open_student_key';
        }
        $openKey = $getColumn('tutoring_sessions', 'open_student_classroom_key');
        if ($openKey === null) {
            $errs[] = 'Missing column: tutoring_sessions.open_student_classroom_key';
        } elseif (!str_contains(strtoupper((string) $openKey['EXTRA']), 'GENERATED')) {
            $errs[] = 'tutoring_sessions.open_student_classroom_key is not a GENERATED column';
        }
        $requireIndex($errs, 'tutoring_sessions', 'uq_sess_one_open_per_student_classroom', true);

        return $errs;
    },

    '024_daily_sessions_and_referrals.sql' => static function () use ($requireTables, $requireColumns, $requireIndex): array {
        $errs = [];
        $requireTables($errs, [
            'session_templates',
            'template_students',
            'template_classrooms',
            'daily_sessions',
            'daily_session_students',
            'daily_session_classrooms',
            'remedial_referrals',
            'teacher_checkins',
        ]);
        $requireIndex($errs, 'daily_sessions', 'uq_daily_sessions_date', true);
        $requireColumns($errs, 'remedial_referrals', ['active_referral_key']);
        $requireIndex($errs, 'remedial_referrals', 'uq_active_referral', true);
        $requireIndex($errs, 'teacher_checkins', 'uq_teacher_checkin_session_instructor', true);
        return $errs;
    },

    '025_electronic_answer_sheets.sql' => static function () use ($getColumn, $requireTables, $requireColumns, $requireIndex): array {
        $errs = [];
        $requireTables($errs, ['exam_answer_sheets']);
        $requireColumns($errs, 'exam_answer_sheets', [
            'exam_session_id',
            'student_id',
            'raw_answers_json',
            'answer_key_snapshot_json',
            'grading_json',
            'warnings_json',
            'question_count',
            'correct_count',
            'wrong_count',
            'blank_count',
            'no_key_count',
            'status',
        ]);
        $requireIndex($errs, 'exam_answer_sheets', 'uq_exam_answer_sheets_session', true);
        $requireIndex($errs, 'exam_answer_sheets', 'idx_exam_answer_sheets_student', false);

        $srcCol = $getColumn('exam_results', 'result_source');
        if ($srcCol === null) {
            $errs[] = 'Missing column: exam_results.result_source';
        } else {
            $ct = (string) $srcCol['COLUMN_TYPE'];
            if (!str_contains($ct, "'manual'") || !str_contains($ct, "'electronic'")) {
                $errs[] = "exam_results.result_source ENUM unexpected (got: {$ct})";
            }
        }
        return $errs;
    },

    '026_lernito_shelf_content.sql' => static function () use ($requireTables, $requireColumns): array {
        $errs = [];
        $requireTables($errs, ['lernito_shelf_content']);
        $requireColumns($errs, 'lernito_shelf_content', [
            'shelf_id',
            'records_hash',
            'questions_ready_at',
            'answers_synced_at',
            'question_count',
            'answer_key_count',
            'missing_question_count',
            'last_error',
        ]);
        return $errs;
    },

    '027_answer_sheet_excluded_units.sql' => static function () use ($requireColumns): array {
        $errs = [];
        $requireColumns($errs, 'exam_answer_sheets', ['excluded_units_json']);
        return $errs;
    },

    '028_exam_percentage_negative_marking.sql' => static function () use ($getColumn): array {
        $errs = [];
        $pctCol = $getColumn('exam_results', 'percentage');
        if ($pctCol === null) {
            $errs[] = 'Missing column: exam_results.percentage';
            return $errs;
        }
        $extra = strtoupper((string) $pctCol['EXTRA']);
        $expr = strtolower((string) $pctCol['GENERATION_EXPRESSION']);
        if (!str_contains($extra, 'STORED GENERATED')) {
            $errs[] = "exam_results.percentage is not STORED GENERATED (EXTRA: {$pctCol['EXTRA']})";
        }
        if (!str_contains($expr, '* 3') || !str_contains($expr, 'wrong')) {
            $errs[] = "exam_results.percentage does not use Konkur negative marking formula (expr: {$pctCol['GENERATION_EXPRESSION']})";
        }
        return $errs;
    },

    '029_exam_events_and_bin.sql' => static function () use ($requireTables, $requireColumns, $requireIndex): array {
        $errs = [];
        $requireTables($errs, ['exam_events', 'exam_event_students', 'exam_bin_records']);
        $requireColumns($errs, 'exam_sessions', ['exam_event_id']);
        $requireIndex($errs, 'exam_sessions', 'idx_exam_sessions_event', false);
        $requireColumns($errs, 'exam_results', ['exam_event_id']);
        $requireIndex($errs, 'exam_results', 'idx_exam_results_event', false);
        return $errs;
    },

    '030_lernito_shelf_artifacts.sql' => static function () use ($requireTables, $requireColumns, $requireIndex): array {
        $errs = [];
        $requireTables($errs, ['lernito_shelf_artifacts']);
        $requireColumns($errs, 'lernito_shelf_artifacts', [
            'shelf_id',
            'artifact_id',
            'artifact_type',
            'records_hash',
            'generated_by_user_id',
            'generated_at',
            'is_active',
        ]);
        $requireIndex($errs, 'lernito_shelf_artifacts', 'uq_lernito_shelf_artifact_id', true);
        $requireIndex($errs, 'lernito_shelf_artifacts', 'idx_lernito_shelf_artifact_active', false);
        return $errs;
    },

    '031_lernito_shelf_effective_count.sql' => static function () use ($requireColumns): array {
        $errs = [];
        $requireColumns($errs, 'lernito_shelf_content', ['effective_question_count']);
        return $errs;
    },

    '032_remedial_referral_topics.sql' => static function () use ($requireTables, $requireColumns, $requireIndex): array {
        $errs = [];
        $requireTables($errs, ['remedial_referral_topics']);
        $requireColumns($errs, 'remedial_referral_topics', [
            'referral_id',
            'curriculum_node_id',
            'topic_label_snapshot',
            'wrong_count_snapshot',
            'blank_count_snapshot',
            'is_unmapped',
            'source_exam_session_id',
            'updated_by_user_id',
        ]);
        $requireIndex($errs, 'remedial_referral_topics', 'uq_rrt_referral_node', true);
        return $errs;
    },

    '033_daily_session_attendance_and_exam.sql' => static function () use ($requireColumns, $requireIndex): array {
        $errs = [];
        $requireColumns($errs, 'daily_session_students', [
            'attendance_status',
            'absent_at',
            'absent_by',
            'exam_started_at',
            'exam_started_by',
            'exam_ended_at',
            'exam_ended_by',
        ]);
        $requireIndex($errs, 'daily_session_students', 'idx_dss_session_attendance', false);
        $requireIndex($errs, 'daily_session_students', 'idx_dss_absent_by', false);
        $requireIndex($errs, 'daily_session_students', 'idx_dss_exam_started_by', false);
        $requireIndex($errs, 'daily_session_students', 'idx_dss_exam_ended_by', false);
        return $errs;
    },
];

fwrite(STDOUT, "Database: {$schema}\n");
fwrite(STDOUT, "Mode: " . ($dryRun ? "DRY-RUN (no writes)" : "APPLY") . "\n\n");

// Confirm every checked migration file actually exists on disk
$failures = [];
foreach ($checks as $migration => $checker) {
    $filePath = $rootDir . '/database/migrations/' . $migration;
    if (!is_file($filePath)) {
        $failures[$migration] = ["Migration file missing on disk: {$filePath}"];
        fwrite(STDOUT, "[FAIL] {$migration}\n       - Migration file missing on disk\n");
        continue;
    }
    $errs = $checker();
    if ($errs !== []) {
        $failures[$migration] = $errs;
        fwrite(STDOUT, "[FAIL] {$migration}\n");
        foreach ($errs as $err) {
            fwrite(STDOUT, "       - {$err}\n");
        }
    } else {
        fwrite(STDOUT, "[OK]   {$migration}\n");
    }
}

if ($failures !== []) {
    fwrite(STDERR, "\nABORTED: " . count($failures) . " migration(s) failed full schema verification. NO rows were inserted.\n");
    exit(1);
}

// Verify migrations table exists before reading/writing
if (!$hasTable('migrations')) {
    fwrite(STDERR, "\nABORTED: `migrations` table does not exist in database `{$schema}`.\n");
    exit(1);
}

$existing = $pdo->query('SELECT migration FROM migrations')->fetchAll(\PDO::FETCH_COLUMN) ?: [];
$toInsert = [];
$alreadyRecorded = [];
foreach (array_keys($checks) as $migration) {
    if (in_array($migration, $existing, true)) {
        $alreadyRecorded[] = $migration;
    } else {
        $toInsert[] = $migration;
    }
}

fwrite(STDOUT, "\nVerified: " . count($checks) . " | Already recorded: " . count($alreadyRecorded) . " | To record: " . count($toInsert) . "\n");

if ($dryRun) {
    if ($toInsert !== []) {
        fwrite(STDOUT, "Would record (dry-run):\n");
        foreach ($toInsert as $m) {
            fwrite(STDOUT, "  + {$m}\n");
        }
    } else {
        fwrite(STDOUT, "Nothing to record (baseline already complete).\n");
    }
    exit(0);
}

if ($toInsert === []) {
    fwrite(STDOUT, "Nothing to record (baseline already complete — idempotent no-op).\n");
    exit(0);
}

$pdo->beginTransaction();
try {
    $ins = $pdo->prepare('INSERT IGNORE INTO migrations (migration, executed_at) VALUES (?, CURRENT_TIMESTAMP)');
    $insertedCount = 0;
    foreach ($toInsert as $m) {
        $ins->execute([$m]);
        if ($ins->rowCount() > 0) {
            $insertedCount++;
            fwrite(STDOUT, "  [RECORDED] {$m}\n");
        }
    }
    $pdo->commit();
    fwrite(STDOUT, "\nBaseline complete. Newly recorded: {$insertedCount} migration(s).\n");
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Baseline insert failed (rolled back): {$e->getMessage()}\n");
    exit(1);
}
