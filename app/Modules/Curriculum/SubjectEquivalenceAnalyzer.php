<?php

declare(strict_types=1);

namespace App\Modules\Curriculum;

/**
 * Pure, data-driven, read-only analyzer for cross-branch lesson equivalences in `curriculum_nodes`.
 *
 * No hardcoded lesson lists or manual groups are assumed:
 *   1. Finds every pair of `lesson` nodes across different branches that share the same
 *      normalized lesson name AND the same normalized grade.
 *   2. Computes Jaccard similarity independently on normalized chapter titles and
 *      normalized subtopic (گفتار) titles.
 *   3. Classifies each pair strictly by chapter Jaccard threshold:
 *        - `merge`  if chapter_jaccard >= 0.8
 *        - `review` if 0.6 <= chapter_jaccard < 0.8
 *        - `skip`   if chapter_jaccard < 0.6 (or no chapters exist to compare)
 *   4. Lists unmatched chapters on each side separately for human review.
 */
final class SubjectEquivalenceAnalyzer
{
    public const MERGE_THRESHOLD = 0.8;
    public const REVIEW_THRESHOLD = 0.6;

    /**
     * CSV header columns in exact order.
     *
     * @var array<int, string>
     */
    public const CSV_HEADERS = [
        'lesson_name',
        'grade',
        'subject_id_a',
        'branch_a',
        'subject_id_b',
        'branch_b',
        'chapters_count_a',
        'chapters_count_b',
        'common_chapters_count',
        'chapter_jaccard',
        'subtopics_count_a',
        'subtopics_count_b',
        'common_subtopics_count',
        'subtopic_jaccard',
        'suggested_decision',
        'unmatched_chapters_a',
        'unmatched_chapters_b',
    ];

    /**
     * Analyze raw `curriculum_nodes` rows and return all cross-branch same-name + same-grade lesson pairs.
     * Works identically whether or not `enrich_curriculum_nodes.php` has already been executed.
     *
     * @param array<int, array{id: int|string, parent_id: int|string|null, label: string, level: int|string, sort_order?: int|string}> $rows
     * @return array<int, array{
     *   lesson_name: string,
     *   grade: string,
     *   subject_id_a: int,
     *   branch_a: string,
     *   subject_id_b: int,
     *   branch_b: string,
     *   chapters_count_a: int,
     *   chapters_count_b: int,
     *   common_chapters_count: int,
     *   chapter_jaccard: ?float,
     *   subtopics_count_a: int,
     *   subtopics_count_b: int,
     *   common_subtopics_count: int,
     *   subtopic_jaccard: ?float,
     *   suggested_decision: string,
     *   unmatched_chapters_a: array<int, string>,
     *   unmatched_chapters_b: array<int, string>
     * }>
     */
    public static function analyze(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $byId = [];
        $childrenByParent = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $parentId = isset($row['parent_id']) && $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
            $byId[$id] = [
                'id'         => $id,
                'parent_id'  => $parentId,
                'label'      => (string) ($row['label'] ?? ''),
                'level'      => (int) ($row['level'] ?? 0),
                'sort_order' => (int) ($row['sort_order'] ?? 0),
            ];
            $childrenByParent[$parentId ?? 0][] = $id;
        }

        // Sort children deterministically by (sort_order ASC, id ASC)
        foreach ($childrenByParent as &$childIds) {
            usort($childIds, static function (int $a, int $b) use ($byId): int {
                return ($byId[$a]['sort_order'] <=> $byId[$b]['sort_order']) ?: ($a <=> $b);
            });
        }
        unset($childIds);

        // Determine whether each level-1 segment has a `group` level (متوسطه 2) or direct `grade` level (متوسطه 1)
        $segmentHasGroup = [];
        foreach ($byId as $id => $node) {
            if ($node['level'] !== 1) {
                continue;
            }
            $normSeg = PersianTextNormalizer::looseKey($node['label']);
            if (str_contains($normSeg, 'متوسطه1')) {
                $segmentHasGroup[$id] = false;
                continue;
            }
            if (str_contains($normSeg, 'متوسطه2')) {
                $segmentHasGroup[$id] = true;
                continue;
            }
            $isGradeDirectly = false;
            foreach (($childrenByParent[$id] ?? []) as $cid) {
                if (PersianTextNormalizer::gradeToLabel($byId[$cid]['label'] ?? '') !== null) {
                    $isGradeDirectly = true;
                    break;
                }
            }
            $segmentHasGroup[$id] = !$isGradeDirectly;
        }

        // Extract every `lesson` node along with its branch metadata, chapters, and subtopics
        /** @var array<string, array<int, array<string, mixed>>> $lessonsByKey */
        $lessonsByKey = [];

