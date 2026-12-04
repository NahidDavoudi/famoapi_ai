<?php

declare(strict_types=1);

namespace Tests\Modules\Curriculum;

use App\Modules\Curriculum\SubjectEquivalenceAnalyzer;
use PHPUnit\Framework\TestCase;

/**
 * Pure unit tests for SubjectEquivalenceAnalyzer (dry-run statistical Jaccard analysis).
 */
final class SubjectEquivalenceAnalyzerTest extends TestCase
{
    public function testAnalyzesCrossBranchPairsWithChapterAndSubtopicJaccardAndDecisionThresholds(): void
    {
        $rows = [
            // Segment: متوسطه 2
            ['id' => 1, 'parent_id' => null, 'label' => 'متوسطه 2', 'level' => 1, 'sort_order' => 0],
            // Two branches (groups)
            ['id' => 10, 'parent_id' => 1, 'label' => 'علوم تجربی', 'level' => 2, 'sort_order' => 0],
            ['id' => 20, 'parent_id' => 1, 'label' => 'ریاضی و فیزیک', 'level' => 2, 'sort_order' => 1],
            // Grades
            ['id' => 110, 'parent_id' => 10, 'label' => 'یازدهم', 'level' => 3, 'sort_order' => 0],
            ['id' => 111, 'parent_id' => 10, 'label' => 'دهم', 'level' => 3, 'sort_order' => 1],
            ['id' => 210, 'parent_id' => 20, 'label' => 'یازدهم', 'level' => 3, 'sort_order' => 0],

            // Pair 1: شیمی یازدهم (3/3 chapters identical -> Jaccard 1.0 -> merge; subtopics 2/2 -> 1.0)
            ['id' => 1001, 'parent_id' => 110, 'label' => 'شیمی', 'level' => 4, 'sort_order' => 0],
            ['id' => 1002, 'parent_id' => 1001, 'label' => "فصل\u{00A0}1: قدر هدایای زمینی را بدانیم", 'level' => 5, 'sort_order' => 0],
            ['id' => 1003, 'parent_id' => 1002, 'label' => 'گفتار 1: عناصر و جدول تناوبی', 'level' => 6, 'sort_order' => 0],
            ['id' => 1004, 'parent_id' => 1001, 'label' => 'فصل 2: در پی غذای سالم', 'level' => 5, 'sort_order' => 1],
            ['id' => 1005, 'parent_id' => 1004, 'label' => 'گفتار 1: گرماشیمی', 'level' => 6, 'sort_order' => 0],
            ['id' => 1006, 'parent_id' => 1001, 'label' => 'فصل 3: پوشاک نیازی پایان ناپذیر', 'level' => 5, 'sort_order' => 2],

            ['id' => 2001, 'parent_id' => 210, 'label' => 'شيمي', 'level' => 4, 'sort_order' => 0], // Arabic ي normalized
            ['id' => 2002, 'parent_id' => 2001, 'label' => 'فصل 1: قدر هدایای زمینی را بدانیم', 'level' => 5, 'sort_order' => 0],
            ['id' => 2003, 'parent_id' => 2002, 'label' => 'گفتار 1: عناصر و جدول تناوبی', 'level' => 6, 'sort_order' => 0],
            ['id' => 2004, 'parent_id' => 2001, 'label' => 'فصل 2: در پی غذای سالم', 'level' => 5, 'sort_order' => 1],
            ['id' => 2005, 'parent_id' => 2004, 'label' => 'گفتار 1: گرماشیمی', 'level' => 6, 'sort_order' => 0],
            ['id' => 2006, 'parent_id' => 2001, 'label' => "فصل 3: پوشاک نیازی پایان\u{200C}ناپذیر", 'level' => 5, 'sort_order' => 2],

            // Same lesson name in a DIFFERENT grade (شیمی دهم) -> MUST NOT pair with شیمی یازدهم
            ['id' => 1101, 'parent_id' => 111, 'label' => 'شیمی', 'level' => 4, 'sort_order' => 0],
            ['id' => 1102, 'parent_id' => 1101, 'label' => 'فصل 1: کیهان زادگاه الفبای هستی', 'level' => 5, 'sort_order' => 0],

            // Pair 2: فیزیک یازدهم (3 common out of 4 union -> Jaccard 0.75 -> review; 1 unmatched chapter on B)
            ['id' => 1020, 'parent_id' => 110, 'label' => 'فیزیک', 'level' => 4, 'sort_order' => 1],
            ['id' => 1021, 'parent_id' => 1020, 'label' => 'فصل 1: الکتریسیته ساکن', 'level' => 5, 'sort_order' => 0],
            ['id' => 1022, 'parent_id' => 1020, 'label' => 'فصل 2: جریان الکتریکی', 'level' => 5, 'sort_order' => 1],
            ['id' => 1023, 'parent_id' => 1020, 'label' => 'فصل 3: مغناطیس', 'level' => 5, 'sort_order' => 2],

            ['id' => 2020, 'parent_id' => 210, 'label' => 'فیزیک', 'level' => 4, 'sort_order' => 1],
            ['id' => 2021, 'parent_id' => 2020, 'label' => 'فصل 1: الکتریسیته ساکن', 'level' => 5, 'sort_order' => 0],
            ['id' => 2022, 'parent_id' => 2020, 'label' => 'فصل 2: جریان الکتریکی', 'level' => 5, 'sort_order' => 1],
            ['id' => 2023, 'parent_id' => 2020, 'label' => 'فصل 3: مغناطیس', 'level' => 5, 'sort_order' => 2],
            ['id' => 2024, 'parent_id' => 2020, 'label' => 'فصل 4: القای الکترومغناطیسی و جریان متناوب', 'level' => 5, 'sort_order' => 3],

            // Pair 3: درس نمونه یازدهم (1 common out of 4 union -> Jaccard 0.25 -> skip; unmatched on both sides)
            ['id' => 1030, 'parent_id' => 110, 'label' => 'درس نمونه', 'level' => 4, 'sort_order' => 2],
            ['id' => 1031, 'parent_id' => 1030, 'label' => 'فصل مشترک', 'level' => 5, 'sort_order' => 0],
            ['id' => 1032, 'parent_id' => 1030, 'label' => 'فصل اختصاصی تجربی', 'level' => 5, 'sort_order' => 1],

            ['id' => 2030, 'parent_id' => 210, 'label' => 'درس نمونه', 'level' => 4, 'sort_order' => 2],
            ['id' => 2031, 'parent_id' => 2030, 'label' => 'فصل مشترک', 'level' => 5, 'sort_order' => 0],
            ['id' => 2032, 'parent_id' => 2030, 'label' => 'فصل اختصاصی ریاضی ۱', 'level' => 5, 'sort_order' => 1],
            ['id' => 2033, 'parent_id' => 2030, 'label' => 'فصل اختصاصی ریاضی ۲', 'level' => 5, 'sort_order' => 2],
        ];

        $pairs = SubjectEquivalenceAnalyzer::analyze($rows);
        $this->assertCount(3, $pairs);

        // Pair 1 (highest chapter Jaccard first): شیمی یازدهم
        $chem = $pairs[0];
        $this->assertSame('شیمی', $chem['lesson_name']);
        $this->assertSame('یازدهم', $chem['grade']);
        $this->assertSame(1001, $chem['subject_id_a']);
        $this->assertSame(2001, $chem['subject_id_b']);
        $this->assertSame(3, $chem['chapters_count_a']);
        $this->assertSame(3, $chem['chapters_count_b']);
        $this->assertSame(3, $chem['common_chapters_count']);
        $this->assertSame(1.0, $chem['chapter_jaccard']);
        $this->assertSame(1.0, $chem['subtopic_jaccard']);
        $this->assertSame('merge', $chem['suggested_decision']);
        $this->assertSame([], $chem['unmatched_chapters_a']);
        $this->assertSame([], $chem['unmatched_chapters_b']);

        // Pair 2: فیزیک یازدهم (0.75 -> review)
        $phys = $pairs[1];
        $this->assertSame('فیزیک', $phys['lesson_name']);
        $this->assertSame(0.75, $phys['chapter_jaccard']);
        $this->assertNull($phys['subtopic_jaccard']); // No subtopics on either side
        $this->assertSame('review', $phys['suggested_decision']);
        $this->assertSame([], $phys['unmatched_chapters_a']);
        $this->assertSame(['فصل 4: القای الکترومغناطیسی و جریان متناوب'], $phys['unmatched_chapters_b']);

        // Pair 3: درس نمونه یازدهم (0.25 -> skip)
        $sample = $pairs[2];
        $this->assertSame('درس نمونه', $sample['lesson_name']);
        $this->assertSame(0.25, $sample['chapter_jaccard']);
        $this->assertSame('skip', $sample['suggested_decision']);
        $this->assertSame(['فصل اختصاصی تجربی'], $sample['unmatched_chapters_a']);
        $this->assertSame(['فصل اختصاصی ریاضی 1', 'فصل اختصاصی ریاضی 2'], $sample['unmatched_chapters_b']);

        // Boundary decisions
        $this->assertSame('merge', SubjectEquivalenceAnalyzer::decide(0.8));
        $this->assertSame('review', SubjectEquivalenceAnalyzer::decide(0.7999));
        $this->assertSame('review', SubjectEquivalenceAnalyzer::decide(0.6));
        $this->assertSame('skip', SubjectEquivalenceAnalyzer::decide(0.5999));
        $this->assertSame('skip', SubjectEquivalenceAnalyzer::decide(null));

        // CSV generation includes all expected headers and rows
        $csv = SubjectEquivalenceAnalyzer::toCsv($pairs);
        $lines = array_values(array_filter(explode("\n", trim($csv)), static fn (string $l): bool => $l !== ''));
        $this->assertCount(4, $lines); // 1 header + 3 pairs
        $this->assertStringContainsString('lesson_name,grade,subject_id_a', $lines[0]);
        $this->assertStringContainsString('1.0000', $lines[1]);
        $this->assertStringContainsString('merge', $lines[1]);
        $this->assertStringContainsString('review', $lines[2]);
        $this->assertStringContainsString('skip', $lines[3]);
    }
}
