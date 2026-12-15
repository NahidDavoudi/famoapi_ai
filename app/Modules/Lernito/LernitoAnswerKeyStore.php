<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\Database;
use PDO;
use Throwable;

/**
 * Shared persistence for Lernito answer keys into `lernito_questions`.
 *
 * Lernito answer docs (from `shelf/getAnswers`, served by the Node gateway as
 * `GET /internal/shelves/:id/answers`) carry the 1-BASED correct-choice key in
 * `answerKey` (`answer` is the descriptive explanation text). This store keeps
 * the normalization in ONE place and writes the 0-based choice index into
 * `answer_key_json` as `{"answer": <0-based>|null, "sub_questions": [...]}`.
 *
 * First-sync-wins: rows with `answer_synced_at IS NULL` are written; existing
 * keys are never silently overwritten (a shared question id may carry a
 * different key per shelf — overwrite requires an explicit refresh flow).
 */
final class LernitoAnswerKeyStore
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Persist raw answer docs into `lernito_questions.answer_key_json`.
     *
     * @param array<int, array<string, mixed>> $answerDocs Raw docs shaped like {_id, answerKey, subQuestions?, choices?}.
     * @return array<string, string> map of lernito_id => stored key JSON for rows actually written
     */
    public function persist(array $answerDocs): array
    {
        $ids = [];
        foreach ($answerDocs as $doc) {
            $id = is_array($doc) ? trim((string) ($doc['_id'] ?? '')) : '';
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $ids = array_keys($ids);

        $choicesCountById = $this->loadChoicesCounts($ids);

        $stmt = $this->db->prepare(
            'UPDATE lernito_questions
             SET answer_key_json = :key_json, answer_synced_at = NOW()
             WHERE lernito_id = :lernito_id AND answer_synced_at IS NULL'
        );

        $written = [];
        foreach ($answerDocs as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $lernitoId = trim((string) ($doc['_id'] ?? ''));
            if ($lernitoId === '' || !isset($choicesCountById[$lernitoId])) {
                continue;
            }

            $topChoices = $choicesCountById[$lernitoId];
            $topAnswer = self::normalizeLernitoAnswer($doc['answerKey'] ?? null, $topChoices);

            $subKeys = [];
            $subQuestions = is_array($doc['subQuestions'] ?? null) ? $doc['subQuestions'] : [];
            foreach ($subQuestions as $sq) {
                $sqChoices = is_array($sq) && is_array($sq['choices'] ?? null) ? count($sq['choices']) : 0;
                $subKeys[] = [
                    'answer' => self::normalizeLernitoAnswer(
                        is_array($sq) ? ($sq['answerKey'] ?? null) : null,
                        $sqChoices
                    ),
                    'choice_count' => $sqChoices,
                ];
            }

            $keyJson = json_encode(
                ['answer' => $topAnswer, 'sub_questions' => $subKeys],
                JSON_UNESCAPED_UNICODE
            );
            if ($keyJson === false) {
                continue;
            }

            try {
                $stmt->execute([':key_json' => $keyJson, ':lernito_id' => $lernitoId]);
            } catch (Throwable $e) {
                error_log('[LernitoAnswerKeyStore] persist failed for ' . $lernitoId . ': ' . $e->getMessage());
                continue;
            }
            if ($stmt->rowCount() > 0) {
                $written[$lernitoId] = $keyJson;
            }
        }
        return $written;
    }

    /**
     * Normalize a Lernito answer (1-based int or numeric string) to a 0-based
     * choice index; mirrors TS `normalizeAnswer` (shelf/src/pdf.ts). Arrays are
     * unwrapped to their first meaningful item; non-integers -> null.
     *
     * @return int|null
     */
    public static function normalizeLernitoAnswer(mixed $answer, int $choicesCount): ?int
    {
        if (is_array($answer)) {
            foreach ($answer as $item) {
                $idx = self::normalizeLernitoAnswer($item, $choicesCount);
                if ($idx !== null) {
                    return $idx;
                }
            }
            return null;
        }
        if ($answer === null) {
            return null;
        }
        if (is_bool($answer)) {
            return null;
        }
        if (is_string($answer)) {
            $trimmed = trim($answer);
            if ($trimmed === '' || !ctype_digit($trimmed)) {
                return null;
            }
            $answer = (int) $trimmed;
        }
        if (!is_int($answer)) {
            return null;
        }
        if ($choicesCount > 0) {
            if ($answer >= 1 && $answer <= $choicesCount) {
                return $answer - 1;
            }
            return null;
        }
        // No choices known: only legacy 0 stays valid.
        return $answer === 0 ? 0 : null;
    }

    /**
     * @param array<int, string> $ids
     * @return array<string, int> lernito_id => top-level choices count
     */
    private function loadChoicesCounts(array $ids): array
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT lernito_id, choices_json FROM lernito_questions WHERE lernito_id IN ({$placeholders})"
        );
        try {
            $stmt->execute($ids);
        } catch (Throwable $e) {
            error_log('[LernitoAnswerKeyStore] choices lookup failed: ' . $e->getMessage());
            return [];
        }
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) ($row['choices_json'] ?? 'null'), true);
            $counts[(string) $row['lernito_id']] = is_array($decoded) ? count($decoded) : 0;
        }
        return $counts;
    }
}
