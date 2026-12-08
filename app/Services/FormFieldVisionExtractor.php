<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Vision LLM extraction of Reference No + Subject (Description/Title) from page-1 form images.
 * Used when Tesseract misses italic filled values on scanned PDFs.
 */
class FormFieldVisionExtractor
{
    public function enabled(): bool
    {
        $key = trim((string) config('services.openai.api_key', ''));

        return $key !== '';
    }

    /**
     * Render page 1 of a local PDF and extract form fields via vision.
     *
     * @return array{folder:string, reference_no:string, subject:string, ocr_text:string}|null
     */
    public function extractFromPdfPath(string $pdfPath): ?array
    {
        if (! $this->enabled() || ! is_file($pdfPath)) {
            return null;
        }

        $image = app(PdfFirstPageOcrService::class)->firstPageImageBase64($pdfPath);
        if ($image === null) {
            return null;
        }

        return $this->extractFromImageBase64($image['base64'], $image['mime']);
    }

    /**
     * @return array{folder:string, reference_no:string, subject:string, ocr_text:string}|null
     */
    public function extractFromImageBase64(string $base64, string $mime = 'image/jpeg'): ?array
    {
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

        $prompt = <<<PROMPT
You are reading page 1 of a construction document form for a Document Management System.

Return ONLY valid JSON with these keys:
{
  "folder": "one folder name from this exact list: {$folderChoices}",
  "reference_no": "Document No / Doc Trans No / REFERENCE NUMBER / IR Ref No / Submittal No / Ref No / MIR No. Never use MAIL NUMBER when REFERENCE NUMBER is present. Never glue Action Required or Contract Title into this value.",
  "subject": "The document Title / Subject / Description line from page 1 ONLY (not drawing names, not the long body letter).",
  "revision_no": "Revision cell value only (example: 0, 00, A, C1). Empty string if missing."
}

Rules for folder (choose exactly one from the list):
- A correspondence letter has DATE, REFERENCE, FROM, TO and SUBJECT, and usually opens with "Dear Sir". File it as Incoming Or Outgoing Letter. A reference like UNEC/33408341/PROSCAPE/2025/0072 is a letter number.
- Do not choose Material Submittal because the subject or the letter talks about material submittals. Material Submittal is only the submittal form itself (Material Title, Type of Submittal).
- Do not choose Engineers Instruction because the company name contains Engineering or the signatory is "Eng.". Engineers Instruction is only when the document title or MAIL TYPE is an Employer's Instruction or Engineer's Instruction.
- MAIL TYPE "Employers Instruction" or "Employer's Instruction", or a title that starts with Employer's Instruction / Engineers Instruction → Engineers Instruction. The word Instruction by itself is not a work inspection.
- Use Work Inspection only when the form title is WORK INSPECTION REQUEST or INSPECTION REQUEST.
- MATERIAL INSPECTION REQUEST / MIR → Material Inspection Request
- MATERIAL SUBMITTAL / MAT → Material Submittal
- METHOD STATEMENT → Method Statement
- SHOP DRAWING → Shop Drawing
- RFI / Request for Information / Request For Information form → Request For Information
- INTERNAL MEMO → Internal Memo
- If unsure, pick the closest list value.

Rules for reference_no:
- On an Aconex mail, MAIL NUMBER and REFERENCE NUMBER are different. Example: MAIL NUMBER AMA02012-EMPI-000086 and REFERENCE NUMBER AMA02012-WTRAN-180892 means reference_no is AMA02012-WTRAN-180892.
- Do not return the mail number when a Reference Number is printed.
- On a SHOP DRAWING title block, reference_no MUST be the Drawing Number cell (example: EHLD-PSE-SD-HL-SST-002). Never use Document No for a key plan (…-MP-001), Computer File Reference, or a sibling sheet number.
- On an RFI, use RFI No / Ref No / Document No (example: PIC02012-RFI-000007). Do NOT use DRAWING NO. values as reference_no.
- On a MATERIAL SUBMITTAL, reference_no MUST be Document No or Doc Trans No only (example: DHE-I-080-PSE-MTS-IRR-018). Never prefix with REQUIRED / Action Required / For Approval. Never append Contract Title or Contract No.

Rules for subject (this is the document Title / Description stored in Subject):
- Prefer, in this order: "Description" (table cell), "Title / Subject", "Title & Description", "Title / Description", "Subject:", "Material Title", "Materials for Inspection", "Description of Materials for Inspection", "Description of Works to be inspected and /or tested", "Drawing Title" (shop drawings only), "Method Statement Title".
- For REQUEST FOR INFORMATION (RFI) forms, subject MUST be the bold Title / Subject / Description line of the query (example: "PA13 Zone 1 – Clarification for Type of kerb in Front of Ellington House-01 & Ellington House-01 02 Substation entrance Area"). Do NOT use DRAWING NO. / drawing TITLE table rows (e.g. "Landscape Grading & Levels Plan"). Do NOT use Contract Title. Do NOT paste the long "With reference to the above…" body paragraph unless no Title/Subject line exists.
- On an Employer's Instruction, subject is the full bold title under the mail header, starting with Employer's Instruction. Keep the words after "Subject" as part of that title. Do not shorten it to only "Instruction to Commence…".
- For SHOP DRAWING title blocks, subject MUST be the Drawing Title cell only (example: "SHADE STRUCTURE LAYOUT (SHEET 02 OF 02)"). Never use PROJECT, CLIENT, KEY PLAN, address, phone, website, or view labels like "SHADE STRUCTURE - 10 LOCATION".
- For MATERIAL INSPECTION REQUEST forms, subject is the filled item name in "Materials for Inspection" or "Description of Materials for Inspection" (example: "Picnic table Round"). Do NOT use the photo column, "We confirm that the materials for inspection have been previously approved…", supplier, test report, or delivery note.
- For MATERIAL SUBMITTAL forms, subject MUST be the Description / Material Title cell text that names the material (example: "Material Submittal for 16 MM Compression fittings 600 series"). Stop before Manu/Supplier, Intended Use, Action Required. Do NOT use Contract Title. Do NOT leave subject blank when a Description cell exists.
- For Inspection Request forms, subject MUST be the long filled line under Description of Works (example: "Inspection request for Excavation of Palm tree pits - 08 Nos. as shown in the attached drawing and site pictures.").
- Do NOT use revision/status filename text such as "R.00 (B)_Approved as noted".
- Do NOT use project name, client, contractor, KEY PLAN, PO Box, phone, website, location-only cells, or folder type names as subject.
- Keep subject to one clean title line; no trailing Location/Drawing Ref/Date of Inspection fields.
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
            $subject = trim((string) ($parsed['subject'] ?? ''));
            $subject = preg_replace('/\s+/', ' ', $subject) ?? $subject;
            $subject = trim($subject);
            $subject = $this->normalizeSubject($subject);
            $folder = trim((string) ($parsed['folder'] ?? ''));
            $folder = $this->normalizeFolder($folder);
            $revision = $this->normalizeRevision(trim((string) ($parsed['revision_no'] ?? '')));

            if ($subject !== '' && preg_match('/Approved\s+as\s+noted|^R\.?\d+(?:\s*\([A-Z]\))?/i', $subject)) {
                $subject = '';
            }

            if ($subject === '' && $reference === '' && $folder === '') {
                return null;
            }

            $ocrText = $this->toOcrText($reference, $subject, $folder, $revision);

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

        $reference = preg_replace(
            '/^(?:REQUIRED|ACTION\s*REQUIRED|FOR\s+APPROVAL|FOR\s+REVIEW|DOCUMENT\s*NO\.?|DOC\s*TRANS\s*NO\.?|REF(?:ERENCE)?(?:\s*NO\.?)?)\s*[-_:]?\s*/i',
            '',
            $reference
        ) ?? $reference;
        $reference = preg_replace('/\s+/', '', $reference) ?? $reference;

        // Prefer a typed register ending in a serial (stops before glued Contract Title).
        if (preg_match(
            '/((?:[A-Z0-9]+-){2,}(?:MTS|MAT|MAR|MIR|MST|MET|RFI|WIR|SD|SDR|SDS|MS)-(?:[A-Z]+-)*\d+)/i',
            $reference,
            $match
        )) {
            return strtoupper($match[1]);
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
     * Keep the material/query title; strip supplier / intended-use tails.
     */
    protected function normalizeSubject(string $subject): string
    {
        $subject = trim($subject);
        if ($subject === '' || $subject === '—') {
            return '';
        }

        $subject = preg_replace(
            '/\s*(?:Manu(?:facturer)?\s*\/?\s*Supplier|Intended\s+Use|Action\s+Required|For\s+Approval|Contract\s+Title)\s*:.*$/iu',
            '',
            $subject
        ) ?? $subject;

        return trim($subject, " \t-–:");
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

    protected function toOcrText(string $reference, string $subject, string $folder = '', string $revision = ''): string
    {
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
        }
        if ($revision !== '') {
            $lines[] = 'Rev: '.$revision;
            $lines[] = 'Revision: '.$revision;
        }

        return implode("\n", $lines);
    }
}
