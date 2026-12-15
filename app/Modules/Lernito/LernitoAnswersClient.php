<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

/**
 * Answer-key retrieval for the electronic answer sheet feature.
 *
 * Uses the same Node internal gateway documented in shelf/INTERNAL_API.md
 * (`GET /internal/shelves/:id/answers`, authenticated via `X-Internal-Key`),
 * sharing LernitoClient's cURL transport, config, and secret redaction.
 *
 * The consuming class (LernitoClient) must expose:
 *   - config: LernitoConfig
 *   - request(string $method, string $path, ?array $jsonBody, int $timeoutSeconds): array
 */
trait LernitoAnswersClient
{
    /**
     * Fetch answer documents for a shelf.
     *
     * `$force=false` lets the Node gateway serve its own disk cache first
     * (zero Lernito traffic when already fetched there); `$force=true` hits
     * Lernito directly — only for explicit operator-initiated refreshes.
     *
     * @return array<int, array<string, mixed>> Answer docs shaped like {_id, answer, answerKey}.
     * @throws \RuntimeException on transport/HTTP errors.
     */
    public function fetchShelfAnswers(string $shelfId, string $account, ?int $timeoutSeconds = null, bool $force = false): array
    {
        $account = $this->config->assertValidAccount($account);
        if ($shelfId === '' || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $shelfId)) {
            throw new \RuntimeException('شناسه شلف پاسخبرگ نامعتبر است.');
        }
        $path = '/internal/shelves/' . rawurlencode($shelfId) . '/answers'
            . '?account=' . rawurlencode($account) . ($force ? '&force=1' : '');
        $data = $this->request('GET', $path, null, $timeoutSeconds ?? 30);
        $answers = $data['answers'] ?? null;
        if (!is_array($answers)) {
            return [];
        }
        return array_values(array_filter(
            $answers,
            static fn ($a): bool => is_array($a) && isset($a['_id'])
        ));
    }
}
