<?php

declare(strict_types=1);

namespace App\Modules\Notebook;

use App\Core\ApiException;
use App\Core\EnvValidator;
use App\Modules\Bot\IranDay;
use PDO;

/**
 * Self-quiz engine backed by the student's mistake notebook:
 * - Creates a snapshotted practice quiz without leaking correct answers.
 * - Grades strictly server-side using Konkur negative marking:
 *     ((correct * 3 - wrong) / (total * 3)) * 100
 * - Issues hashed, expiring public share links (/q/{token}) matching exam_result_links.
 */
final class StudentNotebookQuizService
{
    public const MAX_QUIZ_QUESTIONS = 50;
    public const SHARE_TTL_DAYS = 14;

    private StudentNotebookService $notebook;

    public function __construct(?StudentNotebookService $notebook = null)
    {
        $this->notebook = $notebook ?? new StudentNotebookService();
    }

    public static function calculateKonkurPercentage(int $correct, int $wrong, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }
        $raw = (($correct * 3) - $wrong) / ($total * 3) * 100;
        return round($raw, 1);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function createQuiz(int $studentId, array $options = []): array
    {
        $db = $this->notebook->db();
        $normalizedFilters = $this->notebook->normalizeFilters($options);
        $entries = $this->notebook->getFilteredEntries($studentId, $normalizedFilters);

        // Keep only multiple-choice questions that have choices available for interactive testing
        $quizEligible = array_values(array_filter(
            $entries,
            static fn (array $e): bool => !empty($e['content_available']) && is_array($e['choices']) && count($e['choices']) >= 2
        ));

        if ($quizEligible === []) {
            throw new ApiException(
                'سؤال چهارگزینه‌ای قابل آزمون با فیلتر انتخاب‌شده یافت نشد.',
                422,
                'VALIDATION_ERROR'
            );
        }

        $shuffle = !isset($options['shuffle']) || !empty($options['shuffle']);
        if ($shuffle) {
            shuffle($quizEligible);
        }

        $requestedLimit = isset($options['limit']) && is_numeric($options['limit']) ? (int) $options['limit'] : 10;
        $limit = max(1, min(self::MAX_QUIZ_QUESTIONS, $requestedLimit));
        $selected = array_slice($quizEligible, 0, $limit);

        $snapshotItems = [];
        $publicQuestions = [];
        foreach ($selected as $idx => $item) {
            $snapshotItems[] = [
                'order'               => $idx + 1,
                'item_key'            => $item['item_key'],
                'exam_session_id'     => $item['exam_session_id'],
                'exam_date'           => $item['exam_date'],
                'shelf_name'          => $item['shelf_name'],
                'lernito_question_id' => $item['lernito_question_id'],
                'sub_part_index'      => $item['sub_part_index'],
                'unit_key'            => $item['unit_key'],
                'standard_lesson'     => $item['standard_lesson'],
                'chapter'             => $item['chapter'],
                'original_outcome'    => $item['outcome'],
                'is_marked'           => $item['is_marked'],
                'instructor_name'     => $item['instructor_name'],
                'mark_tags'           => $item['mark_tags'],
                'correct_choice'      => $item['correct_choice'],
            ];

            $publicQuestions[] = [
                'order'                => $idx + 1,
                'item_key'             => $item['item_key'],
                'standard_lesson'      => $item['standard_lesson'],
                'chapter'              => $item['chapter'],
                'exam_date'            => $item['exam_date'],
                'is_marked'            => $item['is_marked'],
                'instructor_name'      => $item['instructor_name'],
                'mark_tags'            => $item['mark_tags'],
                'parent_question_html' => $item['parent_question_html'],
                'question_html'        => $item['question_html'],
                'choices'              => $item['choices'],
            ];
        }

        $title = $this->buildQuizTitle($normalizedFilters, count($selected));
        $now = IranDay::nowUtc();

        $stmt = $db->prepare(
            "INSERT INTO student_notebook_quizzes
                (student_id, title, filters_json, items_json, status, total_questions, started_at, created_at)
             VALUES
                (:student_id, :title, :filters_json, :items_json, 'in_progress', :total_questions, :started_at, :created_at)"
        );
        $stmt->execute([
            ':student_id'      => $studentId,
            ':title'           => $title,
            ':filters_json'    => json_encode($normalizedFilters, JSON_UNESCAPED_UNICODE),
            ':items_json'      => json_encode($snapshotItems, JSON_UNESCAPED_UNICODE),
            ':total_questions' => count($snapshotItems),
            ':started_at'      => $now,
            ':created_at'      => $now,
        ]);
        $quizId = (int) $db->lastInsertId();

        return [
            'id'              => $quizId,
            'title'           => $title,
            'status'          => 'in_progress',
            'total_questions' => count($snapshotItems),
            'started_at'      => $now,
            'questions'       => $publicQuestions,
        ];
    }

