<?php

declare(strict_types=1);

namespace App\Modules\Lernito;

use App\Core\ApiException;
use App\Modules\Exams\ExamSessionRepository;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Central DB-first orchestrator for shelf PDF printing, native Lernito links,
 * automatic student-shelf assignment, generic question PDF publishing, and
 * fingerprint-based PDF reuse.
 */
final class LernitoShelfPrintService
{
    private const ACCOUNT_LABELS = [
        'motevasete1' => 'متوسطه اول',
        'motevasete2' => 'متوسطه دوم',
    ];

    private LernitoRepository $lernitoRepo;
    private LernitoShelfContentService $contentService;
    private LernitoShelfArtifactRepository $artifactRepo;
    private LernitoGeneratedPdfRepository $generatedPdfRepo;
    private ExamSessionRepository $sessionRepo;
    private LernitoNodePrintClient $nodeClient;
    private LernitoConfig $config;

    public function __construct(
        ?LernitoRepository $lernitoRepo = null,
        ?LernitoShelfContentService $contentService = null,
        ?LernitoShelfArtifactRepository $artifactRepo = null,
        ?LernitoGeneratedPdfRepository $generatedPdfRepo = null,
        ?ExamSessionRepository $sessionRepo = null,
        ?LernitoNodePrintClient $nodeClient = null,
        ?LernitoConfig $config = null
    ) {
        $this->config = $config ?? LernitoConfig::fromEnv();
        $this->lernitoRepo = $lernitoRepo ?? new LernitoRepository();
        $pdo = $this->lernitoRepo->getPdo();
        $this->contentService = $contentService ?? new LernitoShelfContentService(repository: $this->lernitoRepo, config: $this->config);
        $this->artifactRepo = $artifactRepo ?? new LernitoShelfArtifactRepository($pdo);
        $this->generatedPdfRepo = $generatedPdfRepo ?? new LernitoGeneratedPdfRepository($pdo);
        $this->sessionRepo = $sessionRepo ?? new ExamSessionRepository($pdo);
        $this->nodeClient = $nodeClient ?? new LernitoNodePrintClient($this->config);
    }

    /**
     * @return array<int, array{id: string, label: string}>
     */
    public function listAccounts(): array
    {
        $out = [];
        foreach ($this->config->accounts as $acc) {
            $out[] = [
                'id'    => $acc,
                'label' => self::ACCOUNT_LABELS[$acc] ?? $acc,
            ];
        }
        return $out;
    }

    public function updateDisplayName(int $shelfId, ?string $displayName): array
    {
        $shelf = $this->sessionRepo->findShelfById($shelfId);
        if ($shelf === null) {
            throw new ApiException('شلف لرنیتو یافت نشد.', 404, 'NOT_FOUND');
        }
        if (!$this->generatedPdfRepo->hasDisplayNameColumn()) {
            throw new ApiException('ستون display_name هنوز روی دیتابیس ایجاد نشده است (migration 039).', 503, 'MIGRATION_REQUIRED');
        }
        $clean = $displayName !== null ? trim($displayName) : '';
        $value = $clean !== '' ? mb_substr($clean, 0, 255, 'UTF-8') : null;
        $this->generatedPdfRepo->updateShelfDisplayName($shelfId, $value);
        ExamSessionRepository::invalidateShelfCatalogCache();

        return [
            'shelf_id'     => $shelfId,
            'display_name' => $value,
            'name'         => (string) $shelf['name'],
        ];
    }

