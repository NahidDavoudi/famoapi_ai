<?php

declare(strict_types=1);

namespace App\Modules\Tuition;

use App\Core\Database;
use App\Modules\Bot\IranDay;
use PDO;

/**
 * Data access layer for the Tuition Management module.
 *
 * All SQL queries use PDO prepared statements with explicit parameter bindings.
 * Write methods expect the caller (TuitionService) to manage transactions and
 * NEVER invoke DDL (such as Subscription::ensureTuitionColumns()) inside a
 * transaction.
 */
class TuitionRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnection();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function beginTransaction(): void
    {
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
        }
    }

    public function commit(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * Fetch active subscriptions (active subscription + active student) joined
     * with their latest non-cancelled term and highest term_number across all
     * terms (including cancelled ones) so suggested term numbers never collide.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listActiveSubscriptionsWithLatestTerm(?string $search = null): array
    {
        $sql = "
            SELECT
                sub.id AS subscription_id,
                sub.student_id,
                sub.course_id,
                sub.monthly_fee,
                st.name AS student_name,
                st.phone AS student_phone,
                c.name AS course_name,
                c.price AS course_price,
                lt.id AS latest_term_id,
                lt.term_number AS latest_term_number,
                lt.start_date AS latest_start_date,
                lt.end_date AS latest_end_date,
                lt.due_date AS latest_due_date,
                lt.amount AS latest_amount,
                COALESCE(lp.paid_total, 0) AS latest_paid_total,
                COALESCE(sr.total_remaining, 0) AS subscription_total_remaining,
                COALESCE(mt.max_term_number, 0) AS max_term_number
            FROM subscriptions sub
            INNER JOIN students st ON st.id = sub.student_id
            INNER JOIN courses c ON c.id = sub.course_id
            LEFT JOIN (
                SELECT t1.subscription_id, t1.id, t1.term_number, t1.start_date, t1.end_date, t1.due_date, t1.amount
                FROM tuition_terms t1
                INNER JOIN (
                    SELECT subscription_id, MAX(term_number) AS max_active_num
                    FROM tuition_terms
                    WHERE status <> 'cancelled'
                    GROUP BY subscription_id
                ) t2 ON t2.subscription_id = t1.subscription_id AND t2.max_active_num = t1.term_number
                WHERE t1.status <> 'cancelled'
            ) lt ON lt.subscription_id = sub.id
            LEFT JOIN (
                SELECT term_id, SUM(amount) AS paid_total
                FROM tuition_payments
                GROUP BY term_id
            ) lp ON lp.term_id = lt.id
            LEFT JOIN (
                SELECT
                    t.subscription_id,
                    COALESCE(SUM(CAST(t.amount AS SIGNED) - COALESCE(tp.paid_total, 0)), 0) AS total_remaining
                FROM tuition_terms t
                LEFT JOIN (
                    SELECT term_id, SUM(amount) AS paid_total
                    FROM tuition_payments
                    GROUP BY term_id
                ) tp ON tp.term_id = t.id
                WHERE t.status <> 'cancelled'
                GROUP BY t.subscription_id
            ) sr ON sr.subscription_id = sub.id
            LEFT JOIN (
                SELECT subscription_id, MAX(term_number) AS max_term_number
                FROM tuition_terms
                GROUP BY subscription_id
            ) mt ON mt.subscription_id = sub.id
            WHERE sub.is_active = 1
              AND sub.status = 'active'
              AND st.is_active = 1
        ";

        $params = [];
        if ($search !== null && trim($search) !== '') {
            $like = '%' . trim($search) . '%';
            $sql .= ' AND (st.name LIKE :search_name OR st.phone LIKE :search_phone OR c.name LIKE :search_course)';
            $params[':search_name'] = $like;
            $params[':search_phone'] = $like;
            $params[':search_course'] = $like;
        }

        $sql .= ' ORDER BY COALESCE(lt.end_date, \'0000-00-00\') ASC, sub.id ASC';

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Find a subscription joined with student and course (optionally locked FOR UPDATE).
     */
    public function findSubscriptionById(int $subscriptionId, bool $forUpdate = false): ?array
    {
        $sql = '
            SELECT
                sub.id,
                sub.student_id,
                sub.course_id,
                sub.status,
                sub.is_active,
                sub.monthly_fee,
                sub.tuition_status,
                sub.tuition_due_date,
                sub.last_payment_date,
                st.name AS student_name,
                st.phone AS student_phone,
                c.name AS course_name,
                c.price AS course_price
            FROM subscriptions sub
            INNER JOIN students st ON st.id = sub.student_id
            INNER JOIN courses c ON c.id = sub.course_id
            WHERE sub.id = :id
            LIMIT 1
        ' . ($forUpdate ? ' FOR UPDATE' : '');

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':id', $subscriptionId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function findTermBySubscriptionAndNumber(int $subscriptionId, int $termNumber): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, subscription_id, term_number, status
             FROM tuition_terms
             WHERE subscription_id = :subscription_id AND term_number = :term_number
             LIMIT 1'
        );
        $stmt->bindValue(':subscription_id', $subscriptionId, PDO::PARAM_INT);
        $stmt->bindValue(':term_number', $termNumber, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function insertTerm(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tuition_terms (
                subscription_id,
                term_number,
                start_date,
                end_date,
                due_date,
                amount,
                adjustment_reason,
                status,
                created_by,
                created_at,
                updated_at
            ) VALUES (
                :subscription_id,
                :term_number,
                :start_date,
                :end_date,
                :due_date,
                :amount,
                :adjustment_reason,
                :status,
                :created_by,
                CURRENT_TIMESTAMP,
                CURRENT_TIMESTAMP
            )'
        );

        $stmt->bindValue(':subscription_id', (int) $data['subscription_id'], PDO::PARAM_INT);
        $stmt->bindValue(':term_number', (int) $data['term_number'], PDO::PARAM_INT);
        $stmt->bindValue(':start_date', (string) $data['start_date'], PDO::PARAM_STR);
        $stmt->bindValue(':end_date', (string) $data['end_date'], PDO::PARAM_STR);
        $stmt->bindValue(':due_date', (string) $data['due_date'], PDO::PARAM_STR);
        $stmt->bindValue(':amount', (int) $data['amount'], PDO::PARAM_INT);
        $stmt->bindValue(':adjustment_reason', $data['adjustment_reason'], $data['adjustment_reason'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':status', (string) ($data['status'] ?? 'open'), PDO::PARAM_STR);
        $stmt->bindValue(':created_by', $data['created_by'], $data['created_by'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    public function findTermById(int $termId, bool $forUpdate = false): ?array
    {
        if ($forUpdate) {
            $lockStmt = $this->pdo->prepare('SELECT id FROM tuition_terms WHERE id = :id LIMIT 1 FOR UPDATE');
            $lockStmt->bindValue(':id', $termId, PDO::PARAM_INT);
            $lockStmt->execute();
            if (!$lockStmt->fetch()) {
                return null;
            }
        }

        $sql = '
            SELECT
                t.id,
                t.subscription_id,
                t.term_number,
                t.start_date,
                t.end_date,
                t.due_date,
                t.amount,
                t.adjustment_reason,
                t.status,
                t.created_by,
                t.created_at,
                t.updated_at,
                sub.student_id,
                sub.course_id,
                sub.monthly_fee AS subscription_monthly_fee,
                st.name AS student_name,
                st.phone AS student_phone,
                c.name AS course_name,
                COALESCE(p.paid_total, 0) AS paid_total
            FROM tuition_terms t
            INNER JOIN subscriptions sub ON sub.id = t.subscription_id
            INNER JOIN students st ON st.id = sub.student_id
            INNER JOIN courses c ON c.id = sub.course_id
            LEFT JOIN (
                SELECT term_id, SUM(amount) AS paid_total
                FROM tuition_payments
                GROUP BY term_id
            ) p ON p.term_id = t.id
            WHERE t.id = :id
            LIMIT 1
        ';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':id', $termId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function updateTerm(int $termId, array $fields): void
    {
        $allowed = ['amount', 'start_date', 'end_date', 'due_date', 'adjustment_reason', 'status'];
        $clauses = [];
        $params = [':id' => $termId];

        foreach ($allowed as $col) {
            if (array_key_exists($col, $fields)) {
                $clauses[] = "{$col} = :{$col}";
                $params[":{$col}"] = $fields[$col];
            }
        }

        if ($clauses === []) {
            return;
        }

        $clauses[] = 'updated_at = CURRENT_TIMESTAMP';
        $sql = 'UPDATE tuition_terms SET ' . implode(', ', $clauses) . ' WHERE id = :id';
        $stmt = $this->pdo->prepare($sql);

        foreach ($params as $key => $val) {
            if ($val === null) {
                $stmt->bindValue($key, null, PDO::PARAM_NULL);
            } elseif (is_int($val)) {
                $stmt->bindValue($key, $val, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($key, (string) $val, PDO::PARAM_STR);
            }
        }

        $stmt->execute();
    }

    /**
     * Build shared FROM/JOIN + WHERE clause and parameter bindings for terms listing and summary.
     *
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function buildTermsQueryParts(array $filters, string $today): array
    {
        $conditions = [];
        $params = [];

        if (!empty($filters['student_id'])) {
            $conditions[] = 'sub.student_id = :student_id';
            $params[':student_id'] = (int) $filters['student_id'];
        }

        if (!empty($filters['subscription_id'])) {
            $conditions[] = 't.subscription_id = :subscription_id';
            $params[':subscription_id'] = (int) $filters['subscription_id'];
        }

        if (!empty($filters['status'])) {
            $conditions[] = 't.status = :status';
            $params[':status'] = (string) $filters['status'];
        }

        if (!empty($filters['due_from'])) {
            $conditions[] = 't.due_date >= :due_from';
            $params[':due_from'] = (string) $filters['due_from'];
        }

        if (!empty($filters['due_to'])) {
            $conditions[] = 't.due_date <= :due_to';
            $params[':due_to'] = (string) $filters['due_to'];
        }

        if (!empty($filters['search'])) {
            $like = '%' . trim((string) $filters['search']) . '%';
            $conditions[] = '(st.name LIKE :search_name OR st.phone LIKE :search_phone OR c.name LIKE :search_course)';
            $params[':search_name'] = $like;
            $params[':search_phone'] = $like;
            $params[':search_course'] = $like;
        }

        if (!empty($filters['settlement'])) {
            $settlement = (string) $filters['settlement'];
            if ($settlement === 'exempt') {
                $conditions[] = 't.amount = 0';
            } elseif ($settlement === 'paid') {
                $conditions[] = 't.amount > 0 AND (CAST(t.amount AS SIGNED) - COALESCE(p.paid_total, 0)) <= 0';
            } elseif ($settlement === 'partial') {
                $conditions[] = 't.amount > 0 AND COALESCE(p.paid_total, 0) > 0 AND COALESCE(p.paid_total, 0) < CAST(t.amount AS SIGNED)';
            } elseif ($settlement === 'unpaid') {
                $conditions[] = 't.amount > 0 AND COALESCE(p.paid_total, 0) <= 0';
            }
        }

        if (array_key_exists('overdue', $filters) && $filters['overdue'] !== null) {
            if ($filters['overdue'] === true) {
                $conditions[] = "t.status <> 'cancelled' AND t.due_date < :today_overdue AND (CAST(t.amount AS SIGNED) - COALESCE(p.paid_total, 0)) > 0";
                $params[':today_overdue'] = $today;
            } else {
                $conditions[] = "NOT (t.status <> 'cancelled' AND t.due_date < :today_not_overdue AND (CAST(t.amount AS SIGNED) - COALESCE(p.paid_total, 0)) > 0)";
                $params[':today_not_overdue'] = $today;
            }
        }

        $whereSql = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';

        $baseJoins = '
            FROM tuition_terms t
            INNER JOIN subscriptions sub ON sub.id = t.subscription_id
            INNER JOIN students st ON st.id = sub.student_id
            INNER JOIN courses c ON c.id = sub.course_id
            LEFT JOIN (
                SELECT term_id, SUM(amount) AS paid_total
                FROM tuition_payments
                GROUP BY term_id
            ) p ON p.term_id = t.id
        ';

        return [$baseJoins, $whereSql, $params];
    }

    /**
     * Query terms with filters, sorting, and optional pagination (pass null limit for export).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function listTerms(
        array $filters,
        string $today,
        ?int $limit,
        int $offset,
        string $sort,
        string $order
    ): array {
        [$baseJoins, $whereSql, $params] = $this->buildTermsQueryParts($filters, $today);

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) ' . $baseJoins . $whereSql);
        foreach ($params as $key => $val) {
            $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sortMap = [
            'id'          => 't.id',
            'due_date'    => 't.due_date',
            'start_date'  => 't.start_date',
            'end_date'    => 't.end_date',
            'amount'      => 't.amount',
            'term_number' => 't.term_number',
            'created_at'  => 't.created_at',
        ];
        $orderByCol = $sortMap[$sort] ?? 't.due_date';
        $orderDir = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';

        $dataSql = '
            SELECT
                t.id,
                t.subscription_id,
                t.term_number,
                t.start_date,
                t.end_date,
                t.due_date,
                t.amount,
                t.adjustment_reason,
                t.status,
                t.created_by,
                t.created_at,
                t.updated_at,
                sub.student_id,
                sub.course_id,
                st.name AS student_name,
                st.phone AS student_phone,
                c.name AS course_name,
                COALESCE(p.paid_total, 0) AS paid_total
        ' . $baseJoins . $whereSql . " ORDER BY {$orderByCol} {$orderDir}, t.id DESC";

        if ($limit !== null) {
            $dataSql .= ' LIMIT :limit OFFSET :offset';
        }

        $dataStmt = $this->pdo->prepare($dataSql);
        foreach ($params as $key => $val) {
            $dataStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if ($limit !== null) {
            $dataStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        }
        $dataStmt->execute();

        return [
            'rows'  => $dataStmt->fetchAll(),
            'total' => $total,
        ];
    }

    /**
     * Compute aggregate totals over the entire filtered result set (no pagination),
     * excluding cancelled terms just like the student statement totals.
     *
     * @param array<string, mixed> $filters
     * @return array{amount_total: int, paid_total: int, remaining_total: int, overdue_count: int, terms_count: int}
     */
    public function summarizeTerms(array $filters, string $today): array
    {
        [$baseJoins, $whereSql, $params] = $this->buildTermsQueryParts($filters, $today);
        $summaryWhere = $whereSql === ''
            ? " WHERE t.status <> 'cancelled'"
            : $whereSql . " AND t.status <> 'cancelled'";

        $sql = "
            SELECT
                COALESCE(SUM(t.amount), 0) AS amount_total,
                COALESCE(SUM(COALESCE(p.paid_total, 0)), 0) AS paid_total,
                COALESCE(SUM(CAST(t.amount AS SIGNED) - COALESCE(p.paid_total, 0)), 0) AS remaining_total,
                COALESCE(SUM(
                    CASE
                        WHEN t.due_date < :today_summary_overdue
                         AND (CAST(t.amount AS SIGNED) - COALESCE(p.paid_total, 0)) > 0
                        THEN 1
                        ELSE 0
                    END
                ), 0) AS overdue_count,
                COUNT(*) AS terms_count
        " . $baseJoins . $summaryWhere;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':today_summary_overdue', $today, PDO::PARAM_STR);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $row = $stmt->fetch() ?: [];

        return [
            'amount_total'    => (int) ($row['amount_total'] ?? 0),
            'paid_total'      => (int) ($row['paid_total'] ?? 0),
            'remaining_total' => (int) ($row['remaining_total'] ?? 0),
            'overdue_count'   => (int) ($row['overdue_count'] ?? 0),
            'terms_count'     => (int) ($row['terms_count'] ?? 0),
        ];
    }

    /**
     * List payments (and reversals) for a single term, enriched with recorder name and is_reversed flag.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listPaymentsByTermId(int $termId): array
    {
        $sql = "
            SELECT
                p.id,
                p.term_id,
                p.kind,
                p.amount,
                p.reverses_payment_id,
                p.paid_on,
                p.method,
                p.reference,
                p.note,
                p.recorded_by_user_id,
                p.client_uuid,
                p.created_at,
                COALESCE(NULLIF(u.full_name, ''), NULLIF(adm.name, ''), NULLIF(sup.name, ''), u.username, '') AS recorded_by_name,
                CASE WHEN rev.id IS NOT NULL THEN 1 ELSE 0 END AS is_reversed
            FROM tuition_payments p
            LEFT JOIN users u ON u.id = p.recorded_by_user_id
            LEFT JOIN admins adm ON u.role = 'admin' AND adm.id = u.linked_id
            LEFT JOIN supporters sup ON u.role = 'supporter' AND sup.id = u.linked_id
            LEFT JOIN tuition_payments rev ON rev.reverses_payment_id = p.id
            WHERE p.term_id = :term_id
            ORDER BY p.created_at ASC, p.id ASC
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':term_id', $termId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function findPaymentById(int $paymentId, bool $forUpdate = false): ?array
    {
        if ($forUpdate) {
            $lock = $this->pdo->prepare('SELECT id FROM tuition_payments WHERE id = :id LIMIT 1 FOR UPDATE');
            $lock->bindValue(':id', $paymentId, PDO::PARAM_INT);
            $lock->execute();
            if (!$lock->fetch()) {
                return null;
            }
        }

        $sql = "
            SELECT
                p.id,
                p.term_id,
                p.kind,
                p.amount,
                p.reverses_payment_id,
                p.paid_on,
                p.method,
                p.reference,
                p.note,
                p.recorded_by_user_id,
                p.client_uuid,
                p.created_at,
                COALESCE(NULLIF(u.full_name, ''), NULLIF(adm.name, ''), NULLIF(sup.name, ''), u.username, '') AS recorded_by_name,
                CASE WHEN rev.id IS NOT NULL THEN 1 ELSE 0 END AS is_reversed
            FROM tuition_payments p
            LEFT JOIN users u ON u.id = p.recorded_by_user_id
            LEFT JOIN admins adm ON u.role = 'admin' AND adm.id = u.linked_id
            LEFT JOIN supporters sup ON u.role = 'supporter' AND sup.id = u.linked_id
            LEFT JOIN tuition_payments rev ON rev.reverses_payment_id = p.id
            WHERE p.id = :id
            LIMIT 1
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':id', $paymentId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function findPaymentByClientUuid(string $clientUuid): ?array
    {
        $sql = "
            SELECT
                p.id,
                p.term_id,
                p.kind,
                p.amount,
                p.reverses_payment_id,
                p.paid_on,
                p.method,
                p.reference,
                p.note,
                p.recorded_by_user_id,
                p.client_uuid,
                p.created_at,
                COALESCE(NULLIF(u.full_name, ''), NULLIF(adm.name, ''), NULLIF(sup.name, ''), u.username, '') AS recorded_by_name,
                CASE WHEN rev.id IS NOT NULL THEN 1 ELSE 0 END AS is_reversed
            FROM tuition_payments p
            LEFT JOIN users u ON u.id = p.recorded_by_user_id
            LEFT JOIN admins adm ON u.role = 'admin' AND adm.id = u.linked_id
            LEFT JOIN supporters sup ON u.role = 'supporter' AND sup.id = u.linked_id
            LEFT JOIN tuition_payments rev ON rev.reverses_payment_id = p.id
            WHERE p.client_uuid = :uuid
            LIMIT 1
        ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':uuid', $clientUuid, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function hasReversalForPayment(int $paymentId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM tuition_payments WHERE reverses_payment_id = :id LIMIT 1'
        );
        $stmt->bindValue(':id', $paymentId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    public function insertPayment(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tuition_payments (
                term_id,
                kind,
                amount,
                reverses_payment_id,
                paid_on,
                method,
                reference,
                note,
                recorded_by_user_id,
                client_uuid,
                created_at
            ) VALUES (
                :term_id,
                :kind,
                :amount,
                :reverses_payment_id,
                :paid_on,
                :method,
                :reference,
                :note,
                :recorded_by_user_id,
                :client_uuid,
                CURRENT_TIMESTAMP
            )'
        );

        $stmt->bindValue(':term_id', (int) $data['term_id'], PDO::PARAM_INT);
        $stmt->bindValue(':kind', (string) $data['kind'], PDO::PARAM_STR);
        $stmt->bindValue(':amount', (int) $data['amount'], PDO::PARAM_INT);
        $stmt->bindValue(
            ':reverses_payment_id',
            $data['reverses_payment_id'],
            $data['reverses_payment_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT
        );
        $stmt->bindValue(':paid_on', (string) $data['paid_on'], PDO::PARAM_STR);
        $stmt->bindValue(':method', (string) $data['method'], PDO::PARAM_STR);
        $stmt->bindValue(':reference', $data['reference'], $data['reference'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':note', $data['note'], $data['note'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':recorded_by_user_id', (int) $data['recorded_by_user_id'], PDO::PARAM_INT);
        $stmt->bindValue(':client_uuid', (string) $data['client_uuid'], PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    public function sumPaidUpToPayment(int $termId, int $paymentId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0)
             FROM tuition_payments
             WHERE term_id = :term_id AND id <= :payment_id'
        );
        $stmt->bindValue(':term_id', $termId, PDO::PARAM_INT);
        $stmt->bindValue(':payment_id', $paymentId, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * Insert an immutable audit log record. Must be executed inside the same
     * transaction as the data mutation so any failure triggers a full rollback.
     */
    public function insertAuditLog(array $data): int
    {
        $beforeJson = array_key_exists('before', $data) && $data['before'] !== null
            ? json_encode($data['before'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : null;
        $afterJson = array_key_exists('after', $data) && $data['after'] !== null
            ? json_encode($data['after'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO tuition_audit_log (
                actor_user_id,
                actor_role,
                entity_type,
                entity_id,
                action,
                before_json,
                after_json,
                reason,
                ip_address,
                created_at
            ) VALUES (
                :actor_user_id,
                :actor_role,
                :entity_type,
                :entity_id,
                :action,
                :before_json,
                :after_json,
                :reason,
                :ip_address,
                CURRENT_TIMESTAMP
            )'
        );

        $stmt->bindValue(':actor_user_id', (int) $data['actor_user_id'], PDO::PARAM_INT);
        $stmt->bindValue(':actor_role', (string) $data['actor_role'], PDO::PARAM_STR);
        $stmt->bindValue(':entity_type', (string) $data['entity_type'], PDO::PARAM_STR);
        $stmt->bindValue(':entity_id', (int) $data['entity_id'], PDO::PARAM_INT);
        $stmt->bindValue(':action', (string) $data['action'], PDO::PARAM_STR);
        $stmt->bindValue(':before_json', $beforeJson, $beforeJson === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':after_json', $afterJson, $afterJson === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':reason', $data['reason'] ?? null, empty($data['reason']) ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':ip_address', $data['ip_address'] ?? null, empty($data['ip_address']) ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Synchronize the legacy flat tuition columns on `subscriptions`
     * (`tuition_status`, `tuition_due_date`, `last_payment_date`, and optionally
     * `monthly_fee`) inside the active transaction without invoking any DDL.
     */
    public function syncSubscriptionFlatTuition(int $subscriptionId, ?int $newMonthlyFee = null): void
    {
        $termStmt = $this->pdo->prepare(
            "SELECT
                t.id,
                t.amount,
                t.due_date,
                COALESCE((SELECT SUM(p.amount) FROM tuition_payments p WHERE p.term_id = t.id), 0) AS paid_total
             FROM tuition_terms t
             WHERE t.subscription_id = :subscription_id
               AND t.status <> 'cancelled'
             ORDER BY t.term_number DESC, t.id DESC
             LIMIT 1"
        );
        $termStmt->bindValue(':subscription_id', $subscriptionId, PDO::PARAM_INT);
        $termStmt->execute();
        $latestTerm = $termStmt->fetch();

        if ($latestTerm) {
            $amount = (int) $latestTerm['amount'];
            $paidTotal = (int) $latestTerm['paid_total'];
            $tuitionStatus = TuitionService::computeSettlement($amount, $paidTotal);
            $tuitionDueDate = (string) $latestTerm['due_date'];
        } else {
            $tuitionStatus = 'unpaid';
            $tuitionDueDate = null;
        }

        $lastPayStmt = $this->pdo->prepare(
            "SELECT MAX(p.paid_on)
             FROM tuition_payments p
             INNER JOIN tuition_terms t ON t.id = p.term_id
             WHERE t.subscription_id = :subscription_id
               AND p.kind = 'payment'
               AND NOT EXISTS (
                   SELECT 1 FROM tuition_payments rev WHERE rev.reverses_payment_id = p.id
               )"
        );
        $lastPayStmt->bindValue(':subscription_id', $subscriptionId, PDO::PARAM_INT);
        $lastPayStmt->execute();
        $lastPaymentDate = $lastPayStmt->fetchColumn();
        $lastPaymentDate = ($lastPaymentDate !== false && $lastPaymentDate !== null) ? (string) $lastPaymentDate : null;

        $sql = 'UPDATE subscriptions
                SET tuition_status = :tuition_status,
                    tuition_due_date = :tuition_due_date,
                    last_payment_date = :last_payment_date';
        if ($newMonthlyFee !== null) {
            $sql .= ', monthly_fee = :monthly_fee';
        }
        $sql .= ', updated_at = CURRENT_TIMESTAMP WHERE id = :id';

        $upd = $this->pdo->prepare($sql);
        $upd->bindValue(':tuition_status', $tuitionStatus, PDO::PARAM_STR);
        $upd->bindValue(':tuition_due_date', $tuitionDueDate, $tuitionDueDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $upd->bindValue(':last_payment_date', $lastPaymentDate, $lastPaymentDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        if ($newMonthlyFee !== null) {
            $upd->bindValue(':monthly_fee', $newMonthlyFee, PDO::PARAM_INT);
        }
        $upd->bindValue(':id', $subscriptionId, PDO::PARAM_INT);
        $upd->execute();
    }

    public function findStudentById(int $studentId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, phone, grade, field, is_active
             FROM students
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->bindValue(':id', $studentId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listSubscriptionsForStudent(int $studentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                sub.id AS subscription_id,
                sub.course_id,
                sub.status,
                sub.is_active,
                sub.monthly_fee,
                c.name AS course_name
             FROM subscriptions sub
             INNER JOIN courses c ON c.id = sub.course_id
             WHERE sub.student_id = :student_id
             ORDER BY sub.id ASC'
        );
        $stmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTermsForStudent(int $studentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                t.id,
                t.subscription_id,
                t.term_number,
                t.start_date,
                t.end_date,
                t.due_date,
                t.amount,
                t.adjustment_reason,
                t.status,
                t.created_by,
                t.created_at,
                t.updated_at,
                sub.student_id,
                sub.course_id,
                st.name AS student_name,
                st.phone AS student_phone,
                c.name AS course_name,
                COALESCE(p.paid_total, 0) AS paid_total
             FROM tuition_terms t
             INNER JOIN subscriptions sub ON sub.id = t.subscription_id
             INNER JOIN students st ON st.id = sub.student_id
             INNER JOIN courses c ON c.id = sub.course_id
             LEFT JOIN (
                 SELECT term_id, SUM(amount) AS paid_total
                 FROM tuition_payments
                 GROUP BY term_id
             ) p ON p.term_id = t.id
             WHERE sub.student_id = :student_id
             ORDER BY t.subscription_id ASC, t.term_number ASC, t.id ASC'
        );
        $stmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * List audit log entries with filtering and pagination.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function listAuditLogs(array $filters, int $limit, int $offset): array
    {
        $conditions = [];
        $params = [];

        if (!empty($filters['entity_type'])) {
            $conditions[] = 'a.entity_type = :entity_type';
            $params[':entity_type'] = (string) $filters['entity_type'];
        }

        if (!empty($filters['entity_id'])) {
            $conditions[] = 'a.entity_id = :entity_id';
            $params[':entity_id'] = (int) $filters['entity_id'];
        }

        if (!empty($filters['actor_user_id'])) {
            $conditions[] = 'a.actor_user_id = :actor_user_id';
            $params[':actor_user_id'] = (int) $filters['actor_user_id'];
        }

        if (!empty($filters['from'])) {
            $bounds = IranDay::dayBoundsUtc((string) $filters['from']);
            $conditions[] = 'a.created_at >= :from_utc';
            $params[':from_utc'] = $bounds['start'];
        }

        if (!empty($filters['to'])) {
            $bounds = IranDay::dayBoundsUtc((string) $filters['to']);
            $conditions[] = 'a.created_at < :to_utc';
            $params[':to_utc'] = $bounds['end'];
        }

        $whereSql = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM tuition_audit_log a' . $whereSql);
        foreach ($params as $key => $val) {
            $countStmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                a.id,
                a.actor_user_id,
                a.actor_role,
                a.entity_type,
                a.entity_id,
                a.action,
                a.before_json,
                a.after_json,
                a.reason,
                a.ip_address,
                a.created_at,
                COALESCE(NULLIF(u.full_name, ''), NULLIF(adm.name, ''), NULLIF(sup.name, ''), u.username, '') AS actor_name
            FROM tuition_audit_log a
            LEFT JOIN users u ON u.id = a.actor_user_id
            LEFT JOIN admins adm ON u.role = 'admin' AND adm.id = u.linked_id
            LEFT JOIN supporters sup ON u.role = 'supporter' AND sup.id = u.linked_id
            {$whereSql}
            ORDER BY a.created_at DESC, a.id DESC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows'  => $stmt->fetchAll(),
            'total' => $total,
        ];
    }

    public function hasTermsForSubscription(int $subscriptionId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM tuition_terms WHERE subscription_id = :subscription_id LIMIT 1'
        );
        $stmt->bindValue(':subscription_id', $subscriptionId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }
}