    /**
     * @param array<string, mixed> $answersMap keyed by item_key => 0-based choice int | null
     * @return array<string, mixed>
     */
    public function submitQuiz(int $studentId, int $quizId, array $answersMap, ?int $durationSeconds = null): array
    {
        $row = $this->requireQuizRow($studentId, $quizId);
        if ((string) $row['status'] === 'completed') {
            return $this->getQuizDetail($studentId, $quizId);
        }

        $items = $this->decodeJsonArray($row['items_json'] ?? null);
        $total = count($items);
        $correct = 0;
        $wrong = 0;
        $blank = 0;
        $recovered = 0;
        $previousIssues = 0;
        $subjectBuckets = [];
        $sanitizedAnswers = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = (string) ($item['item_key'] ?? '');
            $correctChoice = array_key_exists('correct_choice', $item) && $item['correct_choice'] !== null
                ? (int) $item['correct_choice']
                : null;
            $rawChoice = $answersMap[$key] ?? null;
            $selected = ($rawChoice !== null && $rawChoice !== '' && is_numeric($rawChoice))
                ? (int) $rawChoice
                : null;
            if ($selected !== null && ($selected < 0 || $selected > 10)) {
                $selected = null;
            }
            $sanitizedAnswers[$key] = $selected;

            $prevOutcome = (string) ($item['original_outcome'] ?? '');
            $wasIssue = in_array($prevOutcome, ['wrong', 'blank'], true);
            if ($wasIssue) {
                $previousIssues++;
            }

            if ($selected === null) {
                $outcome = 'blank';
                $blank++;
            } elseif ($correctChoice !== null && $selected === $correctChoice) {
                $outcome = 'correct';
                $correct++;
                if ($wasIssue) {
                    $recovered++;
                }
            } else {
                $outcome = 'wrong';
                $wrong++;
            }

            $lesson = (string) ($item['standard_lesson'] ?? 'سایر');
            if (!isset($subjectBuckets[$lesson])) {
                $subjectBuckets[$lesson] = [
                    'lesson'  => $lesson,
                    'total'   => 0,
                    'correct' => 0,
                    'wrong'   => 0,
                    'blank'   => 0,
                ];
            }
            $subjectBuckets[$lesson]['total']++;
            $subjectBuckets[$lesson][$outcome]++;
        }

        $subjectStats = [];
        foreach ($subjectBuckets as $bucket) {
            $bucket['percentage'] = self::calculateKonkurPercentage(
                $bucket['correct'],
                $bucket['wrong'],
                $bucket['total']
            );
            $subjectStats[] = $bucket;
        }
        usort($subjectStats, static fn (array $a, array $b): int => $b['percentage'] <=> $a['percentage']);

        $percentage = self::calculateKonkurPercentage($correct, $wrong, $total);
        $now = IranDay::nowUtc();
        $resolvedDuration = $durationSeconds !== null && $durationSeconds >= 0
            ? min(86400, $durationSeconds)
            : max(0, (int) (strtotime($now . ' UTC') - strtotime((string) $row['started_at'] . ' UTC')));

        $upd = $this->notebook->db()->prepare(
            "UPDATE student_notebook_quizzes
                SET answers_json = :answers_json,
                    subject_stats_json = :subject_stats_json,
                    status = 'completed',
                    correct_count = :correct_count,
                    wrong_count = :wrong_count,
                    blank_count = :blank_count,
                    recovered_count = :recovered_count,
                    previous_issue_count = :previous_issue_count,
                    percentage = :percentage,
                    duration_seconds = :duration_seconds,
                    completed_at = :completed_at
              WHERE id = :id AND student_id = :student_id"
        );
        $upd->execute([
            ':answers_json'         => json_encode($sanitizedAnswers, JSON_UNESCAPED_UNICODE),
            ':subject_stats_json'   => json_encode($subjectStats, JSON_UNESCAPED_UNICODE),
            ':correct_count'        => $correct,
            ':wrong_count'          => $wrong,
            ':blank_count'          => $blank,
            ':recovered_count'      => $recovered,
            ':previous_issue_count' => $previousIssues,
            ':percentage'           => $percentage,
            ':duration_seconds'     => $resolvedDuration,
            ':completed_at'         => $now,
            ':id'                   => $quizId,
            ':student_id'           => $studentId,
        ]);

