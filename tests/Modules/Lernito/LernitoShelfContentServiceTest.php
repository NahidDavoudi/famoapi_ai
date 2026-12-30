<?php

declare(strict_types=1);

namespace Tests\Modules\Lernito;

use App\Core\RedisClient;
use App\Modules\Lernito\LernitoAnswerKeyStore;
use App\Modules\Lernito\LernitoClientInterface;
use App\Modules\Lernito\LernitoConfig;
use App\Modules\Lernito\LernitoRepository;
use App\Modules\Lernito\LernitoShelfContentService;
use App\Modules\Lernito\LernitoSyncJobLauncherInterface;
use App\Modules\Lernito\LernitoSyncService;
use App\Modules\Lernito\QuestionNormalizer;
use Tests\TestCase;

/**
 * Integration tests for the lazy, shelf-scoped content preparation:
 *   - First prepare() fetches ONLY the shelf's missing questions + its answers
 *     (through the Node gateway) and persists a success status row.
 *   - Second prepare() with an unchanged records_hash makes ZERO Lernito calls.
 *   - refresh() always re-fetches answers (explicit operator action).
 *   - Redis `questions:ready` warms up and short-circuits MySQL/Lernito work.
 */
final class LernitoShelfContentServiceTest extends TestCase
{
    private LernitoRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applyMigrations();
        $this->cleanupTestRows();

        RedisClient::reset();
        RedisClient::useInMemoryDriver(true);
        RedisClient::setTestNow(1_764_250_000);

