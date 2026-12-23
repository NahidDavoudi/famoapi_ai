<?php

declare(strict_types=1);

namespace Tests\Modules\Auth;

use App\Core\Authorization;
use App\Core\Database;
use App\Core\ImpersonationService;
use App\Core\RedisClient;
use App\Modules\Auth\AuthController;
use App\Modules\Auth\AuthMiddleware;
use App\Modules\Auth\AuthService;
use App\Modules\Instructors\Instructor;
use App\Modules\Supporters\Supporter;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

final class ImpersonationTest extends TestCase
{
    private PDO $db;
    private AuthController $controller;
    private AuthMiddleware $authMiddleware;
    private Authorization $requireAdmin;
    private string $tmpLog;
    private string $tmpState;
    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['JWT_SECRET', 'ADMIN_IMPERSONATION_USER_IDS', 'JWT_IMP_TTL', 'AUTH_REVOCATION_FAIL_MODE'] as $k) {
            $this->envBackup[$k] = $_ENV[$k] ?? null;
        }
        $_ENV['JWT_SECRET'] = 'test-secret-for-impersonation-unit-tests-123456';
        $_ENV['ADMIN_IMPERSONATION_USER_IDS'] = '1';
        $_ENV['JWT_IMP_TTL'] = '900';
        unset($_ENV['AUTH_REVOCATION_FAIL_MODE']);

        RedisClient::reset();
        RedisClient::useInMemoryDriver(true);
        $this->tmpLog = sys_get_temp_dir() . '/famo_imp_test_' . bin2hex(random_bytes(4)) . '.log';
        $this->tmpState = sys_get_temp_dir() . '/famo_imp_state_' . bin2hex(random_bytes(4)) . '.json';
        RedisClient::setLogPath($this->tmpLog);
        RedisClient::setDowntimeStatePath($this->tmpState);

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, phone TEXT NULL, password_hash TEXT NOT NULL, role TEXT NOT NULL, full_name TEXT NULL, linked_id INTEGER NULL, is_active INTEGER NOT NULL DEFAULT 1)');
        $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, phone TEXT NULL)');
        $this->db->exec('CREATE TABLE supporters (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, phone TEXT NULL, chat_id TEXT NULL, avatar TEXT NULL, description TEXT NULL)');
        $this->db->exec('CREATE TABLE reports_status (id INTEGER PRIMARY KEY AUTOINCREMENT, supporter_id INTEGER NOT NULL, status INTEGER NULL)');
        $this->db->exec('CREATE TABLE instructors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, phone TEXT NULL, title TEXT NULL, description TEXT NULL, image_url TEXT NULL, initial_letter TEXT NULL, display_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1)');

        // 1 = allowlisted admin, 2 = non-allowlisted admin
        $this->db->exec("INSERT INTO users (id, username, phone, password_hash, role, full_name, linked_id, is_active) VALUES (1, 'admin1', '09120000001', 'x', 'admin', 'مدیر مجاز', NULL, 1)");
        $this->db->exec("INSERT INTO users (id, username, phone, password_hash, role, full_name, linked_id, is_active) VALUES (2, 'admin2', '09120000002', 'x', 'admin', 'مدیر غیرمجاز', NULL, 1)");

        // Student (linked_id = 10 -> users.id = 3)
        $this->db->exec("INSERT INTO students (id, name, phone) VALUES (10, 'دانش‌آموز تست', '09120000003')");
        $this->db->exec("INSERT INTO users (id, username, phone, password_hash, role, full_name, linked_id, is_active) VALUES (3, '09120000003', '09120000003', 'x', 'student', 'دانش‌آموز تست', 10, 1)");

        // Supporter (linked_id = 20 -> users.id = 4)
        $this->db->exec("INSERT INTO supporters (id, name, phone) VALUES (20, 'پشتیبان تست', '09120000004')");
        $this->db->exec("INSERT INTO users (id, username, phone, password_hash, role, full_name, linked_id, is_active) VALUES (4, '09120000004', '09120000004', 'x', 'supporter', 'پشتیبان تست', 20, 1)");

        // Instructor (linked_id = 30 -> users.id = 5)
        $this->db->exec("INSERT INTO instructors (id, name, phone, initial_letter, display_order) VALUES (30, 'استاد تست', '09120000005', 'ا', 1)");
        $this->db->exec("INSERT INTO users (id, username, phone, password_hash, role, full_name, linked_id, is_active) VALUES (5, '09120000005', '09120000005', 'x', 'teacher', 'استاد تست', 30, 1)");

        $this->controller = new AuthController(new AuthService());
        $this->authMiddleware = new AuthMiddleware();
        $this->requireAdmin = new Authorization('admin');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $k => $v) {
            if ($v === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $v;
            }
        }
        RedisClient::reset();
        @unlink($this->tmpLog);
        @unlink($this->tmpState);
        parent::tearDown();
    }

    public function testFullImpersonationLifecycleStartExchangeReadOnlyAndExit(): void
    {
        $adminToken = \App\Core\Auth::encode([
            'id' => 1,
            'role' => 'admin',
            'two_fa_verified' => true,
        ]);

        // 1. Start impersonation as allowlisted admin -> student on dash
        $startRes = $this->runThroughMiddleware(
            $this->jsonRequest('POST', '/api/v1/auth/impersonation/start', [
                'target_id' => 3,
                'target_panel' => 'dash',
            ], ['Authorization' => 'Bearer ' . $adminToken]),
            fn (Request $req): Response => $this->requireAdmin->process(
                $req,
                $this->handler(fn (Request $inner): Response => $this->controller->impersonationStart($inner, new SlimResponse()))
            )
        );

        self::assertSame(200, $startRes->getStatusCode());
        $startPayload = json_decode((string) $startRes->getBody(), true);
        self::assertTrue($startPayload['success']);
        $code = (string) $startPayload['data']['code'];
        self::assertNotSame('', $code);
        self::assertSame('#/impersonation/exchange?code=' . $code, $startPayload['data']['fragment']);
        self::assertSame('https://dash.famoacademy.ir#/impersonation/exchange?code=' . $code, $startPayload['data']['exchange_url']);

        // 2. Exchange one-time code for impersonation JWT
        $exRes = $this->controller->impersonationExchange(
            $this->jsonRequest('POST', '/api/v1/auth/impersonation/exchange', ['code' => $code]),
            new SlimResponse()
        );
        self::assertSame(200, $exRes->getStatusCode());
        $exPayload = json_decode((string) $exRes->getBody(), true);
        $impToken = (string) $exPayload['data']['token'];
        self::assertTrue($exPayload['data']['impersonation']);
        self::assertSame(3, $exPayload['data']['target']['id']);
        self::assertSame('student', $exPayload['data']['target']['role']);

        // 2b. Reusing the same code must fail with 404 CODE_INVALID
        $replayRes = $this->controller->impersonationExchange(
            $this->jsonRequest('POST', '/api/v1/auth/impersonation/exchange', ['code' => $code]),
            new SlimResponse()
        );
        self::assertSame(404, $replayRes->getStatusCode());

        // 3. Impersonation JWT in cookie only is rejected (Bearer required)
        $cookieRes = $this->runThroughMiddleware(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/auth/me')
                ->withCookieParams(['famo_jwt' => $impToken]),
            fn (Request $req): Response => $this->controller->me($req, new SlimResponse())
        );
        self::assertSame(401, $cookieRes->getStatusCode());

        // 4. GET /api/v1/auth/me with Bearer succeeds with target identity + impersonation fields
        $meRes = $this->runThroughMiddleware(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/auth/me')
                ->withHeader('Authorization', 'Bearer ' . $impToken),
            fn (Request $req): Response => $this->controller->me($req, new SlimResponse())
        );
        self::assertSame(200, $meRes->getStatusCode());
        $mePayload = json_decode((string) $meRes->getBody(), true);
        self::assertSame(3, $mePayload['data']['id']);
        self::assertSame('student', $mePayload['data']['role']);
        self::assertSame(10, $mePayload['data']['student_id']);
        self::assertTrue($mePayload['data']['impersonation']);
        self::assertSame(1, $mePayload['data']['impersonation_admin_id']);

        // 5. Mutating requests and side-effect GETs are blocked with 403
        $postRes = $this->runThroughMiddleware(
            $this->jsonRequest('POST', '/api/v1/auth/change-password', ['current_password' => 'a', 'new_password' => 'b'], [
                'Authorization' => 'Bearer ' . $impToken,
            ]),
            fn (Request $req): Response => (new SlimResponse())->withStatus(200)
        );
        self::assertSame(403, $postRes->getStatusCode());

        $sideEffectGetRes = $this->runThroughMiddleware(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/admin/lernito/shelves/1')
                ->withHeader('Authorization', 'Bearer ' . $impToken),
            fn (Request $req): Response => (new SlimResponse())->withStatus(200)
        );
        self::assertSame(403, $sideEffectGetRes->getStatusCode());

        // 6. POST /api/v1/auth/impersonation/exit is exempt from read-only POST block and revokes token
        $exitRes = $this->runThroughMiddleware(
            $this->jsonRequest('POST', '/api/v1/auth/impersonation/exit', [], [
                'Authorization' => 'Bearer ' . $impToken,
            ]),
            fn (Request $req): Response => $this->controller->impersonationExit($req, new SlimResponse())
        );
        self::assertSame(200, $exitRes->getStatusCode());

        // 7. Revoked impersonation token is rejected on subsequent requests
        $afterExitRes = $this->runThroughMiddleware(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/auth/me')
                ->withHeader('Authorization', 'Bearer ' . $impToken),
            fn (Request $req): Response => $this->controller->me($req, new SlimResponse())
        );
        self::assertSame(401, $afterExitRes->getStatusCode());
    }

    public function testImpersonationSecurityGuardsFailClosedAndPanelAllowlists(): void
    {
        $unauthorizedAdminToken = \App\Core\Auth::encode([
            'id' => 2,
            'role' => 'admin',
            'two_fa_verified' => true,
        ]);

        // Non-allowlisted admin rejected
        $forbiddenRes = $this->runThroughMiddleware(
            $this->jsonRequest('POST', '/api/v1/auth/impersonation/start', [
                'target_id' => 3,
                'target_panel' => 'dash',
            ], ['Authorization' => 'Bearer ' . $unauthorizedAdminToken]),
            fn (Request $req): Response => $this->controller->impersonationStart($req, new SlimResponse())
        );
        self::assertSame(403, $forbiddenRes->getStatusCode());

        // Supporter can target manager panel
        self::assertContains('manager', ImpersonationService::getAllowedPanelsForRole('supporter'));
        self::assertContains('admin', ImpersonationService::getAllowedPanelsForRole('supporter'));

        // Student cannot target teacher panel
        $adminToken = \App\Core\Auth::encode(['id' => 1, 'role' => 'admin', 'two_fa_verified' => true]);
        $mismatchRes = $this->runThroughMiddleware(
            $this->jsonRequest('POST', '/api/v1/auth/impersonation/start', [
                'target_id' => 3,
                'target_panel' => 'teacher',
            ], ['Authorization' => 'Bearer ' . $adminToken]),
            fn (Request $req): Response => $this->controller->impersonationStart($req, new SlimResponse())
        );
        self::assertSame(422, $mismatchRes->getStatusCode());

        // Fail-closed revocation for impersonation token (even if target_role=student) when Redis is down
        $issued = ImpersonationService::issueToken(1, 3, 'student', 10, null, 'dash');
        RedisClient::simulateFailure(true, 'Redis connection lost');
        $downRes = $this->runThroughMiddleware(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/auth/me')
                ->withHeader('Authorization', 'Bearer ' . $issued['token']),
            fn (Request $req): Response => $this->controller->me($req, new SlimResponse())
        );
        self::assertSame(401, $downRes->getStatusCode());
    }

    public function testSupporterAndInstructorListsExposeLinkedUserIds(): void
    {
        $supporters = Supporter::findAll(1, 20);
        self::assertCount(1, $supporters);
        self::assertSame(4, (int) $supporters[0]['user_id']);
        self::assertSame('09120000004', $supporters[0]['username']);

        $instructors = Instructor::findAll(1, 20);
        self::assertCount(1, $instructors);
        self::assertSame(5, (int) $instructors[0]['user_id']);
        self::assertSame('09120000005', $instructors[0]['username']);
    }

    private function jsonRequest(string $method, string $path, array $body = [], array $headers = []): Request
    {
        $req = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== []) {
            $req = $req->withParsedBody($body);
        }
        foreach ($headers as $k => $v) {
            $req = $req->withHeader($k, $v);
        }
        return $req;
    }

    private function runThroughMiddleware(Request $request, callable $inner): Response
    {
        return $this->authMiddleware->process($request, $this->handler($inner));
    }

    private function handler(callable $fn): RequestHandlerInterface
    {
        return new class ($fn) implements RequestHandlerInterface {
            /** @var callable */
            private $fn;

            public function __construct(callable $fn)
            {
                $this->fn = $fn;
            }

            public function handle(Request $request): Response
            {
                return ($this->fn)($request);
            }
        };
    }
}
