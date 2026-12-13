<?php

declare(strict_types=1);

namespace App\Modules\InternalManagers;

use App\Core\ApiException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class InternalManagerController
{
    public function __construct(private InternalManagerService $service)
    {
    }

    public function list(Request $request, Response $response): Response
    {
        return $this->json($response, 200, true, $this->service->list());
    }

    public function create(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->create($body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 201, true, $result);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->update((int) $args['id'], $body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    public function resetPassword(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        $customPassword = isset($body['password']) && is_string($body['password']) ? $body['password'] : null;

        try {
            $result = $this->service->resetPassword((int) $args['id'], $customPassword);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    private function json(Response $response, int $status, bool $success, mixed $data, ?array $error = null): Response
    {
        $response->getBody()->write(json_encode([
            'success'    => $success,
            'data'       => $data,
            'pagination' => null,
            'error'      => $error,
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function error(Response $response, ApiException $e): Response
    {
        return $this->json($response, $e->getHttpStatus(), false, null, [
            'code'    => $e->getErrorCode(),
            'message' => $e->getMessage(),
        ]);
    }
}