        $this->repo = new LernitoRepository($this->db);
    }

    protected function tearDown(): void
    {
        $this->cleanupTestRows();
        RedisClient::reset();
        parent::tearDown();
    }

    public function testNormalizeAnswerUnwrapsArraysAndStrings(): void
    {
        // Array unwrap mirrors TS normalizeAnswer ([3] of 4 -> 2)
        $this->assertSame(2, LernitoAnswerKeyStore::normalizeLernitoAnswer([3], 4));
        $this->assertSame(1, LernitoAnswerKeyStore::normalizeLernitoAnswer('2', 4));
        $this->assertSame(0, LernitoAnswerKeyStore::normalizeLernitoAnswer(0, 4));
        $this->assertNull(LernitoAnswerKeyStore::normalizeLernitoAnswer(5, 4));
        $this->assertNull(LernitoAnswerKeyStore::normalizeLernitoAnswer('<p>html</p>', 4));
    }

    public function testPrepareFetchesOnceThenServesFromDbWithZeroCalls(): void
    {
        $shelfId = $this->insertShelf('ltest_content_shelf', 'hash_a');
        $this->insertShelfRecord($shelfId, 0, 'ltest_cq_00000001', null);
        $this->insertShelfRecord($shelfId, 1, 'ltest_cq_00000002', null);

        $fake = new CountingFakeLernitoClient();
        $fake->questionsById['ltest_cq_00000001'] = $this->fakeQuestion('ltest_cq_00000001', 4);
        $fake->questionsById['ltest_cq_00000002'] = $this->fakeQuestion('ltest_cq_00000002', 2);
        $fake->answersByShelf['ltest_content_shelf'] = [
            [
                '_id'       => 'ltest_cq_00000001',
                'type'      => 'multipleChoice',
                'answerKey' => 2,
                'answer'    => '<p>explanation</p>',
                'choices'   => ['A', 'B', 'C', 'D'],
            ],
            [
                '_id'       => 'ltest_cq_00000002',
                'type'      => 'multipleChoice',
                'answerKey' => [1],
                'choices'   => ['A', 'B'],
            ],
        ];

        $service = $this->makeService($fake);

        // --- Run 1: everything missing -> 1 questions fetch + 1 answers fetch
        $payload = $service->prepare($shelfId);

        $this->assertSame(1, $fake->fetchQuestionsCalls, 'one batched fetch for the two missing questions');
        $this->assertSame(1, $fake->fetchAnswersCalls, 'one shelf-scoped answers fetch');
        $this->assertSame(2, $payload['question_count']);
        $this->assertSame(0, $payload['missing_count']);
        $this->assertSame(2, $payload['answer_key_count']);
        $this->assertNotNull($payload['questions_ready_at']);
        $this->assertNotNull($payload['answers_synced_at']);
        $this->assertNull($payload['last_error']);
        $this->assertSame(2, $payload['fetched_this_call']['questions']);
        $this->assertTrue($payload['fetched_this_call']['answers']);

        // Display numbers are 1-based while DB positions stay 0-based
        $this->assertSame(0, $payload['records'][0]['position']);
        $this->assertSame(1, $payload['records'][0]['display_number']);
        $this->assertSame(2, $payload['records'][1]['display_number']);

        // Keys stored 0-based: answerKey=2 -> 1 ; [1] -> 0
        $this->assertSame(1, $payload['records'][0]['answer_key']['answer']);
        $this->assertSame(0, $payload['records'][1]['answer_key']['answer']);

        // Redis ready set warmed with both IDs
        $flags = RedisClient::sMisMember(LernitoRepository::QUESTIONS_READY_SET, ['ltest_cq_00000001', 'ltest_cq_00000002']);
        $this->assertSame([true, true], $flags);

        $firstReadyAt = $payload['questions_ready_at'];

        // --- Run 2: prepared + unchanged hash -> ZERO Lernito calls
        $payload2 = $service->prepare($shelfId);

        $this->assertSame(1, $fake->fetchQuestionsCalls, 'second prepare must not re-fetch questions');
        $this->assertSame(1, $fake->fetchAnswersCalls, 'second prepare must not re-fetch answers');
        $this->assertSame(2, $payload2['question_count']);
        $this->assertSame(0, $payload2['missing_count']);
        $this->assertSame($firstReadyAt, $payload2['questions_ready_at']);
        $this->assertNotNull($payload2['records'][0]['question'], 'content served from MySQL');
    }

    public function testRefreshForcesAnswerRefetch(): void
    {
        $shelfId = $this->insertShelf('ltest_refresh_shelf', 'hash_r');
        $this->insertShelfRecord($shelfId, 0, 'ltest_rq_00000001', null);

        $fake = new CountingFakeLernitoClient();
        $fake->questionsById['ltest_rq_00000001'] = $this->fakeQuestion('ltest_rq_00000001', 4);
        $fake->answersByShelf['ltest_refresh_shelf'] = [
            ['_id' => 'ltest_rq_00000001', 'answerKey' => 3, 'choices' => ['A', 'B', 'C', 'D']],
        ];

        $service = $this->makeService($fake);
        $service->prepare($shelfId);
        $this->assertSame(1, $fake->fetchAnswersCalls);

        $payload = $service->refresh($shelfId);
        $this->assertSame(2, $fake->fetchAnswersCalls, 'explicit refresh must re-fetch answers');
        $this->assertSame(1, $payload['answer_key_count']);
    }

    public function testPrepareThrows404ForUnknownShelf(): void
    {
        $fake = new CountingFakeLernitoClient();
        $service = $this->makeService($fake);
        $this->expectException(\App\Core\ApiException::class);
        $service->prepare(999999);
    }

    public function testEmptyAnswerPayloadFailsClosedAndCommitsNothing(): void
    {
        $shelfId = $this->insertShelf('ltest_empty_shelf', 'hash_e');
        $this->insertShelfRecord($shelfId, 0, 'ltest_eq_00000001', null);

        $fake = new CountingFakeLernitoClient();
        $fake->questionsById['ltest_eq_00000001'] = $this->fakeQuestion('ltest_eq_00000001', 4);
        // No answers for this shelf -> empty payload must fail closed & roll back staged questions

        $service = $this->makeService($fake);
        try {
            $service->prepare($shelfId);
            $this->fail('Expected ApiException on empty answer payload');
        } catch (\App\Core\ApiException $e) {
            $this->assertSame(502, $e->getHttpStatus());
            $this->assertSame('SHELF_ANSWERS_EMPTY', $e->getErrorCode());
        }

        $this->assertSame(1, $fake->fetchQuestionsCalls);
        $this->assertSame(1, $fake->fetchAnswersCalls);

        // Staged question must NOT be committed; fetched_at & lock stay NULL; last_error recorded
        $qCount = (int) $this->db->query("SELECT COUNT(*) FROM lernito_questions WHERE lernito_id = 'ltest_eq_00000001'")->fetchColumn();
        $this->assertSame(0, $qCount);

        $status = $this->repo->findShelfContent($shelfId);
        $this->assertNotNull($status);
        $this->assertNull($status['fetched_at']);
        $this->assertNull($status['answers_synced_at']);
        $this->assertNull($status['fetch_locked_at']);
        $this->assertNotNull($status['last_error']);
    }

    public function testShelfPreviewCountsEffectiveSubQuestionUnitsInsteadOfParentRows(): void
    {
        $shelfId = $this->insertShelf('ltest_effective_units_shelf', 'hash_effective');
        $singleId = 'ltest_effective_single_01';
        $multipartId = 'ltest_effective_multi_01';
        $this->insertShelfRecord($shelfId, 0, $singleId, null);
        $this->insertShelfRecord($shelfId, 1, $multipartId, '[0,1,2]');

        $single = QuestionNormalizer::normalizeQuestion([
            '_id' => $singleId,
            'type' => 'multipleChoice',
            'question' => '<p>single</p>',
            'choices' => ['A', 'B', 'C', 'D'],
            'topics' => [],
        ], 'motevasete1');
        $multi = QuestionNormalizer::normalizeQuestion([
            '_id' => $multipartId,
            'question' => '<p>multipart stem</p>',
            'subQuestions' => [
                ['type' => 'multipleChoice', 'question' => 'part 1', 'choices' => ['A', 'B', 'C', 'D']],
                ['type' => 'description', 'question' => 'written response'],
                ['type' => 'multipleChoice', 'question' => 'part 3', 'choices' => ['A', 'B', 'C', 'D']],
            ],
        ], 'motevasete1');
        $this->repo->upsertQuestionWithParts($single['question'], $single['parts']);
        $this->repo->upsertQuestionWithParts($multi['question'], $multi['parts']);

        $fake = new CountingFakeLernitoClient();
        $fake->answersByShelf['ltest_effective_units_shelf'] = [
            ['_id' => $singleId, 'answerKey' => 2, 'choices' => ['A', 'B', 'C', 'D']],
            [
                '_id' => $multipartId,
                'answerKey' => null,
                'subQuestions' => [
                    ['answerKey' => 1, 'choices' => ['A', 'B', 'C', 'D']],
                    ['answerKey' => null, 'choices' => []],
                    ['answerKey' => 4, 'choices' => ['A', 'B', 'C', 'D']],
                ],
            ],
        ];

        $payload = $this->makeService($fake)->prepare($shelfId);

        $this->assertSame(2, $payload['record_count']);
        $this->assertSame(3, $payload['question_count']);
        $this->assertSame(3, $payload['answer_key_count']);
        $this->assertSame([1, 2, 3], array_column($payload['effective_units'], 'position'));
        $this->assertSame([null, 0, 2], array_column($payload['effective_units'], 'sub_part_index'));
    }

    // -----------------------------------------------------------------

    private function makeService(CountingFakeLernitoClient $fake): LernitoShelfContentService
    {
        $sync = new LernitoSyncService(
            config: $this->makeConfig(),
            client: $fake,
            repository: $this->repo,
            launcher: new NoopShelfContentLauncher(),
            sleeper: static function (int $ms): void {
            }
        );
        return new LernitoShelfContentService(
            repository: $this->repo,
            syncService: $sync,
            keyStore: new LernitoAnswerKeyStore($this->db),
            answersClient: $fake
        );
    }

    private function makeConfig(): LernitoConfig
    {
        return new LernitoConfig(
            serviceUrl: 'http://127.0.0.1:3001',
            internalKey: 'test-internal-key-secret',
            accounts: ['motevasete1', 'motevasete2'],
            sendAccountParam: true,
            batchSize: 100,
            syncTimeoutSeconds: 45,
            ensureTimeoutSeconds: 15,
            batchSleepMs: 0,
            missingCooldownHours: 24,
            missingMaxAttempts: 5,
            syncLockTtlSeconds: 1800,
            refreshDays: 60,
            phpBinary: 'php'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fakeQuestion(string $id, int $choiceCount): array
    {
        return [
            '_id'      => $id,
            'type'     => 'multipleChoice',
            'count'    => 1,
            'version'  => 1,
            'question' => '<p>Q ' . $id . '</p>',
            'choices'  => array_map(static fn (int $i): string => 'C' . $i, range(1, $choiceCount)),
            'topics'   => [],
        ];
    }

    private function insertShelf(string $lernitoId, string $recordsHash): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lernito_shelves (lernito_id, account, name, record_count, records_hash, last_synced_at)
             VALUES (:lernito_id, :account, :name, 2, :hash, :synced)'
        );
        $stmt->execute([
            ':lernito_id' => $lernitoId,
            ':account'    => 'motevasete1',
            ':name'       => 'Shelf Content Test',
            ':hash'       => $recordsHash,
            ':synced'     => '2026-01-01 00:00:00',
        ]);
        return (int) $this->db->lastInsertId();
    }

    private function insertShelfRecord(int $shelfId, int $position, string $qid, ?string $subParts): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lernito_shelf_questions (shelf_id, question_lernito_id, position, doc_type, sub_parts_json)
             VALUES (:shelf_id, :qid, :position, :doc_type, :sub_parts)'
        );
        $stmt->execute([
            ':shelf_id'  => $shelfId,
            ':qid'       => $qid,
            ':position'  => $position,
            ':doc_type'  => 'Question',
            ':sub_parts' => $subParts,
        ]);
    }

    private function applyMigrations(): void
    {
        foreach (['017_question_bank.sql', '026_lernito_shelf_content.sql', '031_lernito_shelf_effective_count.sql', '034_lernito_shelf_content_atomic_fetch.sql', '047_lernito_analytics_metadata.sql'] as $file) {
            $sql = file_get_contents(dirname(__DIR__, 3) . '/database/migrations/' . $file);
            if (!is_string($sql) || trim($sql) === '') {
                continue;
            }
            $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
            foreach (explode(';', $sql) as $statement) {
                $trimmed = trim($statement);
                if ($trimmed === '') {
                    continue;
                }
                try {
                    $this->db->exec($trimmed);
                } catch (\PDOException $e) {
                    $code = (int) ($e->errorInfo[1] ?? 0);
                    if (!in_array($code, [1060, 1061, 1022, 1826], true)) {
                        throw $e;
                    }
                }
            }
        }
    }

    private function cleanupTestRows(): void
    {
        try {
            $this->db->exec("DELETE FROM lernito_shelves WHERE lernito_id LIKE 'ltest_%'");
            $this->db->exec("DELETE FROM lernito_questions WHERE lernito_id LIKE 'ltest_%'");
            $this->db->exec("DELETE FROM lernito_missing_questions WHERE lernito_id LIKE 'ltest_%'");
        } catch (\Throwable) {
            // Tables might not exist yet on first call
        }
    }
}