        foreach ($byId as $id => $node) {
            $chain = [];
            $cur = $id;
            $guard = 0;
            while ($cur !== null && isset($byId[$cur]) && $guard < 20) {
                array_unshift($chain, $byId[$cur]);
                $cur = $byId[$cur]['parent_id'];
                $guard++;
            }

            $segmentId = null;
            $segmentLabel = '';
            foreach ($chain as $anc) {
                if ($anc['level'] === 1) {
                    $segmentId = $anc['id'];
                    $segmentLabel = PersianTextNormalizer::normalize($anc['label']);
                    break;
                }
            }

            $hasGroup = $segmentId !== null ? ($segmentHasGroup[$segmentId] ?? true) : true;
            $nodeType = self::classifyNodeType($node['level'], $hasGroup);
            if ($nodeType !== 'lesson') {
                continue;
            }

            $groupId = null;
            $groupLabel = null;
            $gradeLabel = null;
            foreach ($chain as $anc) {
                $ancType = self::classifyNodeType($anc['level'], $hasGroup);
                if ($ancType === 'group') {
                    $groupId = $anc['id'];
                    $groupLabel = PersianTextNormalizer::normalize($anc['label']);
                } elseif ($ancType === 'grade') {
                    $gradeLabel = PersianTextNormalizer::normalize($anc['label']);
                }
            }

            $lessonLabel = PersianTextNormalizer::normalize($node['label']);
            $normLesson = PersianTextNormalizer::normalizeForSearch($lessonLabel);
            $normGrade = $gradeLabel !== null ? PersianTextNormalizer::normalizeForSearch($gradeLabel) : '';
            if ($normLesson === '' || $normGrade === '') {
                continue;
            }

            // Collect normalized chapter titles (direct children) and subtopic titles (grandchildren)
            /** @var array<string, string> $chaptersMap norm_title => readable_label */
            $chaptersMap = [];
            /** @var array<string, string> $subtopicsMap norm_title => readable_label */
            $subtopicsMap = [];

            foreach (($childrenByParent[$id] ?? []) as $chId) {
                $chNode = $byId[$chId];
                $chReadable = PersianTextNormalizer::normalize($chNode['label']);
                $chNorm = PersianTextNormalizer::normalizeForSearch($chReadable);
                if ($chNorm !== '' && !isset($chaptersMap[$chNorm])) {
                    $chaptersMap[$chNorm] = $chReadable;
                }

                foreach (($childrenByParent[$chId] ?? []) as $subId) {
                    $subNode = $byId[$subId];
                    $subReadable = PersianTextNormalizer::normalize($subNode['label']);
                    $subNorm = PersianTextNormalizer::normalizeForSearch($subReadable);
                    if ($subNorm !== '' && !isset($subtopicsMap[$subNorm])) {
                        $subtopicsMap[$subNorm] = $subReadable;
                    }
                }
            }

            $branchKey = ($segmentId ?? 0) . ':' . ($groupId ?? 0);
            $branchLabel = $groupLabel !== null && $groupLabel !== ''
                ? ($segmentLabel !== '' ? "{$segmentLabel} / {$groupLabel}" : $groupLabel)
                : ($segmentLabel !== '' ? $segmentLabel : 'نامشخص');

            $pairKey = $normLesson . "\0" . $normGrade;
            $lessonsByKey[$pairKey][] = [
                'id'           => $id,
                'parent_id'    => $node['parent_id'],
                'lesson_name'  => $lessonLabel,
                'grade'        => $gradeLabel,
                'branch_key'   => $branchKey,
                'branch_label' => $branchLabel,
                'chapters'     => $chaptersMap,
                'subtopics'    => $subtopicsMap,
            ];
        }

