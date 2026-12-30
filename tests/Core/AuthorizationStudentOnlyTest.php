<?php

declare(strict_types=1);

namespace Tests\Core;

use App\Core\Authorization;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class AuthorizationStudentOnlyTest extends TestCase
{
    public function testStudentOnlyRuleAllowsOnlyStudentRole(): void
    {
        $rule = Authorization::getRule('student_only');
        $this->assertNotNull($rule);
        $this->assertSame(['student'], $rule['roles']);
    }

    /**
     * @dataProvider forbiddenRolesProvider
     */
    public function testStudentOnlyMiddlewareRejectsNonStudentRoles(string $role): void
    {
        $middleware = new Authorization('student_only');
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/student/tuition/statement')
            ->withAttribute('user', (object) ['role' => $role, 'two_fa_verified' => true]);

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withStatus(200);
            }
        };

        $response = $middleware->process($request, $handler);
        $this->assertSame(403, $response->getStatusCode());
    }

    public function testStudentOnlyMiddlewareAllowsStudentRole(): void
    {
        $middleware = new Authorization('student_only');
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/student/tuition/statement')
            ->withAttribute('user', (object) ['role' => 'student', 'student_id' => 42]);

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withStatus(200);
            }
        };

        $response = $middleware->process($request, $handler);
        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function forbiddenRolesProvider(): array
    {
        return [
            'admin'            => ['admin'],
            'supporter'        => ['supporter'],
            'teacher'          => ['teacher'],
            'internal_manager' => ['internal_manager'],
        ];
    }
}
