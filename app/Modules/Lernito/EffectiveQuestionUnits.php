<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

/**
 * Expands ordered shelf/session parent records into the effective, gradeable
 * units selected by sub_parts. Snapshot records remain parent-level; this is a
 * read-time projection shared by session counting, shelf preview and grading.
 */
final class EffectiveQuestionUnits
{
    /**
     * @param array<int, array<string, mixed>> $records Parent records ordered by shelf position.
     * @param array<string, array<string, mixed>> $questionsById Question row + optional normalized `parts` map.
     * @return array{
     *   units: array<int, array<string, mixed>>,
     *   missing_question_ids: array<int, string>,
     *   skipped_descriptive: int,
     *   warnings: array<int, array<string, mixed>>
     * }
     */
    public static function effectiveUnits(array $records, array $questionsById): array
    {
        $units = [];
        $missingIds = [];
        $skippedDescriptive = 0;
        $warnings = [];

        foreach ($records as $recordIndex => $record) {
            $questionId = trim((string) ($record['question_lernito_id'] ?? $record['lernito_id'] ?? ''));
            $parentPosition = isset($record['position']) ? (int) $record['position'] : (int) $recordIndex;
            if ($questionId === '' || !isset($questionsById[$questionId]) || !is_array($questionsById[$questionId])) {
                if ($questionId !== '' && !in_array($questionId, $missingIds, true)) {
                    $missingIds[] = $questionId;
                }
                continue;
            }

            $question = $questionsById[$questionId];
            $subQuestions = self::decodeArray($question['sub_questions_json'] ?? $question['subQuestions'] ?? null) ?? [];
            $isMultipart = !empty($question['is_multipart']) || $subQuestions !== [];
            $partsByIndex = [];

            if (array_key_exists('parts', $question) && is_array($question['parts']) && $question['parts'] !== []) {
                foreach ((array) $question['parts'] as $partKey => $part) {
                    if (!is_array($part)) {
                        continue;
                    }
                    $partIndex = isset($part['part_index']) ? (int) $part['part_index'] : (int) $partKey;
                    $partsByIndex[$partIndex] = $part + ['part_index' => $partIndex];
                }
            } elseif ($isMultipart && $subQuestions !== []) {
                foreach ($subQuestions as $partIndex => $subQuestion) {
                    if (!is_array($subQuestion)) {
                        continue;
                    }
                    $partType = (string) ($subQuestion['type'] ?? 'unknown');
                    $topics = is_array($subQuestion['topics'] ?? null) ? $subQuestion['topics'] : [];
                    $topic = self::firstTopic($topics);
                    $partsByIndex[(int) $partIndex] = [
                        'part_index'     => (int) $partIndex,
                        'part_type'      => $partType,
                        'is_descriptive' => QuestionNormalizer::isDescriptiveType($partType) ? 1 : 0,
                        'segment'        => $topic['segment'] ?? null,
                        'grade'          => $topic['grade'] ?? null,
                        'group_name'     => $topic['group'] ?? $topic['group_name'] ?? null,
                        'lesson'         => $topic['lesson'] ?? null,
                        'chapter'        => $topic['chapter'] ?? null,
                        'subject'        => $topic['subject0'] ?? $topic['subject'] ?? null,
                        'topics_json'    => $topics,
                    ];
                }
            } elseif (
                !$isMultipart
                && (array_key_exists('question_html', $question) || array_key_exists('choices_json', $question))
            ) {
                $partType = (string) ($question['question_type'] ?? $question['type'] ?? 'unknown');
                $questionTopics = self::decodeArray($question['topics_json'] ?? $question['topics'] ?? null) ?? [];
                $topic = self::firstTopic($questionTopics);
                $partsByIndex[0] = [
                    'part_index'     => 0,
                    'part_type'      => $partType,
                    'is_descriptive' => !empty($question['is_descriptive'])
                        || QuestionNormalizer::isDescriptiveType($partType) ? 1 : 0,
                    'segment'        => $topic['segment'] ?? $question['primary_segment'] ?? null,
                    'grade'          => $topic['grade'] ?? $question['primary_grade'] ?? null,
                    'group_name'     => $topic['group'] ?? $topic['group_name'] ?? $question['primary_group'] ?? null,
                    'lesson'         => $topic['lesson'] ?? $question['primary_lesson'] ?? null,
                    'chapter'        => $topic['chapter'] ?? $question['primary_chapter'] ?? null,
                    'subject'        => $topic['subject0'] ?? $topic['subject'] ?? $question['primary_subject'] ?? null,
                    'topics_json'    => $questionTopics,
                ];
            }

            if ($partsByIndex === []) {
                if (!in_array($questionId, $missingIds, true)) {
                    $missingIds[] = $questionId;
                }
                continue;
            }
            ksort($partsByIndex);

            $subParts = QuestionNormalizer::normalizeSubParts(
                $record['sub_parts'] ?? $record['sub_parts_json'] ?? null
            );
            if ($isMultipart) {
                if ($subParts === null) {
                    $selectedIndices = array_keys($partsByIndex);
                    $warnings[] = [
                        'code'        => 'MULTIPART_WITHOUT_SUBPARTS',
                        'question_id' => $questionId,
                        'position'    => $parentPosition,
                    ];
                } else {
                    $selectedIndices = [];
                    $seen = [];
                    foreach ($subParts as $rawIndex) {
                        $partIndex = (int) $rawIndex;
                        if (isset($seen[$partIndex])) {
                            continue;
                        }
                        $seen[$partIndex] = true;
                        if (!array_key_exists($partIndex, $partsByIndex)) {
                            $warnings[] = [
                                'code'        => 'SUBPART_OUT_OF_RANGE',
                                'question_id' => $questionId,
                                'position'    => $parentPosition,
                                'sub_part_index' => $partIndex,
                            ];
                            continue;
                        }
                        $selectedIndices[] = $partIndex;
                    }
                }
            } else {
                $selectedIndices = [array_key_exists(0, $partsByIndex) ? 0 : array_key_first($partsByIndex)];
            }

            $answerKey = self::decodeArray($question['answer_key_json'] ?? null) ?? [];
            $parentHtml = (string) ($question['question_html'] ?? $question['question'] ?? '');
            $choices = self::decodeArray($question['choices_json'] ?? $question['choices'] ?? null) ?? [];

            foreach ($selectedIndices as $partIndex) {
                $part = $partsByIndex[$partIndex] ?? null;
                if (!is_array($part)) {
                    continue;
                }
                $partType = (string) ($part['part_type'] ?? $part['type'] ?? '');
                $isDescriptive = !empty($part['is_descriptive'])
                    || QuestionNormalizer::isDescriptiveType($partType);
                if ($isDescriptive) {
                    $skippedDescriptive++;
                    continue;
                }

                $subQuestion = is_array($subQuestions[$partIndex] ?? null) ? $subQuestions[$partIndex] : [];
                $subKey = is_array($answerKey['sub_questions'][$partIndex] ?? null)
                    ? $answerKey['sub_questions'][$partIndex]
                    : null;
                $rawCorrect = $isMultipart
                    ? ($subKey['answer'] ?? null)
                    : ($answerKey['answer'] ?? null);
                $correct = is_int($rawCorrect) ? $rawCorrect : null;

                $partChoices = is_array($subQuestion['choices'] ?? null)
                    ? $subQuestion['choices']
                    : ($isMultipart ? [] : $choices);
                $choiceCount = $isMultipart
                    ? (int) ($subKey['choice_count'] ?? count($partChoices))
                    : count($partChoices);
                if ($choiceCount <= 0 && isset($part['choice_count'])) {
                    $choiceCount = max(0, (int) $part['choice_count']);
                }

                $lesson = $part['lesson'] ?? $question['primary_lesson'] ?? null;
                $chapter = $part['chapter'] ?? $question['primary_chapter'] ?? null;
                $topics = self::decodeArray($part['topics_json'] ?? null) ?? [];
                if ($topics === []) {
                    $topics = self::decodeArray($question['topics_json'] ?? $question['topics'] ?? null) ?? [];
                }
                $units[] = [
                    // Answer-sheet positions are sequential and 1-based, independent of parent snapshot positions.
                    'position'           => count($units) + 1,
                    'parent_position'    => $parentPosition,
                    'sub_part_index'     => $isMultipart ? (int) $partIndex : null,
                    'question_id'        => $questionId,
                    'correct'            => $correct,
                    'gradeable'          => $correct !== null,
                    'choice_count'       => $choiceCount,
                    'warning_code'       => $correct === null ? 'KEY_MISSING' : null,
                    'lesson'             => is_string($lesson) && $lesson !== '' ? $lesson : null,
                    'chapter'            => is_string($chapter) && $chapter !== '' ? $chapter : null,
                    'grade'              => $part['grade'] ?? $question['primary_grade'] ?? null,
                    'group_name'         => $part['group_name'] ?? $part['group'] ?? $question['primary_group'] ?? null,
                    'segment'            => $part['segment'] ?? $question['primary_segment'] ?? null,
                    'subject0'           => $part['subject'] ?? $question['primary_subject'] ?? null,
                    'topics'             => $topics,
                    'question_html'      => (string) ($subQuestion['question'] ?? $parentHtml),
                    'parent_question_html' => $parentHtml,
                    'part_type'          => $partType,
                    'part'               => $part,
                ];
            }
        }

        return [
            'units'                => $units,
            'missing_question_ids' => $missingIds,
            'skipped_descriptive'  => $skippedDescriptive,
            'warnings'             => $warnings,
        ];
    }

    /**
     * @return array<int, mixed>|null
     */
    private static function decodeArray(mixed $value): ?array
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

    /**
     * @param array<int, mixed> $topics
     * @return array<string, mixed>
     */
    private static function firstTopic(array $topics): array
    {
        foreach ($topics as $topic) {
            if (is_array($topic) && !empty($topic['isMainTopic'])) {
                return $topic;
            }
        }
        foreach ($topics as $topic) {
            if (is_array($topic)) {
                return $topic;
            }
        }
        return [];
    }
}
