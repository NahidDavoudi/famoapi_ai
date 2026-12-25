<?php

declare(strict_types=1);

namespace Tests\Modules\TeacherQuestions;

use App\Core\Auth;
use App\Modules\Bot\IranDay;
use App\Modules\Exams\AnswerSheet;
use App\Modules\Exams\StandardLessonCatalog;
use App\Modules\TeacherQuestions\TeacherQuestionService;
use Psr\Http\Message\ServerRequestInterface;
use Tests\TestCase;

final class TeacherQuestionMarkingTest extends TestCase
{
    private const PREFIX = 'TQM_TST_';
    private const FIELD = 'تجربی';

    /** @var array<int, int> */
    private array $studentIds = [];
    /** @var array<int, int> */
    private array $instructorIds = [];
    /** @var array<int, int> */
    private array $userIds = [];
    /** @var array<int, int> */
    private array $classroomIds = [];
    /** @var array<int, int> */
    private array $dailySessionIds = [];
    /** @var array<int, int> */
    private array $examSessionIds = [];
    /** @var array<int, string> */
    private array $lernitoIds = [];
    /** @var array<int, int> */
    private array $shelfIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        if ($this->studentIds !== []) {
            $in = implode(',', array_map('intval', $this->studentIds));
            $this->db->exec("DELETE FROM teacher_question_marks WHERE student_id IN ({$in})");
            $this->db->exec("DELETE FROM remedial_referrals WHERE student_id IN ({$in})");
            $this->db->exec("DELETE FROM exam_results WHERE student_id IN ({$in})");
            $this->db->exec("DELETE FROM exam_answer_sheets WHERE student_id IN ({$in})");
            $this->db->exec("DELETE FROM exam_sessions WHERE student_id IN ({$in})");
            $this->db->exec("DELETE FROM students WHERE id IN ({$in})");
        }
        if ($this->examSessionIds !== []) {
            $in = implode(',', array_map('intval', $this->examSessionIds));
            $this->db->exec("DELETE FROM teacher_question_marks WHERE exam_session_id IN ({$in})");
            $this->db->exec("DELETE FROM exam_answer_sheets WHERE exam_session_id IN ({$in})");
            $this->db->exec("DELETE FROM exam_sessions WHERE id IN ({$in})");
        }
        if ($this->dailySessionIds !== []) {
            $in = implode(',', array_map('intval', $this->dailySessionIds));
            $this->db->exec("DELETE FROM remedial_referrals WHERE daily_session_id IN ({$in})");
            $this->db->exec("DELETE FROM daily_sessions WHERE id IN ({$in})");
        }
        if ($this->classroomIds !== []) {
            $in = implode(',', array_map('intval', $this->classroomIds));
            $this->db->exec("DELETE FROM classroom_lessons WHERE classroom_id IN ({$in})");
            $this->db->exec("DELETE FROM tutoring_classroom_audit_logs WHERE classroom_id IN ({$in})");
            $this->db->exec("DELETE FROM tutoring_classrooms WHERE id IN ({$in})");
        }
        if ($this->instructorIds !== []) {
            $in = implode(',', array_map('intval', $this->instructorIds));
            $this->db->exec("DELETE FROM tutoring_teacher_status_log WHERE instructor_id IN ({$in})");
            $this->db->exec("DELETE FROM instructors WHERE id IN ({$in})");
        }
        if ($this->userIds !== []) {
            $in = implode(',', array_map('intval', $this->userIds));
            $this->db->exec("DELETE FROM users WHERE id IN ({$in})");
        }
        if ($this->lernitoIds !== []) {
            $stmt = $this->db->prepare(
                'DELETE FROM lernito_question_parts WHERE question_id IN (SELECT id FROM lernito_questions WHERE lernito_id = ?)'
            );
            $delQ = $this->db->prepare('DELETE FROM lernito_questions WHERE lernito_id = ?');
            foreach ($this->lernitoIds as $lid) {
                $stmt->execute([$lid]);
                $delQ->execute([$lid]);
            }
        }
        if ($this->shelfIds !== []) {
            $in = implode(',', array_map('intval', $this->shelfIds));
            $this->db->exec("DELETE FROM lernito_shelves WHERE id IN ({$in})");
        }

