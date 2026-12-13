<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use App\Core\ClientIp;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class CheckinController
{
    public function __construct(private CheckinService $service)
    {
    }

    public function getQr(Request $request, Response $response, array $args): Response
    {
        try {
            $result = $this->service->generateQr((int) $args['id']);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    public function checkinQr(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->checkinWithQr($user, $body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['checkin']);
    }

    public function manualCheckin(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->manualCheckin(
                (int) $args['id'],
                $body,
                $user,
                ClientIp::fromRequest($request)
            );
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 201, true, $result);
    }

    public function list(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        try {
            $result = $this->service->list($query);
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
