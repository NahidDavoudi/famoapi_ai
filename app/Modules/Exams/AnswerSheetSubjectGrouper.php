<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Modules\Curriculum\PersianTextNormalizer;

/**
 * Pure, DB-free canonicalization and grouping for electronic answer-sheet rows.
 *
 * The key is canonical lesson + question grade. Chapter text is accumulated as
 * row detail and is deliberately never part of the grouping key.
 */
final class AnswerSheetSubjectGrouper
{
    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array<string, mixed>|null $config
     */
    public function __construct(?array $config = null)
    {
        $this->config = $config ?? self::loadDefaultConfig();
    }

    /** @return array<string, mixed> */
    public static function loadDefaultConfig(): array
    {
        $path = dirname(__DIR__, 3) . '/config/answer_sheet_subjects.php';
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                return $loaded;
            }
        }

        return [
            'field_aliases' => [],
            'field_math_targets' => [],
            'math_family_aliases' => [],
            'lesson_aliases' => [],
            'grade_words' => [],
            'book_number_grade_map' => [],
            'book_number_grade_overrides' => [],
            'chapter_max_length' => 255,
        ];
    }

    /**
     * Resolve each question unit and aggregate counts by (canonical lesson, grade).
     * Input units are plain arrays, so this method can be tested without a database.
     *
     * @param array<int, array<string, mixed>> $units Each unit includes `outcome`:
     *        correct|wrong|blank. Non-gradeable/excluded units should not be passed.
     * @return array<int, array<string, mixed>>
     */
    public function groupUnits(
        array $units,
        ?string $studentField,
        int|string|null $studentGrade
    ): array {
        $resolved = [];
        foreach ($units as $unit) {
            if (!is_array($unit)) {
                continue;
            }
            $resolved[] = $this->resolveUnit($unit, $studentField, $studentGrade)
                + ['outcome' => (string) ($unit['outcome'] ?? 'blank')];
        }

        return $this->groupResolvedUnits($resolved);
    }

    /**
     * Select the student-matching topic where available, then canonicalize its
     * lesson/grade. Primary fields on the effective unit are the deterministic
     * fallback when no topic matches both the student's field and grade.
     *
     * @param array<string, mixed> $unit
     * @return array<string, mixed>
     */
    public function resolveUnit(
        array $unit,
        ?string $studentField,
        int|string|null $studentGrade
    ): array {
        $fieldKey = $this->resolveFieldKey($studentField);
        $studentGradeLabel = PersianTextNormalizer::gradeToLabel($studentGrade);
        $topic = $this->pickTopic($unit, $fieldKey, $studentGradeLabel);

        $rawLesson = trim((string) ($topic['lesson'] ?? $unit['lesson'] ?? ''));
        $rawChapter = trim((string) ($topic['chapter'] ?? $unit['chapter'] ?? ''));
        $questionGrade = PersianTextNormalizer::gradeToLabel(
            $topic['grade'] ?? $unit['grade'] ?? null
        );
        $flags = [];

        if ($fieldKey === null) {
            $flags[] = 'field_unknown';
        }

        [$lessonWithoutGrade, $labelGrade] = $this->removeGradeAndBookSuffix($rawLesson);
        $grade = $questionGrade ?? $labelGrade;

        if ($grade === null && $rawChapter !== '') {
            $grade = $this->extractGradeWord($rawChapter);
        }

        if ($grade === null && $studentGradeLabel !== null) {
            $grade = $studentGradeLabel;
            $flags[] = 'grade_inferred';
        }
        if ($grade === null) {
            $flags[] = 'grade_unknown';
        }

        $lesson = trim($lessonWithoutGrade);
        $mathCourse = $this->findAlias((array) ($this->config['math_family_aliases'] ?? []), $lesson);
        $isMapped = false;

        if ($mathCourse !== null) {
            $rollupTarget = (array) ($this->config['field_math_targets'] ?? []);
            $canonicalLesson = isset($rollupTarget[$fieldKey])
                ? (string) $rollupTarget[$fieldKey]
                : $mathCourse;
            $isMapped = true;
        } else {
            $lessonAlias = $this->findAlias((array) ($this->config['lesson_aliases'] ?? []), $lesson);
            if ($lessonAlias !== null) {
                $canonicalLesson = $lessonAlias;
                $isMapped = true;
            } else {
                $canonicalLesson = $lesson !== '' ? PersianTextNormalizer::normalize($lesson) : 'سایر';
                $flags[] = 'unmapped';
            }
        }

        $canonicalKey = $isMapped ? 'mapped:' : 'unmapped:';
        $canonicalKey .= PersianTextNormalizer::normalizeForSearch($canonicalLesson);
        $gradeKey = $grade ?? '__unknown__';

        return [
            'raw_lesson'       => $rawLesson,
            'raw_chapter'      => $rawChapter,
            'canonical_lesson' => $canonicalLesson,
            'grade'            => $grade,
            'group_key'        => $canonicalKey . "\0" . $gradeKey,
            'flags'            => array_values(array_unique($flags)),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $units Already passed through resolveUnit().
     * @return array<int, array<string, mixed>>
     */
    public function groupResolvedUnits(array $units): array
    {
        $groups = [];
        foreach ($units as $unit) {
            $key = (string) ($unit['group_key'] ?? 'unmapped:سایر' . "\0" . '__unknown__');
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'canonical_lesson' => (string) ($unit['canonical_lesson'] ?? 'سایر'),
                    'grade'            => $unit['grade'] ?? null,
                    'total_q'          => 0,
                    'correct'          => 0,
                    'wrong'            => 0,
                    'skipped'          => 0,
                    'flags'            => [],
                    '_chapter_map'     => [],
                    '_canonical_key'   => $key,
                ];
            }

            $outcome = (string) ($unit['outcome'] ?? 'blank');
            if (!in_array($outcome, ['correct', 'wrong', 'blank'], true)) {
                continue;
            }
            $groups[$key]['total_q']++;
            $groups[$key][$outcome === 'blank' ? 'skipped' : $outcome]++;

            $chapter = trim((string) ($unit['raw_chapter'] ?? ''));
            if ($chapter !== '') {
                $chapter = PersianTextNormalizer::normalize($chapter);
                $chapterKey = PersianTextNormalizer::normalizeForSearch($chapter);
                if ($chapterKey !== '' && !isset($groups[$key]['_chapter_map'][$chapterKey])) {
                    $groups[$key]['_chapter_map'][$chapterKey] = $chapter;
                }
            }

            foreach ((array) ($unit['flags'] ?? []) as $flag) {
                if (is_string($flag) && $flag !== '' && !in_array($flag, $groups[$key]['flags'], true)) {
                    $groups[$key]['flags'][] = $flag;
                }
            }
        }

        $gradesByLesson = [];
        foreach ($groups as $group) {
            $lessonKey = PersianTextNormalizer::normalizeForSearch((string) $group['canonical_lesson']);
            $gradeKey = $group['grade'] !== null ? (string) $group['grade'] : '__unknown__';
            $gradesByLesson[$lessonKey][$gradeKey] = true;
        }

        $rows = [];
        foreach ($groups as $group) {
            $lessonKey = PersianTextNormalizer::normalizeForSearch((string) $group['canonical_lesson']);
            $multipleGrades = count($gradesByLesson[$lessonKey] ?? []) > 1;
            $displayLesson = (string) $group['canonical_lesson'];
            if ($multipleGrades) {
                $displayGrade = $group['grade'] !== null ? (string) $group['grade'] : 'پایه نامشخص';
                $displayLesson .= ' ' . $displayGrade;
            }

            $chapters = array_values((array) $group['_chapter_map']);
            $chapterText = implode('، ', $chapters);
            $maxLength = max(1, (int) ($this->config['chapter_max_length'] ?? 255));
            if (function_exists('mb_substr')) {
                $chapterText = mb_substr($chapterText, 0, $maxLength, 'UTF-8');
            } else {
                $chapterText = substr($chapterText, 0, $maxLength);
            }

            $rows[] = [
                'subject'          => $displayLesson,
                'canonical_lesson' => $group['canonical_lesson'],
                'grade'            => $group['grade'],
                'chapter'          => $chapterText !== '' ? $chapterText : null,
                'total_q'          => (int) $group['total_q'],
                'correct'          => (int) $group['correct'],
                'wrong'            => (int) $group['wrong'],
                'skipped'          => (int) $group['skipped'],
                'flags'            => array_values($group['flags']),
            ];
        }

        return $rows;
    }

    private function resolveFieldKey(?string $field): ?string
    {
        if ($field === null || trim($field) === '') {
            return null;
        }

        $fieldKey = PersianTextNormalizer::looseKey($field);
        foreach ((array) ($this->config['field_aliases'] ?? []) as $canonical => $aliases) {
            foreach ((array) $aliases as $alias) {
                if (PersianTextNormalizer::looseKey((string) $alias) === $fieldKey) {
                    return (string) $canonical;
                }
            }
        }

        $groupLabel = PersianTextNormalizer::fieldToGroupLabel($field);
        if ($groupLabel !== null) {
            $groupKey = PersianTextNormalizer::looseKey($groupLabel);
            foreach ((array) ($this->config['field_aliases'] ?? []) as $canonical => $aliases) {
                foreach ((array) $aliases as $alias) {
                    if (PersianTextNormalizer::looseKey((string) $alias) === $groupKey) {
                        return (string) $canonical;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $unit
     * @return array<string, mixed>
     */
    private function pickTopic(array $unit, ?string $studentFieldKey, ?string $studentGrade): array
    {
        $topics = array_values(array_filter((array) ($unit['topics'] ?? []), 'is_array'));
        if ($studentFieldKey !== null && $studentGrade !== null) {
            $matches = [];
            foreach ($topics as $index => $topic) {
                $topicField = $this->resolveFieldKey(
                    isset($topic['group']) ? (string) $topic['group'] : (isset($topic['group_name']) ? (string) $topic['group_name'] : null)
                );
                $topicGrade = PersianTextNormalizer::gradeToLabel(
                    isset($topic['grade']) ? (string) $topic['grade'] : null
                );
                if ($topicField === $studentFieldKey && $topicGrade === $studentGrade) {
                    $matches[] = ['index' => $index, 'topic' => $topic];
                }
            }

            if ($matches !== []) {
                usort($matches, static function (array $a, array $b): int {
                    $aMain = !empty($a['topic']['isMainTopic']) ? 1 : 0;
                    $bMain = !empty($b['topic']['isMainTopic']) ? 1 : 0;
                    return ($bMain <=> $aMain) ?: ($a['index'] <=> $b['index']);
                });
                return $matches[0]['topic'];
            }
        }

        // The normalized primary fields are the deterministic fallback.
        return [
            'lesson'    => $unit['lesson'] ?? null,
            'chapter'   => $unit['chapter'] ?? null,
            'grade'     => $unit['grade'] ?? null,
            'group'     => $unit['group_name'] ?? null,
            'segment'   => $unit['segment'] ?? null,
            'subject0'  => $unit['subject0'] ?? $unit['subject'] ?? null,
            'isMainTopic' => true,
        ];
    }

    /**
     * Remove an embedded grade/book suffix while returning its grade hint.
     * Explicit question-unit grade always takes precedence in resolveUnit().
     *
     * @return array{0: string, 1: ?string}
     */
    private function removeGradeAndBookSuffix(string $text): array
    {
        $normalized = PersianTextNormalizer::normalize($text);
        if ($normalized === '') {
            return ['', null];
        }

        $gradeWords = (array) ($this->config['grade_words'] ?? []);
        $gradeAlternation = implode('|', array_map(
            static fn ($word): string => preg_quote((string) $word, '/'),
            array_keys($gradeWords)
        ));
        if ($gradeAlternation !== '' && preg_match('/(?:^|\s|[-_])(' . $gradeAlternation . ')(?:\s|$|[-_])/u', $normalized, $match, PREG_OFFSET_CAPTURE) === 1) {
            $gradeToken = (string) $match[1][0];
            $gradeLabel = (string) ($gradeWords[$gradeToken] ?? PersianTextNormalizer::gradeToLabel($gradeToken) ?? '');
            $clean = preg_replace('/(?:^|\s|[-_])' . preg_quote($gradeToken, '/') . '(?=\s|$|[-_])/u', ' ', $normalized, 1) ?? $normalized;
            return [trim((string) preg_replace('/\s+/u', ' ', $clean)), $gradeLabel !== '' ? $gradeLabel : null];
        }

        if (preg_match('/(?:[-_\s]+)([123])$/u', $normalized, $match) === 1) {
            $bookNumber = (string) $match[1];
            $base = trim((string) preg_replace('/(?:[-_\s]+)[123]$/u', '', $normalized));
            $baseAlias = $this->findAlias((array) ($this->config['math_family_aliases'] ?? []), $base)
                ?? $this->findAlias((array) ($this->config['lesson_aliases'] ?? []), $base)
                ?? $base;
            $overrideMap = (array) ($this->config['book_number_grade_overrides'] ?? []);
            $override = null;
            foreach ($overrideMap as $lesson => $numbers) {
                if (PersianTextNormalizer::looseKey((string) $lesson) === PersianTextNormalizer::looseKey((string) $baseAlias)) {
                    $override = $numbers[$bookNumber] ?? null;
                    break;
                }
            }
            $grade = $override ?? ((array) ($this->config['book_number_grade_map'] ?? []))[$bookNumber] ?? null;
            return [$base, is_string($grade) ? $grade : null];
        }

        return [$normalized, null];
    }

    private function extractGradeWord(string $text): ?string
    {
        $normalized = PersianTextNormalizer::normalize($text);
        $gradeWords = (array) ($this->config['grade_words'] ?? []);
        $wordLabels = array_filter(
            array_keys($gradeWords),
            static fn ($word): bool => !ctype_digit((string) $word)
        );
        $gradeAlternation = implode('|', array_map(
            static fn ($word): string => preg_quote((string) $word, '/'),
            $wordLabels
        ));
        if ($gradeAlternation === ''
            || preg_match('/(?:^|\s|[-_])(' . $gradeAlternation . ')(?:\s|$|[-_])/u', $normalized, $match) !== 1) {
            return null;
        }

        $grade = $gradeWords[(string) $match[1]] ?? PersianTextNormalizer::gradeToLabel((string) $match[1]);
        return is_string($grade) && $grade !== '' ? $grade : null;
    }

    /**
     * @param array<string, array<int, string>> $table
     */
    private function findAlias(array $table, string $raw): ?string
    {
        $key = PersianTextNormalizer::looseKey($raw);
        if ($key === '') {
            return null;
        }

        foreach ($table as $canonical => $aliases) {
            if (PersianTextNormalizer::looseKey((string) $canonical) === $key) {
                return (string) $canonical;
            }
            foreach ($aliases as $alias) {
                if (PersianTextNormalizer::looseKey((string) $alias) === $key) {
                    return (string) $canonical;
                }
            }
        }

        return null;
    }
}
