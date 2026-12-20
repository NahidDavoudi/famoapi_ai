<?php

declare(strict_types=1);

namespace App\Modules\Exams;

use App\Core\ApiException;
use App\Modules\Bot\IranDay;

final class ExamEventService
{
    public function __construct(private ?ExamEventRepository $repository = null) {}

    public function list(?string $date): array
    {
        $date = $this->resolveDate($date);
        return [
            'exam_date' => $date,
            'events' => $this->repository()->listByDate($date),
        ];
    }

    public function create(array $body, ?int $actorId): array
    {
        $date = $this->resolveDate(isset($body['exam_date']) ? (string) $body['exam_date'] : null);
        $title = trim((string) ($body['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 180) {
            throw new ApiException('عنوان آزمون الزامی است و نباید بیشتر از ۱۸۰ نویسه باشد.', 422, 'VALIDATION_ERROR');
        }
        $studentIds = $body['student_ids'] ?? null;
        if (!is_array($studentIds) || $studentIds === []) {
            throw new ApiException('حداقل یک دانش‌آموز باید به آزمون اضافه شود.', 422, 'VALIDATION_ERROR');
        }
        $normalizedIds = [];
        foreach ($studentIds as $studentId) {
            if (filter_var($studentId, FILTER_VALIDATE_INT) === false || (int) $studentId <= 0) {
                throw new ApiException('فهرست شناسه‌های دانش‌آموز نامعتبر است.', 422, 'VALIDATION_ERROR');
            }
            $normalizedIds[] = (int) $studentId;
        }
        if (count(array_unique($normalizedIds)) !== count($normalizedIds)) {
            throw new ApiException('شناسه‌ی تکراری در فهرست دانش‌آموزان وجود دارد.', 422, 'VALIDATION_ERROR');
        }

        try {
            return $this->repository()->create($date, $title, $normalizedIds, $actorId);
        } catch (\DomainException $e) {
            throw new ApiException($e->getMessage(), 422, 'VALIDATION_ERROR');
        }
    }

    public function markTime(int $eventId, int $studentId, string $phase, ?int $actorId): array
    {
        if ($eventId <= 0 || $studentId <= 0 || !in_array($phase, ['start', 'finish'], true)) {
            throw new ApiException('شناسه یا عملیات آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        if (!$actorId || $actorId <= 0) {
            throw new ApiException('شناسه‌ی کاربر ثبت‌کننده معتبر نیست.', 403, 'FORBIDDEN');
        }

        try {
            $participant = $this->repository()->setParticipantTime($eventId, $studentId, $phase, $actorId);
        } catch (\DomainException $e) {
            throw new ApiException($e->getMessage(), 409, 'INVALID_STATE');
        }
        if ($participant === null) {
            throw new ApiException('دانش‌آموز عضو این آزمون نیست.', 404, 'NOT_FOUND');
        }
        return $participant;
    }

    private function resolveDate(?string $date): string
    {
        if ($date === null || trim($date) === '') {
            return IranDay::today();
        }
        $date = trim($date);
        if (!IranDay::isValidDate($date)) {
            throw new ApiException('تاریخ آزمون نامعتبر است.', 422, 'VALIDATION_ERROR');
        }
        return $date;
    }

    private function repository(): ExamEventRepository
    {
        return $this->repository ??= new ExamEventRepository();
    }
}
