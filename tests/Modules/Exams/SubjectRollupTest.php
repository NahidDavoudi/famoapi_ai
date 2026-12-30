<?php

declare(strict_types=1);

namespace Tests\Modules\Exams;

use App\Core\RedisClient;
use App\Modules\Curriculum\CurriculumRepository;
use App\Modules\Exams\ExamSessionRepository;
use App\Modules\Exams\ExamSessionService;
use App\Modules\Exams\SubjectRollupResolver;
use App\Modules\Lernito\LernitoClientInterface;
use App\Modules\Lernito\LernitoConfig;
use App\Modules\Lernito\LernitoRepository;
use App\Modules\Lernito\LernitoSyncJobLauncherInterface;
use App\Modules\Lernito\LernitoSyncService;
use Tests\TestCase;

/**
 * Unit & integration tests for Cross-Field Subject Rollup (`SubjectRollupResolver` + `ExamSessionService`):
 *   1. تجربی student: 10 ریاضی تجربی + 3 حسابان + 2 هندسه -> 1 row "ریاضی - یازدهم" with auto_count=15,
 *      topic_ids ONLY from ریاضی تجربی, and merged_sources listing حسابان (3) & هندسه (2).
 *   2. تجربی student: 0 ریاضی تجربی + 10 حسابان + 5 هندسه -> 1 row "ریاضی - یازدهم" (mapped to تجربی ریاضی subject_id),
 *      auto_count=15, empty topic_ids, and merged_sources listing حسابان (10) & هندسه (5).
 *   3. ریاضی student (grade 11) with the same shelf -> حسابان & هندسه remain separate (never merged),
 *      borrowed ریاضی تجربی stays separate in grade 11, while shared شیمی merges cleanly into ریاضی شیمی.
 *   4. Recalculate (`POST /api/v1/exam-sessions/{id}/recalculate`) applies rollup on auto rows while
 *      preserving `is_manual = true` rows untouched without recreating borrowed rows.
 *   5. انسانی and متوسطه ۱ (راهنمایی) students undergo zero unintended cross-field merges.
 */
final class SubjectRollupTest extends TestCase
{
    private const TEST_STUDENT_PREFIX = 'تست تجمیع رشته ';

    private CurriculumRepository $curriculumRepo;
    private ExamSessionRepository $sessionRepo;
    private LernitoRepository $lernitoRepo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applySqlMigration('017_question_bank.sql');
        $this->applySqlMigration('018_exam_sessions.sql');
        $this->applySqlMigration('019_lernito_performance.sql');
        $this->applySqlMigration('021_exam_session_topics_merged_sources.sql');
        $this->applySqlMigration('047_lernito_analytics_metadata.sql');
        $this->cleanupTestRows();
        RedisClient::reset();

        $this->curriculumRepo = new CurriculumRepository($this->db);
        $this->sessionRepo = new ExamSessionRepository($this->db);
        $this->lernitoRepo = new LernitoRepository($this->db);

        $this->seedCrossFieldCurriculumTree();
        $this->curriculumRepo->enrichAllNodes();
    }

    protected function tearDown(): void
    {
        RedisClient::reset();
        $this->cleanupTestRows();
        parent::tearDown();
    }

    /**
     * Scenario 1:
     * تجربی student (grade 11) with 10 ریاضی تجربی + 3 حسابان + 2 هندسه ->
     *   - single row mapped to ریاضی (علوم تجربی، یازدهم) [951100]
     *   - auto_count = 15, final_count = 15
     *   - topic_ids contains ONLY ریاضی تجربی topics [951101, 951102] (no حسابان/هندسه chapter IDs)
     *   - merged_sources = [حسابان (3), هندسه (2)] persisted & returned on GET
     */
    public function testTajrobiStudentRollsUpHesabanAndHendeseIntoRiaziKeepingOnlyPrimaryTopics(): void
    {
        $studentId = $this->createTestStudent(self::TEST_STUDENT_PREFIX . 'تجربی ۱', 11, 'تجربی');

        $records = [];
        $questions = [];
        // 10 native ریاضی تجربی questions across 2 chapters
        for ($i = 1; $i <= 5; $i++) {
            $qid = sprintf('rolltest_rt_c1_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'علوم تجربی', 'یازدهم', 'ریاضی', 'فصل 1: هندسه تحلیلی و جبر');
        }
        for ($i = 6; $i <= 10; $i++) {
            $qid = sprintf('rolltest_rt_c2_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'علوم تجربی', 'یازدهم', 'ریاضی', 'فصل 2: هندسه');
        }
        // 3 borrowed حسابان questions (ریاضی و فیزیک)
        for ($i = 1; $i <= 3; $i++) {
            $qid = sprintf('rolltest_hes_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'ریاضی و فیزیک', 'یازدهم', 'حسابان', 'فصل 2: توابع حسابان');
        }
        // 2 borrowed هندسه questions (ریاضی و فیزیک)
        for ($i = 1; $i <= 2; $i++) {
            $qid = sprintf('rolltest_hen_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'ریاضی و فیزیک', 'یازدهم', 'هندسه', 'فصل 1: دایره هندسه');
        }

        [$service, $shelfId] = $this->syncShelfAndBuildService('rolltest_shelf_01', 'آزمون ریاضی تجربی ترکیبی', $records, $questions);

        $created = $service->createOrGetSession($studentId, $shelfId, '2026-12-01', null);
        $this->assertTrue($created['created']);
        $this->assertSame(15, $created['session']['total_questions']);
        $this->assertCount(1, $created['topics']);

        $topic = $created['topics'][0];
        $this->assertSame(951100, $topic['subject_id']);
        $this->assertSame('ریاضی - یازدهم', $topic['lesson']);
        $this->assertSame(15, $topic['auto_count']);
        $this->assertSame(15, $topic['final_count']);
        $this->assertFalse($topic['is_manual']);
        // ONLY native ریاضی تجربی topics (951101, 951102) — NEVER حسابان (952101) or هندسه (952201)
        $this->assertSame([951101, 951102], $topic['topic_ids']);
        $this->assertNotContains(952101, $topic['topic_ids']);
        $this->assertNotContains(952201, $topic['topic_ids']);

        $this->assertSame([
            ['subject_id' => 952100, 'lesson' => 'حسابان', 'count' => 3],
            ['subject_id' => 952200, 'lesson' => 'هندسه', 'count' => 2],
        ], $topic['merged_sources']);

        // Reloading via getSession() returns the exact persisted merged_sources from MySQL
        $reloaded = $service->getSession((int) $created['session']['id']);
        $this->assertCount(1, $reloaded['topics']);
        $this->assertSame($topic['merged_sources'], $reloaded['topics'][0]['merged_sources']);
    }

    /**
     * Scenario 2:
     * تجربی student whose 15 math questions are 100% borrowed (10 حسابان + 5 هندسه, 0 native ریاضی تجربی) ->
     *   - single row mapped to ریاضی (علوم تجربی، یازدهم) [951100]
     *   - auto_count = 15, final_count = 15
     *   - topic_ids = [], topic_labels = [], topic = null (transparent, no foreign branch IDs)
     *   - merged_sources = [حسابان (10), هندسه (5)]
     */
    public function testTajrobiStudentWithOnlyBorrowedMathQuestionsCreatesSingleRiaziRow(): void
    {
        $studentId = $this->createTestStudent(self::TEST_STUDENT_PREFIX . 'تجربی ۲', 11, 'علوم تجربی');

        $records = [];
        $questions = [];
        for ($i = 1; $i <= 10; $i++) {
            $qid = sprintf('rolltest_only_hes_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'ریاضی و فیزیک', 'یازدهم', 'حسابان', 'فصل 2: توابع حسابان');
        }
        for ($i = 1; $i <= 5; $i++) {
            $qid = sprintf('rolltest_only_hen_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'ریاضی و فیزیک', 'یازدهم', 'هندسه', 'فصل 1: دایره هندسه');
        }

        [$service, $shelfId] = $this->syncShelfAndBuildService('rolltest_shelf_02', 'آزمون ریاضی کاملاً قرضی', $records, $questions);

        $created = $service->createOrGetSession($studentId, $shelfId, '2026-12-01', null);
        $this->assertSame(15, $created['session']['total_questions']);
        $this->assertCount(1, $created['topics']);

        $topic = $created['topics'][0];
        $this->assertSame(951100, $topic['subject_id']);
        $this->assertSame('ریاضی - یازدهم', $topic['lesson']);
        $this->assertSame(15, $topic['auto_count']);
        $this->assertSame(15, $topic['final_count']);
        $this->assertSame([], $topic['topic_ids']);
        $this->assertSame([], $topic['topic_labels']);
        $this->assertNull($topic['topic']);
        $this->assertTrue($topic['has_topic']);
        $this->assertSame([
            ['subject_id' => 952100, 'lesson' => 'حسابان', 'count' => 10],
            ['subject_id' => 952200, 'lesson' => 'هندسه', 'count' => 5],
        ], $topic['merged_sources']);
    }

    /**
     * Scenario 3:
     * ریاضی student (grade 11) with the SAME shelf (10 ریاضی تجربی + 3 حسابان + 2 هندسه) + shared شیمی ->
     *   - حسابان (3) and هندسه (2) stay completely separate (`merged_sources = []`)
     *   - ریاضی تجربی (10) stays separate in grade 11 because ریاضی و فیزیک grade 11 has no `ریاضی` node
     *   - shared شیمی (ریاضی و فیزیک 4 + علوم تجربی 2) merges into 1 row "شیمی - یازدهم" [952300] with auto_count=6
     */
    public function testRiyaziStudentKeepsHesabanAndHendeseSeparateAndMergesSharedChemistry(): void
    {
        $studentId = $this->createTestStudent(self::TEST_STUDENT_PREFIX . 'ریاضی ۱', 11, 'ریاضی');

        $records = [];
        $questions = [];
        for ($i = 1; $i <= 10; $i++) {
            $qid = sprintf('rolltest_riy_rt_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'علوم تجربی', 'یازدهم', 'ریاضی', 'فصل 1: هندسه تحلیلی و جبر');
        }
        for ($i = 1; $i <= 3; $i++) {
            $qid = sprintf('rolltest_riy_hes_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'ریاضی و فیزیک', 'یازدهم', 'حسابان', 'فصل 2: توابع حسابان');
        }
        for ($i = 1; $i <= 2; $i++) {
            $qid = sprintf('rolltest_riy_hen_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'ریاضی و فیزیک', 'یازدهم', 'هندسه', 'فصل 1: دایره هندسه');
        }
        // Shared Chemistry: 4 native ریاضی + 2 borrowed تجربی
        for ($i = 1; $i <= 4; $i++) {
            $qid = sprintf('rolltest_riy_ch_r_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'ریاضی و فیزیک', 'یازدهم', 'شیمی', 'فصل 1: قدر هدایای زمینی');
        }
        for ($i = 1; $i <= 2; $i++) {
            $qid = sprintf('rolltest_riy_ch_t_%02d', $i);
            $records[] = ['_id' => $qid, 'docType' => 'Question'];
            $questions[$qid] = $this->makeQuestion($qid, 'علوم تجربی', 'یازدهم', 'شیمی', 'فصل 1: قدر هدایای زمینی');
        }

        [$service, $shelfId] = $this->syncShelfAndBuildService('rolltest_shelf_03', 'آزمون رشته ریاضی', $records, $questions);

        $created = $service->createOrGetSession($studentId, $shelfId, '2026-12-01', null);
        $this->assertSame(21, $created['session']['total_questions']);
        $this->assertCount(4, $created['topics']);

        $bySubjectId = [];
        foreach ($created['topics'] as $t) {
            $bySubjectId[(int) $t['subject_id']] = $t;
        }

        // حسابان & هندسه stay separate
        $this->assertArrayHasKey(952100, $bySubjectId);
        $this->assertSame(3, $bySubjectId[952100]['auto_count']);
        $this->assertSame([], $bySubjectId[952100]['merged_sources']);

        $this->assertArrayHasKey(952200, $bySubjectId);
        $this->assertSame(2, $bySubjectId[952200]['auto_count']);
        $this->assertSame([], $bySubjectId[952200]['merged_sources']);

        // ریاضی تجربی stays separate for grade 11 ریاضی student so admin can decide
        $this->assertArrayHasKey(951100, $bySubjectId);
        $this->assertSame(10, $bySubjectId[951100]['auto_count']);
        $this->assertSame([], $bySubjectId[951100]['merged_sources']);

        // Shared شیمی merged cleanly into ریاضی شیمی [952300]
        $this->assertArrayHasKey(952300, $bySubjectId);
        $this->assertSame(6, $bySubjectId[952300]['auto_count']);
        $this->assertSame([952301], $bySubjectId[952300]['topic_ids']);
        $this->assertSame([
            ['subject_id' => 951300, 'lesson' => 'شیمی (علوم تجربی)', 'count' => 2],
        ], $bySubjectId[952300]['merged_sources']);
    }

    /**
     * Scenario 4:
     * Recalculate (`recalculateSessionTopics`) runs the same rollup logic on auto rows
     * while preserving admin-edited rows (`is_manual = true`) untouched without spawning duplicate borrowed rows.
     */
    public function testRecalculateAppliesRollupAndPreservesManualRows(): void
    {
        $studentId = $this->createTestStudent(self::TEST_STUDENT_PREFIX . 'تجربی بازمحاسبه', 11, 'تجربی');

        $records = [
            ['_id' => 'rolltest_rc_rt_1', 'docType' => 'Question'],
            ['_id' => 'rolltest_rc_hes_1', 'docType' => 'Question'],
            ['_id' => 'rolltest_rc_hen_1', 'docType' => 'Question'],
            ['_id' => 'rolltest_rc_phy_t', 'docType' => 'Question'],
            ['_id' => 'rolltest_rc_phy_r', 'docType' => 'Question'],
        ];
        $questions = [
            'rolltest_rc_rt_1'  => $this->makeQuestion('rolltest_rc_rt_1', 'علوم تجربی', 'یازدهم', 'ریاضی', 'فصل 1: هندسه تحلیلی و جبر'),
            'rolltest_rc_hes_1' => $this->makeQuestion('rolltest_rc_hes_1', 'ریاضی و فیزیک', 'یازدهم', 'حسابان', 'فصل 2: توابع حسابان'),
            'rolltest_rc_hen_1' => $this->makeQuestion('rolltest_rc_hen_1', 'ریاضی و فیزیک', 'یازدهم', 'هندسه', 'فصل 1: دایره هندسه'),
            'rolltest_rc_phy_t' => $this->makeQuestion('rolltest_rc_phy_t', 'علوم تجربی', 'یازدهم', 'فیزیک', 'فصل 1: الکتریسیته ساکن'),
            'rolltest_rc_phy_r' => $this->makeQuestion('rolltest_rc_phy_r', 'ریاضی و فیزیک', 'یازدهم', 'فیزیک', 'فصل 1: الکتریسیته ساکن'),
        ];

        [$service, $shelfId] = $this->syncShelfAndBuildService('rolltest_shelf_04', 'آزمون بازمحاسبه تجربی', $records, $questions);

        $created = $service->createOrGetSession($studentId, $shelfId, '2026-12-01', null);
        $sessionId = (int) $created['session']['id'];
        $this->assertCount(2, $created['topics']);

        // Admin manually edits ریاضی (final_count = 10, is_manual = true) and keeps فیزیک as auto (is_manual = false)
        $service->updateSessionTopics($sessionId, [
            [
                'subject_id'  => 951100,
                'topic_ids'   => [951101],
                'auto_count'  => 3,
                'final_count' => 10,
                'is_manual'   => true,
            ],
            [
                'subject_id'  => 951400,
                'topic_ids'   => [951401],
                'auto_count'  => 1,
                'final_count' => 1,
                'is_manual'   => false,
            ],
        ]);

        // Recalculate:
        //   - ریاضی (is_manual = true) MUST keep final_count = 10 and NOT spawn separate حسابان / هندسه rows!
        //   - فیزیک (is_manual = false) MUST be recalculated with rollup -> auto_count = 2 and merged_sources = [فیزیک (ریاضی و فیزیک)]
        $recalc = $service->recalculateSessionTopics($sessionId);
        $this->assertCount(2, $recalc['topics']);

        $bySid = [];
        foreach ($recalc['topics'] as $t) {
            $bySid[(int) $t['subject_id']] = $t;
        }

        $this->assertArrayHasKey(951100, $bySid);
        $this->assertTrue($bySid[951100]['is_manual']);
        $this->assertSame(10, $bySid[951100]['final_count']);

        $this->assertArrayHasKey(951400, $bySid);
        $this->assertFalse($bySid[951400]['is_manual']);
        $this->assertSame(2, $bySid[951400]['auto_count']);
        $this->assertSame(2, $bySid[951400]['final_count']);
        $this->assertSame([
            ['subject_id' => 952400, 'lesson' => 'فیزیک (ریاضی و فیزیک)', 'count' => 1],
        ], $bySid[951400]['merged_sources']);
    }

    /**
     * Scenario 5:
     * Pure unit test on SubjectRollupResolver ensuring انسانی and متوسطه ۱ students
     * receive zero unintended merges and always get `merged_sources = []`.
     */
    public function testEnsaniAndMiddleSchoolStudentsDoNotMergeUnintentionally(): void
    {
        $resolver = new SubjectRollupResolver($this->curriculumRepo);

        $rawBuckets = [
            [
                'subject_id'       => 952100,
                'lesson'           => 'حسابان - یازدهم',
                'raw_lesson_label' => 'حسابان',
                'grade_label'      => 'یازدهم',
                'group_label'      => 'ریاضی و فیزیک',
                'topic_ids'        => [952101],
                'topic_labels'     => ['فصل 2: توابع حسابان'],
                'auto_count'       => 3,
                'final_count'      => 3,
                'is_manual'        => false,
                'has_topic'        => true,
                'merged_sources'   => [],
            ],
            [
                'subject_id'       => 952200,
                'lesson'           => 'هندسه - یازدهم',
                'raw_lesson_label' => 'هندسه',
                'grade_label'      => 'یازدهم',
                'group_label'      => 'ریاضی و فیزیک',
                'topic_ids'        => [952201],
                'topic_labels'     => ['فصل 1: دایره هندسه'],
                'auto_count'       => 2,
                'final_count'      => 2,
                'is_manual'        => false,
                'has_topic'        => true,
                'merged_sources'   => [],
            ],
        ];

        $ensaniResult = $resolver->apply($rawBuckets, 'انسانی', 11);
        $this->assertCount(2, $ensaniResult);
        $this->assertSame([], $ensaniResult[0]['merged_sources']);
        $this->assertSame([], $ensaniResult[1]['merged_sources']);

        $middleResult = $resolver->apply($rawBuckets, 'راهنمایی', 8);
        $this->assertCount(2, $middleResult);
        $this->assertSame([], $middleResult[0]['merged_sources']);
        $this->assertSame([], $middleResult[1]['merged_sources']);
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @param array<string, array<string, mixed>> $questions
     * @return array{0: ExamSessionService, 1: int}
     */
    private function syncShelfAndBuildService(string $shelfLernitoId, string $shelfName, array $records, array $questions): array
    {
        $fakeClient = new RollupFakeLernitoClient();
        $fakeClient->shelvesByAccount['motevasete2'] = [[
            '_id'          => $shelfLernitoId,
            'name'         => $shelfName,
            'dateCreated'  => '2026-12-01T08:00:00.000Z',
            'dateModified' => '2026-12-01T08:30:00.000Z',
            'records'      => $records,
        ]];
        $fakeClient->questionsById = $questions;

        $syncService = new LernitoSyncService(
            config: new LernitoConfig(
                serviceUrl: 'http://127.0.0.1:3001',
                internalKey: 'test-key',
                accounts: ['motevasete2'],
                sendAccountParam: false,
                batchSize: 100,
                syncTimeoutSeconds: 45,
                ensureTimeoutSeconds: 15,
                batchSleepMs: 0,
                missingCooldownHours: 24,
                missingMaxAttempts: 5,
                syncLockTtlSeconds: 1800,
                refreshDays: 60,
                phpBinary: 'php'
            ),
            client: $fakeClient,
            repository: $this->lernitoRepo,
            launcher: new RollupFakeLauncher(),
            sleeper: static function (int $ms): void {
            }
        );

        $syncService->runSync('motevasete2');
        $shelf = $this->fetchOne('lernito_shelves', ['lernito_id' => $shelfLernitoId]);
        $this->assertNotNull($shelf);

        $service = new ExamSessionService(
            $this->sessionRepo,
            $this->lernitoRepo,
            $this->curriculumRepo,
            $syncService
        );

        return [$service, (int) $shelf['id']];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeQuestion(string $qid, string $group, string $grade, string $lesson, string $chapter): array
    {
        return [
            '_id'      => $qid,
            'type'     => 'multipleChoice',
            'count'    => 1,
            'version'  => 1,
            'question' => "<p>{$qid}</p>",
            'choices'  => ['A', 'B', 'C', 'D'],
            'topics'   => [[
                'segment'     => 'متوسطه 2',
                'group'       => $group,
                'grade'       => $grade,
                'lesson'      => $lesson,
                'chapter'     => $chapter,
                'isMainTopic' => true,
            ]],
        ];
    }

    private function seedCrossFieldCurriculumTree(): void
    {
        $nodes = [
            // Segment: متوسطه 2
            [950000, null, 'متوسطه 2', 1, 1],

            // Branch 1: علوم تجربی -> یازدهم
            [951000, 950000, 'علوم تجربی', 2, 0],
            [951011, 951000, 'یازدهم', 3, 1],
            [951100, 951011, 'ریاضی', 4, 0],
            [951101, 951100, 'فصل 1: هندسه تحلیلی و جبر', 5, 0],
            [951102, 951100, 'فصل 2: هندسه', 5, 1],
            [951300, 951011, 'شیمی', 4, 1],
            [951301, 951300, 'فصل 1: قدر هدایای زمینی', 5, 0],
            [951400, 951011, 'فیزیک', 4, 2],
            [951401, 951400, 'فصل 1: الکتریسیته ساکن', 5, 0],

            // Branch 2: ریاضی و فیزیک -> یازدهم
            [952000, 950000, 'ریاضی و فیزیک', 2, 1],
            [952011, 952000, 'یازدهم', 3, 1],
            [952100, 952011, 'حسابان', 4, 0],
            [952101, 952100, 'فصل 2: توابع حسابان', 5, 0],
            [952200, 952011, 'هندسه', 4, 1],
            [952201, 952200, 'فصل 1: دایره هندسه', 5, 0],
            [952300, 952011, 'شیمی', 4, 2],
            [952301, 952300, 'فصل 1: قدر هدایای زمینی', 5, 0],
            [952400, 952011, 'فیزیک', 4, 3],
            [952401, 952400, 'فصل 1: الکتریسیته ساکن', 5, 0],
        ];

        $stmt = $this->db->prepare(
            'INSERT INTO curriculum_nodes (id, parent_id, label, level, sort_order)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE label = VALUES(label), level = VALUES(level), sort_order = VALUES(sort_order)'
        );
        foreach ($nodes as $n) {
            $stmt->execute($n);
        }
    }

    private function createTestStudent(string $name, int $grade, string $field): int
    {
        $stmt = $this->db->prepare('INSERT INTO students (name, grade, field) VALUES (?, ?, ?)');
        $stmt->execute([$name, $grade, $field]);
        return (int) $this->db->lastInsertId();
    }

    private function applySqlMigration(string $filename): void
    {
        $sql = file_get_contents(dirname(__DIR__, 3) . '/database/migrations/' . $filename);
        if (!is_string($sql) || trim($sql) === '') {
            return;
        }
        foreach (explode(';', $sql) as $statement) {
            $trimmed = trim($statement);
            if ($trimmed === '') {
                continue;
            }
            $lines = array_filter(
                explode("\n", $trimmed),
                static fn (string $l): bool => !str_starts_with(trim($l), '--')
            );
            $clean = trim(implode("\n", $lines));
            if ($clean === '') {
                continue;
            }
            try {
                $this->db->exec($clean);
            } catch (\PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);
                if (!in_array($code, [1060, 1061, 1022, 1826], true)) {
                    throw $e;
                }
            }
        }
    }

    private function cleanupTestRows(): void
    {
        try {
            $prefix = self::TEST_STUDENT_PREFIX . '%';
            $stmt = $this->db->prepare('SELECT id FROM students WHERE name LIKE ?');
            $stmt->execute([$prefix]);
            $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            if ($ids !== []) {
                $in = implode(',', $ids);
                $this->db->exec("DELETE FROM exam_results WHERE student_id IN ({$in})");
                $this->db->exec("DELETE FROM exam_sessions WHERE student_id IN ({$in})");
                $this->db->exec("DELETE FROM student_shelves WHERE student_id IN ({$in})");
                $this->db->exec("DELETE FROM students WHERE id IN ({$in})");
            }
            $this->db->exec("DELETE FROM lernito_shelves WHERE lernito_id LIKE 'rolltest_%'");
            $this->db->exec("DELETE FROM lernito_questions WHERE lernito_id LIKE 'rolltest_%'");
            $this->db->exec('DELETE FROM curriculum_nodes WHERE id >= 950000 AND id < 960000');
        } catch (\Throwable) {
        }
    }
}

final class RollupFakeLernitoClient implements LernitoClientInterface
{
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $shelvesByAccount = [];

    /** @var array<string, array<string, mixed>> */
    public array $questionsById = [];

    public function fetchShelves(string $account, bool $force = true, ?int $timeoutSeconds = null): array
    {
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
        $answers = [];
        foreach ($this->shelvesByAccount[$account] ?? [] as $shelf) {
            if ((string) ($shelf['_id'] ?? '') !== $shelfId) {
                continue;
            }
            foreach ($shelf['records'] ?? [] as $rec) {
                $qid = (string) ($rec['_id'] ?? '');
                if ($qid !== '') {
                    $answers[] = ['_id' => $qid, 'answerKey' => 1, 'choices' => ['A', 'B', 'C', 'D']];
                }
            }
        }
        return $answers;
    }
}

final class RollupFakeLauncher implements LernitoSyncJobLauncherInterface
{
    public function launch(array $accounts, array $options): void
    {
    }
}
