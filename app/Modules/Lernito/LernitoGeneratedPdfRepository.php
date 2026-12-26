<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\Database;
use PDO;
use Throwable;

/**
 * Persistence for generated shelf PDFs/ZIPs history (`lernito_generated_pdfs`)
 * and local clean Persian shelf display names (`lernito_shelves.display_name`).
 */
final class LernitoGeneratedPdfRepository
{
    private PDO $db;
    private ?bool $hasTableCache = null;
    private ?bool $hasDisplayNameColCache = null;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    public function hasDisplayNameColumn(): bool
    {
        if ($this->hasDisplayNameColCache !== null) {
            return $this->hasDisplayNameColCache;
        }
        try {
            $driver = strtolower((string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $this->db->query('PRAGMA table_info(lernito_shelves)');
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($cols as $c) {
                    if (($c['name'] ?? '') === 'display_name') {
                        return $this->hasDisplayNameColCache = true;
                    }
                }
                return $this->hasDisplayNameColCache = false;
            }
            $stmt = $this->db->query("SHOW COLUMNS FROM lernito_shelves LIKE 'display_name'");
            return $this->hasDisplayNameColCache = ($stmt && $stmt->fetch() !== false);
        } catch (Throwable) {
            return $this->hasDisplayNameColCache = false;
        }
    }

    public function hasTable(): bool
    {
        if ($this->hasTableCache !== null) {
            return $this->hasTableCache;
        }
        try {
            $this->db->query('SELECT 1 FROM lernito_generated_pdfs LIMIT 1');
            return $this->hasTableCache = true;
        } catch (Throwable) {
            return $this->hasTableCache = false;
        }
    }

    public function updateShelfDisplayName(int $shelfId, ?string $displayName): bool
    {
        if (!$this->hasDisplayNameColumn()) {
            return false;
        }
        $clean = $displayName !== null ? trim($displayName) : '';
        $value = $clean !== '' ? mb_substr($clean, 0, 255, 'UTF-8') : null;
        $stmt = $this->db->prepare('UPDATE lernito_shelves SET display_name = :display_name WHERE id = :id');
        return $stmt->execute([
            ':display_name' => $value,
            ':id'           => $shelfId,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function upsert(array $row): void
    {
        if (!$this->hasTable()) {
            return;
        }
        $artifactId = (string) ($row['artifact_id'] ?? '');
        if ($artifactId === '') {
            return;
        }

        $linkedJson = null;
        if (isset($row['linked_students']) && is_array($row['linked_students'])) {
            $encoded = json_encode(array_values($row['linked_students']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $linkedJson = $encoded !== false ? $encoded : null;
        }

        $generatedAt = !empty($row['generated_at'])
            ? gmdate('Y-m-d H:i:s', strtotime((string) $row['generated_at']) ?: time())
            : gmdate('Y-m-d H:i:s');

        $existing = $this->findByArtifactId($artifactId);
        if ($existing !== null) {
            $stmt = $this->db->prepare(
                'UPDATE lernito_generated_pdfs
                 SET published_to_students = :published,
                     linked_students_json = :linked_json,
                     display_title = COALESCE(:display_title, display_title),
                     duration_label = COALESCE(:duration_label, duration_label),
                     exam_date_label = COALESCE(:exam_date_label, exam_date_label),
                     generated_at = :generated_at
                 WHERE artifact_id = :artifact_id'
            );
            $stmt->execute([
                ':published'       => !empty($row['published_to_students']) ? 1 : 0,
                ':linked_json'     => $linkedJson ?? ($existing['linked_students_json'] ?? null),
                ':display_title'   => $row['display_title'] ?? null,
                ':duration_label'  => $row['duration_label'] ?? null,
                ':exam_date_label' => $row['exam_date_label'] ?? null,
                ':generated_at'    => $generatedAt,
                ':artifact_id'     => $artifactId,
            ]);
            return;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO lernito_generated_pdfs
                (artifact_id, shelf_id, kind, student_id, student_name, display_title,
                 file_name, size_bytes, sha256, records_hash, cache_key,
                 duration_label, exam_date_label, published_to_students,
                 linked_students_json, generated_by_user_id, generated_at)
             VALUES
                (:artifact_id, :shelf_id, :kind, :student_id, :student_name, :display_title,
                 :file_name, :size_bytes, :sha256, :records_hash, :cache_key,
                 :duration_label, :exam_date_label, :published_to_students,
                 :linked_students_json, :generated_by_user_id, :generated_at)'
        );
        $stmt->execute([
            ':artifact_id'           => $artifactId,
            ':shelf_id'              => isset($row['shelf_id']) && $row['shelf_id'] ? (int) $row['shelf_id'] : null,
            ':kind'                  => (string) ($row['kind'] ?? 'question'),
            ':student_id'            => isset($row['student_id']) && $row['student_id'] ? (int) $row['student_id'] : null,
            ':student_name'          => $row['student_name'] ?? null,
            ':display_title'         => $row['display_title'] ?? null,
            ':file_name'             => (string) ($row['file_name'] ?? ''),
            ':size_bytes'            => (int) ($row['size_bytes'] ?? 0),
            ':sha256'                => $row['sha256'] ?? null,
            ':records_hash'          => $row['records_hash'] ?? null,
            ':cache_key'             => $row['cache_key'] ?? null,
            ':duration_label'        => $row['duration_label'] ?? null,
            ':exam_date_label'       => $row['exam_date_label'] ?? null,
            ':published_to_students' => !empty($row['published_to_students']) ? 1 : 0,
            ':linked_students_json'  => $linkedJson,
            ':generated_by_user_id'  => isset($row['generated_by_user_id']) && $row['generated_by_user_id'] ? (int) $row['generated_by_user_id'] : null,
            ':generated_at'          => $generatedAt,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByArtifactId(string $artifactId): ?array
    {
        if (!$this->hasTable()) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT * FROM lernito_generated_pdfs WHERE artifact_id = :id LIMIT 1');
        $stmt->execute([':id' => $artifactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(?int $shelfId = null, ?string $kind = null, int $limit = 40, int $offset = 0): array
    {
        if (!$this->hasTable()) {
            return [];
        }
        $where = [];
        $binds = [];
        if ($shelfId !== null && $shelfId > 0) {
            $where[] = 'g.shelf_id = :shelf_id';
            $binds[':shelf_id'] = $shelfId;
        }
        if ($kind !== null && in_array($kind, ['question', 'answersheet', 'zip'], true)) {
            $where[] = 'g.kind = :kind';
            $binds[':kind'] = $kind;
        }
        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';
        $displaySelect = $this->hasDisplayNameColumn() ? 's.display_name AS shelf_display_name,' : 'NULL AS shelf_display_name,';

        $sql = "SELECT g.*, s.name AS shelf_name, {$displaySelect} s.account AS shelf_account
                FROM lernito_generated_pdfs g
                LEFT JOIN lernito_shelves s ON s.id = g.shelf_id
                {$whereSql}
                ORDER BY g.generated_at DESC, g.id DESC
                LIMIT :lim OFFSET :off";

        $stmt = $this->db->prepare($sql);
        foreach ($binds as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':off', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $linked = [];
            if (!empty($r['linked_students_json'])) {
                $decoded = json_decode((string) $r['linked_students_json'], true);
                if (is_array($decoded)) {
                    $linked = $decoded;
                }
            }
            $out[] = [
                'artifact_id'           => (string) $r['artifact_id'],
                'shelf_id'              => $r['shelf_id'] !== null ? (int) $r['shelf_id'] : null,
                'shelf_name'            => $r['shelf_name'] !== null ? (string) $r['shelf_name'] : null,
                'shelf_display_name'    => $r['shelf_display_name'] !== null ? (string) $r['shelf_display_name'] : null,
                'shelf_account'         => $r['shelf_account'] !== null ? (string) $r['shelf_account'] : null,
                'kind'                  => (string) $r['kind'],
                'student_id'            => $r['student_id'] !== null ? (int) $r['student_id'] : null,
                'student_name'          => $r['student_name'] !== null ? (string) $r['student_name'] : null,
                'display_title'         => $r['display_title'] !== null ? (string) $r['display_title'] : null,
                'file_name'             => (string) $r['file_name'],
                'size_bytes'            => (int) ($r['size_bytes'] ?? 0),
                'duration_label'        => $r['duration_label'] !== null ? (string) $r['duration_label'] : null,
                'exam_date_label'       => $r['exam_date_label'] !== null ? (string) $r['exam_date_label'] : null,
                'published_to_students' => (int) ($r['published_to_students'] ?? 0) === 1,
                'linked_students'       => $linked,
                'generated_at'          => (string) $r['generated_at'],
                'download_url'          => '/api/v1/admin/lernito/pdfs/' . rawurlencode((string) $r['artifact_id']) . '/download',
            ];
        }
        return $out;
    }
}
