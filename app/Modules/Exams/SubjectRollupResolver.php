<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Modules\Curriculum\CurriculumRepository;
use App\Modules\Curriculum\PersianTextNormalizer;

/**
 * Data-driven Cross-Field Subject Rollup resolver for `exam_session_topics`.
 *
 * Rules enforced:
 *   1. Uses `students.field` (and optionally `students.grade`) together with `config/subject_rollup.php`.
 *   2. Rolls up borrowed subjects from other branches (e.g., حسابان/هندسه/گسسته/آمار و احتمال -> ریاضی
 *      for تجربی students; shared فیزیک/شیمی nodes across تجربی <-> ریاضی) into the student's native lesson node.
 *   3. Sums `auto_count` / `final_count` across the primary lesson + all merged sources.
 *   4. Topic hygiene:
 *        - If the primary lesson has native questions in the shelf, keeps ONLY the primary lesson's
 *          `topic_ids` and `topic_labels` (never pollutes with foreign branch chapter IDs).
 *        - If ALL questions came from borrowed sources (0 native questions), maps `subject_id` & `lesson`
 *          to the student's native lesson with empty `topic_ids`/`topic_labels` and lists every source in `merged_sources`.
 *   5. Always emits backward-compatible `merged_sources` array (`[]` when no merge happened).
 */
