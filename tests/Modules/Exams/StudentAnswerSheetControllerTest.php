<?php

declare(strict_types=1);

namespace Tests\Modules\Exams;

use App\Modules\Exams\StudentAnswerSheetController;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StudentAnswerSheetControllerTest extends TestCase
{
    private PDO $db;
    private StudentAnswerSheetController $controller;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('CREATE TABLE exam_sessions (id INTEGER PRIMARY KEY, student_id INTEGER, shelf_id INTEGER, exam_date TEXT, shelf_name_snapshot TEXT, created_at TEXT)');
        $this->db->exec('CREATE TABLE exam_answer_sheets (exam_session_id INTEGER, student_id INTEGER, status TEXT, grading_json TEXT, answer_key_snapshot_json TEXT)');
        $this->db->exec('CREATE TABLE student_shelves (student_id INTEGER, shelf_id INTEGER, assigned_at TEXT)');
        $this->db->exec('CREATE TABLE lernito_questions (lernito_id TEXT PRIMARY KEY, question_html TEXT, choices_json TEXT, sub_questions_json TEXT, answer_html TEXT NULL, answer_key_json TEXT NULL)');

        $this->db->exec("INSERT INTO exam_sessions VALUES (41, 10, 7, '2026-12-20', 'شلف زیست', '2026-12-20 10:00:00')");
        $this->db->exec("INSERT INTO student_shelves VALUES (10, 7, '2026-12-19 10:00:00')");
        $this->db->exec("INSERT INTO exam_answer_sheets VALUES (41, 10, 'applied', '" . json_encode([
            'per_question' => [
                ['position' => 1, 'parent_position' => 0, 'question_id' => 'question_0001', 'sub_part_index' => null, 'choice' => 1, 'correct' => 1, 'outcome' => 'correct'],
                ['position' => 2, 'parent_position' => 1, 'question_id' => 'question_0002', 'sub_part_index' => null, 'choice' => 0, 'correct' => 2, 'outcome' => 'wrong'],
                ['position' => 3, 'parent_position' => 2, 'question_id' => 'question_0003', 'sub_part_index' => null, 'choice' => null, 'correct' => 3, 'outcome' => 'blank'],
                ['position' => 4, 'parent_position' => 3, 'question_id' => 'question_0004', 'sub_part_index' => null, 'choice' => 0, 'correct' => null, 'outcome' => 'no_key'],
                ['position' => 5, 'parent_position' => 4, 'question_id' => 'question_0005', 'sub_part_index' => null, 'choice' => 0, 'correct' => 0, 'outcome' => 'excluded'],
            ],
        ], JSON_UNESCAPED_UNICODE) . "', '{}')");
        for ($i = 1; $i <= 5; $i++) {
            $stmt = $this->db->prepare('INSERT INTO lernito_questions VALUES (?, ?, ?, NULL, ?, NULL)');
            $stmt->execute([
                sprintf('question_%04d', $i),
                '<p>متن سوال ' . $i . '</p>',
                json_encode(['گزینه صفر', 'گزینه یک', 'گزینه دو', 'گزینه سه'], JSON_UNESCAPED_UNICODE),
                '<p>پاسخ تشریحی سوال ' . $i . '</p>',
            ]);
        }

        $this->controller = new StudentAnswerSheetController($this->db);
    }

    public function testStudentGetsOnlyTheirAppliedScoredQuestionUnits(): void
    {
        $response = $this->controller->get($this->studentRequest(10), new Response(), ['id' => '41']);
        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(['correct' => 1, 'wrong' => 1, 'blank' => 1], $payload['data']['counts']);
        self::assertCount(3, $payload['data']['questions']);
        self::assertSame('correct', $payload['data']['questions'][0]['outcome']);
        self::assertSame('گزینه یک', $payload['data']['questions'][0]['student_answer']);
        self::assertSame('wrong', $payload['data']['questions'][1]['outcome']);
        self::assertSame('گزینه دو', $payload['data']['questions'][1]['correct_answer']);
        self::assertSame('blank', $payload['data']['questions'][2]['outcome']);
        self::assertSame('<p>پاسخ تشریحی سوال 1</p>', $payload['data']['questions'][0]['answer_html']);
        self::assertArrayNotHasKey('student_id', $payload['data']);
        self::assertArrayNotHasKey('answer_key_snapshot', $payload['data']);
    }

    public function testStudentCannotReadAnotherStudentsSession(): void
    {
        $response = $this->controller->get($this->studentRequest(99), new Response(), ['id' => '41']);
        self::assertSame(404, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame('NOT_FOUND', $payload['error']['code']);
    }

    public function testAnswerReportIsImmediatelyAvailableOnceApplied(): void
    {
        $this->db->exec("UPDATE student_shelves SET assigned_at = '2027-01-01 10:00:00' WHERE student_id = 10 AND shelf_id = 7");
        $response = $this->controller->get($this->studentRequest(10), new Response(), ['id' => '41']);
        self::assertSame(200, $response->getStatusCode());
        $listRes = $this->controller->list($this->studentRequest(10), new Response());
        self::assertSame(200, $listRes->getStatusCode());
        $listPayload = json_decode((string) $listRes->getBody(), true);
        self::assertTrue($listPayload['data']['answer_sheets'][0]['is_available']);
    }

    public function testStudentAnswerSheetSanitizesMaliciousHtmlWhilePreservingTablesImagesAndFormulas(): void
    {
        $stmt = $this->db->prepare('UPDATE lernito_questions SET question_html = ?, choices_json = ? WHERE lernito_id = ?');
        $stmt->execute([
            '<p>فرمول $E = mc^2$</p><table><tr><th>ستون</th></tr><tr><td>مقدار</td></tr></table><img src="https://api.lernito.com/img.png" onerror="alert(1)" /><script>alert(2)</script>',
            json_encode([
                '<span onclick="alert(3)">گزینه الف</span>',
                '<a href="javascript:alert(4)">گزینه ب $\\alpha$</a>',
                'گزینه ج',
                'گزینه د',
            ], JSON_UNESCAPED_UNICODE),
            'question_0001',
        ]);

        $response = $this->controller->get($this->studentRequest(10), new Response(), ['id' => '41']);
        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $q1 = $payload['data']['questions'][0];

        self::assertStringContainsString('$E = mc^2$', $q1['question_html']);
        self::assertStringContainsString('<table>', $q1['question_html']);
        self::assertStringContainsString('https://api.lernito.com/img.png', $q1['question_html']);
        self::assertStringNotContainsString('<script', $q1['question_html']);
        self::assertStringNotContainsString('onerror', $q1['question_html']);

        self::assertStringNotContainsString('onclick', $q1['choices'][0]);
        self::assertStringContainsString('$\\alpha$', $q1['choices'][1]);
        self::assertStringNotContainsString('javascript:', strtolower($q1['choices'][1]));
        self::assertStringContainsString('$\\alpha$', $q1['student_answer']);
        self::assertStringNotContainsString('javascript:', strtolower((string) $q1['student_answer']));
        self::assertStringContainsString('$\\alpha$', $q1['correct_answer']);
    }

    private function studentRequest(int $studentId): \Psr\Http\Message\ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/student/answer-sheets/41');
        return $request->withAttribute('user', (object) [
            'role' => 'student',
            'student_id' => $studentId,
        ]);
    }
}
