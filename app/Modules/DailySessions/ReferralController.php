<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ReferralController
{
    public function __construct(private ReferralService $service)
    {
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->create((int) $args['id'], $body, $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 201, true, $result);
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $result = $this->service->cancel((int) $args['id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    public function teacherReferrals(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $query = $request->getQueryParams();

        try {
            $result = $this->service->listForTeacher($user, $query);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    public function start(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $result = $this->service->start((int) $args['id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    public function end(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $result = $this->service->end((int) $args['id'], $user);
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
