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
     * Persist raw answer docs into `lernito_questions.answer_key_json` and `answer_html`.
     *
     * @param array<int, array<string, mixed>> $answerDocs Raw docs shaped like {_id, answer, answerKey, subQuestions?, choices?}.
     * @return array<string, string> map of lernito_id => stored key JSON for rows written
     */
    public function persist(array $answerDocs, bool $overwrite = false, bool $throwOnError = false): array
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

        $choicesCountById = $this->loadChoicesCounts($ids, $throwOnError);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->db->prepare(
            $overwrite
                ? 'UPDATE lernito_questions
                   SET answer_key_json = :key_json,
                       answer_html = :answer_html,
                       answer_synced_at = :now
                   WHERE lernito_id = :lernito_id'
                : 'UPDATE lernito_questions
                   SET answer_key_json = :key_json,
                       answer_html = :answer_html,
                       answer_synced_at = :now
                   WHERE lernito_id = :lernito_id AND answer_synced_at IS NULL'
        );

        $backfillHtmlStmt = $overwrite
            ? null
            : $this->db->prepare(
                'UPDATE lernito_questions
                 SET answer_html = :answer_html
                 WHERE lernito_id = :lernito_id
                   AND answer_synced_at IS NOT NULL
                   AND answer_html IS NULL'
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
            $topAnswerHtml = self::sanitizeOptionalHtml($doc['answer'] ?? null);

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
                    'answer_html'  => is_array($sq) ? self::sanitizeOptionalHtml($sq['answer'] ?? null) : null,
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
                $stmt->execute([
                    ':key_json'    => $keyJson,
                    ':answer_html' => $topAnswerHtml,
                    ':now'         => $now,
                    ':lernito_id'  => $lernitoId,
                ]);
                if ($overwrite || $stmt->rowCount() > 0) {
                    $written[$lernitoId] = $keyJson;
                } elseif ($backfillHtmlStmt !== null && $topAnswerHtml !== null) {
                    $backfillHtmlStmt->execute([
                        ':answer_html' => $topAnswerHtml,
                        ':lernito_id'  => $lernitoId,
                    ]);
                }
            } catch (Throwable $e) {
                if ($throwOnError) {
                    throw $e;
                }
                error_log('[LernitoAnswerKeyStore] persist failed for ' . $lernitoId . ': ' . $e->getMessage());
                continue;
            }
        }
        return $written;
    }

    private static function sanitizeOptionalHtml(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $clean = trim(QuestionHtmlSanitizer::sanitizeHtml($raw));
        return $clean !== '' ? $clean : null;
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
    private function loadChoicesCounts(array $ids, bool $throwOnError = false): array
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT lernito_id, choices_json FROM lernito_questions WHERE lernito_id IN ({$placeholders})"
        );
        try {
            $stmt->execute($ids);
        } catch (Throwable $e) {
            if ($throwOnError) {
                throw $e;
            }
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
