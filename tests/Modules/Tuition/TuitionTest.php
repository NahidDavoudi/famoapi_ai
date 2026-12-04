<?php

declare(strict_types=1);

namespace Tests\Modules\Tuition;

use App\Core\ApiException;
use App\Modules\Bot\IranDay;
use App\Modules\Tuition\TuitionRepository;
use App\Modules\Tuition\TuitionService;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * Comprehensive unit + integration tests for the Tuition Management System v1.
 *
 * Covers:
 * - Remaining & settlement computation (paid, partial, unpaid, exempt, is_overdue, 28-day term math)
 * - Payment idempotency via client_uuid (201 then 200 without duplicate row)
 * - OVERPAYMENT (422) & TERM_CANCELLED (422)
 * - Payment reversal (negative row, is_reversed=true, balance & flat sync restored) & ALREADY_REVERSED (409)
 * - PATCH term: AMOUNT_BELOW_PAID (422), start_date -> end_date + 27, set_as_default, cancel guard
 * - Strict RBAC across admin, supporter, and student on all 11 endpoints
 * - Term suggestions (no-term, ending-soon, not-ending-soon, inactive student, inactive subscription)
 * - Bulk create idempotency (ALREADY_EXISTS) & full transactional rollback on error
 * - Audit log failure rolls back the entire transaction atomically
 * - Subscription::delete() 409 when terms exist while soft cancel succeeds
 * - CSV UTF-8 BOM + formula-injection neutralization, receipt payload, statement, and DB immutability triggers
 */
final class TuitionTest extends TestCase
{
    /** @var int[] */
    private array $createdStudentIds = [];
    /** @var int[] */
    private array $createdCourseIds = [];
    /** @var int[] */
    private array $createdSubscriptionIds = [];

    protected function tearDown(): void
    {
        // Best-effort cleanup; tables protected by immutability triggers or RESTRICT FKs
        // are intentionally left intact on persistent test DBs rather than dropping triggers.
        foreach ($this->createdSubscriptionIds as $subId) {
            try {
                $this->db->prepare('DELETE FROM subscriptions WHERE id = ?')->execute([$subId]);
            } catch (\Throwable) {
            }
        }
        foreach ($this->createdCourseIds as $courseId) {
            try {
                $this->db->prepare('DELETE FROM courses WHERE id = ?')->execute([$courseId]);
            } catch (\Throwable) {
            }
        }
        foreach ($this->createdStudentIds as $studentId) {
            try {
                $this->db->prepare("DELETE FROM users WHERE role = 'student' AND linked_id = ?")->execute([$studentId]);
                $this->db->prepare('DELETE FROM students WHERE id = ?')->execute([$studentId]);
            } catch (\Throwable) {
            }
        }

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function seedCourse(string $price = '2500000', ?string $name = null): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO courses (name, description, price, is_active, created_at)
             VALUES (:name, :description, :price, 1, NOW())'
        );
        $stmt->execute([
            ':name'        => $name ?? ('Tuition Course ' . uniqid()),
            ':description' => 'Tuition test course',
            ':price'       => $price,
        ]);

