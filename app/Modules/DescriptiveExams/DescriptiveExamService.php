<?php

declare(strict_types=1);

namespace App\Modules\DescriptiveExams;

use App\Core\ApiException;

final class DescriptiveExamService
{
    private DescriptiveExamScore $repo;

    public function __construct(?DescriptiveExamScore $repo = null)
    {
        $this->repo = $repo ?? new DescriptiveExamScore();
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, pagination: array<string, int>}
     */
    public function list(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($query['per_page'] ?? 25)));

        $filters = $this->extractFilters($query);
        $result = $this->repo->list($filters, $page, $perPage);
        $total = $result['total'];
        $totalPages = max(1, (int) ceil($total / $perPage));

        return [
            'items' => $result['items'],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{scores: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function listForStudent(int $studentId, array $query = []): array
    {
        $filters = $this->extractFilters($query);
        unset($filters['student_id'], $filters['search']);
        $scores = $this->repo->listForStudent($studentId, $filters);

        $firstCount = 0;
        $secondCount = 0;
        $sum20 = 0.0;
        $valid20 = 0;

        foreach ($scores as $item) {
            if ($item['term'] === 'second') {
                $secondCount++;
            } else {
                $firstCount++;
            }
            if ($item['normalized_score_20'] !== null) {
                $sum20 += (float) $item['normalized_score_20'];
                $valid20++;
            }
        }

        return [
            'scores' => $scores,
            'summary' => [
                'total_count' => count($scores),
                'first_term_count' => $firstCount,
                'second_term_count' => $secondCount,
                'avg_normalized_20' => $valid20 > 0 ? round($sum20 / $valid20, 2) : null,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public function listSubjects(): array
    {
        return $this->repo->listDistinctSubjects();
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function create(array $body, ?int $createdByUserId): array
    {
        $studentId = (int) ($body['student_id'] ?? 0);
        if ($studentId <= 0 || !$this->repo->studentExists($studentId)) {
            throw new ApiException('دانش‌آموز معتبر انتخاب نشده است.', 422, 'VALIDATION_ERROR');
        }

        $subject = $this->validateSubject($body['subject'] ?? null);
        $term = $this->validateTerm($body['term'] ?? null);
        $maxScore = $this->validateMaxScore($body['max_score'] ?? 20);
        $score = $this->validateScore($body['score'] ?? null, $maxScore);
        $examDate = $this->validateDate($body['exam_date'] ?? null);
        $note = $this->validateNote($body['note'] ?? null);

        $id = $this->repo->create([
            'student_id' => $studentId,
            'subject' => $subject,
            'term' => $term,
            'score' => $score,
            'max_score' => $maxScore,
            'exam_date' => $examDate,
            'note' => $note,
            'created_by_user_id' => $createdByUserId,
        ]);

        return $this->repo->findById($id) ?? ['id' => $id];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{created_count:int, items:list<array<string, mixed>>}
     */
    public function createBulk(array $body, ?int $createdByUserId): array
    {
        $subject = $this->validateSubject($body['subject'] ?? null);
        $term = $this->validateTerm($body['term'] ?? null);
        $maxScore = $this->validateMaxScore($body['max_score'] ?? 20);
        $examDate = $this->validateDate($body['exam_date'] ?? null);
        $defaultNote = $this->validateNote($body['note'] ?? null);

        $entries = $body['entries'] ?? null;
        if (!is_array($entries) || $entries === []) {
            throw new ApiException('حداقل یک دانش‌آموز و نمره باید وارد شود.', 422, 'VALIDATION_ERROR');
        }

        $parsed = [];
        $studentIds = [];
        foreach ($entries as $idx => $entry) {
            if (!is_array($entry)) {
                throw new ApiException('فرمت ردیف ' . ($idx + 1) . ' نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $studentId = (int) ($entry['student_id'] ?? 0);
            if ($studentId <= 0) {
                throw new ApiException('دانش‌آموز در ردیف ' . ($idx + 1) . ' نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $score = $this->validateScore($entry['score'] ?? null, $maxScore, $idx + 1);
            $rowNote = array_key_exists('note', $entry) && trim((string) ($entry['note'] ?? '')) !== ''
                ? $this->validateNote($entry['note'])
                : $defaultNote;

            $studentIds[] = $studentId;
            $parsed[] = [
                'student_id' => $studentId,
                'subject' => $subject,
                'term' => $term,
                'score' => $score,
                'max_score' => $maxScore,
                'exam_date' => $examDate,
                'note' => $rowNote,
                'created_by_user_id' => $createdByUserId,
            ];
        }

        $uniqueIds = array_values(array_unique($studentIds));
        $existingIds = $this->repo->existingStudentIds($uniqueIds);
        if (count($existingIds) !== count($uniqueIds)) {
            throw new ApiException('یک یا چند دانش‌آموز انتخاب‌شده یافت نشد.', 422, 'VALIDATION_ERROR');
        }

        $ids = $this->repo->createBulk($parsed);
        $items = [];
        foreach ($ids as $id) {
            $row = $this->repo->findById($id);
            if ($row !== null) {
                $items[] = $row;
            }
        }

        return [
            'created_count' => count($ids),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function update(int $id, array $body): array
    {
        $existing = $this->repo->findById($id);
        if ($existing === null) {
            throw new ApiException('نمره مورد نظر یافت نشد.', 404, 'NOT_FOUND');
        }

        $fields = [];
        if (array_key_exists('subject', $body)) {
            $fields['subject'] = $this->validateSubject($body['subject']);
        }
        if (array_key_exists('term', $body)) {
            $fields['term'] = $this->validateTerm($body['term']);
        }
        $effectiveMax = $existing['max_score'];
        if (array_key_exists('max_score', $body)) {
            $effectiveMax = $this->validateMaxScore($body['max_score']);
            $fields['max_score'] = $effectiveMax;
        }
        if (array_key_exists('score', $body)) {
            $fields['score'] = $this->validateScore($body['score'], $effectiveMax);
        } elseif (isset($fields['max_score']) && (float) $existing['score'] > $effectiveMax) {
            throw new ApiException('نمره ثبت‌شده از بارم جدید بیشتر است.', 422, 'VALIDATION_ERROR');
        }
        if (array_key_exists('exam_date', $body)) {
            $fields['exam_date'] = $this->validateDate($body['exam_date']);
        }
        if (array_key_exists('note', $body)) {
            $fields['note'] = $this->validateNote($body['note']);
        }

        if ($fields !== []) {
            $this->repo->update($id, $fields);
        }

        return $this->repo->findById($id) ?? $existing;
    }

    public function delete(int $id): void
    {
        if (!$this->repo->delete($id)) {
            throw new ApiException('نمره مورد نظر یافت نشد.', 404, 'NOT_FOUND');
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function extractFilters(array $query): array
    {
        $filters = [];
        if (isset($query['student_id']) && (int) $query['student_id'] > 0) {
            $filters['student_id'] = (int) $query['student_id'];
        }
        if (isset($query['subject']) && trim((string) $query['subject']) !== '') {
            $filters['subject'] = trim((string) $query['subject']);
        }
        if (isset($query['term']) && in_array((string) $query['term'], DescriptiveExamScore::VALID_TERMS, true)) {
            $filters['term'] = (string) $query['term'];
        }
        if (isset($query['exam_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $query['exam_date'])) {
            $filters['exam_date'] = (string) $query['exam_date'];
        }
        if (isset($query['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $query['date_from'])) {
            $filters['date_from'] = (string) $query['date_from'];
        }
        if (isset($query['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $query['date_to'])) {
            $filters['date_to'] = (string) $query['date_to'];
        }
        if (isset($query['search']) && trim((string) $query['search']) !== '') {
            $filters['search'] = trim((string) $query['search']);
        }
        return $filters;
    }

    private function validateSubject(mixed $raw): string
    {
        $subject = trim((string) ($raw ?? ''));
        if ($subject === '') {
            throw new ApiException('نام درس الزامی است.', 422, 'VALIDATION_ERROR');
        }
        if (mb_strlen($subject, 'UTF-8') > 128) {
            throw new ApiException('نام درس نباید بیشتر از ۱۲۸ کاراکتر باشد.', 422, 'VALIDATION_ERROR');
        }
        return $subject;
    }

    private function validateTerm(mixed $raw): string
    {
        $term = trim((string) ($raw ?? ''));
        if (!in_array($term, DescriptiveExamScore::VALID_TERMS, true)) {
            throw new ApiException('نوبت باید «نوبت اول» یا «نوبت دوم» باشد.', 422, 'VALIDATION_ERROR');
        }
        return $term;
    }

    private function validateMaxScore(mixed $raw): float
    {
        if (!is_numeric($raw)) {
            throw new ApiException('بارم آزمون باید عدد باشد.', 422, 'VALIDATION_ERROR');
        }
        $val = round((float) $raw, 2);
        if ($val <= 0 || $val > 1000) {
            throw new ApiException('بارم آزمون باید بین ۰.۰۱ تا ۱۰۰۰ باشد.', 422, 'VALIDATION_ERROR');
        }
        return $val;
    }

    private function validateScore(mixed $raw, float $maxScore, ?int $rowNumber = null): float
    {
        $prefix = $rowNumber !== null ? "ردیف {$rowNumber}: " : '';
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            throw new ApiException($prefix . 'نمره باید عدد معتبر باشد.', 422, 'VALIDATION_ERROR');
        }
        $val = round((float) $raw, 2);
        if ($val < 0 || $val > $maxScore) {
            throw new ApiException($prefix . "نمره باید بین ۰ تا {$maxScore} باشد.", 422, 'VALIDATION_ERROR');
        }
        return $val;
    }

    private function validateDate(mixed $raw): string
    {
        $date = trim((string) ($raw ?? ''));
        if ($date === '') {
            return date('Y-m-d');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new ApiException('تاریخ آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        if (!checkdate($m, $d, $y)) {
            throw new ApiException('تاریخ آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        return $date;
    }

    private function validateNote(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $note = trim((string) $raw);
        if ($note === '') {
            return null;
        }
        if (mb_strlen($note, 'UTF-8') > 500) {
            throw new ApiException('توضیح نباید بیشتر از ۵۰۰ کاراکتر باشد.', 422, 'VALIDATION_ERROR');
        }
        return $note;
    }
}