        // Compare all unordered cross-branch pairs within each (normalized_lesson_name, normalized_grade) bucket
        $pairs = [];
        foreach ($lessonsByKey as $groupLessons) {
            if (count($groupLessons) < 2) {
                continue;
            }

            usort($groupLessons, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
            $n = count($groupLessons);

            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $a = $groupLessons[$i];
                    $b = $groupLessons[$j];

                    // Only compare lessons from DIFFERENT branches
                    if ($a['branch_key'] === $b['branch_key']) {
                        continue;
                    }

                    $chStats = self::computeJaccardWithDiff($a['chapters'], $b['chapters']);
                    $subStats = self::computeJaccardWithDiff($a['subtopics'], $b['subtopics']);

                    $pairs[] = [
                        'lesson_name'            => $a['lesson_name'],
                        'grade'                  => $a['grade'],
                        'subject_id_a'           => (int) $a['id'],
                        'branch_a'               => (string) $a['branch_label'],
                        'subject_id_b'           => (int) $b['id'],
                        'branch_b'               => (string) $b['branch_label'],
                        'chapters_count_a'       => $chStats['count_a'],
                        'chapters_count_b'       => $chStats['count_b'],
                        'common_chapters_count'  => $chStats['common_count'],
                        'chapter_jaccard'        => $chStats['jaccard'],
                        'subtopics_count_a'      => $subStats['count_a'],
                        'subtopics_count_b'      => $subStats['count_b'],
                        'common_subtopics_count' => $subStats['common_count'],
                        'subtopic_jaccard'       => $subStats['jaccard'],
                        'suggested_decision'     => self::decide($chStats['jaccard']),
                        'unmatched_chapters_a'   => $chStats['only_a'],
                        'unmatched_chapters_b'   => $chStats['only_b'],
                    ];
                }
            }
        }

        usort($pairs, static function (array $x, array $y): int {
            $xNull = $x['chapter_jaccard'] === null ? 1 : 0;
            $yNull = $y['chapter_jaccard'] === null ? 1 : 0;
            if ($xNull !== $yNull) {
                return $xNull <=> $yNull;
            }
            if ($x['chapter_jaccard'] !== $y['chapter_jaccard']) {
                return ($y['chapter_jaccard'] <=> $x['chapter_jaccard']);
            }
            return strcmp($x['lesson_name'], $y['lesson_name'])
                ?: strcmp($x['grade'], $y['grade'])
                ?: ($x['subject_id_a'] <=> $y['subject_id_a'])
                ?: ($x['subject_id_b'] <=> $y['subject_id_b']);
        });

        return $pairs;
    }

    /**
     * Pure statistical decision rule (no hardcoded lesson overrides):
     *   - merge  : chapter_jaccard >= 0.8
     *   - review : 0.6 <= chapter_jaccard < 0.8
     *   - skip   : chapter_jaccard < 0.6 or null (empty chapter sets)
     */
    public static function decide(?float $chapterJaccard): string
    {
        if ($chapterJaccard === null) {
            return 'skip';
        }
        // Small epsilon guards IEEE-754 boundary cases like 4/5 = 0.8 or 3/5 = 0.6
        if ($chapterJaccard + 1e-12 >= self::MERGE_THRESHOLD) {
            return 'merge';
        }
        if ($chapterJaccard + 1e-12 >= self::REVIEW_THRESHOLD) {
            return 'review';
        }
        return 'skip';
    }

    /**
     * Compute Jaccard similarity and unmatched original labels for two normalized_key => original_label maps.
     *
     * @param array<string, string> $setA
     * @param array<string, string> $setB
     * @return array{
     *   count_a: int,
     *   count_b: int,
     *   common_count: int,
     *   union_count: int,
     *   jaccard: ?float,
     *   only_a: array<int, string>,
     *   only_b: array<int, string>
     * }
     */
    public static function computeJaccardWithDiff(array $setA, array $setB): array
    {
        $countA = count($setA);
        $countB = count($setB);
        $common = 0;
        $onlyA = [];
        $onlyB = [];

        foreach ($setA as $norm => $label) {
            if (isset($setB[$norm])) {
                $common++;
            } else {
                $onlyA[] = $label;
            }
        }
        foreach ($setB as $norm => $label) {
            if (!isset($setA[$norm])) {
                $onlyB[] = $label;
            }
        }

        $union = $countA + $countB - $common;
        $jaccard = $union > 0 ? round($common / $union, 4) : null;

        return [
            'count_a'      => $countA,
            'count_b'      => $countB,
            'common_count' => $common,
            'union_count'  => $union,
            'jaccard'      => $jaccard,
            'only_a'       => $onlyA,
            'only_b'       => $onlyB,
        ];
    }

    /**
     * Render analyzed pairs to RFC-4180 UTF-8 CSV string.
     *
     * @param array<int, array<string, mixed>> $pairs
     */
    public static function toCsv(array $pairs, bool $includeUtf8Bom = false): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Failed to open temporary memory stream for CSV output.');
        }

        if ($includeUtf8Bom) {
            fwrite($stream, "\xEF\xBB\xBF");
        }

        fputcsv($stream, self::CSV_HEADERS);

        foreach ($pairs as $p) {
            fputcsv($stream, [
                (string) $p['lesson_name'],
                (string) $p['grade'],
                (int) $p['subject_id_a'],
                (string) $p['branch_a'],
                (int) $p['subject_id_b'],
                (string) $p['branch_b'],
                (int) $p['chapters_count_a'],
                (int) $p['chapters_count_b'],
                (int) $p['common_chapters_count'],
                $p['chapter_jaccard'] !== null ? number_format((float) $p['chapter_jaccard'], 4, '.', '') : '',
                (int) $p['subtopics_count_a'],
                (int) $p['subtopics_count_b'],
                (int) $p['common_subtopics_count'],
                $p['subtopic_jaccard'] !== null ? number_format((float) $p['subtopic_jaccard'], 4, '.', '') : '',
                (string) $p['suggested_decision'],
                implode(' | ', (array) $p['unmatched_chapters_a']),
                implode(' | ', (array) $p['unmatched_chapters_b']),
            ]);
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return is_string($csv) ? $csv : '';
    }

    private static function classifyNodeType(int $level, bool $hasGroup): string
    {
        if ($level <= 0) {
            return 'root';
        }
        if ($level === 1) {
            return 'segment';
        }
        if (!$hasGroup) {
            return match (true) {
                $level === 2 => 'grade',
                $level === 3 => 'lesson',
                $level === 4 => 'chapter',
                $level === 5 => 'subtopic',
                default      => 'detail',
            };
        }
        return match (true) {
            $level === 2 => 'group',
            $level === 3 => 'grade',
            $level === 4 => 'lesson',
            $level === 5 => 'chapter',
            $level === 6 => 'subtopic',
            default      => 'detail',
        };
    }
}
