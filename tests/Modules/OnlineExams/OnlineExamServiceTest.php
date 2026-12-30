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
            'CREATE TABLE lernito_shelf_content (
                shelf_id INTEGER PRIMARY KEY,
                question_count INTEGER,
                effective_question_count INTEGER
            )'
        );
        $pdo->exec(
            'CREATE TABLE lernito_shelf_questions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                shelf_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                question_lernito_id TEXT NOT NULL,
                doc_type TEXT,
                sub_parts_json TEXT
            )'
        );
        $pdo->exec(
            'CREATE TABLE lernito_questions (
                lernito_id TEXT PRIMARY KEY,
                question_type TEXT,
                is_multipart INTEGER NOT NULL DEFAULT 0,
                is_descriptive INTEGER NOT NULL DEFAULT 0,
                question_html TEXT,
                choices_json TEXT,
                sub_questions_json TEXT,
                topics_json TEXT,
                primary_lesson TEXT,
                primary_chapter TEXT,
                primary_subject TEXT,
                primary_grade TEXT,
                primary_group TEXT,
                primary_segment TEXT,
                answer_html TEXT,
                answer_key_json TEXT
            )'
        );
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
                exam_session_topic_id INTEGER,
                subject_id INTEGER,
                topic_ids_json TEXT,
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

    public function testValidateSectionsRejectsOverlappingRanges(): void
    {
        $this->expectException(ApiException::class);
        OnlineExamService::validateSections([
            ['subject' => 'ریاضی', 'start_position' => 1, 'end_position' => 10],
            ['subject' => 'فیزیک', 'start_position' => 10, 'end_position' => 20],
        ], 20);
    }

    public function testLernitoSingleAndMultipartZeroBasedKeysGradeWithoutOffByOne(): void
    {
        $db = $this->makeDb();
        $service = new OnlineExamService($db);

        $db->exec("INSERT INTO lernito_shelves (id, name) VALUES (10, 'شلف ترکیبی')");

        // 4 single-part questions covering EVERY 0-based index: 0, 1, 2, 3
        $insQ = $db->prepare(
            'INSERT INTO lernito_questions (
                lernito_id, question_type, is_multipart, is_descriptive, question_html,
                choices_json, sub_questions_json, primary_lesson, primary_chapter, answer_html, answer_key_json
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        for ($ans = 0; $ans < 4; $ans++) {
            $insQ->execute([
                'q_single_' . $ans,
                'multiple_choice',
                0,
                0,
                '<p>سؤال ' . ($ans + 1) . '</p>',
                json_encode(['الف', 'ب', 'ج', 'د'], JSON_UNESCAPED_UNICODE),
                null,
                'زیست‌شناسی',
                'فصل ۱',
                '<p>توضیح ' . ($ans + 1) . '</p>',
                json_encode(['answer' => $ans, 'sub_questions' => []], JSON_UNESCAPED_UNICODE),
            ]);
            $db->prepare('INSERT INTO lernito_shelf_questions (shelf_id, position, question_lernito_id) VALUES (10, ?, ?)')
                ->execute([$ans, 'q_single_' . $ans]);
        }

        // 1 multipart question: sub 0 = descriptive (skipped), sub 1 = MCQ key 3, sub 2 = MCQ key 1
        $insQ->execute([
            'q_multi_1',
            'multipart',
            1,
            0,
            '<p>متن مشترک</p>',
            null,
            json_encode([
                ['type' => 'description', 'question' => '<p>تشریحی</p>', 'choices' => []],
                ['type' => 'multiple_choice', 'question' => '<p>بخش الف</p>', 'choices' => ['۱', '۲', '۳', '۴']],
                ['type' => 'multiple_choice', 'question' => '<p>بخش ب</p>', 'choices' => ['۱', '۲', '۳', '۴']],
            ], JSON_UNESCAPED_UNICODE),
            'شیمی',
            'فصل ۲',
            null,
            json_encode([
                'answer' => null,
                'sub_questions' => [
                    ['answer' => null, 'choice_count' => 0, 'answer_html' => null],
                    ['answer' => 3, 'choice_count' => 4, 'answer_html' => '<p>پاسخ بخش الف</p>'],
                    ['answer' => 1, 'choice_count' => 4, 'answer_html' => '<p>پاسخ بخش ب</p>'],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $db->prepare('INSERT INTO lernito_shelf_questions (shelf_id, position, question_lernito_id, sub_parts_json) VALUES (10, 4, ?, ?)')
            ->execute(['q_multi_1', json_encode([0, 1, 2])]);

        // Create exam -> question_count must be 6 (4 single + 2 MCQ subparts, skipping descriptive)
        $created = $service->createExam([
            'title' => 'آزمون لرنیتو',
            'exam_date' => '2026-12-29',
            'source_type' => 'lernito_shelf',
            'allowed_mode' => 'both',
            'shelf_id' => 10,
            'student_ids' => [1],
        ], [], 99);
        $examId = (int) $created['id'];
        $this->assertSame(6, $created['question_count']);

        // Empty answers must serialize as JSON object, not array
        $initial = $service->getForStudent(1, $examId);
        $this->assertSame('{}', json_encode($initial['answers']));

        // Interactive questions must NOT leak answer keys
        $interactive = $service->getInteractiveQuestions(1, $examId);
        $this->assertCount(6, $interactive['questions']);
        $this->assertArrayNotHasKey('correct_choice', $interactive['questions'][0]);
        $this->assertArrayNotHasKey('answer_html', $interactive['questions'][0]);
        $this->assertSame('<p>متن مشترک</p>', $interactive['questions'][4]['parent_question_html']);

        // Answer all 6 questions with the EXACT 0-based keys: [1=>0, 2=>1, 3=>2, 4=>3, 5=>3, 6=>1]
        $service->startForStudent(1, $examId, 'interactive');
        $submitted = $service->submitForStudent(1, $examId, [1 => 0, 2 => 1, 3 => 2, 4 => 3, 5 => 3, 6 => 1]);
        $this->assertSame(6, $submitted['result']['correct_count']);
        $this->assertSame(0, $submitted['result']['wrong_count']);
        $this->assertSame(0, $submitted['result']['blank_count']);
        $this->assertSame(100.0, $submitted['result']['percentage']);
        $this->assertNull($submitted['review']);

        // Re-submitting must be idempotent (no duplicate exam_results rows!)
        $service->submitForStudent(1, $examId, [1 => 3, 2 => 3]);
        $resultCount = (int) $db->query('SELECT COUNT(*) FROM exam_results')->fetchColumn();
        $this->assertSame(2, $resultCount);

        // After manual release, review exposes parent HTML, choices, and explanations
        $service->setAnswersReleased($examId, true, 99);
        $released = $service->getForStudent(1, $examId);
        $this->assertCount(6, $released['review']);
        $this->assertSame(3, $released['review'][3]['correct_choice']);
        $this->assertSame('<p>توضیح 4</p>', $released['review'][3]['answer_html']);
        $this->assertSame('<p>متن مشترک</p>', $released['review'][4]['parent_question_html']);
        $this->assertSame('<p>پاسخ بخش الف</p>', $released['review'][4]['answer_html']);
        $this->assertCount(4, $released['review'][4]['choices']);

        // Deleting the online exam must also clean up its linked exam_results rows
        $service->deleteExam($examId);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM exam_results')->fetchColumn());
    }

    public function testUpdateExamValidatesExistingKeyAndSectionsOnShrinkAndSaveBulkPreservesElectronic(): void
    {
        $db = $this->makeDb();
        $service = new OnlineExamService($db);

        $answerKey = json_encode([
            ['position' => 1, 'correct_choice' => 0],
            ['position' => 2, 'correct_choice' => 3],
            ['position' => 3, 'correct_choice' => 1],
        ], JSON_UNESCAPED_UNICODE);
        $sections = json_encode([
            ['subject' => 'ریاضی', 'start_position' => 1, 'end_position' => 3],
        ], JSON_UNESCAPED_UNICODE);
        $db->prepare(
            "INSERT INTO online_exams (title, exam_date, source_type, allowed_mode, question_count, choice_count, answer_key_json, sections_json, answers_released)
             VALUES ('آزمون کوتاه', '2026-12-29', 'uploaded_pdf', 'answer_sheet', 3, 4, ?, ?, 0)"
        )->execute([$answerKey, $sections]);
        $examId = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO online_exam_assignments (online_exam_id, student_id, status) VALUES (?, 1, 'assigned')")->execute([$examId]);

        // Shrinking question_count below existing section end_position must fail loudly
        try {
            $service->updateExam($examId, ['question_count' => 2], []);
            $this->fail('Expected shrinking question_count below section end to throw');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        // Shrinking choice_count below an existing answer key choice must fail loudly
        try {
            $service->updateExam($examId, ['choice_count' => 2], []);
            $this->fail('Expected shrinking choice_count below existing key choice to throw');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        // Submit PDF exam (exam_session_id = NULL, result_source = 'electronic')
        $service->submitForStudent(1, $examId, [1 => 0, 2 => 3, 3 => 1]);
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM exam_results')->fetchColumn());

        // Saving a manual exam on the same date via ExamResult::saveBulk must NOT wipe the electronic online exam row
        \App\Core\Database::setConnection($db);
        try {
            \App\Modules\Exams\ExamResult::saveBulk(1, '2026-12-29', [
                ['subject' => 'ادبیات', 'total_q' => 10, 'correct' => 7, 'wrong' => 1, 'skipped' => 2],
            ], null);
            $rows = $db->query('SELECT subject, result_source FROM exam_results ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
            $this->assertCount(2, $rows);
            $this->assertSame('ریاضی', $rows[0]['subject']);
            $this->assertSame('electronic', $rows[0]['result_source']);
            $this->assertSame('ادبیات', $rows[1]['subject']);
            $this->assertSame('manual', $rows[1]['result_source']);
        } finally {
            \App\Core\Database::reset();
        }
    }

    public function testRemoveStudentCleansUpLinkedExamResults(): void
    {
        $db = $this->makeDb();
        $service = new OnlineExamService($db);

        $db->exec("INSERT INTO students (id, name, grade, field) VALUES (2, 'سارا احمدی', 12, 'ریاضی')");
        $db->prepare(
            "INSERT INTO exam_results (student_id, exam_date, subject, total_q, correct, wrong, skipped, result_source)
             VALUES (2, '2026-12-29', 'ادبیات', 5, 5, 0, 0, 'manual')"
        )->execute();

        $answerKey = json_encode([['position' => 1, 'correct_choice' => 2]], JSON_UNESCAPED_UNICODE);
        $sections = json_encode([['subject' => 'فیزیک', 'start_position' => 1, 'end_position' => 1]], JSON_UNESCAPED_UNICODE);
        $db->prepare(
            "INSERT INTO online_exams (title, exam_date, source_type, allowed_mode, question_count, choice_count, answer_key_json, sections_json, answers_released)
             VALUES ('آزمون تک‌سوالی', '2026-12-29', 'uploaded_pdf', 'answer_sheet', 1, 4, ?, ?, 0)"
        )->execute([$answerKey, $sections]);
        $examId = (int) $db->lastInsertId();
        $db->prepare("INSERT INTO online_exam_assignments (online_exam_id, student_id, status) VALUES (?, 2, 'assigned')")->execute([$examId]);

        $service->submitForStudent(2, $examId, [1 => 2]);
        $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM exam_results WHERE student_id = 2')->fetchColumn());

        $service->removeStudent($examId, 2);
        $remaining = $db->query('SELECT subject, result_source FROM exam_results WHERE student_id = 2')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $remaining);
        $this->assertSame('ادبیات', $remaining[0]['subject']);
    }
}