        return $this->getQuizDetail($studentId, $quizId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getQuizDetail(int $studentId, int $quizId): array
    {
        $row = $this->requireQuizRow($studentId, $quizId);
        $items = $this->decodeJsonArray($row['items_json'] ?? null);
        $answers = $this->decodeJsonArray($row['answers_json'] ?? null);
        $subjectStats = $this->decodeJsonArray($row['subject_stats_json'] ?? null);
        $isCompleted = (string) $row['status'] === 'completed';

        $studentStmt = $this->notebook->db()->prepare('SELECT name, grade, field FROM students WHERE id = :id LIMIT 1');
        $studentStmt->execute([':id' => $studentId]);
        $student = $studentStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $contentByKey = [];
        foreach ($this->notebook->loadMergedEntries($studentId, true) as $entry) {
            $contentByKey[$entry['item_key']] = $entry;
        }

        $questions = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = (string) ($item['item_key'] ?? '');
            $content = $contentByKey[$key] ?? null;
            $selected = array_key_exists($key, $answers) && $answers[$key] !== null ? (int) $answers[$key] : null;
            $correctChoice = array_key_exists('correct_choice', $item) && $item['correct_choice'] !== null
                ? (int) $item['correct_choice']
                : null;

            $q = [
                'order'                => (int) ($item['order'] ?? 0),
                'item_key'             => $key,
                'standard_lesson'      => (string) ($item['standard_lesson'] ?? 'سایر'),
                'chapter'              => $item['chapter'] ?? null,
                'exam_date'            => (string) ($item['exam_date'] ?? ''),
                'original_outcome'     => (string) ($item['original_outcome'] ?? ''),
                'is_marked'            => !empty($item['is_marked']),
                'instructor_name'      => $item['instructor_name'] ?? null,
                'mark_tags'            => is_array($item['mark_tags'] ?? null) ? $item['mark_tags'] : [],
                'parent_question_html' => $content['parent_question_html'] ?? '',
                'question_html'        => $content['question_html'] ?? '',
                'choices'              => $content['choices'] ?? [],
                'selected_choice'      => $selected,
            ];

            if ($isCompleted) {
                $q['correct_choice'] = $correctChoice;
                $q['answer_html'] = $content['answer_html'] ?? '';
                $q['outcome'] = $selected === null
                    ? 'blank'
                    : ($correctChoice !== null && $selected === $correctChoice ? 'correct' : 'wrong');
            }

            $questions[] = $q;
        }

        return [
            'id'                   => (int) $row['id'],
            'title'                => (string) $row['title'],
            'status'               => (string) $row['status'],
            'student'              => $student ? [
                'name'  => (string) $student['name'],
                'grade' => $student['grade'] !== null ? (int) $student['grade'] : null,
                'field' => $student['field'] !== null ? (string) $student['field'] : null,
            ] : null,
            'total_questions'      => (int) $row['total_questions'],
            'correct_count'        => (int) $row['correct_count'],
            'wrong_count'          => (int) $row['wrong_count'],
            'blank_count'          => (int) $row['blank_count'],
            'recovered_count'      => (int) $row['recovered_count'],
            'previous_issue_count' => (int) $row['previous_issue_count'],
            'percentage'           => $row['percentage'] !== null ? (float) $row['percentage'] : null,
            'duration_seconds'     => $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
            'subject_stats'        => array_values($subjectStats),
            'started_at'           => (string) $row['started_at'],
            'completed_at'         => $row['completed_at'] !== null ? (string) $row['completed_at'] : null,
            'active_share_link'    => $this->findActiveShareLinkMeta($quizId, $studentId),
            'questions'            => $questions,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listQuizzes(int $studentId): array
    {
        $stmt = $this->notebook->db()->prepare(
            'SELECT id, title, status, total_questions, correct_count, wrong_count, blank_count,
                    recovered_count, previous_issue_count, percentage, duration_seconds,
                    started_at, completed_at
               FROM student_notebook_quizzes
              WHERE student_id = :student_id
              ORDER BY id DESC
              LIMIT 30'
        );
        $stmt->execute([':student_id' => $studentId]);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'id'                   => (int) $row['id'],
                'title'                => (string) $row['title'],
                'status'               => (string) $row['status'],
                'total_questions'      => (int) $row['total_questions'],
                'correct_count'        => (int) $row['correct_count'],
                'wrong_count'          => (int) $row['wrong_count'],
                'blank_count'          => (int) $row['blank_count'],
                'recovered_count'      => (int) $row['recovered_count'],
                'previous_issue_count' => (int) $row['previous_issue_count'],
                'percentage'           => $row['percentage'] !== null ? (float) $row['percentage'] : null,
                'duration_seconds'     => $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
                'started_at'           => (string) $row['started_at'],
                'completed_at'         => $row['completed_at'] !== null ? (string) $row['completed_at'] : null,
            ];
        }
        return $items;
    }

