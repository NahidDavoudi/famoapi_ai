<?php

declare(strict_types=1);

/**
 * Offline idempotent backfill for Migration 047 Lernito analytics metadata.
 *
 * Parses existing `lernito_questions.raw_json` rows using QuestionNormalizer
 * (ZERO requests to Lernito API) and populates:
 *   - lernito_questions: difficulty (multipart fallback only if null),
 *     primary_ref_kind, primary_ref_type, primary_ref_year,
 *     is_buggy, has_bug_report, num_of_expand, exam_score
 *   - lernito_question_parts: difficulty, subject1, subject2, branch_string
 *
 * Does NOT touch question_html, choices_json, answer_key_json, answer_html,
 * or last_synced_at.
 *
 * Usage:
 *   php scripts/backfill_lernito_metadata.php --dry-run            (default)
 *   php scripts/backfill_lernito_metadata.php --apply --batch=200
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Modules\Lernito\QuestionNormalizer;

$apply = in_array('--apply', $argv, true);
$batchSize = 200;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--batch=')) {
        $parsed = (int) substr($arg, strlen('--batch='));
        if ($parsed >= 1 && $parsed <= 1000) {
            $batchSize = $parsed;
        }
    }
}

$mode = $apply ? 'APPLY' : 'DRY-RUN';
echo "=== Backfill Lernito Analytics Metadata ({$mode}, batch={$batchSize}) ===\n";

$db = Database::getConnection();
$driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));

$tableColumns = static function (PDO $pdo, string $driverName, string $table): array {
    $cols = [];
    if ($driverName === 'sqlite') {
        $stmt = $pdo->query("PRAGMA table_info({$table})");
        foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $col) {
            if (isset($col['name'])) {
                $cols[(string) $col['name']] = true;
            }
        }
    } else {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $col) {
            if (isset($col['Field'])) {
                $cols[(string) $col['Field']] = true;
            }
        }
    }
    return $cols;
};

$qCols = $tableColumns($db, $driver, 'lernito_questions');
$pCols = $tableColumns($db, $driver, 'lernito_question_parts');

$requiredQCols = ['primary_ref_kind', 'primary_ref_type', 'primary_ref_year', 'is_buggy', 'has_bug_report', 'num_of_expand', 'exam_score'];
$requiredPCols = ['difficulty', 'subject1', 'subject2', 'branch_string'];

$missingQ = array_values(array_filter($requiredQCols, static fn (string $c): bool => !isset($qCols[$c])));
$missingP = array_values(array_filter($requiredPCols, static fn (string $c): bool => !isset($pCols[$c])));

if ($missingQ !== [] || $missingP !== []) {
    echo 'ERROR: Missing columns from migration 047. ';
    if ($missingQ !== []) {
        echo 'lernito_questions=[' . implode(', ', $missingQ) . '] ';
    }
    if ($missingP !== []) {
        echo 'lernito_question_parts=[' . implode(', ', $missingP) . ']';
    }
    echo "\nRun migration 047_lernito_analytics_metadata.sql first.\n";
    exit(1);
}

$stats = [
    'total'                      => 0,
    'json_errors'                => 0,
    'with_difficulty'            => 0,
    'difficulty_easy_0_1'        => 0,
    'difficulty_medium_2'        => 0,
    'difficulty_hard_3_4'        => 0,
    'multipart_mixed_difficulty' => 0,
    'parts_total'                => 0,
    'parts_with_difficulty'      => 0,
    'with_ref_type'              => 0,
    'with_ref_year'              => 0,
    'is_buggy'                   => 0,
    'has_bug_report'             => 0,
    'with_num_of_expand'         => 0,
    'with_exam_score'            => 0,
    'parts_with_subject1'        => 0,
    'parts_with_subject2'        => 0,
    'parts_with_branch_string'   => 0,
    'questions_updated'          => 0,
    'parts_updated'              => 0,
];

$selectStmt = $db->prepare(
    'SELECT id, difficulty, raw_json
       FROM lernito_questions
      WHERE id > :last_id
      ORDER BY id ASC
      LIMIT :limit'
);

$updateQStmt = $db->prepare(
    'UPDATE lernito_questions
        SET difficulty = COALESCE(difficulty, :difficulty),
            primary_ref_kind = :primary_ref_kind,
            primary_ref_type = :primary_ref_type,
            primary_ref_year = :primary_ref_year,
            is_buggy = :is_buggy,
            has_bug_report = :has_bug_report,
            num_of_expand = :num_of_expand,
            exam_score = :exam_score
      WHERE id = :id'
);

$updatePStmt = $db->prepare(
    'UPDATE lernito_question_parts
        SET difficulty = :difficulty,
            subject1 = :subject1,
            subject2 = :subject2,
            branch_string = :branch_string
      WHERE question_id = :question_id
        AND part_index = :part_index'
);

$lastId = 0;

while (true) {
    $selectStmt->bindValue(':last_id', $lastId, PDO::PARAM_INT);
    $selectStmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);
    $selectStmt->execute();
    $rows = $selectStmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        break;
    }

    if ($apply) {
        $db->beginTransaction();
    }

    try {
        foreach ($rows as $row) {
            $qid = (int) $row['id'];
            $lastId = $qid;
            $stats['total']++;

            $rawJson = $row['raw_json'] ?? null;
            if (!is_string($rawJson) || $rawJson === '') {
                $stats['json_errors']++;
                continue;
            }

            $doc = json_decode($rawJson, true);
            if (!is_array($doc)) {
                $stats['json_errors']++;
                continue;
            }

            $meta = QuestionNormalizer::extractAnalyticsMetadata($doc);
            $qMeta = $meta['question'];
            $partsMeta = $meta['parts'];

            if ($qMeta['difficulty'] !== null) {
                $stats['with_difficulty']++;
                $d = (int) $qMeta['difficulty'];
                if ($d <= 1) {
                    $stats['difficulty_easy_0_1']++;
                } elseif ($d === 2) {
                    $stats['difficulty_medium_2']++;
                } elseif ($d <= 4) {
                    $stats['difficulty_hard_3_4']++;
                }
            }
            if ($qMeta['primary_ref_type'] !== null) {
                $stats['with_ref_type']++;
            }
            if ($qMeta['primary_ref_year'] !== null) {
                $stats['with_ref_year']++;
            }
            if ((int) $qMeta['is_buggy'] === 1) {
                $stats['is_buggy']++;
            }
            if ((int) $qMeta['has_bug_report'] === 1) {
                $stats['has_bug_report']++;
            }
            if ($qMeta['num_of_expand'] !== null) {
                $stats['with_num_of_expand']++;
            }
            if ($qMeta['exam_score'] !== null) {
                $stats['with_exam_score']++;
            }

            $distinctPartDiffs = [];
            foreach ($partsMeta as $pMeta) {
                $stats['parts_total']++;
                if ($pMeta['difficulty'] !== null) {
                    $stats['parts_with_difficulty']++;
                    $distinctPartDiffs[(int) $pMeta['difficulty']] = true;
                }
                if ($pMeta['subject1'] !== null) {
                    $stats['parts_with_subject1']++;
                }
                if ($pMeta['subject2'] !== null) {
                    $stats['parts_with_subject2']++;
                }
                if ($pMeta['branch_string'] !== null) {
                    $stats['parts_with_branch_string']++;
                }
            }
            if (count($distinctPartDiffs) > 1) {
                $stats['multipart_mixed_difficulty']++;
            }

            if ($apply) {
                $updateQStmt->execute([
                    ':difficulty'       => $qMeta['difficulty'],
                    ':primary_ref_kind' => $qMeta['primary_ref_kind'],
                    ':primary_ref_type' => $qMeta['primary_ref_type'],
                    ':primary_ref_year' => $qMeta['primary_ref_year'],
                    ':is_buggy'         => (int) $qMeta['is_buggy'],
                    ':has_bug_report'   => (int) $qMeta['has_bug_report'],
                    ':num_of_expand'    => $qMeta['num_of_expand'],
                    ':exam_score'       => $qMeta['exam_score'],
                    ':id'               => $qid,
                ]);
                $stats['questions_updated'] += $updateQStmt->rowCount();

                foreach ($partsMeta as $pMeta) {
                    $updatePStmt->execute([
                        ':difficulty'    => $pMeta['difficulty'],
                        ':subject1'      => $pMeta['subject1'],
                        ':subject2'      => $pMeta['subject2'],
                        ':branch_string' => $pMeta['branch_string'],
                        ':question_id'   => $qid,
                        ':part_index'    => (int) $pMeta['part_index'],
                    ]);
                    $stats['parts_updated'] += $updatePStmt->rowCount();
                }
            }
        }

        if ($apply) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($apply && $db->inTransaction()) {
            $db->rollBack();
        }
        fwrite(STDERR, "ERROR in batch ending at id={$lastId}: {$e->getMessage()}\n");
        exit(1);
    }

    if ($stats['total'] % 2000 === 0) {
        echo "  processed {$stats['total']} questions...\n";
    }
}

echo "\n=== Summary ({$mode}) ===\n";
foreach ($stats as $key => $value) {
    echo sprintf("  %-28s : %d\n", $key, $value);
}

if (!$apply) {
    echo "\nDry-run only. Re-run with --apply to persist changes.\n";
}
