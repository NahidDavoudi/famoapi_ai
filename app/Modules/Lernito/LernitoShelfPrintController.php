<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\ApiException;
use App\Core\ResponseHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * Internal-manager + admin endpoints for centralized shelf PDF printing,
 * automatic student assignment/publishing, logo management, display-name aliasing,
 * and persistent PDF history.
 */
final class LernitoShelfPrintController
{
    private ?LernitoShelfPrintService $service;
    private ?LernitoGeneratedPdfRepository $generatedRepo;
    private ?LernitoNodePrintClient $nodeClient;

    public function __construct(
        ?LernitoShelfPrintService $service = null,
        ?LernitoGeneratedPdfRepository $generatedRepo = null,
        ?LernitoNodePrintClient $nodeClient = null
    ) {
        $this->service = $service;
        $this->generatedRepo = $generatedRepo;
        $this->nodeClient = $nodeClient;
    }

    public function accounts(Request $request, Response $response): Response
    {
        $accounts = $this->service()->listAccounts();
        return ResponseHelper::json($response, [
            'accounts'        => $accounts,
            'default_account' => $accounts[0]['id'] ?? null,
        ]);
    }

    public function updateDisplayName(Request $request, Response $response, array $args): Response
    {
        $shelfId = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $displayName = array_key_exists('display_name', $body) && is_string($body['display_name'])
            ? $body['display_name']
            : null;
        try {
            $data = $this->service()->updateDisplayName($shelfId, $displayName);
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function assignStudents(Request $request, Response $response, array $args): Response
    {
        $shelfId = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $studentIds = is_array($body['student_ids'] ?? null) ? $body['student_ids'] : [];
        $displayName = array_key_exists('display_name', $body) && is_string($body['display_name'])
            ? $body['display_name']
            : null;
        $examDate = isset($body['exam_date']) && is_string($body['exam_date'])
            ? $body['exam_date']
            : null;
        $user = $request->getAttribute('user');
        $actorUserId = is_object($user) && isset($user->sub) ? (int) $user->sub : (is_object($user) && isset($user->id) ? (int) $user->id : null);

        try {
            $data = $this->service()->assignStudents($shelfId, $studentIds, $actorUserId, $displayName, $examDate);
            return ResponseHelper::json($response, $data);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        }
    }

    public function generatePdfs(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $items = is_array($body['items'] ?? null) ? $body['items'] : [];
        if ($items === [] && is_array($body['shelf_ids'] ?? null)) {
            foreach ($body['shelf_ids'] as $sid) {
                $items[] = [
                    'shelf_id'    => (int) $sid,
                    'student_ids' => is_array($body['student_ids'] ?? null) ? $body['student_ids'] : [],
                    'name_mode'   => $body['name_mode'] ?? 'generic',
                ];
            }
        }

        $user = $request->getAttribute('user');
        $actorUserId = is_object($user) && isset($user->sub) ? (int) $user->sub : (is_object($user) && isset($user->id) ? (int) $user->id : null);

        try {
            $result = $this->service()->generatePdfs($items, $body, $actorUserId);
            $status = ($result['success_count'] ?? 0) > 0 ? 200 : 502;
            return ResponseHelper::json($response, $result, null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            error_log('[LernitoShelfPrintController::generatePdfs] ' . $e->getMessage());
            return ResponseHelper::error($response, 'PDF_GENERATION_FAILED', $e->getMessage(), 502);
        }
    }

    public function generateLinks(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $shelfIds = is_array($body['shelf_ids'] ?? null) ? $body['shelf_ids'] : [];
        try {
            $result = $this->service()->generateLinks($shelfIds, $body);
            $status = ($result['success_count'] ?? 0) > 0 ? 200 : 502;
            return ResponseHelper::json($response, $result, null, $status);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            return ResponseHelper::error($response, 'LINK_GENERATION_FAILED', $e->getMessage(), 502);
        }
    }

    public function listPdfs(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $shelfId = isset($q['shelf_id']) && ctype_digit((string) $q['shelf_id']) ? (int) $q['shelf_id'] : null;
        $kind = isset($q['kind']) && is_string($q['kind']) ? trim($q['kind']) : null;
        $limit = isset($q['limit']) && ctype_digit((string) $q['limit']) ? (int) $q['limit'] : 40;
        $offset = isset($q['offset']) && ctype_digit((string) $q['offset']) ? (int) $q['offset'] : 0;

        $items = $this->generatedRepo()->listRecent($shelfId, $kind, $limit, $offset);
        return ResponseHelper::json($response, ['pdfs' => $items]);
    }

    public function downloadPdf(Request $request, Response $response, array $args): Response
    {
        $artifactId = trim((string) ($args['artifactId'] ?? ''));
        if (!preg_match('/^[a-f0-9-]{36}$/i', $artifactId)) {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'شناسه فایل نامعتبر است.', 422);
        }

        try {
            $file = $this->nodeClient()->downloadFile($artifactId);
            $response->getBody()->write($file['bytes']);
            $forceDownload = (($request->getQueryParams()['download'] ?? '') === '1');
            $isPdf = stripos(trim($file['content_type']), 'application/pdf') === 0;
            $rawDisposition = trim($file['content_disposition']);
            $disposition = $rawDisposition !== ''
                ? $rawDisposition
                : 'attachment; filename="exam-' . substr($artifactId, 0, 8) . '.pdf"';
            if ($isPdf && !$forceDownload) {
                $disposition = preg_match('/^attachment(?=\s*;|\s*$)/i', $disposition) === 1
                    ? (string) preg_replace('/^attachment(?=\s*;|\s*$)/i', 'inline', $disposition, 1)
                    : (preg_match('/^inline(?=\s*;|\s*$)/i', $disposition) === 1
                        ? $disposition
                        : 'inline; filename="exam-' . substr($artifactId, 0, 8) . '.pdf"');
            }
            return $response
                ->withHeader('Content-Type', $file['content_type'])
                ->withHeader('Content-Length', (string) strlen($file['bytes']))
                ->withHeader('Content-Disposition', $disposition)
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', 'private, no-store');
        } catch (Throwable $e) {
            return ResponseHelper::error($response, 'PDF_DOWNLOAD_FAILED', $e->getMessage(), 404);
        }
    }

    public function getLogo(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->nodeClient()->getLogo());
        } catch (Throwable $e) {
            return ResponseHelper::error($response, 'LOGO_ERROR', $e->getMessage(), 502);
        }
    }

