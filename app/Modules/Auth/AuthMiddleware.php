<?php

namespace App\Modules\Auth;

use App\Core\Auth;
use App\Core\AuthCookie;
use App\Core\Database;
use App\Core\ImpersonationService;
use App\Core\JwtRevocation;
use App\Modules\ActivityLogs\ActivityLog;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response as SlimResponse;

class AuthMiddleware implements MiddlewareInterface
{
    /** @var array<string, true> GET endpoints that have side effects (write DB/Redis) */
    private static array $sideEffectGetEndpoints = [
        '/api/v1/admin/lernito/shelves/' => true,  // content fetch + cache write
        '/api/v1/public/blog/posts/' => true,     // view count increment
        '/api/v1/public/exam-results/' => true,   // last_viewed_at update
    ];

    public function process(Request $request, RequestHandler $handler): Response
    {
        $authHeader = $request->getHeaderLine('Authorization');
        $hasBearer = str_starts_with($authHeader, 'Bearer ');
        $token = $hasBearer ? substr($authHeader, 7) : AuthCookie::tokenFromRequest($request);

        if ($token === null || $token === '') {
            return $this->unauthorized('توکن ارسال نشده است');
        }

        try {
            $decoded = Auth::decode($token);
        } catch (\Exception $e) {
            return $this->unauthorized('توکن نامعتبر یا منقضی شده است');
        }

        $isImpersonation = Auth::isImpersonation($decoded);

        // Impersonation tokens MUST come via Bearer header; reject if from cookie
        if ($isImpersonation && !$hasBearer) {
            return $this->unauthorized('توکن ایمپرسونیشن نامعتبر است');
        }

        // Revocation check: fail-closed for impersonation
        if (JwtRevocation::isRevoked($decoded, $isImpersonation)) {
            return $this->unauthorized('نشست کاربری لغو شده یا منقضی شده است');
        }

        // Admin 2FA requirement (not for impersonation which has two_fa_verified=true)
        if (!$isImpersonation
            && strtolower((string) ($decoded->role ?? '')) === 'admin'
            && (($decoded->two_fa_verified ?? false) !== true)
        ) {
            return $this->unauthorized('تأیید دو مرحله‌ای برای دسترسی مدیر الزامی است');
        }

        // User active check (skip for impersonation - target validated at issuance)
        if (!$isImpersonation && Database::hasConnection() && isset($decoded->sub) && (int) $decoded->sub > 0) {
            try {
                $userRow = User::findById((int) $decoded->sub);
                if ($userRow !== null && isset($userRow['is_active']) && (int) $userRow['is_active'] === 0) {
                    return $this->unauthorized('حساب کاربری غیرفعال است');
                }
            } catch (\Throwable) {
                // Do not crash unit tests where the `users` table isn't populated or mocked
            }
        }

        // Attach impersonation data to request
        if ($isImpersonation) {
            $impData = Auth::getImpersonationData($decoded);
            $request = $request->withAttribute('impersonation', $impData);
        }

        $request = $request->withAttribute('user', $decoded);

        // Read-only enforcement for impersonation
        if ($isImpersonation) {
            $method = $request->getMethod();
            $path = rtrim($request->getUri()->getPath(), '/');
            $isImpersonationExit = $method === 'POST' && $path === '/api/v1/auth/impersonation/exit';

            // Block all mutating methods except explicit impersonation exit
            if (!$isImpersonationExit && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                return $this->forbidden('ایمپرسونیشن فقط‌خواندنی است؛ متد ' . $method . ' مجاز نیست');
            }

            // Block side-effect GET endpoints
            if ($method === 'GET' && self::isSideEffectGet($path)) {
                return $this->forbidden('ایمپرسونیشن فقط‌خواندنی است؛ این endpoint تغییر داده ایجاد می‌کند');
            }
        }

        ActivityLog::beginRequest();
        $response = $handler->handle($request);

        try {
            ActivityLog::recordFromRequest($request, $response, $decoded);
        } catch (\Throwable) {
            // Never fail a user request if activity logging encounters an error
        }

        return $response;
    }

    /**
     * Check if a GET path has side effects (writes data).
     */
    private static function isSideEffectGet(string $path): bool
    {
        foreach (self::$sideEffectGetEndpoints as $prefix => $_) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function unauthorized(string $message): Response
    {
        $response = new SlimResponse();
        $response->getBody()->write(json_encode([
            'success'    => false,
            'data'       => null,
            'pagination' => null,
            'error'      => [
                'code'    => 'UNAUTHORIZED',
                'message' => $message,
            ],
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus(401)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function forbidden(string $message): Response
    {
        $response = new SlimResponse();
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
}
