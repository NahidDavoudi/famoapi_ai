<?php

declare(strict_types=1);

namespace Tests\Modules\Subscription;

use Tests\TestCase;

/**
 * Security tests verifying that student role cannot inject tuition fields
 * via POST /api/v1/subscriptions or POST /api/v1/courses/{id}/enroll.
 */
final class SubscriptionSecurityTest extends TestCase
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
            $this->db->prepare('DELETE FROM subscriptions WHERE id = ?')->execute([$subId]);
        }
        foreach ($this->createdCourseIds as $courseId) {
            $this->db->prepare('DELETE FROM courses WHERE id = ?')->execute([$courseId]);
        }
        foreach ($this->createdStudentIds as $studentId) {
            $this->db->prepare('DELETE FROM users WHERE role = \'student\' AND linked_id = ?')->execute([$studentId]);
            $this->db->prepare('DELETE FROM students WHERE id = ?')->execute([$studentId]);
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
            ':name'        => 'Test Course ' . uniqid(),
            ':description' => 'Security test course',
            ':price'       => $price,
        ]);

        $id = (int) $this->db->lastInsertId();
        $this->createdCourseIds[] = $id;
        return $id;
    }

    public function testStudentCannotOverrideTuitionFieldsOnCreateSubscription(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('3200000');

        $request = $this->studentRequest('POST', '/api/v1/subscriptions', $studentId, [
            'course_id'         => $courseId,
            'monthly_fee'       => 0,
            'tuition_status'    => 'paid',
            'tuition_due_date'  => '2099-12-31',
            'last_payment_date' => '2026-01-01',
            'tuition_notes'     => 'self-marked paid',
            'status'            => 'active',
        ]);

        $response = $this->handleRequest($request);
        $body = $this->assertCreatedResponse($response, ['id', 'monthly_fee', 'tuition_status', 'status']);
        $data = $body['data'];
        $this->createdSubscriptionIds[] = (int) $data['id'];

        $this->assertSame(3200000, $data['monthly_fee']);
        $this->assertSame('unpaid', $data['tuition_status']);
        $this->assertSame('pending', $data['status']);
        $this->assertNotSame('2099-12-31', $data['tuition_due_date']);
        $this->assertNull($data['last_payment_date']);
        $this->assertNull($data['tuition_notes']);
    }

    public function testStudentCannotOverrideTuitionFieldsOnEnrollCourse(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('1800000');

        $request = $this->studentRequest('POST', "/api/v1/courses/{$courseId}/enroll", $studentId, [
            'monthly_fee'       => 0,
            'tuition_status'    => 'paid',
            'tuition_due_date'  => '2099-01-01',
            'last_payment_date' => '2026-05-05',
            'tuition_notes'     => 'forged note',
        ]);

        $response = $this->handleRequest($request);
        $body = $this->assertCreatedResponse($response, ['id', 'monthly_fee', 'tuition_status']);
        $data = $body['data'];
        $this->createdSubscriptionIds[] = (int) $data['id'];

        $this->assertSame(1800000, $data['monthly_fee']);
        $this->assertSame('unpaid', $data['tuition_status']);
        $this->assertSame('pending', $data['status']);
        $this->assertNotSame('2099-01-01', $data['tuition_due_date']);
        $this->assertNull($data['last_payment_date']);
        $this->assertNull($data['tuition_notes']);
    }

    public function testStudentInvalidTuitionValuesAreSilentlyIgnoredWithoutError(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('1500000');

        $request = $this->studentRequest('POST', '/api/v1/subscriptions', $studentId, [
            'course_id'      => $courseId,
            'monthly_fee'    => 'not-a-number',
            'tuition_status' => 'totally-invalid-status',
        ]);

        $response = $this->handleRequest($request);
        $body = $this->assertCreatedResponse($response, ['id', 'monthly_fee', 'tuition_status']);
        $data = $body['data'];
        $this->createdSubscriptionIds[] = (int) $data['id'];

        $this->assertSame(1500000, $data['monthly_fee']);
        $this->assertSame('unpaid', $data['tuition_status']);
    }

    public function testAdminCanStillSpecifyTuitionFieldsOnCreateSubscription(): void
    {
        $studentId = $this->seedStudent();
        $this->createdStudentIds[] = $studentId;
        $courseId = $this->seedCourse('2500000');

        $request = $this->adminRequest('POST', '/api/v1/subscriptions', [
            'student_id'     => $studentId,
            'course_id'      => $courseId,
            'status'         => 'active',
            'monthly_fee'    => 2000000,
            'tuition_status' => 'exempt',
            'tuition_notes'  => 'Scholarship discount',
        ]);

        $response = $this->handleRequest($request);
        $body = $this->assertCreatedResponse($response, ['id', 'monthly_fee', 'tuition_status']);
        $data = $body['data'];
        $this->createdSubscriptionIds[] = (int) $data['id'];

        $this->assertSame(2000000, $data['monthly_fee']);
        $this->assertSame('exempt', $data['tuition_status']);
        $this->assertSame('active', $data['status']);
        $this->assertSame('Scholarship discount', $data['tuition_notes']);
    }
}
