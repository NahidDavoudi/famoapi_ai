<?php

namespace App\Modules\Subscription;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use App\Core\StudentScope;
use App\Core\Validator;
use OpenApi\Attributes as OA;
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
    #[OA\Get(
        path: '/api/v1/subscriptions',
        tags: ['Subscriptions'],
        summary: 'List subscriptions',
        description: 'Staff/admin can list all subscriptions with filters; students see only their own.',
        operationId: 'subscriptionsList',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PageParam'),
            new OA\Parameter(ref: '#/components/parameters/PerPageParam'),
            new OA\Parameter(name: 'student_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'course_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['pending', 'active', 'expired', 'cancelled', 'canceled', 'rejected'])),
            new OA\Parameter(name: 'tuition_status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['unpaid', 'paid', 'pending', 'exempt', 'partial'])),
            new OA\Parameter(name: 'is_active', in: 'query', required: false, schema: new OA\Schema(type: 'integer', enum: [0, 1])),
            new OA\Parameter(name: 'search', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated list of subscriptions', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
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
    #[OA\Get(
        path: '/api/v1/subscriptions/me',
        tags: ['Subscriptions'],
        summary: 'List the authenticated student subscriptions',
        operationId: 'subscriptionsMySubscriptions',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'only_active', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Subscriptions of the current student', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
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
    #[OA\Get(
        path: '/api/v1/students/{id}/subscriptions',
        tags: ['Subscriptions'],
        summary: 'List a student subscriptions',
        description: 'Returns all subscriptions for a specific student (student self-scope enforced).',
        operationId: 'subscriptionsStudentSubscriptions',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'only_active', in: 'query', required: false, schema: new OA\Schema(type: 'boolean')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Subscriptions of the student', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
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
    #[OA\Get(
        path: '/api/v1/subscriptions/{id}',
        tags: ['Subscriptions'],
        summary: 'Get a single subscription',
        operationId: 'subscriptionsGet',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The subscription', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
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
    #[OA\Post(
        path: '/api/v1/courses/{id}/enroll',
        tags: ['Subscriptions'],
        summary: 'Enroll in a course',
        description: 'Student enrolls directly into a specific course (or staff enrolls a student). The course id comes from the path.',
        operationId: 'subscriptionsEnrollCourse',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'note', type: 'string', maxLength: 1000, nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'active', 'expired', 'cancelled', 'canceled', 'rejected'], nullable: true),
                    new OA\Property(property: 'is_active', type: 'integer', enum: [0, 1], nullable: true),
                    new OA\Property(property: 'tuition_status', type: 'string', enum: ['unpaid', 'paid', 'pending', 'exempt', 'partial'], nullable: true),
                    new OA\Property(property: 'tuition_due_date', type: 'string', nullable: true),
                    new OA\Property(property: 'last_payment_date', type: 'string', nullable: true),
                    new OA\Property(property: 'tuition_notes', type: 'string', maxLength: 1000, nullable: true),
                    new OA\Property(property: 'started_at', type: 'string', nullable: true),
                    new OA\Property(property: 'end_at', type: 'string', nullable: true),
                    new OA\Property(property: 'monthly_fee', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'fee_change_reason', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Enrollment created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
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
    #[OA\Post(
        path: '/api/v1/subscriptions',
        tags: ['Subscriptions'],
        summary: 'Create a subscription',
        description: 'Students can subscribe themselves (status = pending); staff/admin can create for any student. Only admin may set monthly_fee.',
        operationId: 'subscriptionsCreate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['course_id'],
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'course_id', type: 'integer'),
                    new OA\Property(property: 'note', type: 'string', maxLength: 1000, nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'active', 'expired', 'cancelled', 'canceled', 'rejected'], nullable: true),
                    new OA\Property(property: 'is_active', type: 'integer', enum: [0, 1], nullable: true),
                    new OA\Property(property: 'tuition_status', type: 'string', enum: ['unpaid', 'paid', 'pending', 'exempt', 'partial'], nullable: true),
                    new OA\Property(property: 'tuition_due_date', type: 'string', nullable: true),
                    new OA\Property(property: 'last_payment_date', type: 'string', nullable: true),
                    new OA\Property(property: 'tuition_notes', type: 'string', maxLength: 1000, nullable: true),
                    new OA\Property(property: 'started_at', type: 'string', nullable: true),
                    new OA\Property(property: 'end_at', type: 'string', nullable: true),
                    new OA\Property(property: 'monthly_fee', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'fee_change_reason', type: 'string', maxLength: 500, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 201, description: 'Subscription created', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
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
    #[OA\Put(
        path: '/api/v1/subscriptions/{id}',
        tags: ['Subscriptions'],
        summary: 'Update a subscription',
        description: 'Staff/admin update of subscription details. Changing monthly_fee is restricted to admin and requires fee_change_reason.',
        operationId: 'subscriptionsUpdate',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'student_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'course_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'active', 'expired', 'cancelled', 'canceled', 'rejected'], nullable: true),
                    new OA\Property(property: 'is_active', type: 'integer', enum: [0, 1], nullable: true),
                    new OA\Property(property: 'monthly_fee', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'fee_change_reason', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'tuition_status', type: 'string', enum: ['unpaid', 'paid', 'pending', 'exempt', 'partial'], nullable: true),
                    new OA\Property(property: 'tuition_due_date', type: 'string', nullable: true),
                    new OA\Property(property: 'last_payment_date', type: 'string', nullable: true),
                    new OA\Property(property: 'tuition_notes', type: 'string', maxLength: 1000, nullable: true),
                    new OA\Property(property: 'note', type: 'string', maxLength: 1000, nullable: true),
                    new OA\Property(property: 'started_at', type: 'string', nullable: true),
                    new OA\Property(property: 'end_at', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Subscription updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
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
    #[OA\Patch(
        path: '/api/v1/subscriptions/{id}/tuition',
        tags: ['Subscriptions'],
        summary: 'Update subscription tuition',
        description: 'Staff/admin update tuition notes and flat tuition fields (only when the subscription has no terms). Changing monthly_fee is restricted to admin and requires fee_change_reason.',
        operationId: 'subscriptionsUpdateTuition',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'tuition_status', type: 'string', enum: ['unpaid', 'paid', 'pending', 'exempt', 'partial'], nullable: true),
                    new OA\Property(property: 'monthly_fee', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'fee_change_reason', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'tuition_due_date', type: 'string', nullable: true),
                    new OA\Property(property: 'last_payment_date', type: 'string', nullable: true),
                    new OA\Property(property: 'tuition_notes', type: 'string', maxLength: 1000, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Tuition updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    #[OA\Put(
        path: '/api/v1/subscriptions/{id}/tuition',
        tags: ['Subscriptions'],
        summary: 'Update subscription tuition',
        description: 'Staff/admin update tuition notes and flat tuition fields (only when the subscription has no terms). Changing monthly_fee is restricted to admin and requires fee_change_reason.',
        operationId: 'subscriptionsUpdateTuitionPut',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'tuition_status', type: 'string', enum: ['unpaid', 'paid', 'pending', 'exempt', 'partial'], nullable: true),
                    new OA\Property(property: 'monthly_fee', type: 'integer', minimum: 0, nullable: true),
                    new OA\Property(property: 'fee_change_reason', type: 'string', maxLength: 500, nullable: true),
                    new OA\Property(property: 'tuition_due_date', type: 'string', nullable: true),
                    new OA\Property(property: 'last_payment_date', type: 'string', nullable: true),
                    new OA\Property(property: 'tuition_notes', type: 'string', maxLength: 1000, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Tuition updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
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
    #[OA\Patch(
        path: '/api/v1/subscriptions/{id}/status',
        tags: ['Subscriptions'],
        summary: 'Update subscription status',
        operationId: 'subscriptionsUpdateStatus',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['status'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'active', 'expired', 'cancelled', 'canceled', 'rejected']),
                    new OA\Property(property: 'note', type: 'string', maxLength: 1000, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Status updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
    #[OA\Put(
        path: '/api/v1/subscriptions/{id}/status',
        tags: ['Subscriptions'],
        summary: 'Update subscription status',
        operationId: 'subscriptionsUpdateStatusPut',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['status'],
                properties: [
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'active', 'expired', 'cancelled', 'canceled', 'rejected']),
                    new OA\Property(property: 'note', type: 'string', maxLength: 1000, nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Status updated', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ]
    )]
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
    #[OA\Delete(
        path: '/api/v1/subscriptions/{id}',
        tags: ['Subscriptions'],
        summary: 'Delete a subscription',
        operationId: 'subscriptionsDelete',
        security: [['bearerAuth' => []], ['cookieAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Subscription deleted', content: new OA\JsonContent(ref: '#/components/schemas/SuccessResponse')),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
        ]
    )]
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
