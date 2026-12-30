<?php

declare(strict_types=1);

namespace Tests\Modules\Exams;

use App\Core\Authorization;
use App\Modules\Exams\QuestionAnalyticsService;
use App\Modules\Lernito\QuestionNormalizer;
use App\Modules\Mcp\McpAnalyticsService;
use App\Modules\Mcp\McpPiiSanitizer;
use PDO;
use PHPUnit\Framework\TestCase;

final class QuestionAnalyticsServiceTest extends TestCase
{
    private PDO $pdo;
    private QuestionAnalyticsService $service;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec("
            CREATE TABLE students (
                id INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                grade INTEGER NOT NULL,
                field TEXT,
                phone TEXT,
                national_id TEXT,
                is_active INTEGER DEFAULT 1,
                created_at TEXT
            );
            CREATE TABLE lernito_shelves (
                id INTEGER PRIMARY KEY,
                lernito_id TEXT NOT NULL,
                account TEXT NOT NULL,
                name TEXT NOT NULL,
                display_name TEXT,
                record_count INTEGER DEFAULT 0
            );
            CREATE TABLE lernito_shelf_questions (
                id INTEGER PRIMARY KEY,
                shelf_id INTEGER NOT NULL,
                question_lernito_id TEXT NOT NULL,
                position INTEGER NOT NULL,
                doc_type TEXT DEFAULT 'Question',
                sub_parts_json TEXT
            );
            CREATE TABLE lernito_questions (
                id INTEGER PRIMARY KEY,
                lernito_id TEXT NOT NULL,
                question_type TEXT DEFAULT 'multipleChoice',
                is_multipart INTEGER DEFAULT 0,
                is_descriptive INTEGER DEFAULT 0,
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
                topics_json TEXT
            );
            CREATE TABLE exam_sessions (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                shelf_id INTEGER NOT NULL,
                exam_date TEXT NOT NULL,
                shelf_name_snapshot TEXT,
                total_questions INTEGER DEFAULT 0
            );
            CREATE TABLE exam_session_questions (
                id INTEGER PRIMARY KEY,
                exam_session_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                question_lernito_id TEXT NOT NULL,
                doc_type TEXT DEFAULT 'Question',
                sub_parts_json TEXT
            );
            CREATE TABLE exam_answer_sheets (
                id INTEGER PRIMARY KEY,
                exam_session_id INTEGER NOT NULL,
                student_id INTEGER NOT NULL,
                status TEXT NOT NULL,
                grading_json TEXT NOT NULL
            );
        ");

        $this->service = new QuestionAnalyticsService($this->pdo);
    }

