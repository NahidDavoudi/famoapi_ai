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
use App\Modules\Curriculum\SubjectEquivalenceAnalyzer;

$args = array_slice($argv, 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    $usage = <<<'TEXT'
Curriculum Subject Equivalences Dry-Run Analyzer (READ-ONLY)

Inspects `curriculum_nodes` (without modifying any table or populating `curriculum_subject_equivalences`)
and emits a CSV of all cross-branch pairs of lessons with identical normalized name + grade,
along with chapter Jaccard, subtopic Jaccard, statistical decision (merge >= 0.8, review 0.6..0.8, skip < 0.6),
and unmatched chapters on each side.

Usage:
  php scripts/analyze_subject_equivalences.php                          Write CSV to STDOUT
  php scripts/analyze_subject_equivalences.php --out=report.csv         Write CSV to file
  php scripts/analyze_subject_equivalences.php --bom --out=report.csv   Include UTF-8 BOM for Excel
  php scripts/analyze_subject_equivalences.php --help                   Show this help message

TEXT;
    fwrite(STDOUT, $usage);
    exit(0);
}

$outFile = null;
$includeBom = in_array('--bom', $args, true);

foreach ($args as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $outFile = trim(substr($arg, 6));
    }
}

try {
    $db = Database::getConnection();

    // Strictly READ-ONLY query on curriculum_nodes; never writes to any table
    $stmt = $db->query(
        'SELECT id, parent_id, label, level, sort_order
         FROM curriculum_nodes
         ORDER BY level ASC, sort_order ASC, id ASC'
    );
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $pairs = SubjectEquivalenceAnalyzer::analyze($rows);
    $csv = SubjectEquivalenceAnalyzer::toCsv($pairs, $includeBom);

    $counts = ['merge' => 0, 'review' => 0, 'skip' => 0];
    foreach ($pairs as $p) {
        $d = $p['suggested_decision'];
        if (isset($counts[$d])) {
            $counts[$d]++;
        }
    }

    if ($outFile !== null && $outFile !== '') {
        $dir = dirname($outFile);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (file_put_contents($outFile, $csv) === false) {
            fwrite(STDERR, "Error: Unable to write CSV to {$outFile}\n");
            exit(1);
        }
        fwrite(
            STDERR,
            sprintf(
                "Dry-run complete (READ-ONLY). Analyzed %d nodes -> %d cross-branch pairs (merge=%d, review=%d, skip=%d).\nCSV saved to: %s\n",
                count($rows),
                count($pairs),
                $counts['merge'],
                $counts['review'],
                $counts['skip'],
                $outFile
            )
        );
        exit(0);
    }

    fwrite(STDOUT, $csv);
    fwrite(
        STDERR,
        sprintf(
            "Dry-run summary (READ-ONLY): nodes=%d | pairs=%d | merge=%d | review=%d | skip=%d\n",
            count($rows),
            count($pairs),
            $counts['merge'],
            $counts['review'],
            $counts['skip']
        )
    );
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "Analyzer error: {$e->getMessage()}\n");
    exit(1);
}