        // Also sweep any leftover rows matching prefix
        $this->db->exec("DELETE FROM users WHERE username LIKE 'tqm_tst_%'");
        $this->db->exec("DELETE FROM daily_sessions WHERE session_date BETWEEN '2038-01-01' AND '2038-12-31'");
        $this->db->exec("DELETE FROM tutoring_classrooms WHERE name LIKE 'TQM_TST_%'");
        $this->db->exec("DELETE FROM instructors WHERE name LIKE 'TQM_TST_%'");
        $this->db->exec("DELETE FROM students WHERE name LIKE 'TQM_TST_%'");
        $this->db->exec("DELETE FROM lernito_questions WHERE lernito_id LIKE 'TQM_TST_%'");
        $this->db->exec("DELETE FROM lernito_shelves WHERE lernito_id LIKE 'TQM_TST_%'");

        $this->studentIds = [];
        $this->instructorIds = [];
        $this->userIds = [];
        $this->classroomIds = [];
        $this->dailySessionIds = [];
        $this->examSessionIds = [];
        $this->lernitoIds = [];
        $this->shelfIds = [];
    }

    /**
     * @param array<int, string> $lessons
     * @return array{user_id: int, instructor_id: int, classroom_id: int}
     */
    private function seedTeacherWithClassroom(string $label, array $lessons): array
    {
        $instStmt = $this->db->prepare(
            'INSERT INTO instructors (name, title, display_order, is_active) VALUES (?, ?, 0, 1)'
        );
        $instStmt->execute([self::PREFIX . 'Instructor_' . $label, 'مدرس ' . $label]);
        $instructorId = (int) $this->db->lastInsertId();
        $this->instructorIds[] = $instructorId;

        $userStmt = $this->db->prepare(
            "INSERT INTO users (username, password_hash, role, linked_id, is_active, created_at)
             VALUES (?, ?, 'teacher', ?, 1, NOW())"
        );
        $userStmt->execute([
            'tqm_tst_' . strtolower($label) . '_' . uniqid(),
            password_hash('pass1234', PASSWORD_DEFAULT),
            $instructorId,
        ]);
        $userId = (int) $this->db->lastInsertId();
        $this->userIds[] = $userId;

        $clsStmt = $this->db->prepare(
            'INSERT INTO tutoring_classrooms (name, instructor_id, sort_order, is_active, created_at)
             VALUES (?, ?, 1, 1, NOW())'
        );
        $clsStmt->execute([self::PREFIX . 'Room_' . $label, $instructorId]);
        $classroomId = (int) $this->db->lastInsertId();
        $this->classroomIds[] = $classroomId;

        $lessonStmt = $this->db->prepare(
            'INSERT INTO classroom_lessons (classroom_id, standard_lesson, created_at) VALUES (?, ?, NOW())'
        );
        foreach ($lessons as $lesson) {
            $lessonStmt->execute([$classroomId, $lesson]);
        }

        return [
            'user_id' => $userId,
            'instructor_id' => $instructorId,
            'classroom_id' => $classroomId,
        ];
    }

    private function seedTestStudent(string $label, string $field = self::FIELD, int $grade = 11): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO students (name, grade, field, is_active, created_at) VALUES (?, ?, ?, 1, NOW())'
        );
        $stmt->execute([self::PREFIX . 'Student_' . $label, $grade, $field]);
        $id = (int) $this->db->lastInsertId();
        $this->studentIds[] = $id;
        return $id;
    }

    private function seedDailySession(string $date = '2038-05-01'): int
    {
        $existing = $this->db->prepare('SELECT id FROM daily_sessions WHERE session_date = ? LIMIT 1');
        $existing->execute([$date]);
        $found = $existing->fetchColumn();
        if ($found !== false) {
            return (int) $found;
        }
        $stmt = $this->db->prepare(
            "INSERT INTO daily_sessions (session_date, status, opened_at) VALUES (?, 'open', NOW())"
        );
        $stmt->execute([$date]);
        $id = (int) $this->db->lastInsertId();
        $this->dailySessionIds[] = $id;
        return $id;
    }

    private function seedReferral(int $dailySessionId, int $studentId, int $classroomId, string $status = 'referred'): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO remedial_referrals (daily_session_id, student_id, classroom_id, status, referred_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([$dailySessionId, $studentId, $classroomId, $status]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * @param array<int, string>|null $subQuestions
     */
    private function seedQuestion(
        string $suffix,
        string $primaryLesson,
        ?string $partLesson = null,
        ?array $subQuestions = null
    ): string {
        $lid = self::PREFIX . 'Q_' . $suffix . '_' . substr(uniqid(), -6);
        $this->lernitoIds[] = $lid;
        $isMultipart = $subQuestions !== null && count($subQuestions) > 0 ? 1 : 0;
        $subJson = $isMultipart
            ? json_encode(array_map(
                static fn (string $text): array => [
                    'question' => "<p>{$text}</p>",
                    'choices' => ['الف', 'ب', 'ج', 'د'],
                ],
                $subQuestions
            ), JSON_UNESCAPED_UNICODE)
            : null;

        $stmt = $this->db->prepare(
            'INSERT INTO lernito_questions
                (lernito_id, source_account, question_type, is_multipart, is_descriptive, part_count,
                 question_html, choices_json, sub_questions_json, primary_lesson, raw_json, last_synced_at)
             VALUES
                (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([
            $lid,
            'test',
            'multiple_choice',
            $isMultipart,
            $isMultipart ? count($subQuestions) : 1,
            '<p>متن سؤال ' . $suffix . ' <img src="https://example.com/q.png" onerror="alert(1)" /></p><script>alert(2)</script>',
            json_encode(['گزینه ۱', 'گزینه ۲', 'گزینه ۳', 'گزینه ۴'], JSON_UNESCAPED_UNICODE),
            $subJson,
            $primaryLesson,
            '{}',
        ]);
        $qid = (int) $this->db->lastInsertId();

        $pStmt = $this->db->prepare(
            'INSERT INTO lernito_question_parts (question_id, part_index, part_type, is_descriptive, lesson)
             VALUES (?, ?, ?, 0, ?)'
        );
        if ($isMultipart) {
            foreach (array_keys($subQuestions) as $idx) {
                $pStmt->execute([$qid, $idx, 'multiple_choice', $partLesson]);
            }
        } else {
            $pStmt->execute([$qid, 0, 'multiple_choice', $partLesson]);
        }

        return $lid;
    }

    /**
     * @param array<int, array<string, mixed>> $perQuestion
     */
    private function seedExamSessionWithSheet(
        int $studentId,
        string $examDate,
        string $status,
        array $perQuestion,
        bool $createSheet = true
    ): int {
        $shelfStmt = $this->db->prepare(
            'INSERT INTO lernito_shelves (lernito_id, account, name, last_synced_at) VALUES (?, ?, ?, NOW())'
        );
        $shelfStmt->execute([self::PREFIX . 'SH_' . uniqid(), 'test', 'آزمون آزمایشی ' . $examDate]);
        $shelfId = (int) $this->db->lastInsertId();
        $this->shelfIds[] = $shelfId;

        $esStmt = $this->db->prepare(
            'INSERT INTO exam_sessions (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        );
        $esStmt->execute([$studentId, $shelfId, $examDate, 'آزمون آزمایشی ' . $examDate, 'test']);
        $examSessionId = (int) $this->db->lastInsertId();
        $this->examSessionIds[] = $examSessionId;

        if ($createSheet) {
            AnswerSheet::upsert($examSessionId, [
                'student_id' => $studentId,
                'raw_answers' => [],
                'key_snapshot' => [],
                'grading' => [
                    'position_encoding' => 'effective_units_v1',
                    'per_question' => $perQuestion,
                ],
                'excluded_units' => [],
                'warnings' => [],
                'question_count' => count($perQuestion),
                'correct_count' => 0,
                'wrong_count' => 0,
                'blank_count' => 0,
                'no_key_count' => 0,
                'status' => $status,
            ]);
        }

        return $examSessionId;
    }

    /**
     * @param array{user_id: int, instructor_id: int, classroom_id: int} $teacher
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    private function teacherReq(
        string $method,
        string $uri,
        array $teacher,
        array $body = [],
        array $query = []
    ): ServerRequestInterface {
        $token = Auth::encode([
            'id' => $teacher['user_id'],
            'role' => 'teacher',
            'instructor_id' => $teacher['instructor_id'],
        ]);
        $req = $this->jsonRequest($method, $uri, $body, ['Origin' => 'http://localhost']);
        if ($query !== []) {
            $req = $req->withQueryParams($query);
        }
        return $req->withCookieParams(['famo_jwt' => $token]);
    }

    /**
     * @return array<int, int>
     */
    private function activeTagIds(): array
    {
        return array_map(
            'intval',
            array_column(
                $this->db->query('SELECT id FROM question_mark_tags WHERE is_active = 1 ORDER BY sort_order ASC')->fetchAll(\PDO::FETCH_ASSOC),
                'id'
            )
        );
    }

    public function testTeacherCannotViewOrMarkAnotherStudentsExamsOrQuestions(): void
    {
        $physics = $this->seedTeacherWithClassroom('PhysA', ['فیزیک']);
        $chem = $this->seedTeacherWithClassroom('ChemB', ['شیمی']);
        $studentA = $this->seedTestStudent('A');
        $studentB = $this->seedTestStudent('B');
        $ds = $this->seedDailySession();
        $this->seedReferral($ds, $studentA, $physics['classroom_id']);
        $refB = $this->seedReferral($ds, $studentB, $chem['classroom_id']);

        $qChem = $this->seedQuestion('ChemOnly', 'شیمی', 'شیمی');
        $sessionB = $this->seedExamSessionWithSheet($studentB, '2038-05-01', 'applied', [
            ['position' => 1, 'parent_position' => 0, 'sub_part_index' => null, 'question_id' => $qChem, 'choice' => 0, 'correct' => 2, 'outcome' => 'wrong', 'lesson' => 'شیمی', 'canonical_lesson' => 'شیمی'],
        ]);

        // Physics teacher cannot list Student B's exams
        $resExams = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/students/{$studentB}/exams", $physics)
        );
        $this->assertJsonResponse($resExams, 403, null, 'FORBIDDEN');

        // Physics teacher cannot spoof instructor_id to impersonate Chem teacher
        $resSpoof = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$sessionB}/questions", $physics, [], [
                'instructor_id' => $chem['instructor_id'],
                'referral_id' => $refB,
            ])
        );
        $this->assertJsonResponse($resSpoof, 403, null, 'FORBIDDEN');

        // Physics teacher cannot read Student B's questions
        $resQuestions = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$sessionB}/questions", $physics)
        );
        $this->assertJsonResponse($resQuestions, 403, null, 'FORBIDDEN');

        // Physics teacher cannot mark or unmark Student B's question
        $resMark = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionB}/question-marks", $physics, [
                'lernito_question_id' => $qChem,
                'tag_ids' => [],
            ])
        );
        $this->assertJsonResponse($resMark, 403, null, 'FORBIDDEN');

        $resDel = $this->handleRequest(
            $this->teacherReq('DELETE', "/api/v1/teacher/exam-sessions/{$sessionB}/question-marks", $physics, [], [
                'lernito_question_id' => $qChem,
            ])
        );
        $this->assertJsonResponse($resDel, 403, null, 'FORBIDDEN');

        $cnt = (int) $this->db->query("SELECT COUNT(*) FROM teacher_question_marks WHERE exam_session_id = {$sessionB}")->fetchColumn();
        $this->assertSame(0, $cnt);
    }

    public function testTeacherOnlySeesAndMarksAllowedLessonsAndScienceGrant(): void
    {
        $physics = $this->seedTeacherWithClassroom('Phys', ['فیزیک']);
        $chem = $this->seedTeacherWithClassroom('Chem', ['شیمی']);
        $bio = $this->seedTeacherWithClassroom('Bio', ['زیست‌شناسی']);
        $math = $this->seedTeacherWithClassroom('Math', ['ریاضی']);

        $student = $this->seedTestStudent('Shared');
        $ds = $this->seedDailySession();
        $refPhys = $this->seedReferral($ds, $student, $physics['classroom_id']);
        $this->seedReferral($ds, $student, $chem['classroom_id']);
        $this->seedReferral($ds, $student, $bio['classroom_id']);
        $this->seedReferral($ds, $student, $math['classroom_id']);

        $qPhysCorrect = $this->seedQuestion('PhysOk', 'فیزیک', 'فیزیک');
        $qChemWrong = $this->seedQuestion('ChemNo', 'شیمی', 'شیمی');
        $qMathBlank = $this->seedQuestion('MathBlank', 'ریاضی', 'ریاضی');
        $qScience = $this->seedQuestion('Sci', 'علوم', 'علوم');

        $sessionId = $this->seedExamSessionWithSheet($student, '2038-05-02', 'applied', [
            ['position' => 1, 'parent_position' => 0, 'sub_part_index' => null, 'question_id' => $qPhysCorrect, 'choice' => 1, 'correct' => 1, 'outcome' => 'correct', 'lesson' => 'فیزیک', 'canonical_lesson' => 'فیزیک'],
            ['position' => 2, 'parent_position' => 1, 'sub_part_index' => null, 'question_id' => $qChemWrong, 'choice' => 0, 'correct' => 2, 'outcome' => 'wrong', 'lesson' => 'شیمی', 'canonical_lesson' => 'شیمی'],
            ['position' => 3, 'parent_position' => 2, 'sub_part_index' => null, 'question_id' => $qMathBlank, 'choice' => null, 'correct' => 3, 'outcome' => 'blank', 'lesson' => 'ریاضی', 'canonical_lesson' => 'ریاضی'],
            ['position' => 4, 'parent_position' => 3, 'sub_part_index' => null, 'question_id' => $qScience, 'choice' => 0, 'correct' => 1, 'outcome' => 'wrong', 'lesson' => 'علوم', 'canonical_lesson' => 'علوم'],
        ]);

        // Physics sees Physics (correct!) + Science, NOT Chemistry or Math
        $physRes = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$sessionId}/questions", $physics, [], ['referral_id' => $refPhys])
        );
        $physPayload = $this->assertJsonResponse($physRes, 200);
        $physIds = array_column($physPayload['data']['questions'], 'lernito_question_id');
        sort($physIds);
        $expectedPhys = [$qPhysCorrect, $qScience];
        sort($expectedPhys);
        $this->assertSame($expectedPhys, $physIds);

        // Verify HTML sanitizer stripped <script> and onerror while keeping image
        $qHtml = $physPayload['data']['questions'][0]['question_html'];
        $this->assertStringNotContainsString('<script', $qHtml);
        $this->assertStringNotContainsString('onerror', $qHtml);
        $this->assertStringContainsString('https://example.com/q.png', $qHtml);

        // Physics CANNOT mark Chemistry or Math question -> 403
        $chemMarkBlocked = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $physics, [
                'lernito_question_id' => $qChemWrong,
                'referral_id' => $refPhys,
                'tag_ids' => [],
            ])
        );
        $this->assertJsonResponse($chemMarkBlocked, 403, null, 'FORBIDDEN');

        // Chemistry & Biology ALSO see full Science question
        foreach ([$chem, $bio] as $sciTeacher) {
            $res = $this->handleRequest(
                $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$sessionId}/questions", $sciTeacher)
            );
            $payload = $this->assertJsonResponse($res, 200);
            $ids = array_column($payload['data']['questions'], 'lernito_question_id');
            $this->assertContains($qScience, $ids);
        }

        // Math teacher sees ONLY Math, NOT Science, and gets 403 marking Science
        $mathRes = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$sessionId}/questions", $math)
        );
        $mathPayload = $this->assertJsonResponse($mathRes, 200);
        $this->assertSame([$qMathBlank], array_column($mathPayload['data']['questions'], 'lernito_question_id'));

        $mathMarkSciBlocked = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $math, [
                'lernito_question_id' => $qScience,
                'tag_ids' => [],
            ])
        );
        $this->assertJsonResponse($mathMarkSciBlocked, 403, null, 'FORBIDDEN');
    }

    public function testMarkingSupportsCorrectQuestionsMultipartTagsNoDuplicatesAndSurvivesSheetEdit(): void
    {
        $physics = $this->seedTeacherWithClassroom('PhysM', ['فیزیک']);
        $student = $this->seedTestStudent('Mark');
        $ds = $this->seedDailySession();
        $this->seedReferral($ds, $student, $physics['classroom_id']);

        $qSingle = $this->seedQuestion('SingleOk', 'فیزیک', 'فیزیک');
        $qMulti = $this->seedQuestion('Multi', 'فیزیک', 'فیزیک', ['زیرسؤال اول', 'زیرسؤال دوم']);

        $perQuestion = [
            ['position' => 1, 'parent_position' => 0, 'sub_part_index' => null, 'question_id' => $qSingle, 'choice' => 2, 'correct' => 2, 'outcome' => 'correct', 'lesson' => 'فیزیک', 'canonical_lesson' => 'فیزیک'],
            ['position' => 2, 'parent_position' => 1, 'sub_part_index' => 0, 'question_id' => $qMulti, 'choice' => 0, 'correct' => 1, 'outcome' => 'wrong', 'lesson' => 'فیزیک', 'canonical_lesson' => 'فیزیک'],
            ['position' => 3, 'parent_position' => 1, 'sub_part_index' => 1, 'question_id' => $qMulti, 'choice' => null, 'correct' => 3, 'outcome' => 'blank', 'lesson' => 'فیزیک', 'canonical_lesson' => 'فیزیک'],
        ];
        $sessionId = $this->seedExamSessionWithSheet($student, '2038-05-03', 'applied', $perQuestion);
        $tagIds = $this->activeTagIds();
        $this->assertGreaterThanOrEqual(6, count($tagIds));

        // 1. Mark CORRECT question with no tags (one-tap) -> 201
        $markCorrect = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $physics, [
                'lernito_question_id' => $qSingle,
                'sub_part_index' => null,
                'tag_ids' => [],
            ])
        );
        $this->assertJsonResponse($markCorrect, 201);

        // 2. Re-mark same question with 2 tags -> 200 (idempotent, no duplicate!)
        $updateCorrect = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $physics, [
                'lernito_question_id' => $qSingle,
                'sub_part_index' => null,
                'tag_ids' => [$tagIds[0], $tagIds[2]],
            ])
        );
        $updData = $this->assertJsonResponse($updateCorrect, 200);
        $this->assertCount(2, $updData['data']['tags']);

        // 3. Invalid tag ID -> 422
        $badTag = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $physics, [
                'lernito_question_id' => $qSingle,
                'tag_ids' => [999999],
            ])
        );
        $this->assertJsonResponse($badTag, 422, null, 'VALIDATION_ERROR');

        // 4. Mark two distinct sub-parts of the same multipart question
        $m0 = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $physics, [
                'lernito_question_id' => $qMulti,
                'sub_part_index' => 0,
                'tag_ids' => [$tagIds[1]],
            ])
        );
        $this->assertJsonResponse($m0, 201);

        $m1 = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $physics, [
                'lernito_question_id' => $qMulti,
                'sub_part_index' => 1,
                'tag_ids' => [$tagIds[5]],
            ])
        );
        $this->assertJsonResponse($m1, 201);

        $totalMarks = (int) $this->db->query("SELECT COUNT(*) FROM teacher_question_marks WHERE exam_session_id = {$sessionId}")->fetchColumn();
        $this->assertSame(3, $totalMarks);

        // 5. Simulate editing/re-applying answer sheet (DELETE + INSERT on exam_answer_sheets) with shifted positions!
        $editedPerQuestion = [
            ['position' => 10, 'parent_position' => 9, 'sub_part_index' => 0, 'question_id' => $qMulti, 'choice' => 1, 'correct' => 1, 'outcome' => 'correct', 'lesson' => 'فیزیک', 'canonical_lesson' => 'فیزیک'],
            ['position' => 11, 'parent_position' => 9, 'sub_part_index' => 1, 'question_id' => $qMulti, 'choice' => null, 'correct' => 3, 'outcome' => 'blank', 'lesson' => 'فیزیک', 'canonical_lesson' => 'فیزیک'],
            ['position' => 12, 'parent_position' => 11, 'sub_part_index' => null, 'question_id' => $qSingle, 'choice' => 2, 'correct' => 2, 'outcome' => 'correct', 'lesson' => 'فیزیک', 'canonical_lesson' => 'فیزیک'],
        ];
        AnswerSheet::upsert($sessionId, [
            'student_id' => $student,
            'raw_answers' => [],
            'key_snapshot' => [],
            'grading' => [
                'position_encoding' => 'effective_units_v1',
                'per_question' => $editedPerQuestion,
            ],
            'excluded_units' => [],
            'warnings' => [],
            'question_count' => 3,
            'correct_count' => 2,
            'wrong_count' => 0,
            'blank_count' => 1,
            'no_key_count' => 0,
            'status' => 'applied',
        ]);

        $reload = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$sessionId}/questions", $physics)
        );
        $reloadData = $this->assertJsonResponse($reload, 200);
        $this->assertSame(3, $reloadData['data']['counts']['marked']);

        // 6. Unmark sub_part_index=0 -> only part:0 removed, part:1 stays intact
        $unmark = $this->handleRequest(
            $this->teacherReq('DELETE', "/api/v1/teacher/exam-sessions/{$sessionId}/question-marks", $physics, [], [
                'lernito_question_id' => $qMulti,
                'sub_part_index' => '0',
            ])
        );
        $unmarkData = $this->assertJsonResponse($unmark, 200);
        $this->assertTrue($unmarkData['data']['removed']);

        $remaining = (int) $this->db->query("SELECT COUNT(*) FROM teacher_question_marks WHERE exam_session_id = {$sessionId}")->fetchColumn();
        $this->assertSame(2, $remaining);
    }

    public function testAbsentInstructorManualExamDraftSheetAndUnmappedLesson(): void
    {
        $physics = $this->seedTeacherWithClassroom('PhysEdge', ['فیزیک']);
        $student = $this->seedTestStudent('Edge');
        $ds = $this->seedDailySession();
        $this->seedReferral($ds, $student, $physics['classroom_id']);

        // Manual exam (no answer sheet row)
        $manualSessionId = $this->seedExamSessionWithSheet($student, '2038-05-04', 'applied', [], false);
        $manualRes = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$manualSessionId}/questions", $physics)
        );
        $manualData = $this->assertJsonResponse($manualRes, 200);
        $this->assertSame('manual_exam', $manualData['data']['availability_status']);
        $this->assertNotEmpty($manualData['data']['availability_message']);

        // Draft sheet (NOT applied) even when exam_results has result_source='electronic'
        $draftSessionId = $this->seedExamSessionWithSheet($student, '2038-05-05', 'draft', []);
        $this->db->prepare(
            "INSERT INTO exam_results (student_id, exam_session_id, subject, exam_date, total_q, correct, wrong, skipped, result_source)
             VALUES (?, ?, 'فیزیک', '2038-05-05', 5, 2, 2, 1, 'electronic')"
        )->execute([$student, $draftSessionId]);

        $draftRes = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$draftSessionId}/questions", $physics)
        );
        $draftData = $this->assertJsonResponse($draftRes, 200);
        $this->assertSame('sheet_not_finalized', $draftData['data']['availability_status']);
        $this->assertNotEmpty($draftData['data']['availability_message']);

        // Unmapped question logged & blocked (using injectable logger directly on service)
        $qUnknown = $this->seedQuestion('Unknown', 'از من تا خدا', 'از من تا خدا');
        $qFallback = $this->seedQuestion('Fallback', 'فیزیک', '');
        $unmappedSessionId = $this->seedExamSessionWithSheet($student, '2038-05-06', 'applied', [
            ['position' => 1, 'parent_position' => 0, 'sub_part_index' => null, 'question_id' => $qUnknown, 'choice' => 0, 'correct' => 1, 'outcome' => 'wrong', 'lesson' => 'از من تا خدا'],
            ['position' => 2, 'parent_position' => 1, 'sub_part_index' => null, 'question_id' => $qFallback, 'choice' => 0, 'correct' => 1, 'outcome' => 'wrong', 'lesson' => ''],
        ]);
        $logs = [];
        $svc = new TeacherQuestionService(
            $this->db,
            new StandardLessonCatalog(),
            static function (string $msg, array $ctx) use (&$logs): void {
                $logs[] = ['message' => $msg, 'context' => $ctx];
            }
        );
        $userObj = (object) ['id' => $physics['user_id'], 'sub' => $physics['user_id'], 'role' => 'teacher', 'instructor_id' => $physics['instructor_id']];
        $loaded = $svc->getExamQuestions($userObj, $unmappedSessionId);
        $this->assertSame(1, $loaded['unmapped_count']);
        $this->assertCount(1, $logs);
        $this->assertSame($qUnknown, $logs[0]['context']['lernito_question_id']);
        // qFallback resolved from primary_lesson='فیزیک'
        $this->assertSame([$qFallback], array_column($loaded['questions'], 'lernito_question_id'));
        $this->assertSame('primary_lesson', $loaded['questions'][0]['lesson_source']);

        // Absent instructor sees clear message and cannot mark
        $this->db->prepare(
            "INSERT INTO tutoring_teacher_status_log (instructor_id, status, status_date, started_at)
             VALUES (?, 'absent', ?, NOW())"
        )->execute([$physics['instructor_id'], IranDay::today()]);

        $absentRes = $this->handleRequest(
            $this->teacherReq('GET', "/api/v1/teacher/exam-sessions/{$unmappedSessionId}/questions", $physics)
        );
        $absentData = $this->assertJsonResponse($absentRes, 200);
        $this->assertTrue($absentData['data']['instructor_absent']);
        $this->assertSame('instructor_absent', $absentData['data']['availability_status']);
        $this->assertSame([], $absentData['data']['questions']);

        $absentMark = $this->handleRequest(
            $this->teacherReq('PUT', "/api/v1/teacher/exam-sessions/{$unmappedSessionId}/question-marks", $physics, [
                'lernito_question_id' => $qFallback,
                'tag_ids' => [],
            ])
        );
        $this->assertJsonResponse($absentMark, 409, null, 'INSTRUCTOR_ABSENT');
    }

    public function testUpdateClassroomPersistsInstructorIdAndStandardLessonsWithoutOverwritingInstructor(): void
    {
        $teacher1 = $this->seedTeacherWithClassroom('Relink1', ['فیزیک']);
        $inst2Stmt = $this->db->prepare('INSERT INTO instructors (name, title, display_order, is_active) VALUES (?, ?, 0, 1)');
        $inst2Stmt->execute([self::PREFIX . 'OfficialTwo', 'مدرس شیمی اصلی']);
        $inst2Id = (int) $this->db->lastInsertId();
        $this->instructorIds[] = $inst2Id;

        $res = $this->handleRequest(
            $this->adminRequest('PATCH', "/api/v1/tutoring/classrooms/{$teacher1['classroom_id']}", [
                'name' => self::PREFIX . 'Room_Relinked',
                'instructor_id' => $inst2Id,
                'teacher_name' => 'ShouldNotOverwrite',
                'field' => 'تجربی',
                'lessons' => ['شیمی', 'زیست'],
            ], ['Origin' => 'http://localhost'])
        );
        $data = $this->assertJsonResponse($res, 200);
        $this->assertSame($inst2Id, $data['data']['instructor_id']);
        $this->assertSame(['زیست‌شناسی', 'شیمی'], $data['data']['lessons']);

        // Official instructor metadata must NOT be overwritten
        $inst2Row = $this->fetchOne('instructors', ['id' => $inst2Id]);
        $this->assertSame(self::PREFIX . 'OfficialTwo', $inst2Row['name']);
        $this->assertSame('مدرس شیمی اصلی', $inst2Row['title']);

        // Reject invalid lesson name with 422
        $badLesson = $this->handleRequest(
            $this->adminRequest('PATCH', "/api/v1/tutoring/classrooms/{$teacher1['classroom_id']}", [
                'lessons' => ['درس_جعلی'],
            ], ['Origin' => 'http://localhost'])
        );
        $this->assertJsonResponse($badLesson, 422, null, 'VALIDATION_ERROR');
    }
}
