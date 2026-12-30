<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\Bot\IranDay;
use App\Modules\Lernito\EffectiveQuestionUnits;
use App\Modules\Lernito\QuestionNormalizer;
use PDO;

/**
 * Shared read-only question-level analytics engine joining finalized electronic
 * answer sheets (`exam_answer_sheets.status = 'applied'`) with Lernito metadata
 * (per-part difficulty, finer topics subject1/2, primary reference kind/type/year,
 * quality flags is_buggy/has_bug_report, and popularity num_of_expand).
 *
 * Also optionally cross-joins teacher question marks (migration 037) and
 * student mistake-notebook quiz recovery (migrations 044-045) when present.
 *
 * Strictly PII-free: never selects phone, national_id, chat_id, passwords,
 * raw_answers_json, answer_key_json, or teacher_comment.
 * Compatible with both MySQL 8+ and SQLite (unit tests).
 */
final class QuestionAnalyticsService
{
    public const DEFAULT_WINDOW_DAYS = 90;
    public const MAX_WINDOW_DAYS = 400;
    public const MIN_CONFIDENCE_MEDIUM = 10;
    public const MIN_CONFIDENCE_HIGH = 30;
    public const MAX_SHEETS_SCAN = 1000;
    public const MAX_QUIZZES_SCAN = 500;

    public const DIFFICULTY_LABELS = [
        'easy'    => 'آسان',
        'medium'  => 'متوسط',
        'hard'    => 'سخت',
        'unknown' => 'نامشخص',
    ];

    public const REF_GROUP_LABELS = [
        'konkur'               => 'کنکور سراسری',
        'final_exam'           => 'امتحان نهایی و هماهنگ',
        'sampad_nemone'        => 'تیزهوشان و نمونه دولتی',
        'authored'             => 'تالیفی',
        'alavi_and_institutes' => 'علوی و آزمون‌های آزمایشی',
        'books_publishers'     => 'کتاب درسی و ناشرین',
        'schools'              => 'مدارس',
        'other'                => 'سایر منابع',
        'unknown'              => 'نامشخص',
    ];

    public const YEAR_BUCKET_LABELS = [
        '1402_plus'   => '۱۴۰۲ به بعد',
        '1399_1401'   => '۱۳۹۹ تا ۱۴۰۱',
        'before_1399' => 'قبل از ۱۳۹۹',
        'unknown'     => 'نامشخص',
    ];

    public const EXPAND_BUCKET_LABELS = [
        'high'    => 'پرتکرار (بالا)',
        'medium'  => 'متوسط',
        'low'     => 'کم‌مشاهده',
        'unknown' => 'نامشخص',
    ];

    private ?PDO $db;
    private StandardLessonCatalog $catalog;

    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    /** @var array<string, array<string, bool>> */
    private array $tableColsCache = [];

    public function __construct(?PDO $db = null, ?StandardLessonCatalog $catalog = null)
    {
        $this->db = $db;
        $this->catalog = $catalog ?? new StandardLessonCatalog();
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
        } catch (\Throwable) {
            $exists = false;
        }

