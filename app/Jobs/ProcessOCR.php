<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\DocumentMetaService;
use App\Services\DocumentReclassificationService;
use App\Services\FormFieldVisionExtractor;
use App\Services\OfficeDocumentTextExtractionService;
use App\Services\PdfFirstPageOcrService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class ProcessOCR implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $documentId;

    /**
     * When true (manual upload), keep the chosen folder — only extract searchable OCR text.
     */
    public bool $preserveFolder;

    public $timeout = 600;

    public function __construct($documentId, bool $preserveFolder = false)
    {
        $this->documentId = $documentId;
        $this->preserveFolder = $preserveFolder;
    }

    /**
     * Fill Reference + Subject (+ folder) from page 1.
     * When OpenAI/Ollama vision is configured, that is the primary path for PDFs.
     */
    public function handle(): void
    {
        // Keep under small Laravel Cloud instance RAM (1024M here OOMs the whole cluster).
        @ini_set('memory_limit', '384M');

        $document = Document::find($this->documentId);

        if (! $document) {
            return;
        }

        $disk = config('filesystems.default');
        if (! Storage::disk($disk)->exists($document->file_path)) {
            \Log::warning('ProcessOCR: file not found', ['path' => $document->file_path]);

            return;
        }

        $tempPath = null;
        try {
            try {
                $ext = strtolower(pathinfo((string) $document->file_name, PATHINFO_EXTENSION));
                if ($ext === '') {
                    $ext = 'tmp';
                }
                $size = (int) Storage::disk($disk)->size($document->file_path);
                $tempPath = tempnam(sys_get_temp_dir(), 'dms_ocr_').'.'.$ext;
                $stream = Storage::disk($disk)->readStream($document->file_path);
                if ($stream === false) {
                    return;
                }
                $out = fopen($tempPath, 'wb');
                if ($out === false) {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }

                    return;
                }
                stream_copy_to_stream($stream, $out);
                fclose($out);
                if (is_resource($stream)) {
                    fclose($stream);
                }

                $visionApplied = false;
                $vision = app(FormFieldVisionExtractor::class);
                $useVision = $ext === 'pdf'
                    && $size > 0
                    && $size <= 20 * 1024 * 1024
                    && ! $document->metaIsManuallyReviewed()
                    && $vision->enabled()
                    && is_file($tempPath);

                // Cheap text layer first — typed Material Submittal Description cells are often already extractable.
                $pageText = '';
                if ($ext === 'pdf') {
                    try {
                        $pageText = trim(app(PdfFirstPageOcrService::class)->extractTextForClassification($tempPath));
                    } catch (\Throwable $e) {
                        $pageText = '';
                    }
                }

                if ($useVision) {
                    // AI reads the page image (and optional text hint). Parser is last-resort only.
                    $ai = $vision->extractFromPdfPath($tempPath, $pageText !== '' ? $pageText : null);
                    if (! is_array($ai)) {
                        \Log::warning('ProcessOCR vision returned null; parser fallback only', [
                            'document_id' => $document->id,
                        ]);
                        $ai = [
                            'folder' => '—',
                            'reference_no' => '—',
                            'subject' => '—',
                            'revision_no' => '—',
                            'ocr_text' => $pageText,
                        ];
                    }

                    $aiSubject = trim((string) ($ai['subject'] ?? ''));
                    $subjectUnusable = $aiSubject === '' || $aiSubject === '—'
                        || \App\Services\DocumentFilenameParser::isUnusableSubject($aiSubject);
                    // Last resort if AI left Subject blank/wrong — Title/Description, then Material:.
                    if ($subjectUnusable) {
                        $fromText = \App\Services\DocumentFilenameParser::extractReferenceAndSubject(
                            $pageText !== '' ? $pageText : null,
                            (string) $document->file_name
                        );
                        $textSubject = trim((string) ($fromText['subject'] ?? ''));
                        if ($textSubject === '' || $textSubject === '—'
                            || \App\Services\DocumentFilenameParser::isUnusableSubject($textSubject)) {
                            $textSubject = \App\Services\DocumentFilenameParser::subjectFromMaterialField(
                                $pageText !== '' ? $pageText : (string) ($ai['ocr_text'] ?? '')
                            );
                        }
                        if ($textSubject !== '' && $textSubject !== '—'
                            && ! \App\Services\DocumentFilenameParser::isUnusableSubject($textSubject)) {
                            $ai['subject'] = $textSubject;
                            \Log::info('ProcessOCR used parser/Material fallback for blank AI subject', [
                                'document_id' => $document->id,
                                'subject' => mb_substr($textSubject, 0, 120),
                            ]);
                            if ($pageText !== '') {
                                $ai['ocr_text'] = trim((string) ($ai['ocr_text'] ?? '')."\n".$pageText."\nMaterial:\n".$textSubject);
                            }
                        }
                    }

                    $fresh = $document->fresh();
                    // Filename -CVI- wins over AI "Engineers Instruction" (title contains Instruction).
                    $aiFolder = trim((string) ($ai['folder'] ?? ''));
                    if (preg_match('/(?:^|[-_\/])CVI(?:[-_\/]|$)/i', (string) $document->file_name)
                        || preg_match('/CONFIRMATION\s+OF\s+VERBAL\s+INSTRUCTION|\bCVI\s*No\.?\b/i', (string) ($ai['ocr_text'] ?? '')."\n".$pageText)) {
                        $ai['folder'] = 'Confirmation Of Verbal Instruction';
                        $aiFolder = 'Confirmation Of Verbal Instruction';
                    }
                    $fromAi = app(DocumentMetaService::class)->syncFromAiResult($fresh, $ai);
                    if (! $this->preserveFolder
                        && ! $fresh->folder_locked
                        && $aiFolder !== ''
                        && $aiFolder !== '—') {
                        app(DocumentReclassificationService::class)->moveToCategory(
                            $fresh->fresh(),
                            $aiFolder !== '' ? $aiFolder : (string) ($fromAi['folder'] ?? ''),
                            'ai'
                        );
                    }
                    $visionApplied = true;
                    \Log::info('ProcessOCR vision page applied', [
                        'document_id' => $document->id,
                        'reference_no' => $fromAi['reference_no'] ?? null,
                        'subject' => mb_substr((string) ($fromAi['subject'] ?? ''), 0, 120),
                        'folder' => $fromAi['folder'] ?? null,
                        'page_text_chars' => strlen($pageText),
                    ]);
                }

                // OCR / embedded text only when vision is not configured (or for Office files).
                // When vision is on, AI owns reference/subject — OCR must not overwrite them.
                if (! $visionApplied && ! $useVision) {
                    $text = '';
                    if ($ext === 'pdf') {
                        $ocr = app(PdfFirstPageOcrService::class);
                        $text = $ocr->extractTextForClassification($tempPath);
                        if (trim($text) === '') {
                            $text = $ocr->extractTextForSearch($tempPath);
                        }
                    } elseif (in_array($ext, ['docx', 'xlsx', 'doc', 'xls'], true)) {
                        $text = app(OfficeDocumentTextExtractionService::class)->extractText($tempPath, $ext);
                    }

                    $existing = trim((string) ($document->ocr_text ?? ''));
                    $text = trim((string) $text);
                    $existingHasMailHeader = (bool) preg_match('/REFERENCE\s+NUMBER|MAIL\s+TYPE|EMPLOYER\'?S?\s+INSTRUCTION/i', $existing);
                    $newHasMailHeader = (bool) preg_match('/REFERENCE\s+NUMBER|MAIL\s+TYPE|EMPLOYER\'?S?\s+INSTRUCTION/i', $text);
                    if ($text === '' && $existing !== '') {
                        $text = $existing;
                    } elseif ($existingHasMailHeader && ! $newHasMailHeader) {
                        $text = $existing;
                    } elseif ($text !== '' && $existing !== '' && strlen($existing) > strlen($text)) {
                        $existingHasSubject = app(PdfFirstPageOcrService::class)
                            ->textYieldsFormSubject($existing);
                        $newHasSubject = app(PdfFirstPageOcrService::class)
                            ->textYieldsFormSubject($text);
                        if ($existingHasSubject && ! $newHasSubject) {
                            $text = $existing;
                        }
                    }

                    $document->update(['ocr_text' => $text !== '' ? $text : null]);
                    if (! $document->fresh()->metaLocksAutoMeta()) {
                        app(DocumentMetaService::class)->syncFromText(
                            $document->fresh(),
                            $text !== '' ? $text : $document->ocr_text,
                            null,
                            'process_ocr'
                        );
                    }
                    \Log::info('ProcessOCR text path used', [
                        'document_id' => $document->id,
                        'chars' => strlen($text),
                    ]);
                }
            } catch (\Throwable $e) {
                \Log::warning('ProcessOCR text extraction failed (folder will use whatever text is already stored)', [
                    'document_id' => $document->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($this->preserveFolder) {
                \Log::info('ProcessOCR skipped folder reclassification (manual upload folder locked)', [
                    'document_id' => $document->id,
                    'document_type' => $document->document_type,
                ]);

                return;
            }

            // AI already chose and moved the folder — do not let OCR reclassify over it.
            if ($visionApplied || strcasecmp((string) ($document->fresh()->meta_source ?? ''), 'ai') === 0) {
                \Log::info('ProcessOCR skipped OCR folder reclassification (AI folder locked)', [
                    'document_id' => $document->id,
                    'document_type' => $document->fresh()->document_type,
                ]);

                return;
            }

            app(DocumentReclassificationService::class)->refineAfterOcr($document->fresh());
        } catch (\Throwable $e) {
            \Log::error('ProcessOCR pipeline failed: '.$e->getMessage(), ['document_id' => $document->id]);
        } finally {
            if ($tempPath && file_exists($tempPath)) {
                @unlink($tempPath);
            }
            gc_collect_cycles();
        }
    }
}
