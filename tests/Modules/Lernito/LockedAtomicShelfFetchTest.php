<?php

declare(strict_types=1);

namespace Tests\Modules\Lernito;

use App\Core\ApiException;
use App\Core\RedisClient;
use App\Modules\Curriculum\CurriculumRepository;
use App\Modules\Exams\ExamSessionController;
use App\Modules\Exams\ExamSessionRepository;
use App\Modules\Exams\ExamSessionService;
use App\Modules\Exams\SubjectRollupResolver;
use App\Modules\Lernito\LernitoAnswerKeyStore;
use App\Modules\Lernito\LernitoClientInterface;
use App\Modules\Lernito\LernitoConfig;
use App\Modules\Lernito\LernitoController;
use App\Modules\Lernito\LernitoRepository;
use App\Modules\Lernito\LernitoShelfContentService;
use App\Modules\Lernito\LernitoSyncJobLauncherInterface;
use App\Modules\Lernito\LernitoSyncService;
use PDO;
use RuntimeException;
use Slim\Psr7\Response;
use Tests\TestCase;

/**
 * MySQL-backed Stage A integration tests:
 *  - Atomic DB locking with Redis down (concurrent second connection fails closed with 409; Lernito called once)
 *  - Sequential chunks + answers staged, validated, and committed in ONE DB transaction
 *  - Full rollback & no automatic retries when any chunk or answer fetch fails
 *  - Stale lock recovery and token-safe lock release
 *  - ExamSessionService::createOrGetSession shares the same locked atomic path and fails closed
 *  - Bulk jobs (runSync / runMonthlyVersionRefresh) restricted to shelf list only and protect fetched shelves
 *  - student_shelves release defaults (first 23:00 Asia/Tehran after assignment) preserved on re-assign
 */
