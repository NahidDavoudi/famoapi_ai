<?php

declare(strict_types=1);

namespace Tests\Modules\WeeklyPlans;

use App\Core\ApiException;
use App\Core\Database;
use App\Modules\WeeklyPlans\PlanTemplate;
use App\Modules\WeeklyPlans\WeeklyPlan;
use PHPUnit\Framework\TestCase;

final class EventSpansHotfixTest extends TestCase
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
                national_id TEXT DEFAULT NULL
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
            SQL);

        $this->pdo->exec("INSERT INTO students (id, name, grade, field) VALUES (1, 'Student A', 12, 'math')");
        Database::setConnection($this->pdo);
    }

    protected function tearDown(): void
    {
        Database::reset();
    }

    public function testSavesAndReturnsSnakeCaseSpans(): void
    {
        $saved = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30'], ['start' => '09:45', 'end' => '11:15']],
            'events' => [
                [
                    'day_index' => 0,
                    'time_index' => 0,
                    'span_days' => 3,
                    'span_slots' => 2,
                    'title' => 'Calculus',
                ],
            ],
        ]);

        $events = WeeklyPlan::getEvents($saved['plan_id']);
        self::assertCount(1, $events);
        self::assertSame(3, $events[0]['span_days']);
        self::assertSame(2, $events[0]['span_slots']);
    }

    public function testAcceptsCamelCaseSpansAndPrefersSnakeCase(): void
    {
        $saved = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                [
                    'dayIndex' => 1,
                    'timeIndex' => 0,
                    'spanDays' => 2,
                    'spanSlots' => 4,
                    'title' => 'CamelCase',
                ],
                [
                    'day_index' => 2,
                    'time_index' => 0,
                    'span_days' => 5,
                    'spanDays' => 2,
                    'span_slots' => 3,
                    'spanSlots' => 1,
                    'title' => 'SnakeWins',
                ],
            ],
        ]);

        $events = WeeklyPlan::getEvents($saved['plan_id']);
        self::assertSame(2, $events[0]['span_days']);
        self::assertSame(4, $events[0]['span_slots']);
        self::assertSame(5, $events[1]['span_days']);
        self::assertSame(3, $events[1]['span_slots']);
    }

    public function testDefaultsNewEventsToOneWhenSpansOmitted(): void
    {
        $saved = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'title' => 'Default'],
            ],
        ]);

        $events = WeeklyPlan::getEvents($saved['plan_id']);
        self::assertSame(1, $events[0]['span_days']);
        self::assertSame(1, $events[0]['span_slots']);
    }

    public function testOmittingSpansOnUpdatePreservesExistingSpansByCell(): void
    {
        $created = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'span_days' => 3, 'span_slots' => 2, 'title' => 'Old'],
            ],
        ]);

        // Legacy client saves without span_days / span_slots / id
        WeeklyPlan::save([
            'plan_id' => $created['plan_id'],
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'title' => 'Edited title'],
                ['day_index' => 4, 'time_index' => 0, 'title' => 'Brand new'],
            ],
        ]);

        $events = WeeklyPlan::getEvents($created['plan_id']);
        self::assertCount(2, $events);
        self::assertSame('Edited title', $events[0]['title']);
        self::assertSame(3, $events[0]['span_days']);
        self::assertSame(2, $events[0]['span_slots']);
        self::assertSame('Brand new', $events[1]['title']);
        self::assertSame(1, $events[1]['span_days']);
        self::assertSame(1, $events[1]['span_slots']);
    }

    public function testOmittingSpansPreservesSpansByIdEvenWhenMovedAndAllowsPartialUpdate(): void
    {
        $created = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'span_days' => 3, 'span_slots' => 2, 'title' => 'Moved'],
            ],
        ]);
        $existingId = (int) WeeklyPlan::getEvents($created['plan_id'])[0]['id'];

        WeeklyPlan::save([
            'plan_id' => $created['plan_id'],
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['id' => $existingId, 'day_index' => 2, 'time_index' => 0, 'span_days' => 4, 'title' => 'Moved'],
            ],
        ]);

        $events = WeeklyPlan::getEvents($created['plan_id']);
        self::assertSame(4, $events[0]['span_days']);
        self::assertSame(2, $events[0]['span_slots']);
    }

    public function testExplicitSpanOneResetsExistingSpan(): void
    {
        $created = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'span_days' => 3, 'span_slots' => 2, 'title' => 'Wide'],
            ],
        ]);

        WeeklyPlan::save([
            'plan_id' => $created['plan_id'],
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'span_days' => 1, 'span_slots' => 1, 'title' => 'Narrow'],
            ],
        ]);

        $events = WeeklyPlan::getEvents($created['plan_id']);
        self::assertSame(1, $events[0]['span_days']);
        self::assertSame(1, $events[0]['span_slots']);
    }

    public function testRejectsInvalidSpanValuesWith422AndRollsBack(): void
    {
        $created = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                ['day_index' => 0, 'time_index' => 0, 'span_days' => 2, 'span_slots' => 2, 'title' => 'Keep'],
            ],
        ]);

        try {
            WeeklyPlan::save([
                'plan_id' => $created['plan_id'],
                'student_id' => 1,
                'week_date' => '2026-12-26',
                'times' => [['start' => '08:00', 'end' => '09:30']],
                'events' => [
                    ['day_index' => 0, 'time_index' => 0, 'span_days' => 8, 'title' => 'Bad'],
                ],
            ]);
            self::fail('Expected ApiException for span_days=8');
        } catch (ApiException $e) {
            self::assertSame(422, $e->getHttpStatus());
            self::assertSame('VALIDATION_ERROR', $e->getErrorCode());
        }

        $events = WeeklyPlan::getEvents($created['plan_id']);
        self::assertCount(1, $events);
        self::assertSame('Keep', $events[0]['title']);
        self::assertSame(2, $events[0]['span_days']);
        self::assertSame(2, $events[0]['span_slots']);
    }

    public function testApplyTemplateDoesNotInheritExistingEventSpans(): void
    {
        $existing = WeeklyPlan::save([
            'student_id' => 1,
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30'], ['start' => '09:45', 'end' => '11:15']],
            'events' => [
                [
                    'day_index' => 0,
                    'time_index' => 0,
                    'span_days' => 3,
                    'span_slots' => 2,
                    'title' => 'Existing Wide Event',
                ],
            ],
        ]);

        $templateId = PlanTemplate::create([
            'name' => 'No-span Template',
            'week_date' => '2026-12-26',
            'times' => [['start' => '08:00', 'end' => '09:30']],
            'events' => [
                [
                    'day_index' => 0,
                    'time_index' => 0,
                    'title' => 'Template Event Without Spans',
                ],
            ],
        ]);

        $result = PlanTemplate::applyToStudent($templateId, 1);
        self::assertSame($existing['plan_id'], $result['plan_id']);

        $events = WeeklyPlan::getEvents($result['plan_id']);
        self::assertCount(1, $events);
        self::assertSame('Template Event Without Spans', $events[0]['title']);
        self::assertSame(1, $events[0]['span_days']);
        self::assertSame(1, $events[0]['span_slots']);
    }

    public function testMigrationFileSplitsIntoTwoAdditiveAlterStatements(): void
    {
        $sql = file_get_contents(__DIR__ . '/../../../database/migrations/038_events_add_spans.sql');
        self::assertIsString($sql);
        $statements = \App\Core\Migrator::splitStatements($sql);
        self::assertSame([
            'ALTER TABLE events ADD COLUMN span_days TINYINT UNSIGNED NOT NULL DEFAULT 1',
            'ALTER TABLE events ADD COLUMN span_slots TINYINT UNSIGNED NOT NULL DEFAULT 1',
        ], $statements);
    }
}