/**
 * No-op launcher for the embedded LernitoSyncService (ensureQuestions never launches jobs).
 */
final class NoopShelfContentLauncher implements LernitoSyncJobLauncherInterface
{
    public function launch(array $accounts, array $options): void
    {
        // no-op
    }
}

/**
 * Self-contained fake gateway with call counters.
 */
final class CountingFakeLernitoClient implements LernitoClientInterface
{
    public int $fetchQuestionsCalls = 0;
    public int $fetchAnswersCalls = 0;

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $questionsById = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $answersByShelf = [];

    public function fetchShelves(string $account, bool $force = true, ?int $timeoutSeconds = null): array
    {
        return ['shelves' => [], 'count' => 0, 'cachedAt' => gmdate('c'), 'fromCache' => false];
    }

    public function fetchQuestions(array $ids, string $account, ?int $timeoutSeconds = null): array
    {
        $this->fetchQuestionsCalls++;
        $found = [];
        $missing = [];
        foreach ($ids as $id) {
            if (isset($this->questionsById[$id])) {
                $found[] = $this->questionsById[$id];
            } else {
                $missing[] = $id;
            }
        }
        return [
            'questions'      => $found,
            'requestedCount' => count($ids),
            'fetchedCount'   => count($found),
            'missingIds'     => $missing,
        ];
    }

    public function fetchShelfAnswers(string $shelfId, string $account, ?int $timeoutSeconds = null): array
    {
        $this->fetchAnswersCalls++;
        return $this->answersByShelf[$shelfId] ?? [];
    }
}
