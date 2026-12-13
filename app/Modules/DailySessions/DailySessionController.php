<?php

declare(strict_types=1);

namespace App\Modules\DailySessions;

use App\Core\ApiException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class DailySessionController
{
    public function __construct(private DailySessionService $service)
    {
    }

    public function openOrGet(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        $sessionDate = isset($body['session_date']) && is_string($body['session_date']) ? $body['session_date'] : null;
        $templateId = isset($body['template_id']) && is_numeric($body['template_id']) ? (int) $body['template_id'] : null;

        try {
            $result = $this->service->openOrGet($user, $sessionDate, $templateId);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['session']);
    }

    public function board(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();
        $since = isset($query['since']) && is_string($query['since']) ? $query['since'] : null;

        try {
            $result = $this->service->board((int) $args['id'], $since);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, $result);
    }

    public function addStudent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        $studentId = (int) ($body['student_id'] ?? 0);

        try {
            $result = $this->service->addStudent((int) $args['id'], $studentId, $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['entry']);
    }

    public function removeStudent(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $this->service->removeStudent((int) $args['id'], (int) $args['student_id'], $user);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, null);
    }

    public function addClassroom(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $result = $this->service->addClassroom((int) $args['id'], $body);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, $result['created'] ? 201 : 200, true, $result['entry']);
    }

    public function removeClassroom(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();
        $field = isset($query['field']) && is_string($query['field']) ? $query['field'] : null;

        try {
            $this->service->removeClassroom((int) $args['id'], (int) $args['classroom_id'], $field);
        } catch (ApiException $e) {
            return $this->error($response, $e);
        }

        return $this->json($response, 200, true, null);
    }

    public function close(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');

        try {
            $result = $this->service->close((int) $args['id'], $user);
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
