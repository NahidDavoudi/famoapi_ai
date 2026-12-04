<?php

declare(strict_types=1);

namespace Tests\Modules\Subscription;

use App\Modules\Subscription\SubscriptionService;
use App\Modules\Tuition\TuitionRepository;
use RuntimeException;
use Tests\TestCase;

/**
 * PHPUnit tests for legacy subscription route guards:
 * 1) monthly_fee admin-only enforcement (supporter -> 403 FORBIDDEN), explicit integer >= 0 required on admin POST
 *    (no courses.price fallback), required fee_change_reason (<= 500 chars) on existing subscription fee changes,
 *    and atomic tuition_audit_log writes (subscription_created_with_fee / subscription_default_fee_updated).
 * 2) 409 TUITION_MANAGED_BY_TERMS lock on manual edits to tuition_status, last_payment_date, and tuition_due_date
 *    when the subscription already has at least one row in tuition_terms, while term-less subscriptions retain legacy behavior.
 */
final class SubscriptionLegacyTuitionGuardsTest extends TestCase
{
    /** @var int[] */
    private array $createdSubscriptionIds = [];
    /** @var int[] */
    private array $createdCourseIds = [];
    /** @var int[] */
    private array $createdStudentIds = [];

    protected function tearDown(): void
    {
        foreach ($this->createdSubscriptionIds as $subId) {
            try {
                $this->db->prepare('DELETE FROM tuition_terms WHERE subscription_id = ?')->execute([$subId]);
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

    private function seedCourse(string $price = '2500000'): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO courses (name, description, price, is_active, created_at)
             VALUES (:name, :description, :price, 1, NOW())'
        );
        $stmt->execute([
            ':name'        => 'Legacy Guard Course ' . uniqid(),
            ':description' => 'Subscription guard test course',
            ':price'       => $price,
        ]);

        $id = (int) $this->db->lastInsertId();
        $this->createdCourseIds[] = $id;
        return $id;
    }

    private function seedSubscription(
        int $studentId,
        int $courseId,
        int $monthlyFee = 2500000,
        string $tuitionStatus = 'unpaid',
        ?string $dueDate = '2026-06-01',
        ?string $lastPaymentDate = null
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO subscriptions (
                course_id, student_id, status, is_active, monthly_fee, tuition_status,
                tuition_due_date, last_payment_date, created_at, updated_at
             ) VALUES (
                :course_id, :student_id, \'active\', 1, :monthly_fee, :tuition_status,
                :tuition_due_date, :last_payment_date, NOW(), NOW()
             )'
        );
        $stmt->execute([
            ':course_id'         => $courseId,
            ':student_id'        => $studentId,
            ':monthly_fee'       => $monthlyFee,
            ':tuition_status'    => $tuitionStatus,
            ':tuition_due_date'  => $dueDate,
            ':last_payment_date' => $lastPaymentDate,
        ]);

        $id = (int) $this->db->lastInsertId();
        $this->createdSubscriptionIds[] = $id;
        return $id;
    }

