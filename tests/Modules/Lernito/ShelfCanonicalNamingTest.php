<?php

declare(strict_types=1);

namespace Tests\Modules\Lernito;

use App\Core\Database;
use App\Modules\Bot\IranDay;
use App\Modules\Exams\ExamSessionRepository;
use App\Modules\Lernito\LernitoConfig;
use App\Modules\Lernito\LernitoGeneratedPdfRepository;
use App\Modules\Lernito\LernitoNodePrintClient;
use App\Modules\Lernito\LernitoRepository;
use App\Modules\Lernito\LernitoShelfArtifactRepository;
use App\Modules\Lernito\LernitoShelfContentService;
use App\Modules\Lernito\LernitoShelfPrintService;
use App\Modules\Lernito\ShelfDisplayNameHelper;
use App\Modules\Students\StudentShelfController;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class ShelfCanonicalNamingTest extends TestCase
{
    private PDO $db;
    private ExamSessionRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, grade INTEGER NULL, field TEXT NULL)');
        $this->db->exec('CREATE TABLE lernito_shelves (
            id INTEGER PRIMARY KEY,
            lernito_id TEXT NOT NULL,
            account TEXT NOT NULL,
            name TEXT NOT NULL,
            display_name TEXT NULL,
            color TEXT NULL,
            record_count INTEGER NOT NULL DEFAULT 0,
            records_hash TEXT NULL,
            remote_records_hash TEXT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            missing_since TEXT NULL,
            lernito_created_at TEXT NULL,
            lernito_modified_at TEXT NULL,
            last_synced_at TEXT NULL
        )');
        $this->db->exec('CREATE TABLE lernito_shelf_content (
            shelf_id INTEGER PRIMARY KEY,
            records_hash TEXT NULL,
            question_count INTEGER NOT NULL DEFAULT 0,
            effective_question_count INTEGER NULL
        )');
        $this->db->exec('CREATE TABLE student_shelves (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id INTEGER NOT NULL,
            shelf_id INTEGER NOT NULL,
            assigned_by_user_id INTEGER NULL,
            notes TEXT NULL,
            assigned_at TEXT NOT NULL,
            question_release_at TEXT NULL,
            answer_release_at TEXT NULL,
            UNIQUE(student_id, shelf_id)
        )');
        $this->db->exec('CREATE TABLE exam_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id INTEGER NOT NULL,
            shelf_id INTEGER NOT NULL,
            exam_date TEXT NOT NULL,
            shelf_name_snapshot TEXT NOT NULL,
            shelf_account_snapshot TEXT NOT NULL,
            total_questions INTEGER NOT NULL DEFAULT 0
        )');
        $this->db->exec('CREATE TABLE lernito_shelf_artifacts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            shelf_id INTEGER NOT NULL,
            artifact_id TEXT NOT NULL UNIQUE,
            artifact_type TEXT NOT NULL,
            records_hash TEXT NOT NULL,
            generated_by_user_id INTEGER NULL,
            generated_at TEXT NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1
        )');
        $this->db->exec('CREATE TABLE lernito_generated_pdfs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            artifact_id TEXT NOT NULL UNIQUE,
            shelf_id INTEGER NULL,
            kind TEXT NOT NULL,
            student_id INTEGER NULL,
            student_name TEXT NULL,
            display_title TEXT NULL,
            file_name TEXT NOT NULL,
            download_file_name TEXT NULL,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            sha256 TEXT NULL,
            records_hash TEXT NULL,
            cache_key TEXT NULL,
            duration_label TEXT NULL,
            exam_date_label TEXT NULL,
            published_to_students INTEGER NOT NULL DEFAULT 0,
            linked_students_json TEXT NULL,
            generated_by_user_id INTEGER NULL,
            generated_at TEXT NOT NULL
        )');
        $this->db->exec('CREATE TABLE lernito_shelf_questions (
            shelf_id INTEGER NOT NULL,
            position INTEGER NOT NULL,
            question_lernito_id TEXT NOT NULL,
            doc_type TEXT NOT NULL,
            sub_parts_json TEXT NULL
        )');
        $this->db->exec('CREATE TABLE lernito_questions (
            lernito_id TEXT PRIMARY KEY,
            question_type TEXT,
            is_multipart INTEGER,
            is_descriptive INTEGER,
            question_html TEXT,
            choices_json TEXT,
            sub_questions_json TEXT,
            topics_json TEXT,
            primary_lesson TEXT,
            primary_chapter TEXT,
            primary_subject TEXT,
            primary_grade TEXT,
            primary_group TEXT,
            primary_segment TEXT
        )');

        $this->db->exec("INSERT INTO students (id, name, grade, field) VALUES (1, 'کیمیا درزی', 12, 'تجربی'), (2, 'علی رضایی', 12, 'ریاضی')");
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, is_active) VALUES (10, 'ln_10', 'motevasete2', 'کیمیا دریژزی', 5, 1), (20, 'ln_20', 'motevasete2', 'شلف مشترک پایه ۱۲', 10, 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, question_count, effective_question_count) VALUES (10, 5, 5), (20, 10, 10)");
        $this->db->exec("INSERT INTO lernito_shelf_questions (shelf_id, position, question_lernito_id, doc_type) VALUES (10, 1, 'q_1', 'Question')");
        $this->db->exec("INSERT INTO lernito_questions (lernito_id, question_type, is_multipart, is_descriptive, question_html, choices_json) VALUES ('q_1', 'test', 0, 0, '<p>سوال</p>', '[\"الف\",\"ب\",\"ج\",\"د\"]')");

        $this->repo = new ExamSessionRepository($this->db);
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    public function testHelperFormatsSlashesAndNormalizesPersianDigits(): void
    {
        // 2026-12-28T21:00:00Z is already 2026-12-29 00:30 in Asia/Tehran
        $expectedTehran = IranDay::jalali('2026-12-29');
        self::assertSame('کیمیا درزی - ' . $expectedTehran, ShelfDisplayNameHelper::formatForAssignment('کیمیا درزی', '2026-12-28 21:00:00'));

        // Explicit Persian digits & hyphens override
        self::assertSame('کیمیا درزی - 1405/10/07', ShelfDisplayNameHelper::formatForAssignment('کیمیا  درزی', null, '۱۴۰۵-۱۰-۰۷'));
        self::assertSame('1405/10/07', ShelfDisplayNameHelper::normalizeJalaliDate('۱۴۰۵/۱۰/۷'));
    }

    public function testSingleStudentAssignmentAutoRenamesShelfAndSyncsSessionSnapshot(): void
    {
        $this->db->exec("INSERT INTO exam_sessions (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions) VALUES (1, 10, '2026-12-28', 'کیمیا دریژزی', 'motevasete2', 5)");

        $this->repo->assignStudentShelf(1, 10, 99, null, '1405/10/07');

        $shelf = $this->repo->findShelfById(10);
        self::assertSame('کیمیا درزی - 1405/10/07', $shelf['display_name']);

        $session = $this->db->query('SELECT shelf_name_snapshot FROM exam_sessions WHERE shelf_id = 10')->fetchColumn();
        self::assertSame('کیمیا درزی - 1405/10/07', $session);

        $listed = $this->repo->listShelves(['active_only' => true], 1, 20);
        $byId = [];
        foreach ($listed['items'] as $row) {
            $byId[$row['id']] = $row;
        }
        self::assertSame('کیمیا درزی - 1405/10/07', $byId[10]['name']);
        self::assertSame('کیمیا دریژزی', $byId[10]['original_name']);
        self::assertSame('کیمیا درزی - 1405/10/07', $byId[10]['display_name']);
    }

    public function testSharedShelfKeepsStudentNamesIsolated(): void
    {
        $this->repo->assignStudentShelf(1, 20, 99, null, '1405/10/07');
        $this->repo->assignStudentShelf(2, 20, 99, null, '1405/10/07');

        $s1 = $this->repo->listStudentShelves(1);
        $s2 = $this->repo->listStudentShelves(2);

        $todayJalali = IranDay::jalali();
        self::assertSame('کیمیا درزی - ' . $todayJalali, $s1[0]['name']);
        self::assertSame('علی رضایی - ' . $todayJalali, $s2[0]['name']);
        self::assertStringNotContainsString('کیمیا درزی', $s2[0]['name']);
    }

    public function testStudentShelfControllerReturnsCanonicalNameAndHidesOriginalName(): void
    {
        $this->repo->assignStudentShelf(1, 10, 99, null, '1405/10/07');

        $controller = new StudentShelfController(
            $this->repo,
            new LernitoShelfArtifactRepository($this->db),
            null,
            new LernitoGeneratedPdfRepository($this->db),
            null
        );

        $req = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/student/shelves')
            ->withAttribute('user', (object) ['role' => 'student', 'student_id' => 1]);
        $res = $controller->listShelves($req, new Response());
        $body = json_decode((string) $res->getBody(), true);

        self::assertSame(200, $res->getStatusCode());
        self::assertSame('کیمیا درزی - 1405/10/07', $body['data']['shelves'][0]['name']);
        self::assertArrayNotHasKey('original_name', $body['data']['shelves'][0]);

        $contentReq = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/student/shelves/10/content')
            ->withAttribute('user', (object) ['role' => 'student', 'student_id' => 1]);
        $contentRes = $controller->getShelfContent($contentReq, new Response(), ['id' => '10']);
        $contentBody = json_decode((string) $contentRes->getBody(), true);

        self::assertSame(200, $contentRes->getStatusCode());
        self::assertSame('کیمیا درزی - 1405/10/07', $contentBody['data']['name']);
    }

    public function testPrintServiceAssignStudentsAndUpdateDisplayNameSyncSessions(): void
    {
        $this->db->exec("INSERT INTO exam_sessions (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions) VALUES (1, 10, '2026-12-28', 'کیمیا دریژزی', 'motevasete2', 5)");

        $config = new LernitoConfig(
            serviceUrl: 'http://127.0.0.1:0',
            internalKey: 'test-key',
            accounts: ['motevasete2'],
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
        $lernitoRepo = new LernitoRepository($this->db);
        $service = new LernitoShelfPrintService(
            lernitoRepo: $lernitoRepo,
            contentService: new LernitoShelfContentService(repository: $lernitoRepo, config: $config),
            artifactRepo: new LernitoShelfArtifactRepository($this->db),
            generatedPdfRepo: new LernitoGeneratedPdfRepository($this->db),
            sessionRepo: $this->repo,
            nodeClient: new LernitoNodePrintClient($config),
            config: $config
        );

        $assigned = $service->assignStudents(10, [1], 99, null, '۱۴۰۵/۱۰/۰۷');
        self::assertSame('کیمیا درزی - 1405/10/07', $assigned['name']);
        self::assertSame('کیمیا دریژزی', $assigned['original_name']);
        self::assertCount(1, $assigned['assigned_students']);

        $snap1 = $this->db->query('SELECT shelf_name_snapshot FROM exam_sessions WHERE shelf_id = 10')->fetchColumn();
        self::assertSame('کیمیا درزی - 1405/10/07', $snap1);

        $renamed = $service->updateDisplayName(10, 'جمع‌بندی شیمی کیمیا');
        self::assertSame('جمع‌بندی شیمی کیمیا', $renamed['name']);

        $snap2 = $this->db->query('SELECT shelf_name_snapshot FROM exam_sessions WHERE shelf_id = 10')->fetchColumn();
        self::assertSame('جمع‌بندی شیمی کیمیا', $snap2);
    }
}
