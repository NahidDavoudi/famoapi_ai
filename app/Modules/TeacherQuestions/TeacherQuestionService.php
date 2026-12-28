<?php

declare(strict_types=1);

namespace App\Modules\TeacherQuestions;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\Logger;
use App\Modules\Auth\User;
use App\Modules\Bot\IranDay;
use App\Modules\Exams\StandardLessonCatalog;
use App\Modules\Lernito\QuestionHtmlSanitizer;
use PDO;

/**
 * Backend-enforced question review and marking service for instructors.
 *
 * Authorization chain enforced on EVERY read and write:
 *   authenticated instructor -> classroom owned by instructor -> non-cancelled
 *   student referral to that classroom -> finalized electronic sheet (`status='applied'`)
 *   -> question's resolved standard lesson in expanded classroom lessons
 *      (middle-school «علوم» granted to Physics, Chemistry, and Biology).
 */
final class TeacherQuestionService
{
    private ?PDO $db;
    private StandardLessonCatalog $catalog;
    /** @var callable(string, array<string, mixed>): void */
    private $warningLogger;
    private ?bool $hasReferralLifecycleColsCache = null;

    /**
     * @param callable(string, array<string, mixed>): void|null $warningLogger
     */
    public function __construct(
        ?PDO $db = null,
        ?StandardLessonCatalog $catalog = null,
        ?callable $warningLogger = null
    ) {
        $this->db = $db;
        $this->catalog = $catalog ?? new StandardLessonCatalog();
        $this->warningLogger = $warningLogger ?? static function (string $message, array $context): void {
            Logger::warning($message, $context);
        };
    }

    /**
     * Active tag catalog (editable in DB without code/schema changes).
     *
     * @return array<int, array{id: int, slug: string, label: string, sort_order: int}>
     */
    public function listActiveTags(): array
    {
        $stmt = $this->db()->query(
            'SELECT id, slug, label, sort_order
               FROM question_mark_tags
              WHERE is_active = 1
              ORDER BY sort_order ASC, id ASC'
        );

        $tags = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tags[] = [
                'id' => (int) $row['id'],
                'slug' => (string) $row['slug'],
                'label' => (string) $row['label'],
                'sort_order' => (int) $row['sort_order'],
            ];
        }

