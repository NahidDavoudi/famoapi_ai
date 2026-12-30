<?php

namespace App\Core;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as SlimResponse;

class Authorization implements MiddlewareInterface
{
    private const ROLE_RULES = [
        'admin' => [
            'roles'   => ['admin'],
            'message' => 'دسترسی محدود به مدیران',
        ],
        'supporter' => [
            'roles'   => ['admin', 'supporter'],
            'message' => 'دسترسی محدود به پشتیبانان',
        ],
        'attendance' => [
            'roles'   => ['admin', 'supporter', 'internal_manager'],
            'message' => 'دسترسی محدود به مدیر، پشتیبان و مدیر داخلي',
        ],
        'internal' => [
            'roles'   => ['admin', 'internal_manager'],
            'message' => 'دسترسی محدود به مدیر داخلی و ادمین',
        ],
        'teacher' => [
            'roles'   => ['admin', 'teacher'],
            'message' => 'دسترسی محدود به مدرسان و مدیران',
        ],
        'staff' => [
            'roles'   => ['admin', 'supporter', 'teacher'],
            'message' => 'دسترسی محدود به اساتید، پشتیبانان و مدیران',
        ],
        'student' => [
            'roles'   => ['admin', 'supporter', 'student'],
            'message' => 'دسترسی غیرمجاز',
        ],
        'student_only' => [
            'roles'   => ['student'],
            'message' => 'دسترسی محدود به حساب دانش‌آموز',
        ],
        'ops' => [
            'roles'   => ['admin', 'supporter', 'internal_manager'],
            'message' => 'دسترسی محدود به مدیر، پشتیبان و مدیر داخلی',
        ],
        'staff_ops' => [
            'roles'   => ['admin', 'supporter', 'teacher', 'internal_manager'],
            'message' => 'دسترسی محدود به کادر آموزشی و اجرایی',
        ],
        'exam_editor' => [
            'roles'   => ['admin', 'teacher', 'internal_manager', 'supporter'],
            'message' => 'دسترسی محدود به مدیر، مدرس، مدیر داخلی و پشتیبان',
        ],
        // Exam permissions are intentionally separate from the broad `ops`
        // group: supporters own the exam workflow, but must not inherit access
        // to unrelated operational or financial endpoints.
        'exam_read' => [
            'roles'   => ['admin', 'supporter', 'internal_manager', 'teacher', 'student'],
            'message' => 'دسترسی محدود به اطلاعات آزمون',
        ],
        'exam_ops' => [
            'roles'   => ['admin', 'supporter', 'internal_manager'],
            'message' => 'مدیریت آزمون برای این نقش مجاز نیست',
        ],
        'exam_delete' => [
            'roles'   => ['admin', 'internal_manager'],
            'message' => 'حذف گروهی قدیمی آزمون فقط برای مدیران مجاز است',
        ],
        'exam_result_delete' => [
            'roles'   => ['admin', 'supporter', 'internal_manager'],
            'message' => 'حذف نتیجه آزمون برای این نقش مجاز نیست',
        ],
        'exam_bin_restore' => [
            'roles'   => ['admin', 'supporter', 'internal_manager'],
            'message' => 'بازیابی آزمون برای این نقش مجاز نیست',
        ],
        'exam_bin_purge' => [
            'roles'   => ['admin'],
            'message' => 'پاک‌سازی دائمی Bin فقط برای ادمین مجاز است',
        ],
        'file_delete' => [
            'roles'   => ['admin', 'supporter', 'teacher', 'student'],
            'message' => 'حذف فایل برای این نقش مجاز نیست',
        ],
    ];

    private string $requiredRole;

    public function __construct(string $requiredRole)
    {
        $this->requiredRole = $requiredRole;
    }

    /**
     * @return array{roles: list<string>, message: string}|null
     */
    public static function getRule(string $rule): ?array
    {
        return self::ROLE_RULES[$rule] ?? null;
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $user = $request->getAttribute('user');

        if (!$user) {
            $response = new SlimResponse();
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'دسترسی غیرمجاز',
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response
                ->withStatus(403)
                ->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        $rule = self::ROLE_RULES[$this->requiredRole] ?? null;

        if ($rule === null || !in_array($user->role ?? '', $rule['roles'], true)) {
            $response = new SlimResponse();
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => $rule['message'] ?? 'دسترسی غیرمجاز',
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response
                ->withStatus(403)
                ->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        if (strtolower((string) ($user->role ?? '')) === 'admin' && (($user->two_fa_verified ?? false) !== true)) {
            $response = new SlimResponse();
            $response->getBody()->write(json_encode([
                'success' => false,
                'data' => null,
                'pagination' => null,
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'تأیید دو مرحله‌ای برای دسترسی مدیر الزامی است',
                ],
            ], JSON_UNESCAPED_UNICODE));
            return $response
                ->withStatus(403)
                ->withHeader('Content-Type', 'application/json; charset=utf-8');
        }

        return $handler->handle($request);
    }
}
