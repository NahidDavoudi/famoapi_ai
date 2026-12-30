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

        // 0 is invalid when choicesCount > 0 (Lernito keys are 1-based); out-of-range and non-integers -> null
        $this->assertNull(self::invokePrivate($service, 'normalizeLernitoAnswer', [0, 4]));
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
                 answer_key_json, answer_synced_at, lernito_version, lernito_created_at, raw_json, last_synced_at)
             VALUES
                (:lernito_id, :account, :type, 1, 0, 3, 2, :html,
                 NULL, :subq, NULL, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL,
                 :answer_key, :answer_synced, 1, :created, :raw, :synced)'
        )->execute([
            ':lernito_id' => 'asheet_q_multipart',
            ':account'    => 'motevasete2',
            ':type'       => 'multipart',
            ':html'       => '<p>Q</p>',
            ':subq'       => json_encode([
                ['type' => 'multipleChoice', 'choices' => ['1', '2', '3', '4']],
                ['type' => 'multipleChoice', 'choices' => ['1', '2', '3', '4']],
                ['type' => 'True/False', 'choices' => ['true', 'false']],
            ], JSON_UNESCAPED_UNICODE),
            ':answer_key' => json_encode([
                'answer' => null,
                'sub_questions' => [
                    ['answer' => null, 'choice_count' => 4],
                    ['answer' => 2, 'choice_count' => 4],
                    ['answer' => 1, 'choice_count' => 2],
                ],
            ], JSON_UNESCAPED_UNICODE),
            ':answer_synced' => '2026-01-01 00:00:00',
            ':created'    => '2026-01-01 00:00:00',
            ':raw'        => '{}',
            ':synced'     => '2026-01-01 00:00:00',
        ]);

        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (:student_id, 0, :date, :name, :account, 1)'
        )->execute([
            ':student_id' => $this->createTestStudent(),
            ':date'    => '2026-01-02',
            ':name'    => 'AnswerSheet test',
            ':account' => 'motevasete2',
        ]);
        $sessionId = (int) $db->lastInsertId();

        // Session references ONLY sub-part index 1 (0-based).
        $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (:session_id, 1, :qid, :doc_type, :sub_parts)'
        )->execute([
            ':session_id' => $sessionId,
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
        $this->assertSame(1, $question['position'], 'answer-sheet positions are sequential and 1-based');
        $this->assertSame(1, $question['parent_position']);
        $this->assertSame(1, $question['sub_part_index']);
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
                 answer_key_json, answer_synced_at, lernito_version, lernito_created_at, raw_json, last_synced_at)
             VALUES
                (:lernito_id, :account, :type, 1, 0, 2, 2, :html,
                 NULL, :subq, NULL, NULL, NULL, 0, NULL, NULL, NULL, NULL, NULL, NULL,
                 :answer_key, :answer_synced, 1, :created, :raw, :synced)'
        )->execute([
            ':lernito_id' => 'asheet_q_nosub',
            ':account'    => 'motevasete2',
            ':type'       => 'multipart',
            ':html'       => '<p>Q2</p>',
            ':subq'       => json_encode([
                ['type' => 'multipleChoice', 'choices' => ['1', '2']],
            ], JSON_UNESCAPED_UNICODE),
            ':answer_key' => json_encode(['answer' => null, 'sub_questions' => [['answer' => null, 'choice_count' => 2]]]),
            ':answer_synced' => '2026-01-01 00:00:00',
            ':created'    => '2026-01-01 00:00:00',
            ':raw'        => '{}',
            ':synced'     => '2026-01-01 00:00:00',
        ]);

        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (:student_id, 0, :date, :name, :account, 1)'
        )->execute([
            ':student_id' => $this->createTestStudent(),
            ':date'    => '2026-01-03',
            ':name'    => 'AnswerSheet test',
            ':account' => 'motevasete2',
        ]);
        $sessionId = (int) $db->lastInsertId();

        $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (:session_id, 1, :qid, :doc_type, :sub_parts)'
        )->execute([
            ':session_id' => $sessionId,
            ':qid'       => 'asheet_q_nosub',
            ':doc_type'  => 'Question',
            ':sub_parts' => null,
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));
        $preview = $service->getKeyPreview($sessionId);

        $question = $preview['questions'][0];
        $this->assertFalse($question['gradeable']);
        $this->assertSame('KEY_MISSING', $question['warning_code']);
    }

    public function testSyncFetchesKeysViaLernitoIdAndReadsAnswerKey(): void
    {
        $db = $this->db;

        // Shelf row: local id (auto) + Lernito id. The gateway must receive the Lernito id.
        $db->prepare(
            'INSERT INTO lernito_shelves (lernito_id, account, name, record_count, last_synced_at)
             VALUES (:lernito_id, :account, :name, 1, :synced)'
        )->execute([
            ':lernito_id' => '6b0shelfaaaa000000000001',
            ':account'    => 'motevasete2',
            ':name'       => 'شلف تست کلید',
            ':synced'     => '2026-01-01 00:00:00',
        ]);
        $shelfId = (int) $db->lastInsertId();

        // Single-choice question with NO key yet (answer_synced_at NULL).
        $db->prepare(
            'INSERT INTO lernito_questions
                (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                 difficulty, question_html, choices_json, sub_questions_json, topics_json,
                 references_json, flags_json, has_topic, primary_segment, primary_group,
                 primary_grade, primary_lesson, primary_chapter, primary_subject,
                 answer_key_json, lernito_version, lernito_created_at, raw_json, last_synced_at)
             VALUES
                (:lernito_id, :account, :type, 0, 0, 1, 2, :html, :choices, NULL, NULL, NULL, NULL, 0,
                 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, :created, :raw, :synced)'
        )->execute([
            ':lernito_id' => 'asheet_q_single',
            ':account'    => 'motevasete2',
            ':type'       => 'multipleChoice',
            ':html'       => '<p>Q</p>',
            ':choices'    => json_encode(['الف', 'ب', 'پ', 'ت'], JSON_UNESCAPED_UNICODE),
            ':created'    => '2026-01-01 00:00:00',
            ':raw'        => '{}',
            ':synced'     => '2026-01-01 00:00:00',
        ]);

        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (:student_id, :shelf_id, :date, :name, :account, 1)'
        )->execute([
            ':student_id' => $this->createTestStudent(),
            ':shelf_id' => $shelfId,
            ':date'    => '2026-01-04',
            ':name'    => 'AnswerSheet sync test',
            ':account' => 'motevasete2',
        ]);
        $sessionId = (int) $db->lastInsertId();

        $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (:session_id, 0, :qid, :doc_type, NULL)'
        )->execute([':session_id' => $sessionId, ':qid' => 'asheet_q_single', ':doc_type' => 'Question']);

        // Fake gateway: captures the requested shelf id, returns a 1-based answerKey doc.
        $captured = null;
        $client = new class($captured) implements \App\Modules\Lernito\LernitoClientInterface {
            /** @var ?array{shelfId: string, account: string} */
            public static ?array $lastCall = null;

            public function __construct(private bool &$capturedFlag)
            {
            }

            public function fetchShelves(string $account, bool $force = true, ?int $timeoutSeconds = null): array
            {
                return ['shelves' => [], 'count' => 0, 'cachedAt' => null, 'fromCache' => false];
            }

            public function fetchQuestions(array $ids, string $account, ?int $timeoutSeconds = null): array
            {
                return ['questions' => [], 'requestedCount' => 0, 'fetchedCount' => 0, 'missingIds' => $ids];
            }

            public function fetchShelfAnswers(string $shelfId, string $account, ?int $timeoutSeconds = null): array
            {
                self::$lastCall = ['shelfId' => $shelfId, 'account' => $account];
                $this->capturedFlag = true;
                // `answerKey` is 1-based; `answer` is descriptive text only.
                return [
                    [
                        '_id'       => 'asheet_q_single',
                        'type'      => 'multipleChoice',
                        'answerKey' => 3,
                        'answer'    => '<p>توضیح تشریحی</p>',
                        'choices'   => ['الف', 'ب', 'پ', 'ت'],
                    ],
                ];
            }
        };

        $service = new AnswerSheetService(new ExamSessionRepository($db), $client);
        $preview = $service->getKeyPreview($sessionId);

        $this->assertTrue($captured, 'fake gateway fetchShelfAnswers must be called');
        $this->assertSame(
            '6b0shelfaaaa000000000001',
            $client::$lastCall['shelfId'] ?? null,
            'gateway must receive lernito_shelves.lernito_id, not the local numeric id'
        );
        $this->assertSame('motevasete2', $client::$lastCall['account'] ?? null);

        $question = $preview['questions'][0];
        $this->assertTrue($question['gradeable'], 'answerKey=3 (1-based) must make the question gradeable');
        $this->assertSame(2, $question['correct'], 'answerKey=3 (1-based) must resolve to 2 (0-based)');
        $this->assertNull($question['warning_code']);
        $this->assertArrayNotHasKey('key_sync_error', $preview);

        $stmt = $db->prepare('SELECT answer_key_json, answer_synced_at FROM lernito_questions WHERE lernito_id = :id');
        $stmt->execute([':id' => 'asheet_q_single']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotNull($row['answer_synced_at'], 'answer_synced_at must be set after successful sync');
        $key = json_decode((string) $row['answer_key_json'], true);
        $this->assertSame(2, $key['answer'] ?? null, 'stored key must be the normalized 0-based index');
    }

    public function testSyncFailureSurfacesKeySyncErrorWithoutThrowing(): void
    {
        $db = $this->db;

        $db->prepare(
            'INSERT INTO lernito_shelves (lernito_id, account, name, record_count, last_synced_at)
             VALUES (:lernito_id, :account, :name, 1, :synced)'
        )->execute([
            ':lernito_id' => '6b0shelfbbbb000000000002',
            ':account'    => 'motevasete2',
            ':name'       => 'شلف تست خطا',
            ':synced'     => '2026-01-01 00:00:00',
        ]);
        $shelfId = (int) $db->lastInsertId();

        $db->prepare(
            'INSERT INTO lernito_questions
                (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                 difficulty, question_html, choices_json, sub_questions_json, topics_json,
                 references_json, flags_json, has_topic, primary_segment, primary_group,
                 primary_grade, primary_lesson, primary_chapter, primary_subject,
                 answer_key_json, lernito_version, lernito_created_at, raw_json, last_synced_at)
             VALUES
                (:lernito_id, :account, :type, 0, 0, 1, 2, :html, :choices, NULL, NULL, NULL, NULL, 0,
                 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, :created, :raw, :synced)'
        )->execute([
            ':lernito_id' => 'asheet_q_fail',
            ':account'    => 'motevasete2',
            ':type'       => 'multipleChoice',
            ':html'       => '<p>Q</p>',
            ':choices'    => json_encode(['الف', 'ب'], JSON_UNESCAPED_UNICODE),
            ':created'    => '2026-01-01 00:00:00',
            ':raw'        => '{}',
            ':synced'     => '2026-01-01 00:00:00',
        ]);

        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (:student_id, :shelf_id, :date, :name, :account, 1)'
        )->execute([
            ':student_id' => $this->createTestStudent(),
            ':shelf_id' => $shelfId,
            ':date'    => '2026-01-05',
            ':name'    => 'AnswerSheet fail test',
            ':account' => 'motevasete2',
        ]);
        $sessionId = (int) $db->lastInsertId();

        $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (:session_id, 0, :qid, :doc_type, NULL)'
        )->execute([':session_id' => $sessionId, ':qid' => 'asheet_q_fail', ':doc_type' => 'Question']);

        $client = new class implements \App\Modules\Lernito\LernitoClientInterface {
            public function fetchShelves(string $account, bool $force = true, ?int $timeoutSeconds = null): array
            {
                return ['shelves' => [], 'count' => 0, 'cachedAt' => null, 'fromCache' => false];
            }

            public function fetchQuestions(array $ids, string $account, ?int $timeoutSeconds = null): array
            {
                return ['questions' => [], 'requestedCount' => 0, 'fetchedCount' => 0, 'missingIds' => $ids];
            }

            public function fetchShelfAnswers(string $shelfId, string $account, ?int $timeoutSeconds = null): array
            {
                throw new \RuntimeException('gateway unreachable');
            }
        };

        $service = new AnswerSheetService(new ExamSessionRepository($db), $client);
        $preview = $service->getKeyPreview($sessionId);

        // Failure must NOT throw; it must surface as key_sync_error + KEY_MISSING.
        $this->assertArrayHasKey('key_sync_error', $preview);
        $this->assertStringContainsString('gateway unreachable', (string) $preview['key_sync_error']);
        $question = $preview['questions'][0];
        $this->assertFalse($question['gradeable']);
        $this->assertSame('KEY_MISSING', $question['warning_code']);
    }

    public function testSession71ShapeExpandsParentSnapshotTo50PreviewAndGradingUnits(): void
    {
        $db = $this->db;
        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (:student_id, 0, :date, :name, :account, 50)'
        )->execute([
            ':student_id' => $this->createTestStudent(),
            ':date'    => '2026-02-10',
            ':name'    => 'Session 71 effective-units fixture',
            ':account' => 'motevasete2',
        ]);
        $sessionId = (int) $db->lastInsertId();

        $questionInsert = $db->prepare(
            'INSERT INTO lernito_questions
                (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                 question_html, choices_json, sub_questions_json, answer_key_json, answer_synced_at,
                 raw_json, last_synced_at)
             VALUES
                (:id, :account, :type, :multipart, 0, :part_count, :html, :choices, :sub_questions,
                 :answer_key, :answer_synced, :raw_json, :last_synced)'
        );
        $partInsert = $db->prepare(
            'INSERT INTO lernito_question_parts
                (question_id, part_index, part_type, is_descriptive, lesson, chapter, has_topic)
             VALUES (:question_id, :part_index, :part_type, :is_descriptive, :lesson, :chapter, 1)'
        );
        $snapshotInsert = $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (:session_id, :position, :question_id, :doc_type, :sub_parts)'
        );

        for ($position = 0; $position < 43; $position++) {
            $isPositionFour = $position === 4;
            $isPositionThirtyOne = $position === 31;
            $isMultipart = $isPositionFour || $isPositionThirtyOne;
            $questionId = $isPositionFour
                ? 'asheet_s71_multipart_4'
                : ($isPositionThirtyOne ? 'asheet_s71_multipart_31' : sprintf('asheet_s71_single_%02d', $position));
            $partCount = $isPositionFour ? 8 : ($isPositionThirtyOne ? 3 : 1);
            $selectedIndices = $isPositionFour ? [0, 1, 2, 3, 4, 5] : ($isPositionThirtyOne ? [0, 1, 2] : null);

            $subQuestions = [];
            $subKeys = [];
            $partKeys = [];
            for ($partIndex = 0; $partIndex < $partCount; $partIndex++) {
                $subQuestions[] = [
                    'type' => 'multipleChoice',
                    'question' => 'sub ' . $partIndex,
                    'choices' => ['A', 'B', 'C', 'D'],
                ];
                $subKeys[] = [
                    'answer' => $isPositionFour
                        ? [2, 0, 1, 0, 2, 1, 3, 3][$partIndex]
                        : ($isPositionThirtyOne ? [2, 0, 1][$partIndex] : null),
                    'choice_count' => 4,
                ];
                $partKeys[] = [
                    'part_index' => $partIndex,
                    'part_type' => 'multipleChoice',
                    'is_descriptive' => 0,
                ];
            }

            $questionInsert->execute([
                ':id' => $questionId,
                ':account' => 'motevasete2',
                ':type' => $isMultipart ? 'multipart' : 'multipleChoice',
                ':multipart' => $isMultipart ? 1 : 0,
                ':part_count' => $partCount,
                ':html' => '<p>Question ' . $position . '</p>',
                ':choices' => $isMultipart ? null : json_encode(['A', 'B', 'C', 'D']),
                ':sub_questions' => $isMultipart ? json_encode($subQuestions, JSON_UNESCAPED_UNICODE) : null,
                ':answer_key' => json_encode(
                    $isMultipart
                        ? ['answer' => null, 'sub_questions' => $subKeys]
                        : ['answer' => $position % 4, 'sub_questions' => []],
                    JSON_UNESCAPED_UNICODE
                ),
                ':answer_synced' => '2026-01-01 00:00:00',
                ':raw_json' => '{}',
                ':last_synced' => '2026-01-01 00:00:00',
            ]);
            $questionDbId = (int) $db->lastInsertId();

            foreach ($partKeys as $part) {
                $partInsert->execute([
                    ':question_id' => $questionDbId,
                    ':part_index' => $part['part_index'],
                    ':part_type' => $part['part_type'],
                    ':is_descriptive' => $part['is_descriptive'],
                    ':lesson' => 'زیست',
                    ':chapter' => 'فصل ۱',
                ]);
            }

            $snapshotInsert->execute([
                ':session_id' => $sessionId,
                ':position' => $position,
                ':question_id' => $questionId,
                ':doc_type' => 'Question',
                ':sub_parts' => $selectedIndices !== null ? json_encode($selectedIndices) : null,
            ]);
        }

        $legacyAnswers = [
            ['position' => 1, 'choice' => 1],
            ['position' => 5, 'choice' => 2],
            ['position' => 32, 'choice' => 0],
        ];
        $db->prepare(
            "INSERT INTO exam_answer_sheets
                (exam_session_id, student_id, raw_answers_json, answer_key_snapshot_json, grading_json,
                 warnings_json, question_count, correct_count, wrong_count, blank_count, no_key_count, status)
             VALUES (:session_id, :student_id, :raw, '{}', '{}', '[]', 43, 9, 26, 6, 2, 'draft')"
        )->execute([
            ':session_id' => $sessionId,
            ':student_id' => (int) $db->query('SELECT student_id FROM exam_sessions WHERE id = ' . $sessionId)->fetchColumn(),
            ':raw' => json_encode($legacyAnswers, JSON_UNESCAPED_UNICODE),
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));
        $preview = $service->getKeyPreview($sessionId);

        $this->assertSame(50, $preview['question_count']);
        $this->assertCount(50, $preview['questions']);
        $this->assertSame(range(1, 50), array_column($preview['questions'], 'position'));
        $this->assertSame(
            [2, 0, 1, 0, 2, 1],
            array_column(array_slice($preview['questions'], 4, 6), 'correct')
        );
        $this->assertSame(
            [2, 0, 1],
            array_column(array_slice($preview['questions'], 36, 3), 'correct')
        );
        $this->assertSame(50, $preview['sheet']['question_count'], 'legacy drafts are projected to current effective units on read');
        $this->assertSame([2, 11, 40], array_column($preview['sheet']['raw_answers'], 'position'));
        $rawStored = $db->prepare('SELECT raw_answers_json FROM exam_answer_sheets WHERE exam_session_id = ?');
        $rawStored->execute([$sessionId]);
        $this->assertEquals($legacyAnswers, json_decode((string) $rawStored->fetchColumn(), true), 'GET preview must not rewrite the saved draft');

        $answers = array_map(
            static fn (array $unit): array => ['position' => $unit['position'], 'choice' => $unit['correct']],
            $preview['questions']
        );
        $saved = $service->save($sessionId, $answers, false, 'test');
        $this->assertSame(50, $saved['sheet']['question_count']);
        $this->assertSame(50, $saved['sheet']['correct_count']);
        $this->assertSame(0, $saved['sheet']['no_key_count']);
        $this->assertCount(50, $saved['report']['per_question']);
        $this->assertSame('effective_units_v1', $saved['report']['position_encoding']);

        $snapshotCount = $db->prepare('SELECT COUNT(*) FROM exam_session_questions WHERE exam_session_id = ?');
        $snapshotCount->execute([$sessionId]);
        $this->assertSame(43, (int) $snapshotCount->fetchColumn(), 'the 43 parent snapshot rows remain unchanged');
    }

    public function testExcludedUnitsLeaveCountsDenominatorAndSubjects(): void
    {
        $db = $this->db;
        [$sessionId, $questionIds] = $this->createSingleChoiceSession([
            ['id' => 'asheet_ex_q1', 'key' => 2, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
            ['id' => 'asheet_ex_q2', 'key' => 1, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
            ['id' => 'asheet_ex_q3', 'key' => 0, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));
        $saved = $service->save($sessionId, [
            ['position' => 1, 'choice' => 2], // q1 correct
            ['position' => 2, 'choice' => 0], // q2 answered but excluded below
            ['position' => 3, 'choice' => 3], // q3 wrong
        ], false, 'test', [
            [
                'question_id' => $questionIds[1],
                'parent_position' => 1,
                'sub_part_index' => null,
                'reason' => 'out_of_scope',
            ],
            // Unknown unit must be reported, not silently applied.
            ['question_id' => 'nope', 'parent_position' => 9, 'sub_part_index' => null, 'reason' => 'other'],
        ]);

        $this->assertSame(1, count($saved['invalid_excluded_units']));
        $this->assertSame(3, $saved['total_unit_count']);
        $this->assertSame(1, $saved['excluded_count']);
        $this->assertSame(2, $saved['report']['question_count'], 'excluded unit must leave the denominator');
        $this->assertSame(1, $saved['sheet']['correct_count']);
        $this->assertSame(1, $saved['sheet']['wrong_count']);
        $this->assertSame(0, $saved['sheet']['blank_count']);

        $excludedEntry = null;
        foreach ($saved['report']['per_question'] as $pq) {
            if ($pq['outcome'] === 'excluded') {
                $excludedEntry = $pq;
            }
        }
        $this->assertNotNull($excludedEntry, 'excluded unit must stay visible for audit');
        $this->assertSame($questionIds[1], $excludedEntry['question_id']);
        $this->assertSame('out_of_scope', $excludedEntry['exclusion_reason']);

        $this->assertSame(2, $saved['report']['subjects'][0]['total_q']);
        $this->assertSame(1, $saved['report']['subjects'][0]['correct']);
        $this->assertSame(1, $saved['report']['subjects'][0]['wrong']);
        $this->assertSame(0, $saved['report']['subjects'][0]['skipped']);

        // Raw answer of the excluded unit is kept for audit.
        $this->assertSame(
            [1, 2, 3],
            array_column($saved['sheet']['raw_answers'], 'position')
        );

        $stmt = $db->prepare('SELECT excluded_units_json FROM exam_answer_sheets WHERE exam_session_id = ?');
        $stmt->execute([$sessionId]);
        $stored = json_decode((string) $stmt->fetchColumn(), true);
        $this->assertCount(1, $stored);
        $this->assertSame($questionIds[1], $stored[0]['question_id']);
        $this->assertSame('out_of_scope', $stored[0]['reason']);
    }

    public function testExcludedNoKeyUnitDoesNotBlockApply(): void
    {
        $db = $this->db;
        // q1 gradeable, q2 has NO key (answer null) — excluded below.
        [$sessionId, $questionIds] = $this->createSingleChoiceSession([
            ['id' => 'asheet_exnk_q1', 'key' => 1, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
            ['id' => 'asheet_exnk_q2', 'key' => null, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));
        $applied = $service->save($sessionId, [
            ['position' => 1, 'choice' => 1],
        ], true, 'test', [
            [
                'question_id' => $questionIds[1],
                'parent_position' => 1,
                'sub_part_index' => null,
                'reason' => 'flawed_question',
                'note' => 'گزینه‌ها ناقص بود',
            ],
        ]);

        $this->assertSame(0, $applied['sheet']['no_key_count'], 'excluded no-key unit must not block apply');
        $this->assertTrue($applied['applied']);
        $this->assertSame(1, $applied['result']['subjects_written']);
        $this->assertSame('applied', $applied['sheet']['status']);

        $stmt = $db->prepare(
            'SELECT result_source, total_q, correct FROM exam_results WHERE exam_session_id = ?'
        );
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('electronic', $row['result_source']);
        $this->assertSame(1, (int) $row['total_q']);
        $this->assertSame(1, (int) $row['correct']);
    }

    public function testApplyPersistsMergedSubjectRowsFromClient(): void
    {
        $db = $this->db;
        // Two chapters -> raw grading produces TWO buckets; the merged form sends ONE row.
        [$sessionId, $questionIds] = $this->createSingleChoiceSession([
            ['id' => 'asheet_mrg_q1', 'key' => 0, 'lesson' => 'مطالعات اجتماعی', 'chapter' => 'درس ۴'],
            ['id' => 'asheet_mrg_q2', 'key' => 0, 'lesson' => 'مطالعات اجتماعی', 'chapter' => 'درس ۴'],
            ['id' => 'asheet_mrg_q3', 'key' => 1, 'lesson' => 'مطالعات اجتماعی', 'chapter' => 'درس ۶'],
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));
        $applied = $service->save($sessionId, [
            ['position' => 1, 'choice' => 0], // correct (درس ۴)
            ['position' => 2, 'choice' => 1], // wrong   (درس ۴)
            ['position' => 3, 'choice' => 2], // wrong   (درس ۶)
        ], true, 'admin_panel_merged', [], [
            [
                'subject' => 'مطالعات اجتماعی',
                'chapter' => 'درس ۴ | درس ۶',
                'total_q' => 3,
                'correct' => 1,
                'wrong' => 2,
                'skipped' => 0,
                'subject_id' => null,
                'topic_ids' => [4101, 4102],
            ],
        ]);

        $this->assertSame(1, $applied['result']['subjects_written'], 'merged row wins over raw buckets');

        $stmt = $db->prepare(
            'SELECT subject, chapter, total_q, correct, wrong, skipped, topic_ids_json
             FROM exam_results WHERE exam_session_id = ?'
        );
        $stmt->execute([$sessionId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('مطالعات اجتماعی', $rows[0]['subject']);
        $this->assertSame('درس ۴ | درس ۶', $rows[0]['chapter']);
        $this->assertSame(3, (int) $rows[0]['total_q']);
        $this->assertSame(1, (int) $rows[0]['correct']);
        $this->assertSame(2, (int) $rows[0]['wrong']);
        $this->assertSame(0, (int) $rows[0]['skipped']);
        $this->assertSame([4101, 4102], json_decode((string) $rows[0]['topic_ids_json'], true));
    }

    public function testApplyRejectsInvalidMergedSubjectRows(): void
    {
        $db = $this->db;
        [$sessionId] = $this->createSingleChoiceSession([
            ['id' => 'asheet_inv_q1', 'key' => 0, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));

        try {
            $service->save($sessionId, [['position' => 1, 'choice' => 0]], true, 'test', [], [
                ['subject' => 'زیست‌شناسی', 'total_q' => 1, 'correct' => 1, 'wrong' => 1, 'skipped' => 0],
            ]);
            $this->fail('correct+wrong > total must be rejected');
        } catch (\App\Core\ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        // No row must have been written by the failed transaction.
        $stmt = $db->prepare('SELECT COUNT(*) FROM exam_results WHERE exam_session_id = ?');
        $stmt->execute([$sessionId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testApplyRejectsWhenEveryUnitIsExcluded(): void
    {
        $db = $this->db;
        [$sessionId, $questionIds] = $this->createSingleChoiceSession([
            ['id' => 'asheet_all_q1', 'key' => 0, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
            ['id' => 'asheet_all_q2', 'key' => 1, 'lesson' => 'زیست‌شناسی', 'chapter' => 'فصل ۱'],
        ]);

        $service = new AnswerSheetService(new ExamSessionRepository($db));

        try {
            $service->save($sessionId, [], true, 'test', [
                ['question_id' => $questionIds[0], 'parent_position' => 0, 'sub_part_index' => null, 'reason' => 'out_of_scope'],
                ['question_id' => $questionIds[1], 'parent_position' => 1, 'sub_part_index' => null, 'reason' => 'out_of_scope'],
            ]);
            $this->fail('applying a fully-excluded sheet must be rejected');
        } catch (\App\Core\ApiException $e) {
            $this->assertSame('ANSWER_SHEET_EMPTY', $e->getErrorCode());
        }
    }

    /**
     * Creates a session with one single-choice question per spec and returns
     * [sessionId, questionLernitoIds]. `key === null` stores a synced-but-empty
     * key (KEY_MISSING, no gateway sync attempt).
     *
     * @param array<int, array{id: string, key: int|null, lesson: string, chapter: string}> $specs
     * @return array{0: int, 1: array<int, string>}
     */
    private function createSingleChoiceSession(array $specs): array
    {
        $db = $this->db;
        $db->prepare(
            'INSERT INTO exam_sessions
                (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, total_questions)
             VALUES (:student_id, 0, :date, :name, :account, :total)'
        )->execute([
            ':student_id' => $this->createTestStudent(),
            ':date'    => '2026-03-01',
            ':name'    => 'Excluded units fixture',
            ':account' => 'motevasete2',
            ':total'   => count($specs),
        ]);
        $sessionId = (int) $db->lastInsertId();

        $questionInsert = $db->prepare(
            'INSERT INTO lernito_questions
                (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                 difficulty, question_html, choices_json, sub_questions_json, topics_json,
                 references_json, flags_json, has_topic, primary_segment, primary_group,
                 primary_grade, primary_lesson, primary_chapter, primary_subject,
                 answer_key_json, answer_synced_at, lernito_version, lernito_created_at, raw_json, last_synced_at)
             VALUES
                 (:id, :account, :type, 0, 0, 1, 2, :html, :choices, NULL, NULL, NULL, NULL, 0,
                  NULL, NULL, NULL, :lesson, :chapter, NULL,
                  :answer_key, :answer_synced, 1, :created, :raw, :synced)'
        );
        $snapshotInsert = $db->prepare(
            'INSERT INTO exam_session_questions
                (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json)
             VALUES (:session_id, :position, :question_id, :doc_type, NULL)'
        );

        $questionIds = [];
        foreach ($specs as $position => $spec) {
            $questionIds[] = $spec['id'];
            $questionInsert->execute([
                ':id' => $spec['id'],
                ':account' => 'motevasete2',
                ':type' => 'multipleChoice',
                ':html' => '<p>Q ' . $spec['id'] . '</p>',
                ':choices' => json_encode(['الف', 'ب', 'پ', 'ت'], JSON_UNESCAPED_UNICODE),
                ':lesson' => $spec['lesson'],
                ':chapter' => $spec['chapter'],
                ':answer_key' => $spec['key'] === null
                    ? json_encode(['answer' => null, 'sub_questions' => []], JSON_UNESCAPED_UNICODE)
                    : json_encode(['answer' => $spec['key'], 'sub_questions' => []], JSON_UNESCAPED_UNICODE),
                ':answer_synced' => '2026-01-01 00:00:00',
                ':created' => '2026-01-01 00:00:00',
                ':raw' => '{}',
                ':synced' => '2026-01-01 00:00:00',
            ]);
            $snapshotInsert->execute([
                ':session_id' => $sessionId,
                ':position' => $position,
                ':question_id' => $spec['id'],
                ':doc_type' => 'Question',
            ]);
        }

        return [$sessionId, $questionIds];
    }

    private function createTestStudent(): int
    {
        $this->db->prepare('INSERT INTO students (name, grade, field) VALUES (?, ?, ?)')
            ->execute(['آزمان پاسخبرگ', 12, 'تجربی']);
        return (int) $this->db->lastInsertId();
    }
}