    /**
     * Batch-generate PDFs from MySQL-prepared shelf content, optionally assigning
     * students and publishing generic question PDFs to student dashboards.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function generatePdfs(array $items, array $options, ?int $actorUserId): array
    {
        if ($items === []) {
            throw new ApiException('حداقل یک شلف باید انتخاب شود.', 422, 'VALIDATION_ERROR');
        }

        $types = $this->normalizeTypes($options['types'] ?? null);
        $durationOverride = isset($options['duration']) && is_string($options['duration']) ? trim($options['duration']) : '';
        $examDate = isset($options['exam_date']) && is_string($options['exam_date']) ? trim($options['exam_date']) : '';
        $assignToStudents = !isset($options['assign_to_students']) || !empty($options['assign_to_students']);
        $publishToStudents = !isset($options['publish_to_students']) || !empty($options['publish_to_students']);
        $wantZip = !empty($options['zip']);
        $force = !empty($options['force']);

        $meta = $this->nodeClient->getRenderMeta();
        $logoHash = (string) ($meta['logoHash'] ?? 'none');
        $templateHashes = is_array($meta['templateHashes'] ?? null) ? $meta['templateHashes'] : [];

        $results = [];
        $artifactIdsForZip = [];

        foreach ($items as $item) {
            $shelfId = isset($item['shelf_id']) && is_numeric($item['shelf_id']) ? (int) $item['shelf_id'] : 0;
            if ($shelfId <= 0) {
                $results[] = ['shelf_id' => $shelfId, 'ok' => false, 'error' => 'شناسه شلف نامعتبر است.'];
                continue;
            }

            $displayNameInput = array_key_exists('display_name', $item) && is_string($item['display_name'])
                ? trim($item['display_name'])
                : null;
            if ($displayNameInput !== null && $this->generatedPdfRepo->hasDisplayNameColumn()) {
                $this->generatedPdfRepo->updateShelfDisplayName($shelfId, $displayNameInput !== '' ? $displayNameInput : null);
                ExamSessionRepository::invalidateShelfCatalogCache();
            }

            $nameMode = (($item['name_mode'] ?? 'generic') === 'per_student') ? 'per_student' : 'generic';
            $rawStudentIds = is_array($item['student_ids'] ?? null) ? $item['student_ids'] : [];
            $studentIds = array_values(array_unique(array_filter(
                array_map(static fn ($v): int => is_numeric($v) ? (int) $v : 0, $rawStudentIds),
                static fn (int $v): bool => $v > 0
            )));
            $students = $this->loadStudentsByIds($studentIds);

            if ($assignToStudents && $students !== []) {
                foreach ($students as $st) {
                    $this->sessionRepo->assignStudentShelf($st['id'], $shelfId, $actorUserId);
                }
            }

            try {
                // Step 1: Lazy DB-first preparation (zero Lernito calls if already prepared)
                $this->contentService->prepare($shelfId);
                $bundle = $this->buildRenderBundle($shelfId);
            } catch (Throwable $e) {
                $results[] = [
                    'shelf_id' => $shelfId,
                    'ok'       => false,
                    'error'    => 'آماده‌سازی محتوای شلف ناموفق بود: ' . $e->getMessage(),
                ];
                continue;
            }

            $shelf = $bundle['shelf'];
            $shelfRecordsHash = (string) ($bundle['records_hash'] ?? '');
            $shelfAccount = (string) ($bundle['account'] ?? '');
            $effectiveTopic = ($displayNameInput !== null && $displayNameInput !== '')
                ? $displayNameInput
                : ((string) ($bundle['display_name'] ?? '') !== '' ? (string) $bundle['display_name'] : (string) $shelf['name']);

            $linkedStudentSummary = array_map(
                static fn (array $s): array => ['id' => $s['id'], 'name' => $s['name']],
                $students
            );

            $genericPublishedArtifactId = null;

            foreach ($types as $type) {
                $docs = $type === 'answersheet' ? $bundle['answer_docs'] : $bundle['question_docs'];
                $templateHash = (string) ($templateHashes[$type] ?? 'default');
                $targets = [];

                if ($nameMode === 'per_student' && $students !== []) {
                    foreach ($students as $st) {
                        $targets[] = ['student' => $st];
                    }
                } else {
                    $targets[] = ['student' => null];
                }

                foreach ($targets as $target) {
                    $st = $target['student'];
                    $studentName = is_array($st) ? (string) $st['name'] : null;
                    $studentId = is_array($st) ? (int) $st['id'] : null;

                    $cacheKey = $this->computeCacheKey([
                        'shelf_id'     => $shelfId,
                        'account'      => $shelfAccount,
                        'records_hash' => $shelfRecordsHash,
                        'type'         => $type,
                        'student_name' => $studentName ?? '',
                        'duration'     => $durationOverride,
                        'exam_date'    => $examDate,
                        'topic'        => $effectiveTopic,
                        'logo_hash'    => $logoHash,
                        'template'     => $templateHash,
                    ]);

                    try {
                        $rendered = $this->nodeClient->renderPdf([
                            'shelf'       => $shelf,
                            'account'     => $shelfAccount,
                            'recordsHash' => $shelfRecordsHash,
                            'docs'        => $docs,
                            'type'        => $type,
                            'options'     => [
                                'duration'    => $durationOverride !== '' ? $durationOverride : null,
                                'examDate'    => $examDate !== '' ? $examDate : null,
                                'topic'       => $effectiveTopic,
                                'studentName' => $studentName,
                            ],
                            'cacheKey'    => $cacheKey,
                            'force'       => $force,
                        ]);

                        $artifactId = (string) ($rendered['artifactId'] ?? '');
                        $published = false;

                        // Strict rule: ONLY generic question PDFs (no student name) are ever published to student dashboards.
                        if ($type === 'question' && $studentName === null && $publishToStudents && $artifactId !== '') {
                            $this->artifactRepo->registerQuestionPdf(
                                (string) $shelf['_id'],
                                $artifactId,
                                $shelfRecordsHash,
                                $actorUserId,
                                isset($rendered['generatedAt']) ? (string) $rendered['generatedAt'] : null,
                                $shelfAccount
                            );
                            $published = true;
                            $genericPublishedArtifactId = $artifactId;
                        }

                        $this->generatedPdfRepo->upsert([
                            'artifact_id'           => $artifactId,
                            'shelf_id'              => $shelfId,
                            'kind'                  => $type,
                            'student_id'            => $studentId,
                            'student_name'          => $studentName,
                            'display_title'         => $effectiveTopic,
                            'file_name'             => (string) ($rendered['fileName'] ?? ''),
                            'size_bytes'            => (int) ($rendered['sizeBytes'] ?? 0),
                            'sha256'                => $rendered['sha256'] ?? null,
                            'records_hash'          => $shelfRecordsHash,
                            'cache_key'             => $cacheKey,
                            'duration_label'        => $durationOverride !== '' ? $durationOverride : null,
                            'exam_date_label'       => $examDate !== '' ? $examDate : null,
                            'published_to_students' => $published,
                            'linked_students'       => $linkedStudentSummary,
                            'generated_by_user_id'  => $actorUserId,
                            'generated_at'          => $rendered['generatedAt'] ?? null,
                        ]);

                        if ($artifactId !== '') {
                            $artifactIdsForZip[] = $artifactId;
                        }

                        $results[] = [
                            'ok'                    => true,
                            'shelf_id'              => $shelfId,
                            'shelf_title'           => $effectiveTopic,
                            'type'                  => $type,
                            'student_id'            => $studentId,
                            'student_name'          => $studentName,
                            'artifact_id'           => $artifactId,
                            'file_name'             => (string) ($rendered['fileName'] ?? ''),
                            'size_bytes'            => (int) ($rendered['sizeBytes'] ?? 0),
                            'from_cache'            => !empty($rendered['fromCache']),
                            'published_to_students' => $published,
                            'assigned_student_ids'  => $assignToStudents ? array_column($students, 'id') : [],
                            'download_url'          => '/api/v1/admin/lernito/pdfs/' . rawurlencode($artifactId) . '/download',
                        ];
                    } catch (Throwable $e) {
                        $results[] = [
                            'ok'           => false,
                            'shelf_id'     => $shelfId,
                            'shelf_title'  => $effectiveTopic,
                            'type'         => $type,
                            'student_id'   => $studentId,
                            'student_name' => $studentName,
                            'error'        => $e->getMessage(),
                        ];
                    }
                }

                // When printing per-student PDFs AND publishing to student dashboard is ON,
                // ensure a separate generic question PDF exists & is published (never leaking one student's PDF to another).
                if (
                    $type === 'question' &&
                    $nameMode === 'per_student' &&
                    $publishToStudents &&
                    $students !== [] &&
                    $genericPublishedArtifactId === null
                ) {
                    try {
                        $genericCacheKey = $this->computeCacheKey([
                            'shelf_id'     => $shelfId,
                            'account'      => $shelfAccount,
                            'records_hash' => $shelfRecordsHash,
                            'type'         => 'question',
                            'student_name' => '',
                            'duration'     => $durationOverride,
                            'exam_date'    => $examDate,
                            'topic'        => $effectiveTopic,
                            'logo_hash'    => $logoHash,
                            'template'     => (string) ($templateHashes['question'] ?? 'default'),
                        ]);
                        $genericRendered = $this->nodeClient->renderPdf([
                            'shelf'       => $shelf,
                            'account'     => $shelfAccount,
                            'recordsHash' => $shelfRecordsHash,
                            'docs'        => $bundle['question_docs'],
                            'type'        => 'question',
                            'options'     => [
                                'duration'    => $durationOverride !== '' ? $durationOverride : null,
                                'examDate'    => $examDate !== '' ? $examDate : null,
                                'topic'       => $effectiveTopic,
                                'studentName' => null,
                            ],
                            'cacheKey'    => $genericCacheKey,
                            'force'       => false,
                        ]);
                        $genericId = (string) ($genericRendered['artifactId'] ?? '');
                        if ($genericId !== '') {
                            $this->artifactRepo->registerQuestionPdf(
                                (string) $shelf['_id'],
                                $genericId,
                                $shelfRecordsHash,
                                $actorUserId,
                                isset($genericRendered['generatedAt']) ? (string) $genericRendered['generatedAt'] : null,
                                $shelfAccount
                            );
                            $this->generatedPdfRepo->upsert([
                                'artifact_id'           => $genericId,
                                'shelf_id'              => $shelfId,
                                'kind'                  => 'question',
                                'student_id'            => null,
                                'student_name'          => null,
                                'display_title'         => $effectiveTopic,
                                'file_name'             => (string) ($genericRendered['fileName'] ?? ''),
                                'size_bytes'            => (int) ($genericRendered['sizeBytes'] ?? 0),
                                'sha256'                => $genericRendered['sha256'] ?? null,
                                'records_hash'          => $shelfRecordsHash,
                                'cache_key'             => $genericCacheKey,
                                'duration_label'        => $durationOverride !== '' ? $durationOverride : null,
                                'exam_date_label'       => $examDate !== '' ? $examDate : null,
                                'published_to_students' => true,
                                'linked_students'       => $linkedStudentSummary,
                                'generated_by_user_id'  => $actorUserId,
                                'generated_at'          => $genericRendered['generatedAt'] ?? null,
                            ]);
                            $genericPublishedArtifactId = $genericId;
                        }
                    } catch (Throwable $e) {
                        error_log('[LernitoShelfPrintService] generic publish failed for shelf ' . $shelfId . ': ' . $e->getMessage());
                    }
                }
            }
        }

        $zipResult = null;
        if ($wantZip && $artifactIdsForZip !== []) {
            try {
                $zip = $this->nodeClient->createZip($artifactIdsForZip);
                $zipId = (string) ($zip['artifactId'] ?? '');
                if ($zipId !== '') {
                    $this->generatedPdfRepo->upsert([
                        'artifact_id'           => $zipId,
                        'shelf_id'              => null,
                        'kind'                  => 'zip',
                        'display_title'         => 'بسته فشرده (' . count($artifactIdsForZip) . ' فایل)',
                        'file_name'             => (string) ($zip['fileName'] ?? 'exams.zip'),
                        'size_bytes'            => (int) ($zip['sizeBytes'] ?? 0),
                        'sha256'                => $zip['sha256'] ?? null,
                        'published_to_students' => false,
                        'generated_by_user_id'  => $actorUserId,
                        'generated_at'          => $zip['generatedAt'] ?? null,
                    ]);
                    $zipResult = [
                        'artifact_id'  => $zipId,
                        'file_name'    => (string) ($zip['fileName'] ?? 'exams.zip'),
                        'download_url' => '/api/v1/admin/lernito/pdfs/' . rawurlencode($zipId) . '/download',
                    ];
                }
            } catch (Throwable $e) {
                error_log('[LernitoShelfPrintService] zip creation failed: ' . $e->getMessage());
            }
        }

        $successCount = count(array_filter($results, static fn (array $r): bool => !empty($r['ok'])));

        return [
            'results'       => $results,
            'success_count' => $successCount,
            'total_count'   => count($results),
            'zip'           => $zipResult,
        ];
    }

    /**
     * @param array<int, int> $shelfIds
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function generateLinks(array $shelfIds, array $options): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $shelfIds), static fn (int $v): bool => $v > 0)));
        if ($cleanIds === []) {
            throw new ApiException('حداقل یک شلف باید انتخاب شود.', 422, 'VALIDATION_ERROR');
        }
        $types = $this->normalizeTypes($options['types'] ?? null);
        $durationOverride = isset($options['duration']) && is_string($options['duration']) ? trim($options['duration']) : '';
        $examDate = isset($options['exam_date']) && is_string($options['exam_date']) ? trim($options['exam_date']) : '';

        $results = [];
        foreach ($cleanIds as $shelfId) {
            try {
                $this->contentService->prepare($shelfId);
                $bundle = $this->buildRenderBundle($shelfId);
            } catch (Throwable $e) {
                $results[] = ['shelf_id' => $shelfId, 'ok' => false, 'error' => $e->getMessage()];
                continue;
            }
            $topic = (string) ($bundle['display_name'] ?? '') !== '' ? (string) $bundle['display_name'] : (string) $bundle['shelf']['name'];

            foreach ($types as $type) {
                try {
                    $docs = $type === 'answersheet' ? $bundle['answer_docs'] : $bundle['question_docs'];
                    $res = $this->nodeClient->getLernitoLink([
                        'account' => $bundle['account'],
                        'shelf'   => $bundle['shelf'],
                        'docs'    => $docs,
                        'type'    => $type,
                        'options' => [
                            'duration' => $durationOverride !== '' ? $durationOverride : null,
                            'examDate' => $examDate !== '' ? $examDate : null,
                            'topic'    => $topic,
                        ],
                    ]);
                    $results[] = [
                        'ok'          => true,
                        'shelf_id'    => $shelfId,
                        'shelf_title' => $topic,
                        'type'        => $type,
                        'link'        => (string) ($res['link'] ?? ''),
                    ];
                } catch (Throwable $e) {
                    $results[] = [
                        'ok'          => false,
                        'shelf_id'    => $shelfId,
                        'shelf_title' => $topic,
                        'type'        => $type,
                        'error'       => $e->getMessage(),
                    ];
                }
            }
        }

        return [
            'results'       => $results,
            'success_count' => count(array_filter($results, static fn (array $r): bool => !empty($r['ok']))),
            'total_count'   => count($results),
        ];
    }

    /**
     * Attach a legacy PDF file sitting on the Node disk to a shelf.
     */
    public function attachLegacyArtifact(int $shelfId, string $fileName, ?int $actorUserId): array
    {
        $shelf = $this->sessionRepo->findShelfById($shelfId);
        if ($shelf === null) {
            throw new ApiException('شلف لرنیتو یافت نشد.', 404, 'NOT_FOUND');
        }
        $loaded = $this->lernitoRepo->loadShelfForCounting($shelfId);
        $shelfRow = $loaded['shelf'];
        if (!is_array($shelfRow) || empty($shelfRow['records_hash'])) {
            throw new ApiException('هش محتوای شلف ثبت نشده است؛ ابتدا شلف‌ها را همگام‌سازی کنید.', 409, 'SHELF_HASH_MISSING');
        }

        $attached = $this->nodeClient->attachLegacyFile(
            (string) $shelfRow['lernito_id'],
            (string) $shelfRow['account'],
            (string) $shelfRow['records_hash'],
            $fileName
        );
        $artifactId = (string) ($attached['artifactId'] ?? '');
        if ($artifactId === '') {
            throw new RuntimeException('سرویس چاپ شناسه فایل برنگرداند.');
        }

        $this->artifactRepo->registerQuestionPdf(
            (string) $shelfRow['lernito_id'],
            $artifactId,
            (string) $shelfRow['records_hash'],
            $actorUserId,
            isset($attached['generatedAt']) ? (string) $attached['generatedAt'] : null,
            (string) $shelfRow['account']
        );

        $this->generatedPdfRepo->upsert([
            'artifact_id'           => $artifactId,
            'shelf_id'              => $shelfId,
            'kind'                  => 'question',
            'display_title'         => (string) ($shelf['name'] ?? ''),
            'file_name'             => (string) ($attached['fileName'] ?? $fileName),
            'size_bytes'            => (int) ($attached['sizeBytes'] ?? 0),
            'sha256'                => $attached['sha256'] ?? null,
            'records_hash'          => (string) $shelfRow['records_hash'],
            'published_to_students' => true,
            'generated_by_user_id'  => $actorUserId,
            'generated_at'          => $attached['generatedAt'] ?? null,
        ]);

        return [
            'artifact_id'  => $artifactId,
            'shelf_id'     => $shelfId,
            'file_name'    => (string) ($attached['fileName'] ?? $fileName),
            'download_url' => '/api/v1/admin/lernito/pdfs/' . rawurlencode($artifactId) . '/download',
        ];
    }

