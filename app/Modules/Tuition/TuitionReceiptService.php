<?php

declare(strict_types=1);

namespace App\Modules\Tuition;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\Storage;
use App\Modules\Bot\IranDay;
use PDO;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Service for student-uploaded card-to-card tuition payment receipts and
 * admin approval/rejection workflow.
 *
 * Keeps `tuition_payments` strictly immutable by staging uploads in
 * `tuition_payment_receipts` and delegating ledger creation on approval
 * to TuitionService::recordPayment() with a deterministic client_uuid.
 */
class TuitionReceiptService
{
    public const VALID_STATUSES = ['pending', 'approved', 'rejected'];
    private const ALLOWED_RECEIPT_EXTS = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    private PDO $db;
    private TuitionService $tuitionService;

    public function __construct(?PDO $db = null, ?TuitionService $tuitionService = null)
    {
        $this->db = $db ?? Database::getConnection();
        $this->tuitionService = $tuitionService ?? new TuitionService();
    }

    /**
     * Full student tuition statement merged with their submitted receipts.
     *
     * @return array<string, mixed>
     */
    public function getStudentStatementWithReceipts(int $studentId): array
    {
        $statement = $this->tuitionService->getStudentStatement($studentId);
        $statement['receipts'] = $this->listByStudent($studentId);
        return $statement;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listByStudent(int $studentId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.student_id, r.term_id, r.amount, r.paid_on, r.tracking_code,
                    r.file_path, r.note, r.status, r.reviewed_by_user_id, r.reviewed_at,
                    r.rejection_reason, r.approved_payment_id, r.created_at, r.updated_at,
                    t.term_number, t.start_date, t.end_date, c.name AS course_name
             FROM tuition_payment_receipts r
             INNER JOIN tuition_terms t ON t.id = r.term_id
             INNER JOIN subscriptions s ON s.id = t.subscription_id
             LEFT JOIN courses c ON c.id = s.course_id
             WHERE r.student_id = :student_id
             ORDER BY r.created_at DESC, r.id DESC'
        );
        $stmt->execute([':student_id' => $studentId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map([$this, 'formatReceipt'], $rows);
    }

    /**
     * Admin/ops listing of receipts filtered by optional status.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForAdmin(?string $status = null, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $params = [];
        $where = '';
        if ($status !== null && $status !== '' && $status !== 'all') {
            if (!in_array($status, self::VALID_STATUSES, true)) {
                throw new ApiException('وضعیت رسید نامعتبر است', 422, 'VALIDATION_ERROR');
            }
            $where = 'WHERE r.status = :status';
            $params[':status'] = $status;
        }

        $sql = "SELECT r.id, r.student_id, r.term_id, r.amount, r.paid_on, r.tracking_code,
                       r.file_path, r.note, r.status, r.reviewed_by_user_id, r.reviewed_at,
                       r.rejection_reason, r.approved_payment_id, r.created_at, r.updated_at,
                       t.term_number, t.start_date, t.end_date, t.amount AS term_amount,
                       st.name AS student_name, st.phone AS student_phone,
                       c.name AS course_name
                FROM tuition_payment_receipts r
                INNER JOIN tuition_terms t ON t.id = r.term_id
                INNER JOIN subscriptions s ON s.id = t.subscription_id
                INNER JOIN students st ON st.id = r.student_id
                LEFT JOIN courses c ON c.id = s.course_id
                {$where}
                ORDER BY (r.status = 'pending') DESC, r.created_at DESC, r.id DESC
                LIMIT {$limit}";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map([$this, 'formatReceipt'], $rows);
    }

    /**
     * Upload a new card-to-card receipt owned by the authenticated student.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function submitReceipt(
        int $studentId,
        int $termId,
        array $body,
        array|UploadedFileInterface $uploadedFile
    ): array {
        $amountRaw = $body['amount'] ?? null;
        if (is_string($amountRaw)) {
            $amountRaw = strtr(trim($amountRaw), [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                ',' => '', '٬' => '', ' ' => '',
            ]);
        }
        if ($amountRaw === null || $amountRaw === '' || !ctype_digit((string) $amountRaw) || (int) $amountRaw <= 0) {
            throw new ApiException('مبلغ پرداخت باید عدد صحیح مثبت (تومان) باشد', 422, 'VALIDATION_ERROR');
        }
        $amount = (int) $amountRaw;

        $paidOn = isset($body['paid_on']) && is_string($body['paid_on']) ? trim($body['paid_on']) : '';
        if (!IranDay::isValidDate($paidOn)) {
            throw new ApiException('تاریخ پرداخت باید با فرمت YYYY-MM-DD معتبر باشد', 422, 'VALIDATION_ERROR');
        }

        $trackingCode = null;
        if (isset($body['tracking_code']) && is_string($body['tracking_code']) && trim($body['tracking_code']) !== '') {
            $trackingCode = trim($body['tracking_code']);
            if (mb_strlen($trackingCode) > 100) {
                throw new ApiException('کد پیگیری نمی‌تواند بیش از ۱۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
        }

        $note = null;
        if (isset($body['note']) && is_string($body['note']) && trim($body['note']) !== '') {
            $note = trim($body['note']);
            if (mb_strlen($note) > 500) {
                throw new ApiException('توضیحات نمی‌تواند بیش از ۵۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
        }

        // Verify term exists and belongs to the student.
        $termStmt = $this->db->prepare(
            'SELECT t.id, t.status, t.amount, s.student_id,
                    COALESCE((SELECT SUM(p.amount) FROM tuition_payments p WHERE p.term_id = t.id), 0) AS paid_total
             FROM tuition_terms t
             INNER JOIN subscriptions s ON s.id = t.subscription_id
             WHERE t.id = :term_id
             LIMIT 1'
        );
        $termStmt->execute([':term_id' => $termId]);
        $term = $termStmt->fetch(PDO::FETCH_ASSOC);

        if (!$term || (int) $term['student_id'] !== $studentId) {
            throw new ApiException('ترم شهریه مورد نظر یافت نشد', 404, 'TERM_NOT_FOUND');
        }
        if ((string) $term['status'] === 'cancelled') {
            throw new ApiException('ثبت رسید برای ترم لغوشده مجاز نیست', 422, 'TERM_CANCELLED');
        }

        $remaining = (int) $term['amount'] - (int) $term['paid_total'];
        if ($remaining <= 0) {
            throw new ApiException('این ترم قبلاً تسویه شده است', 422, 'TERM_ALREADY_PAID');
        }
        if ($amount > $remaining) {
            throw new ApiException('مبلغ رسید نباید بیشتر از مانده قابل پرداخت این ترم باشد', 422, 'OVERPAYMENT');
        }

        // Enforce receipt-specific extension allowlist before delegating to Storage.
        $filename = $uploadedFile instanceof UploadedFileInterface
            ? ($uploadedFile->getClientFilename() ?? '')
            : (string) ($uploadedFile['name'] ?? '');
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_RECEIPT_EXTS, true)) {
            throw new ApiException('فقط تصویر (JPG, PNG, WebP) یا PDF مجاز است', 422, 'UPLOAD_ERROR');
        }

        $storedPath = Storage::upload($uploadedFile, 'tuition_receipts', $studentId);

        $insert = $this->db->prepare(
            'INSERT INTO tuition_payment_receipts
                (student_id, term_id, amount, paid_on, tracking_code, file_path, note, status)
             VALUES
                (:student_id, :term_id, :amount, :paid_on, :tracking_code, :file_path, :note, \'pending\')'
        );
        $insert->execute([
            ':student_id'    => $studentId,
            ':term_id'       => $termId,
            ':amount'        => $amount,
            ':paid_on'       => $paidOn,
            ':tracking_code' => $trackingCode,
            ':file_path'     => $storedPath,
            ':note'          => $note,
        ]);

        $id = (int) $this->db->lastInsertId();
        return $this->getReceiptById($id);
    }

    /**
     * Admin approves a pending receipt and records an immutable card_transfer payment.
     *
     * @param array{id: int, role: string, ip_address: ?string} $actor
     * @return array<string, mixed>
     */
    public function approveReceipt(int $receiptId, array $actor): array
    {
        $receipt = $this->findRawReceipt($receiptId);
        if (!$receipt) {
            throw new ApiException('رسید مورد نظر یافت نشد', 404, 'RECEIPT_NOT_FOUND');
        }
        if ((string) $receipt['status'] === 'rejected') {
            throw new ApiException('این رسید قبلاً رد شده است و قابل تایید نیست', 409, 'RECEIPT_ALREADY_REJECTED');
        }
        if ((string) $receipt['status'] === 'approved' && !empty($receipt['approved_payment_id'])) {
            return $this->getReceiptById($receiptId);
        }

        // Deterministic UUID guarantees idempotency across retries / double-clicks.
        $clientUuid = sprintf('receipt-%d', $receiptId);
        $result = $this->tuitionService->recordPayment(
            (int) $receipt['term_id'],
            [
                'amount'      => (int) $receipt['amount'],
                'paid_on'     => (string) $receipt['paid_on'],
                'method'      => 'card_transfer',
                'client_uuid' => $clientUuid,
                'reference'   => $receipt['tracking_code'] !== null ? (string) $receipt['tracking_code'] : null,
                'note'        => $receipt['note'] !== null
                    ? ('تایید رسید #' . $receiptId . ' — ' . (string) $receipt['note'])
                    : ('تایید رسید کارت‌به‌کارت #' . $receiptId),
            ],
            $actor
        );

        $paymentId = (int) ($result['payment']['id'] ?? 0);

        $update = $this->db->prepare(
            "UPDATE tuition_payment_receipts
             SET status = 'approved',
                 reviewed_by_user_id = :reviewer_id,
                 reviewed_at = NOW(),
                 approved_payment_id = :payment_id,
                 rejection_reason = NULL
             WHERE id = :id"
        );
        $update->execute([
            ':reviewer_id' => $actor['id'],
            ':payment_id'  => $paymentId > 0 ? $paymentId : null,
            ':id'          => $receiptId,
        ]);

        return [
            'receipt' => $this->getReceiptById($receiptId),
            'payment' => $result['payment'],
        ];
    }

    /**
     * Admin rejects a pending receipt with a reason.
     *
     * @param array{id: int, role: string, ip_address: ?string} $actor
     * @return array<string, mixed>
     */
    public function rejectReceipt(int $receiptId, string $reason, array $actor): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ApiException('ذکر دلیل رد رسید (حداکثر ۵۰۰ کاراکتر) الزامی است', 422, 'VALIDATION_ERROR');
        }

        $receipt = $this->findRawReceipt($receiptId);
        if (!$receipt) {
            throw new ApiException('رسید مورد نظر یافت نشد', 404, 'RECEIPT_NOT_FOUND');
        }
        if ((string) $receipt['status'] !== 'pending') {
            throw new ApiException('فقط رسیدهای در انتظار بررسی قابل رد کردن هستند', 409, 'RECEIPT_NOT_PENDING');
        }

        $update = $this->db->prepare(
            "UPDATE tuition_payment_receipts
             SET status = 'rejected',
                 reviewed_by_user_id = :reviewer_id,
                 reviewed_at = NOW(),
                 rejection_reason = :reason
             WHERE id = :id AND status = 'pending'"
        );
        $update->execute([
            ':reviewer_id' => $actor['id'],
            ':reason'      => $reason,
            ':id'          => $receiptId,
        ]);

        if ($update->rowCount() === 0) {
            throw new ApiException('وضعیت رسید همزمان تغییر کرده است', 409, 'RECEIPT_NOT_PENDING');
        }

        return $this->getReceiptById($receiptId);
    }

