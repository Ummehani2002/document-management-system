<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Microsoft-DMS style document properties: persist Reference + Subject on upload.
 */
class DocumentMetaService
{
    public const REVIEW_MIN_CONFIDENCE = 0.75;

    /**
     * @return array{reference_no:string, subject:string, revision_no?:string}
     */
    public static function displayFor(Document $document): array
    {
        $storedRef = self::normalizeStored((string) ($document->reference_no ?? ''));
        $storedSubject = self::normalizeStored((string) ($document->subject ?? ''));

        if ($document->metaLocksAutoMeta()) {
            return [
                'reference_no' => $storedRef ?? '—',
                'revision_no' => self::normalizeStored((string) ($document->revision_no ?? '')) ?? '—',
                'subject' => $storedSubject ?? '—',
            ];
        }

        try {
            self::rereadEmployerInstructionPage($document);
            self::rereadBlankMaterialSubject($document);
            $document->refresh();
            $storedRef = self::normalizeStored((string) ($document->reference_no ?? ''));
            $storedSubject = self::normalizeStored((string) ($document->subject ?? ''));
            self::repairStoredFolder($document);
            [$storedRef, $storedSubject] = self::repairStoredMeta($document, $storedRef, $storedSubject);
        } catch (\Throwable $e) {
            self::reportQuietly($e);
        }

        $revision = self::rememberRevision($document, $storedRef);

        // Blank Reference and/or Subject: seed from filename / Material: in stored OCR.
        if (($storedRef === null || $storedSubject === null) && ! $document->metaIsManuallyReviewed()) {
            try {
                $fromName = DocumentFilenameParser::extractReferenceAndSubject(
                    $document->ocr_text,
                    (string) $document->file_name
                );
                $dirtySeed = false;
                if ($storedRef === null) {
                    $nameRef = self::normalizeStored((string) ($fromName['reference_no'] ?? ''));
                    if ($nameRef !== null
                        && ! preg_match('/-WTRAN-|-EMPI-/i', $nameRef)
                        && ! DocumentFilenameParser::looksLikeContractReference($nameRef)) {
                        $document->reference_no = mb_substr($nameRef, 0, 255);
                        $storedRef = $nameRef;
                        $dirtySeed = true;
                    }
                }
                if ($storedSubject === null) {
                    $nameSubject = self::normalizeStored((string) ($fromName['subject'] ?? ''));
                    if ($nameSubject === null || DocumentFilenameParser::isUnusableSubject($nameSubject)) {
                        $nameSubject = self::normalizeStored(
                            DocumentFilenameParser::subjectFromMaterialField((string) ($document->ocr_text ?? ''))
                        );
                    }
                    if ($nameSubject !== null && ! DocumentFilenameParser::isUnusableSubject($nameSubject)) {
                        $document->subject = mb_substr($nameSubject, 0, 1000);
                        $storedSubject = $nameSubject;
                        $dirtySeed = true;
                    }
                }
                if ($dirtySeed && $document->exists) {
                    $document->save();
                }
            } catch (\Throwable $e) {
                self::reportQuietly($e);
            }
        }

        if ($storedRef !== null && $storedSubject !== null) {
            return [
                'reference_no' => $storedRef,
                'revision_no' => $revision,
                'subject' => $storedSubject,
            ];
        }

        try {
        $parsed = DocumentFilenameParser::extractReferenceAndSubject(
            $document->ocr_text,
            (string) $document->file_name
        );
        } catch (\Throwable $e) {
            self::reportQuietly($e);
            $parsed = ['reference_no' => '—', 'subject' => '—'];
        }

        $reference = $storedRef ?? ($parsed['reference_no'] ?? '—');
        $subject = $storedSubject ?? ($parsed['subject'] ?? '—');
        if (($subject === '—' || $subject === '' || DocumentFilenameParser::isUnusableSubject($subject))
            && ! $document->metaIsManuallyReviewed()) {
            $nameOnly = DocumentFilenameParser::extractReferenceAndSubject(null, (string) $document->file_name);
            $nameSubject = self::normalizeStored((string) ($nameOnly['subject'] ?? ''));
            if ($nameSubject !== null && ! DocumentFilenameParser::isUnusableSubject($nameSubject)) {
                $subject = $nameSubject;
                $document->subject = mb_substr($nameSubject, 0, 1000);
                if ($document->exists) {
                    try {
                        $document->save();
                    } catch (\Throwable $e) {
                        self::reportQuietly($e);
                    }
                }
            }
        }

        return [
            'reference_no' => $reference,
            'revision_no' => self::rememberRevision($document, $reference === '—' ? null : $reference),
            'subject' => $subject === '' ? '—' : $subject,
        ];
    }

