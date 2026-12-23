<?php

declare(strict_types=1);

namespace Tests\Modules\Exams;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Exams\ExamService;
use PDO;
use PHPUnit\Framework\TestCase;

class ExamElectronicLockTest extends TestCase
{
    private PDO $db;
    private ExamService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, grade INTEGER NULL, field TEXT NULL, phone TEXT NULL, national_id TEXT NULL, status TEXT NOT NULL DEFAULT "active")');
        $this->db->exec('CREATE TABLE exam_results (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id INTEGER NOT NULL,
            exam_date TEXT NOT NULL,
            exam_session_id INTEGER NULL,
            exam_session_topic_id INTEGER NULL,
            subject_id INTEGER NULL,
            topic_ids_json TEXT NULL,
            subject TEXT NOT NULL,
            chapter TEXT,
            total_q INTEGER NOT NULL,
            correct INTEGER NOT NULL,
            wrong INTEGER NOT NULL,
            skipped INTEGER NOT NULL,
            percentage REAL NOT NULL DEFAULT 0.0,
            result_source TEXT NOT NULL DEFAULT "manual"
        )');
        $this->db->exec('CREATE TABLE exam_answer_sheets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            exam_session_id INTEGER NOT NULL UNIQUE,
            student_id INTEGER NOT NULL,
            raw_answers_json TEXT NULL,
            answer_key_snapshot_json TEXT NULL,
            grading_json TEXT NULL,
            excluded_units_json TEXT NULL,
            warnings_json TEXT NULL,
            question_count INTEGER NOT NULL DEFAULT 0,
            correct_count INTEGER NOT NULL DEFAULT 0,
            wrong_count INTEGER NOT NULL DEFAULT 0,
            blank_count INTEGER NOT NULL DEFAULT 0,
            no_key_count INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT "draft",
            updated_by_user_id INTEGER NULL,
            applied_at TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )');

        $this->db->exec("INSERT INTO students (id, name, grade, field) VALUES (10, 'شاگرد الکترونیک', 12, 'تجربی')");
        $this->db->exec("INSERT INTO exam_results (id, student_id, exam_date, exam_session_id, subject, chapter, total_q, correct, wrong, skipped, percentage, result_source) VALUES (1, 10, '2026-12-20', 55, 'ریاضی', 'حد', 10, 6, 2, 2, 53.3, 'electronic')");
        $this->db->exec("INSERT INTO exam_answer_sheets (exam_session_id, student_id, status, question_count, correct_count, wrong_count, blank_count, no_key_count) VALUES (55, 10, 'applied', 10, 6, 2, 2, 0)");

        $this->service = new ExamService();
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    public function testBlocksManualScoreEditOnAppliedElectronicResultWith409(): void
    {
        try {
            $this->service->update(1, ['correct' => 8]);
            self::fail('Expected 409 ELECTRONIC_ANSWER_SHEET_LOCKED');
        } catch (ApiException $e) {
            self::assertSame(409, $e->getHttpStatus());
            self::assertSame('ELECTRONIC_ANSWER_SHEET_LOCKED', $e->getErrorCode());
        }
    }

    public function testAllowsNonScoreMetadataEditsWhenScoreFieldsAreOmitted(): void
    {
        $updated = $this->service->update(1, [
            'exam_date' => '2026-12-21',
            'chapter'   => 'پیوستگی',
        ]);

        self::assertSame('2026-12-21', $updated['exam_date']);
        self::assertSame('پیوستگی', $updated['chapter']);
        self::assertSame(6, (int) $updated['correct']);
        self::assertSame(2, (int) $updated['wrong']);
    }
}
