<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Lernito\LernitoClient;
use App\Modules\Lernito\LernitoClientInterface;
use App\Modules\Lernito\QuestionNormalizer;
use RuntimeException;
use Throwable;

/**
 * Electronic answer sheet (beta): validation, grading against the shelf answer
 * key, storage, and result application — all DB writes in one transaction.
 *
 * Answer keys come from `lernito_questions.answer_key_json` (synced on demand
 * from the Node internal gateway). A snapshot of every key used for grading is
 * stored on the sheet so later key syncs never alter recorded grades.
 */
final class AnswerSheetService
{
    private ?ExamSessionRepository $sessionRepo;
    private ?LernitoClientInterface $lernitoClient;

    /** Last on-demand key-sync error, surfaced to the UI when non-null. */
    private ?string $lastSyncError = null;

    public function __construct(
        ?ExamSessionRepository $sessionRepo = null,
        ?LernitoClientInterface $lernitoClient = null
    ) {
        $this->sessionRepo = $sessionRepo;
        $this->lernitoClient = $lernitoClient;
    }

    /**
     * Question numbers (positions) + per-question key state for the UI grid.
     *
     * @return array<string, mixed>
     */
    public function getKeyPreview(int $sessionId): array
    {
        $session = $this->requireSession($sessionId);
        $questions = $this->sessionRepo()->loadSessionQuestions($sessionId);
        if ($questions === []) {
            throw new ApiException('این جلسه آزمون فهرست سوال ندارد.', 422, 'ANSWER_SHEET_NO_QUESTIONS');
        }

        $keyRows = $this->loadAnswerKeys($questions, $session);
        $items = [];
        foreach ($questions as $q) {
            $position = (int) $q['position'];
            $meta = $keyRows[$position] ?? null;
            $items[] = [
                'position'     => $position,
                'question_id'  => (string) $q['question_lernito_id'],
                'gradeable'    => $meta['gradeable'] ?? false,
                'correct'      => $meta['correct'] ?? null,
                'choice_count' => $meta['choice_count'] ?? 0,
                'lesson'       => $meta['lesson'] ?? null,
                'chapter'      => $meta['chapter'] ?? null,
                'warning_code' => $meta['warning_code'] ?? null,
            ];
        }

        $stored = AnswerSheet::findBySessionId($sessionId);
        $gradeableCount = count(array_filter($items, static fn ($i): bool => (bool) $i['gradeable']));

        $result = [
            'exam_session_id'   => $sessionId,
            'student_id'        => (int) $session['student_id'],
            'shelf_name'        => (string) ($session['shelf_name_snapshot'] ?? ''),
            'questions'         => $items,
            'question_count'    => count($items),
            'gradeable_count'   => $gradeableCount,
            'sheet'             => $stored !== null ? $this->presentSheet($stored) : null,
        ];
        if ($this->lastSyncError !== null) {
            $result['key_sync_error'] = $this->lastSyncError;
        }
        return $result;
    }

