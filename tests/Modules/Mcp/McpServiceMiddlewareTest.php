<?php

declare(strict_types=1);

namespace Tests\Modules\Mcp;

use App\Modules\Mcp\McpServiceMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class McpServiceMiddlewareTest extends TestCase
{
    private ?string $origKey;
    private ?string $origAllow;

    protected function setUp(): void
    {
        $this->origKey = $_ENV['MCP_SERVICE_KEY'] ?? null;
        $this->origAllow = $_ENV['MCP_IP_ALLOWLIST'] ?? null;
        $_ENV['MCP_SERVICE_KEY'] = str_repeat('a', 40);
        unset($_ENV['MCP_IP_ALLOWLIST']);
    }

    protected function tearDown(): void
    {
        if ($this->origKey === null) {
            unset($_ENV['MCP_SERVICE_KEY']);
        } else {
            $_ENV['MCP_SERVICE_KEY'] = $this->origKey;
        }
        if ($this->origAllow === null) {
            unset($_ENV['MCP_IP_ALLOWLIST']);
        } else {
            $_ENV['MCP_IP_ALLOWLIST'] = $this->origAllow;
        }
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $r = new Response(200);
                $r->getBody()->write('{"success":true}');
                return $r;
            }
        };
    }

    public function testRejectsMutatingMethodsWith405(): void
    {
        $mw = new McpServiceMiddleware();
        $req = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/mcp/overview')
            ->withHeader('X-Mcp-Key', $_ENV['MCP_SERVICE_KEY']);

        $res = $mw->process($req, $this->handler());
        $this->assertSame(405, $res->getStatusCode());
    }

    public function testReturns500WhenKeyNotConfigured(): void
    {
        unset($_ENV['MCP_SERVICE_KEY']);
        $mw = new McpServiceMiddleware();
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/mcp/health');

        $res = $mw->process($req, $this->handler());
        $this->assertSame(500, $res->getStatusCode());
    }

    public function testRejectsMissingOrWrongKeyWith401(): void
    {
        $mw = new McpServiceMiddleware();
        $req = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/mcp/health')
            ->withHeader('X-Mcp-Key', 'wrong-key');

        $res = $mw->process($req, $this->handler());
        $this->assertSame(401, $res->getStatusCode());
    }

    public function testEnforcesIpAllowlist(): void
    {
        $_ENV['MCP_IP_ALLOWLIST'] = '10.0.0.5, 172.18.0.10';
        $mw = new McpServiceMiddleware();

        $blocked = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/mcp/health', ['REMOTE_ADDR' => '192.0.2.99'])
            ->withHeader('X-Mcp-Key', $_ENV['MCP_SERVICE_KEY']);
        $this->assertSame(403, $mw->process($blocked, $this->handler())->getStatusCode());

        $allowed = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/mcp/health', ['REMOTE_ADDR' => '172.18.0.10'])
            ->withHeader('X-Mcp-Key', $_ENV['MCP_SERVICE_KEY']);
        $res = $mw->process($allowed, $this->handler());
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('no-store', $res->getHeaderLine('Cache-Control'));
    }
}