    public function testNormalizerPreservesZeroDifficultyAndPerPartMixedDifficulty(): void
    {
        $single = [
            '_id'         => 'q_single_easy',
            'type'        => 'multipleChoice',
            'count'       => 1,
            'difficulty'  => 0,
            'question'    => '<p>Easy?</p>',
            'choices'     => ['a', 'b', 'c', 'd'],
            'numOfExpand' => 512,
            'examScore'   => 1.25,
            'flags'       => ['isBuggy' => false, 'hasBugReport' => true],
            'references'  => [
                ['kind' => 'Authored', 'type' => 'تالیفی'],
                ['kind' => 'Exam', 'type' => 'کنکور سراسری', 'year' => 1403],
            ],
            'topics' => [[
                'segment'      => 'متوسطه 2',
                'group'        => 'علوم تجربی',
                'grade'        => 'دوازدهم',
                'lesson'       => 'زیست‌شناسی',
                'chapter'      => 'فصل ۱',
                'subject0'     => 'مولکول‌های اطلاعاتی',
                'subject1'     => 'ساختار DNA',
                'subject2'     => 'پیوند فسفودی‌استر',
                'branchString' => 'زیست/دوازدهم/فصل۱/DNA',
                'isMainTopic'  => true,
            ]],
        ];

        $norm = QuestionNormalizer::normalizeQuestion($single, 'motevasete2');
        $this->assertSame(0, $norm['question']['difficulty'], 'difficulty=0 must be preserved as int 0');
        $this->assertSame(0, $norm['parts'][0]['difficulty']);
        $this->assertSame('Exam', $norm['question']['primary_ref_kind']);
        $this->assertSame('کنکور سراسری', $norm['question']['primary_ref_type']);
        $this->assertSame(1403, $norm['question']['primary_ref_year']);
        $this->assertSame(0, $norm['question']['is_buggy']);
        $this->assertSame(1, $norm['question']['has_bug_report']);
        $this->assertSame(512, $norm['question']['num_of_expand']);
        $this->assertSame(1.25, $norm['question']['exam_score']);
        $this->assertSame('ساختار DNA', $norm['parts'][0]['subject1']);
        $this->assertSame('پیوند فسفودی‌استر', $norm['parts'][0]['subject2']);
        $this->assertSame('زیست/دوازدهم/فصل۱/DNA', $norm['parts'][0]['branch_string']);

        $multipart = [
            '_id'          => 'q_multi_mixed',
            'count'        => 2,
            'subQuestions' => [
                [
                    'type'       => 'multipleChoice',
                    'difficulty' => 0,
                    'question'   => '<p>Part 0</p>',
                    'choices'    => ['1', '2', '3', '4'],
                    'topics'     => [['lesson' => 'فیزیک', 'subject0' => 'سینماتیک', 'subject1' => 'سرعت ثابت', 'isMainTopic' => true]],
                ],
                [
                    'type'       => 'multipleChoice',
                    'difficulty' => 4,
                    'question'   => '<p>Part 1</p>',
                    'choices'    => ['1', '2', '3', '4'],
                    'topics'     => [['lesson' => 'فیزیک', 'subject0' => 'سینماتیک', 'subject1' => 'شتاب ثابت', 'isMainTopic' => true]],
                ],
            ],
            'references' => [['kind' => 'Exam', 'type' => 'امتحان نهایی', 'year' => '1402']],
            'flags'      => ['isBuggy' => false],
        ];

        $meta = QuestionNormalizer::extractAnalyticsMetadata($multipart);
        $this->assertSame(0, $meta['question']['difficulty']);
        $this->assertSame(0, $meta['parts'][0]['difficulty']);
        $this->assertSame(4, $meta['parts'][1]['difficulty']);
        $this->assertSame('سرعت ثابت', $meta['parts'][0]['subject1']);
        $this->assertSame('شتاب ثابت', $meta['parts'][1]['subject1']);
        $this->assertSame(1402, $meta['question']['primary_ref_year']);
    }

