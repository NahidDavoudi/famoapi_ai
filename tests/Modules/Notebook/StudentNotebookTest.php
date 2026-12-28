<?php

declare(strict_types=1);

namespace Tests\Modules\Notebook;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Notebook\StudentNotebookPdfService;
use App\Modules\Notebook\StudentNotebookQuizService;
use App\Modules\Notebook\StudentNotebookService;
use PDO;
use PHPUnit\Framework\TestCase;

final class StudentNotebookTest extends TestCase
{
    private PDO $db;
    private StudentNotebookService $notebook;
    private StudentNotebookQuizService $quiz;
    private StudentNotebookPdfService $pdf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, grade INTEGER, field TEXT)');
        $this->db->exec('CREATE TABLE instructors (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE exam_sessions (id INTEGER PRIMARY KEY, student_id INTEGER, shelf_id INTEGER, exam_date TEXT, shelf_name_snapshot TEXT, created_at TEXT)');
        $this->db->exec('CREATE TABLE exam_answer_sheets (exam_session_id INTEGER, student_id INTEGER, status TEXT, grading_json TEXT)');
        $this->db->exec('CREATE TABLE lernito_questions (id INTEGER PRIMARY KEY AUTOINCREMENT, lernito_id TEXT UNIQUE, question_type TEXT, question_html TEXT, choices_json TEXT, sub_questions_json TEXT, topics_json TEXT, primary_lesson TEXT, answer_html TEXT, answer_key_json TEXT)');
        $this->db->exec('CREATE TABLE lernito_question_parts (id INTEGER PRIMARY KEY AUTOINCREMENT, question_id INTEGER, part_index INTEGER, lesson TEXT)');
        $this->db->exec('CREATE TABLE question_mark_tags (id INTEGER PRIMARY KEY, slug TEXT, label TEXT, sort_order INTEGER DEFAULT 0)');
        $this->db->exec('CREATE TABLE teacher_question_marks (id INTEGER PRIMARY KEY, student_id INTEGER, exam_session_id INTEGER, lernito_question_id TEXT, sub_part_index INTEGER NULL, unit_key TEXT, standard_lesson_snapshot TEXT, instructor_id INTEGER, classroom_id INTEGER, referral_id INTEGER)');
        $this->db->exec('CREATE TABLE teacher_question_mark_tags (mark_id INTEGER, tag_id INTEGER)');
        $this->db->exec('CREATE TABLE student_notebook_progress (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER NOT NULL, exam_session_id INTEGER NOT NULL, lernito_question_id TEXT NOT NULL, unit_key TEXT NOT NULL, status TEXT NOT NULL, updated_at TEXT, UNIQUE(student_id, exam_session_id, lernito_question_id, unit_key))');
        $this->db->exec('CREATE TABLE student_notebook_quizzes (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER NOT NULL, title TEXT NOT NULL, filters_json TEXT, items_json TEXT NOT NULL, answers_json TEXT, subject_stats_json TEXT, status TEXT NOT NULL, total_questions INTEGER DEFAULT 0, correct_count INTEGER DEFAULT 0, wrong_count INTEGER DEFAULT 0, blank_count INTEGER DEFAULT 0, recovered_count INTEGER DEFAULT 0, previous_issue_count INTEGER DEFAULT 0, percentage REAL, duration_seconds INTEGER, started_at TEXT, completed_at TEXT, created_at TEXT)');
        $this->db->exec('CREATE TABLE student_notebook_quiz_links (id INTEGER PRIMARY KEY AUTOINCREMENT, token_hash TEXT UNIQUE NOT NULL, quiz_id INTEGER NOT NULL, student_id INTEGER NOT NULL, expires_at TEXT NOT NULL, revoked_at TEXT NULL, last_viewed_at TEXT NULL, created_at TEXT NOT NULL)');

        $this->seedFixture();
        $this->notebook = new StudentNotebookService($this->db);
        $this->quiz = new StudentNotebookQuizService($this->notebook);
        $this->pdf = new StudentNotebookPdfService($this->notebook);
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    private function seedFixture(): void
    {
        $this->db->exec("INSERT INTO students VALUES (10, 'علی رضایی', 12, 'تجربی'), (99, 'سارا مرادی', 11, 'ریاضی')");
        $this->db->exec("INSERT INTO instructors VALUES (5, 'استاد حبیبی')");

        $choices = json_encode(['الف', 'ب', 'ج', 'د'], JSON_UNESCAPED_UNICODE);
        $stmt = $this->db->prepare(
            'INSERT INTO lernito_questions (lernito_id, question_type, question_html, choices_json, sub_questions_json, topics_json, primary_lesson, answer_html, answer_key_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        // Q1: wrong + marked (must NOT duplicate)
        $stmt->execute(['q_phys_1', 'multipleChoice', '<p>سوال فیزیک ۱</p>', $choices, '[]', '[]', 'فیزیک', '<p>پاسخ فیزیک ۱</p>', json_encode(['answer' => 1])]);
        // Q2: blank
        $stmt->execute(['q_bio_1', 'multipleChoice', '<p>سوال زیست ۱</p>', $choices, '[]', '[]', 'زیست شناسی', '<p>پاسخ زیست ۱</p>', json_encode(['answer' => 2])]);
        // Q3: correct + marked (MUST appear in notebook)
        $stmt->execute(['q_chem_1', 'multipleChoice', '<p>سوال شیمی ۱</p>', $choices, '[]', '[]', 'شیمی', '<p>پاسخ شیمی ۱</p>', json_encode(['answer' => 0])]);
        // Q4: correct + NOT marked (must NOT appear)
        $stmt->execute(['q_chem_2', 'multipleChoice', '<p>سوال شیمی ۲</p>', $choices, '[]', '[]', 'شیمی', '<p>پاسخ شیمی ۲</p>', json_encode(['answer' => 3])]);
        // Q5: other student's wrong question (must NEVER leak)
        $stmt->execute(['q_other_1', 'multipleChoice', '<p>سوال شاگرد دیگر</p>', $choices, '[]', '[]', 'فیزیک', '<p>پاسخ دیگر</p>', json_encode(['answer' => 0])]);

        $this->db->exec("INSERT INTO exam_sessions VALUES
            (101, 10, 1, '2026-12-20', 'آزمون اول', '2026-12-20 08:00:00'),
            (102, 10, 2, '2026-12-27', 'آزمون پیش‌نویس', '2026-12-27 08:00:00'),
            (201, 99, 3, '2026-12-20', 'آزمون سارا', '2026-12-20 08:00:00')");

        $grading101 = json_encode([
            'per_question' => [
                ['position' => 1, 'question_id' => 'q_phys_1', 'sub_part_index' => null, 'outcome' => 'wrong', 'choice' => 0, 'correct' => 1, 'lesson' => 'فیزیک', 'chapter' => 'حرکت'],
                ['position' => 2, 'question_id' => 'q_bio_1', 'sub_part_index' => null, 'outcome' => 'blank', 'choice' => null, 'correct' => 2, 'lesson' => 'زیست', 'chapter' => 'سلول'],
                ['position' => 3, 'question_id' => 'q_chem_1', 'sub_part_index' => null, 'outcome' => 'correct', 'choice' => 0, 'correct' => 0, 'lesson' => 'شیمی', 'chapter' => 'استوکیومتری'],
                ['position' => 4, 'question_id' => 'q_chem_2', 'sub_part_index' => null, 'outcome' => 'correct', 'choice' => 3, 'correct' => 3, 'lesson' => 'شیمی', 'chapter' => 'محلول'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $gradingDraft = json_encode([
            'per_question' => [
                ['position' => 1, 'question_id' => 'q_other_1', 'sub_part_index' => null, 'outcome' => 'wrong', 'choice' => 1, 'correct' => 0, 'lesson' => 'فیزیک'],
            ],
        ], JSON_UNESCAPED_UNICODE);

        $insSheet = $this->db->prepare('INSERT INTO exam_answer_sheets VALUES (?, ?, ?, ?)');
        $insSheet->execute([101, 10, 'applied', $grading101]);
        $insSheet->execute([102, 10, 'draft', $gradingDraft]);
        $insSheet->execute([201, 99, 'applied', $gradingDraft]);

        $this->db->exec("INSERT INTO question_mark_tags VALUES (1, 'carelessness', 'بی‌دقتی', 1), (2, 'conceptual', 'ضعف مفهومی', 2)");
        $this->db->exec("INSERT INTO teacher_question_marks VALUES
            (1, 10, 101, 'q_phys_1', NULL, 'single', 'فیزیک', 5, 1, 1),
            (2, 10, 101, 'q_chem_1', NULL, 'single', 'شیمی', 5, 1, 1),
            (3, 99, 201, 'q_other_1', NULL, 'single', 'فیزیک', 5, 1, 2)");
        $this->db->exec('INSERT INTO teacher_question_mark_tags VALUES (1, 1), (1, 2), (2, 1)');
    }

    public function testNotebookMergesDeduplicatesCanonicalizesAndIsolatesOwnership(): void
    {
        $summary = $this->notebook->getSummary(10);
        self::assertSame(3, $summary['totals']['all']);
        self::assertSame(1, $summary['totals']['wrong']);
        self::assertSame(1, $summary['totals']['blank']);
        self::assertSame(2, $summary['totals']['marked']);
        self::assertSame(3, $summary['totals']['needs_review']);
        self::assertSame(0, $summary['totals']['mastered']);

        // Raw 'زیست' canonicalizes to 'زیست‌شناسی'
        $lessons = array_column($summary['by_lesson'], 'lesson');
        self::assertContains('زیست‌شناسی', $lessons);
        self::assertContains('فیزیک', $lessons);
        self::assertContains('شیمی', $lessons);

        $all = $this->notebook->listItems(10, []);
        $ids = array_column($all['items'], 'lernito_question_id');
        self::assertSame(['q_phys_1', 'q_bio_1', 'q_chem_1'], $ids);
        self::assertNotContains('q_chem_2', $ids);
        self::assertNotContains('q_other_1', $ids);

        // Teacher tags and instructor name are included
        self::assertSame('استاد حبیبی', $all['items'][0]['instructor_name']);
        self::assertSame(['بی‌دقتی', 'ضعف مفهومی'], array_column($all['items'][0]['mark_tags'], 'label'));

        // Category + canonical lesson + tag filters
        self::assertCount(1, $this->notebook->listItems(10, ['category' => 'wrong'])['items']);
        self::assertCount(1, $this->notebook->listItems(10, ['category' => 'blank'])['items']);
        self::assertCount(2, $this->notebook->listItems(10, ['category' => 'marked'])['items']);
        self::assertCount(1, $this->notebook->listItems(10, ['lesson' => 'زیست'])['items']);
        self::assertCount(2, $this->notebook->listItems(10, ['tag_id' => 1])['items']);

        // Mastery progress update persists and blocks foreign items
        $key = $all['items'][0]['item_key'];
        $updated = $this->notebook->setItemProgress(10, $key, 'mastered');
        self::assertSame('mastered', $updated['status']);
        self::assertSame(1, $this->notebook->getSummary(10)['totals']['mastered']);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->notebook->setItemProgress(99, $key, 'mastered');
    }

    public function testPdfPayloadUsesOneBasedAnswerKeysAndEnforcesCap(): void
    {
        $entries = $this->notebook->getFilteredEntries(10, ['lesson' => 'فیزیک']);
        $built = $this->pdf->buildRenderPayload(10, 'علی رضایی', $entries, ['lesson' => 'فیزیک'], 'answersheet');
        self::assertSame('answersheet', $built['payload']['type']);
        self::assertSame(2, $built['payload']['docs'][0]['answerKey']); // 0-based 1 => 1-based 2
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{8,64}$/', $built['payload']['shelf']['_id']);
        self::assertStringContainsString('دفترچه اشتباهات', $built['download_file_name']);
        self::assertStringContainsString('پاسخنامه', $built['download_file_name']);

        self::assertSame(50, StudentNotebookPdfService::MAX_QUESTIONS);

        // Seed 51 wrong questions for student 77 and verify hard cap rejects with 422 TOO_MANY_QUESTIONS
        $this->db->exec("INSERT INTO students VALUES (77, 'تست سقف', 12, 'تجربی')");
        $this->db->exec("INSERT INTO exam_sessions VALUES (301, 77, 1, '2026-12-28', 'آزمون بزرگ', '2026-12-28 08:00:00')");
        $bigPerQ = [];
        for ($i = 1; $i <= 51; $i++) {
            $bigPerQ[] = ['position' => $i, 'question_id' => 'q_phys_1', 'sub_part_index' => $i, 'outcome' => 'wrong', 'choice' => 0, 'correct' => 1, 'lesson' => 'فیزیک'];
        }
        $this->db->prepare('INSERT INTO exam_answer_sheets VALUES (301, 77, ?, ?)')->execute([
            'applied',
            json_encode(['per_question' => $bigPerQ], JSON_UNESCAPED_UNICODE),
        ]);
        try {
            $this->pdf->generateAndDownload(77, [], 'question');
            self::fail('Expected TOO_MANY_QUESTIONS ApiException');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getHttpStatus());
            self::assertSame('TOO_MANY_QUESTIONS', $e->getErrorCode());
        }
    }

    public function testPracticeQuizGradesWithKonkurNegativeMarkingAndSharesPublicLink(): void
    {
        self::assertSame(33.3, StudentNotebookQuizService::calculateKonkurPercentage(1, 0, 3));
        self::assertSame(22.2, StudentNotebookQuizService::calculateKonkurPercentage(1, 1, 3));
        self::assertSame(-11.1, StudentNotebookQuizService::calculateKonkurPercentage(0, 1, 3));

        $quiz = $this->quiz->createQuiz(10, ['limit' => 10, 'shuffle' => false]);
        self::assertSame(3, $quiz['total_questions']);
        // Answers MUST NOT leak before submission
        self::assertArrayNotHasKey('correct_choice', $quiz['questions'][0]);
        self::assertArrayNotHasKey('answer_html', $quiz['questions'][0]);

        // Answer q_phys_1 CORRECT (1), q_bio_1 WRONG (0 instead of 2), q_chem_1 BLANK (null)
        $result = $this->quiz->submitQuiz(10, $quiz['id'], [
            '101|q_phys_1|single' => 1,
            '101|q_bio_1|single'  => 0,
            '101|q_chem_1|single' => null,
        ], 125);

        self::assertSame('completed', $result['status']);
        self::assertSame(1, $result['correct_count']);
        self::assertSame(1, $result['wrong_count']);
        self::assertSame(1, $result['blank_count']);
        self::assertSame(22.2, $result['percentage']); // ((1*3 - 1) / 9) * 100
        self::assertSame(1, $result['recovered_count']);
        self::assertSame(2, $result['previous_issue_count']); // q_phys_1 (wrong) + q_bio_1 (blank)

        // Mark correctly answered question as mastered
        $mastered = $this->quiz->markCorrectAsMastered(10, $quiz['id']);
        self::assertSame(1, $mastered['marked_count']);
        self::assertSame(1, $this->notebook->getSummary(10)['totals']['mastered']);

        // Public share link lifecycle
        putenv('PUBLIC_SITE_URL=https://famoacademy.ir');
        $_ENV['PUBLIC_SITE_URL'] = 'https://famoacademy.ir';
        $link = $this->quiz->createShareLink(10, $quiz['id']);
        self::assertStringStartsWith('https://famoacademy.ir/q/', $link['share_url']);

        $public = $this->quiz->getPublicSharedQuiz($link['token']);
        self::assertSame('علی رضایی', $public['student']['name']);
        self::assertSame(22.2, $public['percentage']);
        self::assertArrayNotHasKey('questions', $public); // privacy: summary only

        // Revoked link returns uniform 404
        $revoked = $this->quiz->revokeShareLinks(10, $quiz['id']);
        self::assertTrue($revoked['revoked']);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->quiz->getPublicSharedQuiz($link['token']);
    }
}
