<?php

declare(strict_types=1);

namespace App\Modules\Notebook;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Exams\StandardLessonCatalog;
use App\Modules\Lernito\QuestionHtmlSanitizer;
use PDO;

/**
 * Ownership-scoped mistake/unanswered/teacher-marked notebook service for students.
 *
 * Reads finalized electronic sheets (`exam_answer_sheets.status = 'applied'`),
 * teacher question marks & reason tags (never `teacher_comment`), question HTML
 * from `lernito_questions`, and optional mastery state from `student_notebook_progress`.
 */
final class StudentNotebookService
{
    public const VALID_CATEGORIES = ['all', 'wrong', 'blank', 'marked'];
    public const VALID_PROGRESS = ['all', 'needs_review', 'mastered'];
    public const MAX_PER_PAGE = 50;

    private ?PDO $db;
    private StandardLessonCatalog $catalog;
    private ?bool $hasProgressTableCache = null;
    private ?bool $hasMarksTableCache = null;

    public function __construct(?PDO $db = null, ?StandardLessonCatalog $catalog = null)
    {
        $this->db = $db;
        $this->catalog = $catalog ?? new StandardLessonCatalog();
    }

    public function db(): PDO
    {
        return $this->db ?? Database::getConnection();
    }

    public static function buildItemKey(int $examSessionId, string $questionId, string $unitKey): string
    {
        return $examSessionId . '|' . $questionId . '|' . $unitKey;
    }

