<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\Database;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Stores metadata for immutable PDF artifacts produced by the private Node
 * shelf service. The artifact ID is opaque; the Node filename is never exposed
 * to student-facing API responses.
 */
final class LernitoShelfArtifactRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Register a generated question PDF and make it the active version for the
     * shelf. Previous versions remain stored for audit/rollback.
     */
    public function registerQuestionPdf(
        string $lernitoShelfId,
        string $artifactId,
        string $recordsHash,
        ?int $generatedByUserId,
        ?string $generatedAt = null,
        ?string $account = null
    ): array {
        $account = $account !== null ? strtolower(trim($account)) : null;
        $sql = 'SELECT id, lernito_id, account, records_hash, is_active
                FROM lernito_shelves WHERE lernito_id = :lernito_id';
        $params = [':lernito_id' => $lernitoShelfId];
        if ($account !== null && $account !== '') {
            $sql .= ' AND account = :account';
            $params[':account'] = $account;
        }
        $sql .= ' LIMIT 1';
        $shelfStmt = $this->db->prepare($sql);
        $shelfStmt->execute($params);
        $shelf = $shelfStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($shelf)) {
            throw new RuntimeException('شلف متناظر با شناسه Lernito پیدا نشد.');
        }
        if ((int) $shelf['is_active'] !== 1) {
            throw new RuntimeException('ثبت PDF برای شلف غیرفعال مجاز نیست.');
        }

        $localHash = trim((string) ($shelf['records_hash'] ?? ''));
        if ($localHash === '' || !hash_equals($localHash, $recordsHash)) {
            throw new RuntimeException('نسخه شلف با داده ثبت‌شده در پنل هم‌خوانی ندارد؛ همگام‌سازی کنید و دوباره PDF بسازید.');
        }

        $generatedAt = $generatedAt !== null && trim($generatedAt) !== ''
            ? gmdate('Y-m-d H:i:s', strtotime($generatedAt) ?: time())
            : gmdate('Y-m-d H:i:s');

        $startedTx = !$this->db->inTransaction();
        if ($startedTx) {
            $this->db->beginTransaction();
        }

        try {
            $this->db->prepare(
                "UPDATE lernito_shelf_artifacts
                 SET is_active = 0
                 WHERE shelf_id = :shelf_id AND artifact_type = 'question_pdf' AND is_active = 1"
            )->execute([':shelf_id' => (int) $shelf['id']]);

            $existingStmt = $this->db->prepare(
                'SELECT id, shelf_id FROM lernito_shelf_artifacts WHERE artifact_id = :artifact_id LIMIT 1'
            );
            $existingStmt->execute([':artifact_id' => $artifactId]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

            if (is_array($existing)) {
                if ((int) $existing['shelf_id'] !== (int) $shelf['id']) {
                    throw new RuntimeException('شناسه artifact قبلاً به شلف دیگری متصل شده است.');
                }
                $stmt = $this->db->prepare(
                    'UPDATE lernito_shelf_artifacts
                     SET records_hash = :records_hash,
                         generated_by_user_id = :generated_by,
                         generated_at = :generated_at,
                         is_active = 1
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':records_hash' => $recordsHash,
                    ':generated_by' => $generatedByUserId,
                    ':generated_at' => $generatedAt,
                    ':id' => (int) $existing['id'],
                ]);
            } else {
                $stmt = $this->db->prepare(
                    "INSERT INTO lernito_shelf_artifacts
                        (shelf_id, artifact_id, artifact_type, records_hash, generated_by_user_id, generated_at, is_active)
                     VALUES
                        (:shelf_id, :artifact_id, 'question_pdf', :records_hash, :generated_by, :generated_at, 1)"
                );
                $stmt->execute([
                    ':shelf_id' => (int) $shelf['id'],
                    ':artifact_id' => $artifactId,
                    ':records_hash' => $recordsHash,
                    ':generated_by' => $generatedByUserId,
                    ':generated_at' => $generatedAt,
                ]);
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

        return [
            'shelf_id' => (int) $shelf['id'],
            'lernito_id' => (string) $shelf['lernito_id'],
            'account' => (string) $shelf['account'],
            'artifact_id' => $artifactId,
            'records_hash' => $recordsHash,
            'generated_at' => $generatedAt,
        ];
    }

    /**
     * Find the active, still-current question PDF for one local shelf.
     *
     * @return ?array{artifact_id: string, generated_at: string}
     */
    public function findCurrentQuestionPdf(int $shelfId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT a.artifact_id, a.generated_at
             FROM lernito_shelf_artifacts a
             INNER JOIN lernito_shelves s ON s.id = a.shelf_id
             WHERE a.shelf_id = :shelf_id
               AND a.artifact_type = 'question_pdf'
               AND a.is_active = 1
               AND s.is_active = 1
               AND s.records_hash IS NOT NULL
               AND a.records_hash = s.records_hash
             ORDER BY a.generated_at DESC, a.id DESC
             LIMIT 1"
        );
        $stmt->execute([':shelf_id' => $shelfId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'artifact_id' => (string) $row['artifact_id'],
            'generated_at' => (string) $row['generated_at'],
        ];
    }

    public function hasCurrentQuestionPdf(int $shelfId): bool
    {
        return $this->findCurrentQuestionPdf($shelfId) !== null;
    }
}
