<?php

declare(strict_types=1);

namespace Tests\Modules\Exams;

use App\Modules\Exams\AnswerSheetService;
use App\Modules\Exams\ExamSessionRepository;
use Tests\TestCase;

/**
 * Regression tests for the electronic answer sheet key resolution.
 *
 * Covers two silent-failure classes found in production (exam #67):
 *   1. Off-by-one: Lernito answers are 1-based; grading needs 0-based indexes.
 *   2. Multipart exams: one position maps to ONE sub-part index; the key lives
 *      in `sub_questions[<index>].answer`, not the top-level answer.
 */
final class AnswerSheetServiceTest extends TestCase
{
    /**
     * @param array<int, mixed> $args
     * @return mixed
     */
    private static function invokePrivate(object $service, string $method, array $args)
    {
        $ref = new \ReflectionMethod($service, $method);
        $ref->setAccessible(true);
        return $ref->invokeArgs($service, $args);
    }

    public function testNormalizeLernitoAnswerConvertsOneBasedToZeroBased(): void
    {
        $service = new AnswerSheetService();

        // 4 choices: answer 1 -> 0, 4 -> 3 (mirrors TS normalizeAnswer)
        $this->assertSame(0, self::invokePrivate($service, 'normalizeLernitoAnswer', [1, 4]));
        $this->assertSame(3, self::invokePrivate($service, 'normalizeLernitoAnswer', [4, 4]));
        $this->assertSame(1, self::invokePrivate($service, 'normalizeLernitoAnswer', [2, 4]));

        // 0 stays 0 (legacy data), out-of-range and non-integers -> null
        $this->assertSame(0, self::invokePrivate($service, 'normalizeLernitoAnswer', [0, 4]));
        $this->assertNull(self::invokePrivate($service, 'normalizeLernitoAnswer', [5, 4]));
        $this->assertNull(self::invokePrivate($service, 'normalizeLernitoAnswer', [-1, 4]));
        $this->assertNull(self::invokePrivate($service, 'normalizeLernitoAnswer', [null, 4]));
        $this->assertNull(self::invokePrivate($service, 'normalizeLernitoAnswer', ['abc', 4]));

        // Numeric strings are accepted ("2" of 4 -> 1)
        $this->assertSame(1, self::invokePrivate($service, 'normalizeLernitoAnswer', ['2', 4]));

        // No choices known: only 0 stays valid
        $this->assertSame(0, self::invokePrivate($service, 'normalizeLernitoAnswer', [0, 0]));
        $this->assertNull(self::invokePrivate($service, 'normalizeLernitoAnswer', [3, 0]));
    }

    public function testLoadAnswerKeysResolvesSubPartKeysForMultipartQuestions(): void
    {
        $db = $this->db;

        // One multipart question: 3 sub-questions.
        // Sub #1 (0-based) key = 3 (1-based) -> must resolve to 2 (0-based).
        $db->prepare(
            'INSERT INTO lernito_questions
                (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                 difficulty, question_html, choices_json, sub_questions_json, topics_json,
                 references_json, flags_json, has_topic, primary_segment, primary_group,
                 primary_grade, primary_lesson, primary_chapter, primary_subject,
                 answer_key_json, lernito_version, lernito_created_at, raw_json, last_synced_at)
             VALUES
                (:lernito_id, :account, :type, 1, 0, 3, 2, :html,
                 NULL, :subq, NULL, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
                 1, :created, :raw, :synced)'
        )->execute([
            ':lernito_id' => 'asheet_q_multipart',
            ':account'    => 'motevasete2',
            ':type'       => 'multipart',
            ':html'       => '<p>Q</p>',
            ':subq'       => json_encode([
                ['type' => 'multipleChoice', 'choices' => ['1', '2', '3', '4'], 'answer' => null],
                ['type' => 'multipleChoice', 'choices' => ['1', '2', '3', '4'], 'answer' => 3],
                ['type' => 'True/False', 'choices' => ['true', 'false'], 'answer' => 1],
            ], JSON_UNESCAPED_UNICODE),
            ':created'    => '2026-01-01 00:00:00',
            ':raw'        => '{}',
            ':synced'     => '2026-01-01 00:00:00',
        ]);

        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (?, 0, :date, :name, :account, 1)'
        )->execute([
            $this->createTestStudent(),
            ':date'    => '2026-01-02',
            ':name'    => 'AnswerSheet test',
            ':account' => 'motevasete2',
        ]);
        $sessionId = (int) $db->lastInsertId();

        // Session references ONLY sub-part index 1 (0-based).
        $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (?, 1, :qid, :doc_type, :sub_parts)'
        )->execute([
            $sessionId,
            ':qid'       => 'asheet_q_multipart',
            ':doc_type'  => 'Question',
            ':sub_parts' => '[1]',
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));
        $preview = $service->getKeyPreview($sessionId);

        $this->assertSame(1, $preview['question_count']);
        $question = $preview['questions'][0];
        $this->assertTrue($question['gradeable'], 'multipart position with sub_parts=[1] must be gradeable');
        $this->assertSame(2, $question['correct'], 'sub answer 3 (1-based) must resolve to 2 (0-based)');
        $this->assertSame(4, $question['choice_count']);
        $this->assertNull($question['warning_code']);
    }

    public function testLoadAnswerKeysMarksMultipartWithoutSubPartsAsNotGradeable(): void
    {
        $db = $this->db;

        $db->prepare(
            'INSERT INTO lernito_questions
                (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                 difficulty, question_html, choices_json, sub_questions_json, topics_json,
                 references_json, flags_json, has_topic, primary_segment, primary_group,
                 primary_grade, primary_lesson, primary_chapter, primary_subject,
                 answer_key_json, lernito_version, lernito_created_at, raw_json, last_synced_at)
             VALUES
                (:lernito_id, :account, :type, 1, 0, 2, 2, :html,
                 NULL, :subq, NULL, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
                 1, :created, :raw, :synced)'
        )->execute([
            ':lernito_id' => 'asheet_q_nosub',
            ':account'    => 'motevasete2',
            ':type'       => 'multipart',
            ':html'       => '<p>Q2</p>',
            ':subq'       => json_encode([
                ['type' => 'multipleChoice', 'choices' => ['1', '2'], 'answer' => 1],
            ], JSON_UNESCAPED_UNICODE),
            ':created'    => '2026-01-01 00:00:00',
            ':raw'        => '{}',
            ':synced'     => '2026-01-01 00:00:00',
        ]);

        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (?, 0, :date, :name, :account, 1)'
        )->execute([
            $this->createTestStudent(),
            ':date'    => '2026-01-03',
            ':name'    => 'AnswerSheet test',
            ':account' => 'motevasete2',
        ]);
        $sessionId = (int) $db->lastInsertId();

        $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (?, 1, :qid, :doc_type, :sub_parts)'
        )->execute([
            $sessionId,
            ':qid'       => 'asheet_q_nosub',
            ':doc_type'  => 'Question',
            ':sub_parts' => null,
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));
        $preview = $service->getKeyPreview($sessionId);

        $question = $preview['questions'][0];
        $this->assertFalse($question['gradeable']);
        $this->assertSame('MULTIPART_WITHOUT_SUBPARTS', $question['warning_code']);
    }

    private function createTestStudent(): int
    {
        $this->db->prepare('INSERT INTO students (name, grade, field) VALUES (?, ?, ?)')
            ->execute(['آزمان پاسخبرگ', 12, 'تجربی']);
        return (int) $this->db->lastInsertId();
    }
}
