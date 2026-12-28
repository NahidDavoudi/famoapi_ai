<?php

declare(strict_types=1);

/**
 * Backfill canonical display names for existing assigned Lernito shelves and
 * sync `exam_sessions.shelf_name_snapshot` rows that still hold raw Lernito titles.
 *
 * Format: "<student_name> - YYYY/MM/DD" (Asia/Tehran via IranDay::jalali()).
 *
 * Usage:
 *   php scripts/backfill_assigned_shelf_names.php --dry-run   (default)
 *   php scripts/backfill_assigned_shelf_names.php --apply
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Modules\Exams\ExamSessionRepository;
use App\Modules\Lernito\ShelfDisplayNameHelper;

$apply = in_array('--apply', $argv, true);
$mode = $apply ? 'APPLY' : 'DRY-RUN';

echo "=== Backfill Assigned Shelf Canonical Names ({$mode}) ===\n";

$db = Database::getConnection();
$driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));

$hasDisplayName = false;
if ($driver === 'sqlite') {
    $stmt = $db->query('PRAGMA table_info(lernito_shelves)');
    foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $col) {
        if (($col['name'] ?? '') === 'display_name') {
            $hasDisplayName = true;
            break;
        }
    }
} else {
    $stmt = $db->query("SHOW COLUMNS FROM lernito_shelves LIKE 'display_name'");
    $hasDisplayName = $stmt !== false && $stmt->fetch() !== false;
}

if (!$hasDisplayName) {
    echo "WARNING: lernito_shelves.display_name column does not exist yet (run migration 039 first).\n";
    exit(1);
}

$stmt = $db->query(
    'SELECT ss.shelf_id, ss.student_id, ss.assigned_at,
            st.name AS student_name,
            s.name AS raw_name, s.display_name
     FROM student_shelves ss
     INNER JOIN students st ON st.id = ss.student_id
     INNER JOIN lernito_shelves s ON s.id = ss.shelf_id
     ORDER BY ss.shelf_id ASC, ss.assigned_at ASC, ss.id ASC'
);
$assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);

$byShelf = [];
foreach ($assignments as $row) {
    $sid = (int) $row['shelf_id'];
    $byShelf[$sid][] = $row;
}

$shelfUpdates = 0;
$sessionUpdates = 0;
$skippedCustom = 0;
$sharedShelves = 0;

$updShelf = $db->prepare('UPDATE lernito_shelves SET display_name = :display_name WHERE id = :id');
$updSession = $db->prepare(
    'UPDATE exam_sessions
     SET shelf_name_snapshot = :new_name
     WHERE shelf_id = :shelf_id
       AND student_id = :student_id
       AND shelf_name_snapshot = :old_name'
);

foreach ($byShelf as $shelfId => $rows) {
    $rawName = trim((string) ($rows[0]['raw_name'] ?? ''));
    $currentDisplay = trim((string) ($rows[0]['display_name'] ?? ''));
    $count = count($rows);

    if ($count > 1) {
        $sharedShelves++;
        echo "[SHARED] Shelf #{$shelfId} ({$rawName}) linked to {$count} students — keeping shelf display_name untouched, syncing per-student exam_sessions only.\n";
    } else {
        $only = $rows[0];
        $canonical = ShelfDisplayNameHelper::formatForAssignment(
            (string) ($only['student_name'] ?? ''),
            isset($only['assigned_at']) ? (string) $only['assigned_at'] : null
        );
        if ($canonical !== '' && ($currentDisplay === '' || $currentDisplay === $rawName)) {
            echo "[SHELF] #{$shelfId}: \"{$rawName}\" -> \"{$canonical}\"\n";
            if ($apply) {
                $updShelf->execute([
                    ':display_name' => $canonical,
                    ':id'           => $shelfId,
                ]);
            }
            $shelfUpdates++;
        } elseif ($currentDisplay !== '' && $currentDisplay !== $rawName) {
            $skippedCustom++;
        }
    }

    foreach ($rows as $row) {
        $studentId = (int) $row['student_id'];
        $canonical = ShelfDisplayNameHelper::formatForAssignment(
            (string) ($row['student_name'] ?? ''),
            isset($row['assigned_at']) ? (string) $row['assigned_at'] : null
        );
        $targetSnapshot = ($count === 1 && $currentDisplay !== '' && $currentDisplay !== $rawName)
            ? $currentDisplay
            : $canonical;

        if ($rawName === '' || $targetSnapshot === '' || $targetSnapshot === $rawName) {
            continue;
        }

        if ($apply) {
            $updSession->execute([
                ':new_name'   => $targetSnapshot,
                ':shelf_id'   => $shelfId,
                ':student_id' => $studentId,
                ':old_name'   => $rawName,
            ]);
            $affected = $updSession->rowCount();
        } else {
            $check = $db->prepare(
                'SELECT COUNT(*) FROM exam_sessions
                 WHERE shelf_id = :shelf_id AND student_id = :student_id AND shelf_name_snapshot = :old_name'
            );
            $check->execute([
                ':shelf_id'   => $shelfId,
                ':student_id' => $studentId,
                ':old_name'   => $rawName,
            ]);
            $affected = (int) $check->fetchColumn();
        }

        if ($affected > 0) {
            echo "  [SESSION] shelf #{$shelfId} student #{$studentId}: {$affected} row(s) -> \"{$targetSnapshot}\"\n";
            $sessionUpdates += $affected;
        }
    }
}

if ($apply && $shelfUpdates > 0) {
    ExamSessionRepository::invalidateShelfCatalogCache();
}

echo "\nSummary ({$mode}):\n";
echo "  Assigned shelves scanned : " . count($byShelf) . "\n";
echo "  Shared shelves (2+ st.)  : {$sharedShelves}\n";
echo "  Custom display_name kept : {$skippedCustom}\n";
echo "  Shelf names updated      : {$shelfUpdates}\n";
echo "  Session snapshots synced : {$sessionUpdates}\n";

if (!$apply) {
    echo "\nRun with --apply to persist these changes.\n";
}
