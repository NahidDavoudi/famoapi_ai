<?php

declare(strict_types=1);

namespace Tests\Modules\Lernito;

use App\Core\Database;
use App\Modules\Lernito\LernitoController;
use App\Modules\Lernito\LernitoRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class LernitoEffectiveCountTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->db->exec('CREATE TABLE lernito_shelves (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            lernito_id TEXT NOT NULL UNIQUE,
            account TEXT NOT NULL,
            name TEXT NOT NULL,
            color TEXT NULL,
            record_count INTEGER NOT NULL DEFAULT 0,
            records_hash TEXT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            lernito_created_at TEXT NULL,
            lernito_modified_at TEXT NULL,
            last_synced_at TEXT NULL
        )');

        $this->db->exec('CREATE TABLE lernito_shelf_content (
            shelf_id INTEGER PRIMARY KEY,
            records_hash TEXT NULL,
            questions_ready_at TEXT NULL,
            answers_synced_at TEXT NULL,
            question_count INTEGER NOT NULL DEFAULT 0,
            answer_key_count INTEGER NOT NULL DEFAULT 0,
            missing_question_count INTEGER NOT NULL DEFAULT 0,
            effective_question_count INTEGER NULL,
            last_error TEXT NULL
        )');

        $hash = str_repeat('a', 64);
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, records_hash, is_active) VALUES (1, 'abcd1234abcd1234abcd1234', 'motevasete1', 'Test Shelf', 10, '{$hash}', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, records_hash, question_count, answer_key_count, effective_question_count) VALUES (1, '{$hash}', 10, 10, 10)");

        // Initialize request factory and app from parent TestCase pattern
        $this->requestFactory = new ServerRequestFactory();
        $this->app = $GLOBALS['TEST_APP'];
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    private function makeController(): LernitoController
    {
        return new LernitoController();
    }

    private function makeAdminToken(): string
    {
        // Use the test app's JWT secret to create a valid admin token
        $payload = [
            'sub' => 1,
            'role' => 'admin',
            'two_fa_verified' => true,
            'exp' => time() + 3600,
        ];
        $secret = $_ENV['JWT_SECRET'] ?? 'test_secret_for_testing_only';
        $header = json_encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $encodedHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
        $encodedPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(json_encode($payload)));
        $signature = hash_hmac('sha256', $encodedHeader . '.' . $encodedPayload, $secret, true);
        $encodedSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
        return $encodedHeader . '.' . $encodedPayload . '.' . $encodedSignature;
    }

    private function makeRequest(array $body, ?string $authToken = null): \Psr\Http\Message\ServerRequestInterface
    {
        $request = $this->requestFactory->createServerRequest('POST', '/api/v1/admin/lernito/shelves/effective-count')
            ->withParsedBody($body);
        if ($authToken) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $authToken);
        }
        return $request;
    }

    public function testRejectsMissingAuth(): void
    {
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ]);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(401, $result->getStatusCode());
        $this->assertSame('UNAUTHORIZED', $data['error']['code']);
    }

    public function testRejectsInvalidAccount(): void
    {
        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'invalid account!',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
    }

    public function testRejectsInvalidLernitoShelfId(): void
    {
        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'not-24-hex',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
    }

    public function testRejectsInvalidRecordsHash(): void
    {
        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => 'not-64-hex',
            'effective_question_count' => 45,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
    }

    public function testRejectsNegativeCount(): void
    {
        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => -1,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
    }

    public function testRejectsNonExistentShelf(): void
    {
        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'ffffffffffffffffffffffff',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(404, $result->getStatusCode());
        $this->assertSame('NOT_FOUND', $data['error']['code']);
    }

    public function testRejectsHashMismatch(): void
    {
        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('b', 64), // Different from shelf's records_hash
            'effective_question_count' => 45,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(409, $result->getStatusCode());
        $this->assertSame('HASH_MISMATCH', $data['error']['code']);

        // Verify content was NOT updated
        $stmt = $this->db->prepare('SELECT effective_question_count FROM lernito_shelf_content WHERE shelf_id = 1');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(10, (int) $row['effective_question_count'], 'Count should remain unchanged on hash mismatch');
    }

    public function testAcceptsValidRequestAndUpdatesCount(): void
    {
        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64), // Matches shelf's records_hash
            'effective_question_count' => 45,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(200, $result->getStatusCode());
        $this->assertTrue($data['ok']);
        $this->assertSame(1, $data['shelf_id']);
        $this->assertSame(45, $data['effective_question_count']);

        // Verify content was updated
        $stmt = $this->db->prepare('SELECT effective_question_count FROM lernito_shelf_content WHERE shelf_id = 1');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(45, (int) $row['effective_question_count']);
    }

    public function testRejectsWrongAccount(): void
    {
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, records_hash, is_active) VALUES (2, 'efgh5678efgh5678efgh5678', 'motevasete2', 'Other Account Shelf', 5, '" . str_repeat('c', 64) . "', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, records_hash, question_count, answer_key_count, effective_question_count) VALUES (2, '" . str_repeat('c', 64) . "', 5, 5, 5)");

        $controller = $this->makeController();
        $token = $this->makeAdminToken();
        // Try to update shelf 2 with motevasete1 account
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'efgh5678efgh5678efgh5678',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('c', 64),
            'effective_question_count' => 99,
        ], $token);
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(404, $result->getStatusCode());
        $this->assertSame('NOT_FOUND', $data['error']['code']);
    }
}