    /**
     * @return array{exam_session_id: int, lernito_question_id: string, unit_key: string}
     */
    public static function parseItemKey(string $itemKey): array
    {
        $parts = explode('|', trim($itemKey), 3);
        if (count($parts) !== 3) {
            throw new ApiException('شناسه سؤال دفترچه نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        $sessionId = ctype_digit($parts[0]) ? (int) $parts[0] : 0;
        $questionId = trim($parts[1]);
        $unitKey = trim($parts[2]);

        if ($sessionId <= 0 || $questionId === '' || $unitKey === '' || !preg_match('/^(single|part:\d+)$/', $unitKey)) {
            throw new ApiException('شناسه سؤال دفترچه نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        return [
            'exam_session_id'     => $sessionId,
            'lernito_question_id' => $questionId,
            'unit_key'            => $unitKey,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSummary(int $studentId): array
    {
        $entries = $this->loadMergedEntries($studentId, false);

        $totals = [
            'all'          => count($entries),
            'wrong'        => 0,
            'blank'        => 0,
            'marked'       => 0,
            'needs_review' => 0,
            'mastered'     => 0,
        ];
        $byLesson = [];
        $byTag = [];
        $exams = [];

        foreach ($entries as $entry) {
            if ($entry['outcome'] === 'wrong') {
                $totals['wrong']++;
            }
            if ($entry['outcome'] === 'blank') {
                $totals['blank']++;
            }
            if ($entry['is_marked']) {
                $totals['marked']++;
            }
            if ($entry['progress_status'] === 'mastered') {
                $totals['mastered']++;
            } else {
                $totals['needs_review']++;
            }

            $lesson = $entry['standard_lesson'] ?? 'سایر';
            if (!isset($byLesson[$lesson])) {
                $byLesson[$lesson] = [
                    'lesson'       => $lesson,
                    'total'        => 0,
                    'wrong'        => 0,
                    'blank'        => 0,
                    'marked'       => 0,
                    'needs_review' => 0,
                    'mastered'     => 0,
                ];
            }
            $byLesson[$lesson]['total']++;
            if ($entry['outcome'] === 'wrong') {
                $byLesson[$lesson]['wrong']++;
            }
            if ($entry['outcome'] === 'blank') {
                $byLesson[$lesson]['blank']++;
            }
            if ($entry['is_marked']) {
                $byLesson[$lesson]['marked']++;
            }
            if ($entry['progress_status'] === 'mastered') {
                $byLesson[$lesson]['mastered']++;
            } else {
                $byLesson[$lesson]['needs_review']++;
            }

            foreach ($entry['mark_tags'] as $tag) {
                $tid = (int) $tag['id'];
                if (!isset($byTag[$tid])) {
                    $byTag[$tid] = [
                        'id'    => $tid,
                        'slug'  => (string) $tag['slug'],
                        'label' => (string) $tag['label'],
                        'count' => 0,
                    ];
                }
                $byTag[$tid]['count']++;
            }

            $sid = $entry['exam_session_id'];
            if (!isset($exams[$sid])) {
                $exams[$sid] = [
                    'exam_session_id' => $sid,
                    'exam_date'       => $entry['exam_date'],
                    'shelf_name'      => $entry['shelf_name'],
                    'count'           => 0,
                ];
            }
            $exams[$sid]['count']++;
        }

        usort($byLesson, static fn (array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['lesson'], $b['lesson']));
        usort($byTag, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));
        usort($exams, static fn (array $a, array $b): int => strcmp($b['exam_date'], $a['exam_date']) ?: ($b['exam_session_id'] <=> $a['exam_session_id']));

        return [
            'totals'    => $totals,
            'by_lesson' => array_values($byLesson),
            'by_tag'    => array_values($byTag),
            'exams'     => array_values($exams),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listItems(int $studentId, array $filters = []): array
    {
        $normalized = $this->normalizeFilters($filters);
        $entries = $this->filterEntries($this->loadMergedEntries($studentId, true), $normalized);

        $sort = (string) ($filters['sort'] ?? 'date_desc');
        if ($sort === 'marked_first') {
            usort($entries, static function (array $a, array $b): int {
                return ($b['is_marked'] <=> $a['is_marked'])
                    ?: strcmp($b['exam_date'], $a['exam_date'])
                    ?: ($b['exam_session_id'] <=> $a['exam_session_id'])
                    ?: ($a['position'] <=> $b['position']);
            });
        }

        $total = count($entries);
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($filters['per_page'] ?? 15)));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, (int) ($filters['page'] ?? 1)));
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($entries, $offset, $perPage);

        return [
            'items' => array_values($slice),
            'pagination' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * Return all filtered entries with question content (used by Quiz & PDF services).
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function getFilteredEntries(int $studentId, array $filters = []): array
    {
        $normalized = $this->normalizeFilters($filters);
        return array_values($this->filterEntries($this->loadMergedEntries($studentId, true), $normalized));
    }

    /**
     * @return array{item_key: string, status: string}
     */
    public function setItemProgress(int $studentId, string $itemKey, string $status): array
    {
        if (!in_array($status, ['needs_review', 'mastered'], true)) {
            throw new ApiException('وضعیت مرور نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        if (!$this->hasProgressTable()) {
            throw new ApiException('جدول وضعیت مرور دفترچه هنوز ایجاد نشده است (migration 044).', 503, 'MIGRATION_REQUIRED');
        }

        $parsed = self::parseItemKey($itemKey);
        $entries = $this->loadMergedEntries($studentId, false);
        $found = false;
        foreach ($entries as $entry) {
            if ($entry['item_key'] === $itemKey) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            throw new ApiException('این سؤال در دفترچه اشتباهات شما یافت نشد.', 404, 'NOT_FOUND');
        }

        $this->upsertProgressRow(
            $studentId,
            $parsed['exam_session_id'],
            $parsed['lernito_question_id'],
            $parsed['unit_key'],
            $status
        );

        return [
            'item_key' => $itemKey,
            'status'   => $status,
        ];
    }

    public function upsertProgressRow(
        int $studentId,
        int $examSessionId,
        string $questionId,
        string $unitKey,
        string $status
    ): void {
        if (!$this->hasProgressTable()) {
            return;
        }
        $db = $this->db();
        $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $stmt = $db->prepare(
                "INSERT INTO student_notebook_progress
                    (student_id, exam_session_id, lernito_question_id, unit_key, status, updated_at)
                 VALUES
                    (:student_id, :exam_session_id, :question_id, :unit_key, :status, CURRENT_TIMESTAMP)
                 ON CONFLICT (student_id, exam_session_id, lernito_question_id, unit_key)
                 DO UPDATE SET status = excluded.status, updated_at = CURRENT_TIMESTAMP"
            );
        } else {
            $stmt = $db->prepare(
                "INSERT INTO student_notebook_progress
                    (student_id, exam_session_id, lernito_question_id, unit_key, status, updated_at)
                 VALUES
                    (:student_id, :exam_session_id, :question_id, :unit_key, :status, NOW())
                 ON DUPLICATE KEY UPDATE status = VALUES(status), updated_at = NOW()"
            );
        }
        $stmt->execute([
            ':student_id'      => $studentId,
            ':exam_session_id' => $examSessionId,
            ':question_id'     => $questionId,
            ':unit_key'        => $unitKey,
            ':status'          => $status,
        ]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function normalizeFilters(array $filters): array
    {
        $category = strtolower(trim((string) ($filters['category'] ?? 'all')));
        if (!in_array($category, self::VALID_CATEGORIES, true)) {
            $category = 'all';
        }
        $progress = strtolower(trim((string) ($filters['progress'] ?? 'all')));
        if (!in_array($progress, self::VALID_PROGRESS, true)) {
            $progress = 'all';
        }
        $lesson = trim((string) ($filters['lesson'] ?? ''));
        $tagId = isset($filters['tag_id']) && is_numeric($filters['tag_id']) && (int) $filters['tag_id'] > 0
            ? (int) $filters['tag_id']
            : null;
        $examSessionId = isset($filters['exam_session_id']) && is_numeric($filters['exam_session_id']) && (int) $filters['exam_session_id'] > 0
            ? (int) $filters['exam_session_id']
            : null;
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $dateFrom = '';
        }
        if ($dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $dateTo = '';
        }

        return [
            'category'        => $category,
            'progress'        => $progress,
            'lesson'          => $lesson,
            'tag_id'          => $tagId,
            'exam_session_id' => $examSessionId,
            'date_from'       => $dateFrom,
            'date_to'         => $dateTo,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function filterEntries(array $entries, array $filters): array
    {
        $category = $filters['category'];
        $progress = $filters['progress'];
        $lessonFilter = $filters['lesson'];
        $tagId = $filters['tag_id'];
        $examSessionId = $filters['exam_session_id'];
        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];

        $canonicalFilter = null;
        if ($lessonFilter !== '') {
            $canonicalFilter = $this->catalog->canonicalize($lessonFilter) ?? $lessonFilter;
        }

        return array_values(array_filter($entries, static function (array $entry) use (
            $category,
            $progress,
            $canonicalFilter,
            $tagId,
            $examSessionId,
            $dateFrom,
            $dateTo
        ): bool {
            if ($category === 'wrong' && $entry['outcome'] !== 'wrong') {
                return false;
            }
            if ($category === 'blank' && $entry['outcome'] !== 'blank') {
                return false;
            }
            if ($category === 'marked' && !$entry['is_marked']) {
                return false;
            }
            if ($progress !== 'all' && $entry['progress_status'] !== $progress) {
                return false;
            }
            if ($canonicalFilter !== null && ($entry['standard_lesson'] ?? 'سایر') !== $canonicalFilter) {
                return false;
            }
            if ($tagId !== null) {
                $hasTag = false;
                foreach ($entry['mark_tags'] as $tag) {
                    if ((int) $tag['id'] === $tagId) {
                        $hasTag = true;
                        break;
                    }
                }
                if (!$hasTag) {
                    return false;
                }
            }
            if ($examSessionId !== null && (int) $entry['exam_session_id'] !== $examSessionId) {
                return false;
            }
            if ($dateFrom !== '' && strcmp((string) $entry['exam_date'], $dateFrom) < 0) {
                return false;
            }
            if ($dateTo !== '' && strcmp((string) $entry['exam_date'], $dateTo) > 0) {
                return false;
            }
            return true;
        }));
    }

    /**
     * Load deduplicated wrong/blank/marked question units from finalized electronic sheets.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadMergedEntries(int $studentId, bool $withContent): array
    {
        $db = $this->db();

        $studentStmt = $db->prepare('SELECT id, name, grade, field FROM students WHERE id = :id LIMIT 1');
        $studentStmt->execute([':id' => $studentId]);
        $student = $studentStmt->fetch(PDO::FETCH_ASSOC);
        $studentField = is_array($student) && $student['field'] !== null ? (string) $student['field'] : null;

        $sheetStmt = $db->prepare(
            "SELECT es.id AS exam_session_id,
                    es.exam_date,
                    es.shelf_name_snapshot,
                    eas.grading_json
               FROM exam_sessions es
               INNER JOIN exam_answer_sheets eas
                  ON eas.exam_session_id = es.id
                 AND eas.student_id = es.student_id
                 AND eas.status = 'applied'
              WHERE es.student_id = :student_id
              ORDER BY es.exam_date DESC, es.id DESC"
        );
        $sheetStmt->execute([':student_id' => $studentId]);
        $sheets = $sheetStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($sheets === []) {
            return [];
        }

        $marksMap = $this->loadMarksMap($studentId);
        $progressMap = $this->loadProgressMap($studentId);

        $candidateUnits = [];
        $questionIds = [];

        foreach ($sheets as $sheet) {
            $sessionId = (int) $sheet['exam_session_id'];
            $grading = $this->decodeJsonArray($sheet['grading_json'] ?? null);
            $perQuestion = is_array($grading['per_question'] ?? null) ? $grading['per_question'] : [];

            foreach ($perQuestion as $graded) {
                if (!is_array($graded)) {
                    continue;
                }
                $outcome = (string) ($graded['outcome'] ?? '');
                if (!in_array($outcome, ['correct', 'wrong', 'blank'], true)) {
                    continue;
                }
                $questionId = trim((string) ($graded['question_id'] ?? ''));
                if ($questionId === '') {
                    continue;
                }
                $subPartIndex = array_key_exists('sub_part_index', $graded) && $graded['sub_part_index'] !== null
                    ? (int) $graded['sub_part_index']
                    : null;
                $unitKey = $subPartIndex !== null ? 'part:' . $subPartIndex : 'single';
                $itemKey = self::buildItemKey($sessionId, $questionId, $unitKey);
                $mark = $marksMap[$itemKey] ?? null;

                // Include wrong, blank, OR teacher-marked (even if student answered correctly)
                if ($outcome === 'correct' && $mark === null) {
                    continue;
                }

                $candidateUnits[$itemKey] = [
                    'item_key'            => $itemKey,
                    'exam_session_id'     => $sessionId,
                    'exam_date'           => (string) $sheet['exam_date'],
                    'shelf_name'          => (string) ($sheet['shelf_name_snapshot'] ?? ''),
                    'lernito_question_id' => $questionId,
                    'sub_part_index'      => $subPartIndex,
                    'unit_key'            => $unitKey,
                    'position'            => (int) ($graded['position'] ?? 0),
                    'parent_position'     => (int) ($graded['parent_position'] ?? 0),
                    'outcome'             => $outcome,
                    'graded'              => $graded,
                    'mark'                => $mark,
                    'progress_status'     => $progressMap[$itemKey] ?? 'needs_review',
                ];
                $questionIds[$questionId] = true;
            }
        }

        if ($candidateUnits === []) {
            return [];
        }

        $questionsById = $this->loadQuestionRows(array_keys($questionIds));
        $entries = [];

        foreach ($candidateUnits as $unit) {
            $qRow = $questionsById[$unit['lernito_question_id']] ?? null;
            $partLesson = null;
            if (is_array($qRow) && $unit['sub_part_index'] !== null) {
                $partLesson = $qRow['part_lessons'][$unit['sub_part_index']] ?? null;
            }
            $primaryLesson = is_array($qRow) ? ($qRow['primary_lesson'] ?? null) : null;
            $lessonInfo = $this->catalog->resolveQuestionLesson(
                $unit['graded'],
                $partLesson !== null ? (string) $partLesson : null,
                $primaryLesson !== null ? (string) $primaryLesson : null,
                $studentField
            );
            $standardLesson = $lessonInfo['canonical_lesson']
                ?? ($unit['mark']['standard_lesson_snapshot'] ?? null)
                ?? (trim((string) ($unit['graded']['lesson'] ?? '')) !== '' ? trim((string) $unit['graded']['lesson']) : 'سایر');

            $mark = $unit['mark'];
            $entry = [
                'item_key'            => $unit['item_key'],
                'exam_session_id'     => $unit['exam_session_id'],
                'exam_date'           => $unit['exam_date'],
                'shelf_name'          => $unit['shelf_name'],
                'lernito_question_id' => $unit['lernito_question_id'],
                'sub_part_index'      => $unit['sub_part_index'],
                'unit_key'            => $unit['unit_key'],
                'position'            => $unit['position'],
                'parent_position'     => $unit['parent_position'],
                'outcome'             => $unit['outcome'],
                'standard_lesson'     => (string) $standardLesson,
                'chapter'             => isset($unit['graded']['chapter']) && $unit['graded']['chapter'] !== null
                    ? (string) $unit['graded']['chapter']
                    : null,
                'is_marked'           => $mark !== null,
                'instructor_name'     => $mark['instructor_name'] ?? null,
                'mark_tags'           => $mark['tags'] ?? [],
                'progress_status'     => $unit['progress_status'],
            ];

            if ($withContent) {
                $content = $this->resolveUnitContent($qRow, $unit['sub_part_index']);
                $graded = $unit['graded'];
                $studentChoice = array_key_exists('choice', $graded) && $graded['choice'] !== null
                    ? (int) $graded['choice']
                    : null;
                $correctChoice = array_key_exists('correct', $graded) && $graded['correct'] !== null
                    ? (int) $graded['correct']
                    : $content['correct_choice'];

                $entry['parent_question_html'] = $content['parent_question_html'];
                $entry['question_html'] = $content['question_html'];
                $entry['choices'] = $content['choices'];
                $entry['student_choice'] = $studentChoice;
                $entry['correct_choice'] = $correctChoice;
                $entry['answer_html'] = $content['answer_html'];
                $entry['content_available'] = $content['available'];
            }

            $entries[] = $entry;
        }

        usort($entries, static function (array $a, array $b): int {
            return strcmp($b['exam_date'], $a['exam_date'])
                ?: ($b['exam_session_id'] <=> $a['exam_session_id'])
                ?: ($a['position'] <=> $b['position']);
        });

        return $entries;
    }

    /**
     * @param array<int, string> $questionIds
     * @return array<string, array<string, mixed>>
     */
    private function loadQuestionRows(array $questionIds): array
    {
        if ($questionIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($questionIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT id, lernito_id, question_type, question_html, choices_json, sub_questions_json,
                    topics_json, primary_lesson, answer_html, answer_key_json
               FROM lernito_questions
              WHERE lernito_id IN ({$ph})"
        );
        $stmt->execute($questionIds);

        $map = [];
        $numericIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lid = (string) $row['lernito_id'];
            $row['part_lessons'] = [];
            $map[$lid] = $row;
            if (isset($row['id'])) {
                $numericIds[(int) $row['id']] = $lid;
            }
        }

        if ($numericIds !== []) {
            try {
                $nph = implode(',', array_fill(0, count($numericIds), '?'));
                $pStmt = $this->db()->prepare(
                    "SELECT question_id, part_index, lesson
                       FROM lernito_question_parts
                      WHERE question_id IN ({$nph})"
                );
                $pStmt->execute(array_keys($numericIds));
                foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $part) {
                    $lid = $numericIds[(int) $part['question_id']] ?? null;
                    if ($lid !== null && isset($map[$lid])) {
                        $map[$lid]['part_lessons'][(int) $part['part_index']] = $part['lesson'] !== null
                            ? (string) $part['lesson']
                            : null;
                    }
                }
            } catch (\Throwable) {
                // Optional table in minimal test schemas
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{parent_question_html: string, question_html: string, choices: array<int, string>, answer_html: string, correct_choice: ?int, available: bool}
     */
    private function resolveUnitContent(?array $row, ?int $subPartIndex): array
    {
        if (!is_array($row)) {
            return [
                'parent_question_html' => '',
                'question_html'        => '',
                'choices'              => [],
                'answer_html'          => '',
                'correct_choice'       => null,
                'available'            => false,
            ];
        }

        $answerKey = $this->decodeJsonArray($row['answer_key_json'] ?? null);
        if ($subPartIndex !== null) {
            $subs = $this->decodeJsonArray($row['sub_questions_json'] ?? null);
            $sub = is_array($subs[$subPartIndex] ?? null) ? $subs[$subPartIndex] : null;
            if ($sub === null) {
                return [
                    'parent_question_html' => '',
                    'question_html'        => '',
                    'choices'              => [],
                    'answer_html'          => '',
                    'correct_choice'       => null,
                    'available'            => false,
                ];
            }

            $ansSubs = is_array($answerKey['sub_questions'] ?? null) ? $answerKey['sub_questions'] : [];
            $ansSub = is_array($ansSubs[$subPartIndex] ?? null) ? $ansSubs[$subPartIndex] : [];
            $choices = is_array($sub['choices'] ?? null) ? $sub['choices'] : [];
            $rawAnswer = isset($ansSub['answer_html']) && is_string($ansSub['answer_html'])
                ? $ansSub['answer_html']
                : (string) ($sub['answer'] ?? $sub['answer_html'] ?? '');
            $correctChoice = array_key_exists('answer', $ansSub) && is_int($ansSub['answer'])
                ? $ansSub['answer']
                : null;

            return [
                'parent_question_html' => QuestionHtmlSanitizer::sanitizeHtml((string) ($row['question_html'] ?? '')),
                'question_html'        => QuestionHtmlSanitizer::sanitizeHtml((string) ($sub['question'] ?? $sub['body'] ?? '')),
                'choices'              => array_values(array_map(static fn ($c): string => QuestionHtmlSanitizer::sanitizeHtml(is_string($c) ? $c : ''), $choices)),
                'answer_html'          => QuestionHtmlSanitizer::sanitizeHtml($rawAnswer),
                'correct_choice'       => $correctChoice,
                'available'            => true,
            ];
        }

        $choices = $this->decodeJsonArray($row['choices_json'] ?? null);
        $correctChoice = array_key_exists('answer', $answerKey) && is_int($answerKey['answer'])
            ? $answerKey['answer']
            : null;

        return [
            'parent_question_html' => '',
            'question_html'        => QuestionHtmlSanitizer::sanitizeHtml((string) ($row['question_html'] ?? '')),
            'choices'              => array_values(array_map(static fn ($c): string => QuestionHtmlSanitizer::sanitizeHtml(is_string($c) ? $c : ''), $choices)),
            'answer_html'          => QuestionHtmlSanitizer::sanitizeHtml((string) ($row['answer_html'] ?? '')),
            'correct_choice'       => $correctChoice,
            'available'            => true,
        ];
    }

    /**
     * @return array<string, array{instructor_name: ?string, standard_lesson_snapshot: ?string, tags: array<int, array{id: int, slug: string, label: string}>}>
     */
    private function loadMarksMap(int $studentId): array
    {
        if (!$this->hasMarksTable()) {
            return [];
        }
        $db = $this->db();
        $stmt = $db->prepare(
            'SELECT m.id, m.exam_session_id, m.lernito_question_id, m.unit_key,
                    m.standard_lesson_snapshot, i.name AS instructor_name
               FROM teacher_question_marks m
               LEFT JOIN instructors i ON i.id = m.instructor_id
              WHERE m.student_id = :student_id'
        );
        $stmt->execute([':student_id' => $studentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $markIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $tagsByMark = [];
        try {
            $ph = implode(',', array_fill(0, count($markIds), '?'));
            $tStmt = $db->prepare(
                "SELECT mt.mark_id, t.id, t.slug, t.label
                   FROM teacher_question_mark_tags mt
                   INNER JOIN question_mark_tags t ON t.id = mt.tag_id
                  WHERE mt.mark_id IN ({$ph})
                  ORDER BY t.sort_order ASC, t.id ASC"
            );
            $tStmt->execute($markIds);
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $tRow) {
                $tagsByMark[(int) $tRow['mark_id']][] = [
                    'id'    => (int) $tRow['id'],
                    'slug'  => (string) $tRow['slug'],
                    'label' => (string) $tRow['label'],
                ];
            }
        } catch (\Throwable) {
            // Leave tags empty if join table absent
        }

        $map = [];
        foreach ($rows as $row) {
            $key = self::buildItemKey(
                (int) $row['exam_session_id'],
                (string) $row['lernito_question_id'],
                (string) $row['unit_key']
            );
            $map[$key] = [
                'instructor_name'          => isset($row['instructor_name']) && $row['instructor_name'] !== null
                    ? (string) $row['instructor_name']
                    : null,
                'standard_lesson_snapshot' => isset($row['standard_lesson_snapshot']) && $row['standard_lesson_snapshot'] !== null
                    ? (string) $row['standard_lesson_snapshot']
                    : null,
                'tags'                     => $tagsByMark[(int) $row['id']] ?? [],
            ];
        }

        return $map;
    }

    /**
     * @return array<string, string>
     */
    private function loadProgressMap(int $studentId): array
    {
        if (!$this->hasProgressTable()) {
            return [];
        }
        $stmt = $this->db()->prepare(
            'SELECT exam_session_id, lernito_question_id, unit_key, status
               FROM student_notebook_progress
              WHERE student_id = :student_id'
        );
        $stmt->execute([':student_id' => $studentId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = self::buildItemKey(
                (int) $row['exam_session_id'],
                (string) $row['lernito_question_id'],
                (string) $row['unit_key']
            );
            $map[$key] = (string) $row['status'];
        }
        return $map;
    }

    private function hasProgressTable(): bool
    {
        if ($this->hasProgressTableCache !== null) {
            return $this->hasProgressTableCache;
        }
        return $this->hasProgressTableCache = $this->tableExists('student_notebook_progress');
    }

    private function hasMarksTable(): bool
    {
        if ($this->hasMarksTableCache !== null) {
            return $this->hasMarksTableCache;
        }
        return $this->hasMarksTableCache = $this->tableExists('teacher_question_marks');
    }

    private function tableExists(string $table): bool
    {
        try {
            $driver = strtolower((string) $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $stmt = $this->db()->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1");
                $stmt->execute([$table]);
                return $stmt->fetchColumn() !== false;
            }
            $stmt = $this->db()->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([$table]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonArray(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
