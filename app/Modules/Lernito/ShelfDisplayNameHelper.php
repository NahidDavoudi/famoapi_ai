<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Modules\Bot\IranDay;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Canonical shelf display name formatter.
 *
 * Format approved by operations:
 *   "<student_name> - YYYY/MM/DD"  (e.g. "کیمیا درزی - 1405/10/07")
 *
 * Always uses Asia/Tehran dates via IranDay::jalali() (never App\Helpers\JalaliHelper).
 */
final class ShelfDisplayNameHelper
{
    private const MAX_LENGTH = 255;

    /**
     * Format a canonical shelf title for a specific student assignment.
     *
     * @param string      $studentName   Full student name
     * @param string|null $assignedAtUtc UTC timestamp (SQL/ISO) when the shelf was assigned
     * @param string|null $jalaliOverride Optional Jalali date override (e.g. from exam print form)
     */
    public static function formatForAssignment(
        string $studentName,
        ?string $assignedAtUtc = null,
        ?string $jalaliOverride = null
    ): string {
        $cleanName = trim(preg_replace('/\s+/u', ' ', $studentName) ?? $studentName);
        if ($cleanName === '') {
            return '';
        }

        $jalaliDate = self::normalizeJalaliDate($jalaliOverride);
        if ($jalaliDate === null) {
            $jalaliDate = self::utcTimestampToJalali($assignedAtUtc);
        }

        $combined = $cleanName . ' - ' . $jalaliDate;
        return mb_substr($combined, 0, self::MAX_LENGTH, 'UTF-8');
    }

    /**
     * Convert a UTC SQL/ISO timestamp to Tehran Jalali `YYYY/MM/DD`.
     * Defaults to today's Tehran Jalali date when null/invalid.
     */
    public static function utcTimestampToJalali(?string $utcTimestamp): string
    {
        if ($utcTimestamp !== null && trim($utcTimestamp) !== '') {
            try {
                $utc = new DateTimeImmutable(trim($utcTimestamp), new DateTimeZone('UTC'));
                $tehranDate = $utc->setTimezone(IranDay::timezone())->format('Y-m-d');
                return IranDay::jalali($tehranDate);
            } catch (\Throwable) {
                // Fall through to today in Tehran
            }
        }

        return IranDay::jalali();
    }

    /**
     * Normalize Persian/Arabic digits and hyphens into canonical ASCII `YYYY/MM/DD`.
     * Returns null when the input is empty or not a valid Jalali date pattern.
     */
    public static function normalizeJalaliDate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $ascii = strtr(trim($raw), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        if ($ascii === '') {
            return null;
        }
        if (preg_match('/^(1[34]\d{2})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', $ascii, $m) === 1) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
            if ($month >= 1 && $month <= 12 && $day >= 1 && $day <= 31) {
                return sprintf('%04d/%02d/%02d', $year, $month, $day);
            }
        }
        return null;
    }

    /**
     * Resolve the effective display name for a shelf row.
     *
     * - If assigned to a single student and `display_name` is customized (non-empty and != raw name),
     *   return `display_name` (honoring both auto-generated and manual admin edits).
     * - Otherwise if `$studentName` is provided (e.g. student panel or shared shelf),
     *   return `<student_name> - YYYY/MM/DD` so one student never sees another student's name.
     * - Otherwise (unassigned/admin view), return `display_name` if non-empty, else raw `name`.
     *
     * @param array<string, mixed> $shelfRow
     */
    public static function resolveEffectiveName(
        array $shelfRow,
        ?string $studentName = null,
        ?string $assignedAtUtc = null,
        int $assignedStudentCount = 0
    ): string {
        $rawName = trim((string) ($shelfRow['name'] ?? ''));
        $displayName = isset($shelfRow['display_name']) && is_string($shelfRow['display_name'])
            ? trim($shelfRow['display_name'])
            : '';

        if ($studentName !== null && trim($studentName) !== '') {
            if ($assignedStudentCount === 1 && $displayName !== '' && $displayName !== $rawName) {
                return $displayName;
            }
            $formatted = self::formatForAssignment($studentName, $assignedAtUtc);
            if ($formatted !== '') {
                return $formatted;
            }
        }

        if ($displayName !== '') {
            return $displayName;
        }

        return $rawName;
    }
}
