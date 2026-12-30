<?php

declare(strict_types=1);

namespace App\Modules\OnlineExams;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\Storage;
use App\Modules\Bot\IranDay;
use App\Modules\Exams\AnswerSheet;
use App\Modules\Exams\ExamSessionRepository;
use App\Modules\Exams\ExamSessionService;
use App\Modules\Lernito\EffectiveQuestionUnits;
use App\Modules\Lernito\LernitoGeneratedPdfRepository;
use App\Modules\Lernito\LernitoNodePrintClient;
use App\Modules\Lernito\LernitoPdfArtifactClient;
use App\Modules\Lernito\LernitoShelfArtifactRepository;
use App\Modules\Lernito\QuestionHtmlSanitizer;
use PDO;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

/**
 * Domain service for Online Exams supporting two sources:
 *   1. Lernito shelf (interactive mode and/or PDF + digital answer sheet)
 *   2. Uploaded PDF (PDF download + digital answer sheet with optional lesson ranges)
 *
 * Results are written directly to `exam_results` on submit (so report cards
 * and trend charts update immediately). Per-question answers, answer keys, and
 * descriptive answer PDFs stay hidden from students until an admin manually
 * toggles `answers_released = 1`.
 */
final class OnlineExamService
{
    public const MAX_QUESTIONS = 300;
    public const MAX_CHOICES = 6;
    private const SOURCE_TYPES = ['lernito_shelf', 'uploaded_pdf'];
    private const ALLOWED_MODES = ['interactive', 'answer_sheet', 'both'];

