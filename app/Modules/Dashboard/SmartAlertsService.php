<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Core\Database;
use App\Modules\Bot\IranDay;
use PDO;
use Throwable;

/**
 * Early-warning risk engine & student personalized insights service.
 *
 * Strictly PII-free output (never includes phone, national code, email, or chat_id),
 * making it safe for both admin/supporter dashboards and the read-only MCP gateway.
 */
class SmartAlertsService
{
    private ?PDO $db;

    /** @var callable(): string */
    private $todayProvider;

    /**
     * @param callable(): string|null $todayProvider Optional Tehran-date provider for tests.
     */
    public function __construct(?PDO $db = null, ?callable $todayProvider = null)
    {
        $this->db = $db;
        $this->todayProvider = $todayProvider ?? static fn (): string => IranDay::today();
    }

    private function db(): PDO
    {
        if ($this->db === null) {
            $this->db = Database::getConnection();
        }
        return $this->db;
    }

    /**
     * Pure risk scoring function (directly unit-testable without a database).
     *
     * @param array{
     *   recent_absences?: int,
     *   overdue_amount?: int,
     *   overdue_terms_count?: int,
     *   days_since_report?: int|null,
     *   exam_drop?: float|null,
     *   recent_avg_percentage?: float|null
     * } $signals
     * @return array{risk_score: int, risk_level: string, reasons: list<string>}
     */
    public static function evaluateStudentRisk(array $signals): array
    {
        $score = 0;
        $reasons = [];

        $absences = max(0, (int) ($signals['recent_absences'] ?? 0));
        if ($absences >= 4) {
            $score += 35;
            $reasons[] = sprintf('%d غیبت در ۳۰ روز گذشته', $absences);
        } elseif ($absences >= 2) {
            $score += 20;
            $reasons[] = sprintf('%d غیبت در ۳۰ روز گذشته', $absences);
        }

        $overdueAmount = max(0, (int) ($signals['overdue_amount'] ?? 0));
        $overdueCount = max(0, (int) ($signals['overdue_terms_count'] ?? 0));
        if ($overdueAmount > 0) {
            $score += $overdueCount >= 2 ? 30 : 20;
            $reasons[] = sprintf('%d ترم شهریه معوق', max(1, $overdueCount));
        }

        $daysSinceReport = $signals['days_since_report'] ?? null;
        if ($daysSinceReport !== null && (int) $daysSinceReport >= 5) {
            $days = (int) $daysSinceReport;
            $score += $days >= 10 ? 25 : 15;
            $reasons[] = sprintf('%d روز بدون گزارش تلگرام', $days);
        }

        $examDrop = $signals['exam_drop'] ?? null;
        if ($examDrop !== null && (float) $examDrop >= 10.0) {
            $score += (float) $examDrop >= 20.0 ? 30 : 20;
            $reasons[] = sprintf('افت %.1f درصدی نسبت به آزمون‌های قبلی', (float) $examDrop);
        }

        $recentAvg = $signals['recent_avg_percentage'] ?? null;
        if ($recentAvg !== null && (float) $recentAvg < 30.0) {
            $score += 15;
            $reasons[] = sprintf('میانگین پایین اخیر (%.1f٪)', (float) $recentAvg);
        }

        $score = min(100, $score);
        $level = $score >= 55 ? 'high' : ($score >= 25 ? 'medium' : 'low');

        return [
            'risk_score' => $score,
            'risk_level' => $level,
            'reasons'    => $reasons,
        ];
    }

