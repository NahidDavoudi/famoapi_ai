<?php

declare(strict_types=1);

namespace Tests\Modules\Exams;

use App\Modules\Exams\AnswerSheetSubjectGrouper;
use PHPUnit\Framework\TestCase;

/**
 * Pure tests for answer-sheet canonical grouping. These do not extend the
 * database-backed Tests\TestCase and build grading units directly.
 */
final class AnswerSheetSubjectGrouperTest extends TestCase
{
    private AnswerSheetSubjectGrouper $grouper;

    protected function setUp(): void
    {
        $this->grouper = new AnswerSheetSubjectGrouper();
    }

    public function testExperimentalMathFamilyRollsUpWithinTheSameGrade(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('حسابان', 'فصل مشتق', 'یازدهم', 'correct'),
            $this->unit('هندسه', 'فصل دایره', 'یازدهم', 'wrong'),
            $this->unit('ریاضی', 'فصل تابع', 'یازدهم', 'blank'),
        ], 'تجربی', 11);

        self::assertCount(1, $rows);
        self::assertSame('ریاضی', $rows[0]['subject']);
        self::assertSame('ریاضی', $rows[0]['canonical_lesson']);
        self::assertSame('یازدهم', $rows[0]['grade']);
        self::assertSame(3, $rows[0]['total_q']);
        self::assertSame(1, $rows[0]['correct']);
        self::assertSame(1, $rows[0]['wrong']);
        self::assertSame(1, $rows[0]['skipped']);
        self::assertSame('فصل مشتق، فصل دایره، فصل تابع', $rows[0]['chapter']);
    }

    public function testHumanitiesMathFamilyUsesRiaziVaAmar(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('حسابان', 'مبحث ۱', 'دوازدهم', 'correct'),
            $this->unit('آمار و احتمال', 'مبحث ۲', 'دوازدهم', 'wrong'),
            $this->unit('ریاضی', 'مبحث ۳', 'دوازدهم', 'blank'),
        ], 'انسانی', 12);

        self::assertCount(1, $rows);
        self::assertSame('ریاضی و آمار', $rows[0]['subject']);
        self::assertSame('ریاضی و آمار', $rows[0]['canonical_lesson']);
        self::assertSame(3, $rows[0]['total_q']);
    }

    public function testMathPhysicsDoesNotMergeDifferentMathCourses(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('حسابان', 'فصل ۱', 11, 'correct'),
            $this->unit('هندسه', 'فصل ۲', 11, 'wrong'),
        ], 'ریاضی', 11);

        self::assertCount(2, $rows);
        self::assertSame(['حسابان', 'هندسه'], array_column($rows, 'canonical_lesson'));
        self::assertSame(['حسابان', 'هندسه'], array_column($rows, 'subject'));
    }

    public function testBiologyRowsRemainSeparateAcrossGradesAndDisplayGrade(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('زیست', 'فصل ۱', 10, 'correct'),
            $this->unit('زیست‌شناسی', 'فصل ۲', 12, 'wrong'),
        ], 'تجربی', 12);

        self::assertCount(2, $rows);
        self::assertSame(['زیست‌شناسی دهم', 'زیست‌شناسی دوازدهم'], array_column($rows, 'subject'));
        self::assertSame(['دهم', 'دوازدهم'], array_column($rows, 'grade'));
    }

    public function testSpellingVariantsAndDifferentChaptersShareOneGradeRow(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('زیست شناسی', 'فصل ۱', 'دوازدهم', 'correct'),
            $this->unit('زیست‌شناسی ', 'فصل ۲', 'دوازدهم', 'wrong'),
        ], 'تجربی', 12);

        self::assertCount(1, $rows);
        self::assertSame('زیست‌شناسی', $rows[0]['subject']);
        self::assertSame(2, $rows[0]['total_q']);
        self::assertSame('فصل 1، فصل 2', $rows[0]['chapter']);
    }

    public function testMissingQuestionGradeFallsBackToStudentGradeAndFlagsRow(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('زیست شناسی', 'فصل ۱', null, 'correct'),
        ], 'تجربی', 10);

        self::assertCount(1, $rows);
        self::assertSame('دهم', $rows[0]['grade']);
        self::assertSame(['grade_inferred'], $rows[0]['flags']);
        self::assertSame('زیست‌شناسی', $rows[0]['subject']);
    }

    public function testGradeCanBeParsedFromLessonBeforeStudentFallback(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('حسابان دوازدهم', 'فصل ۱', null, 'correct'),
        ], 'ریاضی', 11);

        self::assertCount(1, $rows);
        self::assertSame('دوازدهم', $rows[0]['grade']);
        self::assertSame([], $rows[0]['flags']);
        self::assertSame('حسابان', $rows[0]['subject']);
    }

    public function testUnmappedLabelsRemainSeparateAndAreFlagged(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('درس ناشناخته A', 'فصل ۱', 10, 'correct'),
            $this->unit('درس ناشناخته B', 'فصل ۲', 10, 'wrong'),
            $this->unit('درس ناشناخته A ', 'فصل ۳', 10, 'blank'),
        ], 'ریاضی', 10);

        self::assertCount(2, $rows);
        self::assertSame('درس ناشناخته A', $rows[0]['subject']);
        self::assertContains('unmapped', $rows[0]['flags']);
        self::assertSame(2, $rows[0]['total_q']);
        self::assertSame('درس ناشناخته B', $rows[1]['subject']);
        self::assertContains('unmapped', $rows[1]['flags']);
    }

    public function testUnknownFieldDoesNotRollUpMathAndFlagsRows(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('حسابان', 'فصل ۱', 11, 'correct'),
            $this->unit('هندسه', 'فصل ۲', 11, 'wrong'),
        ], null, 11);

        self::assertCount(2, $rows);
        self::assertContains('field_unknown', $rows[0]['flags']);
        self::assertContains('field_unknown', $rows[1]['flags']);
    }

    public function testQuestionUsesTopicMatchingStudentFieldAndGrade(): void
    {
        $rows = $this->grouper->groupUnits([
            [
                'lesson' => 'هندسه',
                'chapter' => 'فصل پیش‌فرض',
                'grade' => 'دهم',
                'group_name' => 'ریاضی و فیزیک',
                'topics' => [
                    [
                        'lesson' => 'هندسه',
                        'chapter' => 'فصل گروه دیگر',
                        'grade' => 'دهم',
                        'group' => 'ریاضی و فیزیک',
                        'isMainTopic' => true,
                    ],
                    [
                        'lesson' => 'ریاضی',
                        'chapter' => 'فصل دانش‌آموز',
                        'grade' => 'دوازدهم',
                        'group' => 'علوم تجربی',
                        'isMainTopic' => true,
                    ],
                ],
                'outcome' => 'correct',
            ],
        ], 'تجربی', 12);

        self::assertCount(1, $rows);
        self::assertSame('ریاضی', $rows[0]['canonical_lesson']);
        self::assertSame('دوازدهم', $rows[0]['grade']);
        self::assertSame('فصل دانش‌آموز', $rows[0]['chapter']);
    }

    public function testQuestionGradeWinsOverStudentGradeAndDisplayAddsGradeOnlyWhenNeeded(): void
    {
        $rows = $this->grouper->groupUnits([
            $this->unit('زیست', 'فصل ۱', 10, 'correct'),
            $this->unit('زیست‌شناسی', 'فصل ۲', 12, 'wrong'),
        ], 'تجربی', 11);

        self::assertSame(['زیست‌شناسی دهم', 'زیست‌شناسی دوازدهم'], array_column($rows, 'subject'));
        self::assertSame(['دهم', 'دوازدهم'], array_column($rows, 'grade'));
    }

    /** @return array<string, mixed> */
    private function unit(string $lesson, string $chapter, int|string|null $grade, string $outcome): array
    {
        return [
            'lesson' => $lesson,
            'chapter' => $chapter,
            'grade' => $grade,
            'outcome' => $outcome,
        ];
    }
}