final class SubjectRollupResolver
{
    private CurriculumRepository $curriculumRepo;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array<string, mixed>|null $config Optional config override (defaults to config/subject_rollup.php)
     */
    public function __construct(CurriculumRepository $curriculumRepo, ?array $config = null)
    {
        $this->curriculumRepo = $curriculumRepo;
        $this->config = $config ?? self::loadDefaultConfig();
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadDefaultConfig(): array
    {
        $path = dirname(__DIR__, 3) . '/config/subject_rollup.php';
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                return $loaded;
            }
        }
        return ['field_aliases' => [], 'middle_school_grades' => ['هفتم', 'هشتم', 'نهم'], 'fields' => []];
    }

    /**
     * Normalize `students.field` into a canonical field config key (`tajrobi`, `riyazi`, `ensani`, or `null`).
     */
    public function resolveFieldKey(?string $studentField): ?string
    {
        if ($studentField === null || trim($studentField) === '') {
            return null;
        }
        $normField = PersianTextNormalizer::looseKey($studentField);
        if ($normField === '') {
            return null;
        }

        // Direct key match (e.g., "tajrobi")
        $fields = (array) ($this->config['fields'] ?? []);
        if (isset($fields[$normField])) {
            return $normField;
        }

        foreach ((array) ($this->config['field_aliases'] ?? []) as $alias => $fieldKey) {
            $normAlias = PersianTextNormalizer::looseKey((string) $alias);
            if ($normAlias !== '' && str_contains($normField, $normAlias)) {
                $fk = (string) $fieldKey;
                return isset($fields[$fk]) ? $fk : null;
            }
        }

        return null;
    }

    /**
     * Apply cross-field subject rollup to raw Mode-1 lesson buckets.
     *
     * @param array<int, array<string, mixed>> $rawBuckets
     * @return array<int, array<string, mixed>>
     */
    public function apply(array $rawBuckets, ?string $studentField, int|string|null $studentGrade = null): array
    {
        if ($rawBuckets === []) {
            return [];
        }

        $fieldKey = $this->resolveFieldKey($studentField);
        $fieldRule = $fieldKey !== null ? ($this->config['fields'][$fieldKey] ?? null) : null;
        $studentGradeLabel = PersianTextNormalizer::gradeToLabel($studentGrade);
        $middleGrades = array_map(
            static fn ($g): string => PersianTextNormalizer::normalize((string) $g),
            (array) ($this->config['middle_school_grades'] ?? ['هفتم', 'هشتم', 'نهم'])
        );

        // If student has no configured field or is in middle school, keep buckets untouched with empty merged_sources
        if (!is_array($fieldRule) || ($studentGradeLabel !== null && in_array($studentGradeLabel, $middleGrades, true))) {
            return array_values(array_map(static fn (array $b): array => self::finalizeBucket($b), $rawBuckets));
        }

        $targetGroup = PersianTextNormalizer::normalize((string) ($fieldRule['target_group'] ?? ''));
        if ($targetGroup === '') {
            return array_values(array_map(static fn (array $b): array => self::finalizeBucket($b), $rawBuckets));
        }

        // Normalize every bucket's metadata using curriculum tree when subject_id is known
        $enriched = [];
        foreach ($rawBuckets as $idx => $bucket) {
            $enriched[$idx] = $this->enrichBucketMeta($bucket);
        }

        // Index native buckets (already belonging to $targetGroup)
        // Map: targetCanonicalKey => [gradeKey => bucketIdx] and targetCanonicalKey => [bucketIdx, ...]
        $nativeByTargetAndGrade = [];
        $nativeByTarget = [];
        $nativeBySubjectId = [];

        foreach ($enriched as $idx => $b) {
            if (empty($b['has_topic'])) {
                continue;
            }
            if ($b['subject_id'] !== null) {
                $nativeBySubjectId[(int) $b['subject_id']] = $idx;
            }
            if ($b['_group_label'] !== $targetGroup) {
                continue;
            }
            $canonicalTarget = $this->resolveNativeCanonicalTarget($b['_base_lesson_key'], $fieldRule);
            if ($canonicalTarget === null) {
                $canonicalTarget = $b['_base_lesson_key'];
            }
            if ($canonicalTarget === '') {
                continue;
            }
            $gradeKey = $b['_grade_label'] ?? '';
            if (!isset($nativeByTargetAndGrade[$canonicalTarget][$gradeKey])) {
                $nativeByTargetAndGrade[$canonicalTarget][$gradeKey] = $idx;
            }
            $nativeByTarget[$canonicalTarget][] = $idx;
        }

        // Classify each bucket: keep as-is vs merge into a target (existing native or synthetic target)
        $consumedIndices = [];
        /** @var array<int, array<int, array<string, mixed>>> $mergesIntoExistingBucket targetIdx => list of borrowed enriched buckets */
        $mergesIntoExistingBucket = [];
        /** @var array<string, array{target_lesson: string, target_subject_id: ?int, target_grade: ?string, is_same_name: bool, sources: array<int, array<string, mixed>>}> $syntheticGroups */
        $syntheticGroups = [];

        // Track insertion order so synthetic groups appear at the position of their first borrowed source
        $syntheticOrder = [];

        foreach ($enriched as $idx => $b) {
            if (empty($b['has_topic'])) {
                continue;
            }
            // Never merge middle-school questions into high-school subjects
            if ($b['_grade_label'] !== null && in_array($b['_grade_label'], $middleGrades, true)) {
                continue;
            }
            // Already belongs to the student's native branch
            if ($b['_group_label'] === $targetGroup) {
                continue;
            }

            $match = $this->matchRollupRule($b, $fieldRule, $targetGroup);
            if ($match === null) {
                continue;
            }

            // Priority 0: Explicit subject_id override pointing to an existing bucket or specific node
            if ($match['override_target_subject_id'] !== null) {
                $overrideSid = (int) $match['override_target_subject_id'];
                if (isset($nativeBySubjectId[$overrideSid])) {
                    $targetIdx = $nativeBySubjectId[$overrideSid];
                    $mergesIntoExistingBucket[$targetIdx][] = ['bucket' => $b, 'same_name' => $match['is_same_name']];
                    $consumedIndices[$idx] = true;
                    continue;
                }
                $synthKey = 'OV:' . $overrideSid;
                if (!isset($syntheticGroups[$synthKey])) {
                    $syntheticGroups[$synthKey] = [
                        'target_lesson'     => $match['target_lesson'],
                        'target_subject_id' => $overrideSid,
                        'target_grade'      => $b['_grade_label'] ?? $studentGradeLabel,
                        'is_same_name'      => $match['is_same_name'],
                        'sources'           => [],
                    ];
                    $syntheticOrder[$idx] = $synthKey;
                }
                $syntheticGroups[$synthKey]['sources'][] = ['bucket' => $b, 'same_name' => $match['is_same_name']];
                $consumedIndices[$idx] = true;
                continue;
            }

            $canonicalKey = self::normalizeBaseLessonKey($match['target_lesson']);
            $sourceGrade = $b['_grade_label'];

            // Priority 1: Native bucket exists with same target lesson AND same grade
            if ($sourceGrade !== null && isset($nativeByTargetAndGrade[$canonicalKey][$sourceGrade])) {
                $targetIdx = $nativeByTargetAndGrade[$canonicalKey][$sourceGrade];
                $mergesIntoExistingBucket[$targetIdx][] = ['bucket' => $b, 'same_name' => $match['is_same_name']];
                $consumedIndices[$idx] = true;
                continue;
            }

            // Priority 2: Exactly one native bucket exists for this canonical target in the shelf
            if (isset($nativeByTarget[$canonicalKey]) && count($nativeByTarget[$canonicalKey]) === 1) {
                $targetIdx = $nativeByTarget[$canonicalKey][0];
                $mergesIntoExistingBucket[$targetIdx][] = ['bucket' => $b, 'same_name' => $match['is_same_name']];
                $consumedIndices[$idx] = true;
                continue;
            }

            // Priority 3: Multiple native buckets exist; prefer the one matching studentGrade
            if ($studentGradeLabel !== null && isset($nativeByTargetAndGrade[$canonicalKey][$studentGradeLabel])) {
                $targetIdx = $nativeByTargetAndGrade[$canonicalKey][$studentGradeLabel];
                $mergesIntoExistingBucket[$targetIdx][] = ['bucket' => $b, 'same_name' => $match['is_same_name']];
                $consumedIndices[$idx] = true;
                continue;
            }

            // Priority 4: No native bucket exists in the shelf (0 native questions) -> group into synthetic target
            // For same-name shared lessons (e.g. فیزیک دهم + فیزیک یازدهم), keep distinct grades separate.
            // For explicit multi-course rollups (e.g. حسابان + هندسه -> ریاضی), group under the canonical target so they roll up cleanly.
            $synthKey = $match['is_same_name']
                ? ('SN:' . $canonicalKey . ':' . ($sourceGrade ?? ''))
                : ('RL:' . $canonicalKey);

            if (!isset($syntheticGroups[$synthKey])) {
                $syntheticGroups[$synthKey] = [
                    'target_lesson'     => $match['target_lesson'],
                    'target_subject_id' => null,
                    'target_grade'      => null,
                    'is_same_name'      => $match['is_same_name'],
                    'sources'           => [],
                ];
                $syntheticOrder[$idx] = $synthKey;
            }
            $syntheticGroups[$synthKey]['sources'][] = ['bucket' => $b, 'same_name' => $match['is_same_name']];
            $consumedIndices[$idx] = true;
        }

        // Build final ordered output list
        $output = [];
        foreach ($enriched as $idx => $b) {
            // If this index was the first position of a synthetic rolled-up group, emit the synthetic bucket here
            if (isset($syntheticOrder[$idx])) {
                $synthKey = $syntheticOrder[$idx];
                $output[] = $this->buildSyntheticTargetBucket(
                    $syntheticGroups[$synthKey],
                    $targetGroup,
                    $studentGradeLabel
                );
            }

            if (isset($consumedIndices[$idx])) {
                continue;
            }

            // Existing native (or untouched) bucket: attach any merged borrowed sources
            $mergedSources = [];
            if (isset($mergesIntoExistingBucket[$idx])) {
                foreach ($mergesIntoExistingBucket[$idx] as $entry) {
                    $src = $entry['bucket'];
                    $b['auto_count'] = (int) $b['auto_count'] + (int) $src['auto_count'];
                    $b['final_count'] = (int) $b['final_count'] + (int) $src['final_count'];
                    $this->appendMergedSource($mergedSources, $src, (bool) $entry['same_name']);
                }
            }
            $b['merged_sources'] = $mergedSources;
            $output[] = self::finalizeBucket($b);
        }

        return $output;
    }

    /**
     * Enrich a raw bucket with curriculum_nodes metadata (`_raw_lesson_label`, `_base_lesson_key`, `_grade_label`, `_group_label`).
     *
     * @param array<string, mixed> $bucket
     * @return array<string, mixed>
     */
    private function enrichBucketMeta(array $bucket): array
    {
        $subjectId = isset($bucket['subject_id']) && $bucket['subject_id'] !== null ? (int) $bucket['subject_id'] : null;
        $rawLesson = isset($bucket['raw_lesson_label']) && is_string($bucket['raw_lesson_label']) ? trim($bucket['raw_lesson_label']) : '';
        $gradeLabel = isset($bucket['grade_label']) && is_string($bucket['grade_label']) && trim($bucket['grade_label']) !== ''
            ? PersianTextNormalizer::gradeToLabel($bucket['grade_label']) ?? PersianTextNormalizer::normalize($bucket['grade_label'])
            : null;
        $groupLabel = isset($bucket['group_label']) && is_string($bucket['group_label']) && trim($bucket['group_label']) !== ''
            ? (PersianTextNormalizer::fieldToGroupLabel($bucket['group_label']) ?? PersianTextNormalizer::normalize($bucket['group_label']))
            : null;

        if ($subjectId !== null) {
            $node = $this->curriculumRepo->getNodeByIdFromTree($subjectId);
            if ($node !== null) {
                if ($rawLesson === '') {
                    $rawLesson = PersianTextNormalizer::normalize((string) ($node['label'] ?? ''));
                }
                if ($gradeLabel === null && !empty($node['grade_label'])) {
                    $gradeLabel = PersianTextNormalizer::gradeToLabel((string) $node['grade_label'])
                        ?? PersianTextNormalizer::normalize((string) $node['grade_label']);
                }
                if ($groupLabel === null && !empty($node['group_label'])) {
                    $groupLabel = PersianTextNormalizer::fieldToGroupLabel((string) $node['group_label'])
                        ?? PersianTextNormalizer::normalize((string) $node['group_label']);
                }
            }
        }

        if ($rawLesson === '') {
            // Strip " - پایه" suffix from formatted short lesson label if needed
            $lessonStr = PersianTextNormalizer::normalize((string) ($bucket['lesson'] ?? ''));
            $parts = explode(' - ', $lessonStr, 2);
            $rawLesson = trim($parts[0]);
            if ($gradeLabel === null && isset($parts[1])) {
                $gradeLabel = PersianTextNormalizer::gradeToLabel(trim($parts[1]));
            }
        } else {
            $rawLesson = PersianTextNormalizer::normalize($rawLesson);
        }

        $bucket['subject_id'] = $subjectId;
        $bucket['_raw_lesson_label'] = $rawLesson;
        $bucket['_base_lesson_key'] = self::normalizeBaseLessonKey($rawLesson);
        $bucket['_grade_label'] = $gradeLabel;
        $bucket['_group_label'] = $groupLabel;

        return $bucket;
    }

    /**
     * Check whether a native bucket's lesson name corresponds to any configured rollup target's aliases.
     *
     * @param array<string, mixed> $fieldRule
     */
    private function resolveNativeCanonicalTarget(string $baseLessonKey, array $fieldRule): ?string
    {
        if ($baseLessonKey === '') {
            return null;
        }
        foreach ((array) ($fieldRule['rollups'] ?? []) as $rule) {
            $targetLesson = (string) ($rule['target_lesson'] ?? '');
            $aliases = (array) ($rule['target_aliases'] ?? [$targetLesson]);
            foreach ($aliases as $alias) {
                if (self::normalizeBaseLessonKey((string) $alias) === $baseLessonKey) {
                    return self::normalizeBaseLessonKey($targetLesson);
                }
            }
        }
        return null;
    }

    /**
     * Check if a non-native bucket matches any explicit override, rollup rule, or same-name shared lesson rule.
     *
     * @param array<string, mixed> $bucket
     * @param array<string, mixed> $fieldRule
     * @return ?array{target_lesson: string, override_target_subject_id: ?int, is_same_name: bool}
     */
    private function matchRollupRule(array $bucket, array $fieldRule, string $targetGroup): ?array
    {
        $subjectId = $bucket['subject_id'];
        $baseKey = (string) $bucket['_base_lesson_key'];
        $sourceGroup = $bucket['_group_label'];
        $sourceGrade = $bucket['_grade_label'];

        // 1. Explicit subject_id override in config
        $overrides = (array) ($fieldRule['subject_id_overrides'] ?? []);
        if ($subjectId !== null && isset($overrides[$subjectId])) {
            $targetSid = (int) $overrides[$subjectId];
            $targetNode = $this->curriculumRepo->getNodeByIdFromTree($targetSid);
            $targetLabel = $targetNode !== null
                ? PersianTextNormalizer::normalize((string) ($targetNode['label'] ?? ''))
                : (string) $bucket['_raw_lesson_label'];
            return [
                'target_lesson'              => $targetLabel,
                'override_target_subject_id' => $targetSid,
                'is_same_name'               => self::normalizeBaseLessonKey($targetLabel) === $baseKey,
            ];
        }

        if ($baseKey === '') {
            return null;
        }

        // 2. Explicit cross-field rollups (e.g., حسابان/هندسه/گسسته/آمار و احتمال -> ریاضی for تجربی)
        foreach ((array) ($fieldRule['rollups'] ?? []) as $rule) {
            $fromGroups = array_map(
                static fn ($g): string => PersianTextNormalizer::normalize((string) $g),
                (array) ($rule['from_groups'] ?? [])
            );
            $allowMissingGroup = !empty($rule['allow_missing_group']);

            $groupMatches = ($sourceGroup !== null && in_array($sourceGroup, $fromGroups, true))
                || ($sourceGroup === null && $allowMissingGroup);

            if (!$groupMatches) {
                continue;
            }

            foreach ((array) ($rule['source_lessons'] ?? []) as $srcLesson) {
                if (self::normalizeBaseLessonKey((string) $srcLesson) === $baseKey) {
                    return [
                        'target_lesson'              => PersianTextNormalizer::normalize((string) ($rule['target_lesson'] ?? '')),
                        'override_target_subject_id' => null,
                        'is_same_name'               => self::normalizeBaseLessonKey((string) ($rule['target_lesson'] ?? '')) === $baseKey,
                    ];
                }
            }
        }

        // 3. Same-name shared lessons across branches (e.g., فیزیک/شیمی between تجربی <-> ریاضی)
        $shared = (array) ($fieldRule['same_name_shared_lessons'] ?? []);
        $sharedFromGroups = array_map(
            static fn ($g): string => PersianTextNormalizer::normalize((string) $g),
            (array) ($shared['from_groups'] ?? [])
        );

        if ($sourceGroup !== null && in_array($sourceGroup, $sharedFromGroups, true)) {
            $matchedSharedName = null;
            foreach ((array) ($shared['lessons'] ?? []) as $sharedLesson) {
                if (self::normalizeBaseLessonKey((string) $sharedLesson) === $baseKey) {
                    $matchedSharedName = PersianTextNormalizer::normalize((string) $sharedLesson);
                    break;
                }
            }

            if ($matchedSharedName !== null) {
                // Only merge same-name shared lessons if the target branch ACTUALLY has that lesson node for this grade
                // (e.g., for ریاضی students: `ریاضی` exists in grade 10, does NOT exist in grades 11/12!).
                $targetNode = $this->curriculumRepo->findLessonNodeInGroup(
                    $matchedSharedName,
                    $sourceGrade,
                    $targetGroup
                );
                if ($targetNode !== null) {
                    return [
                        'target_lesson'              => $matchedSharedName,
                        'override_target_subject_id' => null,
                        'is_same_name'               => true,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Build a rolled-up target bucket when ALL questions came from borrowed sources (0 native questions).
     *
     * @param array{target_lesson: string, target_subject_id: ?int, target_grade: ?string, is_same_name: bool, sources: array<int, array<string, mixed>>} $group
     * @return array<string, mixed>
     */
    private function buildSyntheticTargetBucket(array $group, string $targetGroup, ?string $studentGradeLabel): array
    {
        $targetNode = null;
        if ($group['target_subject_id'] !== null) {
            $targetNode = $this->curriculumRepo->getNodeByIdFromTree((int) $group['target_subject_id']);
        }

        // Collect distinct source grades
        $sourceGrades = [];
        foreach ($group['sources'] as $entry) {
            $g = $entry['bucket']['_grade_label'] ?? null;
            if (is_string($g) && $g !== '' && !in_array($g, $sourceGrades, true)) {
                $sourceGrades[] = $g;
            }
        }

        if ($targetNode === null) {
            // Try grades in deterministic priority order:
            //   1. Unique shared source grade (e.g. all borrowed questions are یازدهم)
            //   2. Student's own grade (e.g. mixed borrowed grades for a دوازدهم student)
            //   3. Each source grade in order
            //   4. Grade-less fallback inside targetGroup
            $candidateGrades = [];
            if (count($sourceGrades) === 1) {
                $candidateGrades[] = $sourceGrades[0];
            }
            if ($studentGradeLabel !== null && !in_array($studentGradeLabel, $candidateGrades, true)) {
                $candidateGrades[] = $studentGradeLabel;
            }
            foreach ($sourceGrades as $sg) {
                if (!in_array($sg, $candidateGrades, true)) {
                    $candidateGrades[] = $sg;
                }
            }

            foreach ($candidateGrades as $cg) {
                $found = $this->curriculumRepo->findLessonNodeInGroup($group['target_lesson'], $cg, $targetGroup);
                if ($found !== null) {
                    $targetNode = $found;
                    break;
                }
            }
            if ($targetNode === null) {
                $targetNode = $this->curriculumRepo->findLessonNodeInGroup($group['target_lesson'], null, $targetGroup);
            }
        }

        $targetSubjectId = $targetNode !== null ? (int) $targetNode['id'] : null;
        $fallbackGrade = count($sourceGrades) === 1 ? $sourceGrades[0] : ($studentGradeLabel ?? ($sourceGrades[0] ?? null));
        $targetLessonLabel = $targetNode !== null
            ? CurriculumRepository::formatShortLessonLabel(
                (string) $targetNode['label'],
                $targetNode['grade_label'] ?? $fallbackGrade
            )
            : CurriculumRepository::formatShortLessonLabel($group['target_lesson'], $fallbackGrade);

        $totalCount = 0;
        $mergedSources = [];
        foreach ($group['sources'] as $entry) {
            $src = $entry['bucket'];
            $totalCount += (int) $src['auto_count'];
            $this->appendMergedSource($mergedSources, $src, (bool) $entry['same_name']);
        }

        return [
            'subject_id'     => $targetSubjectId,
            'lesson'         => $targetLessonLabel,
            'topic_ids'      => [],
            'topic_labels'   => [],
            'auto_count'     => $totalCount,
            'final_count'    => $totalCount,
            'is_manual'      => false,
            'has_topic'      => true,
            'merged_sources' => $mergedSources,
        ];
    }

    /**
     * Append or accumulate a borrowed source entry into `$mergedSources`.
     *
     * @param array<int, array{subject_id: ?int, lesson: string, count: int}> $mergedSources
     * @param array<string, mixed> $sourceBucket
     */
    private function appendMergedSource(array &$mergedSources, array $sourceBucket, bool $isSameName): void
    {
        $sid = $sourceBucket['subject_id'] !== null ? (int) $sourceBucket['subject_id'] : null;
        $baseLabel = (string) ($sourceBucket['_raw_lesson_label'] ?? $sourceBucket['lesson']);
        if ($isSameName && !empty($sourceBucket['_group_label'])) {
            $displayLabel = $baseLabel . ' (' . $sourceBucket['_group_label'] . ')';
        } else {
            $displayLabel = $baseLabel;
        }
        $count = (int) ($sourceBucket['auto_count'] ?? 0);
        if ($count <= 0) {
            return;
        }

        foreach ($mergedSources as &$existing) {
            if ($existing['subject_id'] === $sid && $existing['lesson'] === $displayLabel) {
                $existing['count'] += $count;
                return;
            }
        }
        unset($existing);

        $mergedSources[] = [
            'subject_id' => $sid,
            'lesson'     => $displayLabel,
            'count'      => $count,
        ];
    }

    /**
     * Strip internal `_`-prefixed keys and ensure `merged_sources` is always present as a clean list.
     *
     * @param array<string, mixed> $bucket
     * @return array<string, mixed>
     */
    private static function finalizeBucket(array $bucket): array
    {
        unset(
            $bucket['raw_lesson_label'],
            $bucket['grade_label'],
            $bucket['group_label'],
            $bucket['_raw_lesson_label'],
            $bucket['_base_lesson_key'],
            $bucket['_grade_label'],
            $bucket['_group_label']
        );
        $bucket['merged_sources'] = array_values((array) ($bucket['merged_sources'] ?? []));
        return $bucket;
    }

    /**
     * Normalize a lesson name to a canonical loose key with trailing book number (`1`, `2`, `3`) removed.
     * E.g. "حسابان ۱" -> "حسابان", "هندسه (2)" -> "هندسه", "ریاضیات گسسته" -> "ریاضیاتگسسته".
     */
    public static function normalizeBaseLessonKey(string $lessonName): string
    {
        $loose = PersianTextNormalizer::looseKey($lessonName);
        if ($loose === '') {
            return '';
        }
        return preg_replace('/[123]$/u', '', $loose) ?? $loose;
    }
}
