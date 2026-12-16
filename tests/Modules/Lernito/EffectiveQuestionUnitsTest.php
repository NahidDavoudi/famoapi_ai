<?php

declare(strict_types=1);

namespace Tests\Modules\Lernito;

use App\Modules\Lernito\EffectiveQuestionUnits;
use PHPUnit\Framework\TestCase;

final class EffectiveQuestionUnitsTest extends TestCase
{
    public function testSession71FixtureExpands43ParentRowsInto50OrderedUnits(): void
    {
        [$records, $questions] = $this->session71Fixture();
        $snapshotRows = $records;

        $result = EffectiveQuestionUnits::effectiveUnits($records, $questions);

        $this->assertCount(43, $records, 'the persisted parent snapshot is not expanded or rewritten');
        $this->assertSame($snapshotRows, $records);
        $this->assertCount(50, $result['units']);
        $this->assertSame([], $result['missing_question_ids']);
        $this->assertSame(range(1, 50), array_column($result['units'], 'position'));
        $this->assertSame(0, $result['skipped_descriptive']);

        $positionFourUnits = array_values(array_filter(
            $result['units'],
            static fn (array $unit): bool => $unit['parent_position'] === 4
        ));
        $this->assertSame([0, 1, 2, 3, 4, 5], array_column($positionFourUnits, 'sub_part_index'));
        $this->assertSame([2, 0, 1, 0, 2, 1], array_column($positionFourUnits, 'correct'));
        $this->assertSame(range(5, 10), array_column($positionFourUnits, 'position'));

        $positionThirtyOneUnits = array_values(array_filter(
            $result['units'],
            static fn (array $unit): bool => $unit['parent_position'] === 31
        ));
        $this->assertSame([0, 1, 2], array_column($positionThirtyOneUnits, 'sub_part_index'));
        $this->assertSame([2, 0, 1], array_column($positionThirtyOneUnits, 'correct'));
        $this->assertSame([37, 38, 39], array_column($positionThirtyOneUnits, 'position'));
    }

    public function testDescriptivePartsAreExcludedAndMissingKeyIsReportedPerUnit(): void
    {
        $records = [[
            'position' => 0,
            'question_lernito_id' => 'fixture_multipart_nullkey',
            'sub_parts' => [0, 1, 2],
        ]];
        $questions = [
            'fixture_multipart_nullkey' => [
                'is_multipart' => true,
                'answer_key_json' => json_encode([
                    'answer' => null,
                    'sub_questions' => [
                        ['answer' => 2, 'choice_count' => 4],
                        ['answer' => 1, 'choice_count' => 4],
                        ['answer' => null, 'choice_count' => 4],
                    ],
                ], JSON_UNESCAPED_UNICODE),
                'sub_questions_json' => json_encode([
                    ['type' => 'multipleChoice', 'choices' => ['A', 'B', 'C', 'D']],
                    ['type' => 'description'],
                    ['type' => 'multipleChoice', 'choices' => ['A', 'B', 'C', 'D']],
                ], JSON_UNESCAPED_UNICODE),
                'parts' => [
                    ['part_index' => 0, 'part_type' => 'multipleChoice', 'is_descriptive' => 0],
                    ['part_index' => 1, 'part_type' => 'description', 'is_descriptive' => 1],
                    ['part_index' => 2, 'part_type' => 'multipleChoice', 'is_descriptive' => 0],
                ],
            ],
        ];

        $result = EffectiveQuestionUnits::effectiveUnits($records, $questions);

        $this->assertSame(1, $result['skipped_descriptive']);
        $this->assertCount(2, $result['units']);
        $this->assertSame([0, 2], array_column($result['units'], 'sub_part_index'));
        $this->assertSame([2, null], array_column($result['units'], 'correct'));
        $this->assertSame([true, false], array_column($result['units'], 'gradeable'));
        $this->assertSame([null, 'KEY_MISSING'], array_column($result['units'], 'warning_code'));
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function session71Fixture(): array
    {
        $records = [];
        $questions = [];
        for ($position = 0; $position < 43; $position++) {
            if ($position === 4) {
                $questionId = '5a239215ef992300059e565e';
                $subParts = [0, 1, 2, 3, 4, 5];
                $keys = [2, 0, 1, 0, 2, 1, 3, 3];
                $partCount = 8;
            } elseif ($position === 31) {
                $questionId = '5a7a9f7f7955f90005102c7f';
                $subParts = [0, 1, 2];
                $keys = [2, 0, 1];
                $partCount = 3;
            } else {
                $questionId = sprintf('fixture_session71_single_%02d', $position);
                $subParts = null;
                $keys = [];
                $partCount = 1;
            }

            $records[] = [
                'position' => $position,
                'question_lernito_id' => $questionId,
                'doc_type' => 'Question',
                'sub_parts' => $subParts,
            ];

            if ($partCount === 1) {
                $questions[$questionId] = [
                    'is_multipart' => false,
                    'choices_json' => '["A","B","C","D"]',
                    'answer_key_json' => json_encode(['answer' => $position % 4, 'sub_questions' => []]),
                    'parts' => [[
                        'part_index' => 0,
                        'part_type' => 'multipleChoice',
                        'is_descriptive' => 0,
                        'lesson' => 'زیست',
                        'chapter' => 'فصل ۱',
                        'has_topic' => 1,
                    ]],
                ];
                continue;
            }

            $subQuestions = [];
            $partRows = [];
            $subKeys = [];
            foreach ($keys as $partIndex => $correct) {
                $subQuestions[] = [
                    'type' => 'multipleChoice',
                    'question' => 'زیرسؤال ' . $partIndex,
                    'choices' => ['A', 'B', 'C', 'D'],
                ];
                $partRows[] = [
                    'part_index' => $partIndex,
                    'part_type' => 'multipleChoice',
                    'is_descriptive' => 0,
                    'lesson' => 'زیست',
                    'chapter' => 'فصل ۱',
                    'has_topic' => 1,
                ];
                $subKeys[] = ['answer' => $correct, 'choice_count' => 4];
            }
            $questions[$questionId] = [
                'is_multipart' => true,
                'question_html' => 'متن والد',
                'sub_questions_json' => json_encode($subQuestions, JSON_UNESCAPED_UNICODE),
                'answer_key_json' => json_encode(['answer' => null, 'sub_questions' => $subKeys]),
                'parts' => $partRows,
            ];
        }

        return [$records, $questions];
    }
}
