<?php

declare(strict_types=1);

namespace Tests\Modules\OnlineExams;

use App\Core\ApiException;
use App\Modules\OnlineExams\OnlineExamService;
use PDO;
use PHPUnit\Framework\TestCase;

final class OnlineExamServiceTest extends TestCase
{
    private function makeDb(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, grade INTEGER, field TEXT)');
        $pdo->exec('CREATE TABLE lernito_shelves (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $pdo->exec(
            'CREATE TABLE online_exams (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                exam_date TEXT NOT NULL,
                source_type TEXT NOT NULL,
                allowed_mode TEXT NOT NULL DEFAULT "answer_sheet",
                shelf_id INTEGER,
                question_pdf_path TEXT,
                question_pdf_name TEXT,
                question_pdf_size INTEGER,
                answer_pdf_path TEXT,
                answer_pdf_name TEXT,
                answer_pdf_size INTEGER,
                question_count INTEGER NOT NULL DEFAULT 0,
                choice_count INTEGER NOT NULL DEFAULT 4,
                answer_key_json TEXT,
                sections_json TEXT,
                duration_minutes INTEGER,
                answers_released INTEGER NOT NULL DEFAULT 0,
                answers_released_at TEXT,
                answers_released_by INTEGER,
                created_by INTEGER,
                created_at TEXT,
                updated_at TEXT
            )'
        );
        $pdo->exec(
            'CREATE TABLE online_exam_assignments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                online_exam_id INTEGER NOT NULL,
                student_id INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT "assigned",
                selected_mode TEXT,
                started_at TEXT,
                submitted_at TEXT,
                answers_json TEXT,
                flagged_json TEXT,
                grading_json TEXT,
                exam_result_ids_json TEXT,
                correct_count INTEGER NOT NULL DEFAULT 0,
                wrong_count INTEGER NOT NULL DEFAULT 0,
                blank_count INTEGER NOT NULL DEFAULT 0,
                percentage REAL,
                exam_session_id INTEGER,
                created_at TEXT,
                updated_at TEXT
            )'
        );
        $pdo->exec(
            'CREATE TABLE exam_results (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                student_id INTEGER NOT NULL,
                exam_date TEXT NOT NULL,
                exam_session_id INTEGER,
                subject TEXT NOT NULL,
                chapter TEXT,
                total_q INTEGER NOT NULL,
                correct INTEGER NOT NULL,
                wrong INTEGER NOT NULL,
                skipped INTEGER NOT NULL,
                result_source TEXT NOT NULL DEFAULT "manual"
            )'
        );
        $pdo->exec("INSERT INTO students (id, name, grade, field) VALUES (1, 'علی رضایی', 12, 'تجربی')");
        return $pdo;
    }

    public function testCalculateKonkurPercentage(): void
    {
        $this->assertSame(100.0, OnlineExamService::calculatePercentage(10, 0, 10));
        $this->assertSame(0.0, OnlineExamService::calculatePercentage(1, 3, 4));
        $this->assertSame(22.2, OnlineExamService::calculatePercentage(1, 1, 3));
        $this->assertSame(0.0, OnlineExamService::calculatePercentage(0, 0, 0));
    }

    public function testValidateSectionsRejectsInvalidRange(): void
    {
        $this->expectException(ApiException::class);
        OnlineExamService::validateSections([
            ['subject' => 'ریاضی', 'start_position' => 10, 'end_position' => 5],
        ], 20);
    }

    public function testSubmitGradesPdfByRangesWritesExamResultsAndGatesReview(): void
    {
        $db = $this->makeDb();
        $service = new OnlineExamService($db);

        // Pre-existing unrelated exam on the same date must NOT be deleted.
        $db->exec(
            "INSERT INTO exam_results (student_id, exam_date, subject, total_q, correct, wrong, skipped, result_source)
             VALUES (1, '2026-12-29', 'ادبیات', 10, 8, 1, 1, 'manual')"
        );

        $answerKey = json_encode([
            ['position' => 1, 'correct_choice' => 0],
            ['position' => 2, 'correct_choice' => 1],
            ['position' => 3, 'correct_choice' => 2],
            ['position' => 4, 'correct_choice' => 3],
        ], JSON_UNESCAPED_UNICODE);
        $sections = json_encode([
            ['subject' => 'ریاضی', 'chapter' => 'حد', 'start_position' => 1, 'end_position' => 2],
            ['subject' => 'فیزیک', 'chapter' => 'حرکت', 'start_position' => 3, 'end_position' => 4],
        ], JSON_UNESCAPED_UNICODE);

        $db->prepare(
            "INSERT INTO online_exams (title, exam_date, source_type, allowed_mode, question_count, choice_count, answer_key_json, sections_json, duration_minutes, answers_released)
             VALUES ('آزمون جامع', '2026-12-29', 'uploaded_pdf', 'answer_sheet', 4, 4, ?, ?, 30, 0)"
        )->execute([$answerKey, $sections]);
        $examId = (int) $db->lastInsertId();

        $db->prepare(
            "INSERT INTO online_exam_assignments (online_exam_id, student_id, status) VALUES (?, 1, 'assigned')"
        )->execute([$examId]);

        $started = $service->startForStudent(1, $examId, 'answer_sheet');
        $this->assertSame('in_progress', $started['status']);
        $this->assertNull($started['review']);

        // Q1 correct (0), Q2 wrong (3), Q3 correct (2), Q4 blank
        $submitted = $service->submitForStudent(1, $examId, [1 => 0, 2 => 3, 3 => 2], [2]);
        $this->assertSame('submitted', $submitted['status']);
        $this->assertSame(2, $submitted['result']['correct_count']);
        $this->assertSame(1, $submitted['result']['wrong_count']);
        $this->assertSame(1, $submitted['result']['blank_count']);
        $this->assertSame(41.7, $submitted['result']['percentage']);
        // Answers are NOT manually released yet -> review MUST stay null!
        $this->assertNull($submitted['review']);

        // exam_results must contain BOTH the unrelated manual exam AND the 2 new electronic subject rows
        $rows = $db->query('SELECT subject, total_q, correct, wrong, skipped, result_source FROM exam_results ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(3, $rows);
        $this->assertSame('ادبیات', $rows[0]['subject']);
        $this->assertSame('ریاضی', $rows[1]['subject']);
        $this->assertSame('electronic', $rows[1]['result_source']);
        $this->assertSame(1, (int) $rows[1]['correct']);
        $this->assertSame(1, (int) $rows[1]['wrong']);
        $this->assertSame('فیزیک', $rows[2]['subject']);
        $this->assertSame(1, (int) $rows[2]['correct']);
        $this->assertSame(1, (int) $rows[2]['skipped']);

        // Admin manually releases answers -> review becomes visible!
        $service->setAnswersReleased($examId, true, 99);
        $afterRelease = $service->getForStudent(1, $examId);
        $this->assertTrue($afterRelease['answers_released']);
        $this->assertCount(4, $afterRelease['review']);
        $this->assertSame(1, $afterRelease['review'][1]['correct_choice']);
        $this->assertSame('wrong', $afterRelease['review'][1]['outcome']);
    }
}
