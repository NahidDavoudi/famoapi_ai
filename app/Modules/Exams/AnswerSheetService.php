<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Lernito\EffectiveQuestionUnits;
use App\Modules\Lernito\LernitoAnswerKeyStore;
use App\Modules\Lernito\LernitoClient;
use App\Modules\Lernito\LernitoClientInterface;
use App\Modules\Lernito\LernitoRepository;
use RuntimeException;
use Throwable;

/**
 * Electronic answer sheet: validation, grading against the shelf answer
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
    private ?AnswerSheetSubjectGrouper $subjectGrouper;

    /** Last on-demand key-sync error, surfaced to the UI when non-null. */
    private ?string $lastSyncError = null;

    public function __construct(
        ?ExamSessionRepository $sessionRepo = null,
        ?LernitoClientInterface $lernitoClient = null,
        ?AnswerSheetSubjectGrouper $subjectGrouper = null
    ) {
        $this->sessionRepo = $sessionRepo;
        $this->lernitoClient = $lernitoClient;
        $this->subjectGrouper = $subjectGrouper;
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

        $items = $this->loadEffectiveUnits($questions, $session);
        if ($items === []) {
            throw new ApiException('این جلسه آزمون سؤال مؤثری برای پاسخبرگ ندارد.', 422, 'ANSWER_SHEET_NO_QUESTIONS');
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
            'sheet'             => $stored !== null ? $this->presentSheet($stored, $items, $sessionId) : null,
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
     * Excluded units (flawed / out-of-program questions) leave the grading
     * denominator entirely but stay stored for audit. When `$subjectOverrides`
     * is a non-empty list, those admin-reviewed (merged) rows are persisted
     * instead of the raw `(lesson, chapter)` buckets.
     *
     * @param array<int, array{position: mixed, choice: mixed}> $answers
     * @param array<int, array<string, mixed>> $excludedUnits
     * @param array<int, mixed>|null $subjectOverrides
     * @return array<string, mixed>
     */
    public function save(
        int $sessionId,
        array $answers,
        bool $apply,
        string $triggeredBy,
        array $excludedUnits = [],
        ?array $subjectOverrides = null
    ): array {
        $session = $this->requireSession($sessionId);
        $studentId = (int) $session['student_id'];
        $examDate = (string) $session['exam_date'];
        $questions = $this->sessionRepo()->loadSessionQuestions($sessionId);
        if ($questions === []) {
            throw new ApiException('این جلسه آزمون فهرست سوال ندارد.', 422, 'ANSWER_SHEET_NO_QUESTIONS');
        }

        $effectiveUnits = $this->loadEffectiveUnits($questions, $session);
        if ($effectiveUnits === []) {
            throw new ApiException('این جلسه آزمون سؤال مؤثری برای پاسخبرگ ندارد.', 422, 'ANSWER_SHEET_NO_QUESTIONS');
        }
        $keyRows = [];
        foreach ($effectiveUnits as $unit) {
            $keyRows[(int) $unit['position']] = $unit;
        }

        [$raw, $invalid] = $this->validateRawAnswers($answers, $effectiveUnits);
        [$raw, $invalid] = $this->validateChoiceBounds($raw, $keyRows, $invalid);
        [$exclusions, $invalidExclusions] = $this->normalizeExcludedUnits($excludedUnits, $effectiveUnits);
        $excludedByKey = [];
        foreach ($exclusions as $exclusion) {
            $excludedByKey[self::unitKey(
                (string) $exclusion['question_id'],
                (int) $exclusion['parent_position'],
                $exclusion['sub_part_index']
            )] = $exclusion;
        }
        $studentMeta = $this->sessionRepo()->findStudentFieldAndGrade($studentId) ?? [];
        $grading = $this->grade(
            $sessionId,
            $effectiveUnits,
            $keyRows,
            $raw,
            $excludedByKey,
            isset($studentMeta['field']) ? (string) $studentMeta['field'] : null,
            $studentMeta['grade'] ?? null
        );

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
                'excluded_units'  => $exclusions,
                'warnings'        => $grading['warnings'],
                'question_count'  => $grading['question_count'],
                'correct_count'   => $grading['correct_count'],
                'wrong_count'     => $grading['wrong_count'],
                'blank_count'     => $grading['blank_count'],
                'no_key_count'    => $grading['no_key_count'],
                'status'          => $apply ? 'applied' : 'draft',
                'applied_at'      => $apply ? gmdate('Y-m-d H:i:s') : null,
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
                $subjects = $this->resolveSubjectRows($grading['subjects'], $subjectOverrides);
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
            'sheet'   => $sheet !== null ? $this->presentSheet($sheet, $effectiveUnits, $sessionId) : null,
            'report'  => $grading['report'],
            'warnings' => $grading['warnings'],
            'invalid' => $invalid,
            'excluded_units' => $exclusions,
            'excluded_count' => count($exclusions),
            'total_unit_count' => count($effectiveUnits),
            'invalid_excluded_units' => $invalidExclusions,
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

    private function subjectGrouper(): AnswerSheetSubjectGrouper
    {
        return $this->subjectGrouper ?? new AnswerSheetSubjectGrouper();
    }

    /**
     * Attach curriculum metadata only when the saved session topic resolves to
     * the same canonical lesson AND grade. Multiple matching rows contribute
     * their topic IDs; a singular session-topic ID is returned only if unique.
     *
     * @param array<string, mixed> $subjectRow
     * @param array<int, array<string, mixed>> $sessionTopics
     * @return array{subject_id: ?int, exam_session_topic_id: ?int, topic_ids: array<int, int>}
     */
    private function matchSessionTopics(
        array $subjectRow,
        array $sessionTopics,
        ?string $studentField,
        int|string|null $studentGrade
    ): array {
        $matched = [];
        foreach ($sessionTopics as $topic) {
            $resolved = $this->subjectGrouper()->resolveUnit(
                [
                    'lesson' => (string) ($topic['lesson'] ?? ''),
                    'chapter' => (string) ($topic['topic'] ?? ''),
                ],
                $studentField,
                $subjectRow['grade'] ?? $studentGrade
            );
            if (
                $resolved['canonical_lesson'] !== ($subjectRow['canonical_lesson'] ?? null)
                || $resolved['grade'] !== ($subjectRow['grade'] ?? null)
            ) {
                continue;
            }
            $matched[] = $topic;
        }

        $subjectIds = [];
        $sessionTopicIds = [];
        $topicIds = [];
        foreach ($matched as $topic) {
            $subjectId = isset($topic['subject_id']) ? (int) $topic['subject_id'] : 0;
            if ($subjectId > 0 && !in_array($subjectId, $subjectIds, true)) {
                $subjectIds[] = $subjectId;
            }
            $sessionTopicId = isset($topic['id']) ? (int) $topic['id'] : 0;
            if ($sessionTopicId > 0 && !in_array($sessionTopicId, $sessionTopicIds, true)) {
                $sessionTopicIds[] = $sessionTopicId;
            }
            foreach ((array) ($topic['topic_ids'] ?? []) as $rawTopicId) {
                $topicId = (int) $rawTopicId;
                if ($topicId > 0 && !in_array($topicId, $topicIds, true)) {
                    $topicIds[] = $topicId;
                }
            }
        }

        return [
            'subject_id' => count($subjectIds) === 1 ? $subjectIds[0] : null,
            'exam_session_topic_id' => count($sessionTopicIds) === 1 ? $sessionTopicIds[0] : null,
            'topic_ids' => $topicIds,
        ];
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
     * Load keys and normalized parts, then use the shared effective-unit projection.
     * Each returned unit has a sequential, 1-based answer-sheet position.
     *
     * @param array<int, array<string, mixed>> $records Parent-level snapshot rows.
     * @param array<string, mixed> $session
     * @return array<int, array<string, mixed>>
     */
    private function loadEffectiveUnits(array $records, array $session): array
    {
        $ids = [];
        foreach ($records as $record) {
            $id = trim((string) ($record['question_lernito_id'] ?? ''));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $ids = array_keys($ids);
        $db = Database::getConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare(
            "SELECT q.id, q.lernito_id, q.question_type, q.is_descriptive, q.is_multipart,
                    q.choices_json, q.sub_questions_json, q.answer_key_json, q.answer_synced_at,
                    q.question_html, q.topics_json, q.primary_segment, q.primary_group,
                    q.primary_grade, q.primary_lesson, q.primary_chapter, q.primary_subject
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
        }
        if ($missing !== []) {
            $this->syncAnswerKeys($session, $rows);
        }

        $partsMap = (new LernitoRepository($db))->loadQuestionPartsMap($ids);
        $questionsById = [];
        foreach ($rows as $id => $row) {
            $parts = $partsMap[$id] ?? null;
            $row['is_multipart'] = $parts['is_multipart'] ?? ((int) $row['is_multipart'] === 1);
            $row['parts'] = $parts['parts'] ?? [];
            $questionsById[$id] = $row;
        }

        $expanded = EffectiveQuestionUnits::effectiveUnits($records, $questionsById);
        return array_map(static fn (array $unit): array => [
            'position'        => (int) $unit['position'],
            'parent_position' => (int) $unit['parent_position'],
            'sub_part_index'  => $unit['sub_part_index'],
            'question_id'     => (string) $unit['question_id'],
            'gradeable'       => (bool) $unit['gradeable'],
            'correct'         => $unit['correct'],
            'choice_count'    => (int) $unit['choice_count'],
            'lesson'          => $unit['lesson'],
            'chapter'         => $unit['chapter'],
            'warning_code'    => $unit['warning_code'],
            'grade'           => $unit['grade'] ?? null,
            'group_name'      => $unit['group_name'] ?? null,
            'segment'         => $unit['segment'] ?? null,
            'subject0'        => $unit['subject0'] ?? null,
            'topics'          => is_array($unit['topics'] ?? null) ? $unit['topics'] : [],
        ], $expanded['units']);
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

        $written = (new LernitoAnswerKeyStore($this->db()))->persist($answers);
        foreach ($written as $lernitoId => $keyJson) {
            if (!isset($rows[$lernitoId])) {
                continue;
            }
            $rows[$lernitoId]['answer_key_json'] = $keyJson;
            $rows[$lernitoId]['answer_synced_at'] = date('Y-m-d H:i:s');
        }
    }

    private function db(): \PDO
    {
        return Database::getConnection();
    }

    /**
     * Normalize a Lernito answer (1-based int or numeric string) to a 0-based
     * choice index; delegates to the shared store so tests and callers stay in
     * one place.
     *
     * @return int|null
     */
    private function normalizeLernitoAnswer(mixed $answer, int $choicesCount): ?int
    {
        return LernitoAnswerKeyStore::normalizeLernitoAnswer($answer, $choicesCount);
    }

    /**
     * Validate admin-entered answers: integer positions within range, integer
     * choices within per-question choice bounds, no duplicate positions.
     *
     * @param array<int, mixed> $answers
     * @param array<int, array<string, mixed>> $questions Effective units with 1-based positions.
     * @return array{0: array<int, array{position: int, choice: int}>, 1: array<int, array{position: int, error: string}>}
     */
    private function validateRawAnswers(array $answers, array $questions): array
    {
        if ($answers === []) {
            throw new ApiException('پاسخبری وارد نشده است.', 422, 'ANSWER_SHEET_EMPTY');
        }
        $maxPosition = count($questions);
        $seen = [];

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
     * Grade raw answers against the key metadata. Excluded units (by stable
     * `question_id|parent_position|sub_part_index` key) keep their stored raw
     * answer for audit but leave every count, group and the denominator.
     *
     * @param array<int, array<string, mixed>> $questions Effective units with 1-based positions.
     * @param array<int, array<string, mixed>> $keyRows
     * @param array<int, array{position: int, choice: int}> $raw
     * @param array<string, array<string, mixed>> $excludedByKey
     * @param string|null $studentField
     * @return array<string, mixed>
     */
    private function grade(
        int $sessionId,
        array $questions,
        array $keyRows,
        array $raw,
        array $excludedByKey = [],
        ?string $studentField = null,
        int|string|null $studentGrade = null,
        bool $canonicalGrouping = true
    ): array
    {
        $choiceByPosition = [];
        foreach ($raw as $entry) {
            $choiceByPosition[(int) $entry['position']] = (int) $entry['choice'];
        }

        $groupUnits = [];
        $legacyGroups = [];
        $warnings = [];
        $questionCount = 0;
        $correctCount = 0;
        $wrongCount = 0;
        $blankCount = 0;
        $noKeyCount = 0;
        $excludedCount = 0;
        $snapshot = [];
        $perQuestion = [];

        foreach ($questions as $q) {
            $position = (int) $q['position'];
            $canonical = $canonicalGrouping
                ? $this->subjectGrouper()->resolveUnit($q, $studentField, $studentGrade)
                : $this->legacyUnitLabels($q);
            $meta = $keyRows[$position] ?? [
                'gradeable' => false,
                'correct' => null,
                'choice_count' => 0,
                'lesson' => null,
                'chapter' => null,
                'warning_code' => 'KEY_MISSING',
            ];
            $meta['lesson'] = $canonical['raw_lesson'] !== '' ? $canonical['raw_lesson'] : $meta['lesson'];
            $meta['chapter'] = $canonical['raw_chapter'] !== '' ? $canonical['raw_chapter'] : $meta['chapter'];

            $choice = $choiceByPosition[$position] ?? null;
            $choiceCount = (int) $meta['choice_count'];
            if ($choice !== null && $choiceCount > 0 && $choice >= $choiceCount) {
                // Grading layer guard (validation already rejects via key bounds check below).
                $choice = null;
            }

            $unitKey = self::unitKey(
                (string) $q['question_id'],
                (int) $q['parent_position'],
                $q['sub_part_index']
            );
            if (isset($excludedByKey[$unitKey])) {
                // Excluded: reported for audit, counted nowhere.
                $excludedCount++;
                $exclusion = $excludedByKey[$unitKey];
                $perQuestion[] = [
                    'position' => $position,
                    'parent_position' => (int) $q['parent_position'],
                    'sub_part_index' => $q['sub_part_index'],
                    'question_id' => (string) $q['question_id'],
                    'choice' => $choice,
                    'correct' => $meta['correct'],
                    'outcome' => 'excluded',
                    'lesson' => $meta['lesson'],
                    'chapter' => $meta['chapter'],
                    'canonical_lesson' => $canonical['canonical_lesson'],
                    'grade' => $canonical['grade'],
                    'flags' => $canonical['flags'],
                    'exclusion_reason' => $exclusion['reason'],
                    'exclusion_note' => $exclusion['note'],
                ];
                continue;
            }

            $questionCount++;

            if ((bool) $meta['gradeable']) {
                $snapshot[$position] = [
                    'question_id' => (string) $q['question_id'],
                    'correct' => (int) $meta['correct'],
                    'parent_position' => (int) $q['parent_position'],
                    'sub_part_index' => $q['sub_part_index'],
                ];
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
                if ($canonicalGrouping) {
                    $groupUnits[] = $canonical + ['outcome' => $outcome];
                } else {
                    $legacyKey = ($meta['lesson'] ?? 'سایر') . "\0" . ($meta['chapter'] ?? '');
                    $bucket = $legacyGroups[$legacyKey] ?? [
                        'lesson' => $meta['lesson'] ?? 'سایر',
                        'chapter' => $meta['chapter'],
                        'total_q' => 0,
                        'correct' => 0,
                        'wrong' => 0,
                        'skipped' => 0,
                    ];
                    $bucket['total_q']++;
                    $bucket[$outcome === 'blank' ? 'skipped' : $outcome]++;
                    $legacyGroups[$legacyKey] = $bucket;
                }
            } else {
                $noKeyCount++;
                $outcome = 'no_key';
                $warnings[] = [
                    'code' => (string) ($meta['warning_code'] ?? 'KEY_MISSING'),
                    'position' => $position,
                    'question_id' => (string) $q['question_id'],
                ];
            }

            $perQuestion[] = [
                'position' => $position,
                'parent_position' => (int) $q['parent_position'],
                'sub_part_index' => $q['sub_part_index'],
                'question_id' => (string) $q['question_id'],
                'choice' => $choice,
                'correct' => $meta['correct'],
                'outcome' => $outcome,
                'lesson' => $meta['lesson'],
                'chapter' => $meta['chapter'],
                'canonical_lesson' => $canonical['canonical_lesson'],
                'grade' => $canonical['grade'],
                'flags' => $canonical['flags'],
            ];
        }

        $subjects = $this->subjectGrouper()->groupResolvedUnits($groupUnits);
        $sessionTopics = $this->sessionRepo()->loadSessionTopics($sessionId);
        foreach ($subjects as &$subjectRow) {
            $matches = $this->matchSessionTopics(
                $subjectRow,
                $sessionTopics,
                $studentField,
                $studentGrade
            );
            $subjectRow['subject_id'] = $matches['subject_id'];
            $subjectRow['exam_session_topic_id'] = $matches['exam_session_topic_id'];
            $subjectRow['topic_ids'] = $matches['topic_ids'];
        }
        unset($subjectRow);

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
            'excluded_count' => $excludedCount,
            'total_unit_count' => count($questions),
            'warnings' => $warnings,
            'flags' => $flags,
            'key_snapshot' => $snapshot,
            'report' => [
                'position_encoding' => 'effective_units_v1',
                'per_question' => $perQuestion,
                'subjects' => $subjects,
                'flags' => $flags,
                'excluded_count' => $excludedCount,
                'total_unit_count' => count($questions),
            ],
            'subjects' => $subjects,
        ];
    }

    /**
     * Stable identity for an effective unit. The visible 1-based position is
     * intentionally NOT part of the key: exclusions must survive re-grading
     * even when positions shift after other exclusions or snapshot changes.
     *
     * @param string|int|null $subPartIndex
     */
    private static function unitKey(string $questionId, int $parentPosition, $subPartIndex): string
    {
        return $questionId . '|' . $parentPosition . '|'
            . ($subPartIndex === null ? 'single' : (string) (int) $subPartIndex);
    }

    /**
     * Validates admin-requested unit exclusions against the effective units.
     * Unknown units and invalid reasons are reported, never silently dropped.
     *
     * @param array<int, mixed> $excludedUnits
     * @param array<int, array<string, mixed>> $effectiveUnits
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function normalizeExcludedUnits(array $excludedUnits, array $effectiveUnits): array
    {
        $allowedReasons = ['out_of_scope', 'flawed_question', 'other'];
        $validKeys = [];
        foreach ($effectiveUnits as $unit) {
            $validKeys[self::unitKey(
                (string) $unit['question_id'],
                (int) $unit['parent_position'],
                $unit['sub_part_index']
            )] = true;
        }

        $normalized = [];
        $invalid = [];
        $seen = [];
        foreach ($excludedUnits as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $questionId = trim((string) ($entry['question_id'] ?? ''));
            $parentPosition = (int) ($entry['parent_position'] ?? -1);
            $subPartRaw = $entry['sub_part_index'] ?? null;
            $subPartIndex = $subPartRaw === null ? null : (int) $subPartRaw;
            $reason = trim((string) ($entry['reason'] ?? ''));
            $note = trim((string) ($entry['note'] ?? ''));
            $key = self::unitKey($questionId, $parentPosition, $subPartIndex);
            $identity = [
                'question_id' => $questionId,
                'parent_position' => $parentPosition,
                'sub_part_index' => $subPartIndex,
            ];

            if ($questionId === '' || !isset($validKeys[$key])) {
                $invalid[] = $identity + ['error' => 'UNKNOWN_UNIT'];
                continue;
            }
            if (!in_array($reason, $allowedReasons, true)) {
                $invalid[] = $identity + ['error' => 'INVALID_REASON'];
                continue;
            }
            if ($reason === 'other' && $note === '') {
                $invalid[] = $identity + ['error' => 'NOTE_REQUIRED'];
                continue;
            }
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $normalized[] = $identity + [
                'reason' => $reason,
                'note' => $note !== '' ? $note : null,
            ];
        }

        return [$normalized, $invalid];
    }

    /**
     * Applies the final, admin-reviewed subject rows for `apply` when provided
     * (answer-sheet transfer flow with reviewed form rows). Falls back to the
     * server-computed canonical `(lesson, grade)` rows when no override exists.
     *
     * @param array<int, array<string, mixed>> $computed
     * @param array<int, mixed>|null $overrides
     * @return array<int, array<string, mixed>>
     */
    private function resolveSubjectRows(array $computed, ?array $overrides): array
    {
        if ($overrides === null || $overrides === []) {
            return $computed;
        }

        $resolved = [];
        foreach ($overrides as $row) {
            if (!is_array($row)) {
                throw new ApiException('ردیف درس نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $subject = trim((string) ($row['subject'] ?? ''));
            $subjectId = isset($row['subject_id']) && $row['subject_id'] !== null && $row['subject_id'] !== ''
                ? (int) $row['subject_id'] : null;
            if ($subject === '' && $subjectId === null) {
                throw new ApiException('ردیف درس نامعتبر است', 422, 'VALIDATION_ERROR');
            }

            $total = (int) ($row['total_q'] ?? -1);
            $correct = (int) ($row['correct'] ?? -1);
            $wrong = (int) ($row['wrong'] ?? -1);
            $skipped = (int) ($row['skipped'] ?? -1);
            foreach ([$total, $correct, $wrong, $skipped] as $count) {
                if ($count < 0) {
                    throw new ApiException('تعداد پاسخ‌ها باید عدد صحیح نامنفی باشد', 422, 'VALIDATION_ERROR');
                }
            }
            if ($correct + $wrong + $skipped > $total) {
                throw new ApiException('مجموع پاسخ‌ها از تعداد سوالات بیشتر است', 422, 'VALIDATION_ERROR');
            }

            $topicIds = [];
            if (isset($row['topic_ids']) && is_array($row['topic_ids'])) {
                foreach ($row['topic_ids'] as $tid) {
                    $tid = (int) $tid;
                    if ($tid > 0 && !in_array($tid, $topicIds, true)) {
                        $topicIds[] = $tid;
                    }
                }
            }

            $chapter = isset($row['chapter']) && is_string($row['chapter']) && trim($row['chapter']) !== ''
                ? trim($row['chapter']) : null;
            $sessionTopicId = isset($row['exam_session_topic_id']) && $row['exam_session_topic_id'] !== null
                && (int) $row['exam_session_topic_id'] > 0 ? (int) $row['exam_session_topic_id'] : null;

            $resolved[] = [
                'subject' => $subject,
                'chapter' => $chapter,
                'total_q' => $total,
                'correct' => $correct,
                'wrong' => $wrong,
                'skipped' => $skipped,
                'subject_id' => $subjectId,
                'exam_session_topic_id' => $sessionTopicId,
                'topic_ids' => $topicIds,
            ];
        }

        return $resolved;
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
    private function presentSheet(array $sheet, array $effectiveUnits = [], ?int $sessionId = null): array
    {
        $rawAnswers = is_array($sheet['raw_answers'] ?? null) ? $sheet['raw_answers'] : [];
        $grading = is_array($sheet['grading'] ?? null) ? $sheet['grading'] : null;
        $isEffectiveEncoding = ($grading['position_encoding'] ?? null) === 'effective_units_v1';
        $projectedDraft = null;

        // Legacy rows stored the zero-based parent snapshot position. Project
        // those answers onto the new sequential unit positions at read time;
        // do not rewrite the persisted draft or its 43-row snapshot.
        if (!$isEffectiveEncoding && $effectiveUnits !== []) {
            $unitsByParentPosition = [];
            foreach ($effectiveUnits as $unit) {
                $unitsByParentPosition[(int) $unit['parent_position']][] = $unit;
            }
            $mapped = [];
            foreach ($rawAnswers as $answer) {
                if (!is_array($answer)) {
                    continue;
                }
                $parentPosition = (int) ($answer['position'] ?? -1);
                $parentUnits = $unitsByParentPosition[$parentPosition] ?? [];
                // An old answer at a multi-unit parent has no reliable per-part
                // interpretation. Existing code could not enter keys for such
                // parents, so only uniquely mapped parents are restored.
                if (count($parentUnits) !== 1) {
                    continue;
                }
                $mapped[] = [
                    'position' => (int) $parentUnits[0]['position'],
                    'choice' => (int) ($answer['choice'] ?? 0),
                ];
            }
            $rawAnswers = $mapped;

            if (($sheet['status'] ?? null) === 'draft' && $sessionId !== null) {
                $keyRows = [];
                foreach ($effectiveUnits as $unit) {
                    $keyRows[(int) $unit['position']] = $unit;
                }
                $studentMeta = $this->sessionRepo()->findStudentFieldAndGrade((int) ($sheet['student_id'] ?? 0)) ?? [];
                $projectedDraft = $this->grade(
                    $sessionId,
                    $effectiveUnits,
                    $keyRows,
                    $rawAnswers,
                    [],
                    isset($studentMeta['field']) ? (string) $studentMeta['field'] : null,
                    $studentMeta['grade'] ?? null
                );
            }
        }

        if (is_array($projectedDraft)) {
            $grading = $projectedDraft['report'];
        }

        return [
            'exam_session_id' => (int) $sheet['exam_session_id'],
            'student_id' => (int) $sheet['student_id'],
            'raw_answers' => $rawAnswers,
            'answer_key_snapshot' => is_array($projectedDraft)
                ? $projectedDraft['key_snapshot']
                : $sheet['answer_key_snapshot'],
            'grading' => $grading,
            'excluded_units' => is_array($sheet['excluded_units'] ?? null) ? $sheet['excluded_units'] : [],
            'warnings' => is_array($projectedDraft) ? $projectedDraft['warnings'] : $sheet['warnings'],
            'question_count' => is_array($projectedDraft) ? (int) $projectedDraft['question_count'] : (int) $sheet['question_count'],
            'correct_count' => is_array($projectedDraft) ? (int) $projectedDraft['correct_count'] : (int) $sheet['correct_count'],
            'wrong_count' => is_array($projectedDraft) ? (int) $projectedDraft['wrong_count'] : (int) $sheet['wrong_count'],
            'blank_count' => is_array($projectedDraft) ? (int) $projectedDraft['blank_count'] : (int) $sheet['blank_count'],
            'no_key_count' => is_array($projectedDraft) ? (int) $projectedDraft['no_key_count'] : (int) $sheet['no_key_count'],
            'excluded_count' => is_array($projectedDraft)
                ? (int) $projectedDraft['excluded_count']
                : (is_array($sheet['excluded_units'] ?? null) ? count($sheet['excluded_units']) : 0),
            'total_unit_count' => is_array($projectedDraft)
                ? (int) $projectedDraft['total_unit_count']
                : (int) $sheet['question_count'] + (is_array($sheet['excluded_units'] ?? null) ? count($sheet['excluded_units']) : 0),
            'status' => (string) $sheet['status'],
            'applied_at' => $sheet['applied_at'] ?? null,
            'created_at' => (string) $sheet['created_at'],
            'updated_at' => (string) $sheet['updated_at'],
        ];
    }
}