    /**
     * Validate raw answers, grade against a key snapshot, and persist the sheet.
     * When `$apply` is true the computed exam_results rows are written in the
     * same transaction with result_source='electronic'.
     *
     * @param array<int, array{position: mixed, choice: mixed}> $answers
     * @return array<string, mixed>
     */
    public function save(int $sessionId, array $answers, bool $apply, string $triggeredBy): array
    {
        $session = $this->requireSession($sessionId);
        $studentId = (int) $session['student_id'];
        $examDate = (string) $session['exam_date'];
        $questions = $this->sessionRepo()->loadSessionQuestions($sessionId);
        if ($questions === []) {
            throw new ApiException('این جلسه آزمون فهرست سوال ندارد.', 422, 'ANSWER_SHEET_NO_QUESTIONS');
        }

        [$raw, $invalid] = $this->validateRawAnswers($answers, $questions);

        $keyRows = $this->loadAnswerKeys($questions, $session);
        [$raw, $invalid] = $this->validateChoiceBounds($raw, $keyRows, $invalid);
        $grading = $this->grade($sessionId, $questions, $keyRows, $raw);

        $db = Database::getConnection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            AnswerSheet::upsert($sessionId, [
                'student_id'      => $studentId,
                'raw_answers'     => $raw,
                'key_snapshot'    => $grading['key_snapshot'],
                'grading'         => $grading['report'],
                'warnings'        => $grading['warnings'],
                'question_count'  => $grading['question_count'],
                'correct_count'   => $grading['correct_count'],
                'wrong_count'     => $grading['wrong_count'],
                'blank_count'     => $grading['blank_count'],
                'no_key_count'    => $grading['no_key_count'],
                'status'          => $apply ? 'applied' : 'draft',
            ]);

            $appliedResult = null;
            if ($apply) {
                if ($grading['no_key_count'] > 0) {
                    throw new ApiException(
                        'کلید پاسخ برای همه سوال‌ها موجود نیست؛ ثبت خودکار مجاز نشد. از فرم دستی استفاده کنید.',
                        422,
                        'ANSWER_SHEET_KEY_INCOMPLETE'
                    );
                }
                $subjects = $grading['subjects'];
                if ($subjects === []) {
                    throw new ApiException('هیچ سوال قابل تصحیحی یافت نشد.', 422, 'ANSWER_SHEET_EMPTY');
                }
                ExamResult::saveBulk($studentId, $examDate, $subjects, $sessionId);
                $db->prepare(
                    "UPDATE exam_results SET result_source = 'electronic'
                     WHERE student_id = :sid AND exam_session_id = :sid2"
                )->execute([':sid' => $studentId, ':sid2' => $sessionId]);
                $appliedResult = [
                    'subjects_written' => count($subjects),
                ];
            }

            if ($startedTx) {
                $db->commit();
            }
        } catch (ApiException $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw new RuntimeException('ذخیره پاسخبرگ ناموفق بود: ' . $e->getMessage(), 0, $e);
        }

        $sheet = AnswerSheet::findBySessionId($sessionId);