    /**
     * Mark all correctly answered questions in a completed quiz as `mastered`.
     *
     * @return array{marked_count: int}
     */
    public function markCorrectAsMastered(int $studentId, int $quizId): array
    {
        $row = $this->requireQuizRow($studentId, $quizId);
        if ((string) $row['status'] !== 'completed') {
            throw new ApiException('ابتدا آزمون را به پایان برسانید.', 422, 'VALIDATION_ERROR');
        }

        $items = $this->decodeJsonArray($row['items_json'] ?? null);
        $answers = $this->decodeJsonArray($row['answers_json'] ?? null);
        $count = 0;

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = (string) ($item['item_key'] ?? '');
            $correctChoice = array_key_exists('correct_choice', $item) && $item['correct_choice'] !== null
                ? (int) $item['correct_choice']
                : null;
            $selected = array_key_exists($key, $answers) && $answers[$key] !== null ? (int) $answers[$key] : null;
            if ($selected !== null && $correctChoice !== null && $selected === $correctChoice) {
                $this->notebook->upsertProgressRow(
                    $studentId,
                    (int) $item['exam_session_id'],
                    (string) $item['lernito_question_id'],
                    (string) $item['unit_key'],
                    'mastered'
                );
                $count++;
            }
        }

        return ['marked_count' => $count];
    }

    /**
     * Create a public expiring share link (/q/{token}) matching exam_result_links.
     *
     * @return array<string, mixed>
     */
    public function createShareLink(int $studentId, int $quizId): array
    {
        $row = $this->requireQuizRow($studentId, $quizId);
        if ((string) $row['status'] !== 'completed') {
            throw new ApiException('فقط برای آزمون‌های تمام‌شده می‌توان لینک اشتراک‌گذاری ساخت.', 422, 'VALIDATION_ERROR');
        }

        $rawToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::SHARE_TTL_DAYS * 86400);
        $now = IranDay::nowUtc();

        $ins = $this->notebook->db()->prepare(
            'INSERT INTO student_notebook_quiz_links
                (token_hash, quiz_id, student_id, expires_at, created_at)
             VALUES
                (:token_hash, :quiz_id, :student_id, :expires_at, :created_at)'
        );
        $ins->execute([
            ':token_hash' => $tokenHash,
            ':quiz_id'    => $quizId,
            ':student_id' => $studentId,
            ':expires_at' => $expiresAt,
            ':created_at' => $now,
        ]);

        $baseUrl = rtrim(EnvValidator::requirePublicSiteUrl(), '/');
        $publicPath = '/q/' . $rawToken;
        $shareUrl = $baseUrl !== '' ? $baseUrl . $publicPath : $publicPath;

        return [
            'id'         => (int) $this->notebook->db()->lastInsertId(),
            'token'      => $rawToken,
            'share_path' => $publicPath,
            'share_url'  => $shareUrl,
            'url'        => $shareUrl,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @return array{revoked: bool}
     */
    public function revokeShareLinks(int $studentId, int $quizId): array
    {
        $this->requireQuizRow($studentId, $quizId);
        $now = IranDay::nowUtc();
        $stmt = $this->notebook->db()->prepare(
            'UPDATE student_notebook_quiz_links
                SET revoked_at = :revoked_at
              WHERE quiz_id = :quiz_id AND student_id = :student_id AND revoked_at IS NULL'
        );
        $stmt->execute([
            ':revoked_at' => $now,
            ':quiz_id'    => $quizId,
            ':student_id' => $studentId,
        ]);

        return ['revoked' => $stmt->rowCount() > 0];
    }

    /**
     * Public, unauthenticated read-only summary for `/api/v1/public/practice-quizzes/{token}`.
     * Never exposes raw question HTML, answer keys, phone numbers, or national IDs.
     *
     * @return array<string, mixed>
     */
    public function getPublicSharedQuiz(string $rawToken): array
    {
        $uniformNotFound = new ApiException(
            'لینک کارنامه آزمون تمرینی معتبر نیست یا منقضی شده است.',
            404,
            'NOT_FOUND'
        );

        $token = trim($rawToken);
        if ($token === '' || !preg_match('/^[A-Za-z0-9_-]{32,64}$/', $token)) {
            throw $uniformNotFound;
        }

        $tokenHash = hash('sha256', $token);
        $stmt = $this->notebook->db()->prepare(
            'SELECT l.id AS link_id, l.quiz_id, l.student_id, l.expires_at, l.revoked_at,
                    q.title, q.status, q.total_questions, q.correct_count, q.wrong_count, q.blank_count,
                    q.recovered_count, q.previous_issue_count, q.percentage, q.duration_seconds,
                    q.subject_stats_json, q.completed_at,
                    s.name AS student_name, s.grade AS student_grade, s.field AS student_field
               FROM student_notebook_quiz_links l
               INNER JOIN student_notebook_quizzes q ON q.id = l.quiz_id AND q.student_id = l.student_id
               INNER JOIN students s ON s.id = l.student_id
              WHERE l.token_hash = :token_hash
              LIMIT 1'
        );
        $stmt->execute([':token_hash' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || !empty($row['revoked_at']) || (string) $row['status'] !== 'completed') {
            throw $uniformNotFound;
        }

        $expiresTs = strtotime((string) $row['expires_at'] . ' UTC');
        if ($expiresTs !== false && $expiresTs <= time()) {
            throw $uniformNotFound;
        }

        $touch = $this->notebook->db()->prepare(
            'UPDATE student_notebook_quiz_links SET last_viewed_at = :now WHERE id = :id'
        );
        $touch->execute([
            ':now' => IranDay::nowUtc(),
            ':id'  => (int) $row['link_id'],
        ]);

        return [
            'quiz_id'              => (int) $row['quiz_id'],
            'title'                => (string) $row['title'],
            'student'              => [
                'name'  => (string) $row['student_name'],
                'grade' => $row['student_grade'] !== null ? (int) $row['student_grade'] : null,
                'field' => $row['student_field'] !== null ? (string) $row['student_field'] : null,
            ],
            'total_questions'      => (int) $row['total_questions'],
            'correct_count'        => (int) $row['correct_count'],
            'wrong_count'          => (int) $row['wrong_count'],
            'blank_count'          => (int) $row['blank_count'],
            'recovered_count'      => (int) $row['recovered_count'],
            'previous_issue_count' => (int) $row['previous_issue_count'],
            'percentage'           => $row['percentage'] !== null ? (float) $row['percentage'] : 0.0,
            'duration_seconds'     => $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
            'subject_stats'        => array_values($this->decodeJsonArray($row['subject_stats_json'] ?? null)),
            'completed_at'         => (string) ($row['completed_at'] ?? ''),
            'expires_at'           => (string) $row['expires_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requireQuizRow(int $studentId, int $quizId): array
    {
        $stmt = $this->notebook->db()->prepare(
            'SELECT * FROM student_notebook_quizzes WHERE id = :id AND student_id = :student_id LIMIT 1'
        );
        $stmt->execute([
            ':id'         => $quizId,
            ':student_id' => $studentId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('آزمون تمرینی یافت نشد.', 404, 'NOT_FOUND');
        }
        return $row;
    }

    /**
     * @return array{id: int, expires_at: string}|null
     */
    private function findActiveShareLinkMeta(int $quizId, int $studentId): ?array
    {
        try {
            $stmt = $this->notebook->db()->prepare(
                'SELECT id, expires_at
                   FROM student_notebook_quiz_links
                  WHERE quiz_id = :quiz_id
                    AND student_id = :student_id
                    AND revoked_at IS NULL
                  ORDER BY id DESC
                  LIMIT 1'
            );
            $stmt->execute([
                ':quiz_id'    => $quizId,
                ':student_id' => $studentId,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $expiresTs = strtotime((string) $row['expires_at'] . ' UTC');
            if ($expiresTs !== false && $expiresTs <= time()) {
                return null;
            }
            return [
                'id'         => (int) $row['id'],
                'expires_at' => (string) $row['expires_at'],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function buildQuizTitle(array $filters, int $count): string
    {
        $parts = ['آزمون تمرینی دفترچه'];
        if (!empty($filters['lesson'])) {
            $parts[] = (string) $filters['lesson'];
        }
        $cat = (string) ($filters['category'] ?? 'all');
        $labels = [
            'wrong'  => 'غلط‌ها',
            'blank'  => 'نزده‌ها',
            'marked' => 'منتخب استاد',
        ];
        if (isset($labels[$cat])) {
            $parts[] = $labels[$cat];
        }
        return implode(' · ', $parts) . " ({$count} سؤال)";
    }

    /**
     * @return array<mixed>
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