    private function seedTermForSubscription(int $subscriptionId, int $amount = 2500000): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tuition_terms (
                subscription_id, term_number, start_date, end_date, due_date, amount, status, created_by, created_at, updated_at
             ) VALUES (
                :subscription_id, 1, \'2026-05-01\', \'2026-05-28\', \'2026-05-28\', :amount, \'open\', 1, NOW(), NOW()
             )'
        );
        $stmt->execute([
            ':subscription_id' => $subscriptionId,
            ':amount'          => $amount,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchAuditLogsForSubscription(int $subscriptionId, ?string $action = null): array
    {
        $sql = "SELECT * FROM tuition_audit_log WHERE entity_type = 'subscription' AND entity_id = :id";
        $params = [':id' => $subscriptionId];
        if ($action !== null) {
            $sql .= ' AND action = :action';
            $params[':action'] = $action;
        }
        $sql .= ' ORDER BY id ASC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    // -------------------------------------------------------------------------
    // Requirement 1: monthly_fee RBAC (admin-only; supporter -> 403 FORBIDDEN)
    // -------------------------------------------------------------------------

    public function testSupporterSendingMonthlyFeeOnCreateGets403NotSilentIgnore(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');

        // POST /api/v1/subscriptions with non-zero monthly_fee -> 403 FORBIDDEN
        $res1 = $this->handleRequest($this->supporterRequest('POST', '/api/v1/subscriptions', [
            'student_id'  => $studentId,
            'course_id'   => $courseId,
            'monthly_fee' => 1500000,
        ]));
        $this->assertJsonResponse($res1, 403, null, 'FORBIDDEN');

        // POST /api/v1/subscriptions with monthly_fee = 0 -> 403 FORBIDDEN
        $res2 = $this->handleRequest($this->supporterRequest('POST', '/api/v1/subscriptions', [
            'student_id'  => $studentId,
            'course_id'   => $courseId,
            'monthly_fee' => 0,
        ]));
        $this->assertJsonResponse($res2, 403, null, 'FORBIDDEN');

        // POST /api/v1/courses/{id}/enroll with monthly_fee -> 403 FORBIDDEN
        $res3 = $this->handleRequest($this->supporterRequest('POST', "/api/v1/courses/{$courseId}/enroll", [
            'student_id'  => $studentId,
            'monthly_fee' => 1200000,
        ]));
        $this->assertJsonResponse($res3, 403, null, 'FORBIDDEN');

        // Confirm no subscription was created silently
        $this->assertNull($this->fetchOne('subscriptions', [
            'student_id' => $studentId,
            'course_id'  => $courseId,
        ]));
    }

    public function testSupporterSendingMonthlyFeeOnUpdateEndpointsGets403(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');
        $subId = $this->seedSubscription($studentId, $courseId, 2500000);

        // PUT /api/v1/subscriptions/{id}
        $resPut = $this->handleRequest($this->supporterRequest('PUT', "/api/v1/subscriptions/{$subId}", [
            'monthly_fee'       => 1800000,
            'fee_change_reason' => 'supporter attempt',
        ]));
        $this->assertJsonResponse($resPut, 403, null, 'FORBIDDEN');

        // PATCH /api/v1/subscriptions/{id}/tuition
        $resPatchTuition = $this->handleRequest($this->supporterRequest('PATCH', "/api/v1/subscriptions/{$subId}/tuition", [
            'monthly_fee'       => 1800000,
            'fee_change_reason' => 'supporter attempt',
        ]));
        $this->assertJsonResponse($resPatchTuition, 403, null, 'FORBIDDEN');

        // PUT /api/v1/subscriptions/{id}/tuition
        $resPutTuition = $this->handleRequest($this->supporterRequest('PUT', "/api/v1/subscriptions/{$subId}/tuition", [
            'monthly_fee'       => 0,
            'fee_change_reason' => 'supporter attempt',
        ]));
        $this->assertJsonResponse($resPutTuition, 403, null, 'FORBIDDEN');

        // Verify DB monthly_fee remained untouched
        $row = $this->fetchOne('subscriptions', ['id' => $subId]);
        $this->assertSame(2500000, (int) $row['monthly_fee']);
    }

    // -------------------------------------------------------------------------
    // Requirement 1: Admin POST explicit monthly_fee >= 0 & audit log
    // -------------------------------------------------------------------------

    public function testAdminCreateSubscriptionRejectsMissingOrInvalidMonthlyFeeWithoutFallback(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        // Persian digits & commas in courses.price MUST NOT be used as fallback for admin
        $courseId = $this->seedCourse('۲,۵۰۰,۰۰۰');

        $invalidPayloads = [
            // Omitted monthly_fee
            ['student_id' => $studentId, 'course_id' => $courseId, 'status' => 'active'],
            // Explicit null
            ['student_id' => $studentId, 'course_id' => $courseId, 'monthly_fee' => null],
            // Empty string
            ['student_id' => $studentId, 'course_id' => $courseId, 'monthly_fee' => ''],
            // Negative integer
            ['student_id' => $studentId, 'course_id' => $courseId, 'monthly_fee' => -50000],
            // String instead of integer
            ['student_id' => $studentId, 'course_id' => $courseId, 'monthly_fee' => '2500000'],
            // Float instead of integer
            ['student_id' => $studentId, 'course_id' => $courseId, 'monthly_fee' => 2500000.5],
            // Boolean instead of integer
            ['student_id' => $studentId, 'course_id' => $courseId, 'monthly_fee' => true],
        ];

        foreach ($invalidPayloads as $payload) {
            $res = $this->handleRequest($this->adminRequest('POST', '/api/v1/subscriptions', $payload));
            $this->assertValidationError($res);
        }

        // Also via POST /api/v1/courses/{id}/enroll without monthly_fee
        $enrollRes = $this->handleRequest($this->adminRequest('POST', "/api/v1/courses/{$courseId}/enroll", [
            'student_id' => $studentId,
            'status'     => 'active',
        ]));
        $this->assertValidationError($enrollRes);
    }

    public function testAdminCreateSubscriptionWithExplicitZeroAndCustomFeeWritesAuditLog(): void
    {
        $studentId1 = $this->seedStudent();
        $this->createdStudentIds[] = $studentId1;
        $studentId2 = $this->seedStudent();
        $this->createdStudentIds[] = $studentId2;
        $courseId = $this->seedCourse('2500000');

        // 1) Explicit 0 (exempt)
        $resZero = $this->handleRequest($this->adminRequest('POST', '/api/v1/subscriptions', [
            'student_id'        => $studentId1,
            'course_id'         => $courseId,
            'status'            => 'active',
            'monthly_fee'       => 0,
            'fee_change_reason' => 'معافیت بورسیه',
        ]));
        $bodyZero = $this->assertCreatedResponse($resZero, ['id', 'monthly_fee']);
        $subZeroId = (int) $bodyZero['data']['id'];
        $this->createdSubscriptionIds[] = $subZeroId;
        $this->assertSame(0, $bodyZero['data']['monthly_fee']);

        $logsZero = $this->fetchAuditLogsForSubscription($subZeroId, 'subscription_created_with_fee');
        $this->assertCount(1, $logsZero);
        $this->assertSame('admin', $logsZero[0]['actor_role']);
        $this->assertNull($logsZero[0]['before_json']);
        $afterZero = json_decode((string) $logsZero[0]['after_json'], true);
        $this->assertSame(0, $afterZero['monthly_fee']);
        $this->assertSame('معافیت بورسیه', $logsZero[0]['reason']);

        // 2) Explicit custom fee different from course price
        $resCustom = $this->handleRequest($this->adminRequest('POST', '/api/v1/subscriptions', [
            'student_id'        => $studentId2,
            'course_id'         => $courseId,
            'status'            => 'active',
            'monthly_fee'       => 1850000,
            'fee_change_reason' => 'تخفیف ثبت‌نام زودهنگام',
        ]));
        $bodyCustom = $this->assertCreatedResponse($resCustom, ['id', 'monthly_fee']);
        $subCustomId = (int) $bodyCustom['data']['id'];
        $this->createdSubscriptionIds[] = $subCustomId;
        $this->assertSame(1850000, $bodyCustom['data']['monthly_fee']);

        $logsCustom = $this->fetchAuditLogsForSubscription($subCustomId, 'subscription_created_with_fee');
        $this->assertCount(1, $logsCustom);
        $afterCustom = json_decode((string) $logsCustom[0]['after_json'], true);
        $this->assertSame(1850000, $afterCustom['monthly_fee']);
        $this->assertSame('تخفیف ثبت‌نام زودهنگام', $logsCustom[0]['reason']);
    }

    // -------------------------------------------------------------------------
    // Requirement 1: Existing subscription monthly_fee change requires reason + audit log
    // -------------------------------------------------------------------------

    public function testAdminUpdateMonthlyFeeRequiresValidReasonAndWritesAuditLog(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');
        $subId = $this->seedSubscription($studentId, $courseId, 2500000);

        // Missing fee_change_reason on PUT /subscriptions/{id} -> 422
        $resMissing = $this->handleRequest($this->adminRequest('PUT', "/api/v1/subscriptions/{$subId}", [
            'monthly_fee' => 2100000,
        ]));
        $this->assertValidationError($resMissing);

        // Blank whitespace fee_change_reason -> 422
        $resBlank = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/subscriptions/{$subId}/tuition", [
            'monthly_fee'       => 2100000,
            'fee_change_reason' => '   ',
        ]));
        $this->assertValidationError($resBlank);

        // Over 500 Persian characters -> 422
        $tooLongReason = str_repeat('ت', 501);
        $resTooLong = $this->handleRequest($this->adminRequest('PUT', "/api/v1/subscriptions/{$subId}/tuition", [
            'monthly_fee'       => 2100000,
            'fee_change_reason' => $tooLongReason,
        ]));
        $this->assertValidationError($resTooLong);

        // Still unchanged in DB
        $this->assertSame(2500000, (int) $this->fetchOne('subscriptions', ['id' => $subId])['monthly_fee']);

        // Valid change via PUT /api/v1/subscriptions/{id} (2500000 -> 2100000)
        $resOk1 = $this->handleRequest($this->adminRequest('PUT', "/api/v1/subscriptions/{$subId}", [
            'monthly_fee'       => 2100000,
            'fee_change_reason' => 'تخفیف وفاداری ترم دوم',
        ]));
        $body1 = $this->assertSuccessResponse($resOk1, ['id', 'monthly_fee']);
        $this->assertSame(2100000, $body1['data']['monthly_fee']);

        // Valid change to 0 (exempt) via PATCH /api/v1/subscriptions/{id}/tuition (2100000 -> 0)
        $resOk2 = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/subscriptions/{$subId}/tuition", [
            'monthly_fee'       => 0,
            'fee_change_reason' => 'معافیت کامل با تایید مدیریت',
        ]));
        $body2 = $this->assertSuccessResponse($resOk2, ['id', 'monthly_fee']);
        $this->assertSame(0, $body2['data']['monthly_fee']);

        // Valid change via PUT /api/v1/subscriptions/{id}/tuition (0 -> 1900000)
        $resOk3 = $this->handleRequest($this->adminRequest('PUT', "/api/v1/subscriptions/{$subId}/tuition", [
            'monthly_fee'       => 1900000,
            'fee_change_reason' => 'بازگشت به تعرفه عادی با تخفیف',
        ]));
        $body3 = $this->assertSuccessResponse($resOk3, ['id', 'monthly_fee']);
        $this->assertSame(1900000, $body3['data']['monthly_fee']);

        // Verify all 3 audit log entries exist with accurate before/after/reason
        $logs = $this->fetchAuditLogsForSubscription($subId, 'subscription_default_fee_updated');
        $this->assertCount(3, $logs);

        $this->assertSame(['monthly_fee' => 2500000], json_decode((string) $logs[0]['before_json'], true));
        $this->assertSame(['monthly_fee' => 2100000], json_decode((string) $logs[0]['after_json'], true));
        $this->assertSame('تخفیف وفاداری ترم دوم', $logs[0]['reason']);

        $this->assertSame(['monthly_fee' => 2100000], json_decode((string) $logs[1]['before_json'], true));
        $this->assertSame(['monthly_fee' => 0], json_decode((string) $logs[1]['after_json'], true));
        $this->assertSame('معافیت کامل با تایید مدیریت', $logs[1]['reason']);

        $this->assertSame(['monthly_fee' => 0], json_decode((string) $logs[2]['before_json'], true));
        $this->assertSame(['monthly_fee' => 1900000], json_decode((string) $logs[2]['after_json'], true));
        $this->assertSame('بازگشت به تعرفه عادی با تخفیف', $logs[2]['reason']);
    }

    public function testAuditLogFailureRollsBackCreateAndFeeUpdateAtomically(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');
        $existingSubId = $this->seedSubscription($studentId, $courseId, 2500000);

        $failingRepo = new class($this->db) extends TuitionRepository {
            public function insertAuditLog(array $data): int
            {
                throw new RuntimeException('Simulated tuition_audit_log write failure');
            }
        };
        $service = new SubscriptionService($failingRepo);

        // 1) Create must roll back completely when audit log fails
        $studentId2 = $this->seedStudent();
        $this->createdStudentIds[] = $studentId2;
        try {
            $service->create([
                'student_id'  => $studentId2,
                'course_id'   => $courseId,
                'status'      => 'active',
                'monthly_fee' => 1700000,
            ], ['id' => 1, 'role' => 'admin', 'ip_address' => '127.0.0.1']);
            $this->fail('Expected RuntimeException from simulated audit log failure on create');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated tuition_audit_log write failure', $e->getMessage());
        }
        $this->assertNull($this->fetchOne('subscriptions', [
            'student_id' => $studentId2,
            'course_id'  => $courseId,
        ]));

        // 2) Update monthly_fee must roll back completely when audit log fails
        try {
            $service->update($existingSubId, [
                'monthly_fee'       => 1600000,
                'fee_change_reason' => 'Should roll back',
            ], ['id' => 1, 'role' => 'admin', 'ip_address' => '127.0.0.1']);
            $this->fail('Expected RuntimeException from simulated audit log failure on update');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Simulated tuition_audit_log write failure', $e->getMessage());
        }
        $this->assertSame(2500000, (int) $this->fetchOne('subscriptions', ['id' => $existingSubId])['monthly_fee']);
    }

    // -------------------------------------------------------------------------
    // Requirement 2: 409 lock on flat tuition fields when subscription has terms
    // -------------------------------------------------------------------------

    public function testSubscriptionWithTermsRejectsManualFlatTuitionFieldsWith409(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');
        $subId = $this->seedSubscription($studentId, $courseId, 2500000, 'unpaid', '2026-05-28', null);
        $this->seedTermForSubscription($subId, 2500000);

        $blockedPayloads = [
            ['tuition_status' => 'paid'],
            ['last_payment_date' => '2026-05-10'],
            ['tuition_due_date' => '2026-06-15'],
        ];

        $endpoints = [
            ['PUT', "/api/v1/subscriptions/{$subId}"],
            ['PATCH', "/api/v1/subscriptions/{$subId}/tuition"],
            ['PUT', "/api/v1/subscriptions/{$subId}/tuition"],
        ];

        foreach ($endpoints as [$method, $uri]) {
            foreach ($blockedPayloads as $payload) {
                // Admin blocked with 409
                $adminRes = $this->handleRequest($this->adminRequest($method, $uri, $payload));
                $adminBody = $this->assertJsonResponse($adminRes, 409, null, 'TUITION_MANAGED_BY_TERMS');
                $this->assertSame('وضعیت شهریه از روی ترم‌ها محاسبه می‌شود', $adminBody['error']['message']);

                // Supporter blocked with 409
                $supRes = $this->handleRequest($this->supporterRequest($method, $uri, $payload));
                $supBody = $this->assertJsonResponse($supRes, 409, null, 'TUITION_MANAGED_BY_TERMS');
                $this->assertSame('وضعیت شهریه از روی ترم‌ها محاسبه می‌شود', $supBody['error']['message']);
            }
        }

        // Verify DB flat columns were never altered
        $row = $this->fetchOne('subscriptions', ['id' => $subId]);
        $this->assertSame('unpaid', $row['tuition_status']);
        $this->assertSame('2026-05-28', $row['tuition_due_date']);
        $this->assertNull($row['last_payment_date']);
    }

    public function testSubscriptionWithTermsStillAllowsTuitionNotesAndAdminMonthlyFeeAndNote(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');
        $subId = $this->seedSubscription($studentId, $courseId, 2500000, 'unpaid', '2026-05-28', null);
        $this->seedTermForSubscription($subId, 2500000);

        // Supporter can still update tuition_notes
        $resNotes = $this->handleRequest($this->supporterRequest('PATCH', "/api/v1/subscriptions/{$subId}/tuition", [
            'tuition_notes' => 'هماهنگ شده با والدین',
        ]));
        $bodyNotes = $this->assertSuccessResponse($resNotes, ['id', 'tuition_notes']);
        $this->assertSame('هماهنگ شده با والدین', $bodyNotes['data']['tuition_notes']);

        // Admin can still update monthly_fee (with fee_change_reason) on a subscription that has terms
        $resFee = $this->handleRequest($this->adminRequest('PATCH', "/api/v1/subscriptions/{$subId}/tuition", [
            'monthly_fee'       => 2200000,
            'fee_change_reason' => 'اصلاح مبلغ پیش‌فرض برای ترم‌های آتی',
        ]));
        $bodyFee = $this->assertSuccessResponse($resFee, ['id', 'monthly_fee']);
        $this->assertSame(2200000, $bodyFee['data']['monthly_fee']);

        // Admin can still update non-tuition fields like note via PUT /subscriptions/{id}
        $resNote = $this->handleRequest($this->adminRequest('PUT', "/api/v1/subscriptions/{$subId}", [
            'note' => 'یادداشت عمومی اشتراک',
        ]));
        $bodyNote = $this->assertSuccessResponse($resNote, ['id', 'note']);
        $this->assertSame('یادداشت عمومی اشتراک', $bodyNote['data']['note']);
    }

    public function testSubscriptionWithoutTermsRetainsLegacyFlatTuitionBehavior(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');
        $subId = $this->seedSubscription($studentId, $courseId, 2500000, 'unpaid', '2026-05-28', null);

        // Supporter can still update flat tuition fields when subscription has NO terms
        $resSup = $this->handleRequest($this->supporterRequest('PATCH', "/api/v1/subscriptions/{$subId}/tuition", [
            'tuition_status'    => 'paid',
            'last_payment_date' => '2026-05-12',
            'tuition_due_date'  => '2026-06-12',
            'tuition_notes'     => 'پرداخت دستی قدیمی',
        ]));
        $bodySup = $this->assertSuccessResponse($resSup, ['id', 'tuition_status', 'last_payment_date', 'tuition_due_date']);
        $this->assertSame('paid', $bodySup['data']['tuition_status']);
        $this->assertSame('2026-05-12', $bodySup['data']['last_payment_date']);
        $this->assertSame('2026-06-12', $bodySup['data']['tuition_due_date']);

        // Admin can also update flat tuition fields via PUT /subscriptions/{id} when NO terms exist
        $resAdmin = $this->handleRequest($this->adminRequest('PUT', "/api/v1/subscriptions/{$subId}", [
            'tuition_status'   => 'partial',
            'tuition_due_date' => '2026-06-20',
        ]));
        $bodyAdmin = $this->assertSuccessResponse($resAdmin, ['id', 'tuition_status', 'tuition_due_date']);
        $this->assertSame('partial', $bodyAdmin['data']['tuition_status']);
        $this->assertSame('2026-06-20', $bodyAdmin['data']['tuition_due_date']);
    }
}
