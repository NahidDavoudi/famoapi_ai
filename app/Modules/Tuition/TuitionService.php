<?php

declare(strict_types=1);

namespace App\Modules\Tuition;

use App\Core\ApiException;
use App\Core\Pagination;
use App\Modules\Bot\IranDay;
use PDOException;
use Throwable;

/**
 * Business logic for the Tuition Management System (v1).
 *
 * Conventions enforced throughout:
 * - All monetary amounts are integer Toman (never float, never numeric string).
 * - "Today" always comes from IranDay::today() (Asia/Tehran calendar date).
 * - Every term spans 28 calendar days: end_date = start_date + 27 days.
 * - Remaining balance is always computed as (amount - paid_total), never stored.
 * - Every write mutates data + appends an audit log row + syncs flat columns on
 *   `subscriptions` inside a single PDO transaction; any failure rolls back all.
 */
class TuitionService
{
    public const VALID_PAYMENT_METHODS = ['cash', 'card_transfer', 'gateway'];
    public const VALID_TERM_STATUSES = ['open', 'closed', 'cancelled'];
    public const VALID_SETTLEMENTS = ['paid', 'partial', 'unpaid', 'exempt'];
    public const VALID_SORTS = ['id', 'due_date', 'start_date', 'end_date', 'amount', 'term_number', 'created_at'];
    public const MAX_BULK_ITEMS = 500;
    private const MAX_LEGACY_INT_FEE = 2147483647;

    private TuitionRepository $repo;

    /** @var callable(): string */
    private $todayProvider;

    /**
     * @param callable(): string|null $todayProvider Optional Tehran-date provider for deterministic tests.
     */
    public function __construct(?TuitionRepository $repo = null, ?callable $todayProvider = null)
    {
        $this->repo = $repo ?? new TuitionRepository();
        $this->todayProvider = $todayProvider ?? static fn (): string => IranDay::today();
    }

    public function today(): string
    {
        return ($this->todayProvider)();
    }

    /**
     * 28-day term end date: start_date + 27 days.
     */
    public static function computeEndDate(string $startDate): string
    {
        return IranDay::addDays($startDate, 27);
    }

    /**
     * Next term start date: previous end_date + 1 day.
     */
    public static function computeNextStartDate(string $previousEndDate): string
    {
        return IranDay::addDays($previousEndDate, 1);
    }

    /**
     * Compute settlement status from integer Toman amount and net paid total.
     */
    public static function computeSettlement(int $amount, int $paidTotal): string
    {
        if ($amount === 0) {
            return 'exempt';
        }
        $remaining = $amount - $paidTotal;
        if ($remaining <= 0) {
            return 'paid';
        }
        if ($paidTotal > 0 && $paidTotal < $amount) {
            return 'partial';
        }
        return 'unpaid';
    }