        $result = [
            'sheet'   => $sheet !== null ? $this->presentSheet($sheet) : null,
            'report'  => $grading['report'],
            'warnings' => $grading['warnings'],
            'invalid' => $invalid,
            'applied' => $apply,
            'triggered_by' => $triggeredBy,
            'result'  => $appliedResult,
        ];
        if ($this->lastSyncError !== null) {
            $result['key_sync_error'] = $this->lastSyncError;
        }
        return $result;
    }

    // ---------------------------------------------------------------------

    private function sessionRepo(): ExamSessionRepository
    {
        return $this->sessionRepo ?? new ExamSessionRepository();
    }

    /**
     * @return array<string, mixed>
     */
    private function requireSession(int $sessionId): array
    {
        $session = $this->sessionRepo()->findSessionById($sessionId);
        if ($session === null) {
            throw new ApiException('جلسه آزمون یافت نشد.', 404, 'NOT_FOUND');
        }
        return $session;
    }

    /**
     * Build per-position key metadata. Ensures keys exist in MySQL by syncing
     * them on demand from the internal gateway into answer_key_json.
     *
     * @param array<int, array<string, mixed>> $questions
     * @param array<string, mixed> $session
     * @return array<int, array<string, mixed>> keyed by position
     */
    private function loadAnswerKeys(array $questions, array $session): array
    {
        $byPosition = [];
        $ids = [];
        foreach ($questions as $q) {
            $ids[$q['question_lernito_id']] = true;
        }
        if ($ids === []) {
            return $byPosition;
        }
        $ids = array_keys($ids);
        $db = Database::getConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare(
            "SELECT q.id, q.lernito_id, q.question_type, q.is_descriptive, q.is_multipart,
                    q.choices_json, q.sub_questions_json, q.answer_key_json, q.answer_synced_at
             FROM lernito_questions q
             WHERE q.lernito_id IN ({$placeholders})"
        );
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[(string) $row['lernito_id']] = $row;
        }

        // On-demand key sync from the Node internal gateway (best effort).
        $missing = array_filter($ids, static function (string $id) use ($rows): bool {
            $row = $rows[$id] ?? null;
            return $row === null || $row['answer_synced_at'] === null;
        });
        if ($missing !== [] && $this->lernitoClient === null) {
            $this->lernitoClient = new LernitoClient();
        }        if ($missing !== []) {
            $this->syncAnswerKeys($session, $rows);
        }

        foreach ($questions as $q) {
            $position = (int) $q['position'];
            $row = $rows[$q['question_lernito_id']] ?? null;
            if ($row === null) {
                $byPosition[$position] = [
                    'gradeable' => false, 'correct' => null, 'choice_count' => 0,
                    'lesson' => null, 'chapter' => null, 'warning_code' => 'QUESTION_NOT_SYNCED',
                ];
                continue;
            }

            $lessonPart = $this->loadPartMeta((int) $row['id']);
            $base = [
                'lesson' => $lessonPart['lesson'] ?? null,
                'chapter' => $lessonPart['chapter'] ?? null,
            ];

            if ((int) $row['is_descriptive'] === 1 || (string) $row['question_type'] === 'descriptive') {
                $byPosition[$position] = $base + [
                    'gradeable' => false, 'correct' => null, 'choice_count' => 0,
                    'warning_code' => 'DESCRIPTIVE_NOT_SUPPORTED',
                ];
                continue;
            }

            $key = $this->decode($row['answer_key_json'] ?? null) ?? [];
            $subParts = QuestionNormalizer::normalizeSubParts($q['sub_parts'] ?? null);
            $isMultipart = (int) $row['is_multipart'] === 1;

            if ($isMultipart) {
                if (is_array($subParts) && count($subParts) === 1) {
                    $subIdx = (int) $subParts[0];
                    $subKey = is_array($key['sub_questions'] ?? null)
                        ? ($key['sub_questions'][$subIdx] ?? null) : null;
                    $correct = is_array($subKey) && array_key_exists('answer', $subKey)
                        ? $subKey['answer'] : null;
                    $correct = is_int($correct) ? $correct : null;
                    $byPosition[$position] = $base + [
                        'gradeable' => $correct !== null,
                        'correct' => $correct,
                        'choice_count' => is_array($subKey) ? (int) ($subKey['choice_count'] ?? 0) : 0,
                        'warning_code' => $correct === null ? 'KEY_MISSING' : null,
                    ];
                } else {
                    // Multipart without a unique sub-part index can't map to one answer.
                    $byPosition[$position] = $base + [
                        'gradeable' => false, 'correct' => null, 'choice_count' => 0,
                        'warning_code' => $subParts === null ? 'MULTIPART_WITHOUT_SUBPARTS' : 'KEY_MISSING',
                    ];
                }
                continue;
            }

            $correct = is_array($key) && array_key_exists('answer', $key) ? $key['answer'] : null;
            $correct = is_int($correct) ? $correct : null;
            $choicesCount = is_array($this->decode($row['choices_json'] ?? null))
                ? count($this->decode($row['choices_json'])) : 0;
            $byPosition[$position] = $base + [
                'gradeable' => $correct !== null,
                'correct' => $correct,
                'choice_count' => $choicesCount,
                'warning_code' => $correct === null ? 'KEY_MISSING' : null,
            ];
        }
        return $byPosition;
    }

    /**
     * Fetch answers from the internal gateway and persist into answer_key_json.
     *
     * @param array<string, mixed> $session
     * @param array<string, array<string, mixed>> $rows by lernito_id (updated in place)
     */
    private function syncAnswerKeys(array $session, array &$rows): void
    {
        // exam_sessions.shelf_id is the LOCAL numeric lernito_shelves.id;
        // the gateway /internal/shelves/:id/answers expects the LERNITO id.
        $shelf = $this->sessionRepo()->findShelfById((int) ($session['shelf_id'] ?? 0));
        if ($shelf === null) {
            error_log('[AnswerSheetService] key sync aborted: shelf row not found for shelf_id=' . (string) ($session['shelf_id'] ?? ''));
            return;
        }
        $shelfId = (string) ($shelf['lernito_id'] ?? '');
        $account = (string) ($shelf['account'] ?? '');
        if ($shelfId === '' || $account === '') {
            error_log('[AnswerSheetService] key sync aborted: shelf has no lernito_id/account (shelf_id=' . (string) ($session['shelf_id'] ?? '') . ')');
            return;
        }
        try {
            $answers = $this->lernitoClient->fetchShelfAnswers($shelfId, $account);
        } catch (Throwable $e) {
            // Fail loudly in logs; grading still proceeds with KEY_MISSING warnings.
            error_log('[AnswerSheetService] Lernito answer fetch failed for shelf ' . $shelfId . ': ' . $e->getMessage());
            $this->lastSyncError = 'کلید پاسخ از لرنیتو دریافت نشد: ' . $e->getMessage();
            return;
        }
        if ($answers === []) {
            return;
        }
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE lernito_questions
             SET answer_key_json = :key_json, answer_synced_at = NOW()
             WHERE lernito_id = :lernito_id AND answer_synced_at IS NULL'
        );
        foreach ($answers as $doc) {
            $lernitoId = (string) ($doc['_id'] ?? '');
            if ($lernitoId === '' || !isset($rows[$lernitoId])) {
                continue;
            }

            // Lernito stores 1-based answers; normalize to 0-based choice index
            // (mirrors the TS panel's normalizeAnswer: 1..N -> 0..N-1, 0 stays 0).
            // The correct-choice key lives in `answerKey`; `answer` is the
            // descriptive explanation text (see shelf/src/pdf.ts renderAnswerOne).
            $topChoices = is_array($this->decode($rows[$lernitoId]['choices_json'] ?? null))
                ? count($this->decode($rows[$lernitoId]['choices_json'])) : 0;
            $topAnswer = $this->normalizeLernitoAnswer($doc['answerKey'] ?? null, $topChoices);

            $subKeys = [];
            $subQuestions = is_array($doc['subQuestions'] ?? null) ? $doc['subQuestions'] : [];
            foreach ($subQuestions as $sq) {
                $sqChoices = is_array($sq) && is_array($sq['choices'] ?? null) ? count($sq['choices']) : 0;
                $subKeys[] = [
                    'answer' => $this->normalizeLernitoAnswer(
                        is_array($sq) ? ($sq['answerKey'] ?? null) : null,
                        $sqChoices
                    ),
                    'choice_count' => $sqChoices,
                ];
            }

            $keyJson = json_encode(
                ['answer' => $topAnswer, 'sub_questions' => $subKeys],
                JSON_UNESCAPED_UNICODE
            );
            $stmt->execute([':key_json' => $keyJson, ':lernito_id' => $lernitoId]);
            $rows[$lernitoId]['answer_key_json'] = $keyJson;
            $rows[$lernitoId]['answer_synced_at'] = date('Y-m-d H:i:s');
        }
    }

    /**
     * Normalize a Lernito answer (1-based int or numeric string) to a 0-based
     * choice index; mirrors TS `normalizeAnswer`. Non-integers -> null.
     *
     * @return int|null
     */
    private function normalizeLernitoAnswer(mixed $answer, int $choicesCount): ?int
    {
        if ($answer === null) {
            return null;
        }
        if (is_string($answer)) {
            $trimmed = trim($answer);
            if ($trimmed === '' || !ctype_digit($trimmed)) {
                return null;
            }
            $answer = (int) $trimmed;
        }
        if (!is_int($answer)) {
            return null;
        }
        if ($choicesCount > 0) {
            if ($answer >= 1 && $answer <= $choicesCount) {
                return $answer - 1;
            }
            return $answer === 0 ? 0 : null;
        }
        return $answer === 0 ? 0 : null;
    }

    /**
     * Lesson/chapter of a question's first non-descriptive part (subject grouping).
     *
     * @return array{lesson: ?string, chapter: ?string}
     */
    private function loadPartMeta(int $questionId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT lesson, chapter FROM lernito_question_parts
             WHERE question_id = :qid AND is_descriptive = 0
             ORDER BY part_index ASC LIMIT 1'
        );
        $stmt->execute([':qid' => $questionId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['lesson' => null, 'chapter' => null];
        }
        return [
            'lesson'  => ($row['lesson'] ?? '') !== '' ? (string) $row['lesson'] : null,
            'chapter' => ($row['chapter'] ?? '') !== '' ? (string) $row['chapter'] : null,
        ];
    }

    /**
     * Validate admin-entered answers: integer positions within range, integer
     * choices within per-question choice bounds, no duplicate positions.
     *
     * @param array<int, mixed> $answers
     * @param array<int, array<string, mixed>> $questions
     * @return array{0: array<int, array{position: int, choice: int}>, 1: array<int, array{position: int, error: string}>}
     */
    private function validateRawAnswers(array $answers, array $questions): array
    {
        if ($answers === []) {
            throw new ApiException('پاسخبری وارد نشده است.', 422, 'ANSWER_SHEET_EMPTY');
        }
        $maxPosition = 0;
        $seen = [];
        foreach ($questions as $q) {
            $maxPosition = max($maxPosition, (int) $q['position']);
        }

        $raw = [];
        $invalid = [];
        $dupes = [];
        foreach ($answers as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $position = $entry['position'] ?? null;
            $choice = $entry['choice'] ?? null;
            $position = is_int($position) || (is_string($position) && ctype_digit($position))
                ? (int) $position : 0;
            $choice = is_int($choice) || (is_string($choice) && ctype_digit($choice))
                ? (int) $choice : -1;

            if ($position < 1 || $position > $maxPosition) {
                $invalid[] = ['position' => $position, 'error' => 'POSITION_OUT_OF_RANGE'];
                continue;
            }
            if ($choice < 0) {
                $invalid[] = ['position' => $position, 'error' => 'INVALID_CHOICE'];
                continue;
            }
            if (isset($seen[$position])) {
                $dupes[$position] = true;
                continue;
            }
            $seen[$position] = $choice;
            $raw[] = ['position' => $position, 'choice' => $choice];
        }

        if ($dupes !== []) {
            throw new ApiException(
                'برای بعضی شماره سوال‌ها بیش از یک گزینه وارد شده است.',
                422,
                'ANSWER_SHEET_DUPLICATE_POSITION'
            );
        }
        if ($raw === []) {
            throw new ApiException('هیچ پاسخ معتبری وارد نشده است.', 422, 'ANSWER_SHEET_EMPTY');
        }
        usort($raw, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);
        return [$raw, $invalid];
    }

    /**
     * Reject choices outside each question's choice bounds (key-aware validation).
     *
     * @param array<int, array{position: int, choice: int}> $raw
     * @param array<int, array<string, mixed>> $keyRows
     * @param array<int, array{position: int, error: string}> $invalid
     * @return array{0: array<int, array{position: int, choice: int}>, 1: array<int, array{position: int, error: string}>}
     */
    private function validateChoiceBounds(array $raw, array $keyRows, array $invalid): array
    {
        $filtered = [];
        foreach ($raw as $entry) {
            $meta = $keyRows[(int) $entry['position']] ?? null;
            $choiceCount = $meta !== null ? (int) $meta['choice_count'] : 0;
            if ($choiceCount > 0 && (int) $entry['choice'] >= $choiceCount) {
                $invalid[] = ['position' => (int) $entry['position'], 'error' => 'CHOICE_OUT_OF_RANGE'];
                continue;
            }
            $filtered[] = $entry;
        }
        if ($filtered === []) {
            throw new ApiException('هیچ پاسخ معتبری وارد نشده است.', 422, 'ANSWER_SHEET_EMPTY');
        }
        return [$filtered, $invalid];
    }

    /**
     * Grade raw answers against the key metadata.
     *
     * @param array<int, array<string, mixed>> $questions
     * @param array<int, array<string, mixed>> $keyRows
     * @param array<int, array{position: int, choice: int}> $raw
     * @return array<string, mixed>
     */
    private function grade(int $sessionId, array $questions, array $keyRows, array $raw): array
    {
        $choiceByPosition = [];
        foreach ($raw as $entry) {
            $choiceByPosition[(int) $entry['position']] = (int) $entry['choice'];
        }

        $groups = []; // (lesson, chapter) => counts
        $warnings = [];
        $questionCount = 0;
        $correctCount = 0;
        $wrongCount = 0;
        $blankCount = 0;
        $noKeyCount = 0;
        $snapshot = [];
        $perQuestion = [];

        foreach ($questions as $q) {
            $position = (int) $q['position'];
            $meta = $keyRows[$position] ?? ['gradeable' => false, 'correct' => null, 'choice_count' => 0, 'lesson' => null, 'chapter' => null, 'warning_code' => 'KEY_MISSING'];
            $questionCount++;

            $choice = $choiceByPosition[$position] ?? null;
            $choiceCount = (int) $meta['choice_count'];
            if ($choice !== null && $choiceCount > 0 && $choice >= $choiceCount) {
                // Grading layer guard (validation already rejects via key bounds check below).
                $choice = null;
            }

            if ((bool) $meta['gradeable']) {
                $snapshot[$position] = ['question_id' => (string) $q['question_lernito_id'], 'correct' => (int) $meta['correct']];
                if ($choice === null) {
                    $blankCount++;
                    $outcome = 'blank';
                } elseif ($choice === (int) $meta['correct']) {
                    $correctCount++;
                    $outcome = 'correct';
                } else {
                    $wrongCount++;
                    $outcome = 'wrong';
                }
                $groupKey = ($meta['lesson'] ?? 'سایر') . "\0" . ($meta['chapter'] ?? '');
                $bucket = $groups[$groupKey] ?? [
                    'lesson' => $meta['lesson'] ?? 'سایر', 'chapter' => $meta['chapter'],
                    'total_q' => 0, 'correct' => 0, 'wrong' => 0, 'skipped' => 0,
                ];
                $bucket['total_q']++;
                $bucket[$outcome === 'blank' ? 'skipped' : $outcome]++;
                $groups[$groupKey] = $bucket;
            } else {
                $noKeyCount++;
                $outcome = 'no_key';
                $warnings[] = [
                    'code' => (string) ($meta['warning_code'] ?? 'KEY_MISSING'),
                    'position' => $position,
                    'question_id' => (string) $q['question_lernito_id'],
                ];
            }

            $perQuestion[] = [
                'position' => $position,
                'choice' => $choice,
                'correct' => $meta['correct'],
                'outcome' => $outcome,
                'lesson' => $meta['lesson'],
                'chapter' => $meta['chapter'],
            ];
        }

        $subjects = [];
        $sessionTopics = $this->sessionRepo()->loadSessionTopics($sessionId);
        foreach ($groups as $bucket) {
            $matchedTopic = null;
            foreach ($sessionTopics as $t) {
                if (($t['lesson'] ?? '') === $bucket['lesson']) {
                    $topic = $t['topic'] ?? null;
                    if (($bucket['chapter'] ?? null) !== null && $topic !== null && $topic === $bucket['chapter']) {
                        $matchedTopic = $t;
                        break;
                    }
                    if ($matchedTopic === null && $topic === null) {
                        $matchedTopic = $t; // lesson-level fallback row
                    }
                }
            }
            $subjects[] = [
                'subject' => (string) $bucket['lesson'],
                'chapter' => $bucket['chapter'],
                'total_q' => (int) $bucket['total_q'],
                'correct' => (int) $bucket['correct'],
                'wrong' => (int) $bucket['wrong'],
                'skipped' => (int) $bucket['skipped'],
                'subject_id' => $matchedTopic !== null ? ($matchedTopic['subject_id'] ?? null) : null,
                'exam_session_topic_id' => $matchedTopic !== null ? ($matchedTopic['id'] ?? null) : null,
                'topic_ids' => $matchedTopic !== null ? ($matchedTopic['topic_ids'] ?? []) : [],
            ];
        }

        // High blank ratio / incomplete key warnings for UI confirmation gate.
        $answered = $correctCount + $wrongCount;
        $flags = [];
        if ($noKeyCount > 0) {
            $flags[] = ['code' => 'KEY_INCOMPLETE', 'no_key_count' => $noKeyCount];
        }
        if ($questionCount > 0 && $answered / $questionCount < 0.5) {
            $flags[] = ['code' => 'HIGH_BLANK_RATIO', 'answered' => $answered, 'question_count' => $questionCount];
        }

        return [
            'question_count' => $questionCount,
            'correct_count' => $correctCount,
            'wrong_count' => $wrongCount,
            'blank_count' => $blankCount,
            'no_key_count' => $noKeyCount,
            'warnings' => $warnings,
            'flags' => $flags,
            'key_snapshot' => $snapshot,
            'report' => ['per_question' => $perQuestion, 'subjects' => $subjects, 'flags' => $flags],
            'subjects' => $subjects,
        ];
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function decode($value)
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : null;
        }
        return is_array($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $sheet
     * @return array<string, mixed>
     */
    private function presentSheet(array $sheet): array
    {
        return [
            'exam_session_id' => (int) $sheet['exam_session_id'],
            'student_id' => (int) $sheet['student_id'],
            'raw_answers' => $sheet['raw_answers'],
            'answer_key_snapshot' => $sheet['answer_key_snapshot'],
            'grading' => $sheet['grading'],
            'warnings' => $sheet['warnings'],
            'question_count' => (int) $sheet['question_count'],
            'correct_count' => (int) $sheet['correct_count'],
            'wrong_count' => (int) $sheet['wrong_count'],
            'blank_count' => (int) $sheet['blank_count'],
            'no_key_count' => (int) $sheet['no_key_count'],
            'status' => (string) $sheet['status'],
            'created_at' => (string) $sheet['created_at'],
            'updated_at' => (string) $sheet['updated_at'],
        ];
    }
}