    /**
     * The saved text can be an earlier read that kept the mail number.
     * Open the PDF once and keep the first page when it has the reference-number field.
     */
    private static function rereadEmployerInstructionPage(Document $document): void
    {
        if ($document->folder_locked || ! $document->exists || $document->metaLocksAutoMeta()) {
            return;
        }
        if (! preg_match('/\.pdf$/i', (string) $document->file_name)) {
            return;
        }
        if (self::$employerPageRereads >= 4) {
            return;
        }

        $ocr = (string) $document->ocr_text;
        if (preg_match('/REFERENCE\s+NUMBER/i', $ocr)) {
            return;
        }

        $ref = (string) $document->reference_no;
        $isMailNumber = (bool) preg_match('/-EMPI-/i', $ref);
        $mentionsMail = (bool) preg_match('/MAIL\s+(?:TYPE|NUMBER)/i', $ocr);
        $filedAsInspection = strcasecmp((string) $document->document_type, 'Work Inspection') === 0
            && (bool) preg_match('/\b(?:EMI|EI)\b|INSTRUCTION/i', (string) $document->file_name);
        $badReference = (bool) preg_match('/(?:^|[-_])(?:OPERATION|HARDSCAPE|SOFTSCAPE|MANUAL|MAINTENANCE|PACKAGE|SIGNAGE|PREQUALIFICATION)(?:$|[-_])|aconex|\.html?$|^https?:/i', $ref);
        $subjectBlank = trim((string) $document->subject) === '';
        if (! $isMailNumber && ! $mentionsMail && ! $filedAsInspection && ! $badReference && ! $subjectBlank) {
            return;
        }

        $cacheKey = 'dms-ei-reread:'.$document->id.':'.substr(sha1($ocr), 0, 12);
        if (! Cache::add($cacheKey, 1, now()->addHours(12))) {
            return;
        }

        $location = DocumentLocationResolver::resolve((string) $document->file_path);
        if ($location === null) {
            Cache::forget($cacheKey);

            return;
        }

        self::$employerPageRereads++;
        $tempPath = null;
        try {
            if ($location['source'] === 'file') {
                $pdfPath = $location['path'];
            } else {
                $tempPath = tempnam(sys_get_temp_dir(), 'dms_ei_').'.pdf';
                file_put_contents($tempPath, Storage::disk($location['disk'])->get($location['path']));
                $pdfPath = $tempPath;
            }

            $useful = '/REFERENCE\s+NUMBER|MAIL\s+TYPE|EMPLOYER\'?S?\s+INSTRUCTION|DOC(?:UMENT)?\s*(?:NO\.?|NUMBER)|OPERATION\s+AND\s+MAINTENANCE|PRE[\s\-]*QUALIF/i';
            $reader = app(PdfFirstPageOcrService::class);
            $fresh = trim($reader->extractTextForClassification($pdfPath));
            if (! preg_match($useful, $fresh)) {
                $alt = trim($reader->extractFirstPageText($pdfPath));
                if (preg_match($useful, $alt)) {
                    $fresh = $alt;
                }
            }
            if (! preg_match($useful, $fresh)) {
                return;
            }

            $document->ocr_text = mb_substr($fresh, 0, 50000);
            $document->save();
        } catch (\Throwable $e) {
            self::reportQuietly($e);
        } finally {
            if ($tempPath !== null && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private static int $employerPageRereads = 0;

    private static int $materialPageRereads = 0;

    /**
     * Material Submittal / Approval with blank Subject: re-read the PDF via vision
     * so Material: (e.g. Steel Reinforcement) fills Document Subject on Search load.
     */
    private static function rereadBlankMaterialSubject(Document $document): void
    {
        if (! $document->exists || $document->metaLocksAutoMeta() || $document->metaIsManuallyReviewed()) {
            return;
        }
        if (self::$materialPageRereads >= 2) {
            return;
        }
        if (! preg_match('/\.pdf$/i', (string) $document->file_name)) {
            return;
        }

        $subject = trim((string) ($document->subject ?? ''));
        $subjectBlank = $subject === '' || $subject === '—'
            || DocumentFilenameParser::isUnusableSubject($subject)
            || DocumentFilenameParser::looksLikeContractTitleSubject($subject);
        if (! $subjectBlank) {
            return;
        }

        $file = (string) $document->file_name;
        $type = (string) ($document->document_type ?? '');
        $ocr = (string) ($document->ocr_text ?? '');
        $looksMat = (bool) preg_match('/(?:^|[-_\/])MAT(?:[-_\/]|$)/i', $file)
            || strcasecmp($type, 'Material Submittal') === 0
            || (bool) preg_match('/MATERIAL\s+(?:SUBMITTAL|APPROVAL)/i', $ocr);
        if (! $looksMat) {
            return;
        }

        // Already have Material: in OCR — repairStoredMeta / seed will use it; no vision needed.
        if (DocumentFilenameParser::subjectFromMaterialField($ocr) !== '') {
            return;
        }

        $vision = app(FormFieldVisionExtractor::class);
        if (! $vision->enabled()) {
            return;
        }

        $cacheKey = 'dms-mat-subject-reread:'.$document->id;
        if (! Cache::add($cacheKey, 1, now()->addMinutes(20))) {
            return;
        }

        $location = DocumentLocationResolver::resolve((string) $document->file_path);
        if ($location === null) {
            Cache::forget($cacheKey);

            return;
        }

        self::$materialPageRereads++;
        $tempPath = null;
        try {
            if ($location['source'] === 'file') {
                $pdfPath = $location['path'];
            } else {
                $tempPath = tempnam(sys_get_temp_dir(), 'dms_mat_').'.pdf';
                file_put_contents($tempPath, Storage::disk($location['disk'])->get($location['path']));
                $pdfPath = $tempPath;
            }

            $pageText = '';
            try {
                $pageText = trim(app(PdfFirstPageOcrService::class)->extractTextForClassification($pdfPath));
            } catch (\Throwable) {
                $pageText = '';
            }

            $ai = $vision->extractFromPdfPath($pdfPath, $pageText !== '' ? $pageText : null);
            if (! is_array($ai)) {
                Cache::forget($cacheKey);

                return;
            }

            $synced = app(self::class)->syncFromAiResult($document->fresh(), $ai);
            $filled = self::normalizeStored((string) ($synced['subject'] ?? ''));
            if ($filled === null
                || DocumentFilenameParser::isUnusableSubject($filled)
                || DocumentFilenameParser::looksLikeContractTitleSubject($filled)) {
                Cache::forget($cacheKey);

                return;
            }

            // Keep cache so we do not re-bill vision every Search refresh.
            Cache::put($cacheKey, 1, now()->addHours(12));
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);
            self::reportQuietly($e);
        } finally {
            if ($tempPath !== null && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Settle the folder from the first-page text. The filename is not used.
     */
    private static function repairStoredFolder(Document $document): void
    {
        if ($document->folder_locked || ! $document->exists) {
            return;
        }

        $fileName = (string) $document->file_name;
        $currentType = (string) ($document->document_type ?? '');

        // CVI register misfiled as Engineers Instruction — fix even when AI meta is locked.
        if (preg_match('/(?:^|[-_\/])CVI(?:[-_\/]|$)/i', $fileName)
            && strcasecmp($currentType, 'Engineers Instruction') === 0
            && ! $document->metaIsManuallyReviewed()) {
            try {
                app(DocumentReclassificationService::class)->moveToCategory(
                    $document,
                    'Confirmation Of Verbal Instruction',
                    'repair'
                );
                $document->refresh();
            } catch (\Throwable $e) {
                self::reportQuietly($e);
                try {
                    $document->document_type = 'Confirmation Of Verbal Instruction';
                    $document->save();
                } catch (\Throwable $e2) {
                    self::reportQuietly($e2);
                }
            }

            return;
        }

        if ($document->metaLocksAutoMeta()) {
            return;
        }

        $ocr = trim((string) $document->ocr_text);
        if ($ocr === '') {
            return;
        }
        $storedRef = trim((string) ($document->reference_no ?? ''));
        if ($storedRef !== '' && $storedRef !== '—' && ! str_contains($ocr, $storedRef)) {
            $ocr .= "\nRef. No: ".$storedRef;
        }

        $folder = (string) (DocumentFilenameParser::classifyForAutomation(
            $fileName,
            $ocr
        )['document_category'] ?? 'Other');
        if ($folder === '' || $folder === 'Other' || $folder === (string) $document->document_type) {
            return;
        }

        try {
            $document->document_type = $folder;
            $document->save();
        } catch (\Throwable $e) {
            self::reportQuietly($e);
        }
    }

    /**
     * Fix a bad stored subject, and lengthen a short reference from the filename.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function repairStoredMeta(Document $document, ?string $storedRef, ?string $storedSubject): array
    {
        if ($document->metaLocksAutoMeta()) {
            return [$storedRef, $storedSubject];
        }

        $dirty = false;
        if ($storedSubject !== null) {
            $trimmedSubject = self::normalizeStored(DocumentFilenameParser::cleanDisplayedSubject(
                DocumentFilenameParser::stripTrailingFormLabels($storedSubject),
                (string) $document->file_name
            ));
            if ($trimmedSubject !== $storedSubject) {
                if ($trimmedSubject !== null && ! DocumentFilenameParser::isUnusableSubject($trimmedSubject)) {
                    $document->subject = mb_substr($trimmedSubject, 0, 1000);
                    $storedSubject = $trimmedSubject;
                } else {
                    $document->subject = null;
                    $storedSubject = null;
                }
                $dirty = true;
            }
        }

        $subjectNeedsRepair = $storedSubject === null
            || DocumentFilenameParser::isUnusableSubject($storedSubject)
            || DocumentFilenameParser::looksLikeContractTitleSubject($storedSubject)
            || DocumentFilenameParser::looksLikeStampAnnotationSubject($storedSubject);
        $fileName = (string) $document->file_name;
        $mailWorkflowRef = $storedRef !== null && (bool) preg_match('/-WTRAN-|-EMPI-/i', $storedRef);
        $contractRefMistaken = $storedRef !== null && DocumentFilenameParser::looksLikeContractReference($storedRef);
        $secondarySubmittalRef = $storedRef !== null
            && DocumentFilenameParser::looksLikeSecondarySubmittalReference($storedRef)
            && (bool) preg_match('/(?:^|[-_\/])(?:MIR|WIR|RFI|NCR)(?:[-_\/]|$)/i', $fileName);

        // Replace WTRAN / Contract Ref / linked MS- Ref with the real document Ref. No.
        if ($mailWorkflowRef || $contractRefMistaken || $secondarySubmittalRef || $subjectNeedsRepair || $storedRef === null) {
            $fromName = DocumentFilenameParser::extractReferenceAndSubject(
                trim((string) $document->ocr_text) !== '' ? $document->ocr_text : null,
                $fileName
            );
            $nameRef = self::normalizeStored((string) ($fromName['reference_no'] ?? ''));
            if ($nameRef !== null
                && ! preg_match('/-WTRAN-|-EMPI-/i', $nameRef)
                && ! DocumentFilenameParser::looksLikeContractReference($nameRef)
                && ! ($secondarySubmittalRef && DocumentFilenameParser::looksLikeSecondarySubmittalReference($nameRef))
                && ($mailWorkflowRef
                    || $contractRefMistaken
                    || $secondarySubmittalRef
                    || $storedRef === null
                    || DocumentFilenameParser::referenceExtends((string) $storedRef, $nameRef))) {
                $document->reference_no = mb_substr($nameRef, 0, 255);
                $storedRef = $nameRef;
                $dirty = true;
                $mailWorkflowRef = false;
                $contractRefMistaken = false;
                $secondarySubmittalRef = false;
            }
            if ($subjectNeedsRepair) {
                $nameSubject = self::normalizeStored((string) ($fromName['subject'] ?? ''));
                if ($nameSubject !== null && ! DocumentFilenameParser::isUnusableSubject($nameSubject)) {
                    $document->subject = mb_substr($nameSubject, 0, 1000);
                    $storedSubject = $nameSubject;
                    $dirty = true;
                    $subjectNeedsRepair = false;
                }
            }
        }

        // Re-parse page + filename for non-reviewed rows so truncated / sibling /
        // Subject-* codes and junk title-block subjects are corrected on list view.
        $pageText = trim((string) $document->ocr_text);
        if ($pageText !== '') {
            $fromPage = DocumentFilenameParser::extractReferenceAndSubject($pageText, $fileName);
            $pageRef = self::normalizeStored((string) ($fromPage['reference_no'] ?? ''));
            $pageSubject = self::normalizeStored((string) ($fromPage['subject'] ?? ''));
            if ($pageRef !== null
                && $pageRef !== $storedRef
                && ! preg_match('/-WTRAN-|-EMPI-/i', $pageRef)
                && ! ($storedRef !== null && preg_match('/-EMI-/i', $storedRef) && ! preg_match('/-EMI-/i', $pageRef))) {
                $document->reference_no = mb_substr($pageRef, 0, 255);
                $storedRef = $pageRef;
                $dirty = true;
            }
            // Do not replace a good filename Title/Subject with Project-header junk from page text.
            if ($pageSubject !== null
                && ! DocumentFilenameParser::isUnusableSubject($pageSubject)
                && ! DocumentFilenameParser::looksLikeContractTitleSubject($pageSubject)
                && $pageSubject !== $storedSubject
                && ($storedSubject === null
                    || DocumentFilenameParser::isUnusableSubject($storedSubject)
                    || DocumentFilenameParser::looksLikeContractTitleSubject($storedSubject))) {
                $document->subject = mb_substr($pageSubject, 0, 1000);
                $storedSubject = $pageSubject;
                $dirty = true;
                $subjectNeedsRepair = false;
            }
        }

        // Shop drawing: AI/empty-OCR often keeps a sibling or prompt-example Drawing No
        // (e.g. PSE1008-WIM-…) while the uploaded file is EHLD-PSE-SD-…. Filename wins.
        if ($storedRef !== null
            && preg_match('/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/i', $fileName)) {
            $nameRef = self::normalizeStored((string) (
                DocumentFilenameParser::extractReferenceAndSubject(null, $fileName)['reference_no'] ?? ''
            ));
            if ($nameRef !== null
                && ! DocumentFilenameParser::referencesDifferOnlyByOcrConfusion($storedRef, $nameRef)
                && ! DocumentFilenameParser::referencesAreSameDocument($storedRef, $nameRef)
                && ! DocumentFilenameParser::referenceExtends($storedRef, $nameRef)
                && ! DocumentFilenameParser::referenceExtends($nameRef, $storedRef)) {
                $document->reference_no = mb_substr($nameRef, 0, 255);
                $storedRef = $nameRef;
                $dirty = true;
            }
        }

        // Material Submittal / Approval: replace Contract Title Subject with Material: name.
        if ($subjectNeedsRepair || ($storedSubject !== null && DocumentFilenameParser::looksLikeContractTitleSubject($storedSubject))) {
            $fromMaterial = self::normalizeStored(
                DocumentFilenameParser::subjectFromMaterialField((string) ($document->ocr_text ?? ''))
            );
            if ($fromMaterial !== null && ! DocumentFilenameParser::isUnusableSubject($fromMaterial)) {
                $document->subject = mb_substr($fromMaterial, 0, 1000);
                $storedSubject = $fromMaterial;
                $dirty = true;
                $subjectNeedsRepair = false;
            } elseif ($storedSubject !== null && DocumentFilenameParser::looksLikeContractTitleSubject($storedSubject)) {
                $document->subject = null;
                $storedSubject = null;
                $dirty = true;
                $subjectNeedsRepair = true;
            }
        }

        if ($subjectNeedsRepair) {
            $parsed = DocumentFilenameParser::extractReferenceAndSubject(
                $document->ocr_text,
                $fileName
            );
            $repaired = self::normalizeStored((string) ($parsed['subject'] ?? ''));
            if ($repaired !== null && ! DocumentFilenameParser::isUnusableSubject($repaired)) {
                $document->subject = mb_substr($repaired, 0, 1000);
                $storedSubject = $repaired;
                $dirty = true;
            }

            $parsedRef = self::normalizeStored((string) ($parsed['reference_no'] ?? ''));
            if ($storedRef !== null && $parsedRef !== null && DocumentFilenameParser::referenceExtends($storedRef, $parsedRef)) {
                $document->reference_no = mb_substr($parsedRef, 0, 255);
                $storedRef = $parsedRef;
                $dirty = true;
            }
        }

        if ($storedRef !== null && preg_match('/^(.*)-\((\d{2})\)$/', $storedRef, $m) && $m[1] !== '') {
            $storedRef = $m[1];
            $document->reference_no = mb_substr($storedRef, 0, 255);
            $dirty = true;
        }

        if ($dirty && $document->exists) {
            try {
                $document->save();
                self::applyConfidenceFlags($document);
            } catch (\Throwable $e) {
                self::reportQuietly($e);
            }
        }

        return [$storedRef, $storedSubject];
    }

    private static function rememberRevision(Document $document, ?string $reference): string
    {
        if ($document->metaLocksAutoMeta()) {
            return self::normalizeStored((string) ($document->revision_no ?? '')) ?? '—';
        }

        $detected = DocumentFilenameParser::revisionNumber(
            $document->ocr_text,
            (string) $document->file_name,
            (string) ($reference ?? '')
        );
        $stored = self::normalizeStored((string) ($document->revision_no ?? ''));
        if ($detected !== null && $detected !== $stored && $document->exists) {
            try {
                $document->revision_no = $detected;
                $document->save();
            } catch (\Throwable $e) {
                self::reportQuietly($e);
            }
        }

        return $detected ?? $stored ?? '—';
    }

    /**
     * Parse OCR/filename and save Reference + Subject onto the document.
     *
     * @param  array{reference_no?:string, subject?:string}|null  $preferred
     * @return array{reference_no:string, subject:string, revision_no:string, meta_confidence:float, needs_review:bool}
     */
    public function syncFromText(
        Document $document,
        ?string $ocrText = null,
        ?array $preferred = null,
        string $source = 'ocr'
    ): array {
        // OCR/upload must not overwrite complete AI/manual meta. Blank AI Subject may be repaired.
        $subjectEmpty = self::normalizeStored((string) ($document->subject ?? '')) === null;
        if ($document->metaLocksAutoMeta() && ! in_array($source, ['manual', 'ai'], true) && ! $subjectEmpty) {
            return [
                'reference_no' => self::normalizeStored((string) ($document->reference_no ?? '')) ?? '—',
                'revision_no' => self::normalizeStored((string) ($document->revision_no ?? '')) ?? '—',
                'subject' => self::normalizeStored((string) ($document->subject ?? '')) ?? '—',
                'meta_confidence' => (float) ($document->meta_confidence ?? 1.0),
                'needs_review' => (bool) $document->needs_review,
            ];
        }

        $text = $ocrText !== null ? $ocrText : $document->ocr_text;
        $parsed = DocumentFilenameParser::extractReferenceAndSubject(
            $text,
            (string) $document->file_name
        );

        // Hard rule for every upload: labeled Ref. No / Ref: wins over AI guesses.
        $labeledRef = '';
        if (trim((string) $text) !== '') {
            $labeledRef = DocumentFilenameParser::primaryRefNoField((string) $text);
        }
        $preferredRef = self::normalizeStored((string) ($preferred['reference_no'] ?? ''));
        if ($preferredRef !== null && (
            preg_match('/-WTRAN-|-EMPI-/i', $preferredRef)
            || DocumentFilenameParser::looksLikeContractReference($preferredRef)
            || DocumentFilenameParser::looksLikeSecondarySubmittalReference($preferredRef)
        )) {
            $preferredRef = null;
        }
        // Standalone shop drawing: AI sibling Drawing No must not beat the uploaded file register.
        // Filename WIM→WIN OCR slips still lose to the title-block Drawing No.
        $fileName = (string) $document->file_name;
        $nameRef = self::normalizeStored((string) (
            DocumentFilenameParser::extractReferenceAndSubject(null, $fileName)['reference_no'] ?? ''
        ));
        if ($preferredRef !== null && $nameRef !== null
            && preg_match('/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/i', $fileName)
            && ! DocumentFilenameParser::referencesDifferOnlyByOcrConfusion($preferredRef, $nameRef)
            && ! DocumentFilenameParser::referencesAreSameDocument($preferredRef, $nameRef)
            && ! DocumentFilenameParser::referenceExtends($preferredRef, $nameRef)
            && ! DocumentFilenameParser::referenceExtends($nameRef, $preferredRef)) {
            $preferredRef = null;
        }
        if ($labeledRef !== '') {
            $reference = $labeledRef;
        } else {
            $reference = $this->pickValue(
                $preferredRef,
                $parsed['reference_no'] ?? null,
                $document->reference_no
            );
        }
        if (($reference === '—' || $reference === '' || $reference === null)
            && $nameRef !== null
            && preg_match('/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/i', $fileName)) {
            $reference = $nameRef;
        } elseif ($nameRef !== null
            && preg_match('/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/i', $fileName)
            && is_string($reference)
            && $reference !== '—'
            && ! DocumentFilenameParser::referencesDifferOnlyByOcrConfusion($reference, $nameRef)
            && ! DocumentFilenameParser::referencesAreSameDocument($reference, $nameRef)
            && ! DocumentFilenameParser::referenceExtends($reference, $nameRef)
            && ! DocumentFilenameParser::referenceExtends($nameRef, $reference)) {
            $reference = $nameRef;
        }
        $preferredSubject = self::normalizeStored((string) ($preferred['subject'] ?? ''));
        if ($preferredSubject !== null && (
            DocumentFilenameParser::isUnusableSubject($preferredSubject)
            || DocumentFilenameParser::looksLikeContractTitleSubject($preferredSubject)
        )) {
            $preferredSubject = null;
        }
        $subject = $this->pickValue(
            $preferredSubject,
            $parsed['subject'] ?? null,
            $document->subject
        );
        if ($subject === '—'
            || $subject === ''
            || DocumentFilenameParser::isUnusableSubject($subject)
            || DocumentFilenameParser::looksLikeContractTitleSubject((string) $subject)) {
            $fromMaterial = DocumentFilenameParser::subjectFromMaterialField((string) $text);
            if ($fromMaterial !== '') {
                $subject = $fromMaterial;
            } elseif (DocumentFilenameParser::looksLikeContractTitleSubject((string) $subject)) {
                $subject = '—';
            }
        }

        if (preg_match('/^(.*)-\((\d{2})\)$/', $reference, $m) && $m[1] !== '') {
            $reference = $m[1];
        }
        $revision = DocumentFilenameParser::revisionNumber(
            $text,
            (string) $document->file_name,
            $reference
        );

        $document->reference_no = $reference === '—' ? null : mb_substr($reference, 0, 255);
        if ($revision !== null) {
            $document->revision_no = $revision;
        }
        $document->subject = $subject === '—' ? null : mb_substr($subject, 0, 1000);
        $document->meta_source = $source;
        if ($ocrText !== null) {
            $normalized = trim((string) $ocrText);
            $document->ocr_text = $normalized !== '' ? $normalized : $document->ocr_text;
        }

        $confidence = self::scoreMetaConfidence(
            $document,
            $reference,
            $subject,
            (string) ($document->ocr_text ?? $text ?? '')
        );
        $threshold = (float) config('dms.meta_review_min_confidence', self::REVIEW_MIN_CONFIDENCE);
        $document->meta_confidence = round($confidence, 3);
        $document->needs_review = $confidence < $threshold
            || $reference === '—'
            || $subject === '—';
        if ($document->needs_review) {
            $document->meta_reviewed_at = null;
            $document->meta_reviewed_by = null;
        }
        $document->save();

        return [
            'reference_no' => $reference,
            'revision_no' => $revision ?? (self::normalizeStored((string) ($document->revision_no ?? '')) ?? '—'),
            'subject' => $subject,
            'meta_confidence' => (float) $document->meta_confidence,
            'needs_review' => (bool) $document->needs_review,
        ];
    }

    /**
     * Apply AI vision result (preferred) then fill gaps from OCR/filename parse.
     *
     * @param  array{reference_no?:string, subject?:string, ocr_text?:string, folder?:string}  $ai
     * @return array{reference_no:string, subject:string, folder:?string, meta_confidence?:float, needs_review?:bool}
     */
    public function syncFromAiResult(Document $document, array $ai): array
    {
        // Manual review wins; AI may refresh its own previous fill.
        if ($document->metaIsManuallyReviewed()) {
            return [
                'reference_no' => self::normalizeStored((string) ($document->reference_no ?? '')) ?? '—',
                'subject' => self::normalizeStored((string) ($document->subject ?? '')) ?? '—',
                'folder' => null,
                'meta_confidence' => (float) ($document->meta_confidence ?? 1.0),
                'needs_review' => (bool) $document->needs_review,
            ];
        }

        $ocrText = isset($ai['ocr_text']) ? trim((string) $ai['ocr_text']) : null;
        if ($ocrText !== null && $ocrText !== '') {
            $existing = trim((string) ($document->ocr_text ?? ''));
            if ($existing === '' || mb_strlen($ocrText) >= 20) {
                $document->ocr_text = $ocrText;
            }
        }

        $meta = $this->syncFromText($document, $document->ocr_text, [
            'reference_no' => $ai['reference_no'] ?? null,
            'subject' => $ai['subject'] ?? null,
        ], 'ai');

        // Prefer title-block Rev. field over AI revision guesses.
        $pageRev = DocumentFilenameParser::revisionNumber(
            (string) ($document->ocr_text ?? ''),
            (string) $document->file_name,
            (string) ($meta['reference_no'] ?? $document->reference_no ?? '')
        );
        $aiRevision = self::normalizeStored((string) ($ai['revision_no'] ?? ''));
        $chosenRevision = $pageRev ?? $aiRevision;
        if ($chosenRevision !== null && ! $document->metaIsManuallyReviewed()) {
            $document->revision_no = mb_substr($chosenRevision, 0, 16);
            $document->save();
            $meta['revision_no'] = $chosenRevision;
        }

        $folder = trim((string) ($ai['folder'] ?? ''));

        return [
            'reference_no' => $meta['reference_no'],
            'subject' => $meta['subject'],
            'revision_no' => $meta['revision_no'] ?? (self::normalizeStored((string) ($document->revision_no ?? '')) ?? '—'),
            'folder' => $folder !== '' && $folder !== '—' ? $folder : null,
            'meta_confidence' => $meta['meta_confidence'],
            'needs_review' => $meta['needs_review'],
        ];
    }

    /**
     * Persist a human correction and clear the review flag.
     *
     * @param  array{reference_no?:string, revision_no?:string, subject?:string, document_type?:string}  $fields
     * @return array{reference_no:string, revision_no:string, subject:string, document_type:string}
     */
    public function applyManualMeta(Document $document, array $fields, ?int $userId = null): array
    {
        $reference = trim((string) ($fields['reference_no'] ?? $document->reference_no ?? ''));
        $revision = trim((string) ($fields['revision_no'] ?? $document->revision_no ?? ''));
        $subject = trim((string) ($fields['subject'] ?? $document->subject ?? ''));
        $folder = trim((string) ($fields['document_type'] ?? $document->document_type ?? ''));

        if ($reference === '' || $reference === '—') {
            $document->reference_no = null;
        } else {
            $document->reference_no = mb_substr($reference, 0, 255);
        }
        if ($revision === '' || $revision === '—') {
            $document->revision_no = null;
        } else {
            $document->revision_no = mb_substr($revision, 0, 16);
        }
        if ($subject === '' || $subject === '—') {
            $document->subject = null;
        } else {
            $document->subject = mb_substr($subject, 0, 1000);
        }
        if ($folder !== '' && ! $document->folder_locked) {
            $allowed = DocumentFilenameParser::allDocumentTypes();
            foreach ($allowed as $type) {
                if (strcasecmp($type, $folder) === 0) {
                    $document->document_type = $type;
                    break;
                }
            }
        }

        $document->meta_source = 'manual';
        $document->meta_confidence = 1.0;
        $document->needs_review = false;
        $document->meta_reviewed_at = now();
        $document->meta_reviewed_by = $userId ?? Auth::id();
        $document->save();

        return [
            'reference_no' => self::normalizeStored((string) ($document->reference_no ?? '')) ?? '—',
            'revision_no' => self::normalizeStored((string) ($document->revision_no ?? '')) ?? '—',
            'subject' => self::normalizeStored((string) ($document->subject ?? '')) ?? '—',
            'document_type' => (string) $document->document_type,
        ];
    }

    /**
     * Score how trustworthy the extracted reference/subject look.
     */
    public static function scoreMetaConfidence(
        Document $document,
        string $reference,
        string $subject,
        string $ocrText = ''
    ): float {
        $score = 1.0;
        $reference = trim($reference);
        $subject = trim($subject);
        $ocr = trim($ocrText !== '' ? $ocrText : (string) ($document->ocr_text ?? ''));

        if ($reference === '' || $reference === '—') {
            $score -= 0.35;
        }
        if ($subject === '' || $subject === '—') {
            $score -= 0.35;
        }
        if ($subject !== '' && $subject !== '—' && DocumentFilenameParser::isUnusableSubject($subject)) {
            $score -= 0.45;
        }
        if (preg_match('/^Subject(?:[-_].*)?$/i', $reference) || preg_match('/^\d{2}-\d{3,}-/', $reference)) {
            $score -= 0.45;
        }
        if (mb_strlen($ocr) < 40) {
            $score -= 0.25;
        }

        try {
            $classified = DocumentFilenameParser::classifyForAutomation(
                (string) $document->file_name,
                $ocr
            );
            $folderConfidence = (float) ($classified['confidence'] ?? 0);
            $folder = (string) ($classified['document_category'] ?? 'Other');
            if ($folder === 'Other') {
                $score -= 0.2;
            } elseif ($folderConfidence < 0.70) {
                $score -= 0.15;
            }
        } catch (\Throwable) {
            $score -= 0.1;
        }

        if ($subject !== '—' && $subject !== ''
            && preg_match('/DRAWING\s+TITLE|Material\s+Title|Title\s*[\/&]\s*(?:Subject|Description)|Materials?\s+for\s+Inspection/i', $ocr)) {
            $score = max($score, 0.92);
        }
        // Clean page title + register â†’ treat as done; no review nag.
        if ($reference !== '—' && $reference !== ''
            && $subject !== '—' && $subject !== ''
            && ! DocumentFilenameParser::isUnusableSubject($subject)
            && self::looksLikeStrongPageTitle($subject, $ocr)) {
            $score = max($score, 0.95);
        }

        return max(0.0, min(1.0, $score));
    }

    protected static function looksLikeStrongPageTitle(string $subject, string $ocr): bool
    {
        if (preg_match('/DRAWING\s+TITLE|Material\s+Title|Title\s*[\/&]\s*(?:Subject|Description)|Materials?\s+for\s+Inspection|Description\s+of\s+Works/i', $ocr)
            && stripos($ocr, $subject) !== false) {
            return true;
        }

        return (bool) preg_match(
            '/^(?:SHADE\s+STRUCTURE|Material\s+Submittal\s+for|Inspection\s+request\s+for|Method\s+[Ss]tatement)/i',
            $subject
        );
    }

    public static function applyConfidenceFlags(Document $document): void
    {
        if ($document->metaLocksAutoMeta()) {
            return;
        }

        $reference = self::normalizeStored((string) ($document->reference_no ?? '')) ?? '—';
        $subject = self::normalizeStored((string) ($document->subject ?? '')) ?? '—';
        $confidence = self::scoreMetaConfidence($document, $reference, $subject);
        $threshold = (float) config('dms.meta_review_min_confidence', self::REVIEW_MIN_CONFIDENCE);
        $document->meta_confidence = round($confidence, 3);
        $document->needs_review = $confidence < $threshold || $reference === '—' || $subject === '—';
        if ($document->needs_review) {
            $document->meta_reviewed_at = null;
            $document->meta_reviewed_by = null;
        }
        $document->save();
    }

    protected function pickValue(?string $preferred, ?string $parsed, mixed $existing): string
    {
        foreach ([$preferred, $parsed, $existing] as $value) {
            $normalized = self::normalizeStored((string) ($value ?? ''));
            if ($normalized !== null && ! DocumentFilenameParser::isUnusableSubject($normalized)) {
                return $normalized;
            }
        }

        return '—';
    }

    private static function reportQuietly(\Throwable $e): void
    {
        try {
            report($e);
        } catch (\Throwable) {
        }
    }

    protected static function normalizeStored(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || $value === '—') {
            return null;
        }

        return $value;
    }
}

