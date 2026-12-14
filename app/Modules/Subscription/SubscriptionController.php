<?php

namespace App\Modules\Subscription;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use App\Core\Validator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class SubscriptionController
{
    public function __construct(private SubscriptionService $service)
    {
    }

    /**
     * GET /api/v1/subscriptions
     * Staff/Admin can list all subscriptions with filters; students see only their own.
     */
    public function list(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $page = (int) ($params['page'] ?? 1);
        $perPage = (int) ($params['perPage'] ?? 20);

        $requestedStudentId = isset($params['student_id']) && $params['student_id'] !== ''
            ? (int) $params['student_id']
            : null;

        try {
            $scopedStudentId = StudentScope::studentId($request, $requestedStudentId, false);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        $filters = [
            'student_id'     => $scopedStudentId,
            'course_id'      => $params['course_id'] ?? null,
            'status'         => $params['status'] ?? null,
            'tuition_status' => $params['tuition_status'] ?? null,
            'is_active'      => isset($params['is_active']) && $params['is_active'] !== '' ? (int) $params['is_active'] : null,
            'search'         => $params['search'] ?? null,
        ];

        $result = $this->service->list($filters, $page, $perPage);

        return ResponseHelper::paginated($response, $result['items'], $result['pagination']);
    }

    /**
     * GET /api/v1/subscriptions/me
     * Returns subscriptions for the currently authenticated student.
     */
    public function mySubscriptions(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $onlyActive = isset($params['only_active']) && in_array((string) $params['only_active'], ['1', 'true'], true);

        try {
            $studentId = (int) StudentScope::studentId($request, null, true);
            $items = $this->service->listForStudent($studentId, $onlyActive);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, $items);
    }

    /**
     * GET /api/v1/students/{id}/subscriptions
     * Returns all subscriptions for a specific student (student self-scope enforced).
     */
    public function studentSubscriptions(Request $request, Response $response, array $args): Response
    {
        $params = $request->getQueryParams();
        $onlyActive = isset($params['only_active']) && in_array((string) $params['only_active'], ['1', 'true'], true);

        try {
            $studentId = (int) StudentScope::studentId($request, (int) $args['id'], true);
            $items = $this->service->listForStudent($studentId, $onlyActive);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, $items);
    }

    /**
     * GET /api/v1/subscriptions/{id}
     */
    public function get(Request $request, Response $response, array $args): Response
    {
        try {
            StudentScope::assertAllowedRole($request);
            $scopedStudentId = StudentScope::isStudent($request)
                ? (int) StudentScope::studentId($request, null, true)
                : null;

            $result = $this->service->get((int) $args['id'], $scopedStudentId);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, $result);
    }

    /**
     * POST /api/v1/courses/{id}/enroll
     * Student enrolls directly into a specific course (or staff enrolls a student).
     */
    public function enrollCourse(Request $request, Response $response, array $args): Response
    {
        $courseId = (int) $args['id'];
        $body = (array) ($request->getParsedBody() ?? []);
        $body['course_id'] = $courseId;

        $request = $request->withParsedBody($body);
        return $this->create($request, $response);
    }

    /**
     * POST /api/v1/subscriptions
     * Students can subscribe themselves (status = 'pending'); staff/admin can create for any student.
     * Only admin can set monthly_fee (required, explicit integer >= 0; supporter sending monthly_fee -> 403).
     */
    public function create(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $actor = $this->extractActor($request);
        if (!in_array($actor['role'], ['admin', 'supporter', 'student'], true)) {
            return $this->forbiddenResponse($response, 'دسترسی غیرمجاز');
        }
        $isStudent = $actor['role'] === 'student';
        $isAdmin = $actor['role'] === 'admin';

        if ($isAdmin && !$actor['two_fa_verified']) {
            return $this->forbiddenResponse($response, 'تأیید دو مرحله‌ای برای دسترسی مدیر الزامی است');
        }

        if (!$isStudent && !$isAdmin && array_key_exists('monthly_fee', $body)) {
            return $this->forbiddenResponse($response, 'فقط مدیر می‌تواند مبلغ شهریه ماهانه را تعیین یا تغییر دهد');
        }

        $requestedStudentId = isset($body['student_id']) && $body['student_id'] !== ''
            ? (int) $body['student_id']
            : null;

        try {
            $studentId = $isStudent
                ? (int) StudentScope::studentId($request, $requestedStudentId, true)
                : $requestedStudentId;
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        $validator = new Validator();
        $validator
            ->required('student_id', 'شناسه دانش‌آموز', $studentId)
            ->positiveInt('student_id', 'شناسه دانش‌آموز', $studentId)
            ->required('course_id', 'شناسه دوره', $body['course_id'] ?? null)
            ->positiveInt('course_id', 'شناسه دوره', $body['course_id'] ?? null)
            ->string('note', 'یادداشت', $body['note'] ?? null)
            ->maxLength('note', 'یادداشت', $body['note'] ?? null, 1000);

        if (!$isStudent && isset($body['status']) && $body['status'] !== '') {
            $validator
                ->string('status', 'وضعیت اشتراک', $body['status'])
                ->inArray('status', 'وضعیت اشتراک', $body['status'], SubscriptionService::VALID_STATUSES);
        }

        if (!$isStudent && isset($body['is_active']) && $body['is_active'] !== '') {
            $validator->inArray('is_active', 'وضعیت فعال بودن', (int) $body['is_active'], [0, 1]);
        }

        if (!$isStudent && isset($body['tuition_status']) && $body['tuition_status'] !== '') {
            $validator
                ->string('tuition_status', 'وضعیت شهریه', $body['tuition_status'])
                ->inArray('tuition_status', 'وضعیت شهریه', $body['tuition_status'], SubscriptionService::VALID_TUITION_STATUSES);
        }

        if ($isAdmin) {
            if (!array_key_exists('monthly_fee', $body) || $body['monthly_fee'] === null || $body['monthly_fee'] === '') {
                $validator->addError('مبلغ شهریه ماهانه (monthly_fee) برای ثبت اشتراک توسط مدیر الزامی است (عدد صحیح نامنفی؛ صفر برای معاف)');
            } elseif (!is_int($body['monthly_fee']) || $body['monthly_fee'] < 0) {
                $validator->addError('شهریه ماهانه باید عدد صحیح نامنفی (تومان) باشد');
            } elseif ($body['monthly_fee'] > SubscriptionService::MAX_LEGACY_INT_FEE) {
                $validator->addError('مبلغ شهریه ماهانه از سقف مجاز ستون monthly_fee فراتر است');
            }

            if (array_key_exists('fee_change_reason', $body) && $body['fee_change_reason'] !== null) {
                if (!is_string($body['fee_change_reason'])) {
                    $validator->addError('دلیل تغییر شهریه ماهانه باید رشته متنی باشد');
                } elseif (mb_strlen(trim($body['fee_change_reason'])) > 500) {
                    $validator->addError('دلیل تغییر شهریه ماهانه نمی‌تواند بیشتر از ۵۰۰ کاراکتر باشد');
                }
            }
        }

        if (!$validator->passes()) {
            return $this->validationErrorResponse($response, $validator->firstError());
        }

        try {
            $payload = [
                'student_id'        => (int) $studentId,
                'course_id'         => (int) $body['course_id'],
                'note'              => $body['note'] ?? null,
                'status'            => !$isStudent && !empty($body['status']) ? (string) $body['status'] : 'pending',
                'is_active'         => !$isStudent && isset($body['is_active']) && $body['is_active'] !== ''
                    ? (int) $body['is_active']
                    : null,
                'tuition_status'    => !$isStudent && isset($body['tuition_status']) && $body['tuition_status'] !== '' ? (string) $body['tuition_status'] : null,
                'tuition_due_date'  => !$isStudent && !empty($body['tuition_due_date']) ? (string) $body['tuition_due_date'] : null,
                'last_payment_date' => !$isStudent && !empty($body['last_payment_date']) ? (string) $body['last_payment_date'] : null,
                'tuition_notes'     => !$isStudent ? ($body['tuition_notes'] ?? null) : null,
                'started_at'        => !$isStudent ? ($body['started_at'] ?? null) : null,
                'end_at'            => !$isStudent ? ($body['end_at'] ?? null) : null,
            ];

            if ($isAdmin) {
                $payload['monthly_fee'] = $body['monthly_fee'];
                if (array_key_exists('fee_change_reason', $body)) {
                    $payload['fee_change_reason'] = $body['fee_change_reason'];
                }
            }

            $result = $this->service->create($payload, $actor);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, $result, null, 201);
    }

    /**
     * PUT /api/v1/subscriptions/{id}
     * Staff/Admin update of subscription details.
     * Changing monthly_fee is restricted to admin (supporter -> 403 FORBIDDEN) and requires fee_change_reason.
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $actor = $this->extractActor($request);
        $isAdmin = $actor['role'] === 'admin';

        if (!$isAdmin && array_key_exists('monthly_fee', $body)) {
            return $this->forbiddenResponse($response, 'فقط مدیر می‌تواند مبلغ شهریه ماهانه را تعیین یا تغییر دهد');
        }

        $validator = new Validator();
        $data = [];

        if (array_key_exists('student_id', $body) && $body['student_id'] !== null && $body['student_id'] !== '') {
            $validator->positiveInt('student_id', 'شناسه دانش‌آموز', $body['student_id']);
            $data['student_id'] = (int) $body['student_id'];
        }

        if (array_key_exists('course_id', $body) && $body['course_id'] !== null && $body['course_id'] !== '') {
            $validator->positiveInt('course_id', 'شناسه دوره', $body['course_id']);
            $data['course_id'] = (int) $body['course_id'];
        }

        if (array_key_exists('status', $body) && $body['status'] !== null && $body['status'] !== '') {
            $validator
                ->string('status', 'وضعیت اشتراک', $body['status'])
                ->inArray('status', 'وضعیت اشتراک', $body['status'], SubscriptionService::VALID_STATUSES);
            $data['status'] = (string) $body['status'];
        }

        if (array_key_exists('is_active', $body) && $body['is_active'] !== null && $body['is_active'] !== '') {
            $validator->inArray('is_active', 'وضعیت فعال بودن', (int) $body['is_active'], [0, 1]);
            $data['is_active'] = (int) $body['is_active'];
        }

        if (array_key_exists('monthly_fee', $body)) {
            if (!is_int($body['monthly_fee']) || $body['monthly_fee'] < 0) {
                $validator->addError('شهریه ماهانه باید عدد صحیح نامنفی (تومان) باشد');
            } elseif ($body['monthly_fee'] > SubscriptionService::MAX_LEGACY_INT_FEE) {
                $validator->addError('مبلغ شهریه ماهانه از سقف مجاز ستون monthly_fee فراتر است');
            } else {
                $data['monthly_fee'] = $body['monthly_fee'];
            }
        }

        if (array_key_exists('fee_change_reason', $body)) {
            if ($body['fee_change_reason'] !== null && !is_string($body['fee_change_reason'])) {
                $validator->addError('دلیل تغییر شهریه ماهانه باید رشته متنی باشد');
            } elseif (is_string($body['fee_change_reason']) && mb_strlen(trim($body['fee_change_reason'])) > 500) {
                $validator->addError('دلیل تغییر شهریه ماهانه نمی‌تواند بیشتر از ۵۰۰ کاراکتر باشد');
            }
            $data['fee_change_reason'] = $body['fee_change_reason'];
        }

        if (array_key_exists('tuition_status', $body)) {
            if ($body['tuition_status'] !== null && $body['tuition_status'] !== '') {
                $validator
                    ->string('tuition_status', 'وضعیت شهریه', $body['tuition_status'])
                    ->inArray('tuition_status', 'وضعیت شهریه', $body['tuition_status'], SubscriptionService::VALID_TUITION_STATUSES);
                $data['tuition_status'] = (string) $body['tuition_status'];
            } else {
                $data['tuition_status'] = $body['tuition_status'];
            }
        }

        if (array_key_exists('tuition_due_date', $body)) {
            $validator->string('tuition_due_date', 'تاریخ سررسید شهریه', $body['tuition_due_date']);
            $data['tuition_due_date'] = $body['tuition_due_date'];
        }

        if (array_key_exists('last_payment_date', $body)) {
            $validator->string('last_payment_date', 'تاریخ آخرین پرداخت', $body['last_payment_date']);
            $data['last_payment_date'] = $body['last_payment_date'];
        }

        if (array_key_exists('tuition_notes', $body)) {
            $validator
                ->string('tuition_notes', 'توضیحات شهریه', $body['tuition_notes'])
                ->maxLength('tuition_notes', 'توضیحات شهریه', $body['tuition_notes'], 1000);
            $data['tuition_notes'] = $body['tuition_notes'];
        }

        if (array_key_exists('note', $body)) {
            $validator
                ->string('note', 'یادداشت', $body['note'])
                ->maxLength('note', 'یادداشت', $body['note'], 1000);
            $data['note'] = $body['note'];
        }

        if (array_key_exists('started_at', $body)) {
            $validator->string('started_at', 'تاریخ شروع', $body['started_at']);
            $data['started_at'] = $body['started_at'];
        }

        if (array_key_exists('end_at', $body)) {
            $validator->string('end_at', 'تاریخ پایان', $body['end_at']);
            $data['end_at'] = $body['end_at'];
        }

        $updatableKeys = array_diff(array_keys($data), ['fee_change_reason']);
        if (empty($updatableKeys)) {
            $validator->addError('حداقل یک فیلد معتبر برای ویرایش اشتراک الزامی است');
        }

        if (!$validator->passes()) {
            return $this->validationErrorResponse($response, $validator->firstError());
        }

        try {
            $result = $this->service->update((int) $args['id'], $data, $actor);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, $result);
    }

    /**
     * PATCH|PUT /api/v1/subscriptions/{id}/tuition
     * Staff/Admin updates tuition notes (and flat tuition fields only when subscription has no terms).
     * Changing monthly_fee is restricted to admin (supporter -> 403 FORBIDDEN) and requires fee_change_reason.
     */
    public function updateTuition(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $actor = $this->extractActor($request);
        $isAdmin = $actor['role'] === 'admin';

        if (!$isAdmin && array_key_exists('monthly_fee', $body)) {
            return $this->forbiddenResponse($response, 'فقط مدیر می‌تواند مبلغ شهریه ماهانه را تعیین یا تغییر دهد');
        }

        $validator = new Validator();

        if (array_key_exists('tuition_status', $body) && $body['tuition_status'] !== null && $body['tuition_status'] !== '') {
            $validator
                ->string('tuition_status', 'وضعیت شهریه', $body['tuition_status'])
                ->inArray('tuition_status', 'وضعیت شهریه', $body['tuition_status'], SubscriptionService::VALID_TUITION_STATUSES);
        }

        if (array_key_exists('monthly_fee', $body)) {
            if (!is_int($body['monthly_fee']) || $body['monthly_fee'] < 0) {
                $validator->addError('شهریه ماهانه باید عدد صحیح نامنفی (تومان) باشد');
            } elseif ($body['monthly_fee'] > SubscriptionService::MAX_LEGACY_INT_FEE) {
                $validator->addError('مبلغ شهریه ماهانه از سقف مجاز ستون monthly_fee فراتر است');
            }
        }

        if (array_key_exists('fee_change_reason', $body)) {
            if ($body['fee_change_reason'] !== null && !is_string($body['fee_change_reason'])) {
                $validator->addError('دلیل تغییر شهریه ماهانه باید رشته متنی باشد');
            } elseif (is_string($body['fee_change_reason']) && mb_strlen(trim($body['fee_change_reason'])) > 500) {
                $validator->addError('دلیل تغییر شهریه ماهانه نمی‌تواند بیشتر از ۵۰۰ کاراکتر باشد');
            }
        }

        if (array_key_exists('tuition_due_date', $body) && $body['tuition_due_date'] !== null && $body['tuition_due_date'] !== '') {
            $validator->string('tuition_due_date', 'تاریخ سررسید شهریه', $body['tuition_due_date']);
        }

        if (array_key_exists('last_payment_date', $body) && $body['last_payment_date'] !== null && $body['last_payment_date'] !== '') {
            $validator->string('last_payment_date', 'تاریخ آخرین پرداخت', $body['last_payment_date']);
        }

        if (array_key_exists('tuition_notes', $body)) {
            $validator
                ->string('tuition_notes', 'توضیحات شهریه', $body['tuition_notes'])
                ->maxLength('tuition_notes', 'توضیحات شهریه', $body['tuition_notes'], 1000);
        }

        $tuitionFields = ['tuition_status', 'monthly_fee', 'tuition_due_date', 'last_payment_date', 'tuition_notes'];
        $hasUpdatableField = false;
        foreach ($tuitionFields as $field) {
            if (array_key_exists($field, $body)) {
                $hasUpdatableField = true;
                break;
            }
        }

        if (!$hasUpdatableField) {
            $validator->addError('حداقل یک فیلد مربوط به شهریه برای ویرایش الزامی است');
        }

        if (!$validator->passes()) {
            return $this->validationErrorResponse($response, $validator->firstError());
        }

        try {
            $result = $this->service->updateTuition((int) $args['id'], $body, $actor);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, $result);
    }

    /**
     * PATCH|PUT /api/v1/subscriptions/{id}/status
     */
    public function updateStatus(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);

        $validator = new Validator();
        $validator
            ->required('status', 'وضعیت اشتراک', $body['status'] ?? null)
            ->string('status', 'وضعیت اشتراک', $body['status'] ?? null)
            ->inArray('status', 'وضعیت اشتراک', $body['status'] ?? null, SubscriptionService::VALID_STATUSES)
            ->string('note', 'یادداشت', $body['note'] ?? null)
            ->maxLength('note', 'یادداشت', $body['note'] ?? null, 1000);

        if (!$validator->passes()) {
            return $this->validationErrorResponse($response, $validator->firstError());
        }

        try {
            $note = array_key_exists('note', $body) && $body['note'] !== null ? (string) $body['note'] : null;
            $result = $this->service->updateStatus((int) $args['id'], (string) $body['status'], $note);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, $result);
    }

    /**
     * DELETE /api/v1/subscriptions/{id}
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        try {
            StudentScope::assertAllowedRole($request, ['admin', 'supporter', 'student']);
            $scopedStudentId = StudentScope::isStudent($request)
                ? (int) StudentScope::studentId($request, null, true)
                : null;

            $this->service->delete((int) $args['id'], $scopedStudentId);
        } catch (ApiException $e) {
            return $this->errorResponse($response, $e);
        }

        return ResponseHelper::json($response, null);
    }

    /**
     * Extract authenticated actor metadata (id, role, 2FA flag, client IP) from PSR-7 request.
     *
     * @return array{id: int, role: string, two_fa_verified: bool, ip_address: ?string}
     */
    private function extractActor(Request $request): array
    {
        $user = $request->getAttribute('user');
        $userId = 0;
        if (is_object($user)) {
            if (isset($user->sub) && is_numeric($user->sub)) {
                $userId = (int) $user->sub;
            } elseif (isset($user->id) && is_numeric($user->id)) {
                $userId = (int) $user->id;
            }
        }

        $role = is_object($user) && isset($user->role) ? strtolower(trim((string) $user->role)) : '';
        $twoFaVerified = is_object($user) && (($user->two_fa_verified ?? false) === true);

        $serverParams = $request->getServerParams();
        $ip = isset($serverParams['REMOTE_ADDR']) && is_string($serverParams['REMOTE_ADDR'])
            ? substr($serverParams['REMOTE_ADDR'], 0, 45)
            : null;

        return [
            'id'              => $userId,
            'role'            => $role,
            'two_fa_verified' => $twoFaVerified,
            'ip_address'      => $ip,
        ];
    }

    private function forbiddenResponse(Response $response, string $message): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => 'FORBIDDEN',
                'message' => $message,
            ],
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus(403)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function validationErrorResponse(Response $response, ?string $message): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => 'VALIDATION_ERROR',
                'message' => $message ?? 'اطلاعات ارسالی نامعتبر است',
            ],
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus(422)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function errorResponse(Response $response, ApiException $e): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => $e->getErrorCode(),
                'message' => $e->getMessage(),
            ],
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus($e->getHttpStatus())
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
