<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Modules\Curriculum\PersianTextNormalizer;

/**
 * Single backend source of truth for canonical standard lesson names,
 * cross-lesson access grants (e.g. middle-school Science for Physics/Chemistry/Biology),
 * and deterministic question-unit lesson resolution.
 *
 * Backed solely by config/answer_sheet_subjects.php — deliberately independent
 * of curriculum_nodes and subject_id.
 */
final class StandardLessonCatalog
{
    /** @var array<string, mixed> */
    private array $config;

    /** @var array<string, string> looseKey => canonical label */
    private array $canonicalIndex = [];

    /** @var array<string, string> looseKey => canonical label (includes aliases) */
    private array $aliasIndex = [];

    /** @var array<int, string> */
    private array $standardLessons = [];

    private AnswerSheetSubjectGrouper $grouper;

    /**
     * @param array<string, mixed>|null $config
     */
    public function __construct(?array $config = null)
    {
        $this->config = $config ?? AnswerSheetSubjectGrouper::loadDefaultConfig();
        $this->grouper = new AnswerSheetSubjectGrouper($this->config);
        $this->buildIndexes();
    }

    /**
     * All canonical standard lesson names in deterministic order.
     *
     * @return array<int, string>
     */
    public function allStandardLessons(): array
    {
        return $this->standardLessons;
    }

    /**
     * Map an exact canonical name or unambiguous alias to its canonical lesson name.
     * Returns null for unknown/ambiguous strings (never guesses).
     */
    public function canonicalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $key = PersianTextNormalizer::looseKey($raw);
        if ($key === '') {
            return null;
        }