        $id = (int) $this->db->lastInsertId();
        $this->createdCourseIds[] = $id;
        return $id;
    }

    private function seedActiveSubscription(
        int $studentId,
        int $courseId,
        int $monthlyFee = 2500000,
        string $status = 'active',
        int $isActive = 1
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO subscriptions (
                course_id, student_id, status, is_active, monthly_fee, tuition_status, created_at, updated_at
             ) VALUES (
                :course_id, :student_id, :status, :is_active, :monthly_fee, \'unpaid\', NOW(), NOW()
             )'
        );
        $stmt->execute([
            ':course_id'   => $courseId,
            ':student_id'  => $studentId,
            ':status'      => $status,
            ':is_active'   => $isActive,
            ':monthly_fee' => $monthlyFee,
        ]);

        $id = (int) $this->db->lastInsertId();
        $this->createdSubscriptionIds[] = $id;
        return $id;
    }

    private function createSingleTermViaApi(
        int $subscriptionId,
        int $termNumber,
        string $startDate,
        int $amount,
        ?string $dueDate = null,
        ?string $reason = null
    ): array {
        $item = [
            'subscription_id' => $subscriptionId,
            'term_number'     => $termNumber,
            'start_date'      => $startDate,
            'amount'          => $amount,
        ];
        if ($dueDate !== null) {
            $item['due_date'] = $dueDate;
        }
        if ($reason !== null) {
            $item['reason'] = $reason;
        }

        $res = $this->handleRequest($this->adminRequest('POST', '/api/v1/tuition/terms/bulk', [
            'items' => [$item],
        ]));
        $body = $this->assertCreatedResponse($res, ['created', 'skipped']);
        $this->assertCount(1, $body['data']['created']);

        return $body['data']['created'][0];
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    // -------------------------------------------------------------------------
    // 1. Pure Unit Tests: Settlement, Remaining, 28-Day Math, Suggestions
    // -------------------------------------------------------------------------

    public function testSettlementRemainingAndOverdueComputation(): void
    {
        $this->assertSame('exempt', TuitionService::computeSettlement(0, 0));
        $this->assertSame('unpaid', TuitionService::computeSettlement(2500000, 0));
        $this->assertSame('partial', TuitionService::computeSettlement(2500000, 1000000));
        $this->assertSame('paid', TuitionService::computeSettlement(2500000, 2500000));

        // 28-day term: start + 27 days; next start = end + 1 day
        $this->assertSame('2026-04-28', TuitionService::computeEndDate('2026-04-01'));
        $this->assertSame('2026-04-29', TuitionService::computeNextStartDate('2026-04-28'));

        // Course price parsing with Persian digits & separators
        $this->assertSame(1850000, TuitionService::parseCoursePriceToInt('۱,۸۵۰,۰۰۰ تومان'));

        // formatTerm is_overdue check
        $service = new TuitionService(new TuitionRepository($this->db), static fn (): string => '2026-05-10');
        $baseRow = [
            'id'                => 1,
            'subscription_id'   => 10,
            'term_number'       => 1,
            'student_id'        => 5,
            'student_name'      => 'علی رضایی',
            'student_phone'     => '09120000001',
            'course_id'         => 2,
            'course_name'       => 'ریاضی',
            'start_date'        => '2026-04-01',
            'end_date'          => '2026-04-28',
            'due_date'          => '2026-05-01',
            'amount'            => 2000000,
            'paid_total'        => 500000,
            'adjustment_reason' => null,
            'status'            => 'open',
            'created_at'        => '2026-04-01 08:00:00',
        ];

        $overduePartial = $service->formatTerm($baseRow, '2026-05-10');
        $this->assertSame(1500000, $overduePartial['remaining']);
        $this->assertSame('partial', $overduePartial['settlement']);
        $this->assertTrue($overduePartial['is_overdue']);

        // Paid term with past due_date is NOT overdue
        $paidTerm = $service->formatTerm(array_merge($baseRow, ['paid_total' => 2000000]), '2026-05-10');
        $this->assertSame(0, $paidTerm['remaining']);
        $this->assertSame('paid', $paidTerm['settlement']);
        $this->assertFalse($paidTerm['is_overdue']);

        // Exempt term (amount = 0) is NOT overdue
        $exemptTerm = $service->formatTerm(array_merge($baseRow, ['amount' => 0, 'paid_total' => 0]), '2026-05-10');
        $this->assertSame(0, $exemptTerm['remaining']);
        $this->assertSame('exempt', $exemptTerm['settlement']);
        $this->assertFalse($exemptTerm['is_overdue']);

        // Cancelled term is NOT overdue
        $cancelledTerm = $service->formatTerm(array_merge($baseRow, ['status' => 'cancelled', 'paid_total' => 0]), '2026-05-10');
        $this->assertFalse($cancelledTerm['is_overdue']);
    }

    public function testPureTermSuggestionEngine(): void
    {
        $today = '2026-05-10';
        $rows = [
            // 1) Student without any terms -> suggested term 1 starting today
            [
                'subscription_id'    => 101,
                'student_id'         => 1,
                'student_name'       => 'دانش‌آموز بدون ترم',
                'student_phone'      => '09121111111',
                'course_id'          => 10,
                'course_name'        => 'فیزیک',
                'monthly_fee'        => 2400000,
                'course_price'       => '2000000',
                'latest_term_id'     => null,
                'latest_term_number' => null,
                'latest_start_date'  => null,
                'latest_end_date'    => null,
                'latest_due_date'    => null,
                'latest_amount'      => null,
                'max_term_number'    => 0,
            ],
            // 2) Latest term ends in 5 days (<= within_days=7) -> suggested term 2 starting end+1
            [
                'subscription_id'    => 102,
                'student_id'         => 2,
                'student_name'       => 'دانش‌آموز نزدیک پایان',
                'student_phone'      => '09122222222',
                'course_id'          => 10,
                'course_name'        => 'فیزیک',
                'monthly_fee'        => 0,
                'course_price'       => '۱,۹۰۰,۰۰۰',
                'latest_term_id'     => 50,
                'latest_term_number' => 1,
                'latest_start_date'  => '2026-04-18',
                'latest_end_date'    => '2026-05-15',
                'latest_due_date'    => '2026-04-18',
                'latest_amount'               => 1900000,
                'latest_paid_total'           => 700000,
                'subscription_total_remaining' => 1700000, // e.g., 500k from an earlier term + 1.2M from latest
                'max_term_number'             => 1,
            ],
            // 3) Latest term ends in 20 days (> within_days=7) -> excluded
            [
                'subscription_id'             => 103,
                'student_id'                  => 3,
                'student_name'                => 'دانش‌آموز فعال با زمان زیاد',
                'student_phone'               => '09123333333',
                'course_id'                   => 10,
                'course_name'                 => 'فیزیک',
                'monthly_fee'                 => 2500000,
                'course_price'                => '2500000',
                'latest_term_id'              => 51,
                'latest_term_number'          => 1,
                'latest_start_date'           => '2026-05-03',
                'latest_end_date'             => '2026-05-30',
                'latest_due_date'             => '2026-05-03',
                'latest_amount'               => 2500000,
                'latest_paid_total'           => 0,
                'subscription_total_remaining' => 2500000,
                'max_term_number'             => 1,
            ],
        ];

        $suggestions = TuitionService::buildTermSuggestionsFromRows($rows, 7, $today);
        $this->assertCount(2, $suggestions);

        $this->assertSame(101, $suggestions[0]['subscription_id']);
        $this->assertSame([
            'term_number' => 1,
            'start_date'  => '2026-05-10',
            'end_date'    => '2026-06-06',
            'due_date'    => '2026-05-10',
            'amount'      => 2400000,
        ], $suggestions[0]['suggested']);
        $this->assertSame('no_terms', $suggestions[0]['reason_type']);
        $this->assertSame(0, $suggestions[0]['student_total_remaining']);
        $this->assertNull($suggestions[0]['previous_term']);
        $this->assertArrayNotHasKey('suggested_amount', $suggestions[0]);
        $this->assertArrayNotHasKey('default_amount', $suggestions[0]);

        $this->assertSame(102, $suggestions[1]['subscription_id']);
        $this->assertSame([
            'term_number' => 2,
            'start_date'  => '2026-05-16',
            'end_date'    => '2026-06-12',
            'due_date'    => '2026-05-16',
            'amount'      => 1900000,
        ], $suggestions[1]['suggested']);
        $this->assertSame('ending_soon', $suggestions[1]['reason_type']);
        $this->assertSame(1700000, $suggestions[1]['student_total_remaining']);
        $this->assertSame(1200000, $suggestions[1]['previous_term']['remaining']);
        $this->assertArrayNotHasKey('suggested_amount', $suggestions[1]);
        $this->assertArrayNotHasKey('default_amount', $suggestions[1]);
    }

    // -------------------------------------------------------------------------
    // 2. DB Term Suggestions (active vs inactive + previous_term.remaining + student_total_remaining)
    // -------------------------------------------------------------------------

    public function testTermSuggestionsEndpointExcludesInactiveStudentsAndIncludesPreviousTermRemaining(): void
    {
        $uniqueMarker = 'SUGG_' . uniqid();
        $courseId = $this->seedCourse('2000000', "Course {$uniqueMarker}");

        $activeStudentId = $this->seedStudent(['name' => "Active {$uniqueMarker}"]);
        $this->createdStudentIds[] = $activeStudentId;
        $activeSubId = $this->seedActiveSubscription($activeStudentId, $courseId, 2000000, 'active', 1);

        // Term 1 (older): 2,000,000 with 1,500,000 paid -> remaining = 500,000
        $term1Start = IranDay::addDays(IranDay::today(), -53);
        $term1 = $this->createSingleTermViaApi($activeSubId, 1, $term1Start, 2000000);
        $this->assertCreatedResponse($this->handleRequest($this->supporterRequest(
            'POST',
            "/api/v1/tuition/terms/{$term1['id']}/payments",
            [
                'amount'      => 1500000,
                'paid_on'     => IranDay::today(),
                'method'      => 'card_transfer',
                'client_uuid' => self::uuidV4(),
            ]
        )));

        // Term 2 (latest non-cancelled, ends in 2 days): 2,000,000 with 600,000 paid -> remaining = 1,400,000
        $term2Start = IranDay::addDays(IranDay::today(), -25);
        $term2 = $this->createSingleTermViaApi($activeSubId, 2, $term2Start, 2000000);
        $this->assertCreatedResponse($this->handleRequest($this->supporterRequest(
            'POST',
            "/api/v1/tuition/terms/{$term2['id']}/payments",
            [
                'amount'      => 600000,
                'paid_on'     => IranDay::today(),
                'method'      => 'cash',
                'client_uuid' => self::uuidV4(),
            ]
        )));

        // Term 3 (cancelled): 3,000,000 -> MUST be excluded from student_total_remaining, and next term_number = 4
        $term3 = $this->createSingleTermViaApi($activeSubId, 3, IranDay::addDays(IranDay::today(), 3), 3000000, null, 'لغو تستی');
        $this->assertSuccessResponse($this->handleRequest($this->adminRequest(
            'PATCH',
            "/api/v1/tuition/terms/{$term3['id']}",
            [
                'status' => 'cancelled',
                'reason' => 'لغو ترم سوم',
            ]
        )));

        $inactiveStudentId = $this->seedStudent(['name' => "Inactive {$uniqueMarker}"]);
        $this->createdStudentIds[] = $inactiveStudentId;
        $this->db->prepare('UPDATE students SET is_active = 0 WHERE id = ?')->execute([$inactiveStudentId]);
        $this->seedActiveSubscription($inactiveStudentId, $courseId, 2000000, 'active', 1);

        $pausedStudentId = $this->seedStudent(['name' => "PausedSub {$uniqueMarker}"]);
        $this->createdStudentIds[] = $pausedStudentId;
        $this->seedActiveSubscription($pausedStudentId, $courseId, 2000000, 'cancelled', 0);

        $req = $this->supporterRequest('GET', '/api/v1/tuition/term-suggestions')
            ->withQueryParams([
                'within_days' => '7',
                'search'      => $uniqueMarker,
            ]);
        $res = $this->handleRequest($req);
        $body = $this->assertSuccessResponse($res);

        $subIds = array_column($body['data'], 'subscription_id');
        $this->assertSame([$activeSubId], $subIds);

        $item = $body['data'][0];
        $this->assertArrayHasKey('suggested', $item);
        $this->assertSame(4, $item['suggested']['term_number']);
        $this->assertSame(2000000, $item['suggested']['amount']);
        $this->assertArrayNotHasKey('suggested_amount', $item);
        $this->assertArrayNotHasKey('default_amount', $item);
        $this->assertSame('ending_soon', $item['reason_type']);
        $this->assertNotNull($item['previous_term']);
        $this->assertSame(1400000, $item['previous_term']['remaining']);
        // 500,000 (term 1) + 1,400,000 (term 2), excluding cancelled term 3 (3,000,000)
        $this->assertSame(1900000, $item['student_total_remaining']);

        $this->assertArrayHasKey('per_page', $body['pagination']);
        $this->assertArrayHasKey('total_pages', $body['pagination']);
    }

    // -------------------------------------------------------------------------
    // 3. Payment Idempotency, Overpayment, Reversal, Already Reversed & Receipt
    // -------------------------------------------------------------------------

    public function testPaymentIdempotencyOverpaymentReversalAndReceipt(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2000000);
        $today = IranDay::today();

        $term = $this->createSingleTermViaApi($subId, 1, $today, 2000000);
        $termId = $term['id'];

        // Overpayment rejected with 422 OVERPAYMENT
        $overRes = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", [
            'amount'      => 2000001,
            'paid_on'     => $today,
            'method'      => 'card_transfer',
            'client_uuid' => self::uuidV4(),
        ]));
        $this->assertJsonResponse($overRes, 422, null, 'OVERPAYMENT');

        // Partial payment -> 201 Created
        $uuid1 = self::uuidV4();
        $payPayload = [
            'amount'      => 800000,
            'paid_on'     => $today,
            'method'      => 'card_transfer',
            'reference'   => 'REF-1001',
            'note'        => 'قسط اول',
            'client_uuid' => $uuid1,
        ];
        $payRes1 = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", $payPayload));
        $payBody1 = $this->assertCreatedResponse($payRes1, ['id', 'term_id', 'kind', 'amount', 'is_reversed']);
        $paymentId = (int) $payBody1['data']['id'];
        $this->assertSame('payment', $payBody1['data']['kind']);
        $this->assertSame(800000, $payBody1['data']['amount']);
        $this->assertFalse($payBody1['data']['is_reversed']);

        // Idempotent retry with same client_uuid -> 200 OK with identical payment ID, no duplicate row
        $payResRetry = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", $payPayload));
        $payBodyRetry = $this->assertSuccessResponse($payResRetry, ['id']);
        $this->assertSame($paymentId, (int) $payBodyRetry['data']['id']);

        $countStmt = $this->db->prepare('SELECT COUNT(*) FROM tuition_payments WHERE term_id = ?');
        $countStmt->execute([$termId]);
        $this->assertSame(1, (int) $countStmt->fetchColumn());

        // Subscription flat columns synced to partial
        $subRow = $this->fetchOne('subscriptions', ['id' => $subId]);
        $this->assertSame('partial', $subRow['tuition_status']);
        $this->assertSame($today, $subRow['last_payment_date']);

        // Receipt endpoint returns printable JSON
        $rcpRes = $this->handleRequest($this->supporterRequest('GET', "/api/v1/tuition/payments/{$paymentId}/receipt"));
        $rcpBody = $this->assertSuccessResponse($rcpRes, ['receipt_number', 'payment', 'term', 'student', 'course', 'remaining_after_payment']);
        $this->assertSame(1200000, $rcpBody['data']['remaining_after_payment']);

        // Reverse payment as admin -> 201 with negative amount
        $revRes = $this->handleRequest($this->adminRequest('POST', "/api/v1/tuition/payments/{$paymentId}/reverse", [
            'reason' => 'ثبت اشتباه مبلغ',
        ]));
        $revBody = $this->assertCreatedResponse($revRes, ['id', 'kind', 'amount', 'reverses_payment_id']);
        $reversalId = (int) $revBody['data']['id'];
        $this->assertSame('reversal', $revBody['data']['kind']);
        $this->assertSame(-800000, $revBody['data']['amount']);
        $this->assertSame($paymentId, $revBody['data']['reverses_payment_id']);

        // Double reverse -> 409 ALREADY_REVERSED
        $revAgain = $this->handleRequest($this->adminRequest('POST', "/api/v1/tuition/payments/{$paymentId}/reverse", [
            'reason' => 'تلاش مجدد',
        ]));
        $this->assertJsonResponse($revAgain, 409, null, 'ALREADY_REVERSED');

        // Reversing a reversal -> 409 ALREADY_REVERSED
        $revReversal = $this->handleRequest($this->adminRequest('POST', "/api/v1/tuition/payments/{$reversalId}/reverse", [
            'reason' => 'برگشت سند برگشتی',
        ]));
        $this->assertJsonResponse($revReversal, 409, null, 'ALREADY_REVERSED');

        // Term detail reflects is_reversed=true and remaining restored to 2,000,000
        $detailRes = $this->handleRequest($this->supporterRequest('GET', "/api/v1/tuition/terms/{$termId}"));
        $detailBody = $this->assertSuccessResponse($detailRes, ['remaining', 'settlement', 'payments']);
        $this->assertSame(0, $detailBody['data']['paid_total']);
        $this->assertSame(2000000, $detailBody['data']['remaining']);
        $this->assertSame('unpaid', $detailBody['data']['settlement']);
        $this->assertTrue($detailBody['data']['payments'][0]['is_reversed']);

        // Subscription flat status re-synced back to unpaid & last_payment_date null
        $subRowAfter = $this->fetchOne('subscriptions', ['id' => $subId]);
        $this->assertSame('unpaid', $subRowAfter['tuition_status']);
        $this->assertNull($subRowAfter['last_payment_date']);
    }

    // -------------------------------------------------------------------------
    // 4. PATCH Term: AMOUNT_BELOW_PAID, set_as_default, start_date, cancel
    // -------------------------------------------------------------------------

    public function testUpdateTermRulesAndCancelGuard(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2000000);

        $term = $this->createSingleTermViaApi($subId, 1, '2026-04-01', 2000000);
        $termId = $term['id'];

        // Pay 1,000,000
        $payRes = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", [
            'amount'      => 1000000,
            'paid_on'     => '2026-04-02',
            'method'      => 'cash',
            'client_uuid' => self::uuidV4(),
        ]));
        $this->assertCreatedResponse($payRes);

        // Changing amount below paid_total -> 422 AMOUNT_BELOW_PAID
        $belowRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/tuition/terms/{$termId}", [
            'amount' => 900000,
            'reason' => 'تخفیف بیش از پرداخت',
        ]));
        $this->assertJsonResponse($belowRes, 422, null, 'AMOUNT_BELOW_PAID');

        // Cancelling a term with paid_total > 0 -> 422 AMOUNT_BELOW_PAID
        $cancelPaidRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/tuition/terms/{$termId}", [
            'status' => 'cancelled',
            'reason' => 'انصراف',
        ]));
        $this->assertJsonResponse($cancelPaidRes, 422, null, 'AMOUNT_BELOW_PAID');

        // Changing amount without reason -> 422 VALIDATION_ERROR
        $noReasonRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/tuition/terms/{$termId}", [
            'amount' => 1500000,
        ]));
        $this->assertJsonResponse($noReasonRes, 422, null, 'VALIDATION_ERROR');

        // Valid update: amount=1500000, start_date recalculated (+27d), set_as_default=true
        $okRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/tuition/terms/{$termId}", [
            'amount'         => 1500000,
            'start_date'     => '2026-04-05',
            'set_as_default' => true,
            'reason'         => 'تخفیف توافقی',
        ]));
        $okBody = $this->assertSuccessResponse($okRes, ['amount', 'end_date', 'remaining']);
        $this->assertSame(1500000, $okBody['data']['amount']);
        $this->assertSame('2026-05-02', $okBody['data']['end_date']); // 2026-04-05 + 27 days
        $this->assertSame(500000, $okBody['data']['remaining']);

        // subscriptions.monthly_fee updated atomically
        $subRow = $this->fetchOne('subscriptions', ['id' => $subId]);
        $this->assertSame(1500000, (int) $subRow['monthly_fee']);

        // Create term 2 with 0 paid, cancel it, then ensure paying cancelled term returns 422 TERM_CANCELLED
        $term2 = $this->createSingleTermViaApi($subId, 2, '2026-05-03', 1500000);
        $term2Id = $term2['id'];

        $cancelRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/tuition/terms/{$term2Id}", [
            'status' => 'cancelled',
            'reason' => 'لغو ترم دوم',
        ]));
        $cancelBody = $this->assertSuccessResponse($cancelRes, ['status']);
        $this->assertSame('cancelled', $cancelBody['data']['status']);

        $payCancelledRes = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$term2Id}/payments", [
            'amount'      => 500000,
            'paid_on'     => '2026-05-04',
            'method'      => 'cash',
            'client_uuid' => self::uuidV4(),
        ]));
        $this->assertJsonResponse($payCancelledRes, 422, null, 'TERM_CANCELLED');
    }

    // -------------------------------------------------------------------------
    // 5. RBAC Enforcement Across Admin, Supporter, and Student
    // -------------------------------------------------------------------------

    public function testRoleBasedAccessControlAcrossAllEndpoints(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('1500000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 1500000);

        $term = $this->createSingleTermViaApi($subId, 1, '2026-04-01', 1500000);
        $termId = $term['id'];

        // Supporter CANNOT bulk-create terms, patch terms, reverse payments, or view audit-log
        $this->assertJsonResponse(
            $this->handleRequest($this->supporterRequest('POST', '/api/v1/tuition/terms/bulk', ['items' => []])),
            403,
            null,
            'FORBIDDEN'
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->supporterRequest('PATCH', "/api/v1/tuition/terms/{$termId}", ['amount' => 1400000, 'reason' => 'x'])),
            403,
            null,
            'FORBIDDEN'
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->supporterRequest('POST', '/api/v1/tuition/payments/1/reverse', ['reason' => 'x'])),
            403,
            null,
            'FORBIDDEN'
        );
        $this->assertJsonResponse(
            $this->handleRequest($this->supporterRequest('GET', '/api/v1/tuition/audit-log')),
            403,
            null,
            'FORBIDDEN'
        );

        // Supporter CAN read terms, summary, statement, export, and record payments
        $this->assertSuccessResponse($this->handleRequest($this->supporterRequest('GET', '/api/v1/tuition/terms')));
        $this->assertSuccessResponse($this->handleRequest($this->supporterRequest('GET', '/api/v1/tuition/summary')));
        $this->assertSuccessResponse($this->handleRequest($this->supporterRequest('GET', "/api/v1/tuition/students/{$studentId}/statement")));

        // Student has ZERO access to any tuition endpoint
        $studentRequests = [
            $this->studentRequest('GET', '/api/v1/tuition/term-suggestions', $studentId),
            $this->studentRequest('POST', '/api/v1/tuition/terms/bulk', $studentId, ['items' => []]),
            $this->studentRequest('GET', '/api/v1/tuition/terms', $studentId),
            $this->studentRequest('GET', '/api/v1/tuition/summary', $studentId),
            $this->studentRequest('GET', "/api/v1/tuition/terms/{$termId}", $studentId),
            $this->studentRequest('PATCH', "/api/v1/tuition/terms/{$termId}", $studentId, ['amount' => 0, 'reason' => 'x']),
            $this->studentRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", $studentId, []),
            $this->studentRequest('POST', '/api/v1/tuition/payments/1/reverse', $studentId, ['reason' => 'x']),
            $this->studentRequest('GET', "/api/v1/tuition/students/{$studentId}/statement", $studentId),
            $this->studentRequest('GET', '/api/v1/tuition/audit-log', $studentId),
            $this->studentRequest('GET', '/api/v1/tuition/export?format=csv', $studentId),
            $this->studentRequest('GET', '/api/v1/tuition/payments/1/receipt', $studentId),
        ];

        foreach ($studentRequests as $req) {
            $this->assertJsonResponse($this->handleRequest($req), 403, null, 'FORBIDDEN');
        }
    }

    // -------------------------------------------------------------------------
    // 6. Bulk Idempotency & Full Transaction Rollback on Error
    // -------------------------------------------------------------------------

    public function testBulkCreateIsIdempotentAndRollsBackFullyOnError(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2000000);

        // Batch with 1 valid item + 1 invalid item (overridden amount without reason) -> FULL rollback!
        $badBulkRes = $this->handleRequest($this->adminRequest('POST', '/api/v1/tuition/terms/bulk', [
            'items' => [
                [
                    'subscription_id' => $subId,
                    'term_number'     => 1,
                    'start_date'      => '2026-04-01',
                    'amount'          => 2000000,
                ],
                [
                    'subscription_id' => $subId,
                    'term_number'     => 2,
                    'start_date'      => '2026-04-29',
                    'amount'          => 1800000, // differs from 2000000 without reason!
                ],
            ],
        ]));
        $this->assertJsonResponse($badBulkRes, 422, null, 'VALIDATION_ERROR');

        // Confirm item #1 was rolled back completely
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM tuition_terms WHERE subscription_id = ?');
        $stmt->execute([$subId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());

        // Now create term 1 validly
        $firstRes = $this->handleRequest($this->adminRequest('POST', '/api/v1/tuition/terms/bulk', [
            'items' => [
                [
                    'subscription_id' => $subId,
                    'term_number'     => 1,
                    'start_date'      => '2026-04-01',
                    'amount'          => 2000000,
                ],
            ],
        ]));
        $firstBody = $this->assertCreatedResponse($firstRes, ['created', 'skipped']);
        $this->assertCount(1, $firstBody['data']['created']);
        $this->assertCount(0, $firstBody['data']['skipped']);

        // Re-submit term 1 + new term 2 (with reason for custom amount) -> term 1 skipped, term 2 created
        $secondRes = $this->handleRequest($this->adminRequest('POST', '/api/v1/tuition/terms/bulk', [
            'items' => [
                [
                    'subscription_id' => $subId,
                    'term_number'     => 1,
                    'start_date'      => '2026-04-01',
                    'amount'          => 2000000,
                ],
                [
                    'subscription_id' => $subId,
                    'term_number'     => 2,
                    'start_date'      => '2026-04-29',
                    'amount'          => 1800000,
                    'reason'          => 'تخفیف وفاداری',
                ],
            ],
        ]));
        $secondBody = $this->assertCreatedResponse($secondRes, ['created', 'skipped']);
        $this->assertCount(1, $secondBody['data']['created']);
        $this->assertSame(2, $secondBody['data']['created'][0]['term_number']);
        $this->assertCount(1, $secondBody['data']['skipped']);
        $this->assertSame('ALREADY_EXISTS', $secondBody['data']['skipped'][0]['reason']);
    }

    // -------------------------------------------------------------------------
    // 7. Audit Log Failure Rolls Back the Entire Transaction Atomically
    // -------------------------------------------------------------------------

    public function testAuditLogFailureRollsBackEntireTransaction(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2200000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2200000);

        $failingRepo = new class ($this->db) extends TuitionRepository {
            public function insertAuditLog(array $data): int
            {
                throw new RuntimeException('Simulated audit log failure');
            }
        };

        $failingService = new TuitionService($failingRepo);

        // Bulk create fails inside audit insert -> term must NOT exist
        try {
            $failingService->createTermsBulk([
                [
                    'subscription_id' => $subId,
                    'term_number'     => 1,
                    'start_date'      => '2026-04-01',
                    'amount'          => 2200000,
                ],
            ], ['id' => 1, 'role' => 'admin', 'ip_address' => '127.0.0.1']);
            $this->fail('Expected RuntimeException when audit log insert fails');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated audit log failure', $e->getMessage());
        }

        $termCountStmt = $this->db->prepare('SELECT COUNT(*) FROM tuition_terms WHERE subscription_id = ?');
        $termCountStmt->execute([$subId]);
        $this->assertSame(0, (int) $termCountStmt->fetchColumn());

        // Create a real term first, then attempt a payment with failing audit log -> payment must NOT persist
        $term = $this->createSingleTermViaApi($subId, 1, '2026-04-01', 2200000);
        $termId = $term['id'];

        try {
            $failingService->recordPayment($termId, [
                'amount'      => 1000000,
                'paid_on'     => '2026-04-02',
                'method'      => 'cash',
                'client_uuid' => self::uuidV4(),
            ], ['id' => 2, 'role' => 'supporter', 'ip_address' => '127.0.0.1']);
            $this->fail('Expected RuntimeException when payment audit log insert fails');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated audit log failure', $e->getMessage());
        }

        $payCountStmt = $this->db->prepare('SELECT COUNT(*) FROM tuition_payments WHERE term_id = ?');
        $payCountStmt->execute([$termId]);
        $this->assertSame(0, (int) $payCountStmt->fetchColumn());

        $subRow = $this->fetchOne('subscriptions', ['id' => $subId]);
        $this->assertSame('unpaid', $subRow['tuition_status']);
    }

    // -------------------------------------------------------------------------
    // 8. Subscription::delete() Returns 409 When Terms Exist
    // -------------------------------------------------------------------------

    public function testSubscriptionDeleteBlockedWith409WhenTuitionTermsExist(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('1800000');

        // Subscription WITH a term -> DELETE returns 409, soft cancel returns 200
        $subWithTerm = $this->seedActiveSubscription($studentId, $courseId, 1800000);
        $this->createSingleTermViaApi($subWithTerm, 1, '2026-04-01', 1800000);

        $delRes = $this->handleRequest($this->adminRequest('DELETE', "/api/v1/subscriptions/{$subWithTerm}"));
        $this->assertJsonResponse($delRes, 409, null, 'SUBSCRIPTION_HAS_TUITION_TERMS');

        $softCancelRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/subscriptions/{$subWithTerm}/status", [
            'status' => 'cancelled',
            'note'   => 'انصراف دانش‌آموز',
        ]));
        $softBody = $this->assertSuccessResponse($softCancelRes, ['status']);
        $this->assertSame('cancelled', $softBody['data']['status']);

        // Subscription WITHOUT any terms -> DELETE succeeds
        $courseId2 = $this->seedCourse('1200000');
        $subWithoutTerm = $this->seedActiveSubscription($studentId, $courseId2, 1200000);
        $delOkRes = $this->handleRequest($this->adminRequest('DELETE', "/api/v1/subscriptions/{$subWithoutTerm}"));
        $this->assertSuccessResponse($delOkRes);
    }

    // -------------------------------------------------------------------------
    // 9. Export CSV (UTF-8 BOM + Formula Neutralization), Statement & Audit Log
    // -------------------------------------------------------------------------

    public function testCsvExportStatementAuditLogAndImmutabilityTriggers(): void
    {
        $studentId = $this->seedStudent(['name' => '=CMD("evil")']);
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('1000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 1000000);

        $term = $this->createSingleTermViaApi($subId, 1, '2026-04-01', 1000000);
        $termId = $term['id'];

        $payRes = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", [
            'amount'      => 1000000,
            'paid_on'     => '2026-04-02',
            'method'      => 'gateway',
            'client_uuid' => self::uuidV4(),
        ]));
        $payBody = $this->assertCreatedResponse($payRes, ['id']);
        $paymentId = (int) $payBody['data']['id'];

        // Statement totals
        $stmtRes = $this->handleRequest($this->supporterRequest('GET', "/api/v1/tuition/students/{$studentId}/statement"));
        $stmtBody = $this->assertSuccessResponse($stmtRes, ['student', 'totals', 'subscriptions']);
        $this->assertSame(1000000, $stmtBody['data']['totals']['amount']);
        $this->assertSame(1000000, $stmtBody['data']['totals']['paid_total']);
        $this->assertSame(0, $stmtBody['data']['totals']['remaining']);

        // CSV Export includes UTF-8 BOM and neutralizes leading '=' cell
        $csvReq = $this->supporterRequest('GET', '/api/v1/tuition/export')
            ->withQueryParams([
                'format'     => 'csv',
                'student_id' => (string) $studentId,
            ]);
        $csvRes = $this->handleRequest($csvReq);
        $this->assertSame(200, $csvRes->getStatusCode());
        $csvContent = (string) $csvRes->getBody();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);
        $this->assertStringContainsString("'=CMD(", $csvContent);

        // Admin can read audit log for this payment
        $auditReq = $this->adminRequest('GET', '/api/v1/tuition/audit-log')
            ->withQueryParams([
                'entity_type' => 'tuition_payment',
                'entity_id'   => (string) $paymentId,
            ]);
        $auditRes = $this->handleRequest($auditReq);
        $auditBody = $this->assertSuccessResponse($auditRes);
        $this->assertNotEmpty($auditBody['data']);
        $this->assertSame('payment_recorded', $auditBody['data'][0]['action']);
        $auditId = (int) $auditBody['data'][0]['id'];

        // DB immutability triggers reject UPDATE/DELETE on tuition_payments and tuition_audit_log
        $this->assertTriggerRejects("UPDATE tuition_payments SET amount = 1 WHERE id = {$paymentId}");
        $this->assertTriggerRejects("DELETE FROM tuition_payments WHERE id = {$paymentId}");
        $this->assertTriggerRejects("UPDATE tuition_audit_log SET reason = 'tampered' WHERE id = {$auditId}");
        $this->assertTriggerRejects("DELETE FROM tuition_audit_log WHERE id = {$auditId}");
    }

    // -------------------------------------------------------------------------
    // 10. GET /api/v1/tuition/summary (Full Filtered Aggregates, No Pagination)
    // -------------------------------------------------------------------------

    public function testSummaryEndpointAggregatesAcrossAllFilteredTermsWithoutPagination(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2000000);
        $today = IranDay::today();
        $pastDue = IranDay::addDays($today, -10);
        $futureDue = IranDay::addDays($today, 15);

        // Term 1: 2,000,000, due in past, paid 500,000 -> partial & overdue
        $t1 = $this->createSingleTermViaApi($subId, 1, $pastDue, 2000000, $pastDue);
        $this->assertCreatedResponse($this->handleRequest($this->supporterRequest(
            'POST',
            "/api/v1/tuition/terms/{$t1['id']}/payments",
            [
                'amount'      => 500000,
                'paid_on'     => $today,
                'method'      => 'card_transfer',
                'client_uuid' => self::uuidV4(),
            ]
        )));

        // Term 2: 2,000,000, due in past, paid 2,000,000 -> paid & NOT overdue
        $t2 = $this->createSingleTermViaApi($subId, 2, $pastDue, 2000000, $pastDue);
        $this->assertCreatedResponse($this->handleRequest($this->supporterRequest(
            'POST',
            "/api/v1/tuition/terms/{$t2['id']}/payments",
            [
                'amount'      => 2000000,
                'paid_on'     => $today,
                'method'      => 'cash',
                'client_uuid' => self::uuidV4(),
            ]
        )));

        // Term 3: 2,000,000, due in future, paid 0 -> unpaid & NOT overdue
        $this->createSingleTermViaApi($subId, 3, $futureDue, 2000000, $futureDue);

        // Term 4: 3,500,000, due in past, CANCELLED -> MUST be excluded from all summary aggregates!
        $t4 = $this->createSingleTermViaApi($subId, 4, $pastDue, 3500000, $pastDue, 'ترم آزمایشی برای لغو');
        $this->assertSuccessResponse($this->handleRequest($this->adminRequest(
            'PATCH',
            "/api/v1/tuition/terms/{$t4['id']}",
            [
                'status' => 'cancelled',
                'reason' => 'لغو ترم چهارم برای بررسی خلاصه مالی',
            ]
        )));

        // Verify GET /terms?per_page=1 only returns 1 item, while GET /summary returns totals across ALL 3 non-cancelled terms
        $pageRes = $this->handleRequest($this->supporterRequest('GET', '/api/v1/tuition/terms')->withQueryParams([
            'student_id' => (string) $studentId,
            'per_page'   => '1',
        ]));
        $pageBody = $this->assertSuccessResponse($pageRes);
        $this->assertCount(1, $pageBody['data']);
        $this->assertSame(4, $pageBody['pagination']['total']);

        $sumRes = $this->handleRequest($this->supporterRequest('GET', '/api/v1/tuition/summary')->withQueryParams([
            'student_id' => (string) $studentId,
        ]));
        $sumBody = $this->assertSuccessResponse($sumRes, [
            'amount_total',
            'paid_total',
            'remaining_total',
            'overdue_count',
            'terms_count',
        ]);
        $this->assertNull($sumBody['pagination']);
        // Cancelled term 4 (3,500,000) excluded from all aggregates
        $this->assertSame(6000000, $sumBody['data']['amount_total']);
        $this->assertSame(2500000, $sumBody['data']['paid_total']);
        $this->assertSame(3500000, $sumBody['data']['remaining_total']);
        $this->assertSame(1, $sumBody['data']['overdue_count']);
        $this->assertSame(3, $sumBody['data']['terms_count']);

        // Filtered summary: overdue=1 returns only term 1
        $overdueSumRes = $this->handleRequest($this->adminRequest('GET', '/api/v1/tuition/summary')->withQueryParams([
            'student_id' => (string) $studentId,
            'overdue'    => '1',
        ]));
        $overdueBody = $this->assertSuccessResponse($overdueSumRes);
        $this->assertSame(2000000, $overdueBody['data']['amount_total']);
        $this->assertSame(500000, $overdueBody['data']['paid_total']);
        $this->assertSame(1500000, $overdueBody['data']['remaining_total']);
        $this->assertSame(1, $overdueBody['data']['overdue_count']);
        $this->assertSame(1, $overdueBody['data']['terms_count']);
    }

    // -------------------------------------------------------------------------
    // 11. Audit Log Records Term Creation, Amount Change, set_as_default, Payment, and Cancel
    // -------------------------------------------------------------------------

    public function testAuditLogRecordsTermCreationAmountChangeAndSetAsDefault(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2000000);

        // 1) Create term
        $term = $this->createSingleTermViaApi($subId, 1, '2026-04-01', 2000000);
        $termId = $term['id'];

        // 2) Change amount AND set_as_default=true
        $patchRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/tuition/terms/{$termId}", [
            'amount'         => 1750000,
            'set_as_default' => true,
            'reason'         => 'تغییر شهریه و ثبت به عنوان پیش‌فرض اشتراک',
        ]));
        $this->assertSuccessResponse($patchRes);

        // 3) Record payment -> must log action=payment_recorded
        $payRes = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", [
            'amount'      => 500000,
            'paid_on'     => '2026-04-02',
            'method'      => 'card_transfer',
            'reference'   => 'AUD-100',
            'client_uuid' => self::uuidV4(),
        ]));
        $payBody = $this->assertCreatedResponse($payRes, ['id']);
        $paymentId = (int) $payBody['data']['id'];

        // 4) Create second term and cancel it -> must log action=term_cancelled
        $term2 = $this->createSingleTermViaApi($subId, 2, '2026-04-29', 1750000);
        $term2Id = $term2['id'];
        $cancelRes = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/tuition/terms/{$term2Id}", [
            'status' => 'cancelled',
            'reason' => 'انصراف قبل از شروع ترم دوم',
        ]));
        $this->assertSuccessResponse($cancelRes);

        // Verify term_created + term_updated in tuition_audit_log for term 1
        $termAuditRes = $this->handleRequest($this->adminRequest('GET', '/api/v1/tuition/audit-log')->withQueryParams([
            'entity_type' => 'tuition_term',
            'entity_id'   => (string) $termId,
        ]));
        $termAuditBody = $this->assertSuccessResponse($termAuditRes);
        $termActions = array_column($termAuditBody['data'], 'action');
        $this->assertContains('term_created', $termActions);
        $this->assertContains('term_updated', $termActions);

        // Verify subscription_default_fee_updated in tuition_audit_log for subscription
        $subAuditRes = $this->handleRequest($this->adminRequest('GET', '/api/v1/tuition/audit-log')->withQueryParams([
            'entity_type' => 'subscription',
            'entity_id'   => (string) $subId,
        ]));
        $subAuditBody = $this->assertSuccessResponse($subAuditRes);
        $this->assertNotEmpty($subAuditBody['data']);
        $this->assertSame('subscription_default_fee_updated', $subAuditBody['data'][0]['action']);
        $this->assertSame(2000000, $subAuditBody['data'][0]['before']['monthly_fee']);
        $this->assertSame(1750000, $subAuditBody['data'][0]['after']['monthly_fee']);

        // Verify payment_recorded in tuition_audit_log for payment
        $payAuditRes = $this->handleRequest($this->adminRequest('GET', '/api/v1/tuition/audit-log')->withQueryParams([
            'entity_type' => 'tuition_payment',
            'entity_id'   => (string) $paymentId,
        ]));
        $payAuditBody = $this->assertSuccessResponse($payAuditRes);
        $this->assertNotEmpty($payAuditBody['data']);
        $this->assertSame('payment_recorded', $payAuditBody['data'][0]['action']);
        $this->assertSame(500000, $payAuditBody['data'][0]['after']['amount']);

        // Verify term_cancelled in tuition_audit_log for term 2
        $cancelAuditRes = $this->handleRequest($this->adminRequest('GET', '/api/v1/tuition/audit-log')->withQueryParams([
            'entity_type' => 'tuition_term',
            'entity_id'   => (string) $term2Id,
        ]));
        $cancelAuditBody = $this->assertSuccessResponse($cancelAuditRes);
        $cancelActions = array_column($cancelAuditBody['data'], 'action');
        $this->assertContains('term_created', $cancelActions);
        $this->assertContains('term_cancelled', $cancelActions);
    }

    // -------------------------------------------------------------------------
    // 12. Student Statement Excludes Cancelled Terms From Totals
    // -------------------------------------------------------------------------

    public function testStudentStatementExcludesCancelledTermsFromTotals(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2000000);

        // Open term: 2,000,000 with 600,000 paid -> remaining 1,400,000
        $openTerm = $this->createSingleTermViaApi($subId, 1, '2026-04-01', 2000000);
        $this->assertCreatedResponse($this->handleRequest($this->supporterRequest(
            'POST',
            "/api/v1/tuition/terms/{$openTerm['id']}/payments",
            [
                'amount'      => 600000,
                'paid_on'     => '2026-04-02',
                'method'      => 'cash',
                'client_uuid' => self::uuidV4(),
            ]
        )));

        // Cancelled term: 3,000,000 -> MUST be excluded from totals
        $cancelTerm = $this->createSingleTermViaApi($subId, 2, '2026-04-29', 3000000, null, 'تست لغو');
        $this->assertSuccessResponse($this->handleRequest($this->adminRequest(
            'PATCH',
            "/api/v1/tuition/terms/{$cancelTerm['id']}",
            [
                'status' => 'cancelled',
                'reason' => 'لغو ترم دوم برای تست صورت‌حساب',
            ]
        )));

        $stmtRes = $this->handleRequest($this->supporterRequest('GET', "/api/v1/tuition/students/{$studentId}/statement"));
        $stmtBody = $this->assertSuccessResponse($stmtRes, ['student', 'totals', 'subscriptions']);

        $this->assertSame(2000000, $stmtBody['data']['totals']['amount']);
        $this->assertSame(600000, $stmtBody['data']['totals']['paid_total']);
        $this->assertSame(1400000, $stmtBody['data']['totals']['remaining']);
        $this->assertCount(2, $stmtBody['data']['subscriptions'][0]['terms']);
    }

    // -------------------------------------------------------------------------
    // 13. Term Remaining Uses Algebraic Sum Across Payments and Reversals
    // -------------------------------------------------------------------------

    public function testTermRemainingUsesAlgebraicSumOfPaymentsAndReversals(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2000000');
        $subId = $this->seedActiveSubscription($studentId, $courseId, 2000000);
        $today = IranDay::today();

        $term = $this->createSingleTermViaApi($subId, 1, $today, 2000000);
        $termId = $term['id'];

        // Payment 1: +800,000
        $p1Res = $this->handleRequest($this->supporterRequest('POST', "/api/v1/tuition/terms/{$termId}/payments", [
            'amount'      => 800000,
            'paid_on'     => $today,
            'method'      => 'card_transfer',
            'client_uuid' => self::uuidV4(),
        ]));
        $p1Id = (int) $this->assertCreatedResponse($p1Res, ['id'])['data']['id'];

        // Payment 2: +500,000 -> algebraic sum = 1,300,000, remaining = 700,000
        $this->assertCreatedResponse($this->handleRequest($this->supporterRequest(
            'POST',
            "/api/v1/tuition/terms/{$termId}/payments",
            [
                'amount'      => 500000,
                'paid_on'     => $today,
                'method'      => 'cash',
                'client_uuid' => self::uuidV4(),
            ]
        )));

        // Reversal of Payment 1: -800,000 -> algebraic sum = +800,000 + 500,000 - 800,000 = 500,000
        $this->assertCreatedResponse($this->handleRequest($this->adminRequest(
            'POST',
            "/api/v1/tuition/payments/{$p1Id}/reverse",
            ['reason' => 'برگشت قسط اول']
        )));

        $detailBody = $this->assertSuccessResponse(
            $this->handleRequest($this->supporterRequest('GET', "/api/v1/tuition/terms/{$termId}"))
        );
        $this->assertSame(500000, $detailBody['data']['paid_total']);
        $this->assertSame(1500000, $detailBody['data']['remaining']);
        $this->assertSame('partial', $detailBody['data']['settlement']);
        $this->assertCount(3, $detailBody['data']['payments']);

        // Summary also reflects exact algebraic sum
        $sumBody = $this->assertSuccessResponse(
            $this->handleRequest($this->supporterRequest('GET', '/api/v1/tuition/summary')->withQueryParams([
                'subscription_id' => (string) $subId,
            ]))
        );
        $this->assertSame(2000000, $sumBody['data']['amount_total']);
        $this->assertSame(500000, $sumBody['data']['paid_total']);
        $this->assertSame(1500000, $sumBody['data']['remaining_total']);

        // Final payment: +1,500,000 -> algebraic sum = 2,000,000, remaining = 0, settlement = paid
        $this->assertCreatedResponse($this->handleRequest($this->supporterRequest(
            'POST',
            "/api/v1/tuition/terms/{$termId}/payments",
            [
                'amount'      => 1500000,
                'paid_on'     => $today,
                'method'      => 'gateway',
                'client_uuid' => self::uuidV4(),
            ]
        )));

        $settledBody = $this->assertSuccessResponse(
            $this->handleRequest($this->supporterRequest('GET', "/api/v1/tuition/terms/{$termId}"))
        );
        $this->assertSame(2000000, $settledBody['data']['paid_total']);
        $this->assertSame(0, $settledBody['data']['remaining']);
        $this->assertSame('paid', $settledBody['data']['settlement']);
    }

    private function assertTriggerRejects(string $sql): void
    {
        try {
            $this->db->exec($sql);
            $this->fail("Expected immutability trigger to reject query: {$sql}");
        } catch (PDOException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $this->assertSame('45000', $sqlState, 'Expected SQLSTATE 45000 from immutability trigger, got: ' . $e->getMessage());
        }
    }
}