    private ?PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db;
    }

    public function db(): PDO
    {
        return $this->db ?? Database::getConnection();
    }

    /**
     * Konkur percentage: ((correct * 3 - wrong) / (total * 3)) * 100
     */
    public static function calculatePercentage(int $correct, int $wrong, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }
        return round((($correct * 3) - $wrong) / ($total * 3) * 100, 1);
    }

    /**
     * Validate and normalize admin-defined question ranges mapped to lessons.
     *
     * @param array<int, mixed> $rawSections
     * @return array<int, array{subject: string, chapter: ?string, start_position: int, end_position: int}>
     */
    public static function validateSections(array $rawSections, int $questionCount): array
    {
        $out = [];
        foreach ($rawSections as $idx => $sec) {
            if (!is_array($sec)) {
                throw new ApiException('بازه درس نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $subject = trim((string) ($sec['subject'] ?? ''));
            $start = (int) ($sec['start_position'] ?? 0);
            $end = (int) ($sec['end_position'] ?? 0);
            $chapterRaw = isset($sec['chapter']) ? trim((string) $sec['chapter']) : '';
            $chapter = $chapterRaw !== '' ? mb_substr($chapterRaw, 0, 200) : null;

            if ($subject === '') {
                throw new ApiException('نام درس در ردیف ' . ($idx + 1) . ' الزامی است.', 422, 'VALIDATION_ERROR');
            }
            if ($start < 1 || $end < $start) {
                throw new ApiException('بازه‌ی شماره سؤال در «' . $subject . '» نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            if ($questionCount > 0 && $end > $questionCount) {
                throw new ApiException('پایان بازه‌ی «' . $subject . '» نباید از تعداد سؤال‌های آزمون بیشتر باشد.', 422, 'VALIDATION_ERROR');
            }
            $out[] = [
                'subject'        => mb_substr($subject, 0, 128),
                'chapter'        => $chapter,
                'start_position' => $start,
                'end_position'   => $end,
            ];
        }
        usort($out, static fn (array $a, array $b): int => $a['start_position'] <=> $b['start_position']);
        $prevEnd = 0;
        $prevSubject = '';
        foreach ($out as $sec) {
            if ($sec['start_position'] <= $prevEnd) {
                throw new ApiException(
                    'بازه‌ی «' . $sec['subject'] . '» با بازه‌ی «' . $prevSubject . '» هم‌پوشانی دارد.',
                    422,
                    'VALIDATION_ERROR'
                );
            }
            $prevEnd = $sec['end_position'];
            $prevSubject = $sec['subject'];
        }
        return $out;
    }

    /**
     * Normalize manual answer key (0-based choice indices keyed by 1-based position).
     *
     * @param array<int|string, mixed> $rawKey
     * @return array<int, array{position: int, correct_choice: ?int}>
     */
    public static function validateAnswerKey(array $rawKey, int $questionCount, int $choiceCount): array
    {
        $byPos = [];
        foreach ($rawKey as $key => $val) {
            if (is_array($val) && array_key_exists('position', $val)) {
                $pos = (int) $val['position'];
                $rawChoice = $val['correct_choice'] ?? $val['choice'] ?? null;
            } else {
                $pos = (int) $key;
                $rawChoice = $val;
            }
            if ($pos < 1 || ($questionCount > 0 && $pos > $questionCount)) {
                continue;
            }
            if ($rawChoice === null || $rawChoice === '') {
                $byPos[$pos] = null;
                continue;
            }
            if (!is_numeric($rawChoice)) {
                throw new ApiException('کلید پاسخ سؤال ' . $pos . ' نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $choice = (int) $rawChoice;
            if ($choice < 0 || $choice >= $choiceCount) {
                throw new ApiException('گزینه‌ی صحیح سؤال ' . $pos . ' خارج از بازه است.', 422, 'VALIDATION_ERROR');
            }
            $byPos[$pos] = $choice;
        }

        $out = [];
        $maxPos = $questionCount > 0 ? $questionCount : ($byPos !== [] ? max(array_keys($byPos)) : 0);
        for ($p = 1; $p <= $maxPos; $p++) {
            $out[] = [
                'position'       => $p,
                'correct_choice' => $byPos[$p] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Grade student answers (1-based pos => 0-based choice|null) against units
     * carrying `position`, `correct_choice`, `subject`, and optional `chapter`.
     *
     * @param array<int, array<string, mixed>> $units
     * @param array<int|string, mixed> $answersMap
     * @return array<string, mixed>
     */
    public static function gradeUnits(array $units, array $answersMap, string $fallbackSubject = 'آزمون آنلاین'): array
    {
        $perQuestion = [];
        $buckets = [];
        $correct = 0;
        $wrong = 0;
        $blank = 0;
        $noKey = 0;

        foreach ($units as $unit) {
            $pos = (int) ($unit['position'] ?? 0);
            if ($pos <= 0) {
                continue;
            }
            $correctChoice = array_key_exists('correct_choice', $unit) && $unit['correct_choice'] !== null
                ? (int) $unit['correct_choice']
                : null;
            $rawSel = $answersMap[$pos] ?? $answersMap[(string) $pos] ?? null;
            $selected = ($rawSel !== null && $rawSel !== '' && is_numeric($rawSel)) ? (int) $rawSel : null;
            if ($selected !== null && ($selected < 0 || $selected >= self::MAX_CHOICES)) {
                $selected = null;
            }

            if ($correctChoice === null) {
                $outcome = 'no_key';
                $noKey++;
            } elseif ($selected === null) {
                $outcome = 'blank';
                $blank++;
            } elseif ($selected === $correctChoice) {
                $outcome = 'correct';
                $correct++;
            } else {
                $outcome = 'wrong';
                $wrong++;
            }

            $subject = trim((string) ($unit['subject'] ?? ''));
            if ($subject === '') {
                $subject = $fallbackSubject;
            }
            $chapterRaw = isset($unit['chapter']) ? trim((string) $unit['chapter']) : '';
            $chapter = $chapterRaw !== '' ? $chapterRaw : null;

            $perQuestion[] = [
                'position'       => $pos,
                'subject'        => $subject,
                'chapter'        => $chapter,
                'student_choice' => $selected,
                'correct_choice' => $correctChoice,
                'outcome'        => $outcome,
                'question_id'    => $unit['question_id'] ?? null,
                'parent_position' => $unit['parent_position'] ?? null,
                'sub_part_index' => $unit['sub_part_index'] ?? null,
            ];

            if ($outcome === 'no_key') {
                continue;
            }
            $bucketKey = $subject . "\0" . ($chapter ?? '');
            if (!isset($buckets[$bucketKey])) {
                $buckets[$bucketKey] = [
                    'subject' => $subject,
                    'chapter' => $chapter,
                    'total_q' => 0,
                    'correct' => 0,
                    'wrong'   => 0,
                    'skipped' => 0,
                ];
            }
            $buckets[$bucketKey]['total_q']++;
            if ($outcome === 'correct') {
                $buckets[$bucketKey]['correct']++;
            } elseif ($outcome === 'wrong') {
                $buckets[$bucketKey]['wrong']++;
            } else {
                $buckets[$bucketKey]['skipped']++;
            }
        }

        $sections = [];
        foreach ($buckets as $b) {
            $b['percentage'] = self::calculatePercentage($b['correct'], $b['wrong'], $b['total_q']);
            $sections[] = $b;
        }

        $gradeable = $correct + $wrong + $blank;
        $percentage = self::calculatePercentage($correct, $wrong, $gradeable);

        return [
            'per_question'   => $perQuestion,
            'sections'       => $sections,
            'question_count' => $gradeable,
            'correct_count'  => $correct,
            'wrong_count'    => $wrong,
            'blank_count'    => $blank,
            'no_key_count'   => $noKey,
            'percentage'     => $percentage,
        ];
    }

    /**
     * Resolve question units for an uploaded PDF exam from `answer_key_json` + `sections_json`.
     *
     * @param array<string, mixed> $exam
     * @return array<int, array<string, mixed>>
     */
    public static function buildPdfUnits(array $exam): array
    {
        $answerKey = self::decodeJson($exam['answer_key_json'] ?? null) ?? [];
        $sections = self::decodeJson($exam['sections_json'] ?? null) ?? [];
        $choiceCount = max(2, min(self::MAX_CHOICES, (int) ($exam['choice_count'] ?? 4)));
        $questionCount = max(0, (int) ($exam['question_count'] ?? 0));
        $fallbackSubject = trim((string) ($exam['title'] ?? '')) ?: 'آزمون آنلاین';

        $keyMap = [];
        foreach ($answerKey as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pos = (int) ($row['position'] ?? 0);
            if ($pos > 0) {
                $keyMap[$pos] = array_key_exists('correct_choice', $row) && $row['correct_choice'] !== null
                    ? (int) $row['correct_choice']
                    : null;
            }
        }

        if ($questionCount <= 0 && $keyMap !== []) {
            $questionCount = max(array_keys($keyMap));
        }

        $units = [];
        for ($p = 1; $p <= $questionCount; $p++) {
            $matchedSubject = $fallbackSubject;
            $matchedChapter = null;
            foreach ($sections as $sec) {
                if (!is_array($sec)) {
                    continue;
                }
                $s = (int) ($sec['start_position'] ?? 0);
                $e = (int) ($sec['end_position'] ?? 0);
                if ($p >= $s && $p <= $e) {
                    $subj = trim((string) ($sec['subject'] ?? ''));
                    if ($subj !== '') {
                        $matchedSubject = $subj;
                    }
                    $ch = trim((string) ($sec['chapter'] ?? ''));
                    $matchedChapter = $ch !== '' ? $ch : null;
                    break;
                }
            }
            $units[] = [
                'position'       => $p,
                'choice_count'   => $choiceCount,
                'correct_choice' => $keyMap[$p] ?? null,
                'subject'        => $matchedSubject,
                'chapter'        => $matchedChapter,
            ];
        }
        return $units;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Admin operations
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $body
     * @param array<string, UploadedFileInterface|null> $files
     * @return array<string, mixed>
     */
    public function createExam(array $body, array $files, ?int $actorUserId): array
    {
        $title = trim((string) ($body['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 180) {
            throw new ApiException('عنوان آزمون الزامی است و نباید بیشتر از ۱۸۰ نویسه باشد.', 422, 'VALIDATION_ERROR');
        }

        $examDate = trim((string) ($body['exam_date'] ?? ''));
        if ($examDate === '') {
            $examDate = IranDay::today();
        }
        if (!IranDay::isValidDate($examDate)) {
            throw new ApiException('تاریخ آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $sourceType = trim((string) ($body['source_type'] ?? ''));
        if (!in_array($sourceType, self::SOURCE_TYPES, true)) {
            throw new ApiException('نوع منبع آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $allowedMode = trim((string) ($body['allowed_mode'] ?? ($sourceType === 'uploaded_pdf' ? 'answer_sheet' : 'both')));
        if (!in_array($allowedMode, self::ALLOWED_MODES, true)) {
            throw new ApiException('حالت مجاز آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        if ($sourceType === 'uploaded_pdf') {
            // Uploaded PDFs can only be taken with the digital answer sheet.
            $allowedMode = 'answer_sheet';
        }

        $durationRaw = $body['duration_minutes'] ?? null;
        $durationMinutes = ($durationRaw !== null && $durationRaw !== '' && is_numeric($durationRaw))
            ? (int) $durationRaw
            : null;
        if ($durationMinutes !== null && ($durationMinutes < 1 || $durationMinutes > 600)) {
            throw new ApiException('مدت زمان آزمون باید بین ۱ تا ۶۰۰ دقیقه باشد.', 422, 'VALIDATION_ERROR');
        }

        $studentIds = $this->parseStudentIds($body['student_ids'] ?? []);
        $shelfId = null;
        $questionPdf = null;
        $answerPdf = null;
        $questionCount = 0;
        $choiceCount = max(2, min(self::MAX_CHOICES, (int) ($body['choice_count'] ?? 4)));
        $answerKey = null;
        $sections = null;

        if ($sourceType === 'lernito_shelf') {
            $shelfId = (int) ($body['shelf_id'] ?? 0);
            if ($shelfId <= 0) {
                throw new ApiException('انتخاب شلف لرنیتو الزامی است.', 422, 'VALIDATION_ERROR');
            }
            $shelf = $this->findShelfRow($shelfId);
            if ($shelf === null) {
                throw new ApiException('شلف انتخاب‌شده یافت نشد.', 404, 'NOT_FOUND');
            }
            $questionCount = $this->countShelfEffectiveUnits($shelfId);
        } else {
            $qFile = $files['question_pdf'] ?? null;
            if (!$qFile instanceof UploadedFileInterface || $qFile->getError() !== UPLOAD_ERR_OK) {
                throw new ApiException('آپلود فایل PDF دفترچه سؤال الزامی است.', 422, 'VALIDATION_ERROR');
            }
            $this->assertPdfUpload($qFile);

            $questionCount = (int) ($body['question_count'] ?? 0);
            if ($questionCount < 1 || $questionCount > self::MAX_QUESTIONS) {
                throw new ApiException('تعداد سؤال باید بین ۱ تا ' . self::MAX_QUESTIONS . ' باشد.', 422, 'VALIDATION_ERROR');
            }

            $rawKey = $this->parseJsonField($body['answer_key'] ?? $body['answer_key_json'] ?? null);
            $answerKey = self::validateAnswerKey($rawKey, $questionCount, $choiceCount);

            $rawSections = $this->parseJsonField($body['sections'] ?? $body['sections_json'] ?? null);
            $sections = $rawSections !== [] ? self::validateSections($rawSections, $questionCount) : [];

            $aFile = $files['answer_pdf'] ?? null;
            if ($aFile instanceof UploadedFileInterface && $aFile->getError() === UPLOAD_ERR_OK) {
                $this->assertPdfUpload($aFile);
                $answerPdf = $this->storePdf($aFile, 'online-exams/answers');
            }
            $questionPdf = $this->storePdf($qFile, 'online-exams/questions');
        }

        $now = gmdate('Y-m-d H:i:s');
        $db = $this->db();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $stmt = $db->prepare(
                "INSERT INTO online_exams (
                    title, exam_date, source_type, allowed_mode, shelf_id,
                    question_pdf_path, question_pdf_name, question_pdf_size,
                    answer_pdf_path, answer_pdf_name, answer_pdf_size,
                    question_count, choice_count, answer_key_json, sections_json,
                    duration_minutes, answers_released, created_by, created_at, updated_at
                ) VALUES (
                    :title, :exam_date, :source_type, :allowed_mode, :shelf_id,
                    :q_path, :q_name, :q_size,
                    :a_path, :a_name, :a_size,
                    :question_count, :choice_count, :answer_key_json, :sections_json,
                    :duration_minutes, 0, :created_by, :created_at, :updated_at
                )"
            );
            $stmt->execute([
                ':title'            => $title,
                ':exam_date'        => $examDate,
                ':source_type'      => $sourceType,
                ':allowed_mode'     => $allowedMode,
                ':shelf_id'         => $shelfId,
                ':q_path'           => $questionPdf['path'] ?? null,
                ':q_name'           => $questionPdf['name'] ?? null,
                ':q_size'           => $questionPdf['size'] ?? null,
                ':a_path'           => $answerPdf['path'] ?? null,
                ':a_name'           => $answerPdf['name'] ?? null,
                ':a_size'           => $answerPdf['size'] ?? null,
                ':question_count'   => $questionCount,
                ':choice_count'     => $choiceCount,
                ':answer_key_json'  => $answerKey !== null ? json_encode($answerKey, JSON_UNESCAPED_UNICODE) : null,
                ':sections_json'    => $sections !== null ? json_encode($sections, JSON_UNESCAPED_UNICODE) : null,
                ':duration_minutes' => $durationMinutes,
                ':created_by'       => $actorUserId,
                ':created_at'       => $now,
                ':updated_at'       => $now,
            ]);
            $examId = (int) $db->lastInsertId();

            if ($studentIds !== []) {
                $this->insertAssignments($examId, $studentIds, $shelfId, $actorUserId, $now);
            }

            if ($startedTx) {
                $db->commit();
            }
            return $this->getForAdmin($examId);
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            if ($questionPdf !== null) {
                Storage::delete($questionPdf['path']);
            }
            if ($answerPdf !== null) {
                Storage::delete($answerPdf['path']);
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, UploadedFileInterface|null> $files
     * @return array<string, mixed>
     */
    public function updateExam(int $examId, array $body, array $files): array
    {
        $exam = $this->requireExamRow($examId);
        $updates = [];
        $params = [':id' => $examId];

        if (array_key_exists('title', $body)) {
            $title = trim((string) $body['title']);
            if ($title === '' || mb_strlen($title) > 180) {
                throw new ApiException('عنوان آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $updates[] = 'title = :title';
            $params[':title'] = $title;
        }
        if (array_key_exists('exam_date', $body)) {
            $examDate = trim((string) $body['exam_date']);
            if (!IranDay::isValidDate($examDate)) {
                throw new ApiException('تاریخ آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $updates[] = 'exam_date = :exam_date';
            $params[':exam_date'] = $examDate;
        }
        if (array_key_exists('duration_minutes', $body)) {
            $dRaw = $body['duration_minutes'];
            $dur = ($dRaw !== null && $dRaw !== '' && is_numeric($dRaw)) ? (int) $dRaw : null;
            if ($dur !== null && ($dur < 1 || $dur > 600)) {
                throw new ApiException('مدت زمان آزمون باید بین ۱ تا ۶۰۰ دقیقه باشد.', 422, 'VALIDATION_ERROR');
            }
            $updates[] = 'duration_minutes = :duration_minutes';
            $params[':duration_minutes'] = $dur;
        }
        if (array_key_exists('allowed_mode', $body) && $exam['source_type'] === 'lernito_shelf') {
            $mode = trim((string) $body['allowed_mode']);
            if (!in_array($mode, self::ALLOWED_MODES, true)) {
                throw new ApiException('حالت مجاز آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $updates[] = 'allowed_mode = :allowed_mode';
            $params[':allowed_mode'] = $mode;
        }

        if ($exam['source_type'] === 'uploaded_pdf') {
            $choiceCount = isset($body['choice_count'])
                ? max(2, min(self::MAX_CHOICES, (int) $body['choice_count']))
                : (int) $exam['choice_count'];
            $qCount = isset($body['question_count'])
                ? (int) $body['question_count']
                : (int) $exam['question_count'];
            if ($qCount < 1 || $qCount > self::MAX_QUESTIONS) {
                throw new ApiException('تعداد سؤال نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            if (array_key_exists('choice_count', $body)) {
                $updates[] = 'choice_count = :choice_count';
                $params[':choice_count'] = $choiceCount;
            }
            if (array_key_exists('question_count', $body)) {
                $updates[] = 'question_count = :question_count';
                $params[':question_count'] = $qCount;
            }
            if (array_key_exists('answer_key', $body) || array_key_exists('answer_key_json', $body)) {
                $rawKey = $this->parseJsonField($body['answer_key'] ?? $body['answer_key_json'] ?? null);
                $updates[] = 'answer_key_json = :answer_key_json';
                $params[':answer_key_json'] = json_encode(self::validateAnswerKey($rawKey, $qCount, $choiceCount), JSON_UNESCAPED_UNICODE);
            } elseif (array_key_exists('question_count', $body) || array_key_exists('choice_count', $body)) {
                $existingKey = self::decodeJson($exam['answer_key_json'] ?? null) ?? [];
                if ($existingKey !== []) {
                    $validatedKey = self::validateAnswerKey($existingKey, $qCount, $choiceCount);
                    $updates[] = 'answer_key_json = :answer_key_json';
                    $params[':answer_key_json'] = json_encode($validatedKey, JSON_UNESCAPED_UNICODE);
                }
            }
            if (array_key_exists('sections', $body) || array_key_exists('sections_json', $body)) {
                $rawSections = $this->parseJsonField($body['sections'] ?? $body['sections_json'] ?? null);
                $updates[] = 'sections_json = :sections_json';
                $params[':sections_json'] = json_encode($rawSections !== [] ? self::validateSections($rawSections, $qCount) : [], JSON_UNESCAPED_UNICODE);
            } elseif (array_key_exists('question_count', $body)) {
                $existingSections = self::decodeJson($exam['sections_json'] ?? null) ?? [];
                if ($existingSections !== []) {
                    self::validateSections($existingSections, $qCount);
                }
            }
            $aFile = $files['answer_pdf'] ?? null;
            if ($aFile instanceof UploadedFileInterface && $aFile->getError() === UPLOAD_ERR_OK) {
                $this->assertPdfUpload($aFile);
                $stored = $this->storePdf($aFile, 'online-exams/answers');
                if (!empty($exam['answer_pdf_path'])) {
                    Storage::delete((string) $exam['answer_pdf_path']);
                }
                $updates[] = 'answer_pdf_path = :a_path';
                $updates[] = 'answer_pdf_name = :a_name';
                $updates[] = 'answer_pdf_size = :a_size';
                $params[':a_path'] = $stored['path'];
                $params[':a_name'] = $stored['name'];
                $params[':a_size'] = $stored['size'];
            }
            $qFile = $files['question_pdf'] ?? null;
            if ($qFile instanceof UploadedFileInterface && $qFile->getError() === UPLOAD_ERR_OK) {
                $this->assertPdfUpload($qFile);
                $stored = $this->storePdf($qFile, 'online-exams/questions');
                if (!empty($exam['question_pdf_path'])) {
                    Storage::delete((string) $exam['question_pdf_path']);
                }
                $updates[] = 'question_pdf_path = :q_path';
                $updates[] = 'question_pdf_name = :q_name';
                $updates[] = 'question_pdf_size = :q_size';
                $params[':q_path'] = $stored['path'];
                $params[':q_name'] = $stored['name'];
                $params[':q_size'] = $stored['size'];
            }
        }

        if ($updates !== []) {
            $updates[] = 'updated_at = :updated_at';
            $params[':updated_at'] = gmdate('Y-m-d H:i:s');
            $sql = 'UPDATE online_exams SET ' . implode(', ', $updates) . ' WHERE id = :id';
            $this->db()->prepare($sql)->execute($params);
        }

        return $this->getForAdmin($examId);
    }

    /**
     * Manual toggle for releasing / hiding answers and descriptive key PDF.
     *
     * @return array<string, mixed>
     */
    public function setAnswersReleased(int $examId, bool $released, ?int $actorUserId): array
    {
        $exam = $this->requireExamRow($examId);
        $now = gmdate('Y-m-d H:i:s');
        $db = $this->db();

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $db->prepare(
                'UPDATE online_exams
                    SET answers_released = :released,
                        answers_released_at = :released_at,
                        answers_released_by = :released_by,
                        updated_at = :updated_at
                  WHERE id = :id'
            )->execute([
                ':released'    => $released ? 1 : 0,
                ':released_at' => $released ? $now : null,
                ':released_by' => $released ? $actorUserId : null,
                ':updated_at'  => $now,
                ':id'          => $examId,
            ]);

            // Keep linked Lernito exam_answer_sheets visibility in sync with manual release toggle.
            if ($exam['source_type'] === 'lernito_shelf') {
                $aStmt = $db->prepare(
                    'SELECT exam_session_id FROM online_exam_assignments WHERE online_exam_id = :id AND exam_session_id IS NOT NULL'
                );
                $aStmt->execute([':id' => $examId]);
                $sessionIds = array_map('intval', $aStmt->fetchAll(PDO::FETCH_COLUMN));
                if ($sessionIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($sessionIds), '?'));
                    $newStatus = $released ? 'applied' : 'draft';
                    if ($this->hasColumn('exam_answer_sheets', 'applied_at')) {
                        $db->prepare(
                            "UPDATE exam_answer_sheets SET status = ?, applied_at = ? WHERE exam_session_id IN ({$placeholders})"
                        )->execute(array_merge([$newStatus, $released ? $now : null], $sessionIds));
                    } else {
                        $db->prepare(
                            "UPDATE exam_answer_sheets SET status = ? WHERE exam_session_id IN ({$placeholders})"
                        )->execute(array_merge([$newStatus], $sessionIds));
                    }
                }
            }

            if ($startedTx) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->getForAdmin($examId);
    }

    /**
     * @param array<int, mixed> $rawStudentIds
     * @return array<string, mixed>
     */
    public function assignStudents(int $examId, array $rawStudentIds, ?int $actorUserId): array
    {
        $exam = $this->requireExamRow($examId);
        $studentIds = $this->parseStudentIds($rawStudentIds);
        if ($studentIds === []) {
            throw new ApiException('حداقل یک دانش‌آموز انتخاب کنید.', 422, 'VALIDATION_ERROR');
        }
        $shelfId = $exam['shelf_id'] !== null ? (int) $exam['shelf_id'] : null;
        $this->insertAssignments($examId, $studentIds, $shelfId, $actorUserId, gmdate('Y-m-d H:i:s'));
        return $this->getForAdmin($examId);
    }

    public function removeStudent(int $examId, int $studentId): array
    {
        $this->requireExamRow($examId);
        $db = $this->db();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $aStmt = $db->prepare(
                'SELECT exam_result_ids_json FROM online_exam_assignments WHERE online_exam_id = :eid AND student_id = :sid LIMIT 1'
            );
            $aStmt->execute([':eid' => $examId, ':sid' => $studentId]);
            $assignment = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($assignment)) {
                $this->deleteLinkedExamResults($studentId, $assignment['exam_result_ids_json'] ?? null);
            }
            $db->prepare(
                'DELETE FROM online_exam_assignments WHERE online_exam_id = :eid AND student_id = :sid'
            )->execute([':eid' => $examId, ':sid' => $studentId]);
            if ($startedTx) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return $this->getForAdmin($examId);
    }

    public function deleteExam(int $examId): void
    {
        $exam = $this->requireExamRow($examId);
        $db = $this->db();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            $aStmt = $db->prepare(
                'SELECT student_id, exam_result_ids_json FROM online_exam_assignments WHERE online_exam_id = :id'
            );
            $aStmt->execute([':id' => $examId]);
            foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                $this->deleteLinkedExamResults((int) $ar['student_id'], $ar['exam_result_ids_json'] ?? null);
            }
            $db->prepare('DELETE FROM online_exams WHERE id = :id')->execute([':id' => $examId]);
            if ($startedTx) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        if (!empty($exam['question_pdf_path'])) {
            Storage::delete((string) $exam['question_pdf_path']);
        }
        if (!empty($exam['answer_pdf_path'])) {
            Storage::delete((string) $exam['answer_pdf_path']);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function listForAdmin(): array
    {
        $db = $this->db();
        $rows = $db->query(
            "SELECT oe.*,
                    ls.name AS shelf_name,
                    (SELECT COUNT(*) FROM online_exam_assignments a WHERE a.online_exam_id = oe.id) AS assigned_count,
                    (SELECT COUNT(*) FROM online_exam_assignments a WHERE a.online_exam_id = oe.id AND a.status = 'submitted') AS submitted_count,
                    (SELECT COUNT(*) FROM online_exam_assignments a WHERE a.online_exam_id = oe.id AND a.status = 'in_progress') AS in_progress_count
             FROM online_exams oe
             LEFT JOIN lernito_shelves ls ON ls.id = oe.shelf_id
             ORDER BY oe.exam_date DESC, oe.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $r): array => $this->formatExamForAdmin($r), $rows);
    }

    /** @return array<string, mixed> */
    public function getForAdmin(int $examId): array
    {
        $db = $this->db();
        $stmt = $db->prepare(
            "SELECT oe.*, ls.name AS shelf_name
             FROM online_exams oe
             LEFT JOIN lernito_shelves ls ON ls.id = oe.shelf_id
             WHERE oe.id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $examId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('آزمون آنلاین یافت نشد.', 404, 'NOT_FOUND');
        }

        $aStmt = $db->prepare(
            "SELECT a.*, s.name AS student_name, s.grade, s.field
             FROM online_exam_assignments a
             INNER JOIN students s ON s.id = a.student_id
             WHERE a.online_exam_id = :id
             ORDER BY s.name ASC"
        );
        $aStmt->execute([':id' => $examId]);
        $participants = [];
        foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) {
            $participants[] = [
                'student_id'    => (int) $ar['student_id'],
                'student_name'  => (string) $ar['student_name'],
                'grade'         => $ar['grade'] !== null ? (int) $ar['grade'] : null,
                'field'         => $ar['field'],
                'status'        => (string) $ar['status'],
                'selected_mode' => $ar['selected_mode'],
                'started_at'    => $ar['started_at'],
                'submitted_at'  => $ar['submitted_at'],
                'correct_count' => (int) $ar['correct_count'],
                'wrong_count'   => (int) $ar['wrong_count'],
                'blank_count'   => (int) $ar['blank_count'],
                'percentage'    => $ar['percentage'] !== null ? (float) $ar['percentage'] : null,
            ];
        }

        $formatted = $this->formatExamForAdmin($row);
        $formatted['assigned_count'] = count($participants);
        $formatted['submitted_count'] = count(array_filter($participants, static fn ($p) => $p['status'] === 'submitted'));
        $formatted['in_progress_count'] = count(array_filter($participants, static fn ($p) => $p['status'] === 'in_progress'));
        $formatted['participants'] = $participants;
        return $formatted;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Student operations
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    public function listForStudent(int $studentId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT oe.*,
                    ls.name AS shelf_name,
                    a.id AS assignment_id,
                    a.status AS assignment_status,
                    a.selected_mode,
                    a.started_at,
                    a.submitted_at,
                    a.correct_count,
                    a.wrong_count,
                    a.blank_count,
                    a.percentage
             FROM online_exam_assignments a
             INNER JOIN online_exams oe ON oe.id = a.online_exam_id
             LEFT JOIN lernito_shelves ls ON ls.id = oe.shelf_id
             WHERE a.student_id = :student_id
             ORDER BY oe.exam_date DESC, oe.id DESC"
        );
        $stmt->execute([':student_id' => $studentId]);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $released = (int) ($row['answers_released'] ?? 0) === 1;
            $status = (string) ($row['assignment_status'] ?? 'assigned');
            $items[] = [
                'id'                 => (int) $row['id'],
                'title'              => (string) $row['title'],
                'exam_date'          => (string) $row['exam_date'],
                'source_type'        => (string) $row['source_type'],
                'allowed_mode'       => (string) $row['allowed_mode'],
                'shelf_id'           => $row['shelf_id'] !== null ? (int) $row['shelf_id'] : null,
                'shelf_name'         => $row['shelf_name'],
                'question_count'     => (int) $row['question_count'],
                'choice_count'       => (int) $row['choice_count'],
                'duration_minutes'   => $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null,
                'has_question_pdf'   => $this->hasQuestionPdf($row, $studentId),
                'question_pdf_name'  => $row['question_pdf_name'],
                'question_pdf_size'  => $row['question_pdf_size'] !== null ? (int) $row['question_pdf_size'] : null,
                'answers_released'   => $released,
                'has_answer_pdf'     => $released && !empty($row['answer_pdf_path']),
                'status'             => $status,
                'selected_mode'      => $row['selected_mode'],
                'started_at'         => $row['started_at'],
                'submitted_at'       => $row['submitted_at'],
                'remaining_seconds'  => $this->computeRemainingSeconds($row),
                'result'             => $status === 'submitted' ? [
                    'correct_count' => (int) $row['correct_count'],
                    'wrong_count'   => (int) $row['wrong_count'],
                    'blank_count'   => (int) $row['blank_count'],
                    'percentage'    => $row['percentage'] !== null ? (float) $row['percentage'] : null,
                ] : null,
            ];
        }
        return $items;
    }

    /** @return array<string, mixed> */
    public function getForStudent(int $studentId, int $examId): array
    {
        $row = $this->requireAssignmentRow($studentId, $examId);
        $released = (int) ($row['answers_released'] ?? 0) === 1;
        $status = (string) ($row['assignment_status'] ?? 'assigned');
        $answers = self::decodeJson($row['answers_json'] ?? null) ?? [];
        $flagged = self::decodeJson($row['flagged_json'] ?? null) ?? [];
        $sections = self::decodeJson($row['sections_json'] ?? null) ?? [];
        $grading = self::decodeJson($row['grading_json'] ?? null) ?? null;

        // If Lernito shelf exam has no explicit sections, derive lesson headers for the answer sheet.
        $questionMeta = [];
        if ($row['source_type'] === 'lernito_shelf' && $row['shelf_id'] !== null) {
            $units = $this->loadLernitoUnits((int) $row['shelf_id'], false, false);
            foreach ($units as $u) {
                $questionMeta[] = [
                    'position'     => (int) $u['position'],
                    'choice_count' => (int) $u['choice_count'],
                    'subject'      => (string) ($u['subject'] ?? ''),
                    'chapter'      => $u['chapter'] ?? null,
                ];
            }
        } else {
            $units = self::buildPdfUnits($row);
            foreach ($units as $u) {
                $questionMeta[] = [
                    'position'     => (int) $u['position'],
                    'choice_count' => (int) $u['choice_count'],
                    'subject'      => (string) ($u['subject'] ?? ''),
                    'chapter'      => $u['chapter'] ?? null,
                ];
            }
        }

        $payload = [
            'id'                => (int) $row['id'],
            'title'             => (string) $row['title'],
            'exam_date'         => (string) $row['exam_date'],
            'source_type'       => (string) $row['source_type'],
            'allowed_mode'      => (string) $row['allowed_mode'],
            'shelf_id'          => $row['shelf_id'] !== null ? (int) $row['shelf_id'] : null,
            'shelf_name'        => $row['shelf_name'],
            'question_count'    => $questionMeta !== [] ? count($questionMeta) : (int) $row['question_count'],
            'choice_count'      => (int) $row['choice_count'],
            'duration_minutes'  => $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null,
            'has_question_pdf'  => $this->hasQuestionPdf($row, $studentId),
            'question_pdf_name' => $row['question_pdf_name'],
            'question_pdf_size' => $row['question_pdf_size'] !== null ? (int) $row['question_pdf_size'] : null,
            'answers_released'  => $released,
            'has_answer_pdf'    => $released && !empty($row['answer_pdf_path']),
            'answer_pdf_name'   => $released ? $row['answer_pdf_name'] : null,
            'status'            => $status,
            'selected_mode'     => $row['selected_mode'],
            'started_at'        => $row['started_at'],
            'submitted_at'      => $row['submitted_at'],
            'updated_at'        => $row['assignment_updated_at'] ?? null,
            'remaining_seconds' => $this->computeRemainingSeconds($row),
            'sections'          => $sections,
            'question_meta'     => $questionMeta,
            'answers'           => (object) $answers,
            'flagged'           => array_values(array_map('intval', $flagged)),
            'result'            => $status === 'submitted' ? [
                'correct_count' => (int) $row['correct_count'],
                'wrong_count'   => (int) $row['wrong_count'],
                'blank_count'   => (int) $row['blank_count'],
                'percentage'    => $row['percentage'] !== null ? (float) $row['percentage'] : null,
                'sections'      => is_array($grading['sections'] ?? null) ? $grading['sections'] : [],
            ] : null,
            // Strict gate: answer key & per-question review ONLY when admin manually releases.
            'review'            => null,
        ];

        if ($released && $status === 'submitted' && is_array($grading['per_question'] ?? null)) {
            $payload['review'] = $this->buildStudentReview($row, $grading['per_question']);
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    public function startForStudent(int $studentId, int $examId, ?string $requestedMode = null): array
    {
        $row = $this->requireAssignmentRow($studentId, $examId);
        if ($row['assignment_status'] === 'submitted') {
            return $this->getForStudent($studentId, $examId);
        }

        $allowed = (string) $row['allowed_mode'];
        $mode = $requestedMode ? trim($requestedMode) : '';
        if ($mode === '') {
            $mode = $row['selected_mode'] ?: ($allowed === 'both' ? 'interactive' : $allowed);
        }
        if ($allowed !== 'both' && $mode !== $allowed) {
            throw new ApiException('این حالت برای این آزمون فعال نیست.', 422, 'VALIDATION_ERROR');
        }
        if (!in_array($mode, ['interactive', 'answer_sheet'], true)) {
            throw new ApiException('حالت آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $now = gmdate('Y-m-d H:i:s');
        $startedAt = $row['started_at'] ?: $now;
        $this->db()->prepare(
            "UPDATE online_exam_assignments
                SET status = 'in_progress',
                    selected_mode = :mode,
                    started_at = :started_at,
                    updated_at = :updated_at
              WHERE id = :id"
        )->execute([
            ':mode'       => $mode,
            ':started_at' => $startedAt,
            ':updated_at' => $now,
            ':id'         => (int) $row['assignment_id'],
        ]);

        return $this->getForStudent($studentId, $examId);
    }

    /**
     * Sanitized HTML questions & choices for interactive Lernito mode (NO answer keys!).
     *
     * @return array<string, mixed>
     */
    public function getInteractiveQuestions(int $studentId, int $examId): array
    {
        $row = $this->requireAssignmentRow($studentId, $examId);
        if ($row['source_type'] !== 'lernito_shelf' || $row['shelf_id'] === null) {
            throw new ApiException('این آزمون به‌صورت PDF ارائه شده است و حالت تعاملی ندارد.', 422, 'VALIDATION_ERROR');
        }
        if ($row['allowed_mode'] === 'answer_sheet') {
            throw new ApiException('حالت تعاملی برای این آزمون فعال نیست.', 403, 'FORBIDDEN');
        }

        $units = $this->loadLernitoUnits((int) $row['shelf_id'], false);
        $questions = [];
        foreach ($units as $u) {
            $questions[] = [
                'position'             => (int) $u['position'],
                'subject'              => (string) ($u['subject'] ?? ''),
                'chapter'              => $u['chapter'] ?? null,
                'parent_question_html' => $u['parent_question_html'] ?? '',
                'question_html'        => $u['question_html'] ?? '',
                'choices'              => $u['choices'] ?? [],
                'choice_count'         => (int) ($u['choice_count'] ?? 4),
            ];
        }

        return [
            'exam_id'   => $examId,
            'title'     => (string) $row['title'],
            'questions' => $questions,
        ];
    }

    /**
     * Autosave student's draft answers + flagged positions.
     *
     * @param array<int|string, mixed> $answersMap
     * @param array<int, mixed> $flagged
     * @return array<string, mixed>
     */
    public function saveDraft(int $studentId, int $examId, array $answersMap, array $flagged = []): array
    {
        $row = $this->requireAssignmentRow($studentId, $examId);
        if ($row['assignment_status'] === 'submitted') {
            throw new ApiException('این آزمون قبلاً ثبت نهایی شده است.', 409, 'ALREADY_SUBMITTED');
        }

        $sanitizedAnswers = $this->sanitizeAnswersMap($answersMap);
        $sanitizedFlagged = $this->sanitizeFlaggedList($flagged);
        $now = gmdate('Y-m-d H:i:s');

        $this->db()->prepare(
            "UPDATE online_exam_assignments
                SET answers_json = :answers,
                    flagged_json = :flagged,
                    status = CASE WHEN status = 'assigned' THEN 'in_progress' ELSE status END,
                    started_at = COALESCE(started_at, :now),
                    updated_at = :updated_at
              WHERE id = :id"
        )->execute([
            ':answers'    => json_encode((object) $sanitizedAnswers, JSON_UNESCAPED_UNICODE),
            ':flagged'    => json_encode($sanitizedFlagged, JSON_UNESCAPED_UNICODE),
            ':now'        => $now,
            ':updated_at' => $now,
            ':id'         => (int) $row['assignment_id'],
        ]);

        return [
            'saved_at'          => $now,
            'answered_count'    => count(array_filter($sanitizedAnswers, static fn ($v) => $v !== null)),
            'remaining_seconds' => $this->computeRemainingSeconds($row),
        ];
    }

    /**
     * Finalize and grade an online exam. Writes directly to `exam_results` so
     * report cards & charts update immediately. Answer keys remain hidden from
     * the student until an admin manually toggles `answers_released = 1`.
     *
     * @param array<int|string, mixed>|null $answersMap
     * @param array<int, mixed>|null $flagged
     * @return array<string, mixed>
     */
    public function submitForStudent(int $studentId, int $examId, ?array $answersMap = null, ?array $flagged = null): array
    {
        $row = $this->requireAssignmentRow($studentId, $examId);
        if ($row['assignment_status'] === 'submitted') {
            return $this->getForStudent($studentId, $examId);
        }

        $finalAnswers = $answersMap !== null
            ? $this->sanitizeAnswersMap($answersMap)
            : (self::decodeJson($row['answers_json'] ?? null) ?? []);
        $finalFlagged = $flagged !== null
            ? $this->sanitizeFlaggedList($flagged)
            : (self::decodeJson($row['flagged_json'] ?? null) ?? []);

        $isLernito = ($row['source_type'] === 'lernito_shelf' && $row['shelf_id'] !== null);
        $db = $this->db();
        $sessionId = null;

        // For Lernito exams, create/reuse an exam_session and prepare shelf content/keys
        // BEFORE loading units for grading (ExamSessionService may run prepare() under its own DB lock).
        if ($isLernito && $this->canUseGlobalSessionService()) {
            try {
                $sessionService = new ExamSessionService();
                $sessionRes = $sessionService->createOrGetSession($studentId, (int) $row['shelf_id'], (string) $row['exam_date'], null);
                $sessionId = isset($sessionRes['session']['id']) ? (int) $sessionRes['session']['id'] : (isset($sessionRes['id']) ? (int) $sessionRes['id'] : null);
            } catch (Throwable $e) {
                error_log('[OnlineExamService] createOrGetSession failed: ' . $e->getMessage());
                $sessionId = null;
            }
        }

        $units = $isLernito
            ? $this->loadLernitoUnits((int) $row['shelf_id'], true, false)
            : self::buildPdfUnits($row);

        if ($units === []) {
            throw new ApiException('سؤالات این آزمون برای تصحیح آماده نیستند.', 422, 'NO_QUESTIONS');
        }

        $grading = self::gradeUnits($units, $finalAnswers, (string) $row['title']);
        $now = gmdate('Y-m-d H:i:s');
        $examDate = (string) $row['exam_date'];
        $released = (int) ($row['answers_released'] ?? 0) === 1;

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }
        try {
            // Re-check assignment status inside the transaction with row lock so concurrent
            // double-submits (e.g. timer auto-submit racing with manual click) stay idempotent.
            $driver = strtolower((string) $db->getAttribute(PDO::ATTR_DRIVER_NAME));
            $lockSql = $driver === 'sqlite'
                ? 'SELECT status, exam_result_ids_json FROM online_exam_assignments WHERE id = :id LIMIT 1'
                : 'SELECT status, exam_result_ids_json FROM online_exam_assignments WHERE id = :id LIMIT 1 FOR UPDATE';
            $lockStmt = $db->prepare($lockSql);
            $lockStmt->execute([':id' => (int) $row['assignment_id']]);
            $lockedRow = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($lockedRow) && ($lockedRow['status'] ?? '') === 'submitted') {
                if ($startedTx) {
                    $db->commit();
                }
                return $this->getForStudent($studentId, $examId);
            }

            // Write directly into `exam_results` without deleting unrelated exams on the same day.
            $this->deleteLinkedExamResults($studentId, $lockedRow['exam_result_ids_json'] ?? ($row['exam_result_ids_json'] ?? null));

            $insertedResultIds = [];
            $hasResultSource = $this->hasColumn('exam_results', 'result_source');
            if ($hasResultSource) {
                $rStmt = $db->prepare(
                    'INSERT INTO exam_results
                        (student_id, exam_date, exam_session_id, subject, chapter, total_q, correct, wrong, skipped, result_source)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
            } else {
                $rStmt = $db->prepare(
                    'INSERT INTO exam_results
                        (student_id, exam_date, exam_session_id, subject, chapter, total_q, correct, wrong, skipped)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
            }

            foreach ($grading['sections'] as $sec) {
                $params = [
                    $studentId,
                    $examDate,
                    $sessionId,
                    (string) $sec['subject'],
                    $sec['chapter'] !== null ? (string) $sec['chapter'] : null,
                    (int) $sec['total_q'],
                    (int) $sec['correct'],
                    (int) $sec['wrong'],
                    (int) $sec['skipped'],
                ];
                if ($hasResultSource) {
                    $params[] = 'electronic';
                }
                $rStmt->execute($params);
                $insertedResultIds[] = (int) $db->lastInsertId();
            }

            // Persist exam_answer_sheets for Lernito exams (kept as 'draft' until admin manually releases).
            if ($isLernito && $sessionId !== null && $sessionId > 0 && $this->canUseGlobalSessionService()) {
                $rawForSheet = [];
                foreach ($finalAnswers as $pos => $choice) {
                    if ($choice !== null) {
                        $rawForSheet[] = ['position' => (int) $pos, 'choice' => (int) $choice];
                    }
                }
                $keySnapshot = [];
                foreach ($units as $u) {
                    $keySnapshot[] = [
                        'position'        => (int) $u['position'],
                        'question_id'     => $u['question_id'] ?? '',
                        'parent_position' => $u['parent_position'] ?? 0,
                        'sub_part_index'  => $u['sub_part_index'] ?? null,
                        'correct'         => $u['correct_choice'] ?? null,
                    ];
                }
                $choiceCountsByPos = [];
                foreach ($units as $u) {
                    $choiceCountsByPos[(int) $u['position']] = (int) ($u['choice_count'] ?? 4);
                }
                try {
                    AnswerSheet::upsert($sessionId, [
                        'student_id'     => $studentId,
                        'raw_answers'    => $rawForSheet,
                        'key_snapshot'   => $keySnapshot,
                        'grading'        => [
                            'position_encoding' => 'effective_units_v1',
                            'per_question' => array_map(static function (array $pq) use ($choiceCountsByPos): array {
                                return [
                                    'position'        => $pq['position'],
                                    'parent_position' => $pq['parent_position'] ?? 0,
                                    'question_id'     => $pq['question_id'] ?? '',
                                    'sub_part_index'  => $pq['sub_part_index'] ?? null,
                                    'choice_count'    => $choiceCountsByPos[(int) $pq['position']] ?? 4,
                                    'choice'          => $pq['student_choice'],
                                    'correct'         => $pq['correct_choice'],
                                    'outcome'         => $pq['outcome'],
                                    'lesson'          => $pq['subject'],
                                    'chapter'         => $pq['chapter'],
                                ];
                            }, $grading['per_question']),
                            'sections' => $grading['sections'],
                            'subjects' => $grading['sections'],
                        ],
                        'excluded_units' => [],
                        'warnings'       => [],
                        'question_count' => $grading['question_count'],
                        'correct_count'  => $grading['correct_count'],
                        'wrong_count'    => $grading['wrong_count'],
                        'blank_count'    => $grading['blank_count'],
                        'no_key_count'   => $grading['no_key_count'],
                        'status'         => $released ? 'applied' : 'draft',
                        'applied_at'     => $released ? $now : null,
                    ]);
                } catch (Throwable $e) {
                    error_log('[OnlineExamService] AnswerSheet::upsert failed: ' . $e->getMessage());
                }
            }

            $db->prepare(
                "UPDATE online_exam_assignments
                    SET status = 'submitted',
                        started_at = COALESCE(started_at, :started_at),
                        submitted_at = :submitted_at,
                        answers_json = :answers_json,
                        flagged_json = :flagged_json,
                        grading_json = :grading_json,
                        exam_result_ids_json = :result_ids_json,
                        correct_count = :correct_count,
                        wrong_count = :wrong_count,
                        blank_count = :blank_count,
                        percentage = :percentage,
                        exam_session_id = :session_id,
                        updated_at = :updated_at
                  WHERE id = :id"
            )->execute([
                ':started_at'      => $now,
                ':submitted_at'    => $now,
                ':answers_json'    => json_encode((object) $finalAnswers, JSON_UNESCAPED_UNICODE),
                ':flagged_json'    => json_encode($finalFlagged, JSON_UNESCAPED_UNICODE),
                ':grading_json'    => json_encode($grading, JSON_UNESCAPED_UNICODE),
                ':result_ids_json' => json_encode($insertedResultIds, JSON_UNESCAPED_UNICODE),
                ':correct_count'   => (int) $grading['correct_count'],
                ':wrong_count'     => (int) $grading['wrong_count'],
                ':blank_count'     => (int) $grading['blank_count'],
                ':percentage'      => $grading['percentage'],
                ':session_id'      => $sessionId,
                ':updated_at'      => $now,
                ':id'              => (int) $row['assignment_id'],
            ]);

            if ($startedTx) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $this->getForStudent($studentId, $examId);
    }

    /**
     * Download question or answer PDF for an exam (checks release gate for student answer PDF).
     *
     * @return array{bytes: string, file_name: string}
     */
    public function downloadPdf(int $examId, string $kind, ?int $studentId = null): array
    {
        if (!in_array($kind, ['question', 'answer'], true)) {
            throw new ApiException('نوع فایل نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $row = $studentId !== null
            ? $this->requireAssignmentRow($studentId, $examId)
            : $this->requireExamRow($examId);

        if ($studentId !== null && $kind === 'answer' && (int) ($row['answers_released'] ?? 0) !== 1) {
            throw new ApiException('پاسخنامه این آزمون هنوز منتشر نشده است.', 403, 'ANSWERS_NOT_RELEASED');
        }

        if ($row['source_type'] === 'uploaded_pdf') {
            $path = $kind === 'answer' ? ($row['answer_pdf_path'] ?? '') : ($row['question_pdf_path'] ?? '');
            $name = $kind === 'answer' ? ($row['answer_pdf_name'] ?? '') : ($row['question_pdf_name'] ?? '');
            if ($path === '') {
                throw new ApiException('فایل PDF برای این آزمون ثبت نشده است.', 404, 'NOT_FOUND');
            }
            $resolved = Storage::resolve((string) $path);
            $bytes = @file_get_contents($resolved);
            if ($bytes === false) {
                throw new ApiException('خطا در خواندن فایل PDF.', 500, 'STORAGE_ERROR');
            }
            return [
                'bytes'     => $bytes,
                'file_name' => $name !== '' ? (string) $name : ('exam-' . $examId . '-' . $kind . '.pdf'),
            ];
        }

        // Lernito shelf question PDF
        if ($kind === 'question' && $row['shelf_id'] !== null) {
            $shelfId = (int) $row['shelf_id'];
            $generatedRepo = new LernitoGeneratedPdfRepository();
            $nodeClient = new LernitoNodePrintClient();
            if ($studentId !== null) {
                $studentPdf = $generatedRepo->findStudentQuestionPdf($shelfId, $studentId);
                if ($studentPdf !== null && $studentPdf['artifact_id'] !== '') {
                    $file = $nodeClient->downloadFile($studentPdf['artifact_id']);
                    return [
                        'bytes'     => $file['bytes'],
                        'file_name' => $studentPdf['download_file_name'] !== '' ? $studentPdf['download_file_name'] : ('exam-' . $examId . '.pdf'),
                    ];
                }
            }
            $artifact = (new LernitoShelfArtifactRepository())->findCurrentQuestionPdf($shelfId);
            if ($artifact !== null) {
                $pdf = (new LernitoPdfArtifactClient())->download($artifact['artifact_id']);
                return [
                    'bytes'     => $pdf['bytes'],
                    'file_name' => 'exam-' . $examId . '.pdf',
                ];
            }
        }

        throw new ApiException('فایل PDF برای این آزمون هنوز منتشر نشده است.', 404, 'NOT_FOUND');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function formatExamForAdmin(array $row): array
    {
        return [
            'id'                  => (int) $row['id'],
            'title'               => (string) $row['title'],
            'exam_date'           => (string) $row['exam_date'],
            'source_type'         => (string) $row['source_type'],
            'allowed_mode'        => (string) $row['allowed_mode'],
            'shelf_id'            => $row['shelf_id'] !== null ? (int) $row['shelf_id'] : null,
            'shelf_name'          => $row['shelf_name'] ?? null,
            'question_count'      => (int) ($row['question_count'] ?? 0),
            'choice_count'        => (int) ($row['choice_count'] ?? 4),
            'duration_minutes'    => $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null,
            'has_question_pdf'    => $this->hasQuestionPdf($row),
            'question_pdf_name'   => $row['question_pdf_name'] ?? null,
            'question_pdf_size'   => $row['question_pdf_size'] !== null ? (int) $row['question_pdf_size'] : null,
            'has_answer_pdf'      => !empty($row['answer_pdf_path']),
            'answer_pdf_name'     => $row['answer_pdf_name'] ?? null,
            'answers_released'    => (int) ($row['answers_released'] ?? 0) === 1,
            'answers_released_at' => $row['answers_released_at'] ?? null,
            'answer_key'          => self::decodeJson($row['answer_key_json'] ?? null) ?? [],
            'sections'            => self::decodeJson($row['sections_json'] ?? null) ?? [],
            'assigned_count'      => (int) ($row['assigned_count'] ?? 0),
            'submitted_count'     => (int) ($row['submitted_count'] ?? 0),
            'in_progress_count'   => (int) ($row['in_progress_count'] ?? 0),
            'created_at'          => $row['created_at'] ?? null,
        ];
    }

    private function hasQuestionPdf(array $row, ?int $studentId = null): bool
    {
        if (!empty($row['question_pdf_path'])) {
            return true;
        }
        if ($row['source_type'] === 'lernito_shelf' && !empty($row['shelf_id'])) {
            $shelfId = (int) $row['shelf_id'];
            try {
                if ($studentId !== null && $studentId > 0) {
                    if ((new LernitoGeneratedPdfRepository())->findStudentQuestionPdf($shelfId, $studentId) !== null) {
                        return true;
                    }
                }
                return (new LernitoShelfArtifactRepository())->hasCurrentQuestionPdf($shelfId);
            } catch (Throwable) {
                return false;
            }
        }
        return false;
    }

    private function computeRemainingSeconds(array $row): ?int
    {
        $duration = isset($row['duration_minutes']) && $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null;
        if ($duration === null || $duration <= 0) {
            return null;
        }
        $status = (string) ($row['assignment_status'] ?? 'assigned');
        if ($status === 'submitted') {
            return 0;
        }
        $startedAt = $row['started_at'] ?? null;
        if (!$startedAt) {
            return $duration * 60;
        }
        $startTs = strtotime((string) $startedAt . ' UTC');
        if ($startTs === false) {
            return $duration * 60;
        }
        $elapsed = max(0, time() - $startTs);
        return max(0, ($duration * 60) - $elapsed);
    }

    /**
     * @param array<int, array<string, mixed>> $perQuestion
     * @return array<int, array<string, mixed>>
     */
    private function buildStudentReview(array $row, array $perQuestion): array
    {
        if ($row['source_type'] === 'lernito_shelf' && $row['shelf_id'] !== null) {
            $units = $this->loadLernitoUnits((int) $row['shelf_id'], true);
            $byPos = [];
            foreach ($units as $u) {
                $byPos[(int) $u['position']] = $u;
            }
            $out = [];
            foreach ($perQuestion as $pq) {
                $pos = (int) ($pq['position'] ?? 0);
                $u = $byPos[$pos] ?? null;
                $out[] = [
                    'position'             => $pos,
                    'subject'              => $pq['subject'] ?? '',
                    'chapter'              => $pq['chapter'] ?? null,
                    'student_choice'       => $pq['student_choice'] ?? null,
                    'correct_choice'       => $pq['correct_choice'] ?? null,
                    'outcome'              => $pq['outcome'] ?? 'blank',
                    'parent_question_html' => $u['parent_question_html'] ?? '',
                    'question_html'        => $u['question_html'] ?? '',
                    'choices'              => $u['choices'] ?? [],
                    'answer_html'          => $u['answer_html'] ?? null,
                ];
            }
            return $out;
        }

        return array_map(static fn (array $pq): array => [
            'position'       => (int) ($pq['position'] ?? 0),
            'subject'        => $pq['subject'] ?? '',
            'chapter'        => $pq['chapter'] ?? null,
            'student_choice' => $pq['student_choice'] ?? null,
            'correct_choice' => $pq['correct_choice'] ?? null,
            'outcome'        => $pq['outcome'] ?? 'blank',
        ], $perQuestion);
    }

    /**
     * Load ordered effective question units for a Lernito shelf.
     *
     * Note: `lernito_questions.answer_key_json` is persisted by `LernitoAnswerKeyStore`
     * strictly as 0-based choice indices (never 1-based). We reuse `EffectiveQuestionUnits`
     * directly so grading matches `AnswerSheetService` without off-by-one shifts.
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadLernitoUnits(int $shelfId, bool $includeAnswers, bool $sanitizeContent = true): array
    {
        $db = $this->db();
        $stmt = $db->prepare(
            'SELECT sq.position, sq.question_lernito_id, sq.doc_type, sq.sub_parts_json
             FROM lernito_shelf_questions sq
             WHERE sq.shelf_id = :shelf_id
             ORDER BY sq.position ASC'
        );
        $stmt->execute([':shelf_id' => $shelfId]);
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($records === []) {
            return [];
        }

        $qIds = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['question_lernito_id'], $records)));
        $ph = implode(',', array_fill(0, count($qIds), '?'));
        $ansCols = $includeAnswers ? ', q.answer_html, q.answer_key_json' : '';
        $qStmt = $db->prepare(
            "SELECT q.lernito_id, q.question_type, q.is_multipart, q.is_descriptive,
                    q.question_html, q.choices_json, q.sub_questions_json,
                    q.topics_json, q.primary_lesson, q.primary_chapter,
                    q.primary_subject, q.primary_grade, q.primary_group, q.primary_segment{$ansCols}
             FROM lernito_questions q
             WHERE q.lernito_id IN ({$ph})"
        );
        $qStmt->execute($qIds);
        $qMap = [];
        foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $qr) {
            $qMap[(string) $qr['lernito_id']] = $qr;
        }

        $effective = EffectiveQuestionUnits::effectiveUnits($records, $qMap);
        $units = [];
        $seq = 0;

        foreach ($effective['units'] as $eu) {
            $qid = (string) ($eu['question_id'] ?? '');
            $q = $qMap[$qid] ?? null;
            if (!is_array($q)) {
                continue;
            }
            $subIdx = isset($eu['sub_part_index']) && $eu['sub_part_index'] !== null ? (int) $eu['sub_part_index'] : null;
            $rawParentHtml = (string) ($q['question_html'] ?? '');
            $rawQuestionHtml = $rawParentHtml;
            $choices = self::decodeJson($q['choices_json'] ?? null) ?? [];
            $correctChoice = null;
            $answerHtml = null;

            if ($subIdx !== null) {
                $subs = self::decodeJson($q['sub_questions_json'] ?? null) ?? [];
                $sub = $subs[$subIdx] ?? null;
                if (!is_array($sub)) {
                    continue;
                }
                $rawQuestionHtml = (string) ($sub['question'] ?? '');
                $choices = is_array($sub['choices'] ?? null) ? $sub['choices'] : [];
                if ($includeAnswers) {
                    $ak = self::decodeJson($q['answer_key_json'] ?? null) ?? [];
                    $subAns = is_array($ak['sub_questions'][$subIdx] ?? null) ? $ak['sub_questions'][$subIdx] : [];
                    $correctChoice = $this->extractZeroBasedChoiceIndex(
                        $eu['correct'] ?? ($subAns['answer'] ?? ($subAns['correct_choice'] ?? null)),
                        count($choices)
                    );
                    if ($sanitizeContent && !empty($subAns['answer_html']) && is_string($subAns['answer_html'])) {
                        $answerHtml = QuestionHtmlSanitizer::sanitizeHtml($subAns['answer_html']);
                    }
                }
            } elseif ($includeAnswers) {
                $ak = self::decodeJson($q['answer_key_json'] ?? null) ?? [];
                $correctChoice = $this->extractZeroBasedChoiceIndex(
                    $eu['correct'] ?? ($ak['answer'] ?? ($ak['correct_choice'] ?? null)),
                    count($choices)
                );
                if ($sanitizeContent && !empty($q['answer_html']) && is_string($q['answer_html'])) {
                    $answerHtml = QuestionHtmlSanitizer::sanitizeHtml($q['answer_html']);
                }
            }

            $parentHtml = $sanitizeContent && $subIdx !== null ? QuestionHtmlSanitizer::sanitizeHtml($rawParentHtml) : '';
            $qHtml = $sanitizeContent ? QuestionHtmlSanitizer::sanitizeHtml($rawQuestionHtml) : '';
            $sanitizedChoices = $sanitizeContent
                ? array_values(QuestionHtmlSanitizer::sanitizeChoices($choices) ?? [])
                : array_values($choices);
            $choiceCount = max(2, count($sanitizedChoices) ?: (int) ($eu['choice_count'] ?? 4));
            $seq++;

            $units[] = [
                'position'             => $seq,
                'question_id'          => $qid,
                'parent_position'      => (int) ($eu['parent_position'] ?? 0),
                'sub_part_index'       => $subIdx,
                'subject'              => trim((string) ($eu['lesson'] ?? $q['primary_lesson'] ?? '')) ?: 'عمومی',
                'chapter'              => isset($eu['chapter']) && trim((string) $eu['chapter']) !== '' ? trim((string) $eu['chapter']) : ($q['primary_chapter'] ?? null),
                'parent_question_html' => $parentHtml,
                'question_html'        => $qHtml,
                'choices'              => $sanitizedChoices,
                'choice_count'         => $choiceCount,
                'correct_choice'       => $correctChoice,
                'answer_html'          => $answerHtml,
            ];
        }

        return $units;
    }

    /**
     * Validate a stored 0-based choice index from `lernito_questions.answer_key_json`.
     * Never shifts 1-based values — `LernitoAnswerKeyStore` already normalizes keys to 0-based.
     */
    private function extractZeroBasedChoiceIndex(mixed $raw, int $choiceCount): ?int
    {
        if ($raw === null || is_bool($raw) || $raw === '' || !is_numeric($raw)) {
            return null;
        }
        $val = (int) $raw;
        $maxValid = $choiceCount > 0 ? $choiceCount : self::MAX_CHOICES;
        if ($val < 0 || $val >= $maxValid) {
            return null;
        }
        return $val;
    }

    private function canUseGlobalSessionService(): bool
    {
        return $this->db === null && Database::hasConnection();
    }

    private function deleteLinkedExamResults(int $studentId, mixed $rawResultIdsJson): void
    {
        $existingResultIds = self::decodeJson($rawResultIdsJson) ?? [];
        if ($existingResultIds === []) {
            return;
        }
        $ids = array_values(array_filter(array_map('intval', $existingResultIds), static fn ($i) => $i > 0));
        if ($ids === []) {
            return;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $this->db()->prepare("DELETE FROM exam_results WHERE student_id = ? AND id IN ({$ph})")
            ->execute(array_merge([$studentId], $ids));
    }

    private function countShelfEffectiveUnits(int $shelfId): int
    {
        try {
            $units = $this->loadLernitoUnits($shelfId, false, false);
            if ($units !== []) {
                return count($units);
            }
        } catch (Throwable) {
            // Fall back to precomputed counts when running on minimal schemas.
        }
        try {
            $stmt = $this->db()->prepare(
                'SELECT effective_question_count, question_count FROM lernito_shelf_content WHERE shelf_id = :id LIMIT 1'
            );
            $stmt->execute([':id' => $shelfId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if ($row['effective_question_count'] !== null) {
                    return (int) $row['effective_question_count'];
                }
                if ($row['question_count'] !== null) {
                    return (int) $row['question_count'];
                }
            }
        } catch (Throwable) {
            // Ignore when lernito_shelf_content is absent.
        }
        try {
            $cStmt = $this->db()->prepare('SELECT COUNT(*) FROM lernito_shelf_questions WHERE shelf_id = :id');
            $cStmt->execute([':id' => $shelfId]);
            return (int) $cStmt->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return ?array<string, mixed> */
    private function findShelfRow(int $shelfId): ?array
    {
        $stmt = $this->db()->prepare('SELECT id, name FROM lernito_shelves WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $shelfId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed> */
    private function requireExamRow(int $examId): array
    {
        $stmt = $this->db()->prepare('SELECT * FROM online_exams WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $examId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('آزمون آنلاین یافت نشد.', 404, 'NOT_FOUND');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function requireAssignmentRow(int $studentId, int $examId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT oe.*,
                    ls.name AS shelf_name,
                    a.id AS assignment_id,
                    a.status AS assignment_status,
                    a.selected_mode,
                    a.started_at,
                    a.submitted_at,
                    a.answers_json,
                    a.flagged_json,
                    a.grading_json,
                    a.exam_result_ids_json,
                    a.correct_count,
                    a.wrong_count,
                    a.blank_count,
                    a.percentage,
                    a.exam_session_id,
                    a.updated_at AS assignment_updated_at
             FROM online_exam_assignments a
             INNER JOIN online_exams oe ON oe.id = a.online_exam_id
             LEFT JOIN lernito_shelves ls ON ls.id = oe.shelf_id
             WHERE a.online_exam_id = :exam_id AND a.student_id = :student_id
             LIMIT 1"
        );
        $stmt->execute([':exam_id' => $examId, ':student_id' => $studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('این آزمون برای شما یافت نشد.', 404, 'NOT_FOUND');
        }
        return $row;
    }

    /** @param array<int, int> $studentIds */
    private function insertAssignments(int $examId, array $studentIds, ?int $shelfId, ?int $actorUserId, string $now): void
    {
        $db = $this->db();
        $check = $db->prepare(
            'SELECT 1 FROM online_exam_assignments WHERE online_exam_id = :eid AND student_id = :sid LIMIT 1'
        );
        $ins = $db->prepare(
            "INSERT INTO online_exam_assignments (online_exam_id, student_id, status, created_at, updated_at)
             VALUES (:eid, :sid, 'assigned', :now, :updated_at)"
        );
        $sessionRepo = $shelfId !== null ? new ExamSessionRepository($db) : null;

        foreach ($studentIds as $sid) {
            $check->execute([':eid' => $examId, ':sid' => $sid]);
            if ($check->fetchColumn() === false) {
                $ins->execute([
                    ':eid'        => $examId,
                    ':sid'        => $sid,
                    ':now'        => $now,
                    ':updated_at' => $now,
                ]);
            }
            if ($sessionRepo !== null && $shelfId !== null) {
                try {
                    $sessionRepo->assignStudentShelf($sid, $shelfId, $actorUserId);
                } catch (Throwable) {
                    // Ignore if already assigned or running on minimal SQLite test schema.
                }
            }
        }
    }

    /** @param mixed $raw @return array<int, int> */
    private function parseStudentIds(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = array_filter(array_map('trim', explode(',', $raw)), static fn ($v) => $v !== '');
            }
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $v) {
            if (is_numeric($v) && (int) $v > 0) {
                $ids[] = (int) $v;
            }
        }
        return array_values(array_unique($ids));
    }

    /** @return array<int|string, mixed> */
    private function parseJsonField(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    /** @param array<int|string, mixed> $raw @return array<string, ?int> */
    private function sanitizeAnswersMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $pos => $choice) {
            $p = (int) $pos;
            if ($p < 1 || $p > self::MAX_QUESTIONS) {
                continue;
            }
            if ($choice === null || $choice === '') {
                $out[(string) $p] = null;
            } elseif (is_numeric($choice)) {
                $c = (int) $choice;
                $out[(string) $p] = ($c >= 0 && $c < self::MAX_CHOICES) ? $c : null;
            }
        }
        return $out;
    }

    /** @param array<int, mixed> $raw @return array<int, int> */
    private function sanitizeFlaggedList(array $raw): array
    {
        $out = [];
        foreach ($raw as $v) {
            $p = (int) $v;
            if ($p >= 1 && $p <= self::MAX_QUESTIONS) {
                $out[] = $p;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    private function assertPdfUpload(UploadedFileInterface $file): void
    {
        $name = (string) ($file->getClientFilename() ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            throw new ApiException('فقط فایل PDF مجاز است.', 422, 'VALIDATION_ERROR');
        }
    }

    /** @return array{path: string, name: string, size: int} */
    private function storePdf(UploadedFileInterface $file, string $module): array
    {
        $path = Storage::upload($file, $module);
        return [
            'path' => $path,
            'name' => mb_substr(basename((string) ($file->getClientFilename() ?? 'exam.pdf')), 0, 250),
            'size' => (int) ($file->getSize() ?? 0),
        ];
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            $driver = strtolower((string) $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $cols = $this->db()->query("PRAGMA table_info({$table})")?->fetchAll(PDO::FETCH_ASSOC) ?? [];
                return in_array($column, array_column($cols, 'name'), true);
            }
            $stmt = $this->db()->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'");
            return $stmt !== false && $stmt->fetch() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return ?array<int|string, mixed> */
    private static function decodeJson(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }
}