        return $this->aliasIndex[$key] ?? null;
    }

    /**
     * Match strictly against canonical lesson names (ignoring math rollup and raw aliases).
     */
    public function matchExactCanonical(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $key = PersianTextNormalizer::looseKey($raw);
        if ($key === '') {
            return null;
        }

        return $this->canonicalIndex[$key] ?? null;
    }

    public function isValidStandardLesson(string $lesson): bool
    {
        return $this->matchExactCanonical($lesson) !== null;
    }

    /**
     * Expand a classroom's mapped standard lessons with configured shared grants
     * (e.g. Physics, Chemistry, and Biology each gain full access to «علوم»).
     *
     * @param array<int, string> $mappedLessons
     * @return array<int, string>
     */
    public function expandAllowedLessons(array $mappedLessons): array
    {
        $grants = (array) ($this->config['shared_lesson_grants'] ?? []);
        $normalizedGrants = [];
        foreach ($grants as $source => $targets) {
            $sourceCanonical = $this->canonicalize((string) $source);
            if ($sourceCanonical === null) {
                continue;
            }
            $sourceKey = PersianTextNormalizer::looseKey($sourceCanonical);
            foreach ((array) $targets as $target) {
                $targetCanonical = $this->canonicalize((string) $target);
                if ($targetCanonical !== null) {
                    $normalizedGrants[$sourceKey][] = $targetCanonical;
                }
            }
        }

        $result = [];
        foreach ($mappedLessons as $lesson) {
            $canonical = $this->canonicalize($lesson);
            if ($canonical === null) {
                continue;
            }
            $key = PersianTextNormalizer::looseKey($canonical);
            $result[$key] = $canonical;

            foreach ($normalizedGrants[$key] ?? [] as $granted) {
                $grantedKey = PersianTextNormalizer::looseKey($granted);
                $result[$grantedKey] = $granted;
            }
        }

        return array_values($result);
    }

    /**
     * @param array<int, string> $allowedLessons
     */
    public function isLessonAllowed(?string $canonicalLesson, array $allowedLessons): bool
    {
        if ($canonicalLesson === null || trim($canonicalLesson) === '') {
            return false;
        }
        $targetKey = PersianTextNormalizer::looseKey($canonicalLesson);
        if ($targetKey === '') {
            return false;
        }

        foreach ($allowedLessons as $allowed) {
            if (PersianTextNormalizer::looseKey($allowed) === $targetKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a question unit's standard lesson following the strict source priority:
     *   1. Stored grading_json unit (canonical_lesson if valid, else lesson)
     *   2. lernito_question_parts.lesson
     *   3. lernito_questions.primary_lesson
     *
     * Note: When grading_json contains a non-empty label that does not map to any
     * standard lesson, we do NOT silently override it with newer Lernito metadata —
     * it stays unmapped so callers can log it and fail closed.
     *
     * @param array<string, mixed> $gradedUnit
     * @return array{canonical_lesson: ?string, raw_label: string, source: string, is_unmapped: bool}
     */
    public function resolveQuestionLesson(
        array $gradedUnit,
        ?string $partLesson,
        ?string $primaryLesson,
        ?string $studentField
    ): array {
        $gradingCanonical = trim((string) ($gradedUnit['canonical_lesson'] ?? ''));
        $gradingLesson = trim((string) ($gradedUnit['lesson'] ?? ''));

        if ($gradingCanonical !== '' || $gradingLesson !== '') {
            if ($gradingCanonical !== '') {
                $exact = $this->matchExactCanonical($gradingCanonical);
                if ($exact !== null) {
                    return [
                        'canonical_lesson' => $exact,
                        'raw_label' => $gradingLesson !== '' ? $gradingLesson : $gradingCanonical,
                        'source' => 'grading_json',
                        'is_unmapped' => false,
                    ];
                }
            }

            $raw = $gradingLesson !== '' ? $gradingLesson : $gradingCanonical;
            $resolved = $this->resolveViaGrouper($raw, $studentField);
            if ($resolved !== null) {
                return [
                    'canonical_lesson' => $resolved,
                    'raw_label' => $raw,
                    'source' => 'grading_json',
                    'is_unmapped' => false,
                ];
            }

            return [
                'canonical_lesson' => null,
                'raw_label' => $raw,
                'source' => 'grading_json',
                'is_unmapped' => true,
            ];
        }

        $trimmedPart = trim((string) ($partLesson ?? ''));
        if ($trimmedPart !== '') {
            $resolved = $this->resolveViaGrouper($trimmedPart, $studentField);
            return [
                'canonical_lesson' => $resolved,
                'raw_label' => $trimmedPart,
                'source' => 'lernito_question_parts',
                'is_unmapped' => $resolved === null,
            ];
        }

        $trimmedPrimary = trim((string) ($primaryLesson ?? ''));
        if ($trimmedPrimary !== '') {
            $resolved = $this->resolveViaGrouper($trimmedPrimary, $studentField);
            return [
                'canonical_lesson' => $resolved,
                'raw_label' => $trimmedPrimary,
                'source' => 'primary_lesson',
                'is_unmapped' => $resolved === null,
            ];
        }

        return [
            'canonical_lesson' => null,
            'raw_label' => '',
            'source' => 'none',
            'is_unmapped' => true,
        ];
    }

    /**
     * Resolve a raw Lernito lesson label via AnswerSheetSubjectGrouper so math-family
     * rollups and grade/book suffix stripping behave identically to answer-sheet grading.
     */
    private function resolveViaGrouper(string $rawLesson, ?string $studentField): ?string
    {
        $resolved = $this->grouper->resolveUnit(['lesson' => $rawLesson], $studentField, null);
        $flags = (array) ($resolved['flags'] ?? []);
        if (in_array('unmapped', $flags, true)) {
            return null;
        }

        $canonical = trim((string) ($resolved['canonical_lesson'] ?? ''));
        return $this->matchExactCanonical($canonical);
    }

    private function buildIndexes(): void
    {
        $tables = [
            (array) ($this->config['math_family_aliases'] ?? []),
            (array) ($this->config['lesson_aliases'] ?? []),
        ];

        $list = [];
        foreach ($tables as $table) {
            foreach ($table as $canonical => $aliases) {
                $canonicalStr = trim((string) $canonical);
                if ($canonicalStr === '') {
                    continue;
                }
                $canonicalKey = PersianTextNormalizer::looseKey($canonicalStr);
                if ($canonicalKey === '') {
                    continue;
                }
                if (!isset($this->canonicalIndex[$canonicalKey])) {
                    $this->canonicalIndex[$canonicalKey] = $canonicalStr;
                    $list[] = $canonicalStr;
                }
                $this->aliasIndex[$canonicalKey] = $canonicalStr;
                foreach ((array) $aliases as $alias) {
                    $aliasKey = PersianTextNormalizer::looseKey((string) $alias);
                    if ($aliasKey !== '') {
                        $this->aliasIndex[$aliasKey] = $canonicalStr;
                    }
                }
            }
        }

        $this->standardLessons = $list;
    }
}
