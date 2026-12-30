<?php

declare(strict_types=1);

namespace App\Modules\ExamBuilder;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Bot\IranDay;
use App\Modules\Curriculum\PersianTextNormalizer;
use App\Modules\Exams\QuestionAnalyticsService;
use App\Modules\Lernito\LernitoAnswerKeyStore;
use App\Modules\Lernito\LernitoClient;
use App\Modules\Lernito\LernitoClientInterface;
use App\Modules\Lernito\LernitoNodePrintClient;
use App\Modules\Lernito\QuestionHtmlSanitizer;
use App\Modules\Lernito\QuestionNormalizer;
use App\Modules\Lernito\ShelfDisplayNameHelper;
use PDO;
use Throwable;

/**
 * Exam Generator Engine backed directly by Famo's local Lernito question bank
 * (`lernito_questions` + `lernito_question_parts`).
 *
 * Key guarantees:
 * - Live facet search reads `lernito_question_parts` directly with exact pool counts.
 * - Defaults to the FULL MCQ pool (`require_answer_key = false`); missing answer keys
 *   are fetched JUST-IN-TIME *after* finalizing an exam using greedy set-cover over
 *   source `origin = 'lernito'` shelves (checking Node's disk cache first).
 * - Default shortage strategy is `warn_only`; borrowing from adjacent difficulty tiers
 *   (`relax_difficulty`) happens only when explicitly approved.
 * - Finalized exams materialize as local shelves (`origin = 'generated'`, `account = 'famo_local'`),
 *   so Lernito sync never touches them and every downstream Famo feature works immediately.
 */
final class ExamBuilderService
{
    public const LOCAL_ACCOUNT = 'famo_local';
    public const MAX_ROWS = 30;
    public const MAX_ROW_COUNT = 100;
    public const MAX_TOTAL_QUESTIONS = 200;

    private const GRADE_MAP = [
        7  => 'هفتم',
        8  => 'هشتم',
        9  => 'نهم',
        10 => 'دهم',
        11 => 'یازدهم',
        12 => 'دوازدهم',
    ];

    private const GROUP_MAP = [
        'تجربی'  => 'علوم تجربی',
        'ریاضی'  => 'ریاضی و فیزیک',
        'انسانی' => 'علوم انسانی',
    ];

    private const DIFFICULTY_ADJACENCY = [
        'easy'   => ['medium', 'hard'],
        'medium' => ['easy', 'hard'],
        'hard'   => ['medium', 'easy'],
    ];

    private ?PDO $db;
    private ?LernitoClientInterface $lernitoClient;
    private ?LernitoNodePrintClient $printClient;

    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    /** @var array<string, array<string, bool>> */
    private array $tableColsCache = [];

    public function __construct(
        ?PDO $db = null,
        ?LernitoClientInterface $lernitoClient = null,
        ?LernitoNodePrintClient $printClient = null
    ) {
        $this->db = $db;
        $this->lernitoClient = $lernitoClient;
        $this->printClient = $printClient;
    }

    private function db(): PDO
    {
        return $this->db ?? Database::getConnection();
    }

