<?php

declare(strict_types=1);

namespace Tests\Modules\Students;

use App\Core\Database;
use App\Modules\Students\StudentService;
use PDO;
use PHPUnit\Framework\TestCase;

final class StudentAnalyticsExamTrendTest extends TestCase
{
    private PDO $db;
    private StudentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, role TEXT, linked_id INTEGER)');
        $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, grade INTEGER, field TEXT)');
        $this->db->exec('CREATE TABLE exam_results (id INTEGER PRIMARY KEY AUTOINCREMENT, student_id INTEGER, exam_date TEXT, subject TEXT, chapter TEXT NULL, total_q INTEGER DEFAULT 0, correct INTEGER DEFAULT 0, wrong INTEGER DEFAULT 0, skipped INTEGER DEFAULT 0, percentage REAL)');

        $this->db->exec("INSERT INTO students VALUES (10, 'علی رضایی', 12, 'تجربی')");
        $this->db->exec("INSERT INTO exam_results (student_id, exam_date, subject, chapter, total_q, correct, wrong, skipped, percentage) VALUES
            (10, '2026-12-01', 'فیزیک', 'حرکت‌شناسی', 20, 4, 6, 10, 10.0),
            (10, '2026-12-08', 'فیزیک', 'دینامیک', 20, 10, 2, 8, 46.7),
            (10, '2026-12-01', 'زیست', 'سلول', 20, 2, 8, 10, -3.3),
            (10, '2026-12-08', 'زیست‌شناسی', 'ژنتیک', 20, 12, 3, 5, 55.0)");

        $this->service = new StudentService();
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    public function testCanonicalizesPerSubjectTrendsAndComputesRatesAndNegativePercentages(): void
    {
        $res = $this->service->getAnalyticsExamTrend(10);

        self::assertCount(2, $res['trend']); // 2026-12-01 and 2026-12-08
        self::assertNull($res['active_subject']);

        // Raw 'زیست' and 'زیست‌شناسی' merged into ONE canonical series
        self::assertArrayHasKey('زیست‌شناسی', $res['subject_trends']);
        self::assertArrayNotHasKey('زیست', $res['subject_trends']);
        self::assertCount(2, $res['subject_trends']['زیست‌شناسی']);
        self::assertSame(-3.3, $res['subject_trends']['زیست‌شناسی'][0]['percentage']);
        self::assertSame(55.0, $res['subject_trends']['زیست‌شناسی'][1]['percentage']);

        // Physics summary check
        $phys = null;
        foreach ($res['subjects_summary'] as $row) {
            if ($row['subject'] === 'فیزیک') {
                $phys = $row;
                break;
            }
        }
        self::assertNotNull($phys);
        self::assertSame(2, $phys['exam_count']);
        self::assertSame(10.0, $phys['previous_percentage']);
        self::assertSame(46.7, $phys['latest_percentage']);
        self::assertSame(36.7, $phys['delta']);
        self::assertSame(46.7, $phys['best_percentage']);
        self::assertSame(10.0, $phys['worst_percentage']);
        // Total: 14 correct, 8 wrong, 18 skipped / 40 total
        self::assertSame(63.6, $phys['accuracy']); // 14 / 22 * 100
        self::assertSame(55.0, $phys['attempt_rate']); // 22 / 40 * 100
        self::assertSame(6.7, $phys['negative_penalty']); // 8 / 120 * 100

        // Filtered by alias 'زیست'
        $filtered = $this->service->getAnalyticsExamTrend(10, 'زیست');
        self::assertSame('زیست‌شناسی', $filtered['active_subject']);
        self::assertCount(2, $filtered['trend']);
        self::assertSame(-3.3, $filtered['trend'][0]['avg_percentage']);
        self::assertSame(55.0, $filtered['trend'][1]['avg_percentage']);
    }
}
