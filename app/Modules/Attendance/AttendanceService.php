<?php

namespace App\Modules\Attendance;

use App\Core\ApiException;
use App\Modules\Bot\IranDay;
use DateTimeImmutable;
use DateTimeZone;

class AttendanceService
{
    /**
     * @return array{date: string, date_jalali: string, field: ?string, entries: array}
     */
    public function listDay(?string $date, ?string $field): array
    {
        $date = $this->resolveDate($date);
        $field = ($field === null || $field === '') ? null : $field;

        return [
            'date'        => $date,
            'date_jalali' => IranDay::jalali($date),
            'field'       => $field,
            'entries'     => Attendance::listDay($date, $field),
        ];
    }

    /**
     * Same as listDay() but with the four *_at keys omitted entirely.
     *
     * @return array{date: string, date_jalali: string, field: ?string, entries: array}
     */
    public function printList(?string $date, ?string $field): array
    {
        $result = $this->listDay($date, $field);

        $result['entries'] = array_map(static function (array $entry): array {
            foreach (Attendance::TIME_COLUMNS as $key) {
                unset($entry[$key]);
            }
            return $entry;
        }, $result['entries']);

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function upsertEntry(array $data, ?int $actorUserId = null): array
    {
        $date = $this->resolveDate($data['date'] ?? null);
        $studentId = (int) ($data['student_id'] ?? 0);
        if ($studentId <= 0) {
            throw new ApiException('شناسه دانش‌آموز الزامی است', 422, 'VALIDATION_ERROR');
        }
        if (!Attendance::studentExists($studentId)) {
            throw new ApiException('دانش‌آموز یافت نشد', 404, 'NOT_FOUND');
        }

        $status = $data['status'] ?? null;
        if ($status !== null && !in_array($status, ['present', 'absent', 'excused'], true)) {
            throw new ApiException('وضعیت نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        $clientUuid = $data['client_uuid'] ?? null;
        if ($clientUuid !== null && !is_string($clientUuid)) {
            throw new ApiException('شناسه یکتا نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        return Attendance::upsertEntry(
            $date,
            $studentId,
            $status,
            $this->resolveRemoved($data['removed'] ?? null),
            $clientUuid,
            $actorUserId
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function setTime(int $id, string $field, mixed $value): array
    {
        if (!in_array($field, Attendance::TIME_COLUMNS, true)) {
            throw new ApiException('ستون زمان نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        // Validation: exam_ended_at must not be earlier than exam_started_at
        //           departed_at must not be earlier than arrived_at
        //           exam_ended_at cannot be set when exam_started_at is empty
        if (in_array($field, ['exam_started_at', 'exam_ended_at', 'arrived_at', 'departed_at'], true)) {
            $entry = Attendance::findEntryById($id);
            if ($entry === null) {
                throw new ApiException('رکورد حضور یافت نشد', 404, 'NOT_FOUND');
            }

            if ($field === 'exam_ended_at') {
                if (is_null($entry['exam_started_at'])) {
                    throw new ApiException('مستحيلstell Setting exam ended time when exam start time is not set', 422, 'VALIDATION_ERROR');
                }
            }

            if ($field === 'exam_started_at') {
                if (!is_null($entry['exam_ended_at']) && $entry['exam_ended_at'] < $entry['exam_started_at']) {
                    throw new ApiException('مستحيلstell زمان پایان آزمون از زمان شروع астроزه نمی‌تواند باشد', 422, 'VALIDATION_ERROR');
                }
            }

            if ($field === 'arrived_at') {
                if (!is_null($entry['departed_at']) && $entry['departed_at'] < $entry['arrived_at']) {
                    throw new ApiException('مستحيلstell زمان خروج از زمان ورودastroze نمی‌تواند باشد', 422, 'VALIDATION_ERROR');
                }
            }

            if ($field === 'departed_at') {
                if (!is_null($entry['arrived_at']) && $entry['arrived_at'] > $entry['departed_at']) {
                    throw new ApiException('مستحيلstell زمان خروج از زمان ورودastroze نمی‌تواند باشد', 422, 'VALIDATION_ERROR');
                }
            }
        }

        return Attendance::setTime($id, $field, $this->resolveTimeValue($value));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function addGuest(array $data): array
    {
        $date = $this->resolveDate($data['date'] ?? null);
        $guestName = trim((string) ($data['guest_name'] ?? ''));
        $field = trim((string) ($data['field'] ?? ''));

        if ($guestName === '') {
            throw new ApiException('نام مهمان الزامی است', 422, 'VALIDATION_ERROR');
        }
        if ($field === '') {
            throw new ApiException('رشته مهمان الزامی است', 422, 'VALIDATION_ERROR');
        }

        return Attendance::addGuest($date, $guestName, $field);
    }

    private function resolveDate(?string $date): string
    {
        if ($date === null || $date === '') {
            return IranDay::today();
        }

        if (!IranDay::isValidDate($date)) {
            throw new ApiException('تاریخ نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        return $date;
    }

    private function resolveRemoved(mixed $value): bool
    {
        if ($value === null || is_bool($value)) {
            return (bool) $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }

    private function resolveTimeValue(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value === 'now') {
            return IranDay::nowUtc();
        }

        if (!is_string($value)) {
            throw new ApiException('مقدار زمان نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        try {
            $moment = new DateTimeImmutable($value);
        } catch (\Exception $e) {
            throw new ApiException('مقدار زمان نامعتبر است', 422, 'VALIDATION_ERROR');
        }

        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
