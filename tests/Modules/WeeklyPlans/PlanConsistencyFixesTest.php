<?php

declare(strict_types=1);

namespace Tests\Modules\WeeklyPlans;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\Migrator;
use App\Modules\ActivityLogs\ActivityLog;
use App\Modules\Topics\Topic;
use App\Modules\WeeklyPlans\ColorRules;
use App\Modules\WeeklyPlans\PlanService;
use App\Modules\WeeklyPlans\PlanTemplate;
use App\Modules\WeeklyPlans\WeeklyPlan;
use PHPUnit\Framework\TestCase;

final class PlanConsistencyFixesTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        if (class_exists(\Pdo\Sqlite::class)) {
            $this->pdo = new \Pdo\Sqlite('sqlite::memory:');
            $this->pdo->createFunction('NOW', static fn (): string => gmdate('Y-m-d H:i:s'));
        } else {
            $this->pdo = new \PDO('sqlite::memory:');
            $this->pdo->sqliteCreateFunction('NOW', static fn (): string => gmdate('Y-m-d H:i:s'));
        }
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE students (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                grade INTEGER NOT NULL,
                field TEXT DEFAULT NULL,
                phone TEXT DEFAULT NULL,
                national_id TEXT DEFAULT NULL,
                chat_id INTEGER DEFAULT NULL,
                supporter_id TEXT DEFAULT NULL,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT DEFAULT NULL
            );
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                linked_id INTEGER DEFAULT NULL,
                role TEXT DEFAULT 'student',
                username TEXT DEFAULT NULL
            );
            CREATE TABLE weekly_plans (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                student_id INTEGER NOT NULL,
                week_date TEXT NOT NULL,
                weekly_notes TEXT DEFAULT NULL,
                times_json TEXT DEFAULT NULL,
                created_at TEXT DEFAULT NULL,
                updated_at TEXT DEFAULT NULL,
                UNIQUE (student_id, week_date)
            );
            CREATE TABLE events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                plan_id INTEGER NOT NULL,
                student_id INTEGER NOT NULL,
                day_index INTEGER NOT NULL,
                day_name TEXT NOT NULL,
                time_index INTEGER NOT NULL,
                time_label TEXT DEFAULT NULL,
                span_days INTEGER NOT NULL DEFAULT 1,
                span_slots INTEGER NOT NULL DEFAULT 1,
                topic_id TEXT DEFAULT NULL,
                topic_path TEXT DEFAULT NULL,
                topic_path_short TEXT DEFAULT NULL,
                topic_label TEXT DEFAULT NULL,
                subject_name TEXT DEFAULT NULL,
                selected_grade TEXT DEFAULT NULL,
                title TEXT DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                color TEXT DEFAULT 'green',
                created_at TEXT DEFAULT NULL,
                updated_at TEXT DEFAULT NULL
            );
            CREATE TABLE event_topics (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_id INTEGER NOT NULL,
                topic_id TEXT DEFAULT NULL,
                topic_label TEXT DEFAULT NULL,
                topic_path TEXT DEFAULT NULL,
                topic_path_short TEXT DEFAULT NULL,
                position INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE plan_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                student_id INTEGER DEFAULT NULL,
                week_date TEXT DEFAULT NULL,
                items_json TEXT DEFAULT NULL,
                created_at TEXT DEFAULT NULL,
                updated_at TEXT DEFAULT NULL
            );
            CREATE TABLE planner_color_rules (
                id INTEGER PRIMARY KEY,
                rules_json TEXT NOT NULL,
                updated_by INTEGER DEFAULT NULL,
                created_at TEXT DEFAULT NULL,
                updated_at TEXT DEFAULT NULL
            );
            SQL);

        $this->pdo->exec("INSERT INTO students (id, name, grade, field, is_active) VALUES (1, 'Ali', 12, 'زبان', 1)");
        $this->pdo->exec("INSERT INTO students (id, name, grade, field, is_active) VALUES (2, 'Sara', 11, 'تجربی', 1)");
        $this->pdo->exec("INSERT INTO students (id, name, grade, field, is_active) VALUES (3, 'Ali', 12, 'ریاضی', 0)");
        Database::setConnection($this->pdo);
    }

    protected function tearDown(): void
    {
        Database::reset();
    }

    public function testColorRulesSaveGetResetAndValidate(): void
    {
        $initial = ColorRules::get();
        self::assertNull($initial['rules']);
        self::assertNull($initial['updated_at']);

        $saved = ColorRules::save([
            'priority' => 'subject',
            'palette' => [
                ['id' => 'c_test_1', 'label' => 'آبی', 'bg' => '#DBEAFE', 'border' => '#60a5fa', 'text' => '#1e3a8a'],
            ],
            'activityGroups' => [
                ['label' => 'آزمون', 'items' => [['value' => 'تحلیل', 'label' => 'تحلیل'], ['value' => '__custom__', 'label' => 'سفارشی', 'custom' => true]]],
            ],
            'activities' => ['تحلیل' => 'c_test_1', 'نامعتبر' => 'missing_color'],
            'subjects' => ['شیمی' => 'c_test_1'],
        ], 7);

        self::assertSame('subject', $saved['rules']['priority']);
        self::assertSame('#dbeafe', $saved['rules']['palette'][0]['bg']);
        self::assertCount(1, $saved['rules']['activityGroups'][0]['items']);
        self::assertSame(['تحلیل' => 'c_test_1'], $saved['rules']['activities']);
        self::assertNotEmpty($saved['updated_at']);

        $loaded = ColorRules::get();
        self::assertSame($saved['rules'], $loaded['rules']);

        ColorRules::reset();
        self::assertNull(ColorRules::get()['rules']);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);
        try {
            ColorRules::save(['palette' => []]);
        } catch (ApiException $e) {
            self::assertSame(422, $e->getHttpStatus());
            throw $e;
        }
    }

    public function testListByStudentOrdersByWeekDateDescThenIdDesc(): void
    {
        WeeklyPlan::save(['student_id' => 1, 'week_date' => '2026-12-20', 'times' => [], 'events' => []]);
        WeeklyPlan::save(['student_id' => 1, 'week_date' => '2026-12-01', 'times' => [], 'events' => []]);

        $plans = WeeklyPlan::listByStudent(1);
        self::assertCount(2, $plans);
        self::assertSame('2026-12-20', $plans[0]['week_date']);
        self::assertSame('2026-12-01', $plans[1]['week_date']);
        self::assertSame('Ali', $plans[0]['student_name']);
        self::assertSame('زبان', $plans[0]['student_field']);
    }

    public function testOptimisticConcurrencyAndOwnershipAndDuplicateWeekGuards(): void
    {
        $service = new PlanService();
        $created = $service->saveFull([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:00'], ['start' => '09:00', 'end' => '10:00']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'span_days' => 1, 'span_slots' => 2, 'title' => 'ریاضی'],
            ],
            'meta' => ['name' => 'Ali', 'grade' => 12],
        ]);

        self::assertSame('created', $created['action']);
        self::assertSame(1, $created['saved']);
        self::assertNotEmpty($created['updated_at']);

        // Student's original field ('زبان') must remain intact when meta.field is omitted
        $studentRow = $this->pdo->query('SELECT field FROM students WHERE id = 1')->fetch();
        self::assertSame('زبان', $studentRow['field']);

        // Multi-slot time_label should reflect full range
        $events = WeeklyPlan::getEvents($created['plan_id']);
        self::assertSame('08:00 - 10:00', $events[0]['time_label']);

        // Duplicate week without plan_id must throw 409
        try {
            $service->saveFull([
                'student_id' => 1,
                'week_date' => '2026-12-26',
                'times' => [],
                'events' => [],
                'meta' => ['name' => 'Ali', 'grade' => 12],
            ]);
            self::fail('Expected 409 PLAN_ALREADY_EXISTS');
        } catch (ApiException $e) {
            self::assertSame(409, $e->getHttpStatus());
            self::assertSame('PLAN_ALREADY_EXISTS', $e->getErrorCode());
        }

        // Cross-student reassignment must throw 409
        try {
            $service->saveFull([
                'plan_id' => $created['plan_id'],
                'student_id' => 2,
                'week_date' => '2026-12-26',
                'times' => [],
                'events' => [],
                'meta' => ['name' => 'Sara', 'grade' => 11],
            ]);
            self::fail('Expected 409 PLAN_STUDENT_MISMATCH');
        } catch (ApiException $e) {
            self::assertSame(409, $e->getHttpStatus());
            self::assertSame('PLAN_STUDENT_MISMATCH', $e->getErrorCode());
        }

        // Stale expected_updated_at must throw 409
        try {
            $service->saveFull([
                'plan_id' => $created['plan_id'],
                'student_id' => 1,
                'week_date' => '2026-12-26',
                'times' => [],
                'events' => [],
                'expected_updated_at' => '2020-01-01 00:00:00',
                'meta' => ['name' => 'Ali', 'grade' => 12],
            ]);
            self::fail('Expected 409 CONFLICT');
        } catch (ApiException $e) {
            self::assertSame(409, $e->getHttpStatus());
            self::assertSame('CONFLICT', $e->getErrorCode());
        }

        // Matching expected_updated_at succeeds (even in ISO-8601 format)
        $isoExpected = str_replace(' ', 'T', (string) $created['updated_at']) . 'Z';
        $updated = $service->saveFull([
            'plan_id' => $created['plan_id'],
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [],
            'events' => [],
            'expected_updated_at' => $isoExpected,
            'meta' => ['name' => 'Ali', 'grade' => 12],
        ]);
        self::assertSame('updated', $updated['action']);
        self::assertSame(0, $updated['saved']);
    }

    public function testValidationRejectsInvalidFieldDayIndexAndLongColor(): void
    {
        $service = new PlanService();

        try {
            $service->listForStudent(0);
            self::fail('Expected 422 for missing student_id');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getHttpStatus());
        }

        try {
            $service->saveFull([
                'student_id' => 1,
                'week_date' => '2026-12-26',
                'events' => [],
                'meta' => ['name' => 'Ali', 'grade' => 12, 'field' => 'invalid_field'],
            ]);
            self::fail('Expected 422 for invalid field');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getHttpStatus());
        }

        try {
            WeeklyPlan::save([
                'student_id' => 1,
                'week_date' => '2026-12-27',
                'times' => [],
                'events' => [['day_index' => 7, 'time_index' => 0]],
            ]);
            self::fail('Expected 422 for day_index=7');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getHttpStatus());
        }

        try {
            WeeklyPlan::save([
                'student_id' => 1,
                'week_date' => '2026-12-27',
                'times' => [],
                'events' => [['day_index' => 0, 'time_index' => 0, 'color' => str_repeat('a', 65)]],
            ]);
            self::fail('Expected 422 for color > 64');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getHttpStatus());
        }
    }

    public function testTemplateSkipsCorruptRowAndDeleteReturnsFalseWhenMissing(): void
    {
        $id = PlanTemplate::create([
            'name' => 'Valid Template',
            'times' => [['start' => '08:00', 'end' => '09:00']],
            'events' => [['day_index' => 0, 'time_index' => 0, 'title' => 'تست']],
        ]);
        $this->pdo->exec("INSERT INTO plan_templates (name, items_json) VALUES ('Corrupt', '{bad json')");

        $all = PlanTemplate::findAll();
        self::assertCount(1, $all);
        self::assertSame($id, (int) $all[0]['id']);

        self::assertTrue(PlanTemplate::delete($id));
        self::assertFalse(PlanTemplate::delete($id));
    }

    public function testTopicSubjectsMatchesBothNumericAndOrdinalGrades(): void
    {
        WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'subject_name' => 'فیزیک', 'selected_grade' => '12th'],
                ['day_index' => 1, 'time_index' => 0, 'subject_name' => 'شیمی', 'selected_grade' => '12'],
            ],
        ]);

        $subjects = array_column(Topic::getSubjectsForGrade(12, 'ریاضی'), 'subject_name');
        sort($subjects);
        self::assertSame(['شیمی', 'فیزیک'], $subjects);
    }

    public function testActivityLogDescribesTemplatesAndColorRules(): void
    {
        $tpl = ActivityLog::describeEndpoint('POST', '/api/v1/plans/templates', ['name' => 'روتین'], ['id' => 4]);
        self::assertSame('plan_template', $tpl['target_type']);
        self::assertSame('create_template', $tpl['action']);
        self::assertStringContainsString('قالب', $tpl['summary']);

        $cr = ActivityLog::describeEndpoint('PUT', '/api/v1/color-rules', []);
        self::assertSame('planner_color_rules', $cr['target_type']);
        self::assertSame('save_color_rules', $cr['action']);
    }

    public function testMigration041SplitsCleanly(): void
    {
        $sql = file_get_contents(__DIR__ . '/../../../database/migrations/041_planner_color_rules_and_fixes.sql');
        self::assertIsString($sql);
        $statements = Migrator::splitStatements($sql);
        self::assertCount(5, $statements);
    }
}
