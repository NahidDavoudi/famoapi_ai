<?php

declare(strict_types=1);

namespace Tests\Modules\Lernito;

use App\Modules\Lernito\LernitoShelfArtifactRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class LernitoShelfArtifactRepositoryTest extends TestCase
{
    private PDO $db;
    private LernitoShelfArtifactRepository $repository;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec(
            'CREATE TABLE lernito_shelves (
                id INTEGER PRIMARY KEY,
                lernito_id TEXT NOT NULL UNIQUE,
                records_hash TEXT,
                is_active INTEGER NOT NULL DEFAULT 1
            )'
        );
        $this->db->exec(
            'CREATE TABLE lernito_shelf_artifacts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                shelf_id INTEGER NOT NULL,
                artifact_id TEXT NOT NULL UNIQUE,
                artifact_type TEXT NOT NULL,
                records_hash TEXT NOT NULL,
                generated_by_user_id INTEGER NULL,
                generated_at TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 1
            )'
        );
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, records_hash, is_active) VALUES (7, 'shelf_00000001', '" . str_repeat('a', 64) . "', 1)");
        $this->repository = new LernitoShelfArtifactRepository($this->db);
    }

    public function testRegistersLatestQuestionPdfAndKeepsPreviousVersionInactive(): void
    {
        $hash = str_repeat('a', 64);
        $this->repository->registerQuestionPdf('shelf_00000001', '123e4567-e89b-12d3-a456-426614174001', $hash, 1, '2026-12-22T12:00:00Z');
        $this->repository->registerQuestionPdf('shelf_00000001', '123e4567-e89b-12d3-a456-426614174002', $hash, 1, '2026-12-22T13:00:00Z');

        $this->assertSame(
            '123e4567-e89b-12d3-a456-426614174002',
            $this->repository->findCurrentQuestionPdf(7)['artifact_id']
        );
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM lernito_shelf_artifacts WHERE is_active = 1")->fetchColumn());
        $this->assertSame(2, (int) $this->db->query("SELECT COUNT(*) FROM lernito_shelf_artifacts")->fetchColumn());
    }

    public function testRefusesArtifactForStaleShelfRecords(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->repository->registerQuestionPdf('shelf_00000001', '123e4567-e89b-12d3-a456-426614174003', str_repeat('b', 64), 1);
    }

    public function testInactiveShelfHasNoCurrentPdf(): void
    {
        $this->db->exec('UPDATE lernito_shelves SET is_active = 0 WHERE id = 7');
        $this->expectException(\RuntimeException::class);
        $this->repository->registerQuestionPdf('shelf_00000001', '123e4567-e89b-12d3-a456-426614174004', str_repeat('a', 64), 1);
    }
}