    private function isSqlite(): bool
    {
        return strtolower((string) $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }

    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }
        try {
            $db = $this->db();
            if ($this->isSqlite()) {
                $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1");
                $stmt->execute([':t' => $table]);
                $exists = $stmt->fetchColumn() !== false;
            } else {
                $stmt = $db->prepare(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1'
                );
                $stmt->execute([':t' => $table]);
                $exists = $stmt->fetchColumn() !== false;
            }
        } catch (Throwable) {
            $exists = false;
        }
        return $this->tableExistsCache[$table] = $exists;
    }

    /**
     * @return array<string, bool>
     */
    private function tableCols(string $table): array
    {
        if (isset($this->tableColsCache[$table])) {
            return $this->tableColsCache[$table];
        }
        if (!$this->tableExists($table)) {
            return $this->tableColsCache[$table] = [];
        }
        $cols = [];
        try {
            $db = $this->db();
            if ($this->isSqlite()) {
                $stmt = $db->query("PRAGMA table_info({$table})");
                foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) as $row) {
                    if (isset($row['name'])) {
                        $cols[(string) $row['name']] = true;
                    }
                }
            } else {
                $stmt = $db->prepare(
                    'SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t'
                );
                $stmt->execute([':t' => $table]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $colName) {
                    $cols[(string) $colName] = true;
                }
            }
        } catch (Throwable) {
            $cols = [];
        }
        return $this->tableColsCache[$table] = $cols;
    }

    private function hasCol(string $table, string $column): bool
    {
        return isset($this->tableCols($table)[$column]);
    }

    // --------------------------------------------------------------- 1. Facets

    /**
     * Live autocomplete directly over `lernito_question_parts` + `lernito_questions`.
     * Returns exact counts per difficulty tier, answer-key presence, and unseen-for-student count.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function listFacets(array $params = []): array
    {
        $level = strtolower(trim((string) ($params['level'] ?? 'lesson')));
        if (!in_array($level, ['lesson', 'chapter', 'subject0', 'subject1'], true)) {
            throw new ApiException('مقدار level باید lesson، chapter، subject0 یا subject1 باشد.', 422, 'VALIDATION_ERROR');
        }

        $q = trim((string) ($params['q'] ?? ''));
        $qNorm = PersianTextNormalizer::normalizeForSearch($q);
        $limit = max(1, min(100, (int) ($params['limit'] ?? 30)));
        $studentId = $this->intOrNull($params['student_id'] ?? null);
        $useStudentScope = $this->parseBool($params['use_student_scope'] ?? true);
        $excludeBugReported = $this->parseBool($params['exclude_bug_reported'] ?? true);
        $requireAnswerKey = $this->parseBool($params['require_answer_key'] ?? false);

        $scope = $this->resolveGradeGroupScope($studentId, $useStudentScope, $params);
        $seenKeys = $studentId !== null ? $this->loadStudentSeenUnitKeys($studentId) : [];

        $candidates = $this->loadBankCandidates([
            'lesson'               => $this->trimOrNull($params['lesson'] ?? null),
            'chapter'              => $this->trimOrNull($params['chapter'] ?? null),
            'subject0'             => $this->trimOrNull($params['subject0'] ?? null),
            'grade_label'          => $scope['grade_label'],
            'group_label'          => $scope['group_label'],
            'exclude_bug_reported' => $excludeBugReported,
            'require_answer_key'   => $requireAnswerKey,
        ]);

        $buckets = [];
        foreach ($candidates as $unit) {
            $rawVal = match ($level) {
                'lesson'   => $unit['lesson'],
                'chapter'  => $unit['chapter'],
                'subject0' => $unit['subject0'],
                'subject1' => $unit['subject1'],
            };
            if ($rawVal === null || trim($rawVal) === '') {
                continue;
            }
            $val = trim($rawVal);
            $norm = PersianTextNormalizer::normalizeForSearch($val);
            if ($qNorm !== '' && !str_contains($norm, $qNorm)) {
                continue;
            }
            if (!isset($buckets[$norm])) {
                $buckets[$norm] = [
                    'value'        => $val,
                    'label'        => $val,
                    'total'        => 0,
                    'easy'         => 0,
                    'medium'       => 0,
                    'hard'         => 0,
                    'unknown'      => 0,
                    'keyed_total'  => 0,
                    'unseen_total' => 0,
                    'has_children' => false,
                ];
            }
            $b =& $buckets[$norm];
            $b['total']++;
            $b[$unit['difficulty_bucket']]++;
            if ($unit['has_answer_key']) {
                $b['keyed_total']++;
            }
            if ($studentId === null || !isset($seenKeys[$unit['unit_key']])) {
                $b['unseen_total']++;
            }
            if ($level === 'lesson' && $unit['chapter'] !== null) {
                $b['has_children'] = true;
            } elseif ($level === 'chapter' && $unit['subject0'] !== null) {
                $b['has_children'] = true;
            } elseif ($level === 'subject0' && $unit['subject1'] !== null) {
                $b['has_children'] = true;
            }
            unset($b);
        }

        $items = array_values($buckets);
        usort($items, static fn (array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['label'], $b['label']));
        $totalMatched = count($items);
        $items = array_slice($items, 0, $limit);

        return [
            'level'         => $level,
            'scope'         => $scope,
            'total_matched' => $totalMatched,
            'items'         => $items,
        ];
    }

    // -------------------------------------------------------------- 2. Preview

    /**
     * Dry-run exam selection with deterministic seed, duplicate prevention,
     * difficulty breakdown, and explicit shortage / pending-key warnings.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function preview(array $payload): array
    {
        $parsed = $this->normalizeBlueprintPayload($payload);
        $studentId = $parsed['student_id'];
        $options = $parsed['options'];
        $rows = $parsed['rows'];
        $seed = (int) $options['seed'];

        $scope = $this->resolveGradeGroupScope($studentId, (bool) $options['use_student_scope'], [
            'grade' => $payload['grade'] ?? null,
            'group' => $payload['group'] ?? null,
        ]);

        $seenKeys = ($studentId !== null && $options['exclude_seen_by_student'])
            ? $this->loadStudentSeenUnitKeys($studentId)
            : [];

        $usedUnitKeys = [];
        $allSelected = [];
        $allWarnings = [];
        $rowsReport = [];
        $requestedTotal = 0;
        $borrowedTotal = 0;
        $canRelaxAny = false;

        foreach ($rows as $rowIdx => $row) {
            $requestedTotal += $row['count'];
            $rowWarnings = [];
            $strategy = $row['shortage_strategy'] ?? $options['shortage_strategy'];

            $rawPool = $this->loadBankCandidates([
                'lesson'               => $row['lesson'],
                'chapter'              => $row['chapter'],
                'subject0'             => $row['subject0'],
                'subject1'             => $row['subject1'],
                'grade_label'          => $scope['grade_label'],
                'group_label'          => $scope['group_label'],
                'exclude_bug_reported' => false, // inspect first so we can emit warnings
                'require_answer_key'   => $options['require_answer_key'],
                'ref_groups'           => $options['ref_groups'],
                'year_min'             => $options['year_min'],
            ]);

            $excludedSeen = 0;
            $excludedBug = 0;
            $pool = [];
            foreach ($rawPool as $u) {
                if (isset($usedUnitKeys[$u['unit_key']])) {
                    continue;
                }
                if ($studentId !== null && $options['exclude_seen_by_student'] && isset($seenKeys[$u['unit_key']])) {
                    $excludedSeen++;
                    continue;
                }
                if ($options['exclude_bug_reported'] && $u['has_bug_report']) {
                    $excludedBug++;
                    continue;
                }
                $pool[] = $u;
            }

            if ($excludedSeen > 0) {
                $rowWarnings[] = [
                    'code'      => 'SEEN_QUESTIONS_EXCLUDED',
                    'row_index' => $rowIdx,
                    'count'     => $excludedSeen,
                    'message'   => sprintf('%d سؤال تکراری قبلی این دانش‌آموز در ردیف «%s» کنار گذاشته شد.', $excludedSeen, $row['lesson']),
                ];
            }

            $avail = ['total' => count($pool), 'easy' => 0, 'medium' => 0, 'hard' => 0, 'unknown' => 0, 'keyed' => 0];
            $byBucket = ['easy' => [], 'medium' => [], 'hard' => [], 'unknown' => []];
            foreach ($pool as $u) {
                $avail[$u['difficulty_bucket']]++;
                if ($u['has_answer_key']) {
                    $avail['keyed']++;
                }
                $byBucket[$u['difficulty_bucket']][] = $u;
            }

            // Deterministic shuffle per bucket using seed + row index
            foreach ($byBucket as $bk => &$list) {
                $list = $this->deterministicShuffle($list, $seed + ($rowIdx * 1009) + crc32($bk));
            }
            unset($list);

            $rowSelected = [];
            $rowBorrowed = 0;
            $rowCanRelax = false;
            $diffMix = $row['difficulty_mix'];
            $hasExplicitDiff = $diffMix !== null && ($diffMix['easy'] + $diffMix['medium'] + $diffMix['hard']) > 0;

            if ($avail['total'] === 0) {
                $rowWarnings[] = [
                    'code'      => 'ZERO_AVAILABLE',
                    'row_index' => $rowIdx,
                    'requested' => $row['count'],
                    'available' => 0,
                    'message'   => sprintf('هیچ سؤالی در بانک برای «%s» با فیلترهای انتخاب‌شده پیدا نشد.', $this->rowDisplayLabel($row)),
                ];
            } elseif ($hasExplicitDiff) {
                $shortfalls = [];
                foreach (['easy', 'medium', 'hard'] as $tier) {
                    $want = (int) ($diffMix[$tier] ?? 0);
                    if ($want <= 0) {
                        continue;
                    }
                    $take = min($want, count($byBucket[$tier]));
                    for ($i = 0; $i < $take; $i++) {
                        $picked = array_shift($byBucket[$tier]);
                        $picked['row_index'] = $rowIdx;
                        $picked['requested_tier'] = $tier;
                        $picked['borrowed_from'] = null;
                        $rowSelected[] = $picked;
                    }
                    if ($take < $want) {
                        $shortfalls[$tier] = $want - $take;
                        $rowWarnings[] = [
                            'code'      => 'ROW_SHORTAGE_DIFFICULTY',
                            'row_index' => $rowIdx,
                            'tier'      => $tier,
                            'requested' => $want,
                            'available' => $take,
                            'shortage'  => $want - $take,
                            'message'   => sprintf(
                                'کمبود در «%s» سطح %s: درخواست %d، موجود %d (%d سؤال کمبود).',
                                $this->rowDisplayLabel($row),
                                QuestionAnalyticsService::DIFFICULTY_LABELS[$tier],
                                $want,
                                $take,
                                $want - $take
                            ),
                        ];
                    }
                }

                // Any remainder between count and sum(easy+medium+hard) fills from remaining pool
                $remainder = $row['count'] - (int) ($diffMix['easy'] + $diffMix['medium'] + $diffMix['hard']);
                if ($shortfalls !== []) {
                    if ($strategy === 'relax_difficulty') {
                        foreach ($shortfalls as $missingTier => $need) {
                            $adjOrder = array_merge(self::DIFFICULTY_ADJACENCY[$missingTier] ?? [], ['unknown']);
                            foreach ($adjOrder as $adjTier) {
                                while ($need > 0 && $byBucket[$adjTier] !== []) {
                                    $picked = array_shift($byBucket[$adjTier]);
                                    $picked['row_index'] = $rowIdx;
                                    $picked['requested_tier'] = $missingTier;
                                    $picked['borrowed_from'] = $adjTier;
                                    $rowSelected[] = $picked;
                                    $need--;
                                    $rowBorrowed++;
                                    $borrowedTotal++;
                                    $rowWarnings[] = [
                                        'code'          => 'RELAXED_DIFFICULTY_USED',
                                        'row_index'     => $rowIdx,
                                        'missing_tier'  => $missingTier,
                                        'borrowed_tier' => $adjTier,
                                        'question_id'   => $picked['question_lernito_id'],
                                        'message'       => sprintf(
                                            'در «%s» یک سؤال %s به‌جای سطح %s جایگزین شد.',
                                            $this->rowDisplayLabel($row),
                                            QuestionAnalyticsService::DIFFICULTY_LABELS[$adjTier],
                                            QuestionAnalyticsService::DIFFICULTY_LABELS[$missingTier]
                                        ),
                                    ];
                                }
                            }
                        }
                    } else {
                        // Flag that borrowing from adjacent tiers IS possible if admin approves!
                        $leftoverCount = count($byBucket['easy']) + count($byBucket['medium']) + count($byBucket['hard']) + count($byBucket['unknown']);
                        if ($leftoverCount > 0) {
                            $rowCanRelax = true;
                            $canRelaxAny = true;
                        }
                    }
                }

                if ($remainder > 0) {
                    $leftover = array_merge($byBucket['medium'], $byBucket['easy'], $byBucket['hard'], $byBucket['unknown']);
                    $leftover = $this->deterministicShuffle($leftover, $seed + ($rowIdx * 3571));
                    $takeRem = min($remainder, count($leftover));
                    for ($i = 0; $i < $takeRem; $i++) {
                        $picked = $leftover[$i];
                        $picked['row_index'] = $rowIdx;
                        $picked['requested_tier'] = null;
                        $picked['borrowed_from'] = null;
                        $rowSelected[] = $picked;
                    }
                }
            } else {
                $shuffledAll = $this->deterministicShuffle($pool, $seed + ($rowIdx * 1009));
                $take = min($row['count'], count($shuffledAll));
                for ($i = 0; $i < $take; $i++) {
                    $picked = $shuffledAll[$i];
                    $picked['row_index'] = $rowIdx;
                    $picked['requested_tier'] = null;
                    $picked['borrowed_from'] = null;
                    $rowSelected[] = $picked;
                }
            }

            if (count($rowSelected) < $row['count'] && $avail['total'] > 0) {
                $rowWarnings[] = [
                    'code'      => 'ROW_SHORTAGE_TOTAL',
                    'row_index' => $rowIdx,
                    'requested' => $row['count'],
                    'selected'  => count($rowSelected),
                    'shortage'  => $row['count'] - count($rowSelected),
                    'message'   => sprintf(
                        'کمبود کل در «%s»: درخواست %d، انتخاب‌شده %d (%d سؤال کمبود).',
                        $this->rowDisplayLabel($row),
                        $row['count'],
                        count($rowSelected),
                        $row['count'] - count($rowSelected)
                    ),
                ];
            }

            $selectedDiffCounts = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'unknown' => 0];
            $bugIncluded = 0;
            foreach ($rowSelected as $sel) {
                $usedUnitKeys[$sel['unit_key']] = true;
                $selectedDiffCounts[$sel['difficulty_bucket']]++;
                if ($sel['has_bug_report']) {
                    $bugIncluded++;
                }
                $allSelected[] = $sel;
            }
            if ($bugIncluded > 0) {
                $rowWarnings[] = [
                    'code'      => 'BUG_REPORTED_INCLUDED',
                    'row_index' => $rowIdx,
                    'count'     => $bugIncluded,
                    'message'   => sprintf('%d سؤال دارای گزارش خطای لرنیتو در «%s» انتخاب شده است.', $bugIncluded, $this->rowDisplayLabel($row)),
                ];
            }

            foreach ($rowWarnings as $w) {
                $allWarnings[] = $w;
            }

            $rowsReport[] = [
                'row_index'        => $rowIdx,
                'lesson'           => $row['lesson'],
                'chapter'          => $row['chapter'],
                'subject0'         => $row['subject0'],
                'subject1'         => $row['subject1'],
                'requested_count'  => $row['count'],
                'selected_count'   => count($rowSelected),
                'shortage_count'   => max(0, $row['count'] - count($rowSelected)),
                'borrowed_count'   => $rowBorrowed,
                'available'        => $avail,
                'selected_mix'     => $selectedDiffCounts,
                'warnings'         => $rowWarnings,
                'can_relax'        => $rowCanRelax,
                'excluded_seen'    => $excludedSeen,
                'excluded_bug'     => $excludedBug,
            ];
        }

        $diffMixTotal = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'unknown' => 0];
        $diffSum = 0;
        $diffN = 0;
        $keysCached = 0;
        $keysPending = 0;
        $orderedUnits = [];

        foreach ($allSelected as $idx => $u) {
            $diffMixTotal[$u['difficulty_bucket']]++;
            if ($u['difficulty'] !== null) {
                $diffSum += (int) $u['difficulty'];
                $diffN++;
            }
            if ($u['has_answer_key']) {
                $keysCached++;
            } else {
                $keysPending++;
            }
            $orderedUnits[] = [
                'position'            => $idx + 1,
                'row_index'           => (int) $u['row_index'],
                'question_lernito_id' => $u['question_lernito_id'],
                'sub_part_index'      => $u['sub_part_index'],
                'unit_key'            => $u['unit_key'],
                'is_multipart'        => $u['is_multipart'],
                'lesson'              => $u['lesson'],
                'chapter'             => $u['chapter'],
                'subject0'            => $u['subject0'],
                'subject1'            => $u['subject1'],
                'difficulty'          => $u['difficulty'],
                'difficulty_bucket'   => $u['difficulty_bucket'],
                'requested_tier'      => $u['requested_tier'],
                'borrowed_from'       => $u['borrowed_from'],
                'primary_ref_type'    => $u['primary_ref_type'],
                'primary_ref_year'    => $u['primary_ref_year'],
                'ref_group'           => $u['ref_group'],
                'has_bug_report'      => $u['has_bug_report'],
                'has_answer_key'      => $u['has_answer_key'],
                'snippet'             => $u['snippet'],
            ];
        }

        if ($keysPending > 0) {
            $allWarnings[] = [
                'code'    => 'KEYS_PENDING_FETCH',
                'cached'  => $keysCached,
                'pending' => $keysPending,
                'message' => sprintf(
                    '%d سؤال کلید پاسخ ذخیره‌شده دارند و %d سؤال پس از نهایی‌سازی آزمون به‌صورت خودکار از لرنیتو دریافت می‌شوند.',
                    $keysCached,
                    $keysPending
                ),
            ];
        }

        $diffIndex = $diffN > 0 ? round($diffSum / $diffN, 2) : null;
        $selectedTotal = count($orderedUnits);

        return [
            'title'          => $parsed['title'],
            'student_id'     => $studentId,
            'exam_date'      => $parsed['exam_date'],
            'scope'          => $scope,
            'options'        => $options,
            'rows_report'    => $rowsReport,
            'selected_units' => $orderedUnits,
            'warnings'       => $allWarnings,
            'summary'        => [
                'requested_total'          => $requestedTotal,
                'selected_total'           => $selectedTotal,
                'shortage_total'           => max(0, $requestedTotal - $selectedTotal),
                'borrowed_total'           => $borrowedTotal,
                'keys_cached_count'        => $keysCached,
                'keys_pending_fetch_count' => $keysPending,
                'difficulty_index'         => $diffIndex,
                'difficulty_label'         => QuestionAnalyticsService::difficultyIndexLabel($diffIndex),
                'difficulty_mix'           => $diffMixTotal,
                'has_warnings'             => $allWarnings !== [],
                'can_relax_difficulty'     => $canRelaxAny,
                'seed'                     => $seed,
            ],
        ];
    }

    // --------------------------------------------------- 3. CRUD & Finalization

    /**
     * Save a generated exam draft and optionally finalize immediately in one call.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createExam(array $payload, ?int $actorUserId = null, string $createdVia = 'panel', bool $finalizeNow = false): array
    {
        if (!in_array($createdVia, ['panel', 'mcp'], true)) {
            $createdVia = 'panel';
        }

        $preview = $this->preview($payload);
        if ($preview['summary']['selected_total'] === 0) {
            throw new ApiException(
                'با فیلترهای انتخاب‌شده هیچ سؤالی پیدا نشد و امکان ساخت آزمون وجود ندارد.',
                422,
                'EXAM_BUILDER_EMPTY'
            );
        }

        $db = $this->db();
        $now = IranDay::nowUtc();
        $title = $preview['title'] !== ''
            ? $preview['title']
            : ('آزمون ساخته‌شده ' . IranDay::jalali($preview['exam_date']));

        $stmt = $db->prepare(
            "INSERT INTO generated_exams
                (title, student_id, exam_date, created_via, created_by_user_id, status,
                 blueprint_json, selection_options_json, selected_units_json, warnings_json,
                 requested_count, actual_count, difficulty_index, created_at, updated_at)
             VALUES
                (:title, :student_id, :exam_date, :created_via, :created_by_user_id, 'draft',
                 :blueprint_json, :selection_options_json, :selected_units_json, :warnings_json,
                 :requested_count, :actual_count, :difficulty_index, :created_at, :updated_at)"
        );
        $stmt->execute([
            ':title'                  => mb_substr($title, 0, 180, 'UTF-8'),
            ':student_id'             => $preview['student_id'],
            ':exam_date'              => $preview['exam_date'],
            ':created_via'            => $createdVia,
            ':created_by_user_id'     => $actorUserId,
            ':blueprint_json'         => $this->encodeJson($payload['rows'] ?? []),
            ':selection_options_json' => $this->encodeJson($preview['options']),
            ':selected_units_json'    => $this->encodeJson($preview['selected_units']),
            ':warnings_json'          => $this->encodeJson($preview['warnings']),
            ':requested_count'        => (int) $preview['summary']['requested_total'],
            ':actual_count'           => (int) $preview['summary']['selected_total'],
            ':difficulty_index'       => $preview['summary']['difficulty_index'],
            ':created_at'             => $now,
            ':updated_at'             => $now,
        ]);
        $examId = (int) $db->lastInsertId();

        if ($finalizeNow) {
            return $this->finalize($examId, [
                'assign_to_student'   => $this->parseBool($payload['assign_to_student'] ?? ($preview['student_id'] !== null)),
                'create_exam_session' => $this->parseBool($payload['create_exam_session'] ?? false),
                'create_online_exam'  => $this->parseBool($payload['create_online_exam'] ?? false),
                'online_exam_mode'    => (string) ($payload['online_exam_mode'] ?? 'both'),
                'duration_minutes'    => $this->intOrNull($payload['duration_minutes'] ?? null),
                'fetch_missing_keys'  => $this->parseBool($preview['options']['fetch_missing_keys_on_finalize'] ?? true),
            ], $actorUserId);
        }

        return $this->getExam($examId);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listExams(array $filters = []): array
    {
        if (!$this->tableExists('generated_exams')) {
            return [];
        }
        $where = ["ge.status <> 'archived'"];
        $bind = [];
        if (!empty($filters['status']) && in_array($filters['status'], ['draft', 'finalized', 'archived'], true)) {
            $where = ['ge.status = :status'];
            $bind[':status'] = $filters['status'];
        }
        if ($this->intOrNull($filters['student_id'] ?? null) !== null) {
            $where[] = 'ge.student_id = :student_id';
            $bind[':student_id'] = (int) $filters['student_id'];
        }
        $hasStudents = $this->tableExists('students');
        $studentJoin = $hasStudents ? 'LEFT JOIN students s ON s.id = ge.student_id' : '';
        $studentCol = $hasStudents ? 's.name AS student_name' : 'NULL AS student_name';
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));

        $stmt = $this->db()->prepare(
            "SELECT ge.id, ge.title, ge.student_id, {$studentCol}, ge.exam_date,
                    ge.created_via, ge.status, ge.shelf_id, ge.exam_session_id, ge.online_exam_id,
                    ge.requested_count, ge.actual_count, ge.difficulty_index,
                    ge.warnings_json, ge.answer_sync_json, ge.created_at, ge.updated_at
               FROM generated_exams ge
               {$studentJoin}
              WHERE " . implode(' AND ', $where) . "
              ORDER BY ge.id DESC
              LIMIT {$limit}"
        );
        $stmt->execute($bind);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $warnings = $this->decodeJsonArray($r['warnings_json'] ?? null);
            $out[] = [
                'id'               => (int) $r['id'],
                'title'            => (string) $r['title'],
                'student_id'       => $r['student_id'] !== null ? (int) $r['student_id'] : null,
                'student_name'     => $r['student_name'] !== null ? (string) $r['student_name'] : null,
                'exam_date'        => (string) $r['exam_date'],
                'exam_date_jalali' => IranDay::jalali((string) $r['exam_date']),
                'created_via'      => (string) $r['created_via'],
                'status'           => (string) $r['status'],
                'shelf_id'         => $r['shelf_id'] !== null ? (int) $r['shelf_id'] : null,
                'exam_session_id'  => $r['exam_session_id'] !== null ? (int) $r['exam_session_id'] : null,
                'online_exam_id'   => $r['online_exam_id'] !== null ? (int) $r['online_exam_id'] : null,
                'requested_count'  => (int) $r['requested_count'],
                'actual_count'     => (int) $r['actual_count'],
                'difficulty_index' => $r['difficulty_index'] !== null ? (float) $r['difficulty_index'] : null,
                'difficulty_label' => QuestionAnalyticsService::difficultyIndexLabel($r['difficulty_index'] !== null ? (float) $r['difficulty_index'] : null),
                'warnings_count'   => count($warnings),
                'answer_sync'      => $this->decodeJsonArrayOrNull($r['answer_sync_json'] ?? null),
                'created_at'       => (string) $r['created_at'],
            ];
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExam(int $examId): array
    {
        $row = $this->requireExamRow($examId);
        $studentName = null;
        if ($row['student_id'] !== null && $this->tableExists('students')) {
            $sStmt = $this->db()->prepare('SELECT name FROM students WHERE id = :id LIMIT 1');
            $sStmt->execute([':id' => (int) $row['student_id']]);
            $sn = $sStmt->fetchColumn();
            $studentName = $sn !== false ? (string) $sn : null;
        }
        $diffIdx = $row['difficulty_index'] !== null ? (float) $row['difficulty_index'] : null;

        return [
            'id'               => (int) $row['id'],
            'title'            => (string) $row['title'],
            'student_id'       => $row['student_id'] !== null ? (int) $row['student_id'] : null,
            'student_name'     => $studentName,
            'exam_date'        => (string) $row['exam_date'],
            'exam_date_jalali' => IranDay::jalali((string) $row['exam_date']),
            'created_via'      => (string) $row['created_via'],
            'status'           => (string) $row['status'],
            'shelf_id'         => $row['shelf_id'] !== null ? (int) $row['shelf_id'] : null,
            'exam_session_id'  => $row['exam_session_id'] !== null ? (int) $row['exam_session_id'] : null,
            'online_exam_id'   => $row['online_exam_id'] !== null ? (int) $row['online_exam_id'] : null,
            'blueprint'        => $this->decodeJsonArray($row['blueprint_json'] ?? null),
            'options'          => $this->decodeJsonArray($row['selection_options_json'] ?? null),
            'selected_units'   => $this->enrichUnitsWithQuestions($this->decodeJsonArray($row['selected_units_json'] ?? null)),
            'warnings'         => $this->decodeJsonArray($row['warnings_json'] ?? null),
            'answer_sync'      => $this->decodeJsonArrayOrNull($row['answer_sync_json'] ?? null),
            'requested_count'  => (int) $row['requested_count'],
            'actual_count'     => (int) $row['actual_count'],
            'difficulty_index' => $diffIdx,
            'difficulty_label' => QuestionAnalyticsService::difficultyIndexLabel($diffIdx),
            'created_at'       => (string) $row['created_at'],
            'updated_at'       => (string) $row['updated_at'],
        ];
    }

    /**
     * Swap one unit inside a draft exam with another unused matching question.
     *
     * @return array<string, mixed>
     */
    public function replaceQuestion(int $examId, int $position, ?string $preferredDifficulty = null): array
    {
        $row = $this->requireExamRow($examId);
        if ((string) $row['status'] !== 'draft') {
            throw new ApiException('فقط در پیش‌نویس می‌توان سؤال را جایگزین کرد.', 422, 'EXAM_NOT_DRAFT');
        }

        $units = $this->decodeJsonArray($row['selected_units_json'] ?? null);
        $targetIdx = null;
        $usedKeys = [];
        foreach ($units as $idx => $u) {
            $usedKeys[(string) ($u['unit_key'] ?? '')] = true;
            if ((int) ($u['position'] ?? 0) === $position) {
                $targetIdx = $idx;
            }
        }
        if ($targetIdx === null) {
            throw new ApiException('شماره سؤال موردنظر در آزمون یافت نشد.', 404, 'NOT_FOUND');
        }

        $oldUnit = $units[$targetIdx];
        $blueprint = $this->decodeJsonArray($row['blueprint_json'] ?? null);
        $options = $this->decodeJsonArray($row['selection_options_json'] ?? null);
        $rowIdx = (int) ($oldUnit['row_index'] ?? 0);
        $rowSpec = $blueprint[$rowIdx] ?? ['lesson' => $oldUnit['lesson'] ?? null];

        $scope = $this->resolveGradeGroupScope(
            $row['student_id'] !== null ? (int) $row['student_id'] : null,
            (bool) ($options['use_student_scope'] ?? true),
            []
        );
        $pool = $this->loadBankCandidates([
            'lesson'               => $rowSpec['lesson'] ?? null,
            'chapter'              => $rowSpec['chapter'] ?? null,
            'subject0'             => $rowSpec['subject0'] ?? null,
            'subject1'             => $rowSpec['subject1'] ?? null,
            'grade_label'          => $scope['grade_label'],
            'group_label'          => $scope['group_label'],
            'exclude_bug_reported' => (bool) ($options['exclude_bug_reported'] ?? true),
            'require_answer_key'   => (bool) ($options['require_answer_key'] ?? false),
            'ref_groups'           => $options['ref_groups'] ?? [],
            'year_min'             => $options['year_min'] ?? null,
        ]);

        $seenKeys = ($row['student_id'] !== null && !empty($options['exclude_seen_by_student']))
            ? $this->loadStudentSeenUnitKeys((int) $row['student_id'])
            : [];

        $targetTier = $preferredDifficulty ?: (string) ($oldUnit['difficulty_bucket'] ?? '');
        $candidates = array_values(array_filter(
            $pool,
            static fn (array $u): bool => !isset($usedKeys[$u['unit_key']]) && !isset($seenKeys[$u['unit_key']])
        ));
        if ($candidates === []) {
            throw new ApiException('سؤال جایگزین دیگری در این مبحث موجود نیست.', 422, 'NO_REPLACEMENT_AVAILABLE');
        }

        $preferred = array_values(array_filter(
            $candidates,
            static fn (array $u): bool => $targetTier !== '' && $u['difficulty_bucket'] === $targetTier
        ));
        $chosenPool = $preferred !== [] ? $preferred : $candidates;
        $chosen = $chosenPool[random_int(0, count($chosenPool) - 1)];

        $units[$targetIdx] = [
            'position'            => $position,
            'row_index'           => $rowIdx,
            'question_lernito_id' => $chosen['question_lernito_id'],
            'sub_part_index'      => $chosen['sub_part_index'],
            'unit_key'            => $chosen['unit_key'],
            'is_multipart'        => $chosen['is_multipart'],
            'lesson'              => $chosen['lesson'],
            'chapter'             => $chosen['chapter'],
            'subject0'            => $chosen['subject0'],
            'subject1'            => $chosen['subject1'],
            'difficulty'          => $chosen['difficulty'],
            'difficulty_bucket'   => $chosen['difficulty_bucket'],
            'requested_tier'      => $oldUnit['requested_tier'] ?? null,
            'borrowed_from'       => ($preferred === [] && $targetTier !== '') ? $chosen['difficulty_bucket'] : null,
            'primary_ref_type'    => $chosen['primary_ref_type'],
            'primary_ref_year'    => $chosen['primary_ref_year'],
            'ref_group'           => $chosen['ref_group'],
            'has_bug_report'      => $chosen['has_bug_report'],
            'has_answer_key'      => $chosen['has_answer_key'],
            'snippet'             => $chosen['snippet'],
        ];

        $diffSum = 0;
        $diffN = 0;
        foreach ($units as $u) {
            if (($u['difficulty'] ?? null) !== null) {
                $diffSum += (int) $u['difficulty'];
                $diffN++;
            }
        }
        $diffIndex = $diffN > 0 ? round($diffSum / $diffN, 2) : null;

        $this->db()->prepare(
            'UPDATE generated_exams SET selected_units_json = :units, difficulty_index = :diff, updated_at = :now WHERE id = :id'
        )->execute([
            ':units' => $this->encodeJson($units),
            ':diff'  => $diffIndex,
            ':now'   => IranDay::nowUtc(),
            ':id'    => $examId,
        ]);

        return $this->getExam($examId);
    }

    /**
     * Finalize a draft into a local `lernito_shelves` row (`origin='generated'`,
     * `account='famo_local'`), optionally assign/create session/online exam, and
     * *AFTER* committing, lazily fetch missing answer keys via greedy set-cover.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function finalize(int $examId, array $options = [], ?int $actorUserId = null): array
    {
        $row = $this->requireExamRow($examId);
        if ((string) $row['status'] === 'finalized') {
            return $this->getExam($examId);
        }
        if ((string) $row['status'] === 'archived') {
            throw new ApiException('آزمون آرشیو شده قابل نهایی‌سازی نیست.', 422, 'EXAM_ARCHIVED');
        }

        $units = $this->decodeJsonArray($row['selected_units_json'] ?? null);
        if ($units === []) {
            throw new ApiException('آزمون فاقد سؤال انتخاب‌شده است.', 422, 'EXAM_BUILDER_EMPTY');
        }

        $studentId = $row['student_id'] !== null ? (int) $row['student_id'] : null;
        $examDate = (string) $row['exam_date'];
        $title = (string) $row['title'];
        $assignToStudent = $this->parseBool($options['assign_to_student'] ?? ($studentId !== null));
        $createSession = $this->parseBool($options['create_exam_session'] ?? false);
        $createOnlineExam = $this->parseBool($options['create_online_exam'] ?? false);
        $fetchMissingKeys = $this->parseBool($options['fetch_missing_keys'] ?? true);

        $shelfRecords = $this->buildShelfRecordsFromUnits($units);
        $recordsHash = QuestionNormalizer::computeRecordsHash($shelfRecords);
        $generatedLernitoId = 'famo_gen_' . bin2hex(random_bytes(8));
        $now = IranDay::nowUtc();

        $db = $this->db();
        $db->beginTransaction();
        try {
            $hasDisplayName = $this->hasCol('lernito_shelves', 'display_name');
            $hasOrigin = $this->hasCol('lernito_shelves', 'origin');
            $displayName = $title;
            if ($studentId !== null && $this->tableExists('students')) {
                $sStmt = $db->prepare('SELECT name FROM students WHERE id = :id LIMIT 1');
                $sStmt->execute([':id' => $studentId]);
                $stName = $sStmt->fetchColumn();
                if (is_string($stName) && trim($stName) !== '') {
                    $displayName = ShelfDisplayNameHelper::formatForAssignment($stName, $examDate) ?: $title;
                }
            }

            if ($hasOrigin && $hasDisplayName) {
                $insShelf = $db->prepare(
                    "INSERT INTO lernito_shelves
                        (lernito_id, account, origin, name, display_name, record_count, records_hash,
                         is_active, lernito_created_at, last_synced_at, created_at, updated_at)
                     VALUES
                        (:lernito_id, :account, 'generated', :name, :display_name, :record_count, :records_hash,
                         1, :lernito_created_at, :last_synced_at, :created_at, :updated_at)"
                );
                $insShelf->execute([
                    ':lernito_id'         => $generatedLernitoId,
                    ':account'            => self::LOCAL_ACCOUNT,
                    ':name'               => mb_substr($title, 0, 255, 'UTF-8'),
                    ':display_name'       => mb_substr($displayName, 0, 255, 'UTF-8'),
                    ':record_count'       => count($shelfRecords),
                    ':records_hash'       => $recordsHash,
                    ':lernito_created_at' => $now,
                    ':last_synced_at'     => $now,
                    ':created_at'         => $now,
                    ':updated_at'         => $now,
                ]);
            } elseif ($hasOrigin) {
                $insShelf = $db->prepare(
                    "INSERT INTO lernito_shelves
                        (lernito_id, account, origin, name, record_count, records_hash,
                         is_active, lernito_created_at, last_synced_at, created_at, updated_at)
                     VALUES
                        (:lernito_id, :account, 'generated', :name, :record_count, :records_hash,
                         1, :lernito_created_at, :last_synced_at, :created_at, :updated_at)"
                );
                $insShelf->execute([
                    ':lernito_id'         => $generatedLernitoId,
                    ':account'            => self::LOCAL_ACCOUNT,
                    ':name'               => mb_substr($title, 0, 255, 'UTF-8'),
                    ':record_count'       => count($shelfRecords),
                    ':records_hash'       => $recordsHash,
                    ':lernito_created_at' => $now,
                    ':last_synced_at'     => $now,
                    ':created_at'         => $now,
                    ':updated_at'         => $now,
                ]);
            } else {
                $insShelf = $db->prepare(
                    'INSERT INTO lernito_shelves
                        (lernito_id, account, name, record_count, records_hash,
                         is_active, lernito_created_at, last_synced_at, created_at, updated_at)
                     VALUES
                        (:lernito_id, :account, :name, :record_count, :records_hash,
                         1, :lernito_created_at, :last_synced_at, :created_at, :updated_at)'
                );
                $insShelf->execute([
                    ':lernito_id'         => $generatedLernitoId,
                    ':account'            => self::LOCAL_ACCOUNT,
                    ':name'               => mb_substr($title, 0, 255, 'UTF-8'),
                    ':record_count'       => count($shelfRecords),
                    ':records_hash'       => $recordsHash,
                    ':lernito_created_at' => $now,
                    ':last_synced_at'     => $now,
                    ':created_at'         => $now,
                    ':updated_at'         => $now,
                ]);
            }
            $shelfId = (int) $db->lastInsertId();

            $insRec = $db->prepare(
                'INSERT INTO lernito_shelf_questions
                    (shelf_id, question_lernito_id, position, doc_type, sub_parts_json, created_at, updated_at)
                 VALUES
                    (:shelf_id, :qid, :pos, :doc_type, :sub_parts, :created_at, :updated_at)'
            );
            foreach ($shelfRecords as $rec) {
                $insRec->execute([
                    ':shelf_id'   => $shelfId,
                    ':qid'        => $rec['question_lernito_id'],
                    ':pos'        => (int) $rec['position'],
                    ':doc_type'   => $rec['doc_type'],
                    ':sub_parts'  => $rec['sub_parts'] !== null ? $this->encodeJson($rec['sub_parts']) : null,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            }

            if ($this->tableExists('lernito_shelf_content')) {
                $hasFetchedAt = $this->hasCol('lernito_shelf_content', 'fetched_at');
                $hasEffCount = $this->hasCol('lernito_shelf_content', 'effective_question_count');
                $unitCount = count($units);
                $cols = ['shelf_id', 'records_hash', 'questions_ready_at', 'question_count', 'missing_question_count', 'created_at', 'updated_at'];
                $vals = [':sid', ':hash', ':questions_ready_at', ':qcnt', '0', ':created_at', ':updated_at'];
                $exec = [
                    ':sid'                => $shelfId,
                    ':hash'               => $recordsHash,
                    ':questions_ready_at' => $now,
                    ':qcnt'               => $unitCount,
                    ':created_at'         => $now,
                    ':updated_at'         => $now,
                ];
                if ($hasFetchedAt) {
                    $cols[] = 'fetched_at';
                    $vals[] = ':fetched_at';
                    $exec[':fetched_at'] = $now;
                }
                if ($hasEffCount) {
                    $cols[] = 'effective_question_count';
                    $vals[] = ':eff_qcnt';
                    $exec[':eff_qcnt'] = $unitCount;
                }
                $db->prepare(
                    'INSERT INTO lernito_shelf_content (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')'
                )->execute($exec);
            }

            // Optional student assignment
            if ($assignToStudent && $studentId !== null && $this->tableExists('student_shelves')) {
                $ignoreSql = $this->isSqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
                $db->prepare(
                    "{$ignoreSql} INTO student_shelves (student_id, shelf_id, assigned_by_user_id, assigned_at, created_at, updated_at)
                     VALUES (:sid, :shelf_id, :actor, :assigned_at, :created_at, :updated_at)"
                )->execute([
                    ':sid'         => $studentId,
                    ':shelf_id'    => $shelfId,
                    ':actor'       => $actorUserId,
                    ':assigned_at' => $now,
                    ':created_at'  => $now,
                    ':updated_at'  => $now,
                ]);
            }

            // Optional exam_session snapshot
            $examSessionId = null;
            if ($createSession && $studentId !== null && $this->tableExists('exam_sessions')) {
                $db->prepare(
                    'INSERT INTO exam_sessions
                        (student_id, shelf_id, exam_date, shelf_name_snapshot, shelf_account_snapshot,
                         total_questions, skipped_descriptive, missing_question_count, is_incomplete,
                         has_unclassified_topics, created_by_user_id, created_at, updated_at)
                     VALUES
                        (:sid, :shelf_id, :exam_date, :name, :acc, :total, 0, 0, 0, 0, :actor, :created_at, :updated_at)'
                )->execute([
                    ':sid'        => $studentId,
                    ':shelf_id'   => $shelfId,
                    ':exam_date'  => $examDate,
                    ':name'       => mb_substr($displayName, 0, 255, 'UTF-8'),
                    ':acc'        => self::LOCAL_ACCOUNT,
                    ':total'      => count($units),
                    ':actor'      => $actorUserId,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
                $examSessionId = (int) $db->lastInsertId();

                if ($this->tableExists('exam_session_questions')) {
                    $insSq = $db->prepare(
                        'INSERT INTO exam_session_questions
                            (exam_session_id, position, question_lernito_id, doc_type, sub_parts_json, created_at)
                         VALUES (:esid, :pos, :qid, :doc_type, :sub_parts, :now)'
                    );
                    foreach ($shelfRecords as $rec) {
                        $insSq->execute([
                            ':esid'      => $examSessionId,
                            ':pos'       => (int) $rec['position'],
                            ':qid'       => $rec['question_lernito_id'],
                            ':doc_type'  => $rec['doc_type'],
                            ':sub_parts' => $rec['sub_parts'] !== null ? $this->encodeJson($rec['sub_parts']) : null,
                            ':now'       => $now,
                        ]);
                    }
                }
            }

            // Optional online exam creation
            $onlineExamId = null;
            if ($createOnlineExam && $this->tableExists('online_exams')) {
                $mode = in_array((string) ($options['online_exam_mode'] ?? 'both'), ['interactive', 'answer_sheet', 'both'], true)
                    ? (string) ($options['online_exam_mode'] ?? 'both')
                    : 'both';
                $db->prepare(
                    "INSERT INTO online_exams
                        (title, exam_date, source_type, allowed_mode, shelf_id, question_count, choice_count,
                         duration_minutes, answers_released, created_by, created_at, updated_at)
                     VALUES
                        (:title, :exam_date, 'lernito_shelf', :mode, :shelf_id, :qcnt, 4,
                         :duration, 0, :actor, :created_at, :updated_at)"
                )->execute([
                    ':title'      => mb_substr($title, 0, 180, 'UTF-8'),
                    ':exam_date'  => $examDate,
                    ':mode'       => $mode,
                    ':shelf_id'   => $shelfId,
                    ':qcnt'       => count($units),
                    ':duration'   => $this->intOrNull($options['duration_minutes'] ?? null),
                    ':actor'      => $actorUserId,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
                $onlineExamId = (int) $db->lastInsertId();

                if ($studentId !== null && $this->tableExists('online_exam_assignments')) {
                    $db->prepare(
                        "INSERT INTO online_exam_assignments
                            (online_exam_id, student_id, status, exam_session_id, created_at, updated_at)
                         VALUES (:oeid, :sid, 'assigned', :esid, :created_at, :updated_at)"
                    )->execute([
                        ':oeid'       => $onlineExamId,
                        ':sid'        => $studentId,
                        ':esid'       => $examSessionId,
                        ':created_at' => $now,
                        ':updated_at' => $now,
                    ]);
                }
            }

            $db->prepare(
                "UPDATE generated_exams
                    SET status = 'finalized',
                        shelf_id = :shelf_id,
                        exam_session_id = :esid,
                        online_exam_id = :oeid,
                        updated_at = :now
                  WHERE id = :id"
            )->execute([
                ':shelf_id' => $shelfId,
                ':esid'     => $examSessionId,
                ':oeid'     => $onlineExamId,
                ':now'      => $now,
                ':id'       => $examId,
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        // Just-in-time answer key fetch *AFTER* exam creation/commit!
        if ($fetchMissingKeys) {
            $this->syncMissingAnswerKeysForExam($examId);
        }

        return $this->getExam($examId);
    }

    /**
     * Archive a draft exam (keeps finalized exams intact).
     *
     * @return array{archived: bool, id: int}
     */
    public function archiveExam(int $examId): array
    {
        $row = $this->requireExamRow($examId);
        if ((string) $row['status'] === 'finalized') {
            throw new ApiException('آزمون نهایی‌شده قابل حذف نیست.', 422, 'EXAM_ALREADY_FINALIZED');
        }
        $this->db()->prepare("UPDATE generated_exams SET status = 'archived', updated_at = :now WHERE id = :id")
            ->execute([':now' => IranDay::nowUtc(), ':id' => $examId]);
        return ['archived' => true, 'id' => $examId];
    }

    // ----------------------------------------- 4. Lazy Post-Creation Key Sync

    /**
     * Fetch answer keys ONLY for selected questions of this exam that still have
     * `answer_synced_at IS NULL`, using greedy set-cover over `origin = 'lernito'`
     * source shelves to minimize upstream Lernito requests.
     *
     * Never throws on upstream failure — records partial state and warnings instead.
     *
     * @return array<string, mixed>
     */
    public function syncMissingAnswerKeysForExam(int $examId): array
    {
        $row = $this->requireExamRow($examId);
        $units = $this->decodeJsonArray($row['selected_units_json'] ?? null);
        $questionIds = array_values(array_unique(array_filter(array_map(
            static fn (array $u): string => trim((string) ($u['question_lernito_id'] ?? '')),
            $units
        ), static fn (string $v): bool => $v !== '')));

        if ($questionIds === []) {
            return ['keys_already_cached' => 0, 'keys_fetched_now' => 0, 'shelves_fetched_count' => 0, 'keys_still_missing' => 0, 'errors' => []];
        }

        $db = $this->db();
        $ph = implode(',', array_fill(0, count($questionIds), '?'));
        $stmt = $db->prepare(
            "SELECT lernito_id, answer_synced_at
               FROM lernito_questions
              WHERE lernito_id IN ({$ph})"
        );
        $stmt->execute($questionIds);

        $alreadyCached = [];
        $missing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $qr) {
            $lid = (string) $qr['lernito_id'];
            if ($qr['answer_synced_at'] !== null) {
                $alreadyCached[$lid] = true;
            } else {
                $missing[$lid] = true;
            }
        }

        $errors = [];
        $fetchedNow = [];
        $shelvesAttempted = [];
        $shelvesFetchedCount = 0;

        if ($missing !== [] && $this->tableExists('lernito_shelf_questions') && $this->tableExists('lernito_shelves')) {
            $coverShelves = $this->computeMinimumSourceShelfCover(array_keys($missing));
            if ($coverShelves !== []) {
                $client = $this->lernitoClient ?? new LernitoClient();
                $keyStore = new LernitoAnswerKeyStore($db);

                foreach ($coverShelves as $src) {
                    $shelfLid = (string) $src['lernito_id'];
                    $account = (string) $src['account'];
                    $shelvesAttempted[] = ['lernito_id' => $shelfLid, 'account' => $account, 'covers' => count($src['covered_ids'])];

                    try {
                        $answers = $client->fetchShelfAnswers($shelfLid, $account, 30);
                        $shelvesFetchedCount++;
                        if ($answers !== []) {
                            $written = $keyStore->persist($answers);
                            foreach ($written as $lid => $_keyJson) {
                                if (isset($missing[$lid])) {
                                    $fetchedNow[$lid] = true;
                                    unset($missing[$lid]);
                                }
                            }
                        }
                    } catch (Throwable $e) {
                        $errors[] = sprintf('شلف %s (%s): %s', $shelfLid, $account, mb_substr($e->getMessage(), 0, 200, 'UTF-8'));
                    }

                    if ($missing === []) {
                        break;
                    }
                }
            }
        }

        $syncReport = [
            'synced_at'             => IranDay::nowUtc(),
            'keys_already_cached'   => count($alreadyCached),
            'keys_fetched_now'      => count($fetchedNow),
            'shelves_fetched_count' => $shelvesFetchedCount,
            'shelves_attempted'     => $shelvesAttempted,
            'keys_still_missing'    => count($missing),
            'missing_question_ids'  => array_keys($missing),
            'errors'                => $errors,
        ];

        // Refresh `has_answer_key` flags in selected_units_json and update warnings_json
        $haveKey = $alreadyCached + $fetchedNow;
        foreach ($units as &$u) {
            $lid = (string) ($u['question_lernito_id'] ?? '');
            $u['has_answer_key'] = isset($haveKey[$lid]);
        }
        unset($u);

        $warnings = array_values(array_filter(
            $this->decodeJsonArray($row['warnings_json'] ?? null),
            static fn (array $w): bool => !in_array((string) ($w['code'] ?? ''), ['KEYS_PENDING_FETCH', 'ANSWER_KEYS_PARTIAL'], true)
        ));
        if ($missing !== []) {
            $warnings[] = [
                'code'    => 'ANSWER_KEYS_PARTIAL',
                'missing' => count($missing),
                'errors'  => count($errors),
                'message' => sprintf(
                    'کلید پاسخ %d سؤال هنوز دریافت نشده است. می‌توانید با دکمه «دریافت مجدد کلیدها» دوباره تلاش کنید.',
                    count($missing)
                ),
            ];
        }

        // Update lernito_shelf_content answer_key_count if materialized
        if ($row['shelf_id'] !== null && $this->tableExists('lernito_shelf_content')) {
            $syncNow = IranDay::nowUtc();
            $db->prepare(
                'UPDATE lernito_shelf_content SET answer_key_count = :cnt, answers_synced_at = :answers_synced_at, updated_at = :updated_at WHERE shelf_id = :sid'
            )->execute([
                ':cnt'               => count($haveKey),
                ':answers_synced_at' => $syncNow,
                ':updated_at'        => $syncNow,
                ':sid'               => (int) $row['shelf_id'],
            ]);
        }

        $db->prepare(
            'UPDATE generated_exams SET selected_units_json = :units, warnings_json = :warnings, answer_sync_json = :sync, updated_at = :now WHERE id = :id'
        )->execute([
            ':units'    => $this->encodeJson($units),
            ':warnings' => $this->encodeJson($warnings),
            ':sync'     => $this->encodeJson($syncReport),
            ':now'      => IranDay::nowUtc(),
            ':id'       => $examId,
        ]);

        return $syncReport;
    }

    /**
     * Greedy set-cover selecting the fewest Lernito source shelves covering `$missingIds`.
     *
     * @param array<int, string> $missingIds
     * @return array<int, array{shelf_id: int, lernito_id: string, account: string, covered_ids: array<int, string>}>
     */
    private function computeMinimumSourceShelfCover(array $missingIds): array
    {
        if ($missingIds === []) {
            return [];
        }
        $db = $this->db();
        $originGuard = $this->hasCol('lernito_shelves', 'origin') ? "AND s.origin = 'lernito'" : '';
        $ph = implode(',', array_fill(0, count($missingIds), '?'));
        $stmt = $db->prepare(
            "SELECT DISTINCT s.id AS shelf_id, s.lernito_id, s.account, s.is_active, sq.question_lernito_id
               FROM lernito_shelf_questions sq
               INNER JOIN lernito_shelves s ON s.id = sq.shelf_id
              WHERE sq.question_lernito_id IN ({$ph})
                AND s.account <> ?
                {$originGuard}"
        );
        $params = array_merge($missingIds, [self::LOCAL_ACCOUNT]);
        $stmt->execute($params);

        $shelfMap = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sid = (int) $r['shelf_id'];
            if (!isset($shelfMap[$sid])) {
                $shelfMap[$sid] = [
                    'shelf_id'    => $sid,
                    'lernito_id'  => (string) $r['lernito_id'],
                    'account'     => (string) $r['account'],
                    'is_active'   => (int) ($r['is_active'] ?? 0),
                    'covered_map' => [],
                ];
            }
            $shelfMap[$sid]['covered_map'][(string) $r['question_lernito_id']] = true;
        }

        $uncovered = array_fill_keys($missingIds, true);
        $chosen = [];

        while ($uncovered !== [] && $shelfMap !== []) {
            $bestSid = null;
            $bestCovered = [];
            $bestActive = -1;

            foreach ($shelfMap as $sid => $entry) {
                $cov = array_intersect_key($entry['covered_map'], $uncovered);
                $cnt = count($cov);
                if ($cnt === 0) {
                    continue;
                }
                if ($cnt > count($bestCovered) || ($cnt === count($bestCovered) && $entry['is_active'] > $bestActive)) {
                    $bestSid = $sid;
                    $bestCovered = array_keys($cov);
                    $bestActive = $entry['is_active'];
                }
            }

            if ($bestSid === null) {
                break;
            }
            $entry = $shelfMap[$bestSid];
            $chosen[] = [
                'shelf_id'    => $entry['shelf_id'],
                'lernito_id'  => $entry['lernito_id'],
                'account'     => $entry['account'],
                'covered_ids' => $bestCovered,
            ];
            foreach ($bestCovered as $cid) {
                unset($uncovered[$cid]);
            }
            unset($shelfMap[$bestSid]);
        }

        return $chosen;
    }

    // --------------------------------------------------- 5. Local PDF Render

    /**
     * Render a printable question or answer-sheet PDF via the local Node `shelf`
     * renderer using MySQL-cached question documents (zero Lernito calls).
     *
     * @return array<string, mixed>
     */
    public function renderPdf(int $examId, string $type = 'question', ?string $duration = null): array
    {
        $exam = $this->getExam($examId);
        if ($exam['status'] !== 'finalized' || $exam['shelf_id'] === null) {
            throw new ApiException('برای تولید PDF ابتدا آزمون را نهایی‌سازی کنید.', 422, 'EXAM_NOT_FINALIZED');
        }
        $pdfType = $type === 'answersheet' ? 'answersheet' : 'question';
        $shelfRecords = $this->buildShelfRecordsFromUnits($exam['selected_units']);
        $qids = array_values(array_unique(array_column($shelfRecords, 'question_lernito_id')));

        $ph = implode(',', array_fill(0, count($qids), '?'));
        $stmt = $this->db()->prepare("SELECT raw_json FROM lernito_questions WHERE lernito_id IN ({$ph})");
        $stmt->execute($qids);
        $docs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded)) {
                $docs[] = $decoded;
            }
        }
        if ($docs === []) {
            throw new ApiException('محتوای سؤالات برای تولید PDF یافت نشد.', 422, 'NO_QUESTION_DOCS');
        }

        $shelfStmt = $this->db()->prepare('SELECT lernito_id, name, records_hash FROM lernito_shelves WHERE id = :id LIMIT 1');
        $shelfStmt->execute([':id' => (int) $exam['shelf_id']]);
        $shelfRow = $shelfStmt->fetch(PDO::FETCH_ASSOC);

        $nodeRecords = array_map(static function (array $r): array {
            $item = ['_id' => $r['question_lernito_id'], 'docType' => $r['doc_type']];
            if ($r['sub_parts'] !== null) {
                $item['subParts'] = $r['sub_parts'];
            }
            return $item;
        }, $shelfRecords);

        $client = $this->printClient ?? new LernitoNodePrintClient();
        return $client->renderPdf([
            'shelf' => [
                '_id'     => (string) ($shelfRow['lernito_id'] ?? ('famo_gen_' . $examId)),
                'name'    => (string) ($shelfRow['name'] ?? $exam['title']),
                'records' => $nodeRecords,
            ],
            'account'     => self::LOCAL_ACCOUNT,
            'recordsHash' => (string) ($shelfRow['records_hash'] ?? ''),
            'docs'        => $docs,
            'type'        => $pdfType,
            'options'     => [
                'topic'       => (string) $exam['title'],
                'examDate'    => (string) $exam['exam_date_jalali'],
                'duration'    => $duration !== null && trim($duration) !== '' ? trim($duration) : '',
                'studentName' => $exam['student_name'],
            ],
            'cacheKey' => hash('sha256', sprintf('gen:%d:%s:%s', $examId, $pdfType, (string) ($shelfRow['records_hash'] ?? ''))),
        ]);
    }

    // -------------------------------------------------------- Internal helpers

    /**
     * Load MCQ candidate units directly from `lernito_question_parts` + `lernito_questions`.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function loadBankCandidates(array $filters): array
    {
        if (!$this->tableExists('lernito_questions') || !$this->tableExists('lernito_question_parts')) {
            return [];
        }

        $hasQ047 = $this->hasCol('lernito_questions', 'has_bug_report')
            && $this->hasCol('lernito_questions', 'primary_ref_type')
            && $this->hasCol('lernito_questions', 'is_buggy');
        $hasP047 = $this->hasCol('lernito_question_parts', 'difficulty')
            && $this->hasCol('lernito_question_parts', 'subject1');

        $pDiff = $hasP047 ? 'p.difficulty' : 'NULL';
        $pSub1 = $hasP047 ? 'p.subject1' : 'NULL';
        $qRefKind = $hasQ047 ? 'q.primary_ref_kind' : 'NULL';
        $qRefType = $hasQ047 ? 'q.primary_ref_type' : 'NULL';
        $qRefYear = $hasQ047 ? 'q.primary_ref_year' : 'NULL';
        $qBuggy = $hasQ047 ? 'q.is_buggy' : '0';
        $qBugRep = $hasQ047 ? 'q.has_bug_report' : '0';
        $qHtmlCol = $this->hasCol('lernito_questions', 'question_html') ? 'q.question_html' : "''";

        $where = [
            'p.is_descriptive = 0',
            'q.is_descriptive = 0',
            "p.part_type <> 'description'",
            "p.part_type = 'multipleChoice'",
        ];
        $bind = [];

        if ($hasQ047) {
            $where[] = 'q.is_buggy = 0';
            if (!empty($filters['exclude_bug_reported'])) {
                $where[] = 'q.has_bug_report = 0';
            }
        }
        if (!empty($filters['require_answer_key'])) {
            $where[] = 'q.answer_synced_at IS NOT NULL';
        }
        if (!empty($filters['grade_label'])) {
            $where[] = '(p.grade = :grade_label OR (p.grade IS NULL AND q.primary_grade = :grade_label2))';
            $bind[':grade_label'] = (string) $filters['grade_label'];
            $bind[':grade_label2'] = (string) $filters['grade_label'];
        }
        if (!empty($filters['group_label'])) {
            $where[] = '(p.group_name = :group_label OR p.group_name IS NULL)';
            $bind[':group_label'] = (string) $filters['group_label'];
        }
        if (!empty($filters['year_min']) && $hasQ047) {
            $where[] = 'q.primary_ref_year >= :year_min';
            $bind[':year_min'] = (int) $filters['year_min'];
        }

        $sql = "SELECT q.lernito_id, q.is_multipart, q.difficulty AS q_difficulty,
                       q.answer_synced_at, {$qRefKind} AS ref_kind, {$qRefType} AS ref_type,
                       {$qRefYear} AS ref_year, {$qBuggy} AS is_buggy, {$qBugRep} AS has_bug_report,
                       {$qHtmlCol} AS question_html,
                       p.part_index, {$pDiff} AS p_difficulty,
                       p.grade, p.group_name, p.lesson, p.chapter, p.subject AS subject0, {$pSub1} AS subject1
                  FROM lernito_question_parts p
                  INNER JOIN lernito_questions q ON q.id = p.question_id
                 WHERE " . implode(' AND ', $where);

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($bind);

        $lessonNorm = !empty($filters['lesson']) ? PersianTextNormalizer::normalizeForSearch((string) $filters['lesson']) : '';
        $chapterNorm = !empty($filters['chapter']) ? PersianTextNormalizer::normalizeForSearch((string) $filters['chapter']) : '';
        $sub0Norm = !empty($filters['subject0']) ? PersianTextNormalizer::normalizeForSearch((string) $filters['subject0']) : '';
        $sub1Norm = !empty($filters['subject1']) ? PersianTextNormalizer::normalizeForSearch((string) $filters['subject1']) : '';
        $refGroups = is_array($filters['ref_groups'] ?? null)
            ? array_values(array_filter(array_map('strval', $filters['ref_groups'])))
            : [];

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $lesson = $this->trimOrNull($r['lesson'] ?? null);
            $chapter = $this->trimOrNull($r['chapter'] ?? null);
            $sub0 = $this->trimOrNull($r['subject0'] ?? null);
            $sub1 = $this->trimOrNull($r['subject1'] ?? null);

            if ($lessonNorm !== '' && PersianTextNormalizer::normalizeForSearch((string) $lesson) !== $lessonNorm) {
                continue;
            }
            if ($chapterNorm !== '' && PersianTextNormalizer::normalizeForSearch((string) $chapter) !== $chapterNorm) {
                continue;
            }
            if ($sub0Norm !== '' && PersianTextNormalizer::normalizeForSearch((string) $sub0) !== $sub0Norm) {
                continue;
            }
            if ($sub1Norm !== '' && PersianTextNormalizer::normalizeForSearch((string) $sub1) !== $sub1Norm) {
                continue;
            }

            $refKind = $this->trimOrNull($r['ref_kind'] ?? null);
            $refType = $this->trimOrNull($r['ref_type'] ?? null);
            $rg = QuestionAnalyticsService::mapRefGroup($refType, $refKind);
            if ($refGroups !== [] && !in_array($rg['key'], $refGroups, true)) {
                continue;
            }

            $diff = $r['p_difficulty'] !== null
                ? (int) $r['p_difficulty']
                : ($r['q_difficulty'] !== null ? (int) $r['q_difficulty'] : null);
            $isMultipart = ((int) ($r['is_multipart'] ?? 0)) === 1;
            $subPartIdx = $isMultipart ? (int) $r['part_index'] : null;
            $lid = (string) $r['lernito_id'];
            $unitKey = $lid . '|' . ($subPartIdx === null ? 'single' : 'part:' . $subPartIdx);

            $out[] = [
                'question_lernito_id' => $lid,
                'sub_part_index'      => $subPartIdx,
                'unit_key'            => $unitKey,
                'is_multipart'        => $isMultipart,
                'lesson'              => $lesson,
                'chapter'             => $chapter,
                'subject0'            => $sub0,
                'subject1'            => $sub1,
                'difficulty'          => $diff,
                'difficulty_bucket'   => QuestionAnalyticsService::mapDifficultyBucket($diff),
                'primary_ref_kind'    => $refKind,
                'primary_ref_type'    => $refType,
                'primary_ref_year'    => $r['ref_year'] !== null ? (int) $r['ref_year'] : null,
                'ref_group'           => $rg['key'],
                'has_bug_report'      => ((int) ($r['has_bug_report'] ?? 0)) === 1,
                'has_answer_key'      => $r['answer_synced_at'] !== null,
                'snippet'             => $this->htmlSnippet((string) ($r['question_html'] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, true>
     */
    private function loadStudentSeenUnitKeys(int $studentId): array
    {
        $seen = [];
        $db = $this->db();

        if ($this->tableExists('exam_answer_sheets')) {
            $stmt = $db->prepare('SELECT grading_json FROM exam_answer_sheets WHERE student_id = :sid');
            $stmt->execute([':sid' => $studentId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $gj) {
                $decoded = json_decode((string) $gj, true);
                if (!is_array($decoded['per_question'] ?? null)) {
                    continue;
                }
                foreach ($decoded['per_question'] as $pq) {
                    if (!is_array($pq) || empty($pq['question_id'])) {
                        continue;
                    }
                    $sp = array_key_exists('sub_part_index', $pq) && $pq['sub_part_index'] !== null
                        ? (int) $pq['sub_part_index']
                        : null;
                    $seen[(string) $pq['question_id'] . '|' . ($sp === null ? 'single' : 'part:' . $sp)] = true;
                }
            }
        }

        if ($this->tableExists('exam_session_questions') && $this->tableExists('exam_sessions')) {
            $stmt = $db->prepare(
                'SELECT sq.question_lernito_id, sq.sub_parts_json
                   FROM exam_session_questions sq
                   INNER JOIN exam_sessions es ON es.id = sq.exam_session_id
                  WHERE es.student_id = :sid'
            );
            $stmt->execute([':sid' => $studentId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $qid = (string) $r['question_lernito_id'];
                $subParts = QuestionNormalizer::normalizeSubParts($r['sub_parts_json'] ?? null);
                if ($subParts === null || $subParts === []) {
                    $seen[$qid . '|single'] = true;
                } else {
                    foreach ($subParts as $sp) {
                        $seen[$qid . '|part:' . $sp] = true;
                    }
                }
            }
        }

        return $seen;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{grade_label: ?string, group_label: ?string, source: string}
     */
    private function resolveGradeGroupScope(?int $studentId, bool $useStudentScope, array $params): array
    {
        $gradeLabel = null;
        $groupLabel = null;
        $source = 'unscoped';

        if ($studentId !== null && $useStudentScope && $this->tableExists('students')) {
            $stmt = $this->db()->prepare('SELECT grade, field FROM students WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $studentId]);
            $st = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($st)) {
                $gradeNum = (int) ($st['grade'] ?? 0);
                $gradeLabel = self::GRADE_MAP[$gradeNum] ?? null;
                $fieldRaw = trim((string) ($st['field'] ?? ''));
                $groupLabel = self::GROUP_MAP[$fieldRaw] ?? ($gradeNum >= 10 && $fieldRaw !== '' ? $fieldRaw : null);
                $source = 'student';
            }
        }

        if (isset($params['grade']) && $params['grade'] !== '' && $params['grade'] !== null) {
            if (is_numeric($params['grade'])) {
                $gradeLabel = self::GRADE_MAP[(int) $params['grade']] ?? null;
            } elseif (is_string($params['grade'])) {
                $gradeLabel = trim($params['grade']) ?: null;
            }
            $source = 'explicit';
        }
        if (isset($params['group']) && is_string($params['group']) && trim($params['group']) !== '') {
            $rawG = trim($params['group']);
            $groupLabel = self::GROUP_MAP[$rawG] ?? $rawG;
            $source = 'explicit';
        }

        return ['grade_label' => $gradeLabel, 'group_label' => $groupLabel, 'source' => $source];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{title: string, student_id: ?int, exam_date: string, options: array<string, mixed>, rows: array<int, array<string, mixed>>}
     */
    private function normalizeBlueprintPayload(array $payload): array
    {
        $rawRows = $payload['rows'] ?? null;
        if (!is_array($rawRows) || $rawRows === []) {
            throw new ApiException('حداقل یک ردیف درس باید وارد شود.', 422, 'VALIDATION_ERROR');
        }
        if (count($rawRows) > self::MAX_ROWS) {
            throw new ApiException('حداکثر ۳۰ ردیف درس مجاز است.', 422, 'VALIDATION_ERROR');
        }

        $rows = [];
        $runningTotal = 0;
        foreach (array_values($rawRows) as $idx => $raw) {
            if (!is_array($raw)) {
                throw new ApiException('ردیف درس نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $lesson = $this->trimOrNull($raw['lesson'] ?? null);
            if ($lesson === null) {
                throw new ApiException('نام درس در ردیف ' . ($idx + 1) . ' الزامی است.', 422, 'VALIDATION_ERROR');
            }
            $count = isset($raw['count']) && is_numeric($raw['count']) ? (int) $raw['count'] : 0;
            if ($count < 1 || $count > self::MAX_ROW_COUNT) {
                throw new ApiException('تعداد سؤال در ردیف ' . ($idx + 1) . ' باید بین ۱ تا ۱۰۰ باشد.', 422, 'VALIDATION_ERROR');
            }
            $runningTotal += $count;
            if ($runningTotal > self::MAX_TOTAL_QUESTIONS) {
                throw new ApiException('مجموع کل سؤالات آزمون نباید بیش از ۲۰۰ سؤال باشد.', 422, 'VALIDATION_ERROR');
            }

            $diffMix = null;
            if (isset($raw['difficulty_mix']) && is_array($raw['difficulty_mix'])) {
                $easy = max(0, (int) ($raw['difficulty_mix']['easy'] ?? 0));
                $med = max(0, (int) ($raw['difficulty_mix']['medium'] ?? 0));
                $hard = max(0, (int) ($raw['difficulty_mix']['hard'] ?? 0));
                if ($easy + $med + $hard > $count) {
                    throw new ApiException(
                        'جمع تعداد آسان، متوسط و سخت در ردیف ' . ($idx + 1) . ' نباید از تعداد کل ردیف بیشتر باشد.',
                        422,
                        'DIFFICULTY_MIX_EXCEEDS_COUNT'
                    );
                }
                if ($easy + $med + $hard > 0) {
                    $diffMix = ['easy' => $easy, 'medium' => $med, 'hard' => $hard];
                }
            }

            $rowStrategy = null;
            if (isset($raw['shortage_strategy']) && in_array($raw['shortage_strategy'], ['warn_only', 'relax_difficulty'], true)) {
                $rowStrategy = (string) $raw['shortage_strategy'];
            }

            $rows[] = [
                'lesson'            => $lesson,
                'chapter'           => $this->trimOrNull($raw['chapter'] ?? null),
                'subject0'          => $this->trimOrNull($raw['subject0'] ?? null),
                'subject1'          => $this->trimOrNull($raw['subject1'] ?? null),
                'count'             => $count,
                'difficulty_mix'    => $diffMix,
                'shortage_strategy' => $rowStrategy,
            ];
        }

        $rawOpts = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        $strategy = in_array($rawOpts['shortage_strategy'] ?? 'warn_only', ['warn_only', 'relax_difficulty'], true)
            ? (string) ($rawOpts['shortage_strategy'] ?? 'warn_only')
            : 'warn_only';
        $seed = isset($rawOpts['seed']) && is_numeric($rawOpts['seed'])
            ? max(1, (int) $rawOpts['seed'])
            : random_int(10000, 99999999);

        $options = [
            'require_answer_key'             => $this->parseBool($rawOpts['require_answer_key'] ?? false),
            'fetch_missing_keys_on_finalize' => $this->parseBool($rawOpts['fetch_missing_keys_on_finalize'] ?? true),
            'exclude_seen_by_student'        => $this->parseBool($rawOpts['exclude_seen_by_student'] ?? true),
            'exclude_bug_reported'           => $this->parseBool($rawOpts['exclude_bug_reported'] ?? true),
            'use_student_scope'              => $this->parseBool($rawOpts['use_student_scope'] ?? true),
            'shortage_strategy'              => $strategy,
            'ref_groups'                     => is_array($rawOpts['ref_groups'] ?? null) ? array_values(array_filter(array_map('strval', $rawOpts['ref_groups']))) : [],
            'year_min'                       => $this->intOrNull($rawOpts['year_min'] ?? null),
            'seed'                           => $seed,
        ];

        $examDate = trim((string) ($payload['exam_date'] ?? ''));
        if ($examDate === '' || !IranDay::isValidDate($examDate)) {
            $examDate = IranDay::today();
        }

        return [
            'title'      => trim((string) ($payload['title'] ?? '')),
            'student_id' => $this->intOrNull($payload['student_id'] ?? null),
            'exam_date'  => $examDate,
            'options'    => $options,
            'rows'       => $rows,
        ];
    }

    /**
     * Group selected units into ordered `lernito_shelf_questions` records
     * preserving multipart `sub_parts` indices accurately.
     *
     * @param array<int, array<string, mixed>> $units
     * @return array<int, array{position: int, question_lernito_id: string, doc_type: string, sub_parts: ?array<int, int>}>
     */
    private function buildShelfRecordsFromUnits(array $units): array
    {
        $records = [];
        foreach ($units as $u) {
            $lid = trim((string) ($u['question_lernito_id'] ?? ''));
            if ($lid === '') {
                continue;
            }
            $sp = array_key_exists('sub_part_index', $u) && $u['sub_part_index'] !== null
                ? [(int) $u['sub_part_index']]
                : null;
            $records[] = [
                'position'            => count($records),
                'question_lernito_id' => $lid,
                'doc_type'            => 'Question',
                'sub_parts'           => $sp,
            ];
        }
        return $records;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function deterministicShuffle(array $items, int $seed): array
    {
        $keyed = [];
        foreach ($items as $idx => $item) {
            $hash = hash('sha256', $seed . ':' . ($item['unit_key'] ?? $idx));
            $keyed[] = ['h' => $hash, 'item' => $item];
        }
        usort($keyed, static fn (array $a, array $b): int => strcmp($a['h'], $b['h']));
        return array_column($keyed, 'item');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowDisplayLabel(array $row): string
    {
        $parts = array_filter([$row['lesson'] ?? null, $row['chapter'] ?? null, $row['subject0'] ?? null, $row['subject1'] ?? null]);
        return implode(' ← ', $parts);
    }

    /**
     * Enrich stored exam units with sanitized question HTML, choices, and 0-based correct choice
     * from `lernito_questions` for inline KaTeX preview rendering.
     *
     * @param array<int, array<string, mixed>> $units
     * @return array<int, array<string, mixed>>
     */
    private function enrichUnitsWithQuestions(array $units): array
    {
        if ($units === [] || !$this->tableExists('lernito_questions')) {
            return $units;
        }

        $ids = [];
        foreach ($units as $u) {
            if (!is_array($u)) {
                continue;
            }
            $lid = trim((string) ($u['question_lernito_id'] ?? ''));
            if ($lid !== '') {
                $ids[$lid] = true;
            }
        }
        if ($ids === []) {
            return $units;
        }

        $cols = ['lernito_id'];
        $hasQHtml = $this->hasCol('lernito_questions', 'question_html');
        $hasChoices = $this->hasCol('lernito_questions', 'choices_json');
        $hasSubQ = $this->hasCol('lernito_questions', 'sub_questions_json');
        $hasAnswerKey = $this->hasCol('lernito_questions', 'answer_key_json');
        $hasAnswerSyncedAt = $this->hasCol('lernito_questions', 'answer_synced_at');

        if ($hasQHtml) {
            $cols[] = 'question_html';
        }
        if ($hasChoices) {
            $cols[] = 'choices_json';
        }
        if ($hasSubQ) {
            $cols[] = 'sub_questions_json';
        }
        if ($hasAnswerKey) {
            $cols[] = 'answer_key_json';
        }
        if ($hasAnswerSyncedAt) {
            $cols[] = 'answer_synced_at';
        }

        $idList = array_keys($ids);
        $ph = implode(',', array_fill(0, count($idList), '?'));
        $stmt = $this->db()->prepare(
            'SELECT ' . implode(', ', $cols) . " FROM lernito_questions WHERE lernito_id IN ({$ph})"
        );
        $stmt->execute($idList);

        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $qRow) {
            $byId[(string) $qRow['lernito_id']] = $qRow;
        }

        foreach ($units as &$u) {
            if (!is_array($u)) {
                continue;
            }
            $lid = trim((string) ($u['question_lernito_id'] ?? ''));
            $qRow = $byId[$lid] ?? null;
            if (!is_array($qRow)) {
                $u['question_html'] = null;
                $u['stem_html'] = null;
                $u['choices'] = [];
                $u['correct_choice'] = null;
                continue;
            }

            $parentHtml = $hasQHtml ? QuestionHtmlSanitizer::sanitizeHtml((string) ($qRow['question_html'] ?? '')) : '';
            $rawChoices = $hasChoices ? ($this->decodeJsonArrayOrNull($qRow['choices_json'] ?? null) ?? []) : [];
            $answerKey = $hasAnswerKey ? ($this->decodeJsonArrayOrNull($qRow['answer_key_json'] ?? null) ?? []) : [];
            $subPartIdx = isset($u['sub_part_index']) && $u['sub_part_index'] !== null ? (int) $u['sub_part_index'] : null;

            $stemHtml = null;
            $questionHtml = $parentHtml;
            $choices = $rawChoices;
            $correctChoice = null;

            if ($subPartIdx !== null && $hasSubQ) {
                $parts = $this->decodeJsonArrayOrNull($qRow['sub_questions_json'] ?? null) ?? [];
                $part = $parts[$subPartIdx] ?? null;
                if (is_array($part)) {
                    $partHtml = QuestionHtmlSanitizer::sanitizeHtml((string) ($part['question'] ?? ''));
                    if (trim($parentHtml) !== '' && trim($partHtml) !== '') {
                        $stemHtml = $parentHtml;
                    }
                    $questionHtml = trim($partHtml) !== '' ? $partHtml : $parentHtml;
                    $choices = is_array($part['choices'] ?? null) ? $part['choices'] : [];
                }
                $subAnswers = is_array($answerKey['sub_questions'] ?? null) ? $answerKey['sub_questions'] : [];
                $subAns = is_array($subAnswers[$subPartIdx] ?? null) ? $subAnswers[$subPartIdx] : [];
                if (isset($subAns['answer']) && is_numeric($subAns['answer'])) {
                    $correctChoice = (int) $subAns['answer'];
                }
            } elseif (isset($answerKey['answer']) && is_numeric($answerKey['answer'])) {
                $correctChoice = (int) $answerKey['answer'];
            }

            $sanitizedChoices = QuestionHtmlSanitizer::sanitizeChoices($choices);
            $u['question_html'] = trim($questionHtml) !== '' ? $questionHtml : null;
            $u['stem_html'] = $stemHtml;
            $u['choices'] = is_array($sanitizedChoices) ? array_values($sanitizedChoices) : [];
            $u['correct_choice'] = ($correctChoice !== null && $correctChoice >= 0 && $correctChoice < count($u['choices']))
                ? $correctChoice
                : null;
            if ($hasAnswerSyncedAt && $qRow['answer_synced_at'] !== null) {
                $u['has_answer_key'] = true;
            }
        }
        unset($u);

        return $units;
    }

    private function htmlSnippet(string $html): string
    {
        $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return mb_substr($plain, 0, 140, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    private function requireExamRow(int $examId): array
    {
        if ($examId <= 0 || !$this->tableExists('generated_exams')) {
            throw new ApiException('آزمون ساخته‌شده یافت نشد.', 404, 'NOT_FOUND');
        }
        $stmt = $this->db()->prepare('SELECT * FROM generated_exams WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $examId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ApiException('آزمون ساخته‌شده یافت نشد.', 404, 'NOT_FOUND');
        }
        return $row;
    }

    private function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        $v = (int) $value;
        return $v > 0 ? $v : null;
    }

    private function trimOrNull(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $t = trim($value);
        return $t !== '' ? $t : null;
    }

    private function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
        }
        return false;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function decodeJsonArray(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<int|string, mixed>|null
     */
    private function decodeJsonArrayOrNull(mixed $json): ?array
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function encodeJson(mixed $data): string
    {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded !== false ? $encoded : '[]';
    }
}
