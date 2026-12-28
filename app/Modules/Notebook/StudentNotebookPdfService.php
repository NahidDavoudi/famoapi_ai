<?php

declare(strict_types=1);

namespace App\Modules\Notebook;

use App\Core\ApiException;
use App\Modules\Lernito\LernitoNodePrintClient;
use PDO;

/**
 * Generates personalized mistake-notebook PDFs via the existing `shelf` Node
 * renderer (`POST /internal/render-pdf`) using DB-stored question HTML with
 * zero Lernito API calls. Enforces a hard cap of 50 questions per request.
 */
final class StudentNotebookPdfService
{
    public const MAX_QUESTIONS = 50;

    private StudentNotebookService $notebook;
    private LernitoNodePrintClient $nodeClient;

    public function __construct(
        ?StudentNotebookService $notebook = null,
        ?LernitoNodePrintClient $nodeClient = null
    ) {
        $this->notebook = $notebook ?? new StudentNotebookService();
        $this->nodeClient = $nodeClient ?? new LernitoNodePrintClient();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{bytes: string, content_type: string, download_file_name: string, question_count: int, from_cache: bool}
     */
    public function generateAndDownload(int $studentId, array $filters, string $type = 'question'): array
    {
        $resolvedType = $type === 'answersheet' ? 'answersheet' : 'question';
        $entries = $this->notebook->getFilteredEntries($studentId, $filters);
        if ($entries === []) {
            throw new ApiException('هیچ سؤالی با فیلترهای انتخاب‌شده برای ساخت PDF وجود ندارد.', 422, 'VALIDATION_ERROR');
        }
        if (count($entries) > self::MAX_QUESTIONS) {
            throw new ApiException(
                'سقف هر خروجی PDF حداکثر ۵۰ سؤال است. لطفاً با انتخاب درس، دسته یا تاریخ، تعداد را محدود کنید.',
                422,
                'TOO_MANY_QUESTIONS'
            );
        }

        $studentStmt = $this->notebook->db()->prepare('SELECT name FROM students WHERE id = :id LIMIT 1');
        $studentStmt->execute([':id' => $studentId]);
        $studentName = trim((string) ($studentStmt->fetchColumn() ?: 'دانش‌آموز'));

        $built = $this->buildRenderPayload($studentId, $studentName, $entries, $filters, $resolvedType);
        $rendered = $this->nodeClient->renderPdf($built['payload']);
        $artifactId = (string) ($rendered['artifactId'] ?? '');
        if ($artifactId === '') {
            throw new ApiException('خطا در تولید فایل PDF دفترچه اشتباهات.', 502, 'PDF_RENDER_FAILED');
        }

        $file = $this->nodeClient->downloadFile($artifactId);
        return [
            'bytes'              => $file['bytes'],
            'content_type'       => 'application/pdf',
            'download_file_name' => $built['download_file_name'],
            'question_count'     => count($entries),
            'from_cache'         => !empty($rendered['fromCache']),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed> $filters
     * @return array{payload: array<string, mixed>, download_file_name: string, cache_key: string}
     */
    public function buildRenderPayload(
        int $studentId,
        string $studentName,
        array $entries,
        array $filters,
        string $type
    ): array {
        $questionIds = array_values(array_unique(array_map(
            static fn (array $e): string => (string) $e['lernito_question_id'],
            $entries
        )));
        $rowsById = $this->loadRawQuestionRows($questionIds);

        // Preserve ordering; group multiple subParts of the same question inside one record when consecutive.
        $nodeRecords = [];
        $docs = [];
        $itemKeysForHash = [];

        foreach ($entries as $entry) {
            $qid = (string) $entry['lernito_question_id'];
            $row = $rowsById[$qid] ?? null;
            if (!is_array($row)) {
                continue;
            }
            $itemKeysForHash[] = (string) $entry['item_key'];

            $rec = [
                '_id'     => $qid,
                'docType' => 'Question',
            ];
            if ($entry['sub_part_index'] !== null) {
                $rec['subParts'] = [(int) $entry['sub_part_index']];
            }
            $nodeRecords[] = $rec;

            $choices = $this->decodeJson($row['choices_json'] ?? null);
            $subQuestions = $this->decodeJson($row['sub_questions_json'] ?? null);
            $topics = $this->decodeJson($row['topics_json'] ?? null);
            $answerKey = $this->decodeJson($row['answer_key_json'] ?? null);

            $doc = [
                '_id'      => $qid,
                'type'     => (string) ($row['question_type'] ?? 'multipleChoice'),
                'question' => (string) ($row['question_html'] ?? ''),
                'choices'  => is_array($choices) ? $choices : [],
                'topics'   => is_array($topics) ? $topics : [],
            ];
            if (is_array($subQuestions) && $subQuestions !== []) {
                $doc['subQuestions'] = $subQuestions;
            }

            if ($type === 'answersheet') {
                $doc['answer'] = $row['answer_html'] ?? '';
                if (is_array($answerKey) && array_key_exists('answer', $answerKey) && is_int($answerKey['answer'])) {
                    // Node shelf renderer expects 1-based answerKey
                    $doc['answerKey'] = $answerKey['answer'] + 1;
                }
                if (is_array($doc['subQuestions'] ?? null)) {
                    $ansSubs = is_array($answerKey['sub_questions'] ?? null) ? $answerKey['sub_questions'] : [];
                    $mergedSubs = [];
                    foreach ($doc['subQuestions'] as $idx => $sub) {
                        if (!is_array($sub)) {
                            continue;
                        }
                        $ansSub = is_array($ansSubs[$idx] ?? null) ? $ansSubs[$idx] : null;
                        if ($ansSub !== null) {
                            if (isset($ansSub['answer_html']) && is_string($ansSub['answer_html'])) {
                                $sub['answer'] = $ansSub['answer_html'];
                            }
                            if (array_key_exists('answer', $ansSub) && is_int($ansSub['answer'])) {
                                $sub['answerKey'] = $ansSub['answer'] + 1;
                            }
                        }
                        $mergedSubs[] = $sub;
                    }
                    $doc['subQuestions'] = $mergedSubs;
                }
            }

            $docs[] = $doc;
        }

        if ($docs === []) {
            throw new ApiException('محتوای قابل چاپ برای سؤال‌های انتخاب‌شده موجود نیست.', 422, 'NO_RENDERABLE_DOCS');
        }

        sort($itemKeysForHash);
        $recordsHash = hash('sha256', implode("\n", $itemKeysForHash));
        $cacheKey = hash('sha256', "notebook|{$studentId}|{$type}|{$recordsHash}");
        $syntheticShelfId = 'nb_' . $studentId . '_' . substr($recordsHash, 0, 16);

        $topicLabel = $this->buildTopicTitle($filters);
        $suffix = $type === 'answersheet' ? ' - پاسخنامه' : '';
        $downloadFileName = $this->sanitizeFileName("{$topicLabel} - {$studentName}{$suffix}.pdf");

        return [
            'payload' => [
                'shelf' => [
                    '_id'     => $syntheticShelfId,
                    'name'    => $topicLabel,
                    'records' => $nodeRecords,
                ],
                'account'     => null,
                'recordsHash' => $recordsHash,
                'docs'        => $docs,
                'type'        => $type,
                'cacheKey'    => $cacheKey,
                'options'     => [
                    'topic'       => $topicLabel,
                    'studentName' => $studentName,
                    'duration'    => max(10, count($docs) * 2) . ' دقیقه',
                ],
            ],
            'download_file_name' => $downloadFileName,
            'cache_key'          => $cacheKey,
        ];
    }

    /**
     * @param array<int, string> $questionIds
     * @return array<string, array<string, mixed>>
     */
    private function loadRawQuestionRows(array $questionIds): array
    {
        if ($questionIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($questionIds), '?'));
        $stmt = $this->notebook->db()->prepare(
            "SELECT lernito_id, question_type, question_html, choices_json, sub_questions_json,
                    topics_json, answer_html, answer_key_json
               FROM lernito_questions
              WHERE lernito_id IN ({$ph})"
        );
        $stmt->execute($questionIds);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(string) $row['lernito_id']] = $row;
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function buildTopicTitle(array $filters): string
    {
        $parts = ['دفترچه اشتباهات'];
        $lesson = trim((string) ($filters['lesson'] ?? ''));
        if ($lesson !== '') {
            $parts[] = $lesson;
        }
        $cat = (string) ($filters['category'] ?? 'all');
        $catLabels = [
            'wrong'  => 'غلط‌ها',
            'blank'  => 'نزده‌ها',
            'marked' => 'منتخب استاد',
        ];
        if (isset($catLabels[$cat])) {
            $parts[] = $catLabels[$cat];
        }
        return implode(' - ', $parts);
    }

    private function sanitizeFileName(string $name): string
    {
        $clean = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', $name) ?? $name;
        $clean = preg_replace('/\s+/u', ' ', trim($clean)) ?? 'notebook.pdf';
        if (!str_ends_with(strtolower($clean), '.pdf')) {
            $clean .= '.pdf';
        }
        return $clean;
    }

    /**
     * @return array<mixed>|null
     */
    private function decodeJson(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