    /**
     * Build admin/ops/MCP early-warning alerts dashboard payload.
     *
     * @return array<string, mixed>
     */
    public function getAdminAlerts(?int $supporterId = null, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $today = ($this->todayProvider)();
        $thirtyDaysAgo = IranDay::addDays($today, -30);

        $pdo = $this->db();

        // 1. Active students (optionally scoped to supporter).
        $stuSql = 'SELECT id, name, grade, field FROM students WHERE is_active = 1';
        $stuParams = [];
        if ($supporterId !== null && $supporterId > 0) {
            $stuSql .= ' AND id IN (SELECT student_id FROM student_supporter_assignments WHERE supporter_id = :sup_id)';
            $stuParams[':sup_id'] = $supporterId;
        }
        $stuStmt = $pdo->prepare($stuSql);
        $stuStmt->execute($stuParams);
        $students = $stuStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $studentMap = [];
        foreach ($students as $s) {
            $sid = (int) $s['id'];
            $studentMap[$sid] = [
                'student_id'            => $sid,
                'name'                  => (string) ($s['name'] ?? ''),
                'grade'                 => $s['grade'] !== null ? (int) $s['grade'] : null,
                'field'                 => $s['field'] !== null ? (string) $s['field'] : null,
                'recent_absences'       => 0,
                'overdue_amount'        => 0,
                'overdue_terms_count'   => 0,
                'days_since_report'     => null,
                'recent_avg_percentage' => null,
                'exam_drop'             => null,
            ];
        }

        if (empty($studentMap)) {
            return [
                'generated_at'     => date('c'),
                'today'            => $today,
                'summary'          => [
                    'pending_receipts'          => 0,
                    'overdue_terms'             => 0,
                    'high_risk_students'        => 0,
                    'medium_risk_students'      => 0,
                    'inactive_report_students'  => 0,
                    'total_alerts'              => 0,
                ],
                'at_risk_students' => [],
            ];
        }

        // 2. Absences in the last 30 days.
        $absStmt = $pdo->prepare(
            "SELECT student_id, COUNT(*) AS cnt
             FROM daily_attendance
             WHERE student_id IS NOT NULL
               AND removed_at IS NULL
               AND status = 'absent'
               AND attendance_date >= :from_date
             GROUP BY student_id"
        );
        $absStmt->execute([':from_date' => $thirtyDaysAgo]);
        foreach ($absStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $sid = (int) $row['student_id'];
            if (isset($studentMap[$sid])) {
                $studentMap[$sid]['recent_absences'] = (int) $row['cnt'];
            }
        }

        // 3. Overdue tuition terms.
        $overdueTermsTotal = 0;
        if ($supporterId === null) {
            $tStmt = $pdo->prepare(
                "SELECT s.student_id, t.id, t.amount,
                        COALESCE((SELECT SUM(p.amount) FROM tuition_payments p WHERE p.term_id = t.id), 0) AS paid_total
                 FROM tuition_terms t
                 INNER JOIN subscriptions s ON s.id = t.subscription_id
                 WHERE t.status = 'open' AND t.due_date < :today"
            );
            $tStmt->execute([':today' => $today]);
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $remaining = (int) $row['amount'] - (int) $row['paid_total'];
                if ($remaining <= 0) {
                    continue;
                }
                $overdueTermsTotal++;
                $sid = (int) $row['student_id'];
                if (isset($studentMap[$sid])) {
                    $studentMap[$sid]['overdue_amount'] += $remaining;
                    $studentMap[$sid]['overdue_terms_count']++;
                }
            }
        }

        // 4. Days since last student Telegram report.
        $inactiveReportCount = 0;
        $repStmt = $pdo->query(
            "SELECT rt.student_id, MAX(rt.day) AS last_day
             FROM report_threads rt
             INNER JOIN report_messages rm ON rm.thread_id = rt.id
             WHERE rm.sender_role = 'student'
             GROUP BY rt.student_id"
        );
        foreach ($repStmt ? ($repStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
            $sid = (int) $row['student_id'];
            if (!isset($studentMap[$sid]) || empty($row['last_day'])) {
                continue;
            }
            $lastTs = strtotime((string) $row['last_day']);
            $todayTs = strtotime($today);
            if ($lastTs !== false && $todayTs !== false && $todayTs >= $lastTs) {
                $days = (int) floor(($todayTs - $lastTs) / 86400);
                $studentMap[$sid]['days_since_report'] = $days;
                if ($days >= 5) {
                    $inactiveReportCount++;
                }
            }
        }

        // 5. Recent exam average & drop vs previous 30-day window.
        $sixtyDaysAgo = IranDay::addDays($today, -60);
        $exStmt = $pdo->prepare(
            "SELECT student_id,
                    AVG(CASE WHEN exam_date >= :d30 THEN percentage ELSE NULL END) AS recent_avg,
                    AVG(CASE WHEN exam_date >= :d60 AND exam_date < :d30_b THEN percentage ELSE NULL END) AS prev_avg
             FROM exam_results
             WHERE exam_date >= :d60_b
             GROUP BY student_id"
        );
        $exStmt->execute([
            ':d30'   => $thirtyDaysAgo,
            ':d60'   => $sixtyDaysAgo,
            ':d30_b' => $thirtyDaysAgo,
            ':d60_b' => $sixtyDaysAgo,
        ]);
        foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $sid = (int) $row['student_id'];
            if (!isset($studentMap[$sid])) {
                continue;
            }
            if ($row['recent_avg'] !== null) {
                $recent = round((float) $row['recent_avg'], 1);
                $studentMap[$sid]['recent_avg_percentage'] = $recent;
                if ($row['prev_avg'] !== null) {
                    $drop = round((float) $row['prev_avg'] - $recent, 1);
                    if ($drop > 0) {
                        $studentMap[$sid]['exam_drop'] = $drop;
                    }
                }
            }
        }