    /**
     * Parse legacy `courses.price` (VARCHAR which may contain commas or Persian digits)
     * into an integer Toman value without touching the `courses` table schema.
     */
    public static function parseCoursePriceToInt(mixed $rawPrice): int
    {
        if (is_int($rawPrice)) {
            return max(0, $rawPrice);
        }
        if ($rawPrice === null) {
            return 0;
        }
        $str = (string) $rawPrice;
        $str = strtr($str, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $digits = preg_replace('/[^0-9]/', '', $str);
        if ($digits === null || $digits === '') {
            return 0;
        }
        return max(0, (int) $digits);
    }

    /**
     * Pure, DB-free suggestion engine (directly unit-testable).
     *
     * Rules:
     * - Only rows belonging to active subscriptions & active students should be passed in.
     * - If the subscription has NO non-cancelled terms yet: suggest term_number = max_term_number + 1
     *   (which is 1 when no terms exist at all), start_date = today, end_date = today + 27.
     * - If the subscription's latest non-cancelled term ends on or before (today + within_days):
     *   suggest term_number = max(max_term_number, latest_term_number) + 1,
     *   start_date = latest_end_date + 1, end_date = start_date + 27.
     * - Otherwise excluded.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function buildTermSuggestionsFromRows(array $rows, int $withinDays, string $today): array
    {
        $cutoff = IranDay::addDays($today, max(0, $withinDays));
        $suggestions = [];

        foreach ($rows as $row) {
            $monthlyFee = isset($row['monthly_fee']) ? (int) $row['monthly_fee'] : 0;
            $defaultAmount = $monthlyFee > 0
                ? $monthlyFee
                : self::parseCoursePriceToInt($row['course_price'] ?? 0);

            $maxTermNumber = isset($row['max_term_number']) ? (int) $row['max_term_number'] : 0;
            $hasLatest = !empty($row['latest_term_id']);

            if (!$hasLatest) {
                $termNumber = $maxTermNumber + 1;
                $startDate = $today;
                $endDate = self::computeEndDate($startDate);
                $studentTotalRemaining = isset($row['subscription_total_remaining'])
                    ? (int) $row['subscription_total_remaining']
                    : 0;

                $suggestions[] = [
                    'subscription_id'         => (int) $row['subscription_id'],
                    'student'                 => [
                        'id'    => (int) $row['student_id'],
                        'name'  => (string) ($row['student_name'] ?? ''),
                        'phone' => $row['student_phone'] !== null ? (string) $row['student_phone'] : null,
                    ],
                    'course'                  => [
                        'id'   => (int) $row['course_id'],
                        'name' => (string) ($row['course_name'] ?? ''),
                    ],
                    'suggested'               => [
                        'term_number' => $termNumber,
                        'start_date'  => $startDate,
                        'end_date'    => $endDate,
                        'due_date'    => $startDate,
                        'amount'      => $defaultAmount,
                    ],
                    'reason_type'             => 'no_terms',
                    'student_total_remaining' => $studentTotalRemaining,
                    'previous_term'           => null,
                ];
                continue;
            }

            $latestEndDate = (string) $row['latest_end_date'];
            if ($latestEndDate > $cutoff) {
                continue;
            }

            $latestTermNumber = (int) $row['latest_term_number'];
            $termNumber = max($maxTermNumber, $latestTermNumber) + 1;
            $startDate = self::computeNextStartDate($latestEndDate);
            $endDate = self::computeEndDate($startDate);
            $latestAmount = (int) $row['latest_amount'];
            $latestPaidTotal = isset($row['latest_paid_total']) ? (int) $row['latest_paid_total'] : 0;
            $previousRemaining = $latestAmount - $latestPaidTotal;
            $studentTotalRemaining = isset($row['subscription_total_remaining'])
                ? (int) $row['subscription_total_remaining']
                : $previousRemaining;

            $suggestions[] = [
                'subscription_id'         => (int) $row['subscription_id'],
                'student'                 => [
                    'id'    => (int) $row['student_id'],
                    'name'  => (string) ($row['student_name'] ?? ''),
                    'phone' => $row['student_phone'] !== null ? (string) $row['student_phone'] : null,
                ],
                'course'                  => [
                    'id'   => (int) $row['course_id'],
                    'name' => (string) ($row['course_name'] ?? ''),
                ],
                'suggested'               => [
                    'term_number' => $termNumber,
                    'start_date'  => $startDate,
                    'end_date'    => $endDate,
                    'due_date'    => $startDate,
                    'amount'      => $defaultAmount,
                ],
                'reason_type'             => 'ending_soon',
                'student_total_remaining' => $studentTotalRemaining,
                'previous_term'           => [
                    'id'          => (int) $row['latest_term_id'],
                    'term_number' => $latestTermNumber,
                    'start_date'  => (string) $row['latest_start_date'],
                    'end_date'    => $latestEndDate,
                    'due_date'    => (string) $row['latest_due_date'],
                    'amount'      => $latestAmount,
                    'remaining'   => $previousRemaining,
                ],
            ];
        }

        return $suggestions;
    }

    /**
     * Endpoint 1: GET /api/v1/tuition/term-suggestions
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listTermSuggestions(int $withinDays = 7, ?string $search = null, int $page = 1, int $perPage = 20): array
    {
        if ($withinDays < 0 || $withinDays > 365) {
            throw new ApiException('پارامتر within_days باید عددی بین ۰ تا ۳۶۵ باشد', 422, 'VALIDATION_ERROR');
        }

        $today = $this->today();
        $rows = $this->repo->listActiveSubscriptionsWithLatestTerm($search);
        $allSuggestions = self::buildTermSuggestionsFromRows($rows, $withinDays, $today);

        $total = count($allSuggestions);
        $pagination = Pagination::build($page, $perPage, $total);
        $offset = Pagination::offset($pagination['page'], $pagination['per_page']);
        $paged = array_slice($allSuggestions, $offset, $pagination['per_page']);

        return [
            'items'      => $paged,
            'pagination' => $pagination,
        ];
    }

    /**
     * Endpoint 2: POST /api/v1/tuition/terms/bulk
     *
     * @param array<int, mixed> $items
     * @param array{id: int, role: string, ip_address: ?string} $actor
     * @return array{created: array<int, array<string, mixed>>, skipped: array<int, array<string, mixed>>}
     */
    public function createTermsBulk(array $items, array $actor): array
    {
        if ($items === [] || !array_is_list($items)) {
            throw new ApiException('فیلد items باید یک آرایه غیرخالی باشد', 422, 'VALIDATION_ERROR');
        }
        if (count($items) > self::MAX_BULK_ITEMS) {
            throw new ApiException(
                sprintf('حداکثر تعداد ترم مجاز در هر درخواست دسته‌ای %d مورد است', self::MAX_BULK_ITEMS),
                422,
                'VALIDATION_ERROR'
            );
        }

        $today = $this->today();
        $created = [];
        $skipped = [];

        $this->repo->beginTransaction();
        try {
            foreach ($items as $idx => $rawItem) {
                $pos = $idx + 1;
                if (!is_array($rawItem)) {
                    throw new ApiException("آیتم شماره {$pos} نامعتبر است", 422, 'VALIDATION_ERROR');
                }

                $subscriptionId = $this->requireStrictPositiveInt($rawItem['subscription_id'] ?? null, "subscription_id (آیتم {$pos})");
                $termNumber = $this->requireStrictPositiveInt($rawItem['term_number'] ?? null, "term_number (آیتم {$pos})");

                $startDate = $rawItem['start_date'] ?? null;
                if (!is_string($startDate) || !IranDay::isValidDate($startDate)) {
                    throw new ApiException("تاریخ شروع (start_date) در آیتم {$pos} نامعتبر است", 422, 'VALIDATION_ERROR');
                }

                $dueDate = $rawItem['due_date'] ?? $startDate;
                if (!is_string($dueDate) || !IranDay::isValidDate($dueDate)) {
                    throw new ApiException("تاریخ سررسید (due_date) در آیتم {$pos} نامعتبر است", 422, 'VALIDATION_ERROR');
                }

                $amount = $this->requireStrictNonNegativeInt($rawItem['amount'] ?? null, "مبلغ (amount) در آیتم {$pos}");

                $reasonRaw = $rawItem['reason'] ?? null;
                if ($reasonRaw !== null && !is_string($reasonRaw)) {
                    throw new ApiException("دلیل (reason) در آیتم {$pos} باید رشته متنی باشد", 422, 'VALIDATION_ERROR');
                }
                $reason = $reasonRaw !== null ? trim($reasonRaw) : '';
                if (mb_strlen($reason) > 500) {
                    throw new ApiException("دلیل (reason) در آیتم {$pos} نمی‌تواند بیش از ۵۰۰ کاراکتر باشد", 422, 'VALIDATION_ERROR');
                }

                $subscription = $this->repo->findSubscriptionById($subscriptionId, true);
                if (!$subscription) {
                    throw new ApiException("اشتراک شماره {$subscriptionId} (آیتم {$pos}) یافت نشد", 404, 'SUBSCRIPTION_NOT_FOUND');
                }

                $existing = $this->repo->findTermBySubscriptionAndNumber($subscriptionId, $termNumber);
                if ($existing !== null) {
                    $skipped[] = [
                        'subscription_id' => $subscriptionId,
                        'term_number'     => $termNumber,
                        'reason'          => 'ALREADY_EXISTS',
                    ];
                    continue;
                }

                $defaultFee = (int) $subscription['monthly_fee'];
                if ($amount !== $defaultFee && $reason === '') {
                    throw new ApiException(
                        "در آیتم {$pos} مبلغ ({$amount}) با شهریه پیش‌فرض اشتراک ({$defaultFee}) متفاوت است و ذکر دلیل (reason) الزامی است",
                        422,
                        'VALIDATION_ERROR'
                    );
                }

                $endDate = self::computeEndDate($startDate);
                $termId = $this->repo->insertTerm([
                    'subscription_id'   => $subscriptionId,
                    'term_number'       => $termNumber,
                    'start_date'        => $startDate,
                    'end_date'          => $endDate,
                    'due_date'          => $dueDate,
                    'amount'            => $amount,
                    'adjustment_reason' => $reason !== '' ? $reason : null,
                    'status'            => 'open',
                    'created_by'        => $actor['id'],
                ]);

                $termRow = $this->repo->findTermById($termId);
                $formatted = $this->formatTerm($termRow, $today);

                $this->repo->insertAuditLog([
                    'actor_user_id' => $actor['id'],
                    'actor_role'    => $actor['role'],
                    'entity_type'   => 'tuition_term',
                    'entity_id'     => $termId,
                    'action'        => 'term_created',
                    'before'        => null,
                    'after'         => $formatted,
                    'reason'        => $reason !== '' ? $reason : null,
                    'ip_address'    => $actor['ip_address'] ?? null,
                ]);

                $this->repo->syncSubscriptionFlatTuition($subscriptionId);
                $created[] = $formatted;
            }

            $this->repo->commit();
        } catch (Throwable $e) {
            $this->repo->rollBack();
            throw $e;
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * Endpoint 3: GET /api/v1/tuition/terms
     *
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listTerms(
        array $filters,
        int $page = 1,
        int $perPage = 20,
        string $sort = 'due_date',
        string $order = 'desc'
    ): array {
        $cleanFilters = $this->validateTermFilters($filters);

        if (!in_array($sort, self::VALID_SORTS, true)) {
            throw new ApiException('فیلد مرتب‌سازی (sort) نامعتبر است', 422, 'VALIDATION_ERROR');
        }
        $orderLower = strtolower($order);
        if (!in_array($orderLower, ['asc', 'desc'], true)) {
            throw new ApiException('جهت مرتب‌سازی (order) باید asc یا desc باشد', 422, 'VALIDATION_ERROR');
        }

        $today = $this->today();
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = Pagination::offset($page, $perPage);

        $result = $this->repo->listTerms($cleanFilters, $today, $perPage, $offset, $sort, $orderLower);
        $pagination = Pagination::build($page, $perPage, $result['total']);
        $items = array_map(fn (array $row): array => $this->formatTerm($row, $today), $result['rows']);

        return [
            'items'      => $items,
            'pagination' => $pagination,
        ];
    }

    /**
     * GET /api/v1/tuition/summary
     * Aggregates totals across the entire filtered result set (without pagination).
     *
     * @param array<string, mixed> $filters
     * @return array{amount_total: int, paid_total: int, remaining_total: int, overdue_count: int, terms_count: int}
     */
    public function getTermsSummary(array $filters): array
    {
        $cleanFilters = $this->validateTermFilters($filters);

        return $this->repo->summarizeTerms($cleanFilters, $this->today());
    }

    /**
     * Endpoint 4: GET /api/v1/tuition/terms/{id}
     */
    public function getTermDetail(int $termId): array
    {
        $row = $this->repo->findTermById($termId);
        if (!$row) {
            throw new ApiException('ترم شهریه مورد نظر یافت نشد', 404, 'TERM_NOT_FOUND');
        }

        $today = $this->today();
        $term = $this->formatTerm($row, $today);
        $paymentRows = $this->repo->listPaymentsByTermId($termId);
        $term['payments'] = array_map([$this, 'formatPayment'], $paymentRows);

        return $term;
    }

    /**
     * Endpoint 5: PATCH /api/v1/tuition/terms/{id}
     *
     * @param array<string, mixed> $body
     * @param array{id: int, role: string, ip_address: ?string} $actor
     */
    public function updateTerm(int $termId, array $body, array $actor): array
    {
        $hasAmount = array_key_exists('amount', $body);
        $hasStartDate = array_key_exists('start_date', $body);
        $hasDueDate = array_key_exists('due_date', $body);
        $hasStatus = array_key_exists('status', $body);
        $hasSetAsDefault = array_key_exists('set_as_default', $body);

        if (!$hasAmount && !$hasStartDate && !$hasDueDate && !$hasStatus && !$hasSetAsDefault) {
            throw new ApiException('حداقل یک فیلد قابل ویرایش باید ارسال شود', 422, 'VALIDATION_ERROR');
        }

        $reasonRaw = $body['reason'] ?? null;
        if ($reasonRaw !== null && !is_string($reasonRaw)) {
            throw new ApiException('دلیل (reason) باید رشته متنی باشد', 422, 'VALIDATION_ERROR');
        }
        $reason = $reasonRaw !== null ? trim($reasonRaw) : '';
        if (mb_strlen($reason) > 500) {
            throw new ApiException('دلیل (reason) نمی‌تواند بیش از ۵۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
        }

        $setAsDefault = false;
        if ($hasSetAsDefault) {
            if (!is_bool($body['set_as_default'])) {
                throw new ApiException('فیلد set_as_default باید مقدار بولی (true/false) باشد', 422, 'VALIDATION_ERROR');
            }
            $setAsDefault = $body['set_as_default'];
        }

        $newAmount = null;
        if ($hasAmount) {
            $newAmount = $this->requireStrictNonNegativeInt($body['amount'], 'مبلغ (amount)');
        }

        $newStartDate = null;
        if ($hasStartDate) {
            if (!is_string($body['start_date']) || !IranDay::isValidDate($body['start_date'])) {
                throw new ApiException('تاریخ شروع (start_date) باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
            }
            $newStartDate = $body['start_date'];
        }

        $newDueDate = null;
        if ($hasDueDate) {
            if (!is_string($body['due_date']) || !IranDay::isValidDate($body['due_date'])) {
                throw new ApiException('تاریخ سررسید (due_date) باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
            }
            $newDueDate = $body['due_date'];
        }

        $newStatus = null;
        if ($hasStatus) {
            if (!is_string($body['status']) || !in_array($body['status'], ['cancelled', 'closed'], true)) {
                throw new ApiException('وضعیت (status) فقط می‌تواند cancelled یا closed باشد', 422, 'VALIDATION_ERROR');
            }
            $newStatus = $body['status'];
        }

        $today = $this->today();

        $this->repo->beginTransaction();
        try {
            $existing = $this->repo->findTermById($termId, true);
            if (!$existing) {
                throw new ApiException('ترم شهریه مورد نظر یافت نشد', 404, 'TERM_NOT_FOUND');
            }

            if ((string) $existing['status'] === 'cancelled') {
                throw new ApiException('ترم لغوشده قابل ویرایش نیست', 422, 'TERM_CANCELLED');
            }

            $beforeSnapshot = $this->formatTerm($existing, $today);
            $paidTotal = (int) $existing['paid_total'];
            $currentAmount = (int) $existing['amount'];
            $currentStatus = (string) $existing['status'];

            $amountChanged = $newAmount !== null && $newAmount !== $currentAmount;
            $statusChanged = $newStatus !== null && $newStatus !== $currentStatus;

            if (($amountChanged || $statusChanged) && $reason === '') {
                throw new ApiException('برای تغییر مبلغ یا وضعیت ترم، ذکر دلیل (reason) الزامی است', 422, 'VALIDATION_ERROR');
            }

            if ($newAmount !== null && $newAmount < $paidTotal) {
                throw new ApiException(
                    'مبلغ جدید ترم نمی‌تواند کمتر از مجموع پرداخت‌های ثبت‌شده باشد',
                    422,
                    'AMOUNT_BELOW_PAID'
                );
            }

            if ($newStatus === 'cancelled' && $paidTotal > 0) {
                throw new ApiException(
                    'امکان لغو ترمی که پرداخت ثبت‌شده دارد وجود ندارد؛ ابتدا پرداخت‌ها را برگشت بزنید',
                    422,
                    'AMOUNT_BELOW_PAID'
                );
            }

            $effectiveAmount = $newAmount ?? $currentAmount;
            if ($setAsDefault && $effectiveAmount > self::MAX_LEGACY_INT_FEE) {
                throw new ApiException(
                    'مبلغ شهریه پیش‌فرض اشتراک از سقف ستون legacy monthly_fee فراتر است',
                    422,
                    'VALIDATION_ERROR'
                );
            }

            $updates = [];
            if ($newAmount !== null) {
                $updates['amount'] = $newAmount;
            }
            if ($newStartDate !== null) {
                $updates['start_date'] = $newStartDate;
                $updates['end_date'] = self::computeEndDate($newStartDate);
            }
            if ($newDueDate !== null) {
                $updates['due_date'] = $newDueDate;
            }
            if ($newStatus !== null) {
                $updates['status'] = $newStatus;
            }
            if ($reason !== '') {
                $updates['adjustment_reason'] = $reason;
            }

            if ($updates !== []) {
                $this->repo->updateTerm($termId, $updates);
            }

            $updatedRow = $this->repo->findTermById($termId);
            $afterSnapshot = $this->formatTerm($updatedRow, $today);

            $action = $newStatus === 'cancelled' ? 'term_cancelled' : 'term_updated';
            $this->repo->insertAuditLog([
                'actor_user_id' => $actor['id'],
                'actor_role'    => $actor['role'],
                'entity_type'   => 'tuition_term',
                'entity_id'     => $termId,
                'action'        => $action,
                'before'        => $beforeSnapshot,
                'after'         => $afterSnapshot,
                'reason'        => $reason !== '' ? $reason : null,
                'ip_address'    => $actor['ip_address'] ?? null,
            ]);

            if ($setAsDefault) {
                $previousMonthlyFee = (int) ($existing['subscription_monthly_fee'] ?? 0);
                $this->repo->insertAuditLog([
                    'actor_user_id' => $actor['id'],
                    'actor_role'    => $actor['role'],
                    'entity_type'   => 'subscription',
                    'entity_id'     => (int) $existing['subscription_id'],
                    'action'        => 'subscription_default_fee_updated',
                    'before'        => ['monthly_fee' => $previousMonthlyFee],
                    'after'         => ['monthly_fee' => $effectiveAmount],
                    'reason'        => $reason !== '' ? $reason : null,
                    'ip_address'    => $actor['ip_address'] ?? null,
                ]);
            }

            $this->repo->syncSubscriptionFlatTuition(
                (int) $existing['subscription_id'],
                $setAsDefault ? $effectiveAmount : null
            );

            $this->repo->commit();

            return $afterSnapshot;
        } catch (Throwable $e) {
            $this->repo->rollBack();
            throw $e;
        }
    }

    /**
     * Endpoint 6: POST /api/v1/tuition/terms/{id}/payments
     *
     * @param array<string, mixed> $body
     * @param array{id: int, role: string, ip_address: ?string} $actor
     * @return array{payment: array<string, mixed>, created: bool}
     */
    public function recordPayment(int $termId, array $body, array $actor): array
    {
        $amount = $this->requireStrictPositiveInt($body['amount'] ?? null, 'مبلغ پرداخت (amount)');

        $paidOn = $body['paid_on'] ?? null;
        if (!is_string($paidOn) || !IranDay::isValidDate($paidOn)) {
            throw new ApiException('تاریخ پرداخت (paid_on) باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
        }

        $method = $body['method'] ?? null;
        if (!is_string($method) || !in_array($method, self::VALID_PAYMENT_METHODS, true)) {
            throw new ApiException('روش پرداخت (method) باید یکی از cash، card_transfer یا gateway باشد', 422, 'VALIDATION_ERROR');
        }

        $clientUuid = $body['client_uuid'] ?? null;
        if (!is_string($clientUuid) || trim($clientUuid) === '' || strlen(trim($clientUuid)) > 36) {
            throw new ApiException('شناسه یکتای کلاینت (client_uuid) الزامی و حداکثر ۳۶ کاراکتر است', 422, 'VALIDATION_ERROR');
        }
        $clientUuid = trim($clientUuid);

        $reference = null;
        if (array_key_exists('reference', $body) && $body['reference'] !== null && $body['reference'] !== '') {
            if (!is_string($body['reference'])) {
                throw new ApiException('کد پیگیری (reference) باید رشته متنی باشد', 422, 'VALIDATION_ERROR');
            }
            $reference = trim($body['reference']);
            if (mb_strlen($reference) > 100) {
                throw new ApiException('کد پیگیری (reference) نمی‌تواند بیش از ۱۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
        }

        $note = null;
        if (array_key_exists('note', $body) && $body['note'] !== null && $body['note'] !== '') {
            if (!is_string($body['note'])) {
                throw new ApiException('یادداشت (note) باید رشته متنی باشد', 422, 'VALIDATION_ERROR');
            }
            $note = trim($body['note']);
            if (mb_strlen($note) > 500) {
                throw new ApiException('یادداشت (note) نمی‌تواند بیش از ۵۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
        }

        $this->repo->beginTransaction();
        try {
            $existingByUuid = $this->repo->findPaymentByClientUuid($clientUuid);
            if ($existingByUuid !== null) {
                if ((int) $existingByUuid['term_id'] !== $termId) {
                    throw new ApiException(
                        'این client_uuid قبلاً برای ترم دیگری ثبت شده است',
                        409,
                        'DUPLICATE_CLIENT_UUID'
                    );
                }
                $this->repo->commit();
                return [
                    'payment' => $this->formatPayment($existingByUuid),
                    'created' => false,
                ];
            }

            $term = $this->repo->findTermById($termId, true);
            if (!$term) {
                throw new ApiException('ترم شهریه مورد نظر یافت نشد', 404, 'TERM_NOT_FOUND');
            }

            if ((string) $term['status'] === 'cancelled') {
                throw new ApiException('ثبت پرداخت برای ترم لغوشده مجاز نیست', 422, 'TERM_CANCELLED');
            }

            $remaining = (int) $term['amount'] - (int) $term['paid_total'];
            if ($amount > $remaining) {
                throw new ApiException(
                    'مبلغ پرداخت از مانده قابل پرداخت این ترم بیشتر است',
                    422,
                    'OVERPAYMENT'
                );
            }

            $paymentId = $this->repo->insertPayment([
                'term_id'             => $termId,
                'kind'                => 'payment',
                'amount'              => $amount,
                'reverses_payment_id' => null,
                'paid_on'             => $paidOn,
                'method'              => $method,
                'reference'           => $reference,
                'note'                => $note,
                'recorded_by_user_id' => $actor['id'],
                'client_uuid'         => $clientUuid,
            ]);

            $paymentRow = $this->repo->findPaymentById($paymentId);
            $formatted = $this->formatPayment($paymentRow);

            $this->repo->insertAuditLog([
                'actor_user_id' => $actor['id'],
                'actor_role'    => $actor['role'],
                'entity_type'   => 'tuition_payment',
                'entity_id'     => $paymentId,
                'action'        => 'payment_recorded',
                'before'        => null,
                'after'         => $formatted,
                'reason'        => $note,
                'ip_address'    => $actor['ip_address'] ?? null,
            ]);

            $this->repo->syncSubscriptionFlatTuition((int) $term['subscription_id']);
            $this->repo->commit();

            return [
                'payment' => $formatted,
                'created' => true,
            ];
        } catch (PDOException $e) {
            $this->repo->rollBack();
            // Handle concurrent duplicate client_uuid race cleanly
            if ($this->isDuplicateKeyError($e)) {
                $existingByUuid = $this->repo->findPaymentByClientUuid($clientUuid);
                if ($existingByUuid !== null && (int) $existingByUuid['term_id'] === $termId) {
                    return [
                        'payment' => $this->formatPayment($existingByUuid),
                        'created' => false,
                    ];
                }
            }
            throw $e;
        } catch (Throwable $e) {
            $this->repo->rollBack();
            throw $e;
        }
    }

    /**
     * Endpoint 7: POST /api/v1/tuition/payments/{id}/reverse
     *
     * @param array{id: int, role: string, ip_address: ?string} $actor
     */
    public function reversePayment(int $paymentId, mixed $rawReason, array $actor): array
    {
        if (!is_string($rawReason) || trim($rawReason) === '') {
            throw new ApiException('دلیل برگشت پرداخت (reason) الزامی است', 422, 'VALIDATION_ERROR');
        }
        $reason = trim($rawReason);
        if (mb_strlen($reason) > 500) {
            throw new ApiException('دلیل برگشت پرداخت نمی‌تواند بیش از ۵۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
        }

        $today = $this->today();

        $this->repo->beginTransaction();
        try {
            $original = $this->repo->findPaymentById($paymentId, true);
            if (!$original) {
                throw new ApiException('پرداخت مورد نظر یافت نشد', 404, 'PAYMENT_NOT_FOUND');
            }

            if ((string) $original['kind'] === 'reversal') {
                throw new ApiException('سند برگشتی قابل برگشت مجدد نیست', 409, 'ALREADY_REVERSED');
            }

            $term = $this->repo->findTermById((int) $original['term_id'], true);
            if (!$term) {
                throw new ApiException('ترم مرتبط با پرداخت یافت نشد', 404, 'TERM_NOT_FOUND');
            }

            if ($this->repo->hasReversalForPayment($paymentId)) {
                throw new ApiException('این پرداخت قبلاً برگشت زده شده است', 409, 'ALREADY_REVERSED');
            }

            $beforeSnapshot = $this->formatPayment($original);

            $reversalId = $this->repo->insertPayment([
                'term_id'             => (int) $original['term_id'],
                'kind'                => 'reversal',
                'amount'              => -abs((int) $original['amount']),
                'reverses_payment_id' => $paymentId,
                'paid_on'             => $today,
                'method'              => (string) $original['method'],
                'reference'           => $original['reference'] !== null ? (string) $original['reference'] : null,
                'note'                => $reason,
                'recorded_by_user_id' => $actor['id'],
                'client_uuid'         => self::generateUuidV4(),
            ]);

            $reversalRow = $this->repo->findPaymentById($reversalId);
            $formatted = $this->formatPayment($reversalRow);

            $this->repo->insertAuditLog([
                'actor_user_id' => $actor['id'],
                'actor_role'    => $actor['role'],
                'entity_type'   => 'tuition_payment',
                'entity_id'     => $reversalId,
                'action'        => 'payment_reversed',
                'before'        => $beforeSnapshot,
                'after'         => $formatted,
                'reason'        => $reason,
                'ip_address'    => $actor['ip_address'] ?? null,
            ]);

            $this->repo->syncSubscriptionFlatTuition((int) $term['subscription_id']);
            $this->repo->commit();

            return $formatted;
        } catch (PDOException $e) {
            $this->repo->rollBack();
            if ($this->isDuplicateKeyError($e)) {
                throw new ApiException('این پرداخت قبلاً برگشت زده شده است', 409, 'ALREADY_REVERSED', $e);
            }
            throw $e;
        } catch (Throwable $e) {
            $this->repo->rollBack();
            throw $e;
        }
    }

    /**
     * Endpoint 8: GET /api/v1/tuition/students/{student_id}/statement
     */
    public function getStudentStatement(int $studentId): array
    {
        $student = $this->repo->findStudentById($studentId);
        if (!$student) {
            throw new ApiException('دانش‌آموز مورد نظر یافت نشد', 404, 'STUDENT_NOT_FOUND');
        }

        $today = $this->today();
        $subs = $this->repo->listSubscriptionsForStudent($studentId);
        $termRows = $this->repo->listTermsForStudent($studentId);

        $termsBySub = [];
        $totalAmount = 0;
        $totalPaid = 0;

        foreach ($termRows as $row) {
            $formatted = $this->formatTerm($row, $today);
            $subId = $formatted['subscription_id'];
            $termsBySub[$subId][] = $formatted;

            if ($formatted['status'] !== 'cancelled') {
                $totalAmount += $formatted['amount'];
                $totalPaid += $formatted['paid_total'];
            }
        }

        $subscriptionsPayload = [];
        foreach ($subs as $sub) {
            $subId = (int) $sub['subscription_id'];
            $subscriptionsPayload[] = [
                'subscription_id' => $subId,
                'status'          => (string) $sub['status'],
                'is_active'       => (int) $sub['is_active'],
                'monthly_fee'     => (int) $sub['monthly_fee'],
                'course'          => [
                    'id'   => (int) $sub['course_id'],
                    'name' => (string) $sub['course_name'],
                ],
                'terms'           => $termsBySub[$subId] ?? [],
            ];
        }

        return [
            'student'       => [
                'id'        => (int) $student['id'],
                'name'      => (string) $student['name'],
                'phone'     => $student['phone'] !== null ? (string) $student['phone'] : null,
                'grade'     => isset($student['grade']) ? (int) $student['grade'] : null,
                'field'     => $student['field'] !== null ? (string) $student['field'] : null,
                'is_active' => (int) $student['is_active'],
            ],
            'totals'        => [
                'amount'     => $totalAmount,
                'paid_total' => $totalPaid,
                'remaining'  => $totalAmount - $totalPaid,
            ],
            'subscriptions' => $subscriptionsPayload,
        ];
    }

    /**
     * Endpoint 9: GET /api/v1/tuition/audit-log
     *
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listAuditLogs(array $filters, int $page = 1, int $perPage = 20): array
    {
        $clean = [];
        if (!empty($filters['entity_type'])) {
            $clean['entity_type'] = trim((string) $filters['entity_type']);
        }
        if (isset($filters['entity_id']) && $filters['entity_id'] !== '' && $filters['entity_id'] !== null) {
            if (!ctype_digit((string) $filters['entity_id']) || (int) $filters['entity_id'] <= 0) {
                throw new ApiException('پارامتر entity_id باید عدد صحیح مثبت باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['entity_id'] = (int) $filters['entity_id'];
        }
        if (isset($filters['actor_user_id']) && $filters['actor_user_id'] !== '' && $filters['actor_user_id'] !== null) {
            if (!ctype_digit((string) $filters['actor_user_id']) || (int) $filters['actor_user_id'] <= 0) {
                throw new ApiException('پارامتر actor_user_id باید عدد صحیح مثبت باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['actor_user_id'] = (int) $filters['actor_user_id'];
        }
        if (!empty($filters['from'])) {
            if (!IranDay::isValidDate((string) $filters['from'])) {
                throw new ApiException('تاریخ شروع (from) باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['from'] = (string) $filters['from'];
        }
        if (!empty($filters['to'])) {
            if (!IranDay::isValidDate((string) $filters['to'])) {
                throw new ApiException('تاریخ پایان (to) باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['to'] = (string) $filters['to'];
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = Pagination::offset($page, $perPage);

        $result = $this->repo->listAuditLogs($clean, $perPage, $offset);
        $pagination = Pagination::build($page, $perPage, $result['total']);

        $items = array_map(static function (array $row): array {
            $before = null;
            if (isset($row['before_json']) && $row['before_json'] !== null && $row['before_json'] !== '') {
                $decoded = json_decode((string) $row['before_json'], true);
                $before = is_array($decoded) ? $decoded : null;
            }
            $after = null;
            if (isset($row['after_json']) && $row['after_json'] !== null && $row['after_json'] !== '') {
                $decoded = json_decode((string) $row['after_json'], true);
                $after = is_array($decoded) ? $decoded : null;
            }

            return [
                'id'          => (int) $row['id'],
                'actor'       => [
                    'id'   => (int) $row['actor_user_id'],
                    'name' => (string) ($row['actor_name'] ?? ''),
                    'role' => (string) $row['actor_role'],
                ],
                'entity_type' => (string) $row['entity_type'],
                'entity_id'   => (int) $row['entity_id'],
                'action'      => (string) $row['action'],
                'before'      => $before,
                'after'       => $after,
                'reason'      => $row['reason'] !== null ? (string) $row['reason'] : null,
                'created_at'  => (string) $row['created_at'],
            ];
        }, $result['rows']);

        return [
            'items'      => $items,
            'pagination' => $pagination,
        ];
    }

    /**
     * Endpoint 10: GET /api/v1/tuition/export
     *
     * @param array<string, mixed> $filters
     * @return array{content: string, content_type: string, filename: string}
     */
    public function exportTerms(
        string $format,
        array $filters,
        string $sort = 'due_date',
        string $order = 'desc'
    ): array {
        $fmt = strtolower(trim($format));
        if (!in_array($fmt, ['csv', 'xlsx'], true)) {
            throw new ApiException('فرمت خروجی (format) باید csv یا xlsx باشد', 422, 'VALIDATION_ERROR');
        }

        if ($fmt === 'xlsx' && !class_exists('\\PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
            throw new ApiException(
                'خروجی xlsx نیازمند نصب بسته phpoffice/phpspreadsheet است؛ در حال حاضر از format=csv استفاده کنید',
                501,
                'XLSX_NOT_AVAILABLE'
            );
        }

        $cleanFilters = $this->validateTermFilters($filters);
        if (!in_array($sort, self::VALID_SORTS, true)) {
            $sort = 'due_date';
        }
        $orderLower = strtolower($order) === 'asc' ? 'asc' : 'desc';

        $today = $this->today();
        $result = $this->repo->listTerms($cleanFilters, $today, null, 0, $sort, $orderLower);
        $terms = array_map(fn (array $row): array => $this->formatTerm($row, $today), $result['rows']);

        $headers = [
            'شناسه ترم',
            'شناسه اشتراک',
            'نام دانش‌آموز',
            'تلفن',
            'دوره',
            'شماره ترم',
            'تاریخ شروع',
            'تاریخ پایان',
            'سررسید',
            'مبلغ (تومان)',
            'پرداخت‌شده (تومان)',
            'مانده (تومان)',
            'وضعیت تسویه',
            'معوق',
            'وضعیت ترم',
            'دلیل تعدیل',
        ];

        $settlementLabels = [
            'paid'    => 'تسویه‌شده',
            'partial' => 'پرداخت ناقص',
            'unpaid'  => 'پرداخت‌نشده',
            'exempt'  => 'معاف',
        ];
        $statusLabels = [
            'open'      => 'باز',
            'closed'    => 'بسته',
            'cancelled' => 'لغوشده',
        ];

        $rows = [];
        foreach ($terms as $t) {
            $rows[] = [
                $t['id'],
                $t['subscription_id'],
                self::sanitizeCsvCell($t['student']['name']),
                self::sanitizeCsvCell((string) ($t['student']['phone'] ?? '')),
                self::sanitizeCsvCell($t['course']['name']),
                $t['term_number'],
                $t['start_date'],
                $t['end_date'],
                $t['due_date'],
                $t['amount'],
                $t['paid_total'],
                $t['remaining'],
                $settlementLabels[$t['settlement']] ?? $t['settlement'],
                $t['is_overdue'] ? 'بله' : 'خیر',
                $statusLabels[$t['status']] ?? $t['status'],
                self::sanitizeCsvCell((string) ($t['adjustment_reason'] ?? '')),
            ];
        }

        if ($fmt === 'xlsx') {
            $spreadsheetClass = '\\PhpOffice\\PhpSpreadsheet\\Spreadsheet';
            $writerClass = '\\PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx';
            $spreadsheet = new $spreadsheetClass();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setRightToLeft(true);
            $sheet->fromArray($headers, null, 'A1');
            if ($rows !== []) {
                $sheet->fromArray($rows, null, 'A2');
            }
            $tmp = fopen('php://temp', 'r+b');
            $writer = new $writerClass($spreadsheet);
            $writer->save($tmp);
            rewind($tmp);
            $binary = (string) stream_get_contents($tmp);
            fclose($tmp);

            return [
                'content'      => $binary,
                'content_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'filename'     => "tuition-terms-{$today}.xlsx",
            ];
        }

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);
        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return [
            'content'      => $csv,
            'content_type' => 'text/csv; charset=utf-8',
            'filename'     => "tuition-terms-{$today}.csv",
        ];
    }

    /**
     * Endpoint 11: GET /api/v1/tuition/payments/{id}/receipt
     */
    public function getPaymentReceipt(int $paymentId): array
    {
        $paymentRow = $this->repo->findPaymentById($paymentId);
        if (!$paymentRow) {
            throw new ApiException('پرداخت مورد نظر یافت نشد', 404, 'PAYMENT_NOT_FOUND');
        }

        $termRow = $this->repo->findTermById((int) $paymentRow['term_id']);
        if (!$termRow) {
            throw new ApiException('ترم مرتبط با پرداخت یافت نشد', 404, 'TERM_NOT_FOUND');
        }

        $today = $this->today();
        $payment = $this->formatPayment($paymentRow);
        $term = $this->formatTerm($termRow, $today);
        $paidUpToThis = $this->repo->sumPaidUpToPayment((int) $termRow['id'], $paymentId);
        $remainingAfterPayment = $term['amount'] - $paidUpToThis;

        return [
            'receipt_number'          => sprintf('RCP-%06d', $payment['id']),
            'issued_at'               => $payment['created_at'],
            'payment'                 => $payment,
            'term'                    => [
                'id'          => $term['id'],
                'term_number' => $term['term_number'],
                'start_date'  => $term['start_date'],
                'end_date'    => $term['end_date'],
                'due_date'    => $term['due_date'],
                'amount'      => $term['amount'],
                'paid_total'  => $term['paid_total'],
                'remaining'   => $term['remaining'],
                'settlement'  => $term['settlement'],
                'status'      => $term['status'],
            ],
            'student'                 => $term['student'],
            'course'                  => $term['course'],
            'recorded_by'             => $payment['recorded_by'],
            'remaining_after_payment' => $remainingAfterPayment,
        ];
    }

    /**
     * Format a DB term row into the exact contract Term object.
     */
    public function formatTerm(array $row, string $today): array
    {
        $amount = (int) $row['amount'];
        $paidTotal = (int) ($row['paid_total'] ?? 0);
        $remaining = $amount - $paidTotal;
        $status = (string) $row['status'];
        $dueDate = (string) $row['due_date'];
        $settlement = self::computeSettlement($amount, $paidTotal);
        $isOverdue = ($status !== 'cancelled') && ($dueDate < $today) && ($remaining > 0);

        return [
            'id'                => (int) $row['id'],
            'subscription_id'   => (int) $row['subscription_id'],
            'term_number'       => (int) $row['term_number'],
            'student'           => [
                'id'    => (int) $row['student_id'],
                'name'  => (string) ($row['student_name'] ?? ''),
                'phone' => $row['student_phone'] !== null ? (string) $row['student_phone'] : null,
            ],
            'course'            => [
                'id'   => (int) $row['course_id'],
                'name' => (string) ($row['course_name'] ?? ''),
            ],
            'start_date'        => (string) $row['start_date'],
            'end_date'          => (string) $row['end_date'],
            'due_date'          => $dueDate,
            'amount'            => $amount,
            'paid_total'        => $paidTotal,
            'remaining'         => $remaining,
            'settlement'        => $settlement,
            'is_overdue'        => $isOverdue,
            'adjustment_reason' => $row['adjustment_reason'] !== null ? (string) $row['adjustment_reason'] : null,
            'status'            => $status,
            'created_at'        => (string) $row['created_at'],
        ];
    }

    /**
     * Format a DB payment row into the exact contract Payment object.
     */
    public function formatPayment(array $row): array
    {
        return [
            'id'                  => (int) $row['id'],
            'term_id'             => (int) $row['term_id'],
            'kind'                => (string) $row['kind'],
            'amount'              => (int) $row['amount'],
            'reverses_payment_id' => $row['reverses_payment_id'] !== null ? (int) $row['reverses_payment_id'] : null,
            'paid_on'             => (string) $row['paid_on'],
            'method'              => (string) $row['method'],
            'reference'           => $row['reference'] !== null ? (string) $row['reference'] : null,
            'note'                => $row['note'] !== null ? (string) $row['note'] : null,
            'recorded_by'         => [
                'id'   => (int) $row['recorded_by_user_id'],
                'name' => (string) ($row['recorded_by_name'] ?? ''),
            ],
            'is_reversed'         => (bool) ((int) ($row['is_reversed'] ?? 0)),
            'created_at'          => (string) $row['created_at'],
        ];
    }

    /**
     * Neutralize spreadsheet formula injection on untrusted text cells in CSV/XLSX exports.
     */
    public static function sanitizeCsvCell(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $first = $value[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function validateTermFilters(array $filters): array
    {
        $clean = [];

        if (isset($filters['student_id']) && $filters['student_id'] !== '' && $filters['student_id'] !== null) {
            if (!ctype_digit((string) $filters['student_id']) || (int) $filters['student_id'] <= 0) {
                throw new ApiException('پارامتر student_id باید عدد صحیح مثبت باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['student_id'] = (int) $filters['student_id'];
        }

        if (isset($filters['subscription_id']) && $filters['subscription_id'] !== '' && $filters['subscription_id'] !== null) {
            if (!ctype_digit((string) $filters['subscription_id']) || (int) $filters['subscription_id'] <= 0) {
                throw new ApiException('پارامتر subscription_id باید عدد صحیح مثبت باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['subscription_id'] = (int) $filters['subscription_id'];
        }

        if (isset($filters['settlement']) && $filters['settlement'] !== '' && $filters['settlement'] !== null) {
            $s = strtolower(trim((string) $filters['settlement']));
            if (!in_array($s, self::VALID_SETTLEMENTS, true)) {
                throw new ApiException('پارامتر settlement نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $clean['settlement'] = $s;
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $st = strtolower(trim((string) $filters['status']));
            if (!in_array($st, self::VALID_TERM_STATUSES, true)) {
                throw new ApiException('پارامتر status نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $clean['status'] = $st;
        }

        if (isset($filters['overdue']) && $filters['overdue'] !== '' && $filters['overdue'] !== null) {
            $raw = strtolower(trim((string) $filters['overdue']));
            if (in_array($raw, ['1', 'true'], true)) {
                $clean['overdue'] = true;
            } elseif (in_array($raw, ['0', 'false'], true)) {
                $clean['overdue'] = false;
            } else {
                throw new ApiException('پارامتر overdue باید 1 یا 0 باشد', 422, 'VALIDATION_ERROR');
            }
        }

        if (!empty($filters['due_from'])) {
            if (!IranDay::isValidDate((string) $filters['due_from'])) {
                throw new ApiException('تاریخ due_from باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['due_from'] = (string) $filters['due_from'];
        }

        if (!empty($filters['due_to'])) {
            if (!IranDay::isValidDate((string) $filters['due_to'])) {
                throw new ApiException('تاریخ due_to باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
            }
            $clean['due_to'] = (string) $filters['due_to'];
        }

        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $clean['search'] = trim((string) $filters['search']);
        }

        return $clean;
    }

    private function requireStrictPositiveInt(mixed $value, string $label): int
    {
        if (!is_int($value) || $value <= 0) {
            throw new ApiException("{$label} باید عدد صحیح مثبت باشد", 422, 'VALIDATION_ERROR');
        }
        return $value;
    }

    private function requireStrictNonNegativeInt(mixed $value, string $label): int
    {
        if (!is_int($value) || $value < 0) {
            throw new ApiException("{$label} باید عدد صحیح نامنفی (تومان) باشد", 422, 'VALIDATION_ERROR');
        }
        return $value;
    }

    private function isDuplicateKeyError(PDOException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $sqlState === '23000' && $driverCode === 1062;
    }

    private static function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