    /**
     * Build lossless Lernito QuestionDoc & AnswerDoc arrays straight from MySQL.
     *
     * @return array{shelf: array<string, mixed>, account: string, records_hash: string, display_name: string, question_docs: array<int, array<string, mixed>>, answer_docs: array<int, array<string, mixed>>}
     */
    private function buildRenderBundle(int $shelfId): array
    {
        $loaded = $this->lernitoRepo->loadShelfForCounting($shelfId);
        $shelfRow = $loaded['shelf'];
        if (!is_array($shelfRow)) {
            throw new RuntimeException('شلف لرنیتو یافت نشد.');
        }

        $records = $loaded['records'];
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (array $r): string => trim((string) ($r['question_lernito_id'] ?? '')), $records),
            static fn (string $v): bool => $v !== ''
        )));

        $pdo = $this->lernitoRepo->getPdo();
        $rowsById = [];
        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare(
                "SELECT lernito_id, question_type, is_multipart, is_descriptive,
                        question_html, choices_json, sub_questions_json,
                        topics_json, answer_key_json, answer_html
                 FROM lernito_questions
                 WHERE lernito_id IN ({$placeholders})"
            );
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rowsById[(string) $row['lernito_id']] = $row;
            }
        }

        $displayName = '';
        if ($this->generatedPdfRepo->hasDisplayNameColumn()) {
            $dnStmt = $pdo->prepare('SELECT display_name FROM lernito_shelves WHERE id = :id LIMIT 1');
            $dnStmt->execute([':id' => $shelfId]);
            $dnVal = $dnStmt->fetchColumn();
            if (is_string($dnVal)) {
                $displayName = trim($dnVal);
            }
        }

        $nodeRecords = [];
        $questionDocs = [];
        $answerDocs = [];

        foreach ($records as $rec) {
            $qid = trim((string) ($rec['question_lernito_id'] ?? ''));
            if ($qid === '') {
                continue;
            }
            $nodeRec = [
                '_id'     => $qid,
                'docType' => (string) ($rec['doc_type'] ?? 'Question'),
            ];
            if (is_array($rec['sub_parts'] ?? null)) {
                $nodeRec['subParts'] = array_values($rec['sub_parts']);
            }
            $nodeRecords[] = $nodeRec;

            $row = $rowsById[$qid] ?? null;
            if (!is_array($row)) {
                continue;
            }

            $choices = $this->decodeJson($row['choices_json'] ?? null);
            $subQuestions = $this->decodeJson($row['sub_questions_json'] ?? null);
            $topics = $this->decodeJson($row['topics_json'] ?? null);
            $answerKey = $this->decodeJson($row['answer_key_json'] ?? null);
            $answerKey = is_array($answerKey) ? $answerKey : null;

            $qDoc = [
                '_id'      => $qid,
                'type'     => (string) ($row['question_type'] ?? 'multipleChoice'),
                'question' => (string) ($row['question_html'] ?? ''),
                'choices'  => is_array($choices) ? $choices : [],
                'topics'   => is_array($topics) ? $topics : [],
            ];
            if (is_array($subQuestions) && $subQuestions !== []) {
                $qDoc['subQuestions'] = $subQuestions;
            }
            $questionDocs[] = $qDoc;

            $aDoc = $qDoc;
            $aDoc['answer'] = $row['answer_html'] ?? '';
            if (is_array($answerKey) && array_key_exists('answer', $answerKey) && is_int($answerKey['answer'])) {
                // Convert 0-based stored index back to Lernito's 1-based answerKey for Node renderer
                $aDoc['answerKey'] = $answerKey['answer'] + 1;
            }
            if (is_array($aDoc['subQuestions'] ?? null)) {
                $ansSubs = is_array($answerKey['sub_questions'] ?? null) ? $answerKey['sub_questions'] : [];
                $mergedSubs = [];
                foreach ($aDoc['subQuestions'] as $idx => $sub) {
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
                $aDoc['subQuestions'] = $mergedSubs;
            }
            $answerDocs[] = $aDoc;
        }

        return [
            'shelf' => [
                '_id'     => (string) ($shelfRow['lernito_id'] ?? ''),
                'name'    => (string) ($shelfRow['name'] ?? ''),
                'records' => $nodeRecords,
            ],
            'account'       => (string) ($shelfRow['account'] ?? ''),
            'records_hash'  => (string) ($shelfRow['records_hash'] ?? ''),
            'display_name'  => $displayName,
            'question_docs' => $questionDocs,
            'answer_docs'   => $answerDocs,
        ];
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array{id: int, name: string}>
     */
    private function loadStudentsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $pdo = $this->lernitoRepo->getPdo();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, name FROM students WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id'   => (int) $row['id'],
                'name' => trim((string) ($row['name'] ?? '')),
            ];
        }
        return $out;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeTypes(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            return ['question'];
        }
        $valid = [];
        foreach ($raw as $t) {
            if ($t === 'question' || $t === 'answersheet') {
                $valid[$t] = $t;
            }
        }
        return $valid !== [] ? array_values($valid) : ['question'];
    }

    /**
     * @param array<string, mixed> $parts
     */
    private function computeCacheKey(array $parts): string
    {
        return hash('sha256', (string) json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function decodeJson(mixed $raw): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        return json_decode((string) $raw, true);
    }
}
