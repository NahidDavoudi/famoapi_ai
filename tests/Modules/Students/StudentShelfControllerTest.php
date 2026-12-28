<?php

declare(strict_types=1);

namespace Tests\Modules\Students;

use App\Core\Database;
use App\Modules\Exams\ExamSessionRepository;
use App\Modules\Lernito\LernitoConfig;
use App\Modules\Lernito\LernitoPdfArtifactClient;
use App\Modules\Lernito\LernitoShelfArtifactRepository;
use App\Modules\Students\StudentShelfController;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

class StudentShelfControllerTest extends TestCase
{
    private PDO $db;
    private ?string $visibilityEnvBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->visibilityEnvBackup = $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] ?? null;

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, grade INTEGER NULL, field TEXT NULL)');
        $this->db->exec("INSERT INTO students (id, name, grade, field) VALUES (10, 'شاگرد آزمایشی', 12, 'تجربی'), (99, 'شاگرد دیگر', 11, 'ریاضی')");
        $this->db->exec('CREATE TABLE student_shelves (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER NOT NULL, shelf_id INTEGER NOT NULL, notes TEXT NULL, assigned_at TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE lernito_shelves (id INTEGER PRIMARY KEY, lernito_id TEXT NOT NULL, account TEXT NOT NULL, name TEXT NOT NULL, color TEXT NULL, record_count INTEGER NOT NULL DEFAULT 0, records_hash TEXT NULL, is_active INTEGER NOT NULL DEFAULT 1, lernito_created_at TEXT NULL, lernito_modified_at TEXT NULL, last_synced_at TEXT NULL)');
        $this->db->exec('CREATE TABLE lernito_shelf_content (shelf_id INTEGER PRIMARY KEY, records_hash TEXT NULL, questions_ready_at TEXT NULL, answers_synced_at TEXT NULL, question_count INTEGER NOT NULL DEFAULT 0, effective_question_count INTEGER NULL, answer_key_count INTEGER NOT NULL DEFAULT 0, missing_question_count INTEGER NOT NULL DEFAULT 0, last_error TEXT NULL)');
        $this->db->exec('CREATE TABLE lernito_generated_pdfs (id INTEGER PRIMARY KEY AUTOINCREMENT, artifact_id TEXT NOT NULL UNIQUE, shelf_id INTEGER NULL, kind TEXT NOT NULL, student_id INTEGER NULL, student_name TEXT NULL, display_title TEXT NULL, file_name TEXT NOT NULL, download_file_name TEXT NULL, size_bytes INTEGER NOT NULL DEFAULT 0, sha256 TEXT NULL, records_hash TEXT NULL, cache_key TEXT NULL, duration_label TEXT NULL, exam_date_label TEXT NULL, published_to_students INTEGER NOT NULL DEFAULT 0, linked_students_json TEXT NULL, generated_by_user_id INTEGER NULL, generated_at TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE lernito_shelf_artifacts (id INTEGER PRIMARY KEY AUTOINCREMENT, shelf_id INTEGER NOT NULL, artifact_id TEXT NOT NULL UNIQUE, artifact_type TEXT NOT NULL, records_hash TEXT NOT NULL, generated_by_user_id INTEGER NULL, generated_at TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1)');
        $this->db->exec('CREATE TABLE lernito_shelf_questions (shelf_id INTEGER NOT NULL, position INTEGER NOT NULL, question_lernito_id TEXT NOT NULL, doc_type TEXT NOT NULL, sub_parts_json TEXT NULL)');
        $this->db->exec('CREATE TABLE lernito_questions (lernito_id TEXT PRIMARY KEY, question_type TEXT, is_multipart INTEGER, is_descriptive INTEGER, question_html TEXT, choices_json TEXT, sub_questions_json TEXT, topics_json TEXT, primary_lesson TEXT, primary_chapter TEXT, primary_subject TEXT, primary_grade TEXT, primary_group TEXT, primary_segment TEXT)');

        $hashValid = str_repeat('a', 64);
        $hashStale = str_repeat('b', 64);
        $twoDaysAgoUtc = gmdate('Y-m-d H:i:s', time() - 172800);
        $justNowUtc = gmdate('Y-m-d H:i:s');

        // Shelf 1: visible & active current PDF (with one deactivated older artifact)
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, records_hash, is_active) VALUES (1, 'shelf_visible', 'motevasete1', 'شلف قابل مشاهده', 1, '{$hashValid}', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, records_hash, question_count, answer_key_count) VALUES (1, '{$hashValid}', 1, 1)");
        $this->db->exec("INSERT INTO student_shelves (student_id, shelf_id, assigned_at) VALUES (10, 1, '{$twoDaysAgoUtc}')");
        $this->db->exec("INSERT INTO lernito_shelf_artifacts (shelf_id, artifact_id, artifact_type, records_hash, generated_at, is_active) VALUES (1, '11111111-1111-4111-8111-111111111111', 'question_pdf', '{$hashValid}', '2026-12-21T10:00:00Z', 0)");
        $this->db->exec("INSERT INTO lernito_shelf_artifacts (shelf_id, artifact_id, artifact_type, records_hash, generated_at, is_active) VALUES (1, '22222222-2222-4222-8222-222222222222', 'question_pdf', '{$hashValid}', '2026-12-21T12:00:00Z', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_questions (shelf_id, position, question_lernito_id, doc_type) VALUES (1, 1, 'q_100', 'Question')");
        $this->db->exec("INSERT INTO lernito_questions (lernito_id, question_type, is_multipart, is_descriptive, question_html, choices_json) VALUES ('q_100', 'test', 0, 0, '<p>سوال آزمایشی</p>', '[\"الف\",\"ب\",\"ج\",\"د\"]')");

        // Shelf 2: pending visibility (assigned just now) -> should appear in list with is_visible=false, block content/download with 403
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, records_hash, is_active) VALUES (2, 'shelf_pending', 'motevasete1', 'شلف در انتظار زمان', 1, '{$hashValid}', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, records_hash, question_count, answer_key_count) VALUES (2, '{$hashValid}', 1, 1)");
        $this->db->exec("INSERT INTO student_shelves (student_id, shelf_id, assigned_at) VALUES (10, 2, '{$justNowUtc}')");
        $this->db->exec("INSERT INTO lernito_shelf_artifacts (shelf_id, artifact_id, artifact_type, records_hash, generated_at, is_active) VALUES (2, '33333333-3333-4333-8333-333333333333', 'question_pdf', '{$hashValid}', '2026-12-22T10:00:00Z', 1)");

        // Shelf 3: visible, but artifact has stale records_hash
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, records_hash, is_active) VALUES (3, 'shelf_stale', 'motevasete1', 'شلف قدیمی', 1, '{$hashValid}', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, records_hash, question_count, answer_key_count) VALUES (3, '{$hashValid}', 1, 1)");
        $this->db->exec("INSERT INTO student_shelves (student_id, shelf_id, assigned_at) VALUES (10, 3, '{$twoDaysAgoUtc}')");
        $this->db->exec("INSERT INTO lernito_shelf_artifacts (shelf_id, artifact_id, artifact_type, records_hash, generated_at, is_active) VALUES (3, '44444444-4444-4444-8444-444444444444', 'question_pdf', '{$hashStale}', '2026-12-22T10:00:00Z', 1)");

        // Shelf 4: owned by another student (99)
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, records_hash, is_active) VALUES (4, 'shelf_other', 'motevasete1', 'شلف شاگرد دیگر', 1, '{$hashValid}', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, records_hash, question_count, answer_key_count) VALUES (4, '{$hashValid}', 1, 1)");
        $this->db->exec("INSERT INTO student_shelves (student_id, shelf_id, assigned_at) VALUES (99, 4, '{$twoDaysAgoUtc}')");
        $this->db->exec("INSERT INTO lernito_shelf_artifacts (shelf_id, artifact_id, artifact_type, records_hash, generated_at, is_active) VALUES (4, '55555555-5555-4555-8555-555555555555', 'question_pdf', '{$hashValid}', '2026-12-22T10:00:00Z', 1)");
    }

    protected function tearDown(): void
    {
        if ($this->visibilityEnvBackup === null) {
            unset($_ENV['STUDENT_SHELF_VISIBILITY_HOUR']);
        } else {
            $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] = $this->visibilityEnvBackup;
        }
        Database::reset();
        parent::tearDown();
    }

    public function testListShelvesKeepsPendingShelvesAndHidesPdfBeforeVisibilityOrOnStaleHash(): void
    {
        // Force deterministic future visibility hour when near default 23:00 boundary if needed
        $tehranNow = new \DateTime('now', new \DateTimeZone('Asia/Tehran'));
        $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] = ((int) $tehranNow->format('H') === 23 && (int) $tehranNow->format('i') >= 58)
            ? '22'
            : '23';

        $controller = $this->makeController($requested);
        $res = $controller->listShelves($this->studentRequest(10, '/api/v1/student/shelves'), new Response());

        self::assertSame(200, $res->getStatusCode());
        $payload = json_decode((string) $res->getBody(), true);
        self::assertTrue($payload['success']);

        $byId = [];
        foreach ($payload['data']['shelves'] as $row) {
            $byId[(int) $row['shelf_id']] = $row;
        }

        self::assertCount(3, $byId);
        self::assertArrayNotHasKey(4, $byId);

        self::assertTrue($byId[1]['is_visible']);
        self::assertTrue($byId[1]['has_question_pdf']);

        // Immediate access: newly assigned shelves are visible right away (no 23:00 gate)
        self::assertTrue($byId[2]['is_visible']);
        self::assertTrue($byId[2]['has_question_pdf']);

        self::assertTrue($byId[3]['is_visible']);
        self::assertFalse($byId[3]['has_question_pdf']);
    }

    public function testDownloadAndContentEnforceOwnershipVisibilityStaleHashAndStreamActivePdf(): void
    {
        $tehranNow = new \DateTime('now', new \DateTimeZone('Asia/Tehran'));
        $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] = ((int) $tehranNow->format('H') === 23 && (int) $tehranNow->format('i') >= 58)
            ? '22'
            : '23';

        $requestedArtifactIds = [];
        $controller = $this->makeController($requestedArtifactIds);

        // 1) Newly assigned shelf -> immediately accessible (200)
        $pendingContent = $controller->getShelfContent($this->studentRequest(10, '/api/v1/student/shelves/2/content'), new Response(), ['id' => '2']);
        self::assertSame(200, $pendingContent->getStatusCode());

        // 2) Foreign student's shelf -> 404
        $foreignDownload = $controller->downloadQuestionPdf($this->studentRequest(10, '/api/v1/student/shelves/4/download'), new Response(), ['id' => '4']);
        self::assertSame(404, $foreignDownload->getStatusCode());

        // 3) Stale records_hash -> 404
        $staleDownload = $controller->downloadQuestionPdf($this->studentRequest(10, '/api/v1/student/shelves/3/download'), new Response(), ['id' => '3']);
        self::assertSame(404, $staleDownload->getStatusCode());

        // Nothing should have called Node internal gateway for denied requests
        self::assertSame([], $requestedArtifactIds);

        // 4) Valid visible shelf -> 200 content without answer_key + 200 PDF stream for latest active artifact
        $contentRes = $controller->getShelfContent($this->studentRequest(10, '/api/v1/student/shelves/1/content'), new Response(), ['id' => '1']);
        self::assertSame(200, $contentRes->getStatusCode());
        $contentData = json_decode((string) $contentRes->getBody(), true)['data'];
        self::assertSame(1, $contentData['count']);
        self::assertArrayNotHasKey('answer_key', $contentData['records'][0]['question']);

        $pdfRes = $controller->downloadQuestionPdf($this->studentRequest(10, '/api/v1/student/shelves/1/download'), new Response(), ['id' => '1']);
        self::assertSame(200, $pdfRes->getStatusCode());
        self::assertSame(
            ['http://127.0.0.1:3001/internal/pdfs/22222222-2222-4222-8222-222222222222'],
            $requestedArtifactIds
        );
        self::assertSame('application/pdf', $pdfRes->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $pdfRes->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $pdfRes->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('shelf-1.pdf', $pdfRes->getHeaderLine('Content-Disposition'));
        self::assertSame("%PDF-1.4\n%%EOF\n", (string) $pdfRes->getBody());
    }

    public function testGetShelfContentSanitizesExistingMaliciousHtmlWhilePreservingTablesImagesAndFormulas(): void
    {
        $tehranNow = new \DateTime('now', new \DateTimeZone('Asia/Tehran'));
        $_ENV['STUDENT_SHELF_VISIBILITY_HOUR'] = ((int) $tehranNow->format('H') === 23 && (int) $tehranNow->format('i') >= 58)
            ? '22'
            : '23';

        $maliciousQuestion = '<p>عبارت $\\frac{x}{2}$ را حساب کنید</p>'
            . '<table><tr><td>سلول</td></tr></table>'
            . '<img src="https://api.lernito.com/q.png" onerror="alert(1)" />'
            . '<script>alert("xss")</script>'
            . '<a href="javascript:alert(2)">لینک</a>';
        $maliciousChoices = json_encode([
            '$x + 1$<img src=x onerror=alert(3)>',
            '<span onclick="alert(4)">گزینه ۲</span>',
        ], JSON_UNESCAPED_UNICODE);
        $maliciousSubs = json_encode([
            [
                'type' => 'test',
                'question' => '<p onmouseover="alert(5)">زیرسوال $$a^2 + b^2 = c^2$$</p><svg onload="alert(6)"></svg>',
                'choices' => ['<a href="javascript:alert(7)">ب</a>'],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $stmt = $this->db->prepare(
            "INSERT INTO lernito_questions (lernito_id, question_type, is_multipart, is_descriptive, question_html, choices_json, sub_questions_json)
             VALUES ('q_xss', 'multipart', 1, 0, ?, ?, ?)"
        );
        $stmt->execute([$maliciousQuestion, $maliciousChoices, $maliciousSubs]);
        $this->db->exec("INSERT INTO lernito_shelf_questions (shelf_id, position, question_lernito_id, doc_type) VALUES (1, 2, 'q_xss', 'Question')");

        $controller = $this->makeController($requestedUrls);
        $res = $controller->getShelfContent($this->studentRequest(10, '/api/v1/student/shelves/1/content'), new Response(), ['id' => '1']);
        self::assertSame(200, $res->getStatusCode());

        $data = json_decode((string) $res->getBody(), true)['data'];
        $q = $data['records'][1]['question'];

        self::assertStringContainsString('$\\frac{x}{2}$', $q['question_html']);
        self::assertStringContainsString('<table><tr><td>سلول</td></tr></table>', $q['question_html']);
        self::assertStringContainsString('https://api.lernito.com/q.png', $q['question_html']);
        self::assertStringNotContainsString('<script', $q['question_html']);
        self::assertStringNotContainsString('onerror', $q['question_html']);
        self::assertStringNotContainsString('javascript:', strtolower($q['question_html']));

        self::assertStringContainsString('$x + 1$', $q['choices'][0]);
        self::assertStringNotContainsString('onerror', $q['choices'][0]);
        self::assertStringNotContainsString('onclick', $q['choices'][1]);

        self::assertStringContainsString('$$a^2 + b^2 = c^2$$', $q['sub_questions'][0]['question']);
        self::assertStringNotContainsString('onmouseover', $q['sub_questions'][0]['question']);
        self::assertStringNotContainsString('<svg', $q['sub_questions'][0]['question']);
        self::assertStringNotContainsString('javascript:', strtolower($q['sub_questions'][0]['choices'][0]));
    }

    private function makeController(?array &$requestedUrls): StudentShelfController
    {
        $requestedUrls = [];
        $fakeClient = new LernitoPdfArtifactClient(
            new LernitoConfig(
                serviceUrl: 'http://127.0.0.1:3001',
                internalKey: 'test-key',
                accounts: ['motevasete1'],
                sendAccountParam: false,
                batchSize: 100,
                syncTimeoutSeconds: 45,
                ensureTimeoutSeconds: 15,
                batchSleepMs: 350,
                missingCooldownHours: 24,
                missingMaxAttempts: 5,
                syncLockTtlSeconds: 1800,
                refreshDays: 60,
                phpBinary: 'php',
            ),
            static function (string $url, array $headers) use (&$requestedUrls): array {
                self::assertContains('X-Internal-Key: test-key', $headers);
                $requestedUrls[] = $url;
                return [
                    'status'       => 200,
                    'bytes'        => "%PDF-1.4\n%%EOF\n",
                    'content_type' => 'application/pdf',
                ];
            }
        );

        return new StudentShelfController(
            new ExamSessionRepository($this->db),
            new LernitoShelfArtifactRepository($this->db),
            $fakeClient
        );
    }

    private function studentRequest(int $studentId, string $path): \Psr\Http\Message\ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', $path);
        return $request->withAttribute('user', (object) [
            'role'       => 'student',
            'student_id' => $studentId,
            'id'         => 900 + $studentId,
        ]);
    }
}