        // 6. Pending tuition receipts awaiting admin review (graceful if migration 050 not yet applied).
        $pendingReceipts = 0;
        if ($supporterId === null && $this->tableExists('tuition_payment_receipts')) {
            try {
                $rStmt = $pdo->query("SELECT COUNT(*) FROM tuition_payment_receipts WHERE status = 'pending'");
                $pendingReceipts = (int) ($rStmt ? $rStmt->fetchColumn() : 0);
            } catch (Throwable) {
                $pendingReceipts = 0;
            }
        }

        // Score & rank students.
        $atRisk = [];
        $highCount = 0;
        $mediumCount = 0;
        foreach ($studentMap as $s) {
            $eval = self::evaluateStudentRisk($s);
            if ($eval['risk_level'] === 'high') {
                $highCount++;
            } elseif ($eval['risk_level'] === 'medium') {
                $mediumCount++;
            }
            if ($eval['risk_score'] > 0) {
                $atRisk[] = array_merge($s, $eval);
            }
        }

        usort($atRisk, static function (array $a, array $b): int {
            if ($b['risk_score'] !== $a['risk_score']) {
                return $b['risk_score'] <=> $a['risk_score'];
            }
            return strcmp((string) $a['name'], (string) $b['name']);
        });

        $atRisk = array_slice($atRisk, 0, $limit);

