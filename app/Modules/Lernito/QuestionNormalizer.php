<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pure normalizer turning raw Lernito shelf & question JSON documents into
 * canonical database rows for lernito_shelves, lernito_questions, and lernito_question_parts.
 */
final class QuestionNormalizer
{
    public const DESCRIPTIVE_TYPE = 'description';

    /**
     * Normalize raw shelf records into canonical shape preserving exact order.
     *
     * @param array<int, mixed> $records
     * @return array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}>
     */
    public static function normalizeShelfRecords(array $records): array
    {
        $normalized = [];
        $position = 0;

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $qid = trim((string) ($record['_id'] ?? $record['question_lernito_id'] ?? $record['id'] ?? ''));
            if ($qid === '') {
                continue;
            }
            $docType = trim((string) ($record['docType'] ?? $record['doc_type'] ?? 'Question'));
            if ($docType === '') {
                $docType = 'Question';
            }

            $subParts = self::normalizeSubParts($record['subParts'] ?? $record['sub_parts'] ?? null);

            $normalized[] = [
                'position'            => $position,
                'question_lernito_id' => $qid,
                'doc_type'            => self::truncate($docType, 32) ?? 'Question',
                'sub_parts'           => $subParts,
            ];
            $position++;
        }

        return $normalized;
    }

    /**
     * Compute a deterministic SHA-256 hash over canonical shelf records (replaces unreliable dateModified).
     *
     * @param array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}> $normalizedRecords
     */
    public static function computeRecordsHash(array $normalizedRecords): string
    {
        $canonical = [];
        foreach ($normalizedRecords as $rec) {
            $canonical[] = [
                'p' => (int) $rec['position'],
                'q' => (string) $rec['question_lernito_id'],
                't' => (string) $rec['doc_type'],
                's' => $rec['sub_parts'],
            ];
        }
        $json = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash('sha256', $json !== false ? $json : '[]');
    }

    /**
     * Normalize a raw Lernito shelf document.
     *
     * @param array<string, mixed> $shelfDoc
     * @return array{
     *   shelf: array<string, mixed>,
     *   records: array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}>
     * }
     */
    public static function normalizeShelf(array $shelfDoc, string $account): array
    {
        $lernitoId = trim((string) ($shelfDoc['_id'] ?? ''));
        if ($lernitoId === '') {
            throw new InvalidArgumentException('سند شلف لرنیتو فاقد شناسه _id است.');
        }

        $rawRecords = isset($shelfDoc['records']) && is_array($shelfDoc['records']) ? $shelfDoc['records'] : [];
        $records = self::normalizeShelfRecords($rawRecords);
        $recordsHash = self::computeRecordsHash($records);

        $name = trim((string) ($shelfDoc['name'] ?? $shelfDoc['title'] ?? ''));
        $color = self::nullableString($shelfDoc['color'] ?? null, 32);
        $creatorId = self::nullableString($shelfDoc['creatorId'] ?? null, 64);

        $createdAt = self::parseIsoToUtc($shelfDoc['dateCreated'] ?? $shelfDoc['createdAt'] ?? null)
            ?? self::extractObjectIdUtc($lernitoId);
        $modifiedAt = self::parseIsoToUtc($shelfDoc['dateModified'] ?? $shelfDoc['updatedAt'] ?? null);

        return [
            'shelf' => [
                'lernito_id'          => self::truncate($lernitoId, 64) ?? $lernitoId,
                'account'             => strtolower(trim($account)),
                'name'                => self::truncate($name, 255) ?? '',
                'color'               => $color,
                'creator_id'          => $creatorId,
                'record_count'        => count($records),
                'records_hash'        => $recordsHash,
                'lernito_created_at'  => $createdAt,
                'lernito_modified_at' => $modifiedAt,
            ],
            'records' => $records,
        ];
    }

    /**
     * Extract UTC creation datetime from a standard 24-hex MongoDB ObjectId if present.
     */
    public static function extractObjectIdUtc(string $id): ?string
    {
        if (preg_match('/^[0-9a-fA-F]{24}$/', $id) !== 1) {
            return null;
        }
        $ts = hexdec(substr($id, 0, 8));
        if (!is_int($ts) || $ts <= 0) {
            return null;
        }
        return gmdate('Y-m-d H:i:s', $ts);
    }

    /**
     * Normalize a raw Lernito question document into:
     *   - parent row for lernito_questions
     *   - normalized part rows for lernito_question_parts
     *
     * Rules:
     *   - Do NOT rely on `isSeparable`; rely on non-empty `subQuestions` and `count`.
     *   - Never physically discard `type = "description"` parts; store and mark `is_descriptive = 1`.
     *   - Topic priority: first topic with `isMainTopic === true`, fallback first topic, else NULL + `has_topic = 0`.
     *   - Store `subject0` in `subject` / `primary_subject` (while keeping complete `topics_json` including `subject1`).
     *
     * @param array<string, mixed> $doc
     * @return array{
     *   question: array<string, mixed>,
     *   parts: array<int, array<string, mixed>>
     * }
     */
    public static function normalizeQuestion(array $doc, ?string $sourceAccount = null): array
    {
        $lernitoId = trim((string) ($doc['_id'] ?? ''));
        if ($lernitoId === '') {
            throw new InvalidArgumentException('سند سوال لرنیتو فاقد شناسه _id است.');
        }

        $rawSubQuestions = isset($doc['subQuestions']) && is_array($doc['subQuestions'])
            ? array_values(array_filter($doc['subQuestions'], 'is_array'))
            : [];

        $isMultipart = count($rawSubQuestions) > 0;
        $rawType = trim((string) ($doc['type'] ?? ''));
        $questionType = $isMultipart
            ? 'multipart'
            : ($rawType !== '' ? (self::truncate($rawType, 32) ?? 'unknown') : 'unknown');

        $isParentDescriptive = !$isMultipart && self::isDescriptiveType($questionType);

        $declaredCount = isset($doc['count']) && is_numeric($doc['count']) ? (int) $doc['count'] : 1;
        $partCount = $isMultipart ? count($rawSubQuestions) : max(1, $declaredCount);

        $difficulty = self::extractDifficulty($doc['difficulty'] ?? null);

        $questionHtml = isset($doc['question']) && is_string($doc['question'])
            ? QuestionHtmlSanitizer::sanitizeHtml($doc['question'])
            : '';

        $rawTopics = isset($doc['topics']) && is_array($doc['topics']) ? array_values($doc['topics']) : null;
        $parts = [];

        if ($isMultipart) {
            foreach ($rawSubQuestions as $idx => $sub) {
                $subTypeRaw = trim((string) ($sub['type'] ?? ''));
                $subType = $subTypeRaw !== '' ? (self::truncate($subTypeRaw, 32) ?? 'unknown') : 'unknown';
                $subTopics = isset($sub['topics']) && is_array($sub['topics']) ? array_values($sub['topics']) : [];
                $selectedTopic = self::extractPrimaryTopic($subTopics);
                $subDifficulty = self::extractDifficulty($sub['difficulty'] ?? null);

                $parts[] = [
                    'part_index'     => $idx,
                    'part_type'      => $subType,
                    'is_descriptive' => self::isDescriptiveType($subType) ? 1 : 0,
                    'difficulty'     => $subDifficulty,
                    'segment'        => $selectedTopic['segment'],
                    'grade'          => $selectedTopic['grade'],
                    'group_name'     => $selectedTopic['group'],
                    'lesson'         => $selectedTopic['lesson'],
                    'chapter'        => $selectedTopic['chapter'],
                    'subject'        => $selectedTopic['subject'],
                    'subject1'       => $selectedTopic['subject1'],
                    'subject2'       => $selectedTopic['subject2'],
                    'branch_string'  => $selectedTopic['branch_string'],
                    'has_topic'      => $selectedTopic['has_topic'] ? 1 : 0,
                    'topics_json'    => $subTopics !== [] ? self::encodeJson($subTopics) : null,
                ];
            }

            // Preserve a single parent fallback difficulty for legacy reads; analytics
            // always prefers lernito_question_parts.difficulty for exact per-unit accuracy.
            if ($difficulty === null) {
                $difficulty = self::resolveMultipartFallbackDifficulty($parts);
            }
        } else {
            $singleTopics = $rawTopics ?? [];
            $selectedTopic = self::extractPrimaryTopic($singleTopics);

            $parts[] = [
                'part_index'     => 0,
                'part_type'      => $questionType,
                'is_descriptive' => $isParentDescriptive ? 1 : 0,
                'difficulty'     => $difficulty,
                'segment'        => $selectedTopic['segment'],
                'grade'          => $selectedTopic['grade'],
                'group_name'     => $selectedTopic['group'],
                'lesson'         => $selectedTopic['lesson'],
                'chapter'        => $selectedTopic['chapter'],
                'subject'        => $selectedTopic['subject'],
                'subject1'       => $selectedTopic['subject1'],
                'subject2'       => $selectedTopic['subject2'],
                'branch_string'  => $selectedTopic['branch_string'],
                'has_topic'      => $selectedTopic['has_topic'] ? 1 : 0,
                'topics_json'    => $singleTopics !== [] ? self::encodeJson($singleTopics) : null,
            ];
        }

        // Parent primary_* topic: prefer parent topics if present, else first part with a topic (fallback part 0)
        $parentTopic = self::extractPrimaryTopic($rawTopics ?? []);
        if (!$parentTopic['has_topic'] && $isMultipart) {
            foreach ($parts as $part) {
                if ((int) $part['has_topic'] === 1) {
                    $parentTopic = [
                        'has_topic'     => true,
                        'segment'       => $part['segment'],
                        'group'         => $part['group_name'],
                        'grade'         => $part['grade'],
                        'lesson'        => $part['lesson'],
                        'chapter'       => $part['chapter'],
                        'subject'       => $part['subject'],
                        'subject1'      => $part['subject1'],
                        'subject2'      => $part['subject2'],
                        'branch_string' => $part['branch_string'],
                    ];
                    break;
                }
            }
        }

        $rawReferences = isset($doc['references']) && is_array($doc['references']) ? array_values($doc['references']) : [];
        $primaryRef = self::extractPrimaryReference($rawReferences);
        $qualityFlags = self::extractQualityFlags($doc['flags'] ?? null);
        $numOfExpand = self::extractNumOfExpand($doc['numOfExpand'] ?? null);
        $examScore = self::extractExamScore($doc['examScore'] ?? null);

        $version = isset($doc['version']) && is_numeric($doc['version'])
            ? max(0, (int) $doc['version'])
            : null;

        $sanitizedChoices = isset($doc['choices']) && is_array($doc['choices'])
            ? QuestionHtmlSanitizer::sanitizeChoices($doc['choices'])
            : null;
        $sanitizedSubQuestions = $isMultipart
            ? QuestionHtmlSanitizer::sanitizeSubQuestions($rawSubQuestions)
            : null;

        $questionRow = [
            'lernito_id'         => self::truncate($lernitoId, 64) ?? $lernitoId,
            'source_account'     => $sourceAccount !== null ? strtolower(trim($sourceAccount)) : null,
            'question_type'      => $questionType,
            'is_multipart'       => $isMultipart ? 1 : 0,
            'is_descriptive'     => $isParentDescriptive ? 1 : 0,
            'part_count'         => $partCount,
            'difficulty'         => $difficulty,
            'question_html'      => $questionHtml,
            'choices_json'       => $sanitizedChoices !== null ? self::encodeJson($sanitizedChoices) : null,
            'sub_questions_json' => $sanitizedSubQuestions !== null ? self::encodeJson($sanitizedSubQuestions) : null,
            'topics_json'        => $rawTopics !== null && $rawTopics !== [] ? self::encodeJson($rawTopics) : null,
            'references_json'    => isset($doc['references']) && is_array($doc['references']) ? self::encodeJson($doc['references']) : null,
            'flags_json'         => isset($doc['flags']) && is_array($doc['flags']) ? self::encodeJson($doc['flags']) : null,
            'primary_ref_kind'   => $primaryRef['kind'],
            'primary_ref_type'   => $primaryRef['type'],
            'primary_ref_year'   => $primaryRef['year'],
            'is_buggy'           => $qualityFlags['is_buggy'],
            'has_bug_report'     => $qualityFlags['has_bug_report'],
            'num_of_expand'      => $numOfExpand,
            'exam_score'         => $examScore,
            'has_topic'          => $parentTopic['has_topic'] ? 1 : 0,
            'primary_segment'    => $parentTopic['segment'],
            'primary_group'      => $parentTopic['group'],
            'primary_grade'      => $parentTopic['grade'],
            'primary_lesson'     => $parentTopic['lesson'],
            'primary_chapter'    => $parentTopic['chapter'],
            'primary_subject'    => $parentTopic['subject'],
            'lernito_version'    => $version,
            'lernito_created_by' => self::nullableString($doc['createdBy'] ?? null, 64),
            'lernito_created_at' => self::parseIsoToUtc($doc['dateCreated'] ?? null),
            'raw_json'           => self::encodeJson($doc),
        ];

        return [
            'question' => $questionRow,
            'parts'    => $parts,
        ];
    }

    /**
     * Extract primary topic fields from a topics array.
     * Priority: first topic with isMainTopic === true, fallback first topic.
     *
     * @param array<int, mixed> $topics
     * @return array{
     *   has_topic: bool,
     *   segment: ?string,
     *   group: ?string,
     *   grade: ?string,
     *   lesson: ?string,
     *   chapter: ?string,
     *   subject: ?string,
     *   subject1: ?string,
     *   subject2: ?string,
     *   branch_string: ?string
     * }
     */
    public static function extractPrimaryTopic(array $topics): array
    {
        $valid = [];
        foreach ($topics as $item) {
            if (is_array($item) && $item !== []) {
                $valid[] = $item;
            }
        }

        if ($valid === []) {
            return [
                'has_topic'     => false,
                'segment'       => null,
                'group'         => null,
                'grade'         => null,
                'lesson'        => null,
                'chapter'       => null,
                'subject'       => null,
                'subject1'      => null,
                'subject2'      => null,
                'branch_string' => null,
            ];
        }

        $chosen = null;
        foreach ($valid as $candidate) {
            if (($candidate['isMainTopic'] ?? false) === true) {
                $chosen = $candidate;
                break;
            }
        }
        if ($chosen === null) {
            $chosen = $valid[0];
        }

        $segment = self::nullableString($chosen['segment'] ?? null, 64);
        $group = self::nullableString($chosen['group'] ?? $chosen['group_name'] ?? null, 64);
        $grade = self::nullableString($chosen['grade'] ?? null, 64);
        $lesson = self::nullableString($chosen['lesson'] ?? null, 128);
        $chapter = self::nullableString($chosen['chapter'] ?? null, 255);
        $subject = self::nullableString($chosen['subject0'] ?? $chosen['subject'] ?? null, 255);
        $subject1 = self::nullableString($chosen['subject1'] ?? null, 255);
        $subject2 = self::nullableString($chosen['subject2'] ?? null, 255);
        $branchString = self::nullableString($chosen['branchString'] ?? $chosen['branch_string'] ?? null, 500);

        $hasTopic = ($lesson !== null || $chapter !== null || $subject !== null || $grade !== null || $group !== null || $segment !== null);

        return [
            'has_topic'     => $hasTopic,
            'segment'       => $segment,
            'group'         => $group,
            'grade'         => $grade,
            'lesson'        => $lesson,
            'chapter'       => $chapter,
            'subject'       => $subject,
            'subject1'      => $subject1,
            'subject2'      => $subject2,
            'branch_string' => $branchString,
        ];
    }

    /**
     * Extract a valid difficulty integer (0..255). Preserves 0 (easy)!
     */
    public static function extractDifficulty(mixed $raw): ?int
    {
        if (!is_int($raw) && !is_float($raw) && !(is_string($raw) && is_numeric(trim($raw)))) {
            return null;
        }
        return max(0, min(255, (int) $raw));
    }

    /**
     * Pick a deterministic primary reference from Lernito's `references` array.
     * Prefers `kind === 'Exam'` entries, falling back to the first entry with `type`.
     *
     * @param array<int, mixed> $references
     * @return array{kind: ?string, type: ?string, year: ?int}
     */
    public static function extractPrimaryReference(array $references): array
    {
        $valid = [];
        foreach ($references as $item) {
            if (is_array($item) && $item !== []) {
                $valid[] = $item;
            }
        }
        if ($valid === []) {
            return ['kind' => null, 'type' => null, 'year' => null];
        }

        $chosen = null;
        foreach ($valid as $ref) {
            if (strcasecmp(trim((string) ($ref['kind'] ?? '')), 'Exam') === 0) {
                $chosen = $ref;
                break;
            }
        }
        if ($chosen === null) {
            foreach ($valid as $ref) {
                if (trim((string) ($ref['type'] ?? '')) !== '') {
                    $chosen = $ref;
                    break;
                }
            }
        }
        if ($chosen === null) {
            $chosen = $valid[0];
        }

        $year = null;
        if (isset($chosen['year']) && is_numeric($chosen['year'])) {
            $y = (int) $chosen['year'];
            if ($y >= 1300 && $y <= 1500) {
                $year = $y;
            }
        }

        return [
            'kind' => self::nullableString($chosen['kind'] ?? null, 32),
            'type' => self::nullableString($chosen['type'] ?? null, 100),
            'year' => $year,
        ];
    }

    /**
     * Extract normalized quality flags from Lernito's `flags` object.
     *
     * @return array{is_buggy: int, has_bug_report: int}
     */
    public static function extractQualityFlags(mixed $flags): array
    {
        if (!is_array($flags)) {
            return ['is_buggy' => 0, 'has_bug_report' => 0];
        }
        return [
            'is_buggy'       => !empty($flags['isBuggy']) ? 1 : 0,
            'has_bug_report' => !empty($flags['hasBugReport']) ? 1 : 0,
        ];
    }

    public static function extractNumOfExpand(mixed $raw): ?int
    {
        if (!is_int($raw) && !is_float($raw) && !(is_string($raw) && is_numeric(trim($raw)))) {
            return null;
        }
        $val = (int) $raw;
        if ($val < 0) {
            return null;
        }
        return min(4294967295, $val);
    }

    public static function extractExamScore(mixed $raw): ?float
    {
        if (!is_int($raw) && !is_float($raw) && !(is_string($raw) && is_numeric(trim($raw)))) {
            return null;
        }
        $val = (float) $raw;
        if (!is_finite($val) || $val < 0 || $val > 999.99) {
            return null;
        }
        return round($val, 2);
    }

    /**
     * Extract ONLY analytics metadata (migration 047 columns) from a raw Lernito JSON document.
     * Used by the offline backfill script so HTML sanitization / choice processing is skipped.
     *
     * @param array<string, mixed> $doc
     * @return array{
     *   question: array{
     *     difficulty: ?int,
     *     primary_ref_kind: ?string,
     *     primary_ref_type: ?string,
     *     primary_ref_year: ?int,
     *     is_buggy: int,
     *     has_bug_report: int,
     *     num_of_expand: ?int,
     *     exam_score: ?float
     *   },
     *   parts: array<int, array{
     *     part_index: int,
     *     difficulty: ?int,
     *     subject1: ?string,
     *     subject2: ?string,
     *     branch_string: ?string
     *   }>
     * }
     */
    public static function extractAnalyticsMetadata(array $doc): array
    {
        $rawSubQuestions = isset($doc['subQuestions']) && is_array($doc['subQuestions'])
            ? array_values(array_filter($doc['subQuestions'], 'is_array'))
            : [];
        $isMultipart = count($rawSubQuestions) > 0;
        $difficulty = self::extractDifficulty($doc['difficulty'] ?? null);
        $rawTopics = isset($doc['topics']) && is_array($doc['topics']) ? array_values($doc['topics']) : [];

        $parts = [];
        if ($isMultipart) {
            foreach ($rawSubQuestions as $idx => $sub) {
                $subTopics = isset($sub['topics']) && is_array($sub['topics']) ? array_values($sub['topics']) : [];
                $topic = self::extractPrimaryTopic($subTopics);
                $parts[] = [
                    'part_index'    => $idx,
                    'difficulty'    => self::extractDifficulty($sub['difficulty'] ?? null),
                    'subject1'      => $topic['subject1'],
                    'subject2'      => $topic['subject2'],
                    'branch_string' => $topic['branch_string'],
                ];
            }
            if ($difficulty === null) {
                $difficulty = self::resolveMultipartFallbackDifficulty($parts);
            }
        } else {
            $topic = self::extractPrimaryTopic($rawTopics);
            $parts[] = [
                'part_index'    => 0,
                'difficulty'    => $difficulty,
                'subject1'      => $topic['subject1'],
                'subject2'      => $topic['subject2'],
                'branch_string' => $topic['branch_string'],
            ];
        }

        $rawReferences = isset($doc['references']) && is_array($doc['references']) ? array_values($doc['references']) : [];
        $primaryRef = self::extractPrimaryReference($rawReferences);
        $qualityFlags = self::extractQualityFlags($doc['flags'] ?? null);

        return [
            'question' => [
                'difficulty'       => $difficulty,
                'primary_ref_kind' => $primaryRef['kind'],
                'primary_ref_type' => $primaryRef['type'],
                'primary_ref_year' => $primaryRef['year'],
                'is_buggy'         => $qualityFlags['is_buggy'],
                'has_bug_report'   => $qualityFlags['has_bug_report'],
                'num_of_expand'    => self::extractNumOfExpand($doc['numOfExpand'] ?? null),
                'exam_score'       => self::extractExamScore($doc['examScore'] ?? null),
            ],
            'parts' => $parts,
        ];
    }

    /**
     * Fallback parent difficulty for multipart questions lacking a parent-level difficulty.
     *
     * @param array<int, array<string, mixed>> $parts
     */
    private static function resolveMultipartFallbackDifficulty(array $parts): ?int
    {
        foreach ($parts as $part) {
            if (array_key_exists('difficulty', $part) && $part['difficulty'] !== null) {
                return (int) $part['difficulty'];
            }
        }
        return null;
    }

    public static function isDescriptiveType(?string $type): bool
    {
        return strtolower(trim((string) $type)) === self::DESCRIPTIVE_TYPE;
    }

    /**
     * Normalize subParts into a clean list of non-negative integers or null when absent.
     *
     * @return ?array<int, int>
     */
    public static function normalizeSubParts(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($raw)) {
            return null;
        }

        $result = [];
        foreach ($raw as $val) {
            if (is_int($val) || (is_string($val) && ctype_digit($val))) {
                $intVal = (int) $val;
                if ($intVal >= 0) {
                    $result[] = $intVal;
                }
            }
        }

        return $result;
    }

    public static function parseIsoToUtc(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable(trim($raw));
            return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function nullableString(mixed $raw, int $maxLength): ?string
    {
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }
        return self::truncate($trimmed, $maxLength);
    }

    private static function truncate(string $value, int $maxLength): ?string
    {
        if ($value === '') {
            return null;
        }
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }
        return substr($value, 0, $maxLength);
    }

    private static function encodeJson(mixed $data): string
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded !== false ? $encoded : '{}';
    }
}