    /**
     * Resolve absolute path to receipt file safely (with ownership check when studentId provided).
     *
     * @return array{path: string, mime: string, filename: string}
     */
    public function resolveReceiptFile(int $receiptId, ?int $studentId = null): array
    {
        $receipt = $this->findRawReceipt($receiptId);
        if (!$receipt) {
            throw new ApiException('رسید مورد نظر یافت نشد', 404, 'RECEIPT_NOT_FOUND');
        }
        if ($studentId !== null && (int) $receipt['student_id'] !== $studentId) {
            throw new ApiException('دسترسی غیرمجاز', 403, 'FORBIDDEN');
        }

        $basePath = realpath($_ENV['UPLOADS_PATH'] ?? (__DIR__ . '/../../../uploads'));
        if ($basePath === false) {
            throw new ApiException('مسیر فایل در دسترس نیست', 500, 'FILE_ERROR');
        }

        $rel = ltrim(str_replace('\\', '/', (string) $receipt['file_path']), '/');
        $fullPath = realpath($basePath . DIRECTORY_SEPARATOR . $rel);
        if ($fullPath === false || !str_starts_with($fullPath, $basePath . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
            throw new ApiException('فایل رسید یافت نشد', 404, 'FILE_NOT_FOUND');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) ($finfo->file($fullPath) ?: 'application/octet-stream');

        return [
            'path'     => $fullPath,
            'mime'     => $mime,
            'filename' => basename($fullPath),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRawReceipt(int $receiptId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM tuition_payment_receipts WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $receiptId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getReceiptById(int $receiptId): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.student_id, r.term_id, r.amount, r.paid_on, r.tracking_code,
                    r.file_path, r.note, r.status, r.reviewed_by_user_id, r.reviewed_at,
                    r.rejection_reason, r.approved_payment_id, r.created_at, r.updated_at,
                    t.term_number, t.start_date, t.end_date, c.name AS course_name
             FROM tuition_payment_receipts r
             INNER JOIN tuition_terms t ON t.id = r.term_id
             INNER JOIN subscriptions s ON s.id = t.subscription_id
             LEFT JOIN courses c ON c.id = s.course_id
             WHERE r.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $receiptId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ApiException('رسید مورد نظر یافت نشد', 404, 'RECEIPT_NOT_FOUND');
        }
        return $this->formatReceipt($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatReceipt(array $row): array
    {
        $item = [
            'id'                  => (int) $row['id'],
            'student_id'          => (int) $row['student_id'],
            'term_id'             => (int) $row['term_id'],
            'term_number'         => isset($row['term_number']) ? (int) $row['term_number'] : null,
            'course_name'         => $row['course_name'] ?? null,
            'start_date'          => $row['start_date'] ?? null,
            'end_date'            => $row['end_date'] ?? null,
            'amount'              => (int) $row['amount'],
            'paid_on'             => (string) $row['paid_on'],
            'tracking_code'       => $row['tracking_code'] !== null ? (string) $row['tracking_code'] : null,
            'note'                => $row['note'] !== null ? (string) $row['note'] : null,
            'status'              => (string) $row['status'],
            'reviewed_by_user_id' => $row['reviewed_by_user_id'] !== null ? (int) $row['reviewed_by_user_id'] : null,
            'reviewed_at'         => $row['reviewed_at'] ?? null,
            'rejection_reason'    => $row['rejection_reason'] !== null ? (string) $row['rejection_reason'] : null,
            'approved_payment_id' => $row['approved_payment_id'] !== null ? (int) $row['approved_payment_id'] : null,
            'created_at'          => (string) ($row['created_at'] ?? ''),
        ];
        if (array_key_exists('student_name', $row)) {
            $item['student_name'] = (string) ($row['student_name'] ?? '');
        }
        if (array_key_exists('student_phone', $row)) {
            $item['student_phone'] = $row['student_phone'] !== null ? (string) $row['student_phone'] : null;
        }
        if (array_key_exists('term_amount', $row)) {
            $item['term_amount'] = (int) $row['term_amount'];
        }
        return $item;
    }
}