        return [
            'generated_at'     => date('c'),
            'today'            => $today,
            'summary'          => [
                'pending_receipts'         => $pendingReceipts,
                'overdue_terms'            => $overdueTermsTotal,
                'high_risk_students'       => $highCount,
                'medium_risk_students'     => $mediumCount,
                'inactive_report_students' => $inactiveReportCount,
                'total_alerts'             => $pendingReceipts + $overdueTermsTotal + $highCount,
            ],
            'at_risk_students' => $atRisk,
        ];
    }

    /**
     * Personalized, encouraging action items for the authenticated student in `dash`.
     *
     * @return array{generated_at: string, items: list<array<string, mixed>>}
     */
    public function getStudentInsights(int $studentId): array
    {
        $pdo = $this->db();
        $today = ($this->todayProvider)();
        $soonDate = IranDay::addDays($today, 7);
        $items = [];

        // 1. Unread Telegram supporter replies.
        try {
            $uStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM report_messages
                 WHERE student_id = :sid
                   AND sender_role IN ('supporter', 'broadcast')
                   AND read_by_student = 0"
            );
            $uStmt->execute([':sid' => $studentId]);
            $unread = (int) ($uStmt->fetchColumn() ?: 0);
            if ($unread > 0) {
                $items[] = [
                    'id'           => 'telegram-unread',
                    'type'         => 'telegram',
                    'severity'     => 'info',
                    'title'        => sprintf('%d پاسخ خوانده‌نشده از پشتیبان', $unread),
                    'message'      => 'پشتیبان به گزارش‌های شما پاسخ داده است؛ وضعیت اتصال تلگرام را در پروفایل بررسی کنید.',
                    'action_page'  => 'profile',
                    'action_label' => 'مشاهده پروفایل',
                ];
            }
        } catch (Throwable) {
            // Optional table failure should not break insights.
        }

        // 2. Overdue or upcoming tuition term.
        try {
            $tStmt = $pdo->prepare(
                "SELECT t.id, t.term_number, t.due_date, t.amount,
                        COALESCE((SELECT SUM(p.amount) FROM tuition_payments p WHERE p.term_id = t.id), 0) AS paid_total
                 FROM tuition_terms t
                 INNER JOIN subscriptions s ON s.id = t.subscription_id
                 WHERE s.student_id = :sid AND t.status = 'open' AND t.due_date <= :soon
                 ORDER BY t.due_date ASC"
            );
            $tStmt->execute([':sid' => $studentId, ':soon' => $soonDate]);
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $remaining = (int) $row['amount'] - (int) $row['paid_total'];
                if ($remaining <= 0) {
                    continue;
                }
                $isOverdue = (string) $row['due_date'] < $today;
                $items[] = [
                    'id'           => 'tuition-term-' . (int) $row['id'],
                    'type'         => 'tuition',
                    'severity'     => $isOverdue ? 'warning' : 'info',
                    'title'        => $isOverdue
                        ? sprintf('ترم %d شهریه سررسید گذشته است', (int) $row['term_number'])
                        : sprintf('سررسید نزدیک برای ترم %d شهریه', (int) $row['term_number']),
                    'message'      => sprintf('مانده قابل پرداخت: %s تومان. می‌توانید رسید کارت‌به‌کارت را ارسال کنید.', number_format($remaining)),
                    'action_page'  => 'tuition',
                    'action_label' => 'رفتن به شهریه',
                ];
                break;
            }
        } catch (Throwable) {
        }

        // 3. Recently rejected tuition receipt.
        if ($this->tableExists('tuition_payment_receipts')) {
            try {
                $rStmt = $pdo->prepare(
                    "SELECT id, rejection_reason FROM tuition_payment_receipts
                     WHERE student_id = :sid AND status = 'rejected'
                     ORDER BY reviewed_at DESC, id DESC LIMIT 1"
                );
                $rStmt->execute([':sid' => $studentId]);
                $rej = $rStmt->fetch(PDO::FETCH_ASSOC);
                if ($rej) {
                    $items[] = [
                        'id'           => 'receipt-rejected-' . (int) $rej['id'],
                        'type'         => 'tuition',
                        'severity'     => 'warning',
                        'title'        => 'یک رسید ارسالی نیاز به بررسی مجدد دارد',
                        'message'      => !empty($rej['rejection_reason'])
                            ? ('دلیل رد: ' . (string) $rej['rejection_reason'])
                            : 'لطفاً فایل رسید را مجدداً ارسال کنید.',
                        'action_page'  => 'tuition',
                        'action_label' => 'بررسی رسید',
                    ];
                }
            } catch (Throwable) {
            }
        }

        // 4. Weekly plan updated in the last 72 hours.
        try {
            $pStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM events
                 WHERE student_id = :sid
                   AND updated_at >= DATE_SUB(NOW(), INTERVAL 72 HOUR)
                   AND updated_at > DATE_ADD(created_at, INTERVAL 60 SECOND)'
            );
            $pStmt->execute([':sid' => $studentId]);
            $updatedCount = (int) ($pStmt->fetchColumn() ?: 0);
            if ($updatedCount > 0) {
                $items[] = [
                    'id'           => 'weekly-plan-updated',
                    'type'         => 'plan',
                    'severity'     => 'info',
                    'title'        => 'برنامه هفتگی شما به‌روزرسانی شده است',
                    'message'      => sprintf('%d مورد در برنامه مطالعه شما تغییر کرده است.', $updatedCount),
                    'action_page'  => 'weekly-plan',
                    'action_label' => 'مشاهده برنامه',
                ];
            }
        } catch (Throwable) {
        }

        // 5. Lowest recent subject average (suggest notebook review).
        try {
            $exStmt = $pdo->prepare(
                'SELECT subject, ROUND(AVG(percentage), 1) AS avg_pct
                 FROM exam_results
                 WHERE student_id = :sid AND exam_date >= :d45
                 GROUP BY subject
                 ORDER BY avg_pct ASC
                 LIMIT 1'
            );
            $exStmt->execute([
                ':sid' => $studentId,
                ':d45' => IranDay::addDays($today, -45),
            ]);
            $weak = $exStmt->fetch(PDO::FETCH_ASSOC);
            if ($weak && $weak['avg_pct'] !== null && (float) $weak['avg_pct'] < 60.0) {
                $items[] = [
                    'id'           => 'weak-subject',
                    'type'         => 'learning',
                    'severity'     => 'tip',
                    'title'        => sprintf('پیشنهاد مرور درس «%s»', (string) $weak['subject']),
                    'message'      => sprintf('میانگین اخیر شما %.1f٪ بوده است. مرور سوالات اشتباه در دفترچه می‌تواند سریع‌ترین رشد را بسازد.', (float) $weak['avg_pct']),
                    'action_page'  => 'notebook',
                    'action_label' => 'مرور دفترچه اشتباهات',
                ];
            }
        } catch (Throwable) {
        }

        return [
            'generated_at' => date('c'),
            'items'        => $items,
        ];
    }

    private function tableExists(string $tableName): bool
    {
        try {
            $stmt = $this->db()->prepare(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1'
            );
            $stmt->execute([':t' => $tableName]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
