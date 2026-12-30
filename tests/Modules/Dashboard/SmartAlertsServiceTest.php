<?php

declare(strict_types=1);

namespace Tests\Modules\Dashboard;

use App\Modules\Dashboard\SmartAlertsService;
use PHPUnit\Framework\TestCase;

final class SmartAlertsServiceTest extends TestCase
{
    public function testLowRiskWhenAllSignalsClean(): void
    {
        $res = SmartAlertsService::evaluateStudentRisk([
            'recent_absences'       => 0,
            'overdue_amount'        => 0,
            'overdue_terms_count'   => 0,
            'days_since_report'     => 1,
            'exam_drop'             => 2.5,
            'recent_avg_percentage' => 75.0,
        ]);

        $this->assertSame(0, $res['risk_score']);
        $this->assertSame('low', $res['risk_level']);
        $this->assertSame([], $res['reasons']);
    }

    public function testMediumRiskForOverdueTuitionAndAbsences(): void
    {
        $res = SmartAlertsService::evaluateStudentRisk([
            'recent_absences'     => 2,
            'overdue_amount'      => 1500000,
            'overdue_terms_count' => 1,
        ]);

        $this->assertSame(40, $res['risk_score']);
        $this->assertSame('medium', $res['risk_level']);
        $this->assertCount(2, $res['reasons']);
    }

    public function testHighRiskClampedTo100WithAllReasons(): void
    {
        $res = SmartAlertsService::evaluateStudentRisk([
            'recent_absences'       => 5,
            'overdue_amount'        => 3000000,
            'overdue_terms_count'   => 2,
            'days_since_report'     => 12,
            'exam_drop'             => 24.5,
            'recent_avg_percentage' => 22.0,
        ]);

        $this->assertSame(100, $res['risk_score']);
        $this->assertSame('high', $res['risk_level']);
        $this->assertCount(5, $res['reasons']);
    }
}
