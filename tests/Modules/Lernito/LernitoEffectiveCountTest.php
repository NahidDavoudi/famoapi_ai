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
    private ServerRequestFactory $requestFactory;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        Database::setConnection($this->db);

        $this->requestFactory = new ServerRequestFactory();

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

    private function makeRequest(array $body, ?string $serviceKey = null): \Psr\Http\Message\ServerRequestInterface
    {
        $request = $this->requestFactory->createServerRequest('POST', '/api/v1/admin/lernito/shelves/effective-count')
            ->withParsedBody($body);
        if ($serviceKey !== null) {
            $request = $request->withHeader('X-Internal-Service-Key', $serviceKey);
        }
        return $request;
    }

    public function testRejectsMissingServiceKey(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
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
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsWrongServiceKey(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], 'wrong-key');
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(401, $result->getStatusCode());
        $this->assertSame('UNAUTHORIZED', $data['error']['code']);
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsInvalidAccount(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'invalid account!',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], 'test-service-key-min-32-chars!!!');
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsInvalidLernitoShelfId(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'not-24-hex',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], 'test-service-key-min-32-chars!!!');
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsInvalidRecordsHash(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => 'not-64-hex',
            'effective_question_count' => 45,
        ], 'test-service-key-min-32-chars!!!');
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsNegativeCount(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => -1,
        ], 'test-service-key-min-32-chars!!!');
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(422, $result->getStatusCode());
        $this->assertSame('VALIDATION_ERROR', $data['error']['code']);
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsNonExistentShelf(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'ffffffffffffffffffffffff',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], 'test-service-key-min-32-chars!!!');
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(404, $result->getStatusCode());
        $this->assertSame('NOT_FOUND', $data['error']['code']);
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsHashMismatch(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('b', 64),
            'effective_question_count' => 45,
        ], 'test-service-key-min-32-chars!!!');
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
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testAcceptsValidRequestAndUpdatesCount(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $controller = $this->makeController();
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'abcd1234abcd1234abcd1234',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('a', 64),
            'effective_question_count' => 45,
        ], 'test-service-key-min-32-chars!!!');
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
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }

    public function testRejectsWrongAccount(): void
    {
        $_ENV['LERNITO_INTERNAL_SERVICE_KEY'] = 'test-service-key-min-32-chars!!!';
        $this->db->exec("INSERT INTO lernito_shelves (id, lernito_id, account, name, record_count, records_hash, is_active) VALUES (2, 'efgh5678efgh5678efgh5678', 'motevasete2', 'Other Account Shelf', 5, '" . str_repeat('c', 64) . "', 1)");
        $this->db->exec("INSERT INTO lernito_shelf_content (shelf_id, records_hash, question_count, answer_key_count, effective_question_count) VALUES (2, '" . str_repeat('c', 64) . "', 5, 5, 5)");

        $controller = $this->makeController();
        // Try to update shelf 2 with motevasete1 account
        $request = $this->makeRequest([
            'lernito_shelf_id' => 'efgh5678efgh5678efgh5678',
            'account' => 'motevasete1',
            'records_hash' => str_repeat('c', 64),
            'effective_question_count' => 99,
        ], 'test-service-key-min-32-chars!!!');
        $response = new Response();

        $result = $controller->storeEffectiveCount($request, $response);
        $data = json_decode((string) $result->getBody(), true);

        $this->assertSame(404, $result->getStatusCode());
        $this->assertSame('NOT_FOUND', $data['error']['code']);
        unset($_ENV['LERNITO_INTERNAL_SERVICE_KEY']);
    }
}