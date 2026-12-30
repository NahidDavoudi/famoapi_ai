<?php

declare(strict_types=1);

namespace Tests\Modules\ExamBuilder;

use App\Core\ApiException;
use App\Core\Authorization;
use App\Modules\ExamBuilder\ExamBuilderService;
use App\Modules\Lernito\LernitoClientInterface;
use App\Modules\Lernito\LernitoConfig;
use App\Modules\Lernito\LernitoRepository;
use App\Modules\Lernito\LernitoShelfContentService;
use App\Modules\Mcp\McpWriteMiddleware;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class ExamBuilderServiceTest extends TestCase
{
    private PDO $pdo;

    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envBackup = [
            'MCP_WRITE_SERVICE_KEY' => $_ENV['MCP_WRITE_SERVICE_KEY'] ?? null,
            'MCP_SERVICE_KEY'       => $_ENV['MCP_SERVICE_KEY'] ?? null,
            'MCP_IP_ALLOWLIST'      => $_ENV['MCP_IP_ALLOWLIST'] ?? null,
        ];

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->createSchema($this->pdo);
        $this->seedBank($this->pdo);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $k => $v) {
            if ($v === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $v;
            }
        }
    }

    public function testListFacetsDrilldownPersianNormalizationAndCounts(): void
    {
        $svc = new ExamBuilderService($this->pdo);

        // Search with Arabic yeh/kaf to verify Persian normalization
        $lessons = $svc->listFacets([
            'level'      => 'lesson',
            'q'          => 'فيزيك',
            'student_id' => 1,
        ]);

        $this->assertSame('lesson', $lessons['level']);
        $this->assertSame(1, $lessons['total_matched']);
        $item = $lessons['items'][0];
        $this->assertSame('فیزیک', $item['value']);
        // Descriptive (q_desc) & buggy (q_bug_hard) & bug-reported (q_bugrep) excluded by default.
        // Remaining Physics MCQ units for 12th/علوم تجربی:
        // q1 (easy=0, keyed, seen), q2 (easy=0, unkeyed), q3 (med=2, unkeyed), q4 (med=2, unkeyed),
        // q5 (hard=4, unkeyed), q_multi part 0 (easy=0, unkeyed), q_multi part 1 (hard=4, unkeyed)
        // Total = 7; easy = 3, medium = 2, hard = 2, keyed = 1, unseen = 6.
        $this->assertSame(7, $item['total']);
        $this->assertSame(3, $item['easy']);
        $this->assertSame(2, $item['medium']);
        $this->assertSame(2, $item['hard']);
        $this->assertSame(1, $item['keyed_total']);
        $this->assertSame(6, $item['unseen_total']);
        $this->assertTrue($item['has_children']);

        // Drill down lesson -> chapter -> subject0 -> subject1
        $chapters = $svc->listFacets([
            'level'      => 'chapter',
            'lesson'     => 'فیزیک',
            'student_id' => 1,
        ]);
        $this->assertGreaterThanOrEqual(2, count($chapters['items']));

        $sub0 = $svc->listFacets([
            'level'      => 'subject0',
            'lesson'     => 'فیزیک',
            'chapter'    => 'حرکت بر خط راست',
            'student_id' => 1,
        ]);
        $this->assertSame('سینماتیک', $sub0['items'][0]['value']);

        $sub1 = $svc->listFacets([
            'level'      => 'subject1',
            'lesson'     => 'فیزیک',
            'chapter'    => 'حرکت بر خط راست',
            'subject0'   => 'سینماتیک',
            'student_id' => 1,
        ]);
        $labels = array_column($sub1['items'], 'value');
        $this->assertContains('سرعت ثابت', $labels);
        $this->assertContains('شتاب ثابت', $labels);
    }

    public function testPreviewDeterminismDeduplicationAndPerRowRelaxFlag(): void
    {
        $svc = new ExamBuilderService($this->pdo);

        // Two overlapping rows: row 0 asks for 2 Chemistry (available=2), row 1 asks for 3 Physics (all hard=3 -> shortage, can_relax=true)
        $payload = [
            'title'      => 'آزمون آزمایشی',
            'student_id' => 1,
            'exam_date'  => '2026-12-20',
            'rows'       => [
                [
                    'lesson' => 'شیمی',
                    'count'  => 2,
                ],
                [
                    'lesson'         => 'فیزیک',
                    'count'          => 3,
                    'difficulty_mix' => ['hard' => 3],
                ],
                [
                    'lesson' => 'ادبیات',
                    'count'  => 2,
                ],
            ],
            'options' => [
                'seed'                    => 12345,
                'exclude_seen_by_student' => true,
                'exclude_bug_reported'    => true,
                'require_answer_key'      => false,
                'shortage_strategy'       => 'warn_only',
            ],
        ];

        $p1 = $svc->preview($payload);
        $p2 = $svc->preview($payload);
        $this->assertSame($p1['selected_units'], $p2['selected_units'], 'Same seed must produce identical selection');

        // Chemistry row (0) has NO shortage and MUST NOT have can_relax leaked from row 1!
        $this->assertFalse($p1['rows_report'][0]['can_relax']);
        $this->assertSame(2, $p1['rows_report'][0]['selected_count']);

        // Physics row (1): only 2 hard units available (q5 + q_multi part 1), so shortage=1 & can_relax=true
        $this->assertTrue($p1['rows_report'][1]['can_relax']);
        $this->assertSame(2, $p1['rows_report'][1]['selected_count']);
        $this->assertSame(1, $p1['rows_report'][1]['shortage_count']);
        $this->assertSame(1, $p1['rows_report'][1]['excluded_seen']); // q1 excluded

        // Literature row (2): 0 available -> ZERO_AVAILABLE
        $this->assertSame(0, $p1['rows_report'][2]['selected_count']);
        $this->assertFalse($p1['rows_report'][2]['can_relax']);

        $codes = array_column($p1['warnings'], 'code');
        $this->assertContains('SEEN_QUESTIONS_EXCLUDED', $codes);
        $this->assertContains('ROW_SHORTAGE_DIFFICULTY', $codes);
        $this->assertContains('ROW_SHORTAGE_TOTAL', $codes);
        $this->assertContains('ZERO_AVAILABLE', $codes);
        $this->assertContains('KEYS_PENDING_FETCH', $codes);
        $this->assertTrue($p1['summary']['can_relax_difficulty']);

        // Now explicitly approve relax_difficulty -> borrows 1 adjacent medium unit for Physics row 1
        $payloadRelax = $payload;
        $payloadRelax['options']['shortage_strategy'] = 'relax_difficulty';
        $pr = $svc->preview($payloadRelax);
        $this->assertSame(3, $pr['rows_report'][1]['selected_count']);
        $this->assertSame(1, $pr['rows_report'][1]['borrowed_count']);
        $this->assertSame(1, $pr['summary']['borrowed_total']);
        $relaxCodes = array_column($pr['warnings'], 'code');
        $this->assertContains('RELAXED_DIFFICULTY_USED', $relaxCodes);

        $borrowedUnits = array_values(array_filter(
            $pr['selected_units'],
            static fn (array $u): bool => $u['borrowed_from'] !== null
        ));
        $this->assertCount(1, $borrowedUnits);
        $this->assertSame('hard', $borrowedUnits[0]['requested_tier']);
        $this->assertSame('medium', $borrowedUnits[0]['borrowed_from']);
    }

    public function testPreviewDedupesOverlappingRowsAndIncludesBugReportedWarning(): void
    {
        $svc = new ExamBuilderService($this->pdo);

        $p = $svc->preview([
            'rows' => [
                ['lesson' => 'فیزیک', 'chapter' => 'حرکت بر خط راست', 'count' => 4],
                ['lesson' => 'فیزیک', 'count' => 6],
            ],
            'options' => [
                'exclude_seen_by_student' => false,
                'exclude_bug_reported'    => false,
                'seed'                    => 77,
            ],
        ]);

        $unitKeys = array_column($p['selected_units'], 'unit_key');
        $this->assertSame(count($unitKeys), count(array_unique($unitKeys)), 'No duplicate unit_keys allowed across overlapping rows');
        $this->assertSame(8, count($unitKeys)); // 7 clean + 1 bug_reported (q_bugrep)
        $codes = array_column($p['warnings'], 'code');
        $this->assertContains('BUG_REPORTED_INCLUDED', $codes);
    }

    public function testPreviewRejectsDifficultyMixExceedingCount(): void
    {
        $svc = new ExamBuilderService($this->pdo);
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        $svc->preview([
            'rows' => [
                ['lesson' => 'فیزیک', 'count' => 2, 'difficulty_mix' => ['easy' => 2, 'hard' => 1]],
            ],
        ]);
    }

    public function testCreateFinalizeGreedySetCoverKeySyncAndSyncIsolation(): void
    {
        // Source shelf topology for unkeyed Physics questions q2, q3, q4, q5, q_multi:
        // - shelf 101 ('s_big', motevasete2, origin='lernito'): covers q2, q3, q4, q5 (4 questions)
        // - shelf 102 ('s_small1', motevasete2, origin='lernito'): covers q2, q3 (2 questions)
        // - shelf 103 ('s_multi', motevasete2, origin='lernito'): covers q_multi (1 question)
        // Greedy set-cover MUST fetch ONLY s_big + s_multi (2 calls), skipping s_small1!
        $fakeClient = new ExamBuilderFakeLernitoClient([
            's_big' => [
                ['_id' => 'q2', 'answerKey' => 2, 'choices' => ['1', '2', '3', '4'], 'answer' => '<p>ans2</p>'],
                ['_id' => 'q3', 'answerKey' => 1, 'choices' => ['1', '2', '3', '4']],
                ['_id' => 'q4', 'answerKey' => 4, 'choices' => ['1', '2', '3', '4']],
                ['_id' => 'q5', 'answerKey' => 3, 'choices' => ['1', '2', '3', '4']],
            ],
            's_small1' => [
                ['_id' => 'q2', 'answerKey' => 2, 'choices' => ['1', '2', '3', '4']],
            ],
            's_multi' => [
                [
                    '_id'          => 'q_multi',
                    'subQuestions' => [
                        ['answerKey' => 1, 'choices' => ['1', '2', '3', '4']],
                        ['answerKey' => 3, 'choices' => ['1', '2', '3', '4']],
                    ],
                ],
            ],
        ]);

        $svc = new ExamBuilderService($this->pdo, $fakeClient);
        $exam = $svc->createExam([
            'title'               => 'آزمون فیزیک جامع',
            'student_id'          => 1,
            'exam_date'           => '2026-12-22',
            'assign_to_student'   => true,
            'create_exam_session' => true,
            'create_online_exam'  => true,
            'online_exam_mode'    => 'both',
            'duration_minutes'    => 30,
            'rows'                => [['lesson' => 'فیزیک', 'count' => 6]],
            'options'             => [
                'seed'                    => 99,
                'exclude_seen_by_student' => true, // excludes q1 (the only pre-keyed one)
                'exclude_bug_reported'    => true,
                'require_answer_key'      => false,
            ],
        ], 5, 'mcp', true);

        $this->assertSame('finalized', $exam['status']);
        $this->assertSame('mcp', $exam['created_via']);
        $this->assertNotNull($exam['shelf_id']);
        $this->assertNotNull($exam['exam_session_id']);
        $this->assertNotNull($exam['online_exam_id']);

        // Verify local shelf isolation properties
        $shelfRow = $this->pdo->query('SELECT * FROM lernito_shelves WHERE id = ' . (int) $exam['shelf_id'])->fetch();
        $this->assertSame('generated', $shelfRow['origin']);
        $this->assertSame('famo_local', $shelfRow['account']);
        $this->assertMatchesRegularExpression('/^famo_gen_[0-9a-f]{16}$/', (string) $shelfRow['lernito_id']);

        // Verify multipart sub_parts_json preserved
        $sqRows = $this->pdo->query('SELECT question_lernito_id, sub_parts_json FROM lernito_shelf_questions WHERE shelf_id = ' . (int) $exam['shelf_id'])->fetchAll();
        $multiSubParts = array_column(
            array_filter($sqRows, static fn (array $r): bool => $r['question_lernito_id'] === 'q_multi'),
            'sub_parts_json'
        );
        sort($multiSubParts);
        $this->assertSame(['[0]', '[1]'], $multiSubParts);

        // Verify student_shelves, exam_sessions, online_exams & assignment created
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM student_shelves WHERE shelf_id = ' . (int) $exam['shelf_id'])->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM exam_sessions WHERE id = ' . (int) $exam['exam_session_id'])->fetchColumn());
        $this->assertSame(6, (int) $this->pdo->query('SELECT COUNT(*) FROM exam_session_questions WHERE exam_session_id = ' . (int) $exam['exam_session_id'])->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM online_exams WHERE id = ' . (int) $exam['online_exam_id'])->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM online_exam_assignments WHERE online_exam_id = ' . (int) $exam['online_exam_id'])->fetchColumn());

        // Verify greedy set-cover called ONLY s_big and s_multi (NOT s_small1, NOT generated shelf!)
        $this->assertSame(['s_big', 's_multi'], $fakeClient->fetchedShelves);
        $this->assertSame(5, $exam['answer_sync']['keys_fetched_now']);
        $this->assertSame(2, $exam['answer_sync']['shelves_fetched_count']);
        $this->assertSame(0, $exam['answer_sync']['keys_still_missing']);

        // Every selected unit now has has_answer_key=true and DB row updated
        foreach ($exam['selected_units'] as $u) {
            $this->assertTrue($u['has_answer_key']);
        }
        $q2Key = json_decode((string) $this->pdo->query("SELECT answer_key_json FROM lernito_questions WHERE lernito_id = 'q2'")->fetchColumn(), true);
        $this->assertSame(1, $q2Key['answer']); // 1-based 2 -> 0-based 1

        $scRow = $this->pdo->query('SELECT answer_key_count, answers_synced_at, fetched_at, effective_question_count FROM lernito_shelf_content WHERE shelf_id = ' . (int) $exam['shelf_id'])->fetch();
        $this->assertSame(5, (int) $scRow['answer_key_count']);
        $this->assertNotNull($scRow['answers_synced_at']);
        $this->assertNotNull($scRow['fetched_at']);
        $this->assertSame(6, (int) $scRow['effective_question_count']);

        // LernitoRepository::deactivateMissingShelves MUST NOT touch generated shelves
        $repo = new LernitoRepository($this->pdo);
        $repo->deactivateMissingShelves('motevasete2', ['s_big']);
        $genActive = (int) $this->pdo->query('SELECT is_active FROM lernito_shelves WHERE id = ' . (int) $exam['shelf_id'])->fetchColumn();
        $this->assertSame(1, $genActive);

        // LernitoShelfContentService::prepare() on generated shelf makes ZERO upstream calls
        $zeroCallClient = new ExamBuilderFakeLernitoClient([]);
        $contentSvc = new LernitoShelfContentService(
            $repo,
            null,
            null,
            $zeroCallClient,
            $zeroCallClient,
            new LernitoConfig('http://127.0.0.1:9999', 'test-key', ['motevasete2'], true, 50, 10, 5, 0, 24, 5, 1800, 60, 'php')
        );
        $contentPayload = $contentSvc->prepare((int) $exam['shelf_id'], false);
        $this->assertSame([], $zeroCallClient->fetchedShelves);
        $this->assertSame(0, $contentPayload['fetched_this_call']['questions']);
        $this->assertFalse($contentPayload['fetched_this_call']['answers']);

        // Explicit refresh on generated shelf MUST throw 422 GENERATED_SHELF_NOT_REFRESHABLE
        try {
            $contentSvc->refresh((int) $exam['shelf_id']);
            $this->fail('Expected GENERATED_SHELF_NOT_REFRESHABLE exception');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertSame('GENERATED_SHELF_NOT_REFRESHABLE', $e->getErrorCode());
        }
    }

    public function testUpstreamKeySyncFailureKeepsExamAndRecordsPartialWarning(): void
    {
        $failingClient = new ExamBuilderFakeLernitoClient([], ['s_big', 's_multi']);
        $svc = new ExamBuilderService($this->pdo, $failingClient);

        $exam = $svc->createExam([
            'title'      => 'آزمون با خطای موقت لرنیتو',
            'student_id' => 1,
            'rows'       => [['lesson' => 'فیزیک', 'count' => 2]],
            'options'    => ['seed' => 5],
        ], 1, 'panel', true);

        $this->assertSame('finalized', $exam['status']);
        $this->assertNotNull($exam['shelf_id']);
        $this->assertGreaterThan(0, $exam['answer_sync']['keys_still_missing']);
        $this->assertNotEmpty($exam['answer_sync']['errors']);
        $codes = array_column($exam['warnings'], 'code');
        $this->assertContains('ANSWER_KEYS_PARTIAL', $codes);
    }

    public function testReplaceQuestionAndArchiveGuards(): void
    {
        $svc = new ExamBuilderService($this->pdo);
        $draft = $svc->createExam([
            'title'      => 'پیش‌نویس جایگزینی',
            'student_id' => 1,
            'rows'       => [['lesson' => 'فیزیک', 'count' => 2]],
            'options'    => ['seed' => 11],
        ], 1, 'panel', false);

        $oldKey = $draft['selected_units'][0]['unit_key'];
        $updated = $svc->replaceQuestion((int) $draft['id'], 1);
        $newKey = $updated['selected_units'][0]['unit_key'];
        $this->assertNotSame($oldKey, $newKey);

        $allKeys = array_column($updated['selected_units'], 'unit_key');
        $this->assertSame(count($allKeys), count(array_unique($allKeys)));

        // Archive draft succeeds
        $arch = $svc->archiveExam((int) $draft['id']);
        $this->assertTrue($arch['archived']);

        // Finalize another exam and verify replace + archive throw 422
        $fin = $svc->createExam([
            'title'   => 'آزمون نهایی',
            'rows'    => [['lesson' => 'شیمی', 'count' => 1]],
            'options' => ['seed' => 3, 'fetch_missing_keys_on_finalize' => false],
        ], 1, 'panel', true);

        try {
            $svc->replaceQuestion((int) $fin['id'], 1);
            $this->fail('Expected EXAM_NOT_DRAFT');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertSame('EXAM_NOT_DRAFT', $e->getErrorCode());
        }

        try {
            $svc->archiveExam((int) $fin['id']);
            $this->fail('Expected EXAM_ALREADY_FINALIZED');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertSame('EXAM_ALREADY_FINALIZED', $e->getErrorCode());
        }
    }

    public function testMcpWriteMiddlewareSecurityAndInternalRbac(): void
    {
        $mw = new McpWriteMiddleware();
        $okHandler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withStatus(200);
            }
        };
        $factory = new ServerRequestFactory();

        // 1. Reject GET -> 405
        $resGet = $mw->process($factory->createServerRequest('GET', '/api/v1/mcp-write/exam-builder/preview'), $okHandler);
        $this->assertSame(405, $resGet->getStatusCode());

        // 2. Fail closed when MCP_WRITE_SERVICE_KEY is empty -> 500
        $_ENV['MCP_WRITE_SERVICE_KEY'] = '';
        $_ENV['MCP_SERVICE_KEY'] = 'read-key-123456';
        $resEmpty = $mw->process($factory->createServerRequest('POST', '/api/v1/mcp-write/exam-builder/preview'), $okHandler);
        $this->assertSame(500, $resEmpty->getStatusCode());

        // 3. Reject reusing read-only MCP_SERVICE_KEY -> 500
        $_ENV['MCP_WRITE_SERVICE_KEY'] = 'read-key-123456';
        $resSame = $mw->process(
            $factory->createServerRequest('POST', '/api/v1/mcp-write/exam-builder/preview')->withHeader('X-Mcp-Write-Key', 'read-key-123456'),
            $okHandler
        );
        $this->assertSame(500, $resSame->getStatusCode());

        // 4. Reject missing / wrong X-Mcp-Write-Key -> 401
        $_ENV['MCP_WRITE_SERVICE_KEY'] = 'write-key-abcdef';
        $resMissing = $mw->process($factory->createServerRequest('POST', '/api/v1/mcp-write/exam-builder/preview'), $okHandler);
        $this->assertSame(401, $resMissing->getStatusCode());

        $resWrong = $mw->process(
            $factory->createServerRequest('POST', '/api/v1/mcp-write/exam-builder/preview')->withHeader('X-Mcp-Write-Key', 'wrong'),
            $okHandler
        );
        $this->assertSame(401, $resWrong->getStatusCode());

        // 5. Valid distinct write key POST -> 200 with no-store header
        $resOk = $mw->process(
            $factory->createServerRequest('POST', '/api/v1/mcp-write/exam-builder/preview')->withHeader('X-Mcp-Write-Key', 'write-key-abcdef'),
            $okHandler
        );
        $this->assertSame(200, $resOk->getStatusCode());
        $this->assertStringContainsString('no-store', $resOk->getHeaderLine('Cache-Control'));

        // 6. RBAC rule 'internal' strictly limits Exam Builder UI/API to admin + internal_manager
        $internalRule = Authorization::getRule('internal');
        $this->assertNotNull($internalRule);
        $this->assertSame(['admin', 'internal_manager'], $internalRule['roles']);
    }

    private function createSchema(PDO $db): void
    {
        $db->exec("
            CREATE TABLE students (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                grade INTEGER NOT NULL,
                field TEXT
            );
            CREATE TABLE lernito_shelves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                lernito_id TEXT NOT NULL UNIQUE,
                account TEXT NOT NULL,
                origin TEXT NOT NULL DEFAULT 'lernito',
                name TEXT NOT NULL,
                display_name TEXT,
                record_count INTEGER DEFAULT 0,
                records_hash TEXT,
                remote_records_hash TEXT,
                is_active INTEGER DEFAULT 1,
                missing_since TEXT,
                lernito_created_at TEXT,
                lernito_modified_at TEXT,
                last_synced_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE lernito_shelf_questions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                shelf_id INTEGER NOT NULL,
                question_lernito_id TEXT NOT NULL,
                position INTEGER NOT NULL,
                doc_type TEXT DEFAULT 'Question',
                sub_parts_json TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE lernito_shelf_content (
                shelf_id INTEGER PRIMARY KEY,
                records_hash TEXT,
                fetched_at TEXT,
                fetch_locked_at TEXT,
                fetch_lock_token TEXT,
                questions_ready_at TEXT,
                answers_synced_at TEXT,
                question_count INTEGER DEFAULT 0,
                effective_question_count INTEGER,
                answer_key_count INTEGER DEFAULT 0,
                missing_question_count INTEGER DEFAULT 0,
                last_error TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE lernito_questions (
                id INTEGER PRIMARY KEY,
                lernito_id TEXT NOT NULL UNIQUE,
                source_account TEXT DEFAULT 'motevasete2',
                question_type TEXT DEFAULT 'multipleChoice',
                is_multipart INTEGER DEFAULT 0,
                is_descriptive INTEGER DEFAULT 0,
                part_count INTEGER DEFAULT 1,
                difficulty INTEGER,
                question_html TEXT DEFAULT '',
                choices_json TEXT,
                sub_questions_json TEXT,
                topics_json TEXT,
                primary_segment TEXT,
                primary_group TEXT,
                primary_grade TEXT,
                primary_lesson TEXT,
                primary_chapter TEXT,
                primary_subject TEXT,
                primary_ref_kind TEXT,
                primary_ref_type TEXT,
                primary_ref_year INTEGER,
                is_buggy INTEGER DEFAULT 0,
                has_bug_report INTEGER DEFAULT 0,
                num_of_expand INTEGER,
                exam_score REAL,
                answer_key_json TEXT,
                answer_html TEXT,
                answer_synced_at TEXT,
                raw_json TEXT
            );
            CREATE TABLE lernito_question_parts (
                id INTEGER PRIMARY KEY,
                question_id INTEGER NOT NULL,
                part_index INTEGER NOT NULL,
                part_type TEXT DEFAULT 'multipleChoice',
                is_descriptive INTEGER DEFAULT 0,
                difficulty INTEGER,
                segment TEXT,
                grade TEXT,
                group_name TEXT,
                lesson TEXT,
                chapter TEXT,
                subject TEXT,
                subject1 TEXT,
                subject2 TEXT,
                branch_string TEXT,
                has_topic INTEGER DEFAULT 1,
                topics_json TEXT
            );
            CREATE TABLE student_shelves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                student_id INTEGER NOT NULL,
                shelf_id INTEGER NOT NULL,
                assigned_by_user_id INTEGER,
                assigned_at TEXT,
                created_at TEXT,
                updated_at TEXT,
                UNIQUE (student_id, shelf_id)
            );
            CREATE TABLE exam_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                student_id INTEGER NOT NULL,
                shelf_id INTEGER NOT NULL,
                exam_date TEXT NOT NULL,
                shelf_name_snapshot TEXT,
                shelf_account_snapshot TEXT,
                total_questions INTEGER DEFAULT 0,
                skipped_descriptive INTEGER DEFAULT 0,
                missing_question_count INTEGER DEFAULT 0,
                is_incomplete INTEGER DEFAULT 0,
                has_unclassified_topics INTEGER DEFAULT 0,
                created_by_user_id INTEGER,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE exam_session_questions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                exam_session_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                question_lernito_id TEXT NOT NULL,
                doc_type TEXT DEFAULT 'Question',
                sub_parts_json TEXT,
                created_at TEXT
            );
            CREATE TABLE online_exams (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                exam_date TEXT NOT NULL,
                source_type TEXT NOT NULL,
                allowed_mode TEXT NOT NULL,
                shelf_id INTEGER,
                question_count INTEGER DEFAULT 0,
                choice_count INTEGER DEFAULT 4,
                duration_minutes INTEGER,
                answers_released INTEGER DEFAULT 0,
                created_by INTEGER,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE online_exam_assignments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                online_exam_id INTEGER NOT NULL,
                student_id INTEGER NOT NULL,
                status TEXT NOT NULL,
                exam_session_id INTEGER,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE generated_exams (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                student_id INTEGER,
                exam_date TEXT NOT NULL,
                created_via TEXT NOT NULL DEFAULT 'panel',
                created_by_user_id INTEGER,
                status TEXT NOT NULL DEFAULT 'draft',
                shelf_id INTEGER,
                exam_session_id INTEGER,
                online_exam_id INTEGER,
                blueprint_json TEXT NOT NULL,
                selection_options_json TEXT NOT NULL,
                selected_units_json TEXT NOT NULL,
                warnings_json TEXT NOT NULL,
                answer_sync_json TEXT,
                requested_count INTEGER NOT NULL DEFAULT 0,
                actual_count INTEGER NOT NULL DEFAULT 0,
                difficulty_index REAL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            );
        ");
    }

    private function seedBank(PDO $db): void
    {
        $db->exec("
            INSERT INTO students (id, name, grade, field) VALUES (1, 'سارا رضایی', 12, 'تجربی');

            INSERT INTO lernito_shelves (id, lernito_id, account, origin, name, is_active) VALUES
                (101, 's_big',    'motevasete2', 'lernito', 'شلف بزرگ', 1),
                (102, 's_small1', 'motevasete2', 'lernito', 'شلف کوچک', 1),
                (103, 's_multi',  'motevasete2', 'lernito', 'شلف چندبخشی', 1);

            INSERT INTO lernito_questions
                (id, lernito_id, question_type, is_multipart, is_descriptive, difficulty, question_html, choices_json,
                 primary_grade, primary_group, primary_lesson, primary_ref_kind, primary_ref_type, primary_ref_year,
                 is_buggy, has_bug_report, answer_key_json, answer_synced_at, raw_json)
            VALUES
                (1, 'q1', 'multipleChoice', 0, 0, 0, '<p>سؤال آسان ۱</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Exam', 'کنکور سراسری', 1402, 0, 0, '{\"answer\":0,\"sub_questions\":[]}', '2026-12-01 10:00:00', '{}'),
                (2, 'q2', 'multipleChoice', 0, 0, 0, '<p>سؤال آسان ۲</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Exam', 'علوی', 1401, 0, 0, NULL, NULL, '{}'),
                (3, 'q3', 'multipleChoice', 0, 0, 2, '<p>سؤال متوسط ۳</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Exam', 'امتحان نهایی', 1403, 0, 0, NULL, NULL, '{}'),
                (4, 'q4', 'multipleChoice', 0, 0, 2, '<p>سؤال متوسط ۴</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Authored', 'تالیفی', 1400, 0, 0, NULL, NULL, '{}'),
                (5, 'q5', 'multipleChoice', 0, 0, 4, '<p>سؤال سخت ۵</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Exam', 'کنکور سراسری', 1403, 0, 0, NULL, NULL, '{}'),
                (6, 'q_multi', 'multipleChoice', 1, 0, 0, '<p>متن مشترک</p>', NULL, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Exam', 'کنکور سراسری', 1402, 0, 0, NULL, NULL, '{}'),
                (7, 'q_desc', 'descriptive', 0, 1, 2, '<p>تشریحی</p>', NULL, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Exam', 'امتحان نهایی', 1402, 0, 0, NULL, NULL, '{}'),
                (8, 'q_bug', 'multipleChoice', 0, 0, 4, '<p>باگ قطعی</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Authored', 'تالیفی', 1401, 1, 0, NULL, NULL, '{}'),
                (9, 'q_bugrep', 'multipleChoice', 0, 0, 2, '<p>گزارش باگ</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'فیزیک', 'Authored', 'تالیفی', 1401, 0, 1, NULL, NULL, '{}'),
                (10, 'qc1', 'multipleChoice', 0, 0, 0, '<p>شیمی ۱</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'شیمی', 'Exam', 'کنکور سراسری', 1402, 0, 0, NULL, NULL, '{}'),
                (11, 'qc2', 'multipleChoice', 0, 0, 2, '<p>شیمی ۲</p>', '[\"1\",\"2\",\"3\",\"4\"]', 'دوازدهم', 'علوم تجربی', 'شیمی', 'Exam', 'علوی', 1401, 0, 0, NULL, NULL, '{}');

            INSERT INTO lernito_question_parts
                (id, question_id, part_index, part_type, is_descriptive, difficulty, grade, group_name, lesson, chapter, subject, subject1)
            VALUES
                (1, 1, 0, 'multipleChoice', 0, 0, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'حرکت بر خط راست', 'سینماتیک', 'سرعت ثابت'),
                (2, 2, 0, 'multipleChoice', 0, 0, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'حرکت بر خط راست', 'سینماتیک', 'سرعت ثابت'),
                (3, 3, 0, 'multipleChoice', 0, 2, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'حرکت بر خط راست', 'سینماتیک', 'شتاب ثابت'),
                (4, 4, 0, 'multipleChoice', 0, 2, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'دینامیک', 'قوانین نیوتون', 'اصطکاک'),
                (5, 5, 0, 'multipleChoice', 0, 4, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'دینامیک', 'قوانین نیوتون', 'نیروی عمودی'),
                (6, 6, 0, 'multipleChoice', 0, 0, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'حرکت بر خط راست', 'سینماتیک', 'سرعت ثابت'),
                (7, 6, 1, 'multipleChoice', 0, 4, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'حرکت بر خط راست', 'سینماتیک', 'شتاب ثابت'),
                (8, 7, 0, 'description',    1, 2, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'دینامیک', 'قوانین نیوتون', 'اصطکاک'),
                (9, 8, 0, 'multipleChoice', 0, 4, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'دینامیک', 'قوانین نیوتون', 'اصطکاک'),
                (10, 9, 0, 'multipleChoice', 0, 2, 'دوازدهم', 'علوم تجربی', 'فیزیک', 'دینامیک', 'قوانین نیوتون', 'اصطکاک'),
                (11, 10, 0, 'multipleChoice', 0, 0, 'دوازدهم', 'علوم تجربی', 'شیمی', 'مولکول‌ها', 'اسید و باز', 'pH'),
                (12, 11, 0, 'multipleChoice', 0, 2, 'دوازدهم', 'علوم تجربی', 'شیمی', 'مولکول‌ها', 'اسید و باز', 'ثابت یونش');

            INSERT INTO lernito_shelf_questions (shelf_id, question_lernito_id, position) VALUES
                (101, 'q2', 0), (101, 'q3', 1), (101, 'q4', 2), (101, 'q5', 3),
                (102, 'q2', 0), (102, 'q3', 1),
                (103, 'q_multi', 0);

            -- Mark q1 as already seen by student 1
            INSERT INTO exam_sessions (id, student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
                VALUES (1, 1, 102, '2026-11-01', 'قبلی', 'motevasete2', 1);
            INSERT INTO exam_session_questions (exam_session_id, position, question_lernito_id)
                VALUES (1, 0, 'q1');
        ");
    }

    public function testNoDuplicateNamedPlaceholdersInPreparedStatements(): void
    {
        $file = dirname(__DIR__, 3) . '/app/Modules/ExamBuilder/ExamBuilderService.php';
        $source = file_get_contents($file);
        $this->assertIsString($source);

        // Native MySQL prepared statements (ATTR_EMULATE_PREPARES=false) throw HY093
        // whenever a named placeholder (e.g. :now, :qcnt) appears more than once in a query.
        preg_match_all('/prepare\(\s*([\'"])(.*?)\1\s*\)/s', $source, $matches, PREG_SET_ORDER);
        $this->assertNotEmpty($matches);

        $duplicates = [];
        foreach ($matches as $m) {
            preg_match_all('/:([a-zA-Z_][a-zA-Z0-9_]*)/', $m[2], $params);
            $counts = array_count_values($params[1]);
            foreach ($counts as $name => $count) {
                if ($count > 1) {
                    $duplicates[] = sprintf(':%s (%dx) in %s', $name, $count, substr(preg_replace('/\s+/', ' ', trim($m[2])), 0, 80));
                }
            }
        }
        $this->assertSame([], $duplicates, "Duplicate PDO named placeholders found:\n" . implode("\n", $duplicates));
    }
}

final class ExamBuilderFakeLernitoClient implements LernitoClientInterface
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $answersByShelf;

    /** @var array<int, string> */
    private array $failShelves;

    /** @var array<int, string> */
    public array $fetchedShelves = [];

    /**
     * @param array<string, array<int, array<string, mixed>>> $answersByShelf
     * @param array<int, string> $failShelves
     */
    public function __construct(array $answersByShelf, array $failShelves = [])
    {
        $this->answersByShelf = $answersByShelf;
        $this->failShelves = $failShelves;
    }

    public function fetchShelves(string $account, bool $force = true, ?int $timeoutSeconds = null): array
    {
        return ['shelves' => [], 'count' => 0, 'cachedAt' => null, 'fromCache' => false];
    }

    public function fetchQuestions(array $ids, string $account, ?int $timeoutSeconds = null): array
    {
        return ['questions' => [], 'requestedCount' => count($ids), 'fetchedCount' => 0, 'missingIds' => []];
    }

    public function fetchShelfAnswers(string $shelfId, string $account, ?int $timeoutSeconds = null): array
    {
        $this->fetchedShelves[] = $shelfId;
        if (in_array($shelfId, $this->failShelves, true)) {
            throw new RuntimeException('Lernito timeout for ' . $shelfId);
        }
        return $this->answersByShelf[$shelfId] ?? [];
    }
}