        $this->tableExistsCache[$table] = $exists;
        return $exists;
    }

    /**
     * @return array<string, bool>
     */
    private function tableColumns(string $table): array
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
        } catch (\Throwable) {
            $cols = [];
        }

        return $this->tableColsCache[$table] = $cols;
    }

    private function hasCol(string $table, string $column): bool
    {
        return isset($this->tableColumns($table)[$column]);
    }

    /**
     * Map Lernito numeric difficulty (0..4) to canonical bucket key.
     * Strictly preserves 0 as 'easy' (never treats 0 as null/empty).
     */
    public static function mapDifficultyBucket(?int $difficulty): string
    {
        if ($difficulty === null) {
            return 'unknown';
        }
        if ($difficulty <= 1) {
            return 'easy';
        }
        if ($difficulty === 2) {
            return 'medium';
        }
        if ($difficulty <= 4) {
            return 'hard';
        }
        return 'unknown';
    }

    /**
     * Map Lernito reference type/kind into an aggregated analytical group.
     *
     * @return array{key: string, label: string}
     */
    public static function mapRefGroup(?string $refType, ?string $refKind = null): array
    {
        $type = trim((string) ($refType ?? ''));
        $kind = strtolower(trim((string) ($refKind ?? '')));

        if ($type === '' && $kind === '') {
            return ['key' => 'unknown', 'label' => self::REF_GROUP_LABELS['unknown']];
        }

        $key = match (true) {
            in_array($type, ['کنکور سراسری', 'کنکور'], true) => 'konkur',
            in_array($type, ['امتحان نهایی', 'هماهنگ کشوری'], true) => 'final_exam',
            in_array($type, ['استعدادهای درخشان', 'مدارس نمونه دولتی', 'تیزهوشان', 'سمپاد'], true) => 'sampad_nemone',
            $type === 'تالیفی' || $kind === 'authored' => 'authored',
            in_array($type, ['علوی', 'تستر', 'پورسینا', 'دیاز', 'آزمایشی سنجش', 'قلمچی', 'گزینه دو', 'ماز', 'گاج', 'سنجش'], true) => 'alavi_and_institutes',
            in_array($type, ['ناشرین', 'کتاب درسی'], true) || in_array($kind, ['book', 'textbook'], true) => 'books_publishers',
            $type === 'مدارس' => 'schools',
            default => $type === '' ? 'unknown' : 'other',
        };

        return ['key' => $key, 'label' => self::REF_GROUP_LABELS[$key]];
    }

    public static function mapYearBucket(?int $year): string
    {
        if ($year === null || $year < 1300 || $year > 1500) {
            return 'unknown';
        }
        if ($year >= 1402) {
            return '1402_plus';
        }
        if ($year >= 1399) {
            return '1399_1401';
        }
        return 'before_1399';
    }

    public static function mapExpandBucket(?int $numOfExpand): string
    {
        if ($numOfExpand === null) {
            return 'unknown';
        }
        if ($numOfExpand >= 438) {
            return 'high';
        }
        if ($numOfExpand >= 67) {
            return 'medium';
        }
        return 'low';
    }

    public static function confidenceLabel(int $n): string
    {
        if ($n >= self::MIN_CONFIDENCE_HIGH) {
            return 'high';
        }
        if ($n >= self::MIN_CONFIDENCE_MEDIUM) {
            return 'medium';
        }
        return 'low';
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildMetrics(int $correct, int $wrong, int $blank): array
    {
        $total = $correct + $wrong + $blank;
        $attempted = $correct + $wrong;

        return [
            'total'            => $total,
            'correct'          => $correct,
            'wrong'            => $wrong,
            'blank'            => $blank,
            'attempted'        => $attempted,
            'accuracy'         => $attempted > 0 ? round(($correct / $attempted) * 100.0, 1) : null,
            'attempt_rate'     => $total > 0 ? round(($attempted / $total) * 100.0, 1) : null,
            'blank_rate'       => $total > 0 ? round(($blank / $total) * 100.0, 1) : null,
            'negative_penalty' => $total > 0 ? round(($wrong / ($total * 3.0)) * 100.0, 1) : null,
            'konkur_pct'       => $total > 0 ? round((((3 * $correct) - $wrong) / (3.0 * $total)) * 100.0, 2) : null,
            'confidence'       => self::confidenceLabel($total),
        ];
    }

    /**
     * Diagnose test-taking pattern across easy/medium/hard buckets.
     * Calibrated for the empirical Famo finding that accuracy stays relatively flat
     * while blank_rate rises sharply with difficulty.
     *
     * @param array<string, array<string, mixed>> $buckets Keyed by easy|medium|hard|unknown
     * @return array{primary_pattern: string, patterns: array<int, array{code: string, label_fa: string, advice_fa: string}>}
     */
    public static function classifyDifficultyProfile(array $buckets): array
    {
        $easy = $buckets['easy'] ?? self::buildMetrics(0, 0, 0);
        $medium = $buckets['medium'] ?? self::buildMetrics(0, 0, 0);
        $hard = $buckets['hard'] ?? self::buildMetrics(0, 0, 0);

        $totalKnown = (int) ($easy['total'] ?? 0) + (int) ($medium['total'] ?? 0) + (int) ($hard['total'] ?? 0);
        if ($totalKnown < self::MIN_CONFIDENCE_MEDIUM) {
            return [
                'primary_pattern' => 'insufficient_data',
                'patterns'        => [[
                    'code'      => 'insufficient_data',
                    'label_fa'  => 'داده ناکافی',
                    'advice_fa' => 'تعداد سؤالات تصحیح‌شدهٔ الکترونیکی با برچسب سختی برای تشخیص الگوی پاسخ‌گویی کافی نیست (حداقل ۱۰ سؤال).',
                ]],
            ];
        }

        $patterns = [];
        $easyN = (int) ($easy['total'] ?? 0);
        $medN = (int) ($medium['total'] ?? 0);
        $hardN = (int) ($hard['total'] ?? 0);

        $easyBlank = $easy['blank_rate'] ?? null;
        $easyAttempt = $easy['attempt_rate'] ?? null;
        $easyAcc = $easy['accuracy'] ?? null;
        $medAcc = $medium['accuracy'] ?? null;
        $hardAttempt = $hard['attempt_rate'] ?? null;
        $hardAcc = $hard['accuracy'] ?? null;
        $hardBlank = $hard['blank_rate'] ?? null;
        $hardPct = $hard['konkur_pct'] ?? null;

        if ($easyN >= self::MIN_CONFIDENCE_MEDIUM && $easyBlank !== null && $easyBlank >= 25.0) {
            $patterns[] = [
                'code'      => 'easy_blank_leak',
                'label_fa'  => 'نزده‌گذاری روی سؤالات آسان',
                'advice_fa' => 'بخش قابل‌توجهی از سؤالات آسان نزده مانده است؛ مدیریت زمان، ترتیب حل سؤالات و مرور پایه‌های کلیدی بیشترین بازدهی را خواهد داشت.',
            ];
        }

        if ($easyN >= self::MIN_CONFIDENCE_MEDIUM && $easyAttempt !== null && $easyAcc !== null && $easyAttempt >= 65.0 && $easyAcc < 65.0) {
            $patterns[] = [
                'code'      => 'easy_careless_error',
                'label_fa'  => 'غلط بالا روی سؤالات آسان',
                'advice_fa' => 'روی سؤالات آسان خطای زیادی ثبت شده است؛ احتمال بی‌دقتی، خواندن عجولانه یا ضعف در تثبیت مفاهیم پایه بالاست.',
            ];
        }

        if ($hardN >= self::MIN_CONFIDENCE_MEDIUM && $hardAttempt !== null && $hardAcc !== null && $hardAttempt >= 55.0 && $hardAcc < 45.0) {
            $patterns[] = [
                'code'      => 'hard_negative_trap',
                'label_fa'  => 'تله‌ی نمره‌منفی در سؤالات سخت',
                'advice_fa' => 'تلاش بالا روی سؤالات سخت با دقت پایین باعث آسیب نمره‌منفی شده است؛ رد کردن هدفمند سؤالات زمان‌بر توصیه می‌شود.',
            ];
        }

        if (
            $easyN >= self::MIN_CONFIDENCE_MEDIUM
            && $medN >= self::MIN_CONFIDENCE_MEDIUM
            && $hardN >= self::MIN_CONFIDENCE_MEDIUM
            && $easyAcc !== null && $easyAcc >= 75.0
            && $medAcc !== null && $medAcc >= 65.0
            && $hardBlank !== null && $hardBlank >= 50.0
        ) {
            $patterns[] = [
                'code'      => 'smart_skipper',
                'label_fa'  => 'مدیریت هوشمند سختی',
                'advice_fa' => 'دقت بالا روی سؤالات آسان و متوسط همراه با پرهیز هدفمند از نمره‌منفی سؤالات سخت؛ استراتژی کنکوری بسیار خوبی است.',
            ];
        }

        if (
            $easyN >= self::MIN_CONFIDENCE_MEDIUM
            && $medN >= self::MIN_CONFIDENCE_MEDIUM
            && $hardN >= self::MIN_CONFIDENCE_MEDIUM
            && $easyAcc !== null && $easyAcc >= 75.0
            && $medAcc !== null && $medAcc >= 70.0
            && $hardPct !== null && $hardPct >= 40.0
        ) {
            $patterns[] = [
                'code'      => 'balanced_strong',
                'label_fa'  => 'تسلط متوازن و قوی',
                'advice_fa' => 'عملکرد قوی در هر سه سطح آسان، متوسط و سخت ثبت شده است.',
            ];
        }

        if ($patterns === []) {
            $patterns[] = [
                'code'      => 'balanced_needs_tuning',
                'label_fa'  => 'عملکرد متعادل (نیازمند تنظیم)',
                'advice_fa' => 'الگوی شدیدی مشاهده نشد؛ تمرکز بر تثبیت سؤالات متوسط و کاهش غلط‌های تکراری می‌تواند درصد را ارتقا دهد.',
            ];
        }

        return [
            'primary_pattern' => $patterns[0]['code'],
            'patterns'        => $patterns,
        ];
    }

    /**
     * Difficulty breakdown across applied electronic answer sheets.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function difficultyBreakdown(array $params = []): array
    {
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, $params);
        $excludeBugReported = $this->parseBool($params['exclude_bug_reported'] ?? false);
        $subjectFilter = $this->trimOrNull($params['subject'] ?? null);
        $refTypeFilter = $this->trimOrNull($params['ref_type'] ?? null);
        $refGroupFilter = $this->trimOrNull($params['ref_group'] ?? null);

        $empty = [
            'period' => $this->buildPeriodMeta($from, $to),
            'filters' => [
                'student_id'           => $this->intOrNull($params['student_id'] ?? null),
                'exam_session_id'      => $this->intOrNull($params['exam_session_id'] ?? null),
                'grade'                => $this->intOrNull($params['grade'] ?? null),
                'field'                => $this->trimOrNull($params['field'] ?? null),
                'subject'              => $subjectFilter,
                'ref_type'             => $refTypeFilter,
                'ref_group'            => $refGroupFilter,
                'exclude_bug_reported' => $excludeBugReported,
            ],
            'buckets'              => $this->emptyDifficultyBuckets(),
            'by_lesson_difficulty' => [],
            'subtopics'            => [],
            'diagnostic'           => self::classifyDifficultyProfile($this->emptyDifficultyBuckets()),
            'quality_summary'      => [
                'sheets_count'             => 0,
                'unique_students'          => 0,
                'total_graded_units'       => 0,
                'excluded_units'           => 0,
                'no_key_units'             => 0,
                'bug_reported_units'       => 0,
                'buggy_units'              => 0,
                'missing_difficulty_units' => 0,
                'filtered_out_bug_units'   => 0,
            ],
            'cross_tabs' => [
                'by_teacher_mark_tag'            => [],
                'notebook_recovery_by_difficulty' => null,
            ],
        ];

        $loaded = $this->loadGradedUnits($params, $from, $to);
        if ($loaded['units'] === [] && $loaded['quality']['sheets_count'] === 0) {
            return $empty;
        }

        $bucketCounts = [
            'easy'    => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
            'medium'  => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
            'hard'    => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
            'unknown' => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
        ];
        $lessonDiffCounts = [];
        $subtopicBuckets = [];
        $filteredOutBugUnits = 0;

        $includedUnits = [];
        foreach ($loaded['units'] as $u) {
            if ($excludeBugReported && ($u['has_bug_report'] || $u['is_buggy'])) {
                $filteredOutBugUnits++;
                continue;
            }
            if ($subjectFilter !== null && !$this->matchesSubject($u['canonical_lesson'], $subjectFilter, $u['student_field'])) {
                continue;
            }
            if ($refTypeFilter !== null && $u['primary_ref_type'] !== $refTypeFilter) {
                continue;
            }
            if ($refGroupFilter !== null && $u['ref_group']['key'] !== $refGroupFilter) {
                continue;
            }

            $includedUnits[] = $u;
            $bucket = $u['difficulty_bucket'];
            $outcome = $u['outcome'];
            $bucketCounts[$bucket][$outcome]++;

            $lesson = $u['canonical_lesson'];
            if (!isset($lessonDiffCounts[$lesson])) {
                $lessonDiffCounts[$lesson] = [
                    'easy'    => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
                    'medium'  => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
                    'hard'    => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
                    'unknown' => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
                ];
            }
            $lessonDiffCounts[$lesson][$bucket][$outcome]++;

            if ($u['subject1'] !== null && $u['subject1'] !== '') {
                $stKey = $lesson . "\0" . ($u['subject0'] ?? '') . "\0" . $u['subject1'];
                if (!isset($subtopicBuckets[$stKey])) {
                    $subtopicBuckets[$stKey] = [
                        'lesson'           => $lesson,
                        'subject0'         => $u['subject0'],
                        'subject1'         => $u['subject1'],
                        'correct'          => 0,
                        'wrong'            => 0,
                        'blank'            => 0,
                        'difficulty_mix'   => ['easy' => 0, 'medium' => 0, 'hard' => 0, 'unknown' => 0],
                    ];
                }
                $subtopicBuckets[$stKey][$outcome]++;
                $subtopicBuckets[$stKey]['difficulty_mix'][$bucket]++;
            }
        }

        $buckets = [];
        foreach (['easy', 'medium', 'hard', 'unknown'] as $key) {
            $c = $bucketCounts[$key];
            $buckets[$key] = [
                'bucket' => $key,
                'label'  => self::DIFFICULTY_LABELS[$key],
            ] + self::buildMetrics($c['correct'], $c['wrong'], $c['blank']);
        }

        $byLesson = [];
        foreach ($lessonDiffCounts as $lesson => $diffMap) {
            $rowBuckets = [];
            $totC = 0;
            $totW = 0;
            $totB = 0;
            foreach (['easy', 'medium', 'hard', 'unknown'] as $key) {
                $c = $diffMap[$key];
                $totC += $c['correct'];
                $totW += $c['wrong'];
                $totB += $c['blank'];
                $rowBuckets[$key] = self::buildMetrics($c['correct'], $c['wrong'], $c['blank']);
            }
            $byLesson[] = [
                'subject' => $lesson,
                'overall' => self::buildMetrics($totC, $totW, $totB),
                'buckets' => $rowBuckets,
            ];
        }
        usort($byLesson, static fn (array $a, array $b): int => (int) $b['overall']['total'] <=> (int) $a['overall']['total'] ?: strcmp($a['subject'], $b['subject']));

        $subtopics = [];
        foreach ($subtopicBuckets as $sb) {
            $metrics = self::buildMetrics($sb['correct'], $sb['wrong'], $sb['blank']);
            if ($metrics['total'] < 3) {
                continue;
            }
            $subtopics[] = [
                'lesson'         => $sb['lesson'],
                'subject0'       => $sb['subject0'],
                'subject1'       => $sb['subject1'],
                'difficulty_mix' => $sb['difficulty_mix'],
            ] + $metrics;
        }
        usort($subtopics, static function (array $a, array $b): int {
            $pa = $a['konkur_pct'] ?? 999.0;
            $pb = $b['konkur_pct'] ?? 999.0;
            return $pa <=> $pb ?: ((int) $b['total'] <=> (int) $a['total']);
        });
        $subtopics = array_slice($subtopics, 0, 25);

        $teacherMarksCrossTab = $this->buildTeacherMarkDifficultyCrossTab($includedUnits);
        $notebookRecovery = $this->buildNotebookRecoveryByDifficulty($params, $from, $to);

        $quality = $loaded['quality'];
        $quality['filtered_out_bug_units'] = $filteredOutBugUnits;

        return [
            'period'               => $empty['period'],
            'filters'              => $empty['filters'],
            'buckets'              => $buckets,
            'by_lesson_difficulty' => $byLesson,
            'subtopics'            => $subtopics,
            'diagnostic'           => self::classifyDifficultyProfile($buckets),
            'quality_summary'      => $quality,
            'cross_tabs'           => [
                'by_teacher_mark_tag'             => $teacherMarksCrossTab,
                'notebook_recovery_by_difficulty' => $notebookRecovery,
            ],
        ];
    }

    /**
     * Performance breakdown by aggregated reference groups, exact reference types,
     * Jalali year buckets, and Lernito popularity (`num_of_expand`) buckets.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function referenceBreakdown(array $params = []): array
    {
        [$from, $to] = $this->resolveDateRange($params['from'] ?? null, $params['to'] ?? null, $params);
        $excludeBugReported = $this->parseBool($params['exclude_bug_reported'] ?? false);
        $subjectFilter = $this->trimOrNull($params['subject'] ?? null);

        $loaded = $this->loadGradedUnits($params, $from, $to);

        $byGroup = [];
        $byType = [];
        $byYear = [];
        $byExpand = [];

        foreach ($loaded['units'] as $u) {
            if ($excludeBugReported && ($u['has_bug_report'] || $u['is_buggy'])) {
                continue;
            }
            if ($subjectFilter !== null && !$this->matchesSubject($u['canonical_lesson'], $subjectFilter, $u['student_field'])) {
                continue;
            }
            $outcome = $u['outcome'];
            $diffNum = $u['difficulty'];

            // Group bucket
            $gKey = $u['ref_group']['key'];
            if (!isset($byGroup[$gKey])) {
                $byGroup[$gKey] = [
                    'group'    => $gKey,
                    'label'    => $u['ref_group']['label'],
                    'correct'  => 0,
                    'wrong'    => 0,
                    'blank'    => 0,
                    'diff_sum' => 0,
                    'diff_n'   => 0,
                    'types'    => [],
                ];
            }
            $byGroup[$gKey][$outcome]++;
            if ($diffNum !== null) {
                $byGroup[$gKey]['diff_sum'] += $diffNum;
                $byGroup[$gKey]['diff_n']++;
            }
            if ($u['primary_ref_type'] !== null) {
                $byGroup[$gKey]['types'][$u['primary_ref_type']] = true;
            }

            // Exact type bucket
            $tKey = $u['primary_ref_type'] ?? 'نامشخص';
            if (!isset($byType[$tKey])) {
                $byType[$tKey] = [
                    'ref_type' => $u['primary_ref_type'],
                    'label'    => $tKey,
                    'group'    => $gKey,
                    'correct'  => 0,
                    'wrong'    => 0,
                    'blank'    => 0,
                    'diff_sum' => 0,
                    'diff_n'   => 0,
                ];
            }
            $byType[$tKey][$outcome]++;
            if ($diffNum !== null) {
                $byType[$tKey]['diff_sum'] += $diffNum;
                $byType[$tKey]['diff_n']++;
            }

            // Year bucket
            $yKey = self::mapYearBucket($u['primary_ref_year']);
            if (!isset($byYear[$yKey])) {
                $byYear[$yKey] = [
                    'year_bucket' => $yKey,
                    'label'       => self::YEAR_BUCKET_LABELS[$yKey],
                    'correct'     => 0,
                    'wrong'       => 0,
                    'blank'       => 0,
                    'diff_sum'    => 0,
                    'diff_n'      => 0,
                ];
            }
            $byYear[$yKey][$outcome]++;
            if ($diffNum !== null) {
                $byYear[$yKey]['diff_sum'] += $diffNum;
                $byYear[$yKey]['diff_n']++;
            }

            // Expand/popularity bucket
            $eKey = self::mapExpandBucket($u['num_of_expand']);
            if (!isset($byExpand[$eKey])) {
                $byExpand[$eKey] = [
                    'expand_bucket' => $eKey,
                    'label'         => self::EXPAND_BUCKET_LABELS[$eKey],
                    'correct'       => 0,
                    'wrong'         => 0,
                    'blank'         => 0,
                    'diff_sum'      => 0,
                    'diff_n'        => 0,
                ];
            }
            $byExpand[$eKey][$outcome]++;
            if ($diffNum !== null) {
                $byExpand[$eKey]['diff_sum'] += $diffNum;
                $byExpand[$eKey]['diff_n']++;
            }
        }

        $groupRows = [];
        foreach ($byGroup as $g) {
            $types = array_keys($g['types']);
            sort($types);
            $groupRows[] = [
                'group'                => $g['group'],
                'label'                => $g['label'],
                'avg_difficulty_index' => $g['diff_n'] > 0 ? round($g['diff_sum'] / $g['diff_n'], 2) : null,
                'ref_types'            => $types,
            ] + self::buildMetrics($g['correct'], $g['wrong'], $g['blank']);
        }
        usort($groupRows, static fn (array $a, array $b): int => (int) $b['total'] <=> (int) $a['total']);

        $typeRows = [];
        foreach ($byType as $t) {
            $typeRows[] = [
                'ref_type'             => $t['ref_type'],
                'label'                => $t['label'],
                'group'                => $t['group'],
                'avg_difficulty_index' => $t['diff_n'] > 0 ? round($t['diff_sum'] / $t['diff_n'], 2) : null,
            ] + self::buildMetrics($t['correct'], $t['wrong'], $t['blank']);
        }
        usort($typeRows, static fn (array $a, array $b): int => (int) $b['total'] <=> (int) $a['total']);

        $yearOrder = ['1402_plus', '1399_1401', 'before_1399', 'unknown'];
        $yearRows = [];
        foreach ($yearOrder as $yk) {
            if (!isset($byYear[$yk])) {
                continue;
            }
            $y = $byYear[$yk];
            $yearRows[] = [
                'year_bucket'          => $y['year_bucket'],
                'label'                => $y['label'],
                'avg_difficulty_index' => $y['diff_n'] > 0 ? round($y['diff_sum'] / $y['diff_n'], 2) : null,
            ] + self::buildMetrics($y['correct'], $y['wrong'], $y['blank']);
        }

        $expandOrder = ['high', 'medium', 'low', 'unknown'];
        $expandRows = [];
        foreach ($expandOrder as $ek) {
            if (!isset($byExpand[$ek])) {
                continue;
            }
            $e = $byExpand[$ek];
            $expandRows[] = [
                'expand_bucket'        => $e['expand_bucket'],
                'label'                => $e['label'],
                'avg_difficulty_index' => $e['diff_n'] > 0 ? round($e['diff_sum'] / $e['diff_n'], 2) : null,
            ] + self::buildMetrics($e['correct'], $e['wrong'], $e['blank']);
        }

        return [
            'period'               => $this->buildPeriodMeta($from, $to),
            'filters'              => [
                'student_id'           => $this->intOrNull($params['student_id'] ?? null),
                'exam_session_id'      => $this->intOrNull($params['exam_session_id'] ?? null),
                'grade'                => $this->intOrNull($params['grade'] ?? null),
                'field'                => $this->trimOrNull($params['field'] ?? null),
                'subject'              => $subjectFilter,
                'exclude_bug_reported' => $excludeBugReported,
            ],
            'by_group'             => $groupRows,
            'by_type'              => $typeRows,
            'by_year_bucket'       => $yearRows,
            'by_popularity_bucket' => $expandRows,
            'quality_summary'      => $loaded['quality'],
        ];
    }

    /**
     * Difficulty & reference profile for a single exam session or Lernito shelf.
     * When `exam_session_id` has an applied sheet, computes difficulty-adjusted
     * expected Konkur percentage and residual against the rest of the cohort.
     *
     * @param array<string, mixed> $params Must contain `exam_session_id` or `shelf_id`
     * @return array<string, mixed>
     */
    public function shelfDifficultyProfile(array $params): array
    {
        $sessionId = $this->intOrNull($params['exam_session_id'] ?? null);
        $shelfId = $this->intOrNull($params['shelf_id'] ?? null);

        if ($sessionId === null && $shelfId === null) {
            throw new ApiException('ارسال exam_session_id یا shelf_id الزامی است.', 422, 'VALIDATION_ERROR');
        }

        $db = $this->db();
        $session = null;
        $shelf = null;

        if ($sessionId !== null) {
            if (!$this->tableExists('exam_sessions')) {
                throw new ApiException('جلسه آزمون یافت نشد.', 404, 'NOT_FOUND');
            }
            $stmt = $db->prepare(
                'SELECT id, student_id, shelf_id, exam_date, shelf_name_snapshot, total_questions
                   FROM exam_sessions WHERE id = :id LIMIT 1'
            );
            $stmt->execute([':id' => $sessionId]);
            $session = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($session === null) {
                throw new ApiException('جلسه آزمون یافت نشد.', 404, 'NOT_FOUND');
            }
            $shelfId = (int) $session['shelf_id'];
        }

        if ($shelfId !== null && $this->tableExists('lernito_shelves')) {
            $nameCol = $this->hasCol('lernito_shelves', 'display_name')
                ? "COALESCE(NULLIF(display_name, ''), name)"
                : 'name';
            $stmt = $db->prepare(
                "SELECT id, lernito_id, account, {$nameCol} AS shelf_name, record_count
                   FROM lernito_shelves WHERE id = :id LIMIT 1"
            );
            $stmt->execute([':id' => $shelfId]);
            $shelf = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($shelf === null && $session === null) {
                throw new ApiException('شلف لرنیتو یافت نشد.', 404, 'NOT_FOUND');
            }
        }

        $unitDescriptors = $this->loadUnitsForProfile($sessionId, $shelfId);

        $diffDist = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'unknown' => 0];
        $refGroupDist = [];
        $diffSum = 0;
        $diffN = 0;
        $bugReportedCount = 0;
        $buggyCount = 0;

        foreach ($unitDescriptors as $ud) {
            $bucket = self::mapDifficultyBucket($ud['difficulty']);
            $diffDist[$bucket]++;
            if ($ud['difficulty'] !== null) {
                $diffSum += $ud['difficulty'];
                $diffN++;
            }
            $rg = self::mapRefGroup($ud['primary_ref_type'], $ud['primary_ref_kind']);
            if (!isset($refGroupDist[$rg['key']])) {
                $refGroupDist[$rg['key']] = [
                    'group' => $rg['key'],
                    'label' => $rg['label'],
                    'count' => 0,
                ];
            }
            $refGroupDist[$rg['key']]['count']++;
            if ($ud['has_bug_report']) {
                $bugReportedCount++;
            }
            if ($ud['is_buggy']) {
                $buggyCount++;
            }
        }

        $totalUnits = count($unitDescriptors);
        $diffIndex = $diffN > 0 ? round($diffSum / $diffN, 2) : null;
        $difficultyShare = [];
        foreach (['easy', 'medium', 'hard', 'unknown'] as $k) {
            $difficultyShare[$k] = [
                'bucket'  => $k,
                'label'   => self::DIFFICULTY_LABELS[$k],
                'count'   => $diffDist[$k],
                'percent' => $totalUnits > 0 ? round(($diffDist[$k] / $totalUnits) * 100.0, 1) : 0.0,
            ];
        }

        $refGroupList = array_values(array_map(static function (array $r) use ($totalUnits): array {
            $r['percent'] = $totalUnits > 0 ? round(($r['count'] / $totalUnits) * 100.0, 1) : 0.0;
            return $r;
        }, $refGroupDist));
        usort($refGroupList, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $sessionPerformance = null;
        if ($sessionId !== null && $this->tableExists('exam_answer_sheets')) {
            $breakdown = $this->difficultyBreakdown([
                'exam_session_id' => $sessionId,
                'from'            => '2000-01-01',
                'to'              => '2099-12-31',
                'unbounded'       => true,
            ]);
            if ($breakdown['quality_summary']['sheets_count'] > 0) {
                $totC = 0;
                $totW = 0;
                $totB = 0;
                foreach ($breakdown['buckets'] as $b) {
                    $totC += (int) $b['correct'];
                    $totW += (int) $b['wrong'];
                    $totB += (int) $b['blank'];
                }
                $actual = self::buildMetrics($totC, $totW, $totB);
                $baseline = $this->computeCohortExpectedPct($sessionId, $breakdown['buckets']);

                $sessionPerformance = [
                    'overall'             => $actual,
                    'buckets'             => $breakdown['buckets'],
                    'diagnostic'          => $breakdown['diagnostic'],
                    'cohort_expected_pct' => $baseline['expected_pct'],
                    'residual_pct'        => $baseline['expected_pct'] !== null && $actual['konkur_pct'] !== null
                        ? round((float) $actual['konkur_pct'] - (float) $baseline['expected_pct'], 2)
                        : null,
                    'baseline_sample_n'   => $baseline['sample_n'],
                    'comparison_note_fa'  => $baseline['note_fa'],
                ];
            }
        }

        return [
            'exam_session' => $session !== null ? [
                'id'               => (int) $session['id'],
                'student_id'       => (int) $session['student_id'],
                'exam_date'        => (string) $session['exam_date'],
                'exam_date_jalali' => $this->jalali((string) $session['exam_date']),
                'shelf_name'       => (string) ($session['shelf_name_snapshot'] ?? ''),
            ] : null,
            'shelf' => $shelf !== null ? [
                'id'           => (int) $shelf['id'],
                'lernito_id'   => (string) ($shelf['lernito_id'] ?? ''),
                'account'      => (string) ($shelf['account'] ?? ''),
                'shelf_name'   => (string) ($shelf['shelf_name'] ?? ''),
                'record_count' => (int) ($shelf['record_count'] ?? 0),
            ] : null,
            'profile' => [
                'total_units'        => $totalUnits,
                'difficulty_index'   => $diffIndex,
                'difficulty_label'   => self::difficultyIndexLabel($diffIndex),
                'difficulty_scale'   => '0=آسان، 2=متوسط، 4=سخت',
                'difficulty_mix'     => $difficultyShare,
                'ref_groups'         => $refGroupList,
                'bug_reported_count' => $bugReportedCount,
                'buggy_count'        => $buggyCount,
            ],
            'session_performance' => $sessionPerformance,
        ];
    }

    public static function difficultyIndexLabel(?float $index): string
    {
        if ($index === null) {
            return 'نامشخص';
        }
        if ($index < 1.3) {
            return 'آسان';
        }
        if ($index <= 2.2) {
            return 'متوسط';
        }
        if ($index <= 2.8) {
            return 'نسبتاً دشوار';
        }
        return 'دشوار';
    }

    // --------------------------------------------------------- Internal loaders

    /**
     * Load applied graded units enriched with Lernito per-unit metadata.
     *
     * @param array<string, mixed> $params
     * @return array{
     *   units: array<int, array<string, mixed>>,
     *   quality: array<string, int>
     * }
     */
    private function loadGradedUnits(array $params, string $from, string $to): array
    {
        $quality = [
            'sheets_count'             => 0,
            'unique_students'          => 0,
            'total_graded_units'       => 0,
            'excluded_units'           => 0,
            'no_key_units'             => 0,
            'bug_reported_units'       => 0,
            'buggy_units'              => 0,
            'missing_difficulty_units' => 0,
        ];

        if (
            !$this->tableExists('exam_answer_sheets')
            || !$this->tableExists('exam_sessions')
            || !$this->tableExists('lernito_questions')
        ) {
            return ['units' => [], 'quality' => $quality];
        }

        $db = $this->db();
        $hasStudents = $this->tableExists('students');
        $studentJoin = $hasStudents ? 'INNER JOIN students s ON s.id = es.student_id' : '';
        $studentCols = $hasStudents ? 's.field AS student_field, s.grade AS student_grade' : 'NULL AS student_field, NULL AS student_grade';

        $where = ["eas.status = 'applied'"];
        $bind = [];

        $sessionId = $this->intOrNull($params['exam_session_id'] ?? null);
        if ($sessionId !== null) {
            $where[] = 'eas.exam_session_id = :exam_session_id';
            $bind[':exam_session_id'] = $sessionId;
        } else {
            $where[] = 'es.exam_date BETWEEN :from AND :to';
            $bind[':from'] = $from;
            $bind[':to'] = $to;
        }

        $excludeSessionId = $this->intOrNull($params['exclude_exam_session_id'] ?? null);
        if ($excludeSessionId !== null) {
            $where[] = 'eas.exam_session_id <> :exclude_session_id';
            $bind[':exclude_session_id'] = $excludeSessionId;
        }

        $studentId = $this->intOrNull($params['student_id'] ?? null);
        if ($studentId !== null) {
            $where[] = 'eas.student_id = :student_id';
            $bind[':student_id'] = $studentId;
        }

        if (is_array($params['allowed_student_ids'] ?? null)) {
            $allowedIds = array_values(array_unique(array_filter(
                array_map('intval', $params['allowed_student_ids']),
                static fn (int $id): bool => $id > 0
            )));
            if ($allowedIds === []) {
                $where[] = '1 = 0';
            } else {
                $phs = [];
                foreach ($allowedIds as $idx => $sid) {
                    $ph = ":allowed_sid_{$idx}";
                    $phs[] = $ph;
                    $bind[$ph] = $sid;
                }
                $where[] = 'eas.student_id IN (' . implode(', ', $phs) . ')';
            }
        }

        if ($hasStudents) {
            $grade = $this->intOrNull($params['grade'] ?? null);
            if ($grade !== null) {
                $where[] = 's.grade = :grade';
                $bind[':grade'] = $grade;
            }
            $field = $this->trimOrNull($params['field'] ?? null);
            if ($field !== null) {
                $where[] = 's.field = :field';
                $bind[':field'] = $field;
            }
        }

        $whereSql = implode(' AND ', $where);
        $limit = self::MAX_SHEETS_SCAN;

        $stmt = $db->prepare(
            "SELECT eas.exam_session_id, eas.student_id, es.exam_date, eas.grading_json, {$studentCols}
               FROM exam_answer_sheets eas
               INNER JOIN exam_sessions es ON es.id = eas.exam_session_id
               {$studentJoin}
              WHERE {$whereSql}
              ORDER BY es.exam_date DESC, eas.exam_session_id DESC
              LIMIT {$limit}"
        );
        $stmt->execute($bind);
        $sheets = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($sheets === []) {
            return ['units' => [], 'quality' => $quality];
        }

        $rawUnits = [];
        $questionIds = [];
        $uniqueStudents = [];

        foreach ($sheets as $sheet) {
            $quality['sheets_count']++;
            $sid = (int) $sheet['student_id'];
            $uniqueStudents[$sid] = true;

            $grading = json_decode((string) ($sheet['grading_json'] ?? ''), true);
            if (!is_array($grading) || !is_array($grading['per_question'] ?? null)) {
                continue;
            }

            foreach ($grading['per_question'] as $pq) {
                if (!is_array($pq)) {
                    continue;
                }
                $outcome = (string) ($pq['outcome'] ?? '');
                if ($outcome === 'excluded') {
                    $quality['excluded_units']++;
                    continue;
                }
                if ($outcome === 'no_key') {
                    $quality['no_key_units']++;
                    continue;
                }
                if (!in_array($outcome, ['correct', 'wrong', 'blank'], true)) {
                    continue;
                }

                $qid = trim((string) ($pq['question_id'] ?? ''));
                if ($qid !== '') {
                    $questionIds[$qid] = true;
                }
                $subPartIdx = array_key_exists('sub_part_index', $pq) && $pq['sub_part_index'] !== null
                    ? (int) $pq['sub_part_index']
                    : null;

                $rawUnits[] = [
                    'exam_session_id'  => (int) $sheet['exam_session_id'],
                    'student_id'       => $sid,
                    'student_field'    => isset($sheet['student_field']) ? (string) $sheet['student_field'] : null,
                    'exam_date'        => (string) $sheet['exam_date'],
                    'question_id'      => $qid,
                    'sub_part_index'   => $subPartIdx,
                    'unit_key'         => $subPartIdx === null ? 'single' : 'part:' . $subPartIdx,
                    'outcome'          => $outcome,
                    'canonical_lesson' => $this->trimOrNull($pq['canonical_lesson'] ?? null),
                    'raw_lesson'       => $this->trimOrNull($pq['lesson'] ?? null),
                ];
            }
        }

        $quality['unique_students'] = count($uniqueStudents);
        $metaMap = $this->loadQuestionMetadataMap(array_keys($questionIds));

        $enriched = [];
        foreach ($rawUnits as $ru) {
            $qid = $ru['question_id'];
            $partIdx = $ru['sub_part_index'] ?? 0;
            $qMeta = $qid !== '' ? ($metaMap[$qid] ?? null) : null;
            $pMeta = is_array($qMeta) ? ($qMeta['parts'][$partIdx] ?? null) : null;

            // Prefer exact per-part difficulty; fall back to parent difficulty.
            $difficulty = ($pMeta !== null && $pMeta['difficulty'] !== null)
                ? (int) $pMeta['difficulty']
                : ($qMeta !== null && $qMeta['difficulty'] !== null ? (int) $qMeta['difficulty'] : null);

            $isBuggy = $qMeta !== null ? (bool) $qMeta['is_buggy'] : false;
            $hasBugReport = $qMeta !== null ? (bool) $qMeta['has_bug_report'] : false;
            if ($difficulty === null) {
                $quality['missing_difficulty_units']++;
            }
            if ($isBuggy) {
                $quality['buggy_units']++;
            }
            if ($hasBugReport) {
                $quality['bug_reported_units']++;
            }

            $lessonRaw = $ru['canonical_lesson']
                ?? $ru['raw_lesson']
                ?? ($pMeta['lesson'] ?? null)
                ?? ($qMeta['primary_lesson'] ?? null);
            $canonicalLesson = $ru['canonical_lesson'] ?? $this->canonicalLesson($lessonRaw, $ru['student_field']);

            $refKind = $qMeta['primary_ref_kind'] ?? null;
            $refType = $qMeta['primary_ref_type'] ?? null;
            $refYear = $qMeta['primary_ref_year'] ?? null;

            $enriched[] = [
                'exam_session_id'   => $ru['exam_session_id'],
                'student_id'        => $ru['student_id'],
                'student_field'     => $ru['student_field'],
                'exam_date'         => $ru['exam_date'],
                'question_id'       => $qid,
                'sub_part_index'    => $ru['sub_part_index'],
                'unit_key'          => $ru['unit_key'],
                'outcome'           => $ru['outcome'],
                'canonical_lesson'  => $canonicalLesson,
                'difficulty'        => $difficulty,
                'difficulty_bucket' => self::mapDifficultyBucket($difficulty),
                'primary_ref_kind'  => $refKind,
                'primary_ref_type'  => $refType,
                'primary_ref_year'  => $refYear,
                'ref_group'         => self::mapRefGroup($refType, $refKind),
                'is_buggy'          => $isBuggy,
                'has_bug_report'    => $hasBugReport,
                'num_of_expand'     => $qMeta['num_of_expand'] ?? null,
                'subject0'          => $pMeta['subject'] ?? ($qMeta['primary_subject'] ?? null),
                'subject1'          => $pMeta['subject1'] ?? null,
            ];
        }

        $quality['total_graded_units'] = count($enriched);
        return ['units' => $enriched, 'quality' => $quality];
    }

    /**
     * Batch-load Lernito analytics metadata (using migration 047 columns when present,
     * falling back safely to JSON extraction when migration 047 is absent).
     *
     * @param array<int, string> $lernitoIds
     * @return array<string, array<string, mixed>>
     */
    private function loadQuestionMetadataMap(array $lernitoIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            $lernitoIds
        ), static fn (string $v): bool => $v !== '')));
        if ($clean === [] || !$this->tableExists('lernito_questions')) {
            return [];
        }

        $db = $this->db();
        $hasQ047 = $this->hasCol('lernito_questions', 'primary_ref_type')
            && $this->hasCol('lernito_questions', 'has_bug_report')
            && $this->hasCol('lernito_questions', 'num_of_expand');
        $hasParts = $this->tableExists('lernito_question_parts');
        $hasP047 = $hasParts
            && $this->hasCol('lernito_question_parts', 'difficulty')
            && $this->hasCol('lernito_question_parts', 'subject1');

        $map = [];
        foreach (array_chunk($clean, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            if ($hasQ047) {
                $stmt = $db->prepare(
                    "SELECT id, lernito_id, difficulty, primary_lesson, primary_subject,
                            primary_ref_kind, primary_ref_type, primary_ref_year,
                            is_buggy, has_bug_report, num_of_expand
                       FROM lernito_questions
                      WHERE lernito_id IN ({$placeholders})"
                );
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $lid = (string) $row['lernito_id'];
                    $map[$lid] = [
                        'id'               => (int) $row['id'],
                        'difficulty'       => $row['difficulty'] !== null ? (int) $row['difficulty'] : null,
                        'primary_lesson'   => $row['primary_lesson'] !== null ? (string) $row['primary_lesson'] : null,
                        'primary_subject'  => $row['primary_subject'] !== null ? (string) $row['primary_subject'] : null,
                        'primary_ref_kind' => $row['primary_ref_kind'] !== null ? (string) $row['primary_ref_kind'] : null,
                        'primary_ref_type' => $row['primary_ref_type'] !== null ? (string) $row['primary_ref_type'] : null,
                        'primary_ref_year' => $row['primary_ref_year'] !== null ? (int) $row['primary_ref_year'] : null,
                        'is_buggy'         => ((int) ($row['is_buggy'] ?? 0)) === 1,
                        'has_bug_report'   => ((int) ($row['has_bug_report'] ?? 0)) === 1,
                        'num_of_expand'    => $row['num_of_expand'] !== null ? (int) $row['num_of_expand'] : null,
                        'parts'            => [],
                    ];
                }
            } else {
                // Pre-migration 047 fallback: read minimal fields + raw_json
                $hasRawJson = $this->hasCol('lernito_questions', 'raw_json');
                $rawCol = $hasRawJson ? ', raw_json' : '';
                $stmt = $db->prepare(
                    "SELECT id, lernito_id, difficulty, primary_lesson, primary_subject{$rawCol}
                       FROM lernito_questions
                      WHERE lernito_id IN ({$placeholders})"
                );
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $lid = (string) $row['lernito_id'];
                    $extracted = ['question' => [], 'parts' => []];
                    if ($hasRawJson && is_string($row['raw_json'] ?? null)) {
                        $decoded = json_decode((string) $row['raw_json'], true);
                        if (is_array($decoded)) {
                            $extracted = QuestionNormalizer::extractAnalyticsMetadata($decoded);
                        }
                    }
                    $qMeta = $extracted['question'];
                    $parts = [];
                    foreach ($extracted['parts'] as $pm) {
                        $parts[(int) $pm['part_index']] = [
                            'difficulty' => $pm['difficulty'],
                            'lesson'     => null,
                            'subject'    => null,
                            'subject1'   => $pm['subject1'],
                        ];
                    }
                    $map[$lid] = [
                        'id'               => (int) $row['id'],
                        'difficulty'       => $row['difficulty'] !== null ? (int) $row['difficulty'] : ($qMeta['difficulty'] ?? null),
                        'primary_lesson'   => $row['primary_lesson'] !== null ? (string) $row['primary_lesson'] : null,
                        'primary_subject'  => $row['primary_subject'] !== null ? (string) $row['primary_subject'] : null,
                        'primary_ref_kind' => $qMeta['primary_ref_kind'] ?? null,
                        'primary_ref_type' => $qMeta['primary_ref_type'] ?? null,
                        'primary_ref_year' => $qMeta['primary_ref_year'] ?? null,
                        'is_buggy'         => ((int) ($qMeta['is_buggy'] ?? 0)) === 1,
                        'has_bug_report'   => ((int) ($qMeta['has_bug_report'] ?? 0)) === 1,
                        'num_of_expand'    => $qMeta['num_of_expand'] ?? null,
                        'parts'            => $parts,
                    ];
                }
            }
        }

        if ($hasParts && $hasP047 && $map !== []) {
            $dbIdToLid = [];
            foreach ($map as $lid => $entry) {
                $dbIdToLid[(int) $entry['id']] = $lid;
            }
            foreach (array_chunk(array_keys($dbIdToLid), 400) as $idChunk) {
                $placeholders = implode(',', array_fill(0, count($idChunk), '?'));
                $pStmt = $db->prepare(
                    "SELECT question_id, part_index, difficulty, lesson, subject, subject1
                       FROM lernito_question_parts
                      WHERE question_id IN ({$placeholders})"
                );
                $pStmt->execute($idChunk);
                foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $prow) {
                    $lid = $dbIdToLid[(int) $prow['question_id']] ?? null;
                    if ($lid === null) {
                        continue;
                    }
                    $map[$lid]['parts'][(int) $prow['part_index']] = [
                        'difficulty' => $prow['difficulty'] !== null ? (int) $prow['difficulty'] : null,
                        'lesson'     => $prow['lesson'] !== null ? (string) $prow['lesson'] : null,
                        'subject'    => $prow['subject'] !== null ? (string) $prow['subject'] : null,
                        'subject1'   => $prow['subject1'] !== null ? (string) $prow['subject1'] : null,
                    ];
                }
            }
        }

        return $map;
    }

    /**
     * Load unit-level descriptors for a session snapshot or Lernito shelf.
     *
     * @return array<int, array{difficulty: ?int, primary_ref_kind: ?string, primary_ref_type: ?string, is_buggy: bool, has_bug_report: bool}>
     */
    private function loadUnitsForProfile(?int $sessionId, ?int $shelfId): array
    {
        $db = $this->db();
        $records = [];
        if ($sessionId !== null && $this->tableExists('exam_session_questions')) {
            $stmt = $db->prepare(
                'SELECT position, question_lernito_id, doc_type, sub_parts_json
                   FROM exam_session_questions
                  WHERE exam_session_id = :sid
                  ORDER BY position ASC'
            );
            $stmt->execute([':sid' => $sessionId]);
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($shelfId !== null && $this->tableExists('lernito_shelf_questions')) {
            $stmt = $db->prepare(
                'SELECT position, question_lernito_id, doc_type, sub_parts_json
                   FROM lernito_shelf_questions
                  WHERE shelf_id = :sid
                  ORDER BY position ASC'
            );
            $stmt->execute([':sid' => $shelfId]);
            $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        if ($records === [] || !$this->tableExists('lernito_questions')) {
            return [];
        }

        $qids = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['question_lernito_id'] ?? '')),
            $records
        ), static fn (string $v): bool => $v !== '')));

        if ($qids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($qids), '?'));
        $qStmt = $db->prepare(
            "SELECT id, lernito_id, question_type, is_multipart, is_descriptive, difficulty,
                    question_html, choices_json, sub_questions_json, topics_json,
                    primary_segment, primary_group, primary_grade, primary_lesson, primary_chapter, primary_subject
               FROM lernito_questions
              WHERE lernito_id IN ({$placeholders})"
        );
        $qStmt->execute($qids);
        $questionsById = [];
        foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lid = (string) $row['lernito_id'];
            $row['parts'] = [];
            $questionsById[$lid] = $row;
        }

        $metaMap = $this->loadQuestionMetadataMap($qids);
        if ($this->tableExists('lernito_question_parts')) {
            $dbIds = array_map(static fn (array $r): int => (int) $r['id'], $questionsById);
            if ($dbIds !== []) {
                $pPh = implode(',', array_fill(0, count($dbIds), '?'));
                $pStmt = $db->prepare(
                    "SELECT question_id, part_index, part_type, is_descriptive,
                            segment, grade, group_name, lesson, chapter, subject, topics_json
                       FROM lernito_question_parts
                      WHERE question_id IN ({$pPh})
                      ORDER BY part_index ASC"
                );
                $pStmt->execute(array_values($dbIds));
                $idToLid = [];
                foreach ($questionsById as $lid => $qr) {
                    $idToLid[(int) $qr['id']] = $lid;
                }
                foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $prow) {
                    $lid = $idToLid[(int) $prow['question_id']] ?? null;
                    if ($lid !== null) {
                        $questionsById[$lid]['parts'][] = $prow;
                    }
                }
            }
        }

        $expanded = EffectiveQuestionUnits::effectiveUnits($records, $questionsById);
        $out = [];
        foreach ($expanded['units'] as $unit) {
            $qid = (string) $unit['question_id'];
            $partIdx = $unit['sub_part_index'] !== null ? (int) $unit['sub_part_index'] : 0;
            $qMeta = $metaMap[$qid] ?? null;
            $pMeta = is_array($qMeta) ? ($qMeta['parts'][$partIdx] ?? null) : null;
            $difficulty = ($pMeta !== null && $pMeta['difficulty'] !== null)
                ? (int) $pMeta['difficulty']
                : ($qMeta !== null && $qMeta['difficulty'] !== null ? (int) $qMeta['difficulty'] : null);

            $out[] = [
                'difficulty'       => $difficulty,
                'primary_ref_kind' => $qMeta['primary_ref_kind'] ?? null,
                'primary_ref_type' => $qMeta['primary_ref_type'] ?? null,
                'is_buggy'         => $qMeta !== null ? (bool) $qMeta['is_buggy'] : false,
                'has_bug_report'   => $qMeta !== null ? (bool) $qMeta['has_bug_report'] : false,
            ];
        }

        return $out;
    }

    /**
     * Compute cohort expected Konkur percentage weighted by the target session's difficulty mix.
     * Excludes the target session itself so comparison stays leak-free.
     *
     * @param array<string, array<string, mixed>> $targetBuckets
     * @return array{expected_pct: ?float, sample_n: int, note_fa: string}
     */
    private function computeCohortExpectedPct(int $excludeSessionId, array $targetBuckets): array
    {
        $baseline = $this->loadGradedUnits([
            'exclude_exam_session_id' => $excludeSessionId,
        ], '2000-01-01', '2099-12-31');

        $counts = [
            'easy'    => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
            'medium'  => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
            'hard'    => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
            'unknown' => ['correct' => 0, 'wrong' => 0, 'blank' => 0],
        ];
        foreach ($baseline['units'] as $u) {
            $counts[$u['difficulty_bucket']][$u['outcome']]++;
        }

        $sampleN = count($baseline['units']);
        if ($sampleN < self::MIN_CONFIDENCE_HIGH) {
            return [
                'expected_pct' => null,
                'sample_n'     => $sampleN,
                'note_fa'      => 'دادهٔ پایهٔ کُهُرت برای محاسبهٔ درصد مورد انتظار تعدیل‌شده هنوز کافی نیست.',
            ];
        }

        $weightedSum = 0.0;
        $weightTotal = 0;
        foreach (['easy', 'medium', 'hard', 'unknown'] as $k) {
            $targetN = (int) ($targetBuckets[$k]['total'] ?? 0);
            if ($targetN <= 0) {
                continue;
            }
            $baseMetrics = self::buildMetrics($counts[$k]['correct'], $counts[$k]['wrong'], $counts[$k]['blank']);
            if ($baseMetrics['total'] >= self::MIN_CONFIDENCE_MEDIUM && $baseMetrics['konkur_pct'] !== null) {
                $weightedSum += ((float) $baseMetrics['konkur_pct']) * $targetN;
                $weightTotal += $targetN;
            }
        }

        if ($weightTotal === 0) {
            return [
                'expected_pct' => null,
                'sample_n'     => $sampleN,
                'note_fa'      => 'تطابق سطوح سختی با دادهٔ کُهُرت برای محاسبهٔ درصد مورد انتظار کافی نیست.',
            ];
        }

        return [
            'expected_pct' => round($weightedSum / $weightTotal, 2),
            'sample_n'     => $sampleN,
            'note_fa'      => 'درصد مورد انتظار بر اساس میانگین عملکرد بقیه‌ی دانش‌آموزان روی ترکیب سختی مشابه این آزمون محاسبه شده است.',
        ];
    }

    /**
     * Cross-tabulate teacher question mark reason tags by Lernito difficulty bucket.
     *
     * @param array<int, array<string, mixed>> $includedUnits
     * @return array<int, array<string, mixed>>
     */
    private function buildTeacherMarkDifficultyCrossTab(array $includedUnits): array
    {
        if (
            $includedUnits === []
            || !$this->tableExists('teacher_question_marks')
            || !$this->tableExists('teacher_question_mark_tags')
            || !$this->tableExists('question_mark_tags')
        ) {
            return [];
        }

        $sessionUnitDiff = [];
        $sessionIds = [];
        foreach ($includedUnits as $u) {
            $sid = (int) $u['exam_session_id'];
            $sessionIds[$sid] = true;
            $key = $sid . '|' . $u['question_id'] . '|' . $u['unit_key'];
            $sessionUnitDiff[$key] = $u['difficulty_bucket'];
        }

        $db = $this->db();
        $agg = [];
        foreach (array_chunk(array_keys($sessionIds), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->prepare(
                "SELECT m.exam_session_id, m.lernito_question_id, m.unit_key,
                        t.slug, t.label
                   FROM teacher_question_marks m
                   INNER JOIN teacher_question_mark_tags mt ON mt.mark_id = m.id
                   INNER JOIN question_mark_tags t ON t.id = mt.tag_id
                  WHERE m.exam_session_id IN ({$placeholders})"
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = (int) $row['exam_session_id'] . '|' . (string) $row['lernito_question_id'] . '|' . (string) $row['unit_key'];
                if (!isset($sessionUnitDiff[$key])) {
                    continue;
                }
                $bucket = $sessionUnitDiff[$key];
                $slug = (string) $row['slug'];
                if (!isset($agg[$slug])) {
                    $agg[$slug] = [
                        'slug'    => $slug,
                        'label'   => (string) $row['label'],
                        'total'   => 0,
                        'buckets' => ['easy' => 0, 'medium' => 0, 'hard' => 0, 'unknown' => 0],
                    ];
                }
                $agg[$slug]['total']++;
                $agg[$slug]['buckets'][$bucket]++;
            }
        }

        $out = array_values($agg);
        usort($out, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
        return $out;
    }

    /**
     * Compute student mistake-notebook self-quiz recovery rate per difficulty bucket.
     *
     * @param array<string, mixed> $params
     * @return array<string, array<string, mixed>>|null
     */
    private function buildNotebookRecoveryByDifficulty(array $params, string $from, string $to): ?array
    {
        if (!$this->tableExists('student_notebook_quizzes') || !$this->tableExists('lernito_questions')) {
            return null;
        }

        $db = $this->db();
        $hasStudents = $this->tableExists('students');
        $studentJoin = $hasStudents ? 'INNER JOIN students s ON s.id = q.student_id' : '';
        $boundsStart = IranDay::dayBoundsUtc($from)['start'];
        $boundsEnd = IranDay::dayBoundsUtc($to)['end'];

        $where = ["q.status = 'completed'", 'q.created_at >= :from_dt', 'q.created_at < :to_dt'];
        $bind = [':from_dt' => $boundsStart, ':to_dt' => $boundsEnd];

        $studentId = $this->intOrNull($params['student_id'] ?? null);
        if ($studentId !== null) {
            $where[] = 'q.student_id = :student_id';
            $bind[':student_id'] = $studentId;
        }

        if (is_array($params['allowed_student_ids'] ?? null)) {
            $allowedIds = array_values(array_unique(array_filter(
                array_map('intval', $params['allowed_student_ids']),
                static fn (int $id): bool => $id > 0
            )));
            if ($allowedIds === []) {
                $where[] = '1 = 0';
            } else {
                $phs = [];
                foreach ($allowedIds as $idx => $sid) {
                    $ph = ":nb_allowed_sid_{$idx}";
                    $phs[] = $ph;
                    $bind[$ph] = $sid;
                }
                $where[] = 'q.student_id IN (' . implode(', ', $phs) . ')';
            }
        }
        if ($hasStudents) {
            $grade = $this->intOrNull($params['grade'] ?? null);
            if ($grade !== null) {
                $where[] = 's.grade = :grade';
                $bind[':grade'] = $grade;
            }
            $field = $this->trimOrNull($params['field'] ?? null);
            if ($field !== null) {
                $where[] = 's.field = :field';
                $bind[':field'] = $field;
            }
        }

        $limit = self::MAX_QUIZZES_SCAN;
        $stmt = $db->prepare(
            "SELECT q.items_json, q.answers_json
               FROM student_notebook_quizzes q
               {$studentJoin}
              WHERE " . implode(' AND ', $where) . "
              ORDER BY q.id DESC
              LIMIT {$limit}"
        );
        $stmt->execute($bind);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }

        $questionIds = [];
        $parsedQuizzes = [];
        foreach ($rows as $row) {
            $items = json_decode((string) ($row['items_json'] ?? ''), true);
            $answers = json_decode((string) ($row['answers_json'] ?? ''), true);
            if (!is_array($items) || !is_array($answers)) {
                continue;
            }
            foreach ($items as $item) {
                if (is_array($item) && !empty($item['lernito_question_id'])) {
                    $questionIds[(string) $item['lernito_question_id']] = true;
                }
            }
            $parsedQuizzes[] = ['items' => $items, 'answers' => $answers];
        }

        if ($parsedQuizzes === []) {
            return null;
        }

        $metaMap = $this->loadQuestionMetadataMap(array_keys($questionIds));
        $buckets = [
            'easy'    => ['bucket' => 'easy', 'label' => self::DIFFICULTY_LABELS['easy'], 'previous_issues' => 0, 'recovered' => 0],
            'medium'  => ['bucket' => 'medium', 'label' => self::DIFFICULTY_LABELS['medium'], 'previous_issues' => 0, 'recovered' => 0],
            'hard'    => ['bucket' => 'hard', 'label' => self::DIFFICULTY_LABELS['hard'], 'previous_issues' => 0, 'recovered' => 0],
            'unknown' => ['bucket' => 'unknown', 'label' => self::DIFFICULTY_LABELS['unknown'], 'previous_issues' => 0, 'recovered' => 0],
        ];

        foreach ($parsedQuizzes as $quiz) {
            foreach ($quiz['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $prevOutcome = (string) ($item['original_outcome'] ?? '');
                if (!in_array($prevOutcome, ['wrong', 'blank'], true)) {
                    continue;
                }
                $qid = (string) ($item['lernito_question_id'] ?? '');
                $subPartIdx = array_key_exists('sub_part_index', $item) && $item['sub_part_index'] !== null
                    ? (int) $item['sub_part_index']
                    : 0;
                $qMeta = $metaMap[$qid] ?? null;
                $pMeta = is_array($qMeta) ? ($qMeta['parts'][$subPartIdx] ?? null) : null;
                $difficulty = ($pMeta !== null && $pMeta['difficulty'] !== null)
                    ? (int) $pMeta['difficulty']
                    : ($qMeta !== null && $qMeta['difficulty'] !== null ? (int) $qMeta['difficulty'] : null);
                $bucket = self::mapDifficultyBucket($difficulty);

                $buckets[$bucket]['previous_issues']++;
                $key = (string) ($item['item_key'] ?? '');
                $selected = $quiz['answers'][$key] ?? null;
                $correctChoice = array_key_exists('correct_choice', $item) && $item['correct_choice'] !== null
                    ? (int) $item['correct_choice']
                    : null;
                if ($selected !== null && $correctChoice !== null && (int) $selected === $correctChoice) {
                    $buckets[$bucket]['recovered']++;
                }
            }
        }

        foreach ($buckets as &$b) {
            $b['recovery_rate'] = $b['previous_issues'] > 0
                ? round(($b['recovered'] / $b['previous_issues']) * 100.0, 1)
                : null;
        }
        unset($b);

        return $buckets;
    }

    // ------------------------------------------------------------------ Helpers

    /**
     * @return array<string, array<string, mixed>>
     */
    private function emptyDifficultyBuckets(): array
    {
        $out = [];
        foreach (['easy', 'medium', 'hard', 'unknown'] as $key) {
            $out[$key] = [
                'bucket' => $key,
                'label'  => self::DIFFICULTY_LABELS[$key],
            ] + self::buildMetrics(0, 0, 0);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(?string $from, ?string $to, array $params = []): array
    {
        if (!empty($params['unbounded'])) {
            return [$from ?: '2000-01-01', $to ?: '2099-12-31'];
        }
        $today = IranDay::today();
        $resolvedTo = $this->validateDate($to, 'to') ?? $today;
        $resolvedFrom = $this->validateDate($from, 'from') ?? IranDay::addDays($resolvedTo, -(self::DEFAULT_WINDOW_DAYS - 1));
        if ($resolvedFrom > $resolvedTo) {
            [$resolvedFrom, $resolvedTo] = [$resolvedTo, $resolvedFrom];
        }
        $span = (int) round((strtotime($resolvedTo) - strtotime($resolvedFrom)) / 86400) + 1;
        if ($span > self::MAX_WINDOW_DAYS) {
            throw new ApiException('بازهٔ زمانی مجاز حداکثر ۴۰۰ روز است', 422, 'VALIDATION_ERROR');
        }
        return [$resolvedFrom, $resolvedTo];
    }

    private function validateDate(?string $date, string $field): ?string
    {
        if ($date === null || trim($date) === '') {
            return null;
        }
        $trimmed = trim($date);
        if (!IranDay::isValidDate($trimmed)) {
            throw new ApiException("فرمت تاریخ {$field} نامعتبر است (YYYY-MM-DD)", 422, 'VALIDATION_ERROR');
        }
        return $trimmed;
    }

    /**
     * @return array{from: string, from_jalali: ?string, to: string, to_jalali: ?string}
     */
    private function buildPeriodMeta(string $from, string $to): array
    {
        return [
            'from'        => $from,
            'from_jalali' => $this->jalali($from),
            'to'          => $to,
            'to_jalali'   => $this->jalali($to),
        ];
    }

    private function jalali(?string $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }
        $day = substr($date, 0, 10);
        if (!IranDay::isValidDate($day)) {
            return null;
        }
        return IranDay::jalali($day);
    }

    private function canonicalLesson(?string $raw, ?string $studentField): string
    {
        $trimmed = trim((string) ($raw ?? ''));
        if ($trimmed === '') {
            return 'سایر';
        }
        $resolved = $this->catalog->resolveQuestionLesson(['lesson' => $trimmed], null, $trimmed, $studentField);
        return $resolved['canonical_lesson'] ?? $trimmed;
    }

    private function matchesSubject(string $canonicalLesson, string $filter, ?string $studentField): bool
    {
        $target = $this->canonicalLesson($filter, $studentField);
        return $canonicalLesson === $target || mb_stripos($canonicalLesson, $filter, 0, 'UTF-8') !== false;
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
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $parsed === true;
        }
        return false;
    }
}