        return $tags;
    }

    /**
     * List exam sessions/results for a student referred to this instructor's classroom.
     * Clearly classifies electronic finalized vs draft vs manual exams so UI never renders blank.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function listStudentExams(object $user, int $studentId, array $params = []): array
    {
        if ($studentId <= 0) {
            throw new ApiException('شناسه دانش‌آموز نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $instructorId = $this->resolveAuthorizedInstructorId($user, $params);
        $referralId = $this->parsePositiveInt($params['referral_id'] ?? null);
        $access = $this->authorizeStudentReferral($instructorId, $studentId, $referralId);

        $student = $this->loadStudent($studentId);
        $isAbsent = $this->isInstructorAbsentToday($instructorId);
        $mappedLessons = $access['mapped_lessons'];
        $allowedLessons = $this->catalog->expandAllowedLessons($mappedLessons);

        $availabilityStatus = 'ready';
        $availabilityMessage = null;
        if ($isAbsent) {
            $availabilityStatus = 'instructor_absent';
            $availabilityMessage = 'وضعیت امروز شما «غایب» ثبت شده است. برای مشاهده و بررسی سؤال‌های دانش‌آموز، ابتدا وضعیت خود را به «آماده» تغییر دهید.';
        } elseif ($mappedLessons === []) {
            $availabilityStatus = 'classroom_lessons_not_configured';
            $availabilityMessage = 'هنوز درسی برای این کلاس تعریف نشده است. لطفاً با مدیر داخلی یا ادمین هماهنگ کنید.';
        }

        $exams = [];
        if (!$isAbsent) {
            $exams = $this->loadStudentExamSummaries($studentId, $access['referrals'], $referralId);
            if ($exams === [] && $availabilityStatus === 'ready') {
                $availabilityStatus = 'no_exams';
                $availabilityMessage = $referralId !== null
                    ? 'برای این جلسه ارجاع، آزمونی ثبت نشده است.'
                    : 'هنوز هیچ آزمونی برای این دانش‌آموز ثبت نشده است.';
            }
        }

        return [
            'student' => $student,
            'classroom' => $access['primary_classroom'],
            'classroom_lessons' => $mappedLessons,
            'allowed_lessons' => $allowedLessons,
            'instructor_absent' => $isAbsent,
            'availability_status' => $availabilityStatus,
            'availability_message' => $availabilityMessage,
            'exams' => $exams,
        ];
    }

    /**
     * Load lesson-filtered finalized electronic questions for a referred student's exam session.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getExamQuestions(object $user, int $examSessionId, array $params = []): array
    {
        if ($examSessionId <= 0) {
            throw new ApiException('شناسه جلسه آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $instructorId = $this->resolveAuthorizedInstructorId($user, $params);
        $referralId = $this->parsePositiveInt($params['referral_id'] ?? null);
        $session = $this->requireExamSession($examSessionId);
        $studentId = (int) $session['student_id'];

        $access = $this->authorizeStudentReferral($instructorId, $studentId, $referralId);
        if ($referralId !== null) {
            $linkedExamSessionId = $access['referrals'][0]['exam_session_id'] ?? null;
            if ($linkedExamSessionId !== null && $linkedExamSessionId > 0 && $linkedExamSessionId !== $examSessionId) {
                throw new ApiException('این آزمون مربوط به جلسه ارجاع‌شده نیست.', 403, 'FORBIDDEN');
            }
        }
        $student = $this->loadStudent($studentId);
        $mappedLessons = $access['mapped_lessons'];
        $allowedLessons = $this->catalog->expandAllowedLessons($mappedLessons);
        $tagsCatalog = $this->listActiveTags();

        $baseResponse = [
            'exam_session' => [
                'id' => $examSessionId,
                'exam_date' => (string) $session['exam_date'],
                'shelf_name' => (string) ($session['shelf_name_snapshot'] ?? ''),
            ],
            'student' => $student,
            'classroom' => $access['primary_classroom'],
            'classroom_lessons' => $mappedLessons,
            'allowed_lessons' => $allowedLessons,
            'instructor_absent' => false,
            'availability_status' => 'ready',
            'availability_message' => null,
            'counts' => [
                'total' => 0,
                'correct' => 0,
                'wrong' => 0,
                'blank' => 0,
                'marked' => 0,
            ],
            'unmapped_count' => 0,
            'tags_catalog' => $tagsCatalog,
            'subject_report_card' => [
                'lessons' => [],
            ],
            'referral' => $this->loadReferralSummary($referralId, $instructorId),
            'questions' => [],
        ];

        if ($this->isInstructorAbsentToday($instructorId)) {
            $baseResponse['instructor_absent'] = true;
            $baseResponse['availability_status'] = 'instructor_absent';
            $baseResponse['availability_message'] = 'وضعیت امروز شما «غایب» ثبت شده است. برای مشاهده و علامت‌گذاری سؤال‌ها، ابتدا وضعیت خود را به «آماده» تغییر دهید.';
            return $baseResponse;
        }

        $sheetState = $this->inspectAnswerSheetState($examSessionId, $studentId);
        if ($sheetState['status'] !== 'applied') {
            $baseResponse['availability_status'] = $sheetState['status'];
            $baseResponse['availability_message'] = $sheetState['message'];
            return $baseResponse;
        }

        if ($mappedLessons === []) {
            $baseResponse['availability_status'] = 'classroom_lessons_not_configured';
            $baseResponse['availability_message'] = 'هنوز درسی برای این کلاس تعریف نشده است. لطفاً با مدیر داخلی یا ادمین هماهنگ کنید.';
            return $baseResponse;
        }

        $grading = $this->decodeJsonArray($sheetState['sheet']['grading_json'] ?? null);
        $perQuestion = is_array($grading['per_question'] ?? null) ? $grading['per_question'] : [];
        $questionData = $this->loadQuestionContentAndLessons($perQuestion);
        $marksMap = $this->loadMarksForSession($studentId, $examSessionId);

        $visibleQuestions = [];
        $counts = [
            'total' => 0,
            'correct' => 0,
            'wrong' => 0,
            'blank' => 0,
            'marked' => 0,
        ];
        $unmappedCount = 0;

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
            $partIndex = $subPartIndex ?? 0;

            $qRow = $questionData['questions'][$questionId] ?? null;
            $partLesson = $qRow !== null
                ? ($questionData['parts'][(int) $qRow['id']][$partIndex] ?? null)
                : null;
            $primaryLesson = $qRow !== null ? ($qRow['primary_lesson'] ?? null) : null;

            $lessonInfo = $this->catalog->resolveQuestionLesson(
                $graded,
                $partLesson !== null ? (string) $partLesson : null,
                $primaryLesson !== null ? (string) $primaryLesson : null,
                $student['field']
            );

            if ($lessonInfo['is_unmapped'] || $lessonInfo['canonical_lesson'] === null) {
                $unmappedCount++;
                $this->logUnmapped($examSessionId, $questionId, $subPartIndex, $lessonInfo['raw_label'], $lessonInfo['source']);
                continue;
            }

            $canonicalLesson = $lessonInfo['canonical_lesson'];
            if (!$this->catalog->isLessonAllowed($canonicalLesson, $allowedLessons)) {
                continue;
            }

            $unitContent = $this->resolveUnitContent($qRow, $subPartIndex);
            $unitKey = self::buildUnitKey($subPartIndex);
            $markKey = $questionId . '|' . $unitKey;
            $mark = $marksMap[$markKey] ?? null;

            $choices = $unitContent['choices'];
            $studentChoice = array_key_exists('choice', $graded) && $graded['choice'] !== null
                ? (int) $graded['choice']
                : null;
            $correctChoice = array_key_exists('correct', $graded) && $graded['correct'] !== null
                ? (int) $graded['correct']
                : null;

            $visibleQuestions[] = [
                'lernito_question_id' => $questionId,
                'sub_part_index' => $subPartIndex,
                'unit_key' => $unitKey,
                'position' => (int) ($graded['position'] ?? 0),
                'parent_position' => (int) ($graded['parent_position'] ?? 0),
                'outcome' => $outcome,
                'standard_lesson' => $canonicalLesson,
                'raw_lesson' => $lessonInfo['raw_label'],
                'lesson_source' => $lessonInfo['source'],
                'chapter' => isset($graded['chapter']) && $graded['chapter'] !== null ? (string) $graded['chapter'] : null,
                'parent_question_html' => $unitContent['parent_question_html'],
                'question_html' => $unitContent['question_html'],
                'choices' => $choices,
                'student_choice' => $studentChoice,
                'student_answer' => $studentChoice !== null ? ($choices[$studentChoice] ?? null) : null,
                'correct_choice' => $correctChoice,
                'correct_answer' => $correctChoice !== null ? ($choices[$correctChoice] ?? null) : null,
                'answer_html' => $unitContent['answer_html'],
                'content_available' => $unitContent['available'],
                'is_marked' => $mark !== null,
                'mark' => $mark,
            ];

            $counts['total']++;
            $counts[$outcome]++;
            if ($mark !== null) {
                $counts['marked']++;
            }
        }

        $baseResponse['counts'] = $counts;
        $baseResponse['unmapped_count'] = $unmappedCount;
        $baseResponse['subject_report_card'] = $this->buildSubjectReportCard(
            $studentId,
            $examSessionId,
            (string) $session['exam_date'],
            $allowedLessons,
            $student['field'],
            $visibleQuestions
        );
        $baseResponse['questions'] = $visibleQuestions;

        if ($visibleQuestions === []) {
            if ($unmappedCount > 0) {
                $baseResponse['availability_status'] = 'unmapped_lessons_only';
                $baseResponse['availability_message'] = 'درس سؤال‌های این آزمون با فهرست درس‌های استاندارد تطبیق داده نشد و برای بررسی ثبت شده است.';
            } else {
                $baseResponse['availability_status'] = 'no_questions_for_lesson';
                $baseResponse['availability_message'] = 'در این آزمون سؤالی مربوط به درس‌های کلاس شما وجود ندارد.';
            }
        }

        return $baseResponse;
    }

    /**
     * One-tap mark create/update (idempotent per student + exam session + question + unit_key).
     * Correct questions are explicitly allowed to be marked.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function upsertMark(object $user, int $examSessionId, array $payload): array
    {
        $context = $this->authorizeQuestionMutation($user, $examSessionId, $payload);
        $tagIds = $this->validateTagIds($payload['tag_ids'] ?? []);

        $db = $this->db();
        $now = IranDay::nowUtc();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $existingStmt = $db->prepare(
                'SELECT id FROM teacher_question_marks
                  WHERE student_id = :student_id
                    AND exam_session_id = :exam_session_id
                    AND lernito_question_id = :question_id
                    AND unit_key = :unit_key
                  LIMIT 1'
            );
            $existingStmt->execute([
                'student_id' => $context['student_id'],
                'exam_session_id' => $examSessionId,
                'question_id' => $context['question_id'],
                'unit_key' => $context['unit_key'],
            ]);
            $existingId = $existingStmt->fetchColumn();

            if ($existingId !== false) {
                $markId = (int) $existingId;
                $upd = $db->prepare(
                    'UPDATE teacher_question_marks
                        SET instructor_id = :instructor_id,
                            classroom_id = :classroom_id,
                            referral_id = :referral_id,
                            standard_lesson_snapshot = :lesson,
                            updated_at = :updated_at
                      WHERE id = :id'
                );
                $upd->bindValue(':instructor_id', $context['instructor_id'], PDO::PARAM_INT);
                $upd->bindValue(':classroom_id', $context['classroom_id'], $context['classroom_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $upd->bindValue(':referral_id', $context['referral_id'], $context['referral_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $upd->bindValue(':lesson', $context['canonical_lesson']);
                $upd->bindValue(':updated_at', $now);
                $upd->bindValue(':id', $markId, PDO::PARAM_INT);
                $upd->execute();
                $created = false;
            } else {
                try {
                    $ins = $db->prepare(
                        'INSERT INTO teacher_question_marks
                            (student_id, exam_session_id, lernito_question_id, sub_part_index, unit_key,
                             standard_lesson_snapshot, instructor_id, classroom_id, referral_id, created_at, updated_at)
                         VALUES
                            (:student_id, :exam_session_id, :question_id, :sub_part_index, :unit_key,
                             :lesson, :instructor_id, :classroom_id, :referral_id, :created_at, :updated_at)'
                    );
                    $ins->bindValue(':student_id', $context['student_id'], PDO::PARAM_INT);
                    $ins->bindValue(':exam_session_id', $examSessionId, PDO::PARAM_INT);
                    $ins->bindValue(':question_id', $context['question_id']);
                    $ins->bindValue(':sub_part_index', $context['sub_part_index'], $context['sub_part_index'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $ins->bindValue(':unit_key', $context['unit_key']);
                    $ins->bindValue(':lesson', $context['canonical_lesson']);
                    $ins->bindValue(':instructor_id', $context['instructor_id'], PDO::PARAM_INT);
                    $ins->bindValue(':classroom_id', $context['classroom_id'], $context['classroom_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $ins->bindValue(':referral_id', $context['referral_id'], $context['referral_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $ins->bindValue(':created_at', $now);
                    $ins->bindValue(':updated_at', $now);
                    $ins->execute();
                    $markId = (int) $db->lastInsertId();
                    $created = true;
                } catch (\PDOException $e) {
                    if (!in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                        throw $e;
                    }
                    // Concurrent duplicate request resolved idempotently.
                    $existingStmt->execute([
                        'student_id' => $context['student_id'],
                        'exam_session_id' => $examSessionId,
                        'question_id' => $context['question_id'],
                        'unit_key' => $context['unit_key'],
                    ]);
                    $markId = (int) $existingStmt->fetchColumn();
                    $upd = $db->prepare(
                        'UPDATE teacher_question_marks
                            SET instructor_id = :instructor_id,
                                classroom_id = :classroom_id,
                                referral_id = :referral_id,
                                standard_lesson_snapshot = :lesson,
                                updated_at = :updated_at
                          WHERE id = :id'
                    );
                    $upd->bindValue(':instructor_id', $context['instructor_id'], PDO::PARAM_INT);
                    $upd->bindValue(':classroom_id', $context['classroom_id'], $context['classroom_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $upd->bindValue(':referral_id', $context['referral_id'], $context['referral_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                    $upd->bindValue(':lesson', $context['canonical_lesson']);
                    $upd->bindValue(':updated_at', $now);
                    $upd->bindValue(':id', $markId, PDO::PARAM_INT);
                    $upd->execute();
                    $created = false;
                }
            }

            $db->prepare('DELETE FROM teacher_question_mark_tags WHERE mark_id = :mark_id')
                ->execute(['mark_id' => $markId]);

            if ($tagIds !== []) {
                $insTag = $db->prepare(
                    'INSERT INTO teacher_question_mark_tags (mark_id, tag_id, created_at)
                     VALUES (:mark_id, :tag_id, :created_at)'
                );
                foreach ($tagIds as $tagId) {
                    $insTag->execute([
                        'mark_id' => $markId,
                        'tag_id' => $tagId,
                        'created_at' => $now,
                    ]);
                }
            }

            if ($startedTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        $saved = $this->loadMarkById($markId);

        return [
            'created' => $created,
            'mark' => $saved,
        ];
    }

    /**
     * Remove a question mark (idempotent) with full student/referral/lesson authorization.
     *
     * @param array<string, mixed> $payload
     * @return array{removed: bool, lernito_question_id: string, sub_part_index: ?int, unit_key: string}
     */
    public function deleteMark(object $user, int $examSessionId, array $payload): array
    {
        $context = $this->authorizeQuestionMutation($user, $examSessionId, $payload);
        $db = $this->db();

        $stmt = $db->prepare(
            'DELETE FROM teacher_question_marks
              WHERE student_id = :student_id
                AND exam_session_id = :exam_session_id
                AND lernito_question_id = :question_id
                AND unit_key = :unit_key'
        );
        $stmt->execute([
            'student_id' => $context['student_id'],
            'exam_session_id' => $examSessionId,
            'question_id' => $context['question_id'],
            'unit_key' => $context['unit_key'],
        ]);

        return [
            'removed' => $stmt->rowCount() > 0,
            'lernito_question_id' => $context['question_id'],
            'sub_part_index' => $context['sub_part_index'],
            'unit_key' => $context['unit_key'],
        ];
    }

    public static function buildUnitKey(?int $subPartIndex): string
    {
        return $subPartIndex === null ? 'single' : 'part:' . $subPartIndex;
    }

    // -------------------------------------------------------------------------
    // Authorization & Validation Helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *   instructor_id: int,
     *   student_id: int,
     *   classroom_id: ?int,
     *   referral_id: ?int,
     *   question_id: string,
     *   sub_part_index: ?int,
     *   unit_key: string,
     *   canonical_lesson: string
     * }
     */
    private function authorizeQuestionMutation(object $user, int $examSessionId, array $payload): array
    {
        if ($examSessionId <= 0) {
            throw new ApiException('شناسه جلسه آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $questionId = trim((string) ($payload['lernito_question_id'] ?? $payload['question_id'] ?? ''));
        if ($questionId === '' || strlen($questionId) > 64) {
            throw new ApiException('شناسه سؤال لرنیتو نامعتبر است.', 422, 'VALIDATION_ERROR');
        }

        $subPartIndex = $this->parseSubPartIndex($payload['sub_part_index'] ?? null);
        $unitKey = self::buildUnitKey($subPartIndex);

        $instructorId = $this->resolveAuthorizedInstructorId($user, $payload);
        $referralId = $this->parsePositiveInt($payload['referral_id'] ?? null);
        $session = $this->requireExamSession($examSessionId);
        $studentId = (int) $session['student_id'];

        $access = $this->authorizeStudentReferral($instructorId, $studentId, $referralId);
        if ($this->isInstructorAbsentToday($instructorId)) {
            throw new ApiException(
                'وضعیت امروز شما «غایب» ثبت شده است و امکان ثبت یا حذف علامت وجود ندارد.',
                409,
                'INSTRUCTOR_ABSENT'
            );
        }

        $sheetState = $this->inspectAnswerSheetState($examSessionId, $studentId);
        if ($sheetState['status'] !== 'applied') {
            throw new ApiException($sheetState['message'] ?? 'پاسخبرگ نهایی نشده است.', 409, 'SHEET_NOT_FINALIZED');
        }

        $mappedLessons = $access['mapped_lessons'];
        if ($mappedLessons === []) {
            throw new ApiException('هنوز درسی برای این کلاس تعریف نشده است.', 403, 'FORBIDDEN');
        }
        $allowedLessons = $this->catalog->expandAllowedLessons($mappedLessons);

        $grading = $this->decodeJsonArray($sheetState['sheet']['grading_json'] ?? null);
        $perQuestion = is_array($grading['per_question'] ?? null) ? $grading['per_question'] : [];
        $matchedUnit = null;
        foreach ($perQuestion as $graded) {
            if (!is_array($graded)) {
                continue;
            }
            $outcome = (string) ($graded['outcome'] ?? '');
            if (!in_array($outcome, ['correct', 'wrong', 'blank'], true)) {
                continue;
            }
            $gQid = trim((string) ($graded['question_id'] ?? ''));
            $gSub = array_key_exists('sub_part_index', $graded) && $graded['sub_part_index'] !== null
                ? (int) $graded['sub_part_index']
                : null;
            if ($gQid === $questionId && $gSub === $subPartIndex) {
                $matchedUnit = $graded;
                break;
            }
        }

        if ($matchedUnit === null) {
            throw new ApiException('سؤال یا زیرسؤال مورد نظر در پاسخبرگ نهایی این آزمون یافت نشد.', 404, 'NOT_FOUND');
        }

        $student = $this->loadStudent($studentId);
        $questionData = $this->loadQuestionContentAndLessons([$matchedUnit]);
        $qRow = $questionData['questions'][$questionId] ?? null;
        $partLesson = $qRow !== null
            ? ($questionData['parts'][(int) $qRow['id']][$subPartIndex ?? 0] ?? null)
            : null;
        $primaryLesson = $qRow !== null ? ($qRow['primary_lesson'] ?? null) : null;

        $lessonInfo = $this->catalog->resolveQuestionLesson(
            $matchedUnit,
            $partLesson !== null ? (string) $partLesson : null,
            $primaryLesson !== null ? (string) $primaryLesson : null,
            $student['field']
        );

        if ($lessonInfo['is_unmapped'] || $lessonInfo['canonical_lesson'] === null) {
            $this->logUnmapped($examSessionId, $questionId, $subPartIndex, $lessonInfo['raw_label'], $lessonInfo['source']);
            throw new ApiException('درس استاندارد این سؤال مشخص نیست و قابل علامت‌گذاری نیست.', 422, 'LESSON_UNMAPPED');
        }

        $canonicalLesson = $lessonInfo['canonical_lesson'];
        if (!$this->catalog->isLessonAllowed($canonicalLesson, $allowedLessons)) {
            throw new ApiException('شما مجاز به علامت‌گذاری سؤال‌های این درس نیستید.', 403, 'FORBIDDEN');
        }

        $matchedClassroomId = $access['primary_classroom']['classroom_id'] ?? null;
        $matchedReferralId = $access['primary_referral_id'];
        foreach ($access['referrals'] as $ref) {
            $refAllowed = $this->catalog->expandAllowedLessons($ref['lessons']);
            if ($this->catalog->isLessonAllowed($canonicalLesson, $refAllowed)) {
                $matchedClassroomId = $ref['classroom_id'];
                $matchedReferralId = $ref['referral_id'];
                break;
            }
        }

        return [
            'instructor_id' => $instructorId,
            'student_id' => $studentId,
            'classroom_id' => $matchedClassroomId,
            'referral_id' => $matchedReferralId,
            'question_id' => $questionId,
            'sub_part_index' => $subPartIndex,
            'unit_key' => $unitKey,
            'canonical_lesson' => $canonicalLesson,
        ];
    }

    /**
     * Resolve caller's instructor_id.
     * For role='teacher', any client-supplied instructor_id is strictly ignored.
     *
     * @param array<string, mixed> $params
     */
    private function resolveAuthorizedInstructorId(object $user, array $params): int
    {
        $role = strtolower((string) ($user->role ?? ''));
        if ($role === 'admin') {
            $adminOverride = $this->parsePositiveInt($params['instructor_id'] ?? null);
            if ($adminOverride !== null) {
                return $adminOverride;
            }
            throw new ApiException('برای بررسی به‌عنوان مدیر، شناسه مدرس الزامی است.', 422, 'VALIDATION_ERROR');
        }

        if ($role !== 'teacher') {
            throw new ApiException('دسترسی محدود به مدرسان است.', 403, 'FORBIDDEN');
        }

        $claim = $user->instructor_id ?? null;
        if ($claim !== null && (int) $claim > 0) {
            return (int) $claim;
        }

        $userId = (int) ($user->sub ?? $user->id ?? 0);
        if ($userId > 0) {
            $record = User::findById($userId);
            if ($record !== null && ($record['role'] ?? '') === 'teacher' && (int) ($record['linked_id'] ?? 0) > 0) {
                return (int) $record['linked_id'];
            }
        }

        throw new ApiException('حساب مدرس به هیچ استادی متصل نیست.', 403, 'FORBIDDEN');
    }

    /**
     * Enforce that the student has at least one non-cancelled referral to a classroom
     * owned by $instructorId (and if $referralId is given, verify that exact referral).
     *
     * @return array{
     *   referrals: array<int, array{referral_id: int, classroom_id: int, classroom_name: string, lessons: array<int, string>, exam_session_id: ?int, session_date: ?string}>,
     *   mapped_lessons: array<int, string>,
     *   primary_classroom: array{classroom_id: int, name: string},
     *   primary_referral_id: int
     * }
     */
    private function authorizeStudentReferral(int $instructorId, int $studentId, ?int $referralId): array
    {
        $hasLifecycleCols = $this->hasReferralLifecycleColumns();
        $examSessionSelect = $hasLifecycleCols ? 'r.exam_session_id,' : 'NULL AS exam_session_id,';
        $sql = "SELECT r.id AS referral_id,
                       r.classroom_id,
                       {$examSessionSelect}
                       ds.session_date,
                       c.name AS classroom_name
                  FROM remedial_referrals r
                  INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  LEFT JOIN daily_sessions ds ON ds.id = r.daily_session_id
                 WHERE r.student_id = :student_id
                   AND c.instructor_id = :instructor_id
                   AND r.status != 'cancelled'";
        $params = [
            'student_id' => $studentId,
            'instructor_id' => $instructorId,
        ];
        if ($referralId !== null) {
            $sql .= ' AND r.id = :referral_id';
            $params['referral_id'] = $referralId;
        }
        $sql .= ' ORDER BY r.id DESC';

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            throw new ApiException('این دانش‌آموز به کلاس‌های شما ارجاع نشده است.', 403, 'FORBIDDEN');
        }

        $classroomIds = array_values(array_unique(array_map(
            static fn (array $r): int => (int) $r['classroom_id'],
            $rows
        )));
        $lessonsByClassroom = $this->loadClassroomLessons($classroomIds);

        $referrals = [];
        $unionLessons = [];
        foreach ($rows as $row) {
            $cid = (int) $row['classroom_id'];
            $lessons = $lessonsByClassroom[$cid] ?? [];
            $referrals[] = [
                'referral_id' => (int) $row['referral_id'],
                'classroom_id' => $cid,
                'classroom_name' => (string) $row['classroom_name'],
                'lessons' => $lessons,
                'exam_session_id' => isset($row['exam_session_id']) && $row['exam_session_id'] !== null && (int) $row['exam_session_id'] > 0
                    ? (int) $row['exam_session_id']
                    : null,
                'session_date' => isset($row['session_date']) && $row['session_date'] !== null && trim((string) $row['session_date']) !== ''
                    ? trim((string) $row['session_date'])
                    : null,
            ];
            foreach ($lessons as $lesson) {
                $unionLessons[$lesson] = $lesson;
            }
        }

        $first = $referrals[0];
        return [
            'referrals' => $referrals,
            'mapped_lessons' => array_values($unionLessons),
            'primary_classroom' => [
                'classroom_id' => $first['classroom_id'],
                'name' => $first['classroom_name'],
            ],
            'primary_referral_id' => $first['referral_id'],
        ];
    }

    /**
     * @param array<int, int> $classroomIds
     * @return array<int, array<int, string>>
     */
    private function loadClassroomLessons(array $classroomIds): array
    {
        if ($classroomIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($classroomIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT classroom_id, standard_lesson
               FROM classroom_lessons
              WHERE classroom_id IN ({$placeholders})
              ORDER BY standard_lesson ASC"
        );
        $stmt->execute($classroomIds);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $canonical = $this->catalog->canonicalize((string) $row['standard_lesson']);
            if ($canonical !== null) {
                $map[(int) $row['classroom_id']][$canonical] = $canonical;
            }
        }

        return array_map(static fn (array $set): array => array_values($set), $map);
    }

    private function isInstructorAbsentToday(int $instructorId): bool
    {
        $stmt = $this->db()->prepare(
            'SELECT status
               FROM tutoring_teacher_status_log
              WHERE instructor_id = :instructor_id
                AND status_date = :status_date
                AND ended_at IS NULL
              ORDER BY id DESC
              LIMIT 1'
        );
        $stmt->execute([
            'instructor_id' => $instructorId,
            'status_date' => IranDay::today(),
        ]);
        $status = $stmt->fetchColumn();

        return $status === 'absent';
    }

    /**
     * @return array{id: int, name: string, grade: ?int, field: ?string}
     */
    private function loadStudent(int $studentId): array
    {
        $stmt = $this->db()->prepare('SELECT id, name, grade, field FROM students WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('دانش‌آموز یافت نشد.', 404, 'NOT_FOUND');
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'grade' => $row['grade'] !== null ? (int) $row['grade'] : null,
            'field' => $row['field'] !== null ? (string) $row['field'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requireExamSession(int $examSessionId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, student_id, exam_date, shelf_name_snapshot
               FROM exam_sessions
              WHERE id = :id
              LIMIT 1'
        );
        $stmt->execute(['id' => $examSessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('جلسه آزمون یافت نشد.', 404, 'NOT_FOUND');
        }

        return $row;
    }

    /**
     * Authoritative finalized check: exam_answer_sheets.status === 'applied'.
     * Never relies on exam_results.result_source alone.
     *
     * @return array{status: string, message: ?string, sheet: ?array<string, mixed>}
     */
    private function inspectAnswerSheetState(int $examSessionId, int $studentId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT id, exam_session_id, student_id, status, grading_json
               FROM exam_answer_sheets
              WHERE exam_session_id = :exam_session_id
                AND student_id = :student_id
              LIMIT 1'
        );
        $stmt->execute([
            'exam_session_id' => $examSessionId,
            'student_id' => $studentId,
        ]);
        $sheet = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($sheet)) {
            if ((string) $sheet['status'] === 'applied') {
                return ['status' => 'applied', 'message' => null, 'sheet' => $sheet];
            }
            return [
                'status' => 'sheet_not_finalized',
                'message' => 'پاسخبرگ الکترونیک این آزمون هنوز نهایی نشده است.',
                'sheet' => null,
            ];
        }

        $resStmt = $this->db()->prepare(
            'SELECT result_source
               FROM exam_results
              WHERE exam_session_id = :exam_session_id
                AND student_id = :student_id'
        );
        $resStmt->execute([
            'exam_session_id' => $examSessionId,
            'student_id' => $studentId,
        ]);
        $sources = array_column($resStmt->fetchAll(PDO::FETCH_ASSOC), 'result_source');
        if (in_array('electronic', $sources, true)) {
            return [
                'status' => 'sheet_not_finalized',
                'message' => 'پاسخبرگ الکترونیک این آزمون هنوز نهایی نشده است.',
                'sheet' => null,
            ];
        }

        return [
            'status' => 'manual_exam',
            'message' => 'این آزمون به‌صورت دستی ثبت شده و نمایش سؤال‌های آن فعال نیست.',
            'sheet' => null,
        ];
    }

    /**
     * Scope listed exams to the exact exam_session_id linked to the referral (preferred),
     * falling back to the referral's daily_sessions.session_date when no exam_session_id is set.
     *
     * @param array<int, array{referral_id: int, classroom_id: int, classroom_name: string, lessons: array<int, string>, exam_session_id: ?int, session_date: ?string}> $referrals
     * @return array<int, array<string, mixed>>
     */
    private function loadStudentExamSummaries(int $studentId, array $referrals = [], ?int $referralId = null): array
    {
        $scopedIds = [];
        $scopedDates = [];
        foreach ($referrals as $ref) {
            if ($ref['exam_session_id'] !== null && $ref['exam_session_id'] > 0) {
                $scopedIds[$ref['exam_session_id']] = $ref['exam_session_id'];
            } elseif ($ref['session_date'] !== null && $ref['session_date'] !== '') {
                $scopedDates[$ref['session_date']] = $ref['session_date'];
            }
        }

        $where = ['es.student_id = ?'];
        $params = [$studentId];

        if ($scopedIds !== [] || $scopedDates !== []) {
            $clauses = [];
            if ($scopedIds !== []) {
                $ph = implode(',', array_fill(0, count($scopedIds), '?'));
                $clauses[] = "es.id IN ({$ph})";
                foreach ($scopedIds as $id) {
                    $params[] = $id;
                }
            }
            if ($scopedDates !== []) {
                $ph = implode(',', array_fill(0, count($scopedDates), '?'));
                $clauses[] = "es.exam_date IN ({$ph})";
                foreach ($scopedDates as $date) {
                    $params[] = $date;
                }
            }
            $where[] = '(' . implode(' OR ', $clauses) . ')';
        } elseif ($referralId !== null) {
            // Specific referral passed without either exam_session_id or session_date:
            // never leak unrelated historical exam shelves.
            return [];
        }

        $whereSql = implode(' AND ', $where);
        $stmt = $this->db()->prepare(
            "SELECT es.id AS exam_session_id,
                    es.exam_date,
                    es.shelf_name_snapshot,
                    eas.status AS sheet_status
               FROM exam_sessions es
               LEFT JOIN exam_answer_sheets eas
                 ON eas.exam_session_id = es.id
                AND eas.student_id = es.student_id
              WHERE {$whereSql}
              ORDER BY es.exam_date DESC, es.id DESC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sessionIds = array_map(static fn (array $r): int => (int) $r['exam_session_id'], $rows);
        $electronicResultSessions = [];
        if ($sessionIds !== []) {
            $placeholders = implode(',', array_fill(0, count($sessionIds), '?'));
            $rs = $this->db()->prepare(
                "SELECT DISTINCT exam_session_id
                   FROM exam_results
                  WHERE student_id = ?
                    AND exam_session_id IN ({$placeholders})
                    AND result_source = 'electronic'"
            );
            $rs->execute(array_merge([$studentId], $sessionIds));
            foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $electronicResultSessions[(int) $r['exam_session_id']] = true;
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $sid = (int) $row['exam_session_id'];
            $sheetStatus = $row['sheet_status'] !== null ? (string) $row['sheet_status'] : null;

            if ($sheetStatus === 'applied') {
                $kind = 'electronic_finalized';
                $message = null;
                $canOpen = true;
            } elseif ($sheetStatus === 'draft' || isset($electronicResultSessions[$sid])) {
                $kind = 'sheet_not_finalized';
                $message = 'پاسخبرگ الکترونیک این آزمون هنوز نهایی نشده است.';
                $canOpen = false;
            } else {
                $kind = 'manual_exam';
                $message = 'این آزمون به‌صورت دستی ثبت شده است.';
                $canOpen = false;
            }

            $items[] = [
                'exam_session_id' => $sid,
                'exam_date' => (string) $row['exam_date'],
                'shelf_name' => (string) ($row['shelf_name_snapshot'] ?? ''),
                'status_kind' => $kind,
                'status_message' => $message,
                'can_open' => $canOpen,
            ];
        }

        return $items;
    }

    /**
     * Batch-load question content and part-level lessons for grading units.
     *
     * @param array<int, mixed> $perQuestion
     * @return array{questions: array<string, array<string, mixed>>, parts: array<int, array<int, ?string>>}
     */
    private function loadQuestionContentAndLessons(array $perQuestion): array
    {
        $ids = [];
        foreach ($perQuestion as $item) {
            if (is_array($item) && isset($item['question_id'])) {
                $id = trim((string) $item['question_id']);
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
        }
        if ($ids === []) {
            return ['questions' => [], 'parts' => []];
        }

        $idList = array_keys($ids);
        $placeholders = implode(',', array_fill(0, count($idList), '?'));
        $stmt = $this->db()->prepare(
            "SELECT id, lernito_id, question_html, choices_json, sub_questions_json, primary_lesson, answer_html, answer_key_json
               FROM lernito_questions
              WHERE lernito_id IN ({$placeholders})"
        );
        $stmt->execute($idList);

        $questions = [];
        $numericIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $questions[(string) $row['lernito_id']] = $row;
            $numericIds[] = (int) $row['id'];
        }

        $parts = [];
        if ($numericIds !== []) {
            $partPlaceholders = implode(',', array_fill(0, count($numericIds), '?'));
            $pStmt = $this->db()->prepare(
                "SELECT question_id, part_index, lesson
                   FROM lernito_question_parts
                  WHERE question_id IN ({$partPlaceholders})"
            );
            $pStmt->execute($numericIds);
            foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
                $parts[(int) $pRow['question_id']][(int) $pRow['part_index']] = $pRow['lesson'] !== null
                    ? (string) $pRow['lesson']
                    : null;
            }
        }

        return ['questions' => $questions, 'parts' => $parts];
    }

    /**
     * @param array<string, mixed>|null $question
     * @return array{available: bool, parent_question_html: string, question_html: string, choices: array<int, string>, answer_html: ?string}
     */
    private function resolveUnitContent(?array $question, ?int $subPartIndex): array
    {
        if (!is_array($question)) {
            return [
                'available' => false,
                'parent_question_html' => '',
                'question_html' => '',
                'choices' => [],
                'answer_html' => null,
            ];
        }

        $parentHtml = QuestionHtmlSanitizer::sanitizeHtml((string) ($question['question_html'] ?? ''));
        $choices = $this->decodeJsonArray($question['choices_json'] ?? null) ?? [];
        $questionHtml = $parentHtml;
        $answerHtmlRaw = is_string($question['answer_html'] ?? null) ? trim((string) $question['answer_html']) : '';

        if ($subPartIndex !== null) {
            $subParts = $this->decodeJsonArray($question['sub_questions_json'] ?? null) ?? [];
            $part = $subParts[$subPartIndex] ?? null;
            if (!is_array($part)) {
                return [
                    'available' => false,
                    'parent_question_html' => $parentHtml,
                    'question_html' => '',
                    'choices' => [],
                    'answer_html' => null,
                ];
            }
            $questionHtml = QuestionHtmlSanitizer::sanitizeHtml((string) ($part['question'] ?? ''));
            $choices = is_array($part['choices'] ?? null) ? $part['choices'] : [];

            $answerKeyData = $this->decodeJsonArray($question['answer_key_json'] ?? null) ?? [];
            $subAnswers = is_array($answerKeyData['sub_questions'] ?? null) ? $answerKeyData['sub_questions'] : [];
            $subAns = is_array($subAnswers[$subPartIndex] ?? null) ? $subAnswers[$subPartIndex] : [];
            $answerHtmlRaw = isset($subAns['answer_html']) && is_string($subAns['answer_html'])
                ? trim($subAns['answer_html'])
                : (isset($part['answer']) && is_string($part['answer']) ? trim($part['answer']) : '');
        }

        $sanitized = QuestionHtmlSanitizer::sanitizeChoices($choices) ?? [];
        $answerHtml = $answerHtmlRaw !== ''
            ? QuestionHtmlSanitizer::sanitizeHtml($answerHtmlRaw)
            : null;
        if ($answerHtml !== null && trim($answerHtml) === '') {
            $answerHtml = null;
        }

        return [
            'available' => true,
            'parent_question_html' => $parentHtml,
            'question_html' => $questionHtml,
            'choices' => array_values(array_map('strval', $sanitized)),
            'answer_html' => $answerHtml,
        ];
    }

    /**
     * Build the teacher-scoped subject report card (strictly limited to `$allowedLessons`).
     *
     * @param array<int, string> $allowedLessons
     * @param array<int, array<string, mixed>> $visibleQuestions
     * @return array{lessons: array<int, array<string, mixed>>}
     */
    private function buildSubjectReportCard(
        int $studentId,
        int $examSessionId,
        string $examDate,
        array $allowedLessons,
        ?string $studentField,
        array $visibleQuestions
    ): array {
        $lessons = [];
        try {
            $stmt = $this->db()->prepare(
                'SELECT subject, chapter, total_q, correct, wrong, skipped, percentage
                   FROM exam_results
                  WHERE student_id = :sid
                    AND (exam_session_id = :esid OR (exam_session_id IS NULL AND exam_date = :exam_date))
                  ORDER BY id ASC'
            );
            $stmt->execute([
                ':sid'       => $studentId,
                ':esid'      => $examSessionId,
                ':exam_date' => $examDate,
            ]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rawSubject = trim((string) ($row['subject'] ?? ''));
                if ($rawSubject === '') {
                    continue;
                }
                $resolved = $this->catalog->resolveQuestionLesson(['lesson' => $rawSubject], null, $rawSubject, $studentField);
                $canonical = $resolved['canonical_lesson'];
                if ($canonical === null || !$this->catalog->isLessonAllowed($canonical, $allowedLessons)) {
                    continue;
                }
                $lessons[] = [
                    'subject'         => $rawSubject,
                    'standard_lesson' => $canonical,
                    'chapter'         => $row['chapter'] !== null ? (string) $row['chapter'] : null,
                    'total_q'         => (int) ($row['total_q'] ?? 0),
                    'correct'         => (int) ($row['correct'] ?? 0),
                    'wrong'           => (int) ($row['wrong'] ?? 0),
                    'skipped'         => (int) ($row['skipped'] ?? 0),
                    'percentage'      => isset($row['percentage']) && $row['percentage'] !== null ? (float) $row['percentage'] : null,
                ];
            }
        } catch (\Throwable) {
            $lessons = [];
        }

        // If exam_results rows aren't matched by normalizeLesson, aggregate straight from the teacher's graded questions
        if ($lessons === [] && $visibleQuestions !== []) {
            $buckets = [];
            foreach ($visibleQuestions as $q) {
                $lesson = (string) ($q['standard_lesson'] ?? '');
                if ($lesson === '') {
                    continue;
                }
                if (!isset($buckets[$lesson])) {
                    $buckets[$lesson] = [
                        'subject'         => $lesson,
                        'standard_lesson' => $lesson,
                        'chapter'         => null,
                        'total_q'         => 0,
                        'correct'         => 0,
                        'wrong'           => 0,
                        'skipped'         => 0,
                        'percentage'      => null,
                    ];
                }
                $buckets[$lesson]['total_q']++;
                if ($q['outcome'] === 'correct') {
                    $buckets[$lesson]['correct']++;
                } elseif ($q['outcome'] === 'wrong') {
                    $buckets[$lesson]['wrong']++;
                } elseif ($q['outcome'] === 'blank') {
                    $buckets[$lesson]['skipped']++;
                }
            }
            foreach ($buckets as &$b) {
                $b['percentage'] = $b['total_q'] > 0
                    ? round((($b['correct'] * 3) - $b['wrong']) * 100 / ($b['total_q'] * 3), 2)
                    : 0.0;
            }
            unset($b);
            $lessons = array_values($buckets);
        }

        return ['lessons' => $lessons];
    }

    private function hasReferralLifecycleColumns(): bool
    {
        if ($this->hasReferralLifecycleColsCache !== null) {
            return $this->hasReferralLifecycleColsCache;
        }
        try {
            $driver = strtolower((string) $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME));
            if ($driver === 'sqlite') {
                $cols = $this->db()->query('PRAGMA table_info(remedial_referrals)')?->fetchAll(PDO::FETCH_ASSOC) ?? [];
                $names = array_column($cols, 'name');
                return $this->hasReferralLifecycleColsCache = (
                    in_array('exam_session_id', $names, true) && in_array('teacher_comment', $names, true)
                );
            }
            $cStmt = $this->db()->query("SHOW COLUMNS FROM remedial_referrals LIKE 'teacher_comment'");
            return $this->hasReferralLifecycleColsCache = ($cStmt && $cStmt->fetch() !== false);
        } catch (\Throwable) {
            return $this->hasReferralLifecycleColsCache = false;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadReferralSummary(?int $referralId, int $instructorId): ?array
    {
        if ($referralId === null || $referralId <= 0) {
            return null;
        }
        try {
            $hasCols = $this->hasReferralLifecycleColumns();
            $extra = $hasCols
                ? 'r.exam_session_id, r.teacher_comment, r.comment_updated_at,'
                : 'NULL AS exam_session_id, NULL AS teacher_comment, NULL AS comment_updated_at,';
            $stmt = $this->db()->prepare(
                "SELECT r.id, r.status, r.student_id, r.classroom_id, {$extra} c.name AS classroom_name
                   FROM remedial_referrals r
                   INNER JOIN tutoring_classrooms c ON c.id = r.classroom_id
                  WHERE r.id = :id AND c.instructor_id = :instructor_id
                  LIMIT 1"
            );
            $stmt->execute([':id' => $referralId, ':instructor_id' => $instructorId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $mcStmt = $this->db()->prepare('SELECT COUNT(*) FROM teacher_question_marks WHERE referral_id = :rid');
            $mcStmt->execute([':rid' => $referralId]);
            $markedCount = (int) $mcStmt->fetchColumn();

            return [
                'id'                 => (int) $row['id'],
                'status'             => (string) $row['status'],
                'student_id'         => (int) $row['student_id'],
                'classroom_id'       => (int) $row['classroom_id'],
                'classroom_name'     => (string) ($row['classroom_name'] ?? ''),
                'exam_session_id'    => $row['exam_session_id'] !== null ? (int) $row['exam_session_id'] : null,
                'teacher_comment'    => $row['teacher_comment'] !== null ? (string) $row['teacher_comment'] : null,
                'comment_updated_at' => $row['comment_updated_at'] ?? null,
                'marked_count'       => $markedCount,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, array<string, mixed>> keyed by "lernito_question_id|unit_key"
     */
    private function loadMarksForSession(int $studentId, int $examSessionId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT m.id, m.student_id, m.exam_session_id, m.lernito_question_id, m.sub_part_index,
                    m.unit_key, m.standard_lesson_snapshot, m.instructor_id, m.classroom_id,
                    m.referral_id, m.created_at, m.updated_at,
                    i.name AS instructor_name
               FROM teacher_question_marks m
               LEFT JOIN instructors i ON i.id = m.instructor_id
              WHERE m.student_id = :student_id
                AND m.exam_session_id = :exam_session_id'
        );
        $stmt->execute([
            'student_id' => $studentId,
            'exam_session_id' => $examSessionId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $markIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $tagsByMark = $this->loadTagsByMarkIds($markIds);

        $map = [];
        foreach ($rows as $row) {
            $mark = $this->shapeMark($row, $tagsByMark[(int) $row['id']] ?? []);
            $key = $mark['lernito_question_id'] . '|' . $mark['unit_key'];
            $map[$key] = $mark;
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadMarkById(int $markId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT m.id, m.student_id, m.exam_session_id, m.lernito_question_id, m.sub_part_index,
                    m.unit_key, m.standard_lesson_snapshot, m.instructor_id, m.classroom_id,
                    m.referral_id, m.created_at, m.updated_at,
                    i.name AS instructor_name
               FROM teacher_question_marks m
               LEFT JOIN instructors i ON i.id = m.instructor_id
              WHERE m.id = :id
              LIMIT 1'
        );
        $stmt->execute(['id' => $markId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('علامت ذخیره شده یافت نشد.', 500, 'INTERNAL_ERROR');
        }

        $tagsByMark = $this->loadTagsByMarkIds([$markId]);
        return $this->shapeMark($row, $tagsByMark[$markId] ?? []);
    }

    /**
     * @param array<int, int> $markIds
     * @return array<int, array<int, array{id: int, slug: string, label: string}>>
     */
    private function loadTagsByMarkIds(array $markIds): array
    {
        if ($markIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($markIds), '?'));
        $stmt = $this->db()->prepare(
            "SELECT mt.mark_id, t.id, t.slug, t.label
               FROM teacher_question_mark_tags mt
               INNER JOIN question_mark_tags t ON t.id = mt.tag_id
              WHERE mt.mark_id IN ({$placeholders})
              ORDER BY t.sort_order ASC, t.id ASC"
        );
        $stmt->execute($markIds);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['mark_id']][] = [
                'id' => (int) $row['id'],
                'slug' => (string) $row['slug'],
                'label' => (string) $row['label'],
            ];
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array{id: int, slug: string, label: string}> $tags
     * @return array<string, mixed>
     */
    private function shapeMark(array $row, array $tags): array
    {
        return [
            'id' => (int) $row['id'],
            'student_id' => (int) $row['student_id'],
            'exam_session_id' => (int) $row['exam_session_id'],
            'lernito_question_id' => (string) $row['lernito_question_id'],
            'sub_part_index' => $row['sub_part_index'] !== null ? (int) $row['sub_part_index'] : null,
            'unit_key' => (string) $row['unit_key'],
            'standard_lesson' => $row['standard_lesson_snapshot'] !== null ? (string) $row['standard_lesson_snapshot'] : null,
            'instructor_id' => (int) $row['instructor_id'],
            'instructor_name' => $row['instructor_name'] !== null ? (string) $row['instructor_name'] : null,
            'classroom_id' => $row['classroom_id'] !== null ? (int) $row['classroom_id'] : null,
            'referral_id' => $row['referral_id'] !== null ? (int) $row['referral_id'] : null,
            'tags' => $tags,
            'tag_ids' => array_map(static fn (array $t): int => $t['id'], $tags),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Validate optional multi-select tag IDs against active question_mark_tags.
     *
     * @return array<int, int>
     */
    private function validateTagIds(mixed $rawTagIds): array
    {
        if ($rawTagIds === null || $rawTagIds === []) {
            return [];
        }
        if (!is_array($rawTagIds)) {
            throw new ApiException('فهرست تگ‌ها باید آرایه باشد.', 422, 'VALIDATION_ERROR');
        }

        $ids = [];
        foreach ($rawTagIds as $rawId) {
            if (!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) {
                throw new ApiException('شناسه تگ نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $id = (int) $rawId;
            if ($id <= 0) {
                throw new ApiException('شناسه تگ نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db()->prepare(
            "SELECT id FROM question_mark_tags WHERE is_active = 1 AND id IN ({$placeholders})"
        );
        $stmt->execute($ids);
        $valid = array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id'));
        if (count($valid) !== count($ids)) {
            throw new ApiException('یک یا چند تگ انتخاب‌شده نامعتبر یا غیرفعال است.', 422, 'VALIDATION_ERROR');
        }

        return $ids;
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $n = (int) $value;
            return $n > 0 ? $n : null;
        }
        throw new ApiException('شناسه عددی نامعتبر است.', 422, 'VALIDATION_ERROR');
    }

    private function parseSubPartIndex(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new ApiException('شاخص زیرسؤال نامعتبر است.', 422, 'VALIDATION_ERROR');
    }

    private function logUnmapped(
        int $examSessionId,
        string $questionId,
        ?int $subPartIndex,
        string $rawLabel,
        string $source
    ): void {
        ($this->warningLogger)('Unmapped question lesson skipped for teacher view', [
            'exam_session_id' => $examSessionId,
            'lernito_question_id' => $questionId,
            'sub_part_index' => $subPartIndex,
            'raw_label' => $rawLabel,
            'label_source' => $source,
        ]);
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private function decodeJsonArray(mixed $value): ?array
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

    private function db(): PDO
    {
        return $this->db ?? Database::getConnection();
    }
}