    public function saveLogo(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $dataUri = isset($body['data_uri']) && is_string($body['data_uri']) ? $body['data_uri'] : '';
        if ($dataUri === '') {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'فایل لوگو ارسال نشده است.', 422);
        }
        try {
            return ResponseHelper::json($response, $this->nodeClient()->saveLogo($dataUri));
        } catch (Throwable $e) {
            return ResponseHelper::error($response, 'LOGO_ERROR', $e->getMessage(), 400);
        }
    }

    public function deleteLogo(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->nodeClient()->deleteLogo());
        } catch (Throwable $e) {
            return ResponseHelper::error($response, 'LOGO_ERROR', $e->getMessage(), 502);
        }
    }

    public function listUnlinkedArtifacts(Request $request, Response $response): Response
    {
        try {
            return ResponseHelper::json($response, $this->nodeClient()->listUnlinkedArtifacts());
        } catch (Throwable $e) {
            return ResponseHelper::error($response, 'ARTIFACTS_ERROR', $e->getMessage(), 502);
        }
    }

    public function attachLegacyArtifact(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $shelfId = isset($body['shelf_id']) && is_numeric($body['shelf_id']) ? (int) $body['shelf_id'] : 0;
        $fileName = isset($body['file_name']) && is_string($body['file_name']) ? trim($body['file_name']) : '';
        if ($shelfId <= 0 || $fileName === '') {
            return ResponseHelper::error($response, 'VALIDATION_ERROR', 'انتخاب شلف و فایل PDF الزامی است.', 422);
        }
        $user = $request->getAttribute('user');
        $actorUserId = is_object($user) && isset($user->sub) ? (int) $user->sub : (is_object($user) && isset($user->id) ? (int) $user->id : null);

        try {
            $result = $this->service()->attachLegacyArtifact($shelfId, $fileName, $actorUserId);
            return ResponseHelper::json($response, $result, null, 201);
        } catch (ApiException $e) {
            return ResponseHelper::error($response, $e->getErrorCode(), $e->getMessage(), $e->getHttpStatus());
        } catch (Throwable $e) {
            return ResponseHelper::error($response, 'ATTACH_FAILED', $e->getMessage(), 422);
        }
    }

    private function service(): LernitoShelfPrintService
    {
        return $this->service ?? new LernitoShelfPrintService();
    }

    private function generatedRepo(): LernitoGeneratedPdfRepository
    {
        return $this->generatedRepo ?? new LernitoGeneratedPdfRepository();
    }

    private function nodeClient(): LernitoNodePrintClient
    {
        return $this->nodeClient ?? new LernitoNodePrintClient();
    }
}