    public function testDifficultyAndReferenceAnalyticsWithBugFilterAndCrossTabs(): void
    {
        $this->seedAnalyticsDataset();

        // Add optional migration 037 and 045 tables for cross-tab assertions
        $this->pdo->exec("
            CREATE TABLE question_mark_tags (
                id INTEGER PRIMARY KEY,
                slug TEXT NOT NULL,
                label TEXT NOT NULL
            );
            CREATE TABLE teacher_question_marks (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                exam_session_id INTEGER NOT NULL,
                lernito_question_id TEXT NOT NULL,
                unit_key TEXT NOT NULL
            );
            CREATE TABLE teacher_question_mark_tags (
                mark_id INTEGER NOT NULL,
                tag_id INTEGER NOT NULL
            );
            CREATE TABLE student_notebook_quizzes (
                id INTEGER PRIMARY KEY,
                student_id INTEGER NOT NULL,
                status TEXT NOT NULL,
                items_json TEXT NOT NULL,
                answers_json TEXT NOT NULL,
                created_at TEXT NOT NULL
            );

            INSERT INTO question_mark_tags (id, slug, label) VALUES (1, 'carelessness', 'بی‌دقتی');
            INSERT INTO teacher_question_marks (id, student_id, exam_session_id, lernito_question_id, unit_key)
                VALUES (10, 1, 100, 'q_multi', 'part:0');
            INSERT INTO teacher_question_mark_tags (mark_id, tag_id) VALUES (10, 1);

            INSERT INTO student_notebook_quizzes (id, student_id, status, items_json, answers_json, created_at)
                VALUES (
                    1, 1, 'completed',
                    '[{\"item_key\":\"100|q_multi|part:0\",\"lernito_question_id\":\"q_multi\",\"sub_part_index\":0,\"original_outcome\":\"wrong\",\"correct_choice\":2},{\"item_key\":\"100|q_multi|part:1\",\"lernito_question_id\":\"q_multi\",\"sub_part_index\":1,\"original_outcome\":\"blank\",\"correct_choice\":1}]',
                    '{\"100|q_multi|part:0\":2,\"100|q_multi|part:1\":null}',
                    '2026-12-20 10:00:00'
                );
        ");

        $diff = $this->service->difficultyBreakdown([
            'student_id' => 1,
            'from'       => '2026-12-01',
            'to'         => '2026-12-30',
        ]);

        // Per-part difficulty: q_multi part 0 (easy, wrong), q_buggy (easy, correct), q_multi part 1 (hard, blank), q_med (medium, correct)
        $this->assertSame(2, $diff['buckets']['easy']['total']);
        $this->assertSame(1, $diff['buckets']['easy']['correct']);
        $this->assertSame(1, $diff['buckets']['easy']['wrong']);
        $this->assertSame(50.0, $diff['buckets']['easy']['accuracy']);
        $this->assertSame(33.33, $diff['buckets']['easy']['konkur_pct']);
        $this->assertSame(1, $diff['buckets']['medium']['correct']);
        $this->assertSame(1, $diff['buckets']['hard']['blank']);
        $this->assertSame(1, $diff['quality_summary']['excluded_units']);
        $this->assertSame(1, $diff['quality_summary']['bug_reported_units']);
        $this->assertSame(1, $diff['quality_summary']['no_key_units']);

        // Cross-tab teacher mark tag lands on exact part difficulty ('easy')
        $this->assertCount(1, $diff['cross_tabs']['by_teacher_mark_tag']);
        $this->assertSame('carelessness', $diff['cross_tabs']['by_teacher_mark_tag'][0]['slug']);
        $this->assertSame(1, $diff['cross_tabs']['by_teacher_mark_tag'][0]['buckets']['easy']);

        // Cross-tab notebook recovery per difficulty
        $rec = $diff['cross_tabs']['notebook_recovery_by_difficulty'];
        $this->assertNotNull($rec);
        $this->assertSame(100.0, $rec['easy']['recovery_rate']);
        $this->assertSame(0.0, $rec['hard']['recovery_rate']);

        // Excluding bug-reported questions filters q_buggy out of easy bucket
        $filtered = $this->service->difficultyBreakdown([
            'student_id'           => 1,
            'from'                 => '2026-12-01',
            'to'                   => '2026-12-30',
            'exclude_bug_reported' => true,
        ]);
        $this->assertSame(1, $filtered['buckets']['easy']['total']);
        $this->assertSame(1, $filtered['quality_summary']['filtered_out_bug_units']);

        // Reference breakdown groups exact types cleanly
        $refs = $this->service->referenceBreakdown([
            'student_id' => 1,
            'from'       => '2026-12-01',
            'to'         => '2026-12-30',
        ]);
        $groups = array_column($refs['by_group'], null, 'group');
        $this->assertArrayHasKey('konkur', $groups);
        $this->assertArrayHasKey('alavi_and_institutes', $groups);
        $this->assertSame(2, $groups['konkur']['total']); // q_multi part 0 + part 1
        $this->assertSame(2.0, $groups['konkur']['avg_difficulty_index']); // (0 + 4) / 2
    }

    public function testDiagnosticPatternsAndStaffRbacRule(): void
    {
        $easyLeak = QuestionAnalyticsService::classifyDifficultyProfile([
            'easy'   => QuestionAnalyticsService::buildMetrics(6, 1, 3),
            'medium' => QuestionAnalyticsService::buildMetrics(6, 2, 2),
            'hard'   => QuestionAnalyticsService::buildMetrics(2, 1, 7),
        ]);
        $this->assertSame('easy_blank_leak', $easyLeak['primary_pattern']);

        $hardTrap = QuestionAnalyticsService::classifyDifficultyProfile([
            'easy'   => QuestionAnalyticsService::buildMetrics(8, 1, 1),
            'medium' => QuestionAnalyticsService::buildMetrics(6, 2, 2),
            'hard'   => QuestionAnalyticsService::buildMetrics(2, 6, 2),
        ]);
        $this->assertSame('hard_negative_trap', $hardTrap['primary_pattern']);

        $smart = QuestionAnalyticsService::classifyDifficultyProfile([
            'easy'   => QuestionAnalyticsService::buildMetrics(8, 1, 1),
            'medium' => QuestionAnalyticsService::buildMetrics(7, 2, 1),
            'hard'   => QuestionAnalyticsService::buildMetrics(3, 1, 6),
        ]);
        $this->assertSame('smart_skipper', $smart['primary_pattern']);

        $staffRule = Authorization::getRule('staff');
        $this->assertNotNull($staffRule);
        $this->assertSame(['admin', 'supporter', 'teacher'], $staffRule['roles']);
    }

    public function testShelfProfileAndMcpSanitization(): void
    {
        $this->seedAnalyticsDataset();

        $profile = $this->service->shelfDifficultyProfile(['exam_session_id' => 100]);
        $this->assertSame(1.5, $profile['profile']['difficulty_index']); // (0, 4, 2, 0) => 6/4 = 1.5
        $this->assertSame('متوسط', $profile['profile']['difficulty_label']);
        $this->assertNotNull($profile['session_performance']);

        $mcp = new McpAnalyticsService($this->pdo);
        $studentProfile = McpPiiSanitizer::sanitize($mcp->studentProfile(1, [
            'from' => '2026-12-01',
            'to'   => '2026-12-30',
        ]));
        $this->assertNotNull($studentProfile['difficulty_profile']);
        $this->assertArrayNotHasKey('phone', $studentProfile['student']);
        $this->assertArrayNotHasKey('national_id', $studentProfile['student']);
    }

    private function seedAnalyticsDataset(): void
    {
        $this->pdo->exec("
            INSERT INTO students (id, name, grade, field, phone, national_id, is_active, created_at)
                VALUES (1, 'علی رضایی', 12, 'تجربی', '09120001111', '0011223344', 1, '2026-10-01 08:00:00');
            INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count)
                VALUES (10, 'shelf_1', 'motevasete2', 'آزمون ۱', 3);

            INSERT INTO lernito_questions (id, lernito_id, is_multipart, difficulty, primary_lesson, primary_subject, primary_ref_kind, primary_ref_type, primary_ref_year, is_buggy, has_bug_report, num_of_expand)
            VALUES
                (1, 'q_multi', 1, 0, 'فیزیک', 'سینماتیک', 'Exam', 'کنکور سراسری', 1403, 0, 0, 600),
                (2, 'q_med',   0, 2, 'شیمی',  'استوکیومتری', 'Exam', 'علوی', 1400, 0, 0, 200),
                (3, 'q_buggy', 0, 0, 'زیست‌شناسی', 'ژنتیک', 'Authored', 'تالیفی', 1397, 0, 1, 40);

            INSERT INTO lernito_question_parts (id, question_id, part_index, part_type, is_descriptive, difficulty, lesson, subject, subject1)
            VALUES
                (1, 1, 0, 'multipleChoice', 0, 0, 'فیزیک', 'سینماتیک', 'سرعت ثابت'),
                (2, 1, 1, 'multipleChoice', 0, 4, 'فیزیک', 'سینماتیک', 'شتاب ثابت'),
                (3, 2, 0, 'multipleChoice', 0, 2, 'شیمی',  'استوکیومتری', 'مول'),
                (4, 3, 0, 'multipleChoice', 0, 0, 'زیست‌شناسی', 'ژنتیک', 'میوز');

            INSERT INTO exam_sessions (id, student_id, shelf_id, exam_date, shelf_name_snapshot, total_questions)
                VALUES (100, 1, 10, '2026-12-15', 'آزمون ۱', 4);
            INSERT INTO exam_session_questions (id, exam_session_id, position, question_lernito_id, sub_parts_json)
            VALUES
                (1, 100, 0, 'q_multi', '[0,1]'),
                (2, 100, 1, 'q_med', NULL),
                (3, 100, 2, 'q_buggy', NULL);

            INSERT INTO exam_answer_sheets (id, exam_session_id, student_id, status, grading_json)
            VALUES (
                1, 100, 1, 'applied',
                '{\"position_encoding\":\"effective_units_v1\",\"per_question\":[{\"position\":1,\"question_id\":\"q_multi\",\"sub_part_index\":0,\"outcome\":\"wrong\",\"canonical_lesson\":\"فیزیک\"},{\"position\":2,\"question_id\":\"q_multi\",\"sub_part_index\":1,\"outcome\":\"blank\",\"canonical_lesson\":\"فیزیک\"},{\"position\":3,\"question_id\":\"q_med\",\"sub_part_index\":null,\"outcome\":\"correct\",\"canonical_lesson\":\"شیمی\"},{\"position\":4,\"question_id\":\"q_buggy\",\"sub_part_index\":null,\"outcome\":\"correct\",\"canonical_lesson\":\"زیست‌شناسی\"},{\"position\":5,\"question_id\":\"q_med\",\"sub_part_index\":null,\"outcome\":\"excluded\",\"canonical_lesson\":\"شیمی\"},{\"position\":6,\"question_id\":\"q_med\",\"sub_part_index\":null,\"outcome\":\"no_key\",\"canonical_lesson\":\"شیمی\"}]}'
            );
        ");
    }
}