final class LockedAtomicShelfFetchTest extends TestCase
{
    private LernitoRepository $repo;
    private ExamSessionRepository $sessionRepo;
    private ?string $redisEnabledBackup = null;
    private ?string $visibilityHourBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redisEnabledBackup = $_ENV['REDIS_ENABLED'] ?? null;
        $this->visibilityHourBackup = $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] ?? null;

        $this->cleanupTestRows();
        RedisClient::reset();

        $this->repo = new LernitoRepository($this->db);
        $this->sessionRepo = new ExamSessionRepository($this->db);
    }

    protected function tearDown(): void
    {
        if ($this->redisEnabledBackup === null) {
            unset($_ENV['REDIS_ENABLED']);
        } else {
            $_ENV['REDIS_ENABLED'] = $this->redisEnabledBackup;
        }
        if ($this->visibilityHourBackup === null) {
            unset($_ENV['STUDENT_SHELF_VISIBILITY_HOUR']);
        } else {
            $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] = $this->visibilityHourBackup;
        }

        $this->cleanupTestRows();
        RedisClient::reset();
        parent::tearDown();
    }

    public function testFetchWithRedisDownCallsLernitoOnlyOnceEvenUnderConcurrency(): void
    {
        $_ENV['REDIS_ENABLED'] = 'false';
        RedisClient::simulateFailure(true, 'Redis down in test');

        $shelfId = $this->insertShelf('lstagea_conc_shelf', 'hash_conc_1');
        $this->insertShelfRecord($shelfId, 0, 'lstagea_q_conc_01', null);
        $this->insertShelfRecord($shelfId, 1, 'lstagea_q_conc_02', null);
        $this->insertShelfRecord($shelfId, 2, 'lstagea_q_conc_03', null);

        $studentId = $this->createTestStudent('دانش‌آموز تست همزمانی');

        $concurrentPrepStatus = null;
        $concurrentSessionStatus = null;

        $secondPdo = $this->openSecondMysqlConnection();
        $secondRepo = new LernitoRepository($secondPdo);
        $secondSessionRepo = new ExamSessionRepository($secondPdo);
        $secondClient = new StageAFakeLernitoClient();
        $secondContentService = $this->makeContentService($secondClient, $secondRepo, batchSize: 2);
        $secondExamService = $this->makeExamSessionService($secondClient, $secondRepo, $secondSessionRepo, $secondContentService);

        $primaryClient = new StageAFakeLernitoClient();
        $primaryClient->questionsById['lstagea_q_conc_01'] = $this->fakeQuestion('lstagea_q_conc_01', 4);
        $primaryClient->questionsById['lstagea_q_conc_02'] = $this->fakeQuestion('lstagea_q_conc_02', 4);
        $primaryClient->questionsById['lstagea_q_conc_03'] = $this->fakeQuestion('lstagea_q_conc_03', 4);
        $primaryClient->answersByShelf['lstagea_conc_shelf'] = [
            ['_id' => 'lstagea_q_conc_01', 'answerKey' => 1, 'answer' => '<p>E1</p>', 'choices' => ['A', 'B', 'C', 'D']],
            ['_id' => 'lstagea_q_conc_02', 'answerKey' => 2, 'answer' => '<p>E2</p>', 'choices' => ['A', 'B', 'C', 'D']],
            ['_id' => 'lstagea_q_conc_03', 'answerKey' => 3, 'answer' => '<p>E3</p>', 'choices' => ['A', 'B', 'C', 'D']],
        ];

        $triggeredOnce = false;
        $primaryClient->onFetchQuestions = static function () use (
            &$triggeredOnce,
            &$concurrentPrepStatus,
            &$concurrentSessionStatus,
            $secondContentService,
            $secondExamService,
            $shelfId,
            $studentId
        ): void {
            if ($triggeredOnce) {
                return;
            }
            $triggeredOnce = true;

            try {
                $secondContentService->prepare($shelfId);
            } catch (ApiException $e) {
                $concurrentPrepStatus = $e->getHttpStatus() . ':' . $e->getErrorCode();
            }

            try {
                $secondExamService->createOrGetSession($studentId, $shelfId, '2026-12-24', null);
            } catch (ApiException $e) {
                $concurrentSessionStatus = $e->getHttpStatus() . ':' . $e->getErrorCode();
            }
        };

        $primaryService = $this->makeContentService($primaryClient, $this->repo, batchSize: 2);

        // First fetch: 3 questions with batchSize=2 -> 2 sequential chunks + 1 answers call
        $payload = $primaryService->prepare($shelfId);

        $this->assertSame('409:SHELF_CONTENT_PREPARING', $concurrentPrepStatus);
        $this->assertSame('409:SHELF_CONTENT_PREPARING', $concurrentSessionStatus);
        $this->assertSame(0, $secondClient->fetchQuestionsCalls, 'Concurrent loser must never call Lernito questions');
        $this->assertSame(0, $secondClient->fetchAnswersCalls, 'Concurrent loser must never call Lernito answers');

        $this->assertSame(2, $primaryClient->fetchQuestionsCalls, '3 questions in sequential chunks of 2 -> 2 calls');
        $this->assertSame(1, $primaryClient->fetchAnswersCalls, '1 answers call for the shelf');
        $this->assertNotNull($payload['fetched_at']);
        $this->assertSame(3, $payload['question_count']);

        // Subsequent sequential call on second connection (still Redis down) -> ZERO Lernito calls
        $payload2 = $secondContentService->prepare($shelfId);
        $this->assertSame(0, $secondClient->fetchQuestionsCalls);
        $this->assertSame(0, $secondClient->fetchAnswersCalls);
        $this->assertSame(3, $payload2['question_count']);

        // Subsequent exam session creation (still Redis down) -> ZERO Lernito calls
        $sessionRes = $secondExamService->createOrGetSession($studentId, $shelfId, '2026-12-24', null);
        $this->assertTrue($sessionRes['created']);
        $this->assertSame(0, $secondClient->fetchQuestionsCalls);
        $this->assertSame(0, $secondClient->fetchAnswersCalls);

        // Lock must be cleared after completion
        $statusRow = $this->repo->findShelfContent($shelfId);
        $this->assertNotNull($statusRow['fetched_at']);
        $this->assertNull($statusRow['fetch_locked_at']);
        $this->assertNull($statusRow['fetch_lock_token']);
    }

    public function testFailureMidChunkOrDuringAnswersRollsBackAllStagedRowsAndNeverRetries(): void
    {
        $shelfId = $this->insertShelf('lstagea_fail_shelf', 'hash_fail_1');
        $this->insertShelfRecord($shelfId, 0, 'lstagea_q_fail_01', null);
        $this->insertShelfRecord($shelfId, 1, 'lstagea_q_fail_02', null);
        $this->insertShelfRecord($shelfId, 2, 'lstagea_q_fail_03', null);

        // Case 1: chunk 1 succeeds, chunk 2 fails -> ZERO automatic retries, ZERO rows committed
        $client1 = new StageAFakeLernitoClient();
        $client1->questionsById['lstagea_q_fail_01'] = $this->fakeQuestion('lstagea_q_fail_01', 4);
        $client1->questionsById['lstagea_q_fail_02'] = $this->fakeQuestion('lstagea_q_fail_02', 4);
        // lstagea_q_fail_03 intentionally missing (missingIds)
        $client1->answersByShelf['lstagea_fail_shelf'] = [
            ['_id' => 'lstagea_q_fail_01', 'answerKey' => 1, 'choices' => ['A', 'B', 'C', 'D']],
        ];

        $service1 = $this->makeContentService($client1, $this->repo, batchSize: 2);
        try {
            $service1->prepare($shelfId);
            $this->fail('Expected ApiException on incomplete chunk');
        } catch (ApiException $e) {
            $this->assertSame(502, $e->getHttpStatus());
            $this->assertSame('SHELF_FETCH_INCOMPLETE', $e->getErrorCode());
        }

        // Exact 2 chunk calls (no retry!), 0 answers call
        $this->assertSame(2, $client1->fetchQuestionsCalls);
        $this->assertSame(0, $client1->fetchAnswersCalls);

        // Verify chunk 1 questions were NOT written to MySQL
        $qCount = (int) $this->db->query("SELECT COUNT(*) FROM lernito_questions WHERE lernito_id LIKE 'lstagea_q_fail_%'")->fetchColumn();
        $this->assertSame(0, $qCount, 'Staged questions from chunk 1 must NOT be committed when chunk 2 fails');

        $status1 = $this->repo->findShelfContent($shelfId);
        $this->assertNull($status1['fetched_at']);
        $this->assertNull($status1['fetch_locked_at']);
        $this->assertNull($status1['fetch_lock_token']);
        $this->assertNotNull($status1['last_error']);

        // Case 2: all questions succeed, but answers fetch fails -> all staged questions rolled back!
        $client2 = new StageAFakeLernitoClient();
        $client2->questionsById['lstagea_q_fail_01'] = $this->fakeQuestion('lstagea_q_fail_01', 4);
        $client2->questionsById['lstagea_q_fail_02'] = $this->fakeQuestion('lstagea_q_fail_02', 4);
        $client2->questionsById['lstagea_q_fail_03'] = $this->fakeQuestion('lstagea_q_fail_03', 4);
        $client2->failAnswers = 'Upstream answers 502';

        $service2 = $this->makeContentService($client2, $this->repo, batchSize: 2);
        try {
            $service2->prepare($shelfId);
            $this->fail('Expected ApiException when answers fail');
        } catch (ApiException $e) {
            $this->assertSame(502, $e->getHttpStatus());
        }

        $this->assertSame(2, $client2->fetchQuestionsCalls);
        $this->assertSame(1, $client2->fetchAnswersCalls);

        $qCount2 = (int) $this->db->query("SELECT COUNT(*) FROM lernito_questions WHERE lernito_id LIKE 'lstagea_q_fail_%'")->fetchColumn();
        $this->assertSame(0, $qCount2, 'All staged questions must roll back when answers fetch fails');

        $status2 = $this->repo->findShelfContent($shelfId);
        $this->assertNull($status2['fetched_at']);
        $this->assertNull($status2['fetch_locked_at']);
        $this->assertStringContainsString('Upstream answers 502', (string) $status2['last_error']);
    }

    public function testExamSessionCreationUsesSameLockedAtomicPathAndFailsClosed(): void
    {
        $shelfId = $this->insertShelf('lstagea_exam_shelf', 'hash_exam_1');
        $this->insertShelfRecord($shelfId, 0, 'lstagea_q_exam_01', null);
        $this->insertShelfRecord($shelfId, 1, 'lstagea_q_exam_02', '[0,1]');
        $studentId = $this->createTestStudent('دانش‌آموز تست سشن اتمیک');

        // Failure case: empty answers -> createOrGetSession fails closed, writes 0 exam_sessions or student_shelves
        $failingClient = new StageAFakeLernitoClient();
        $failingClient->questionsById['lstagea_q_exam_01'] = $this->fakeQuestion('lstagea_q_exam_01', 4);
        $failingClient->questionsById['lstagea_q_exam_02'] = $this->fakeMultipartQuestion('lstagea_q_exam_02');
        $failingClient->answersByShelf['lstagea_exam_shelf'] = []; // empty -> fail closed

        $failingExamService = $this->makeExamSessionService($failingClient, $this->repo, $this->sessionRepo);
        try {
            $failingExamService->createOrGetSession($studentId, $shelfId, '2026-12-24', null);
            $this->fail('Expected createOrGetSession to fail closed when shelf fetch fails');
        } catch (ApiException $e) {
            $this->assertSame(502, $e->getHttpStatus());
        }

        $this->assertNull($this->sessionRepo->findSessionByUniqueKey($studentId, $shelfId, '2026-12-24'));
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM lernito_questions WHERE lernito_id LIKE 'lstagea_q_exam_%'")->fetchColumn());
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM student_shelves WHERE student_id = {$studentId}")->fetchColumn());

        // Success case: fetches questions + answers (with HTML explanations) in one transaction
        $okClient = new StageAFakeLernitoClient();
        $okClient->questionsById['lstagea_q_exam_01'] = $this->fakeQuestion('lstagea_q_exam_01', 4);
        $okClient->questionsById['lstagea_q_exam_02'] = $this->fakeMultipartQuestion('lstagea_q_exam_02');
        $okClient->answersByShelf['lstagea_exam_shelf'] = [
            [
                '_id'       => 'lstagea_q_exam_01',
                'answerKey' => 2,
                'answer'    => '<p>توضیح سوال ۱</p>',
                'choices'   => ['A', 'B', 'C', 'D'],
            ],
            [
                '_id'          => 'lstagea_q_exam_02',
                'answerKey'    => null,
                'answer'       => '<p>توضیح کلی چندبخشی</p>',
                'subQuestions' => [
                    ['answerKey' => 4, 'answer' => '<p>توضیح بخش اول</p>', 'choices' => ['A', 'B', 'C', 'D']],
                    ['answerKey' => null, 'answer' => '<p>توضیح تشریحی</p>', 'choices' => []],
                ],
            ],
        ];

        $okExamService = $this->makeExamSessionService($okClient, $this->repo, $this->sessionRepo);
        $created = $okExamService->createOrGetSession($studentId, $shelfId, '2026-12-24', null);
        $this->assertTrue($created['created']);
        $this->assertSame(2, $created['session']['total_questions']); // 1 single + 1 MCQ subpart (1 descriptive skipped)
        $this->assertSame(1, $created['session']['skipped_descriptive']);
        $this->assertSame(1, $okClient->fetchQuestionsCalls);
        $this->assertSame(1, $okClient->fetchAnswersCalls);

        // Verify answer_html + sub-question answer_html persisted
        $q1 = $this->fetchOne('lernito_questions', ['lernito_id' => 'lstagea_q_exam_01']);
        $this->assertSame('<p>توضیح سوال ۱</p>', $q1['answer_html']);
        $q2 = $this->fetchOne('lernito_questions', ['lernito_id' => 'lstagea_q_exam_02']);
        $this->assertSame('<p>توضیح کلی چندبخشی</p>', $q2['answer_html']);
        $q2Key = json_decode((string) $q2['answer_key_json'], true);
        $this->assertSame(3, $q2Key['sub_questions'][0]['answer']);
        $this->assertSame('<p>توضیح بخش اول</p>', $q2Key['sub_questions'][0]['answer_html']);

        // Subsequent shelf content prepare() makes ZERO Lernito calls
        $contentClient = new StageAFakeLernitoClient();
        $contentService = $this->makeContentService($contentClient, $this->repo);
        $prepared = $contentService->prepare($shelfId);
        $this->assertSame(0, $contentClient->fetchQuestionsCalls);
        $this->assertSame(0, $contentClient->fetchAnswersCalls);
        $this->assertSame(2, $prepared['effective_question_count']);
    }

    public function testBulkSyncJobsSyncShelfListOnlyAndPreserveFetchedShelves(): void
    {
        $client = new StageAFakeLernitoClient();
        $client->shelvesByAccount['motevasete1'] = [
            [
                '_id'          => 'lstagea_bulk_shelf_01',
                'name'         => 'شلف تست بالک',
                'dateCreated'  => '2026-12-20T08:00:00.000Z',
                'dateModified' => '2026-12-20T08:00:00.000Z',
                'records'      => [
                    ['_id' => 'lstagea_q_bulk_01', 'docType' => 'Question'],
                ],
            ],
        ];
        $client->questionsById['lstagea_q_bulk_01'] = $this->fakeQuestion('lstagea_q_bulk_01', 4);
        $client->questionsById['lstagea_q_bulk_02'] = $this->fakeQuestion('lstagea_q_bulk_02', 4);
        $client->answersByShelf['lstagea_bulk_shelf_01'] = [
            ['_id' => 'lstagea_q_bulk_01', 'answerKey' => 1, 'answer' => '<p>A1</p>', 'choices' => ['A', 'B', 'C', 'D']],
            ['_id' => 'lstagea_q_bulk_02', 'answerKey' => 2, 'answer' => '<p>A2</p>', 'choices' => ['A', 'B', 'C', 'D']],
        ];

        $syncService = $this->makeSyncService($client);
        $resSync = $syncService->runSync('motevasete1');
        $this->assertSame(1, $client->fetchShelvesCalls);
        $this->assertSame(0, $client->fetchQuestionsCalls, 'runSync must NOT fetch questions');
        $this->assertSame(0, $client->fetchAnswersCalls, 'runSync must NOT fetch answers');
        $this->assertSame(0, $resSync['accounts']['motevasete1']['questions_fetched']);

        $shelf = $this->fetchOne('lernito_shelves', ['lernito_id' => 'lstagea_bulk_shelf_01']);
        $this->assertNotNull($shelf);
        $shelfId = (int) $shelf['id'];
        $originalHash = (string) $shelf['records_hash'];

        // Fetch shelf once atomically
        $contentService = $this->makeContentService($client, $this->repo);
        $contentService->prepare($shelfId);
        $this->assertSame(1, $client->fetchQuestionsCalls);
        $this->assertSame(1, $client->fetchAnswersCalls);

        // Monthly refresh & subsequent sync with changed remote records must NOT alter fetched shelf content!
        $client->shelvesByAccount['motevasete1'][0]['records'][] = ['_id' => 'lstagea_q_bulk_02', 'docType' => 'Question'];
        $resMonthly = $syncService->runMonthlyVersionRefresh('motevasete1');
        $this->assertSame(0, $client->fetchQuestionsCalls - 1, 'Monthly job must NOT fetch questions');
        $this->assertSame(0, $client->fetchAnswersCalls - 1, 'Monthly job must NOT fetch answers');
        $this->assertSame(0, $resMonthly['accounts']['motevasete1']['checked']);

        $shelfAfterSync = $this->fetchOne('lernito_shelves', ['id' => $shelfId]);
        $this->assertSame($originalHash, $shelfAfterSync['records_hash'], 'records_hash of fetched shelf must not change during bulk sync');
        $this->assertNotNull($shelfAfterSync['remote_records_hash'], 'remote_records_hash tracks pending remote change');

        // Local shelf records remain 1 until explicit admin refresh
        $linksCount = (int) $this->db->query("SELECT COUNT(*) FROM lernito_shelf_questions WHERE shelf_id = {$shelfId}")->fetchColumn();
        $this->assertSame(1, $linksCount);

        // Explicit refresh updates records_hash, shelf links, questions, and answers atomically
        $refreshed = $contentService->refresh($shelfId);
        $this->assertSame(2, $refreshed['record_count']);
        $this->assertTrue($refreshed['fetched_this_call']['answers']);
        $this->assertSame(2, $refreshed['fetched_this_call']['questions']);
        $shelfAfterRefresh = $this->fetchOne('lernito_shelves', ['id' => $shelfId]);
        $this->assertNotSame($originalHash, $shelfAfterRefresh['records_hash']);
        $this->assertNull($shelfAfterRefresh['remote_records_hash']);
    }

    public function testStudentShelfReleaseDefaultsAndDoesNotResetOnReassign(): void
    {
        $shelfId = $this->insertShelf('lstagea_rel_shelf', 'hash_rel_1');
        $studentId = $this->createTestStudent('دانش‌آموز تست زمان انتشار');

        $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] = '23';
        $this->sessionRepo->assignStudentShelf($studentId, $shelfId, null, 'initial');

        $row1 = $this->fetchOne('student_shelves', ['student_id' => $studentId, 'shelf_id' => $shelfId]);
        $this->assertNotNull($row1);
        $expectedFirstRelease = ExamSessionRepository::computeDefaultReleaseUtc((string) $row1['assigned_at'], 23);
        $this->assertSame($expectedFirstRelease, $row1['question_release_at']);
        $this->assertSame($expectedFirstRelease, $row1['answer_release_at']);

        // Manually customize release times and verify re-assign does NOT reset them (Decision 4)
        $this->db->prepare(
            "UPDATE student_shelves
             SET question_release_at = '2026-12-20 10:00:00',
                 answer_release_at = '2026-12-21 15:30:00'
             WHERE id = :id"
        )->execute([':id' => (int) $row1['id']]);

        $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] = '20';
        $this->sessionRepo->assignStudentShelf($studentId, $shelfId, null, 'updated note');

        $row2 = $this->fetchOne('student_shelves', ['id' => (int) $row1['id']]);
        $this->assertSame('2026-12-20 10:00:00', $row2['question_release_at']);
        $this->assertSame('2026-12-21 15:30:00', $row2['answer_release_at']);
        $this->assertSame('updated note', $row2['notes']);
    }

    public function testStaleLockCanBeRecoveredAndOldTokenCannotReleaseNewLock(): void
    {
        $shelfId = $this->insertShelf('lstagea_stale_shelf', 'hash_stale_1');

        // Simulate expired lock left by a crashed worker
        $this->db->prepare(
            "INSERT INTO lernito_shelf_content (shelf_id, fetch_locked_at, fetch_lock_token)
             VALUES (:id, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 600 SECOND), 'stale_old_token')"
        )->execute([':id' => $shelfId]);

        $newToken = $this->repo->acquireShelfFetchLock($shelfId, 300);
        $this->assertNotNull($newToken);
        $this->assertNotSame('stale_old_token', $newToken);

        // Old token release attempt must NOT clear new worker's lock
        $this->repo->releaseShelfFetchLock($shelfId, 'stale_old_token');
        $row = $this->repo->findShelfContent($shelfId);
        $this->assertSame($newToken, $row['fetch_lock_token']);
        $this->assertNotNull($row['fetch_locked_at']);

        // New token releases cleanly
        $this->repo->releaseShelfFetchLock($shelfId, $newToken);
        $rowAfter = $this->repo->findShelfContent($shelfId);
        $this->assertNull($rowAfter['fetch_lock_token']);
        $this->assertNull($rowAfter['fetch_locked_at']);
    }

    public function testRecalculateSessionTopicsUsesLockedAtomicPathAndFailsClosed(): void
    {
        $_ENV['REDIS_ENABLED'] = 'false';

        $shelfId = $this->insertShelf('lstagea_recalc_shelf', 'hash_recalc_1');
        $this->insertShelfRecord($shelfId, 0, 'lstagea_q_recalc_01', null);
        $this->insertShelfRecord($shelfId, 1, 'lstagea_q_recalc_02', null);
        $studentId = $this->createTestStudent('دانش‌آموز تست recalculate');

        $records = [
            ['question_lernito_id' => 'lstagea_q_recalc_01', 'position' => 0, 'doc_type' => 'Question', 'sub_parts' => null],
            ['question_lernito_id' => 'lstagea_q_recalc_02', 'position' => 1, 'doc_type' => 'Question', 'sub_parts' => null],
        ];
        $sessionId = $this->sessionRepo->createSessionWithSnapshot(
            sessionData: [
                'student_id'              => $studentId,
                'shelf_id'                => $shelfId,
                'exam_date'               => '2026-12-24',
                'shelf_name_snapshot'     => 'Stage A Recalc Shelf',
                'shelf_account_snapshot'  => 'motevasete1',
                'total_questions'         => 0,
                'skipped_descriptive'     => 0,
                'missing_question_count'  => 2,
                'is_incomplete'           => true,
                'has_unclassified_topics' => false,
                'warnings'                => [],
                'created_by_user_id'      => null,
            ],
            records: $records,
            topicRows: []
        );

        // Failing client (even with both questions returned) must fail closed on Stage 2 without committing partial rows
        $failingClient = new StageAFakeLernitoClient();
        $failingClient->questionsById['lstagea_q_recalc_01'] = $this->fakeQuestion('lstagea_q_recalc_01', 4);
        $failingClient->questionsById['lstagea_q_recalc_02'] = $this->fakeQuestion('lstagea_q_recalc_02', 4);
        $failingClient->failAnswers = 'Recalc upstream 502';
        $failingExamService = $this->makeExamSessionService($failingClient, $this->repo, $this->sessionRepo);

        try {
            $failingExamService->recalculateSessionTopics($sessionId);
            $this->fail('Expected recalculateSessionTopics to fail closed on upstream error');
        } catch (ApiException $e) {
            $this->assertSame(502, $e->getHttpStatus());
            $this->assertSame('SHELF_FETCH_FAILED', $e->getErrorCode());
        }

        $qRowAfterFail = $this->db->query("SELECT COUNT(*) FROM lernito_questions WHERE lernito_id LIKE 'lstagea_q_recalc_%'")->fetchColumn();
        $this->assertSame(0, (int) $qRowAfterFail);

        // Succeeding client fills questions + answers atomically and clears missing_question_count
        $okClient = new StageAFakeLernitoClient();
        $okClient->questionsById['lstagea_q_recalc_01'] = $this->fakeQuestion('lstagea_q_recalc_01', 4);
        $okClient->questionsById['lstagea_q_recalc_02'] = $this->fakeQuestion('lstagea_q_recalc_02', 4);
        $okClient->answersByShelf['lstagea_recalc_shelf'] = [
            ['_id' => 'lstagea_q_recalc_01', 'answerKey' => 1, 'answer' => '<p>E1</p>', 'choices' => ['A', 'B', 'C', 'D']],
            ['_id' => 'lstagea_q_recalc_02', 'answerKey' => 2, 'answer' => '<p>E2</p>', 'choices' => ['A', 'B', 'C', 'D']],
        ];
        $okExamService = $this->makeExamSessionService($okClient, $this->repo, $this->sessionRepo);
        $recalc = $okExamService->recalculateSessionTopics($sessionId);

        $this->assertSame(1, $okClient->fetchQuestionsCalls);
        $this->assertSame(1, $okClient->fetchAnswersCalls);
        $this->assertSame(2, (int) $recalc['session']['total_questions']);
        $this->assertSame(0, (int) $recalc['session']['missing_question_count']);
        $this->assertFalse((bool) $recalc['session']['is_incomplete']);

        $statusRow = $this->repo->findShelfContent($shelfId);
        $this->assertNotNull($statusRow);
        $this->assertNotNull($statusRow['fetched_at']);
        $this->assertNull($statusRow['fetch_lock_token']);
    }

    public function testControllersReturn409WhenLockedAnd502OnUpstreamFailure(): void
    {
        $_ENV['REDIS_ENABLED'] = 'false';

        $shelfId = $this->insertShelf('lstagea_ctrl_shelf', 'hash_ctrl_1');
        $this->insertShelfRecord($shelfId, 0, 'lstagea_q_ctrl_01', null);
        $studentId = $this->createTestStudent('دانش‌آموز تست کنترلر');

        // 1. Hold active DB lock on a second MySQL connection -> HTTP 409 on both endpoints
        $secondPdo = $this->openSecondMysqlConnection();
        $secondRepo = new LernitoRepository($secondPdo);
        $lockToken = $secondRepo->acquireShelfFetchLock($shelfId, 300);
        $this->assertNotNull($lockToken);

        try {
            $client = new StageAFakeLernitoClient();
            $contentService = $this->makeContentService($client, $this->repo);
            $examService = $this->makeExamSessionService($client, $this->repo, $this->sessionRepo, $contentService);
            $lernitoController = new LernitoController($this->makeSyncService($client), $contentService);
            $examController = new ExamSessionController($examService);

            $shelfRes = $lernitoController->shelfContent(
                $this->adminRequest('GET', "/api/v1/admin/lernito/shelves/{$shelfId}/content"),
                new Response(),
                ['id' => (string) $shelfId]
            );
            $this->assertSame(409, $shelfRes->getStatusCode());
            $shelfJson = json_decode((string) $shelfRes->getBody(), true);
            $this->assertFalse($shelfJson['success']);
            $this->assertSame('SHELF_CONTENT_PREPARING', $shelfJson['error']['code'] ?? null);

            $sessionReq = $this->adminRequest('POST', '/api/v1/exam-sessions', [
                'student_id' => $studentId,
                'shelf_id'   => $shelfId,
                'exam_date'  => '2026-12-24',
            ])->withAttribute('user', (object) ['sub' => 1, 'role' => 'admin']);
            $sessionRes = $examController->createSession($sessionReq, new Response());
            $this->assertSame(409, $sessionRes->getStatusCode());
            $sessionJson = json_decode((string) $sessionRes->getBody(), true);
            $this->assertFalse($sessionJson['success']);
            $this->assertSame('SHELF_CONTENT_PREPARING', $sessionJson['error']['code'] ?? null);
            $this->assertSame(0, $client->fetchQuestionsCalls);
        } finally {
            $secondRepo->releaseShelfFetchLock($shelfId, $lockToken);
        }

        // 2. Upstream failure -> HTTP 502 on both endpoints
        $failingClient = new StageAFakeLernitoClient();
        $failingClient->failAnswers = 'Upstream gateway down';
        $failingClient->questionsById['lstagea_q_ctrl_01'] = $this->fakeQuestion('lstagea_q_ctrl_01', 4);
        $failContentService = $this->makeContentService($failingClient, $this->repo);
        $failExamService = $this->makeExamSessionService($failingClient, $this->repo, $this->sessionRepo, $failContentService);
        $failLernitoController = new LernitoController($this->makeSyncService($failingClient), $failContentService);
        $failExamController = new ExamSessionController($failExamService);

        $failShelfRes = $failLernitoController->shelfContent(
            $this->adminRequest('GET', "/api/v1/admin/lernito/shelves/{$shelfId}/content"),
            new Response(),
            ['id' => (string) $shelfId]
        );
        $this->assertSame(502, $failShelfRes->getStatusCode());
        $failShelfJson = json_decode((string) $failShelfRes->getBody(), true);
        $this->assertFalse($failShelfJson['success']);
        $this->assertSame('SHELF_FETCH_FAILED', $failShelfJson['error']['code'] ?? null);

        $failSessionReq = $this->adminRequest('POST', '/api/v1/exam-sessions', [
            'student_id' => $studentId,
            'shelf_id'   => $shelfId,
            'exam_date'  => '2026-12-24',
        ])->withAttribute('user', (object) ['sub' => 1, 'role' => 'admin']);
        $failSessionRes = $failExamController->createSession($failSessionReq, new Response());
        $this->assertSame(502, $failSessionRes->getStatusCode());
        $failSessionJson = json_decode((string) $failSessionRes->getBody(), true);
        $this->assertFalse($failSessionJson['success']);
        $this->assertSame('SHELF_FETCH_FAILED', $failSessionJson['error']['code'] ?? null);
    }

    private function openSecondMysqlConnection(): PDO
    {
        $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $port = $_ENV['DB_PORT'] ?? '3306';
        $name = $_ENV['DB_NAME'] ?? 'famo_test';
        $pdo = new PDO(
            "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
            $_ENV['DB_USER'] ?? 'famo_test',
            $_ENV['DB_PASS'] ?? '',
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_persian_ci");
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    private function makeConfig(int $batchSize = 100): LernitoConfig
    {
        return new LernitoConfig(
            serviceUrl: 'http://127.0.0.1:3001',
            internalKey: 'test-internal-key-secret',
            accounts: ['motevasete1', 'motevasete2'],
            sendAccountParam: false,
            batchSize: $batchSize,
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

    private function makeSyncService(LernitoClientInterface $client, ?LernitoRepository $repo = null, int $batchSize = 100): LernitoSyncService
    {
        return new LernitoSyncService(
            config: $this->makeConfig($batchSize),
            client: $client,
            repository: $repo ?? $this->repo,
            launcher: new class implements LernitoSyncJobLauncherInterface {
                public function launch(array $accounts, array $options): void
                {
                }
            },
            sleeper: static function (int $ms): void {
            }
        );
    }

    private function makeContentService(
        LernitoClientInterface $client,
        LernitoRepository $repo,
        int $batchSize = 100
    ): LernitoShelfContentService {
        return new LernitoShelfContentService(
            repository: $repo,
            syncService: $this->makeSyncService($client, $repo, $batchSize),
            keyStore: new LernitoAnswerKeyStore($repo->getPdo()),
            answersClient: $client,
            client: $client,
            config: $this->makeConfig($batchSize)
        );
    }

    private function makeExamSessionService(
        LernitoClientInterface $client,
        LernitoRepository $repo,
        ExamSessionRepository $sessionRepo,
        ?LernitoShelfContentService $contentService = null
    ): ExamSessionService {
        $sync = $this->makeSyncService($client, $repo);
        $curriculumRepo = new CurriculumRepository($repo->getPdo());
        return new ExamSessionService(
            sessionRepo: $sessionRepo,
            lernitoRepo: $repo,
            curriculumRepo: $curriculumRepo,
            syncService: $sync,
            rollupResolver: new SubjectRollupResolver($curriculumRepo),
            shelfContentService: $contentService ?? $this->makeContentService($client, $repo)
        );
    }

    private function insertShelf(string $lernitoId, string $recordsHash): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO lernito_shelves (lernito_id, account, name, record_count, records_hash, last_synced_at)
             VALUES (:lernito_id, :account, :name, 1, :hash, :synced)'
        );
        $stmt->execute([
            ':lernito_id' => $lernitoId,
            ':account'    => 'motevasete1',
            ':name'       => 'Stage A Test Shelf',
            ':hash'       => $recordsHash,
            ':synced'     => '2026-12-24 00:00:00',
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

    private function createTestStudent(string $name): int
    {
        $stmt = $this->db->prepare('INSERT INTO students (name, grade, field) VALUES (?, 10, ?)');
        $stmt->execute([$name, 'تجربی']);
        return (int) $this->db->lastInsertId();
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

    /**
     * @return array<string, mixed>
     */
    private function fakeMultipartQuestion(string $id): array
    {
        return [
            '_id'          => $id,
            'question'     => '<p>Multipart ' . $id . '</p>',
            'version'      => 1,
            'subQuestions' => [
                ['type' => 'multipleChoice', 'question' => 'Sub 1', 'choices' => ['A', 'B', 'C', 'D']],
                ['type' => 'description', 'question' => 'Sub 2 descriptive'],
            ],
        ];
    }

    private function cleanupTestRows(): void
    {
        try {
            $this->db->exec("DELETE FROM exam_session_questions WHERE exam_session_id IN (SELECT id FROM exam_sessions WHERE shelf_id IN (SELECT id FROM lernito_shelves WHERE lernito_id LIKE 'lstagea_%'))");
            $this->db->exec("DELETE FROM exam_sessions WHERE shelf_id IN (SELECT id FROM lernito_shelves WHERE lernito_id LIKE 'lstagea_%')");
            $this->db->exec("DELETE FROM student_shelves WHERE shelf_id IN (SELECT id FROM lernito_shelves WHERE lernito_id LIKE 'lstagea_%')");
            $this->db->exec("DELETE FROM lernito_shelves WHERE lernito_id LIKE 'lstagea_%'");
            $this->db->exec("DELETE FROM lernito_questions WHERE lernito_id LIKE 'lstagea_%'");
            $this->db->exec("DELETE FROM students WHERE name LIKE 'دانش‌آموز تست %'");
        } catch (\Throwable) {
        }
    }
}

final class StageAFakeLernitoClient implements LernitoClientInterface
{
    public int $fetchShelvesCalls = 0;
    public int $fetchQuestionsCalls = 0;
    public int $fetchAnswersCalls = 0;

    /** @var callable|null */
    public $onFetchQuestions = null;

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $shelvesByAccount = [];

    /** @var array<string, array<string, mixed>> */
    public array $questionsById = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $answersByShelf = [];

    public ?string $failAnswers = null;

    public function fetchShelves(string $account, bool $force = true, ?int $timeoutSeconds = null): array
    {
        $this->fetchShelvesCalls++;
        $shelves = $this->shelvesByAccount[$account] ?? [];
        return [
            'shelves'   => $shelves,
            'count'     => count($shelves),
            'cachedAt'  => gmdate('c'),
            'fromCache' => false,
        ];
    }

    public function fetchQuestions(array $ids, string $account, ?int $timeoutSeconds = null): array
    {
        $this->fetchQuestionsCalls++;
        if ($this->onFetchQuestions !== null) {
            ($this->onFetchQuestions)($ids, $account);
        }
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
        if ($this->failAnswers !== null) {
            throw new RuntimeException($this->failAnswers);
        }
        return $this->answersByShelf[$shelfId] ?? [];
    }
}
