<?php

declare(strict_types=1);

namespace Tests\Modules\Exams;

use App\Modules\Exams\StandardLessonCatalog;
use PHPUnit\Framework\TestCase;

final class StandardLessonCatalogTest extends TestCase
{
    private StandardLessonCatalog $catalog;

    protected function setUp(): void
    {
        $this->catalog = new StandardLessonCatalog();
    }

    public function testCatalogContainsSingleSourceStandardLessonsIncludingScience(): void
    {
        $lessons = $this->catalog->allStandardLessons();
        self::assertContains('فیزیک', $lessons);
        self::assertContains('شیمی', $lessons);
        self::assertContains('زیست‌شناسی', $lessons);
        self::assertContains('ریاضی', $lessons);
        self::assertContains('علوم', $lessons);
        self::assertSame('زیست‌شناسی', $this->catalog->canonicalize('زیست'));
        self::assertSame('زیست‌شناسی', $this->catalog->canonicalize('زیست شناسی'));
        self::assertNull($this->catalog->canonicalize('از من تا خدا'));
    }

    public function testScienceIsGrantedToPhysicsChemistryAndBiologyOnly(): void
    {
        foreach (['فیزیک', 'شیمی', 'زیست‌شناسی'] as $lesson) {
            $expanded = $this->catalog->expandAllowedLessons([$lesson]);
            self::assertTrue(
                $this->catalog->isLessonAllowed('علوم', $expanded),
                "{$lesson} should see middle-school علوم"
            );
            self::assertTrue($this->catalog->isLessonAllowed($lesson, $expanded));
        }

        $mathExpanded = $this->catalog->expandAllowedLessons(['ریاضی']);
        self::assertFalse($this->catalog->isLessonAllowed('علوم', $mathExpanded));

        $scienceExpanded = $this->catalog->expandAllowedLessons(['علوم']);
        self::assertTrue($this->catalog->isLessonAllowed('علوم', $scienceExpanded));
        self::assertFalse($this->catalog->isLessonAllowed('فیزیک', $scienceExpanded));
        self::assertFalse($this->catalog->isLessonAllowed('شیمی', $scienceExpanded));
        self::assertFalse($this->catalog->isLessonAllowed('زیست‌شناسی', $scienceExpanded));
    }

    public function testQuestionLessonResolutionFollowsStrictPriority(): void
    {
        // 1. Stored grading_json wins even if Lernito part/primary changed later.
        $fromGrading = $this->catalog->resolveQuestionLesson(
            ['canonical_lesson' => 'ریاضی', 'lesson' => 'حسابان'],
            'هندسه',
            'فیزیک',
            'تجربی'
        );
        self::assertSame('ریاضی', $fromGrading['canonical_lesson']);
        self::assertSame('grading_json', $fromGrading['source']);
        self::assertFalse($fromGrading['is_unmapped']);

        // 1b. Legacy grading_json with lesson only (no canonical_lesson) uses grouper rollup.
        $fromGradingLessonOnly = $this->catalog->resolveQuestionLesson(
            ['lesson' => 'حسابان 1'],
            'فیزیک',
            'شیمی',
            'تجربی'
        );
        self::assertSame('ریاضی', $fromGradingLessonOnly['canonical_lesson']);
        self::assertSame('grading_json', $fromGradingLessonOnly['source']);

        // 1c. Math-physics student keeps حسابان distinct.
        $mathPhysics = $this->catalog->resolveQuestionLesson(
            ['lesson' => 'حسابان 1'],
            'فیزیک',
            'شیمی',
            'ریاضی'
        );
        self::assertSame('حسابان', $mathPhysics['canonical_lesson']);
        self::assertSame('grading_json', $mathPhysics['source']);

        // 1d. Unmapped label in grading_json stays unmapped (never silently replaced).
        $unmappedGrading = $this->catalog->resolveQuestionLesson(
            ['lesson' => 'از من تا خدا', 'canonical_lesson' => 'از من تا خدا'],
            'فیزیک',
            'شیمی',
            'تجربی'
        );
        self::assertNull($unmappedGrading['canonical_lesson']);
        self::assertTrue($unmappedGrading['is_unmapped']);
        self::assertSame('grading_json', $unmappedGrading['source']);

        // 2. Fallback to lernito_question_parts.lesson when grading_json has no label.
        $fromPart = $this->catalog->resolveQuestionLesson(
            ['lesson' => '', 'canonical_lesson' => ''],
            'زیست',
            'فیزیک',
            'تجربی'
        );
        self::assertSame('زیست‌شناسی', $fromPart['canonical_lesson']);
        self::assertSame('lernito_question_parts', $fromPart['source']);

        // 3. Fallback to primary_lesson when both grading_json and part lesson are empty.
        $fromPrimary = $this->catalog->resolveQuestionLesson(
            [],
            null,
            'شیمی 2',
            'تجربی'
        );
        self::assertSame('شیمی', $fromPrimary['canonical_lesson']);
        self::assertSame('primary_lesson', $fromPrimary['source']);

        // 4. All empty => unmapped.
        $none = $this->catalog->resolveQuestionLesson([], '', '', 'تجربی');
        self::assertNull($none['canonical_lesson']);
        self::assertTrue($none['is_unmapped']);
        self::assertSame('none', $none['source']);
    }
}
