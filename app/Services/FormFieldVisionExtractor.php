<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Vision LLM extraction of Reference No + Subject (Description/Title) from form page images.
 * Reads page 1 first; retries page 2 when Subject/Ref are on the next sheet
 * (e.g. stamp/comments on page 1, CONSULTANT'S REVIEW Subject on page 2).
 */
class FormFieldVisionExtractor
{
    public function enabled(): bool
    {
        $key = trim((string) config('services.openai.api_key', ''));

        return $key !== '';
    }

    /**
     * Render page 1 (and page 2 when needed) of a local PDF and extract form fields via vision.
     *
     * @return array{folder:string, reference_no:string, subject:string, ocr_text:string}|null
     */
    public function extractFromPdfPath(string $pdfPath, ?string $pageTextHint = null): ?array
    {
        if (! $this->enabled() || ! is_file($pdfPath)) {
            return null;
        }

        $pdfOcr = app(PdfFirstPageOcrService::class);
        $image = $pdfOcr->pageImageBase64($pdfPath, 1);
        if ($image === null) {
            return null;
        }

        $result = $this->extractFromImageBase64($image['base64'], $image['mime'], $pageTextHint, 1);
        if (! $this->needsSecondPage($result, $pageTextHint)) {
            return $result;
        }

        $image2 = $pdfOcr->pageImageBase64($pdfPath, 2);
        if ($image2 === null) {
            return $result;
        }

        $result2 = $this->extractFromImageBase64($image2['base64'], $image2['mime'], $pageTextHint, 2);
        $merged = $this->preferRicherResult($result, $result2);
        if (is_array($merged)) {
            Log::info('FormFieldVisionExtractor used page 2', [
                'page1_subject' => mb_substr((string) ($result['subject'] ?? ''), 0, 80),
                'page2_subject' => mb_substr((string) ($result2['subject'] ?? ''), 0, 80),
                'merged_subject' => mb_substr((string) ($merged['subject'] ?? ''), 0, 120),
                'merged_reference' => $merged['reference_no'] ?? null,
            ]);
        }

        return $merged;
    }

    /**
     * @param  array{folder?:string, reference_no?:string, subject?:string, ocr_text?:string}|null  $result
     */
    protected function needsSecondPage(?array $result, ?string $pageTextHint): bool
    {
        if ($result === null) {
            return true;
        }

        $subject = trim((string) ($result['subject'] ?? ''));
        $reference = trim((string) ($result['reference_no'] ?? ''));
        $subjectBlank = $subject === '' || $subject === '—'
            || DocumentFilenameParser::isUnusableSubject($subject)
            || DocumentFilenameParser::looksLikeContractTitleSubject($subject);
        $referenceBlank = $reference === '' || $reference === '—';
        $blob = (string) $pageTextHint.' '.$subject.' '.$reference.' '.(string) ($result['ocr_text'] ?? '');

        // Aconex/email page 1 is only the attachment cover — real Ref/Subject are on page 2.
        if ($subjectBlank
            || $referenceBlank
            || $this->isMailWorkflowReference($reference)
            || $this->looksLikeMailOrAttachmentCover($blob, $reference)) {
            return true;
        }

        $looksLikeStampCover = (bool) preg_match(
            '/Approved\s+As\s+noted|Not\s+Approved\s*-\s*Resubmit|CONSULTANT\s*\(PM\)\s*COMMENTS|For\s+and\s+on\s+Behalf\s+of/i',
            $blob
        );
        $hintHasPage2Fields = (bool) preg_match(
            '/CONSULTANTS?\s+REVIEW|Submittal\s+Ref|\bSUBJECT\s*:/i',
            (string) $pageTextHint
        );

        return $looksLikeStampCover && ($referenceBlank || $hintHasPage2Fields);
    }

    protected function looksLikeMailOrAttachmentCover(string $blob, string $reference = ''): bool
    {
        if ($this->isMailWorkflowReference($reference)) {
            return true;
        }

        return (bool) preg_match(
            '/\bWTRAN\b|\bEMPI\b|MAIL\s+NUMBER|MAIL\s+TYPE|Aconex|email\s+attachment|Workflow\s+Transmittal|RESPONSE\s+REQUIRED|Document\s+for\s+Review/i',
            $blob
        );
    }

    protected function isMailWorkflowReference(string $reference): bool
    {
        $reference = trim($reference);
        if ($reference === '' || $reference === '—') {
            return false;
        }

        return (bool) preg_match('/-WTRAN-|-EMPI-/i', $reference);
    }

    /**
     * @param  array{folder?:string, reference_no?:string, subject?:string, revision_no?:string, ocr_text?:string}|null  $primary
     * @param  array{folder?:string, reference_no?:string, subject?:string, revision_no?:string, ocr_text?:string}|null  $secondary
     * @return array{folder:string, reference_no:string, subject:string, ocr_text:string}|null
     */
    protected function preferRicherResult(?array $primary, ?array $secondary): ?array
    {
        if ($secondary === null) {
            return $primary;
        }
        if ($primary === null) {
            return $secondary;
        }

        $pick = static function (string $a, string $b): string {
            $a = trim($a);
            $b = trim($b);
            $aBad = $a === '' || $a === '—';
            $bBad = $b === '' || $b === '—';
            if ($aBad && ! $bBad) {
                return $b;
            }
            if (! $aBad && $bBad) {
                return $a;
            }
            if (! $aBad && ! $bBad && mb_strlen($b) > mb_strlen($a) + 8) {
                return $b;
            }

            return $aBad ? '—' : $a;
        };

        $primaryRef = trim((string) ($primary['reference_no'] ?? ''));
        $secondaryRef = trim((string) ($secondary['reference_no'] ?? ''));
        $primarySubject = trim((string) ($primary['subject'] ?? ''));
        $secondarySubject = trim((string) ($secondary['subject'] ?? ''));
        $mailCover = $this->isMailWorkflowReference($primaryRef)
            || $this->looksLikeMailOrAttachmentCover(
                (string) ($primary['ocr_text'] ?? '').' '.$primarySubject.' '.$primaryRef,
                $primaryRef
            );

        // Email/Aconex cover on page 1: always prefer page-2 document Ref/Subject when present.
        if ($mailCover
            && $secondarySubject !== ''
            && $secondarySubject !== '—'
            && ! DocumentFilenameParser::isUnusableSubject($secondarySubject)) {
            $subject = $secondarySubject;
        } else {
            $subject = $pick($primarySubject, $secondarySubject);
            if (($subject === '' || $subject === '—' || DocumentFilenameParser::isUnusableSubject($subject))
                && $secondarySubject !== ''
                && $secondarySubject !== '—'
                && ! DocumentFilenameParser::isUnusableSubject($secondarySubject)) {
                $subject = $secondarySubject;
            }
        }

        if ($this->isMailWorkflowReference($primaryRef)
            && $secondaryRef !== ''
            && $secondaryRef !== '—'
            && ! $this->isMailWorkflowReference($secondaryRef)) {
            $reference = $secondaryRef;
        } elseif ($mailCover
            && $secondaryRef !== ''
            && $secondaryRef !== '—'
            && ! $this->isMailWorkflowReference($secondaryRef)) {
            $reference = $secondaryRef;
        } else {
            $reference = $pick($primaryRef, $secondaryRef);
            if ($this->isMailWorkflowReference($reference)
                && $secondaryRef !== ''
                && $secondaryRef !== '—'
                && ! $this->isMailWorkflowReference($secondaryRef)) {
                $reference = $secondaryRef;
            }
        }
        $revision = $pick((string) ($primary['revision_no'] ?? '—'), (string) ($secondary['revision_no'] ?? '—'));
        $folder = $pick((string) ($primary['folder'] ?? ''), (string) ($secondary['folder'] ?? ''));
        if ($folder === '—' || $folder === 'Other') {
            $alt = trim((string) ($secondary['folder'] ?? ''));
            if ($alt !== '' && $alt !== '—' && $alt !== 'Other') {
                $folder = $alt;
            }
        }

        $ocr = trim(implode("\n", array_filter([
            (string) ($primary['ocr_text'] ?? ''),
            (string) ($secondary['ocr_text'] ?? ''),
        ])));

        return [
            'folder' => $folder !== '' ? $folder : '—',
            'reference_no' => $reference !== '' ? $reference : '—',
            'subject' => $subject !== '' ? $subject : '—',
            'revision_no' => $revision !== '' ? $revision : '—',
            'ocr_text' => $ocr,
        ];
    }

    /**
     * @return array{folder:string, reference_no:string, subject:string, ocr_text:string}|null
     */
    public function extractFromImageBase64(
        string $base64,
        string $mime = 'image/jpeg',
        ?string $pageTextHint = null,
        int $pageNumber = 1
    ): ?array {
        if (! $this->enabled()) {
            return null;
        }

        $base64 = preg_replace('/^data:[^;]+;base64,/', '', trim($base64)) ?? trim($base64);
        if ($base64 === '' || strlen($base64) < 100) {
            return null;
        }

        $mime = strtolower(trim($mime));
        if (! in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true)) {
            $mime = 'image/jpeg';
        }

        $model = (string) config('services.openai.vision_model', 'gpt-4o-mini');
        $baseUrl = rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/');
        $apiKey = (string) config('services.openai.api_key');
        $folderChoices = implode(', ', DocumentFilenameParser::allDocumentTypes());
        $hint = trim((string) $pageTextHint);
        if (mb_strlen($hint) > 3500) {
            $hint = mb_substr($hint, 0, 3500);
        }
        $hintBlock = $hint !== ''
            ? "\n\nOptional text extract from early pages (use to find labels like Title / Subject, Subject, Submittal Ref, or Description; still verify against the image):\n\"\"\"\n{$hint}\n\"\"\"\n"
            : '';
        $pageLabel = max(1, $pageNumber);

        $prompt = <<<PROMPT
You are an AI vision reader for page {$pageLabel} of a construction document for a Document Management System.
Some packets put only stamps/comments on page 1 and put Submittal Ref + Subject on page 2 (CONSULTANT'S REVIEW). Read THIS page image.
You decide Reference, Subject/Description, Revision, and Folder from the form image (AI first — not filename guessing).{$hintBlock}

Return ONLY valid JSON with these keys:
{
  "folder": "one folder name from this exact list: {$folderChoices}",
  "reference_no": "ALWAYS the form field labeled Ref. No / Ref No / Reference No / Ref: when present. Otherwise Document No / Doc Trans No / Drawing Number / Aconex Ref / NCR Ref No. Never Contract Ref, Material Submittal Ref, MAIL NUMBER, or WTRAN.",
  "description": "Value of Description / Material Title / Materials for Inspection / Description of Works / Drawing Title (material or works text only). Empty string if missing.",
  "title": "Value of Title / Subject or Title / Description or Subject line. Empty string if missing.",
  "material": "Value of the Material: field only (example: Steel Reinforcement). Empty string if missing.",
  "contract_title": "Value of Contract Title exactly as printed (join wrapped lines). Example: DHE-I-080-Dubai Hills Estate Development PA07 & PA13 Public Realm & Landscaping Works. Empty string if missing.",
  "subject": "Best single Subject line (see rules). Must not be empty if description, title, material, or contract_title has text.",
  "revision_no": "Value of the Rev. / Rev / Revision field in the title block only (example: 03). Empty string if missing. NEVER invent 00."
}

Rules for folder (choose exactly one from the list):
- A correspondence letter has DATE, Ref / REFERENCE, FROM, TO and SUBJECT, and usually opens with "Dear Sir". File it as Incoming Or Outgoing Letter.
- Do not choose Material Submittal because the subject or the letter talks about material submittals. Material Submittal is only the submittal form itself (Material Title, Type of Submittal).
- Do not choose Engineers Instruction because the company name contains Engineering or the signatory is "Eng.". Engineers Instruction is only when the document title or MAIL TYPE is an Employer's Instruction or Engineer's Instruction.
- MAIL TYPE "Employers Instruction" or "Employer's Instruction", or a title that starts with Employer's Instruction / Engineers Instruction → Engineers Instruction. The word Instruction by itself is not a work inspection.
- Confirmation of Verbal Instruction / CVI / CVI No. → Confirmation Of Verbal Instruction. NEVER Engineers Instruction (even though the title contains "Instruction").
- Use Work Inspection only when the form title is WORK INSPECTION REQUEST or INSPECTION REQUEST.
- MATERIAL INSPECTION REQUEST / MIR → Material Inspection Request
- MATERIAL SUBMITTAL / MAT → Material Submittal
- METHOD STATEMENT → Method Statement
- SHOP DRAWING → Shop Drawing
- RFI / Request for Information / Request For Information form → Request For Information
- NCR / NON-CONFORMANCE REPORT → NCR
- INTERNAL MEMO → Internal Memo
- If unsure, pick the closest list value.

Rules for reference_no (EVERY document type — same rule always):
- FIRST look for a field labeled exactly: Ref. No / Ref No / Ref. No. / Reference No / Reference No. / Ref:
- If that field exists, reference_no MUST be its value. Examples: MIR-TWR-LS-049, PSE20241028-EHV-SD-HLS-0004, 700478-P2-S-LTR-0245, PSE20241019-PRS-MAT-HLS-0001.
- NEVER use these instead of Ref. No / Reference No: Contract Ref, APPROVAL Reference, Material Submittal Ref. No, Materials Approval Submittal Ref, Project No, Project, MAIL NUMBER, WTRAN, EMPI, Drawing No table rows (when Ref. No exists), BoQ References.
- Only if Ref. No / Ref: is missing, fall back in order: Document No / Doc Trans No / NCR Ref No / Aconex Ref / Drawing Number / Computer File Reference Number (strip .DWG) / Submittal Ref.
- Letters: Ref: 700478-P2-S-LTR-0245 — NOT Contract Ref ALJADA/MWC/519.
- MIR: Ref. No MIR-TWR-LS-049 — NOT Material Submittal Ref MS-TWR-ARCH-194.
- Shop Drawing Submittal: header Ref. No — NOT table DRAWING NO.
- Email/Aconex cover: never WTRAN/EMPI; use attachment Document No when that is the filed document.
- Material Submittal without Ref. No: Document No / Doc Trans No only.
- Standalone drawing sheet without Ref. No: Drawing Number or Computer File Reference from THIS sheet's title block only (example: PSE1008-WIM-SD-CL-DI-08). NEVER a sibling Drawing No from a key plan, revision cloud, or related-drawings list (example: PEE1006-WIM-SD-CL-048). NEVER invent WIN when the title block shows WIM — M and N are easy to confuse; copy Drawing No characters exactly.
- revision_no MUST be the title-block field labeled Rev. / Rev / Revision next to Drawing No (example: 03). NEVER a revision from related drawings, NEVER filename guess alone when Rev. is visible, NEVER blank-filled as 00.

Rules for description / title / contract_title / subject (EVERY document type):
- Always fill the separate keys when those labels exist on THIS page. Read by FIELD NAME.
- CONSULTANT'S REVIEW header tables: title AND subject MUST be the Subject row (example: "Sewerage Network General Layout Plan for Frond K"). Project / Contract rows are NOT subject.
- Stamp-only pages (STATUS Approved / Approved As noted / signatures) often have no Subject — leave subject empty rather than inventing one.
- On grid/table forms the VALUE is often in the cell UNDER or BESIDE the label. Read both layouts.
- description = Description / Material Title / Drawing Title / Method Statement Title / Materials for Inspection / Description of Works (NOT Project / Client).
- title = Title / Subject, Title & Description, Title / Description, Subject line, or Shop Drawing(s) Number & Title value.
- contract_title = Contract Title value only (NOT Contract No).
- subject = DMS Subject. Prefer title (Title / Subject / Number & Title), then description, then material (Material: field). Do NOT use contract_title as subject for Material Submittal / Material Approval.
- If Subject / Title / Description are all empty, subject MUST be the Material: field when present (example: Steel Reinforcement).
- Shop Drawing Submittal: title AND subject MUST be the value of "Shop Drawing(s) Number & Title" (example: "Shop Drawings for Hardscape Shade Structure Layouts"). NEVER use a table TITLE cell like "Shade Structure Layout Sheet 01". NEVER use DRAWING NO as subject.
- Standalone shop drawing title block: title AND subject MUST be DRAWING TITLE (join wrapped lines; example: "EXISTING GROUND LEVEL LAYOUT SHEET 01"). NEVER use PROJECT name (example: "Eden Hills Luxury Villas Development"), client, consultant, or computer file name as subject.
- MATERIAL APPROVAL forms: reference_no MUST be Reference No. (example: PSE20241019-PRS-MAT-HLS-0001). NEVER APPROVAL Reference (J384-ECC-MAR-STR-00). subject MUST be the material name from Material: (example: Steel Reinforcement). NEVER "MATERIAL APPROVAL", NEVER Contract Title / PROJECT line (WASL GATE… / JOURI HILLS SUPPLY & INSTALLATION…), NEVER Manufacturer.
- For NCR / NON-CONFORMANCE REPORT: title AND subject MUST be the Title / Subject cell (example: "Pouring substandard/rejected concrete for precast stormwater/drainage gullies"). NEVER use Project, Client, Consultant, or Contractor as subject.
- For MATERIAL SUBMITTAL: subject MUST be the material name — Description column / Material Title / Material Description / Material: (examples: "Material Submittal for 16 MM Compression fittings 600 series", "Steel Reinforcement", "uPVC Pipes & Fittings"). NEVER Contract Title, NEVER project codes + JOURI HILLS / SUPPLY & INSTALLATION lines (example: "MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE"). Stop Description before Manu/Supplier. Do NOT prefix reference_no with SERIES.
- NEVER put Project / Client / Consultant / Contractor values into title, description, or subject.
- NEVER put footer labels in subject (Raised By, Action Required, For Approval).
- NEVER put the form/folder name alone in subject (Material Submittal, NCR, RFI, Employer Instruction (EI) Form, …).
- Employer's / Engineers Instruction (General Information table): title AND subject MUST be the Subject row value (example: "Instruction to Commence Layerworks to walkways, pathways and decking areas"). NEVER use "Employer Instruction (EI) Form", Project Name, Contract Name, or Aconex Ref as subject. reference_no MUST be Aconex Ref when present (example: 1TB02012-012C20-AMA-EMI-CM-0002).
- Confirmation of Verbal Instruction (CVI): folder MUST be Confirmation Of Verbal Instruction. reference_no MUST be CVI No. (example: PSE20241002-SOKOON-CVI-011). title AND subject MUST be the Subject line (example: "Additional of Trees in K006 Podium Level"). NEVER stamp/cloud text like "39 ADDITIONAL TREES IN K006 FF". NEVER Engineers Instruction.
- Never leave subject/title/description empty when Title / Subject or Description text is visible.
- NEVER use DRAWING NO. table rows as title/subject on RFI / correspondence / Shop Drawing Submittal.
- NEVER paste long body paragraphs into these fields.
- Examples:
  - NCR Title / Subject → "Pouring substandard/rejected concrete for precast stormwater/drainage gullies" (subject=title). Project "Jouri Hills…" is NOT subject.
  - Material Submittal Description → "Material Submittal for 16 MM Compression fittings 600 series"
  - RFI Title / Subject → "PA13 Zone 1 – Clarification for Type of kerb…"
  - MIR description="Picnic table Round"
  - Shop Drawing Submittal → reference_no=PSE20241028-EHV-SD-HLS-0004 (Ref. No), subject="Shop Drawings for Hardscape Shade Structure Layouts" (Number & Title). NOT EHLD-PSE-SD-HL-SST-001.
  - MATERIAL APPROVAL → reference_no=PSE20241019-PRS-MAT-HLS-0001 (Reference No.), subject="Steel Reinforcement" (Material:). NOT APPROVAL Reference, NOT project title.
  - CVI → folder=Confirmation Of Verbal Instruction, reference_no=PSE20241002-SOKOON-CVI-011 (CVI No.), subject="Additional of Trees in K006 Podium Level". NOT Engineers Instruction, NOT "39 ADDITIONAL TREES IN K006 FF".
  - Standalone drawing title block → reference_no=PSE1008-WIM-SD-CL-DI-08 (Drawing No), revision_no=03 (Rev), subject="MACHINE ROOM SECTIONS & DETAILS 5/6" (DRAWING TITLE). NOT a sibling Drawing No like PEE1006-WIM-SD-CL-048, NOT Rev 00 from another cell, NOT EDEN-HILLS-001.
  - Letter → reference_no=700478-P2-S-LTR-0245 (Ref:), subject=Safety Observation Report No. 26. NOT Contract Ref ALJADA/MWC/519.
  - MIR → reference_no=MIR-TWR-LS-049 (Ref. No), subject="Material Inspection Request for Black Wash Sand". NOT Material Submittal Ref MS-TWR-ARCH-194.
  - Email attachment packet: page1 AMA02012-WTRAN-180892 ignored; reference_no=1TB02012-012C20-AMA-EMI-CM-0002-C0 from attachment Document No / filename; subject from EI Subject row. NOT WTRAN.
PROMPT;

        try {
            $response = Http::withToken($apiKey)
                ->timeout(60)
                ->acceptJson()
                ->post($baseUrl.'/chat/completions', [
                    'model' => $model,
                    'temperature' => 0,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        [
                            'role' => 'user',
                            'content' => [
                                ['type' => 'text', 'text' => $prompt],
                                [
                                    'type' => 'image_url',
                                    'image_url' => [
                                        'url' => 'data:'.$mime.';base64,'.$base64,
                                        'detail' => 'high',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]);

            if (! $response->successful()) {
                Log::warning('FormFieldVisionExtractor API failed', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 500),
                ]);

                return null;
            }

            $content = (string) data_get($response->json(), 'choices.0.message.content', '');
            $parsed = json_decode($content, true);
            if (! is_array($parsed)) {
                return null;
            }

            $reference = $this->normalizeReference(trim((string) ($parsed['reference_no'] ?? '')));
            $description = $this->normalizeSubject(trim((string) ($parsed['description'] ?? '')));
            $title = $this->normalizeSubject(trim((string) ($parsed['title'] ?? '')));
            $material = $this->normalizeSubject(trim((string) ($parsed['material'] ?? '')));
            $contractTitle = $this->normalizeSubject(trim((string) ($parsed['contract_title'] ?? '')));
            $rawSubject = $this->normalizeSubject(trim((string) ($parsed['subject'] ?? '')));
            // Harvest "Material Submittal for …" from any returned field (models often mis-slot it).
            $harvested = $this->harvestLabeledDescription($parsed);
            if ($harvested !== '') {
                $description = $description !== '' ? $description : $harvested;
                if ($this->looksLikeMaterialOrWorksDescription($harvested)) {
                    $description = $harvested;
                }
            }
            if ($material === '') {
                $material = $this->harvestMaterialField($parsed);
            }
            // Also pull Material: from the optional page-text hint (scanned forms).
            if ($material === '' && is_string($pageTextHint) && trim($pageTextHint) !== '') {
                $material = DocumentFilenameParser::subjectFromMaterialField($pageTextHint);
            }
            // Description sometimes holds the material name while subject/contract_title hold project chrome.
            if ($material === ''
                && $description !== ''
                && ! DocumentFilenameParser::looksLikeContractTitleSubject($description)
                && ! $this->looksLikeContractTitleFragment($description)
                && ! $this->looksLikeProjectOrPartyField($description)
                && ! $this->looksLikeMaterialOrWorksDescription($description)
                && mb_strlen($description) <= 80
                && preg_match('/^[A-Za-z][A-Za-z0-9 \/\-&]{2,78}$/u', $description)) {
                $material = $description;
            }
            if (DocumentFilenameParser::looksLikeContractTitleSubject($description)
                || $this->looksLikeContractTitleFragment($description)) {
                $description = '';
            }
            if (DocumentFilenameParser::looksLikeContractTitleSubject($rawSubject)
                || $this->looksLikeContractTitleFragment($rawSubject)
                || DocumentFilenameParser::looksLikeStampAnnotationSubject($rawSubject)) {
                $rawSubject = '';
            }
            if (DocumentFilenameParser::looksLikeStampAnnotationSubject($title)) {
                $title = '';
            }
            if (DocumentFilenameParser::looksLikeStampAnnotationSubject($description)) {
                $description = '';
            }
            // CVI form banner must never become Engineers Instruction.
            $folderHint = trim(implode(' ', array_filter([
                (string) ($parsed['folder'] ?? ''),
                $title,
                $rawSubject,
                is_string($pageTextHint) ? mb_substr($pageTextHint, 0, 800) : '',
            ])));
            if (preg_match('/CONFIRMATION\s+OF\s+VERBAL|\bCVI\s*No\.?\b|(?:^|[^A-Z0-9])CVI(?:[^A-Z0-9]|$)/i', $folderHint)) {
                $parsed['folder'] = 'Confirmation Of Verbal Instruction';
            }
            $subject = $this->pickSubject($rawSubject, $title, $description, $contractTitle, $material);
            if (($subject === ''
                || DocumentFilenameParser::isUnusableSubject($subject)
                || DocumentFilenameParser::looksLikeContractTitleSubject($subject))
                && $material !== '') {
                $subject = $material;
            }
            $folder = trim((string) ($parsed['folder'] ?? ''));
            $folder = $this->normalizeFolder($folder);
            $revision = $this->normalizeRevision(trim((string) ($parsed['revision_no'] ?? '')));
            // Title-block Rev. field wins over AI guesses (e.g. stray 00 from related drawings).
            $titleBlockRev = DocumentFilenameParser::revisionFromTitleBlockField(
                is_string($pageTextHint) ? $pageTextHint : null,
                $reference
            );
            if ($titleBlockRev === null && is_string($pageTextHint) === false) {
                $titleBlockRev = DocumentFilenameParser::revisionFromTitleBlockField(
                    trim(implode("\n", array_filter([
                        (string) ($parsed['ocr_text'] ?? ''),
                        $reference !== '' ? 'DRAWING NO '.$reference : '',
                        $revision !== '' ? 'Rev. '.$revision : '',
                    ]))),
                    $reference
                );
            }
            if ($titleBlockRev !== null) {
                $revision = $titleBlockRev;
            }

            if ($subject !== '' && preg_match('/Approved\s+as\s+noted|^R\.?\d+(?:\s*\([A-Z]\))?/i', $subject)) {
                $subject = '';
            }
            if ($subject !== ''
                && (DocumentFilenameParser::isUnusableSubject($subject)
                    || DocumentFilenameParser::looksLikeContractTitleSubject($subject))) {
                $subject = $material !== '' ? $material : '';
            }

            if ($subject === '' && $reference === '' && $folder === '') {
                return null;
            }

            $ocrText = $this->toOcrText($reference, $subject, $folder, $revision, $contractTitle, $description);
            if ($material !== '') {
                $ocrText = trim($ocrText."\nMaterial:\n".$material);
            }

            return [
                'folder' => $folder !== '' ? $folder : '—',
                'reference_no' => $reference !== '' ? $reference : '—',
                'subject' => $subject !== '' ? $subject : '—',
                'revision_no' => $revision !== '' ? $revision : '—',
                'ocr_text' => $ocrText,
            ];
        } catch (\Throwable $e) {
            Log::warning('FormFieldVisionExtractor exception', ['error' => $e->getMessage()]);

            return null;
        }
    }

    protected function normalizeFolder(string $folder): string
    {
        $folder = trim($folder);
        if ($folder === '') {
            return '';
        }

        if (preg_match('/confirmation\s+of\s+verbal|\bCVI\b/i', $folder)) {
            return 'Confirmation Of Verbal Instruction';
        }

        foreach (DocumentFilenameParser::allDocumentTypes() as $allowed) {
            if (strcasecmp($allowed, $folder) === 0) {
                return $allowed;
            }
        }

        return '';
    }

    /**
     * Keep a single register code; drop Action Required / Contract Title glue.
     */
    protected function normalizeReference(string $reference): string
    {
        $reference = trim($reference);
        if ($reference === '' || $reference === '—') {
            return '';
        }

        $reference = str_replace(['–', '—', '−'], '-', $reference);
        $reference = preg_replace('/\s+/', '', $reference) ?? $reference;
        $reference = preg_replace('/\.(?:DWG|PDF|DXF)\s*$/i', '', $reference) ?? $reference;
        // Mail workflow numbers are not the filed document reference.
        if (preg_match('/-WTRAN-|-EMPI-/i', $reference)) {
            return '';
        }
        // Project branding slug is not Drawing Number.
        if (preg_match('/^[A-Z]{3,}-(?:HILLS|VILLAS|ESTATE|BEACH|BAY|GATE)-\d{1,4}$/i', $reference)) {
            return '';
        }
        // Contract Ref (ALJADA/MWC/519) is not the letter Document Ref.
        if (DocumentFilenameParser::looksLikeContractReference($reference)) {
            return '';
        }
        // APPROVAL Reference is not Reference No. on Material Approval forms.
        if (preg_match('/^J\d+-ECC-|^[A-Z]\d{2,}-[A-Z]{2,}-MAR-/i', $reference)
            && ! preg_match('/-(?:MAT|MIR|MTS|MST|SD|RFI|NCR|EMI)-/i', $reference)) {
            return '';
        }
        // Prefer MIR-… over linked Material Submittal Ref MS-… when both appear in the string.
        if (preg_match('/\b((?:MIR|WIR|RFI|NCR)[A-Z0-9\-]*-\d+)\b/i', $reference, $mir)
            && preg_match('/\b(?:MS|MAS|MTS)-/i', $reference)) {
            return strtoupper(preg_replace('/\s+/', '', $mir[1]) ?? $mir[1]);
        }
        if (DocumentFilenameParser::looksLikeSecondarySubmittalReference($reference)
            && preg_match('/\b((?:MIR|WIR|RFI|NCR)[A-Z0-9\- ]*\d+)\b/i', $reference, $mir)) {
            return strtoupper(preg_replace('/\s+/', '', $mir[1]) ?? $mir[1]);
        }
        $reference = preg_replace(
            '/^(?:REQUIRED|SERIES|ACTION\s*REQUIRED|FOR\s+APPROVAL|FOR\s+REVIEW|DOCUMENT\s*NO\.?|DOC\s*TRANS\s*NO\.?|SUBMITTAL\s*REF\.?|REF(?:ERENCE)?(?:\s*NO\.?)?)\s*[-_:]?\s*/i',
            '',
            $reference
        ) ?? $reference;
        // Drop trailing revision glued onto Submittal Ref: …-001 R1 / …-001R1
        $reference = preg_replace('/[\s\-]*R\.?\s*\d{1,2}\s*$/i', '', $reference) ?? $reference;
        $reference = preg_replace('/\s+/', '', $reference) ?? $reference;

        // EI Document No with optional -C0 (never AMA…-WTRAN-…).
        if (preg_match(
            '/\b((?:[A-Z0-9]+-){2,}EMI(?:-[A-Z0-9]+)*-\d+(?:-C\d)?)\b/i',
            $reference,
            $match
        )) {
            return strtoupper($match[1]);
        }

        // Prefer cover Ref. No style (PSE20241028-EHV-SD-…) over sheet Drawing No (EHLD-PSE-SD-…).
        if (preg_match(
            '/\b((?:PSE|DHE|PIC|AMA|UNEC|WME|PRS)[A-Z0-9]*\d{0,}-[A-Z0-9]+-(?:MTS|MAT|MAR|MIR|MST|MET|RFI|WIR|SD|SDR|SDS|MS)-(?:[A-Z0-9]+-)*\d+)\b/i',
            $reference,
            $match
        )) {
            return strtoupper($match[1]);
        }

        // Prefer a typed register ending in a serial (ignore junk prefixes like SERIES-).
        if (preg_match(
            '/\b((?:DHE|PSE|PIC|AMA|EHLD|[A-Z]{2,6}\d*)-[A-Z0-9]+-(?:MTS|MAT|MAR|MIR|MST|MET|RFI|WIR|SD|SDR|SDS|MS)-(?:[A-Z0-9]+-)*\d+)\b/i',
            $reference,
            $match
        )) {
            return strtoupper($match[1]);
        }

        if (preg_match(
            '/((?:[A-Z0-9]+-){2,}(?:MTS|MAT|MAR|MIR|MST|MET|RFI|WIR|SD|SDR|SDS|MS)-(?:[A-Z]+-)*\d+)/i',
            $reference,
            $match
        )) {
            $code = strtoupper($match[1]);
            $code = preg_replace('/^(?:REQUIRED|SERIES|NUMBER|DOCUMENT)-/i', '', $code) ?? $code;

            return $code;
        }

        if (preg_match('/^((?:[A-Z0-9]+-){3,}[A-Z0-9]*\d+)(?:-[A-Z]+)?$/i', $reference, $match)) {
            return strtoupper($match[1]);
        }

        if (preg_match('/([A-Z0-9]+(?:-[A-Z0-9]+){3,}\d+)/i', $reference, $match)) {
            return strtoupper($match[1]);
        }

        return strtoupper(trim($reference));
    }

    /**
     * Keep the material/query/contract title; strip labels and supplier tails.
     */
    protected function normalizeSubject(string $subject): string
    {
        $subject = trim($subject);
        if ($subject === '' || $subject === '—' || strcasecmp($subject, 'null') === 0) {
            return '';
        }

        $subject = preg_replace('/\s+/', ' ', $subject) ?? $subject;

        // Model sometimes returns "Contract Title: …" — keep the value, not wipe it.
        $subject = preg_replace(
            '/^(?:Contract\s+Title|Title\s*\/\s*Subject|Title\s*&\s*Description|Title\s*\/\s*Description|Title\s+Description|Material\s+Title|Drawing\s+Title|Method\s+Statement\s+Title|Subject|Description)\s*[:\-]\s*/iu',
            '',
            $subject
        ) ?? $subject;

        $subject = preg_replace(
            '/\s*(?:Manu(?:facturer)?\s*\/?\s*Supplier|Intended\s+Use|Action\s+Required|For\s+Approval)\s*:.*$/iu',
            '',
            $subject
        ) ?? $subject;

        // Keep the material title line(s) even when the model returns the whole Description cell.
        if (preg_match(
            '/((?:Material\s+Submittal\s+for|Material\s+Inspection(?:\s+Request)?\s+for|Inspection\s+request\s+for)\b.+?)(?=\s*(?:Manu(?:facturer)?\s*\/?\s*Supplier|Intended\s+Use|Action\s+Required)\b|$)/iu',
            $subject,
            $match
        )) {
            $subject = trim($match[1]);
        }

        return trim($subject, " \t-–:");
    }

    /**
     * Prefer Title / Description / Subject; if those are empty, use Material: field.
     * Material Submittal / Approval: material name wins; Contract Title never wins.
     */
    protected function pickSubject(
        string $subject,
        string $title,
        string $description,
        string $contractTitle,
        string $material = ''
    ): string {
        $material = $this->normalizeSubject($material);
        $usableMaterial = $material !== ''
            && ! DocumentFilenameParser::isUnusableSubject($material)
            && ! $this->looksLikeProjectOrPartyField($material)
            && ! DocumentFilenameParser::looksLikeContractTitleSubject($material)
            && ! preg_match('/^(?:APPROVAL|MATERIAL\s+APPROVAL)$/i', $material);

        // Strong win: material/works description phrasing from the Description column.
        foreach ([$description, $title, $subject, $material] as $candidate) {
            $candidate = $this->normalizeSubject($candidate);
            if ($candidate !== '' && $this->looksLikeMaterialOrWorksDescription($candidate)
                && ! DocumentFilenameParser::isUnusableSubject($candidate)
                && ! $this->looksLikeProjectOrPartyField($candidate)
                && ! $this->looksLikeContractTitleFragment($candidate)
                && ! DocumentFilenameParser::looksLikeContractTitleSubject($candidate)) {
                return $candidate;
            }
        }

        $isBadSubjectCandidate = static function (string $candidate): bool {
            return $candidate === ''
                || DocumentFilenameParser::isUnusableSubject($candidate)
                || DocumentFilenameParser::looksLikeContractTitleSubject($candidate);
        };

        // When Title/Description are empty or Contract Title chrome, use Material: name.
        if ($usableMaterial
            && $isBadSubjectCandidate($this->normalizeSubject($title))
            && $isBadSubjectCandidate($this->normalizeSubject($description))
            && $isBadSubjectCandidate($this->normalizeSubject($subject))) {
            return $material;
        }

        // Title / Subject first (NCR/RFI), then Description — never Contract Title chrome.
        $candidates = [$title, $description, $subject];

        foreach ($candidates as $candidate) {
            $candidate = $this->normalizeSubject($candidate);
            if ($candidate === '') {
                continue;
            }
            if (preg_match('/Approved\s+as\s+noted|^R\.?\d+(?:\s*\([A-Z]\))?/i', $candidate)) {
                continue;
            }
            if (preg_match('/^(?:employers?|engineers?)\s+instruction(?:\s*\(\s*ei\s*\))?(?:\s+form)?$/i', $candidate)) {
                continue;
            }
            if (preg_match('/\b(?:Eden\s+Hills|Luxury\s+Villas|Villas\s+Development)\b/i', $candidate)
                && ! preg_match('/\b(?:LAYOUT|SHEET|GROUND\s+LEVEL|SHADE|STRUCTURE|EXISTING)\b/i', $candidate)) {
                continue;
            }
            if ($this->looksLikeContractTitleFragment($candidate)
                || $this->looksLikeProjectOrPartyField($candidate)
                || DocumentFilenameParser::looksLikeContractTitleSubject($candidate)) {
                continue;
            }
            if (DocumentFilenameParser::isUnusableSubject($candidate)) {
                continue;
            }

            return $candidate;
        }

        if ($usableMaterial) {
            return $material;
        }

        // Contract Title only as last resort for non-material forms (and never project chrome).
        $contractTitle = $this->normalizeSubject($contractTitle);
        if ($contractTitle !== ''
            && ! preg_match('/^(?:raised\s+by|contractor)/i', $contractTitle)
            && ! $this->looksLikeContractTitleFragment($contractTitle)
            && ! $this->looksLikeProjectOrPartyField($contractTitle)
            && ! DocumentFilenameParser::looksLikeContractTitleSubject($contractTitle)
            && ! DocumentFilenameParser::isUnusableSubject($contractTitle)) {
            return $contractTitle;
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    protected function harvestMaterialField(array $parsed): string
    {
        foreach (['material', 'description', 'title', 'subject'] as $key) {
            $value = trim((string) ($parsed[$key] ?? ''));
            if ($value === '') {
                continue;
            }
            if (preg_match('/(?:^|\b)Material\s*[:\-]\s*([A-Za-z0-9][^\n]{2,80})/i', $value, $m)) {
                return $this->normalizeSubject($m[1]);
            }
        }
        $blob = trim(implode("\n", array_map(
            static fn ($v) => is_scalar($v) ? trim((string) $v) : '',
            $parsed
        )));
        if (preg_match('/(?:^|\n)\s*Material\s*[:\-]\s*([A-Za-z0-9][^\n]{2,80})/i', $blob, $m)) {
            return $this->normalizeSubject($m[1]);
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    protected function harvestLabeledDescription(array $parsed): string
    {
        $blob = trim(implode("\n", array_map(
            static fn ($v) => is_scalar($v) ? trim((string) $v) : '',
            $parsed
        )));

        if ($blob === '') {
            return '';
        }

        if (preg_match(
            '/((?:Material\s+Submittal\s+for|Material\s+Inspection(?:\s+Request)?\s+for|Inspection\s+request\s+for)\b.+?)(?=\s*(?:Manu(?:facturer)?\s*\/?\s*Supplier|Intended\s+Use|Action\s+Required|Raised\s+By|Contractor)\b|$)/iu',
            $blob,
            $match
        )) {
            return $this->normalizeSubject($match[1]);
        }

        return '';
    }

    protected function looksLikeMaterialOrWorksDescription(string $value): bool
    {
        return (bool) preg_match(
            '/^(?:Material\s+Submittal\s+for|Material\s+Inspection(?:\s+Request)?\s+for|Inspection\s+request\s+for)\b/i',
            trim($value)
        );
    }

    /**
     * Truncated Contract Title pieces must not become Subject when Description exists elsewhere.
     */
    protected function looksLikeContractTitleFragment(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if ($this->looksLikeMaterialOrWorksDescription($value)) {
            return false;
        }
        if (preg_match('/^PA\d+\b/i', $value)) {
            return true;
        }
        if (DocumentFilenameParser::looksLikeContractTitleSubject($value)) {
            return true;
        }
        if (preg_match('/Public\s+Realm|Dubai\s+Hills\s+Estate|Landscaping\s+Works/i', $value)
            && ! preg_match('/Material\s+Submittal\s+for\b/i', $value)) {
            return true;
        }
        if (str_ends_with($value, '&') || str_ends_with($value, '—') || str_ends_with($value, '-')) {
            return true;
        }

        return false;
    }

    /**
     * NCR/RFI header "Project / Client / Consultant / Contractor" values are not Subject.
     */
    protected function looksLikeProjectOrPartyField(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if ($this->looksLikeMaterialOrWorksDescription($value)) {
            return false;
        }
        if (preg_match('/\b(?:Pouring|Clarification|Inspection\s+request|Material\s+Submittal\s+for)\b/i', $value)) {
            return false;
        }
        if (preg_match('/\b(?:Infrastructure\s+Works|Golf\s+Estates|Jumeirah|Jouri\s+Hills|Eden\s+Hills|Luxury\s+Villas)\b/i', $value)
            && ! preg_match('/\b(?:Pouring|substandard|rejected|concrete|gullies|LAYOUT|SHEET|GROUND\s+LEVEL)\b/i', $value)) {
            return true;
        }
        if (preg_match('/^(?:ARADA|Parsons(?:\s+Overseas)?(?:\s+Limited)?|Proscape(?:\s+LLC)?|KEO(?:\s+INTERNATIONAL)?(?:\s+CONSULTANTS)?)$/i', $value)) {
            return true;
        }

        return false;
    }

    protected function normalizeRevision(string $revision): string
    {
        $revision = trim($revision);
        if ($revision === '' || $revision === '—' || strcasecmp($revision, 'null') === 0) {
            return '';
        }

        if (preg_match('/^\d{1,2}$/', $revision)) {
            return str_pad((string) ((int) $revision), 2, '0', STR_PAD_LEFT);
        }

        if (preg_match('/^[A-Z]\d{0,2}$/i', $revision)) {
            return strtoupper($revision);
        }

        return '';
    }

    protected function toOcrText(
        string $reference,
        string $subject,
        string $folder = '',
        string $revision = '',
        string $contractTitle = '',
        string $description = ''
    ): string {
        if ($subject === '' && $description !== '') {
            $subject = $description;
        }
        if ($subject === '' && $contractTitle !== '') {
            $subject = $contractTitle;
        }
        if (strcasecmp($folder, 'Engineers Instruction') === 0) {
            $lines = [
                'MAIL TYPE',
                'Employers Instruction',
                "Employer's Instruction",
            ];
            if ($reference !== '') {
                $lines[] = 'REFERENCE NUMBER';
                $lines[] = $reference;
            }
            if ($subject !== '') {
                $lines[] = $subject;
            }

            return implode("\n", $lines);
        }

        if (strcasecmp($folder, 'Incoming Or Outgoing Letter') === 0) {
            $lines = ['CORRESPONDENCE LETTER'];
            if ($reference !== '') {
                $lines[] = 'REFERENCE';
                $lines[] = $reference;
                $lines[] = 'Ref. No: '.$reference;
            }
            if ($subject !== '') {
                $lines[] = 'SUBJECT';
                $lines[] = $subject;
            }
            $lines[] = 'FROM';
            $lines[] = 'TO';
            $lines[] = 'Dear Sir,';

            return implode("\n", $lines);
        }

        $lines = ['DOCUMENT FORM PAGE 1'];
        if ($folder !== '') {
            $lines[] = strtoupper($folder);
        }
        if ($reference !== '') {
            $lines[] = 'IR Ref No. '.$reference;
            $lines[] = 'Ref. No: '.$reference;
            $lines[] = 'Submittal No: '.$reference;
            $lines[] = 'Document No: '.$reference;
            $lines[] = 'Doc Trans No: '.$reference;
        }
        if ($contractTitle !== '') {
            $lines[] = 'Contract Title';
            $lines[] = $contractTitle;
        }
        if ($description !== '' && strcasecmp($description, $subject) !== 0) {
            $lines[] = 'Description';
            $lines[] = $description;
            $lines[] = 'Material Title:';
            $lines[] = $description;
        }
        if ($subject !== '') {
            $lines[] = 'Title / Subject';
            $lines[] = $subject;
            $lines[] = 'Title / Description';
            $lines[] = $subject;
            $lines[] = 'Description';
            $lines[] = $subject;
            $lines[] = 'Description of Works to be inspected and /or tested:';
            $lines[] = $subject;
            $lines[] = 'Material Title:';
            $lines[] = $subject;
            $lines[] = 'Material Description:';
            $lines[] = $subject;
            if ($contractTitle === '') {
                $lines[] = 'Contract Title';
                $lines[] = $subject;
            }
        }
        if ($revision !== '') {
            $lines[] = 'Rev: '.$revision;
            $lines[] = 'Revision: '.$revision;
        }

        return implode("\n", $lines);
    }
}
