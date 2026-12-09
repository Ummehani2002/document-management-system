<?php

namespace App\Services;

use App\Models\Project;

class DocumentFilenameParser
{
    /** Subfolders used in left navigation/upload placement */
    protected static array $subfolders = [
        'Bank Gurantees',
        'BOQ Bill Of Quantities',
        'Invoice',
        'Payment Voucher',
        'Proforma Invoice',
        'Receipt Voucher',
        'Sales Credit Note',
        'Supplier Delivery Note',
        'Supplier Invoice',
        'Supplier Time Sheets',
        'Incoming Or Outgoing Letter',
        'Internal Memo',
        'KPI Report',
        'Monthly Report',
        'Payment Certificate',
        'Project Award Notification',
        'Snags',
        'Spare Parts',
        'Permit and NOC',
        'Defect Liability Certificate',
        'Engineers Correspondences',
        'Engineers Instruction',
        'MOM',
        'NCR',
        'Operation And Maintenance Manual',
        'Payment Application',
        'Quality Observation Report',
        'Request For Information',
        'Site Observation Report',
        'Site Incident Report',
        'Taking Over Certificate',
        'Testing And Commissioning',
        'Variation',
        'Warranty By Us',
        'Design Calculation',
        'Confirmation Of Verbal Instruction',
        'Project Technical Documents',
        'Catalogs',
        'Delivery Order',
        'Enquireis',
        'Good Receipt Note',
        'Material Issue Note',
        'Material Return Note',
        'Purchase Order',
        'Purchase Request',
        'Quotations',
        'Sales Order',
        'Trade License certificate',
        'VAT Registration Certificate',
        'Vendor Registration certificate',
        'As Built Drawing Submittal',
        'Material Submittal',
        'Material Inspection Request',
        'Method Statement',
        'Prequalification',
        'Shop Drawing',
        'Work Inspection',
        'Document Transmittal',
        'Material Sample',
        'Other',
    ];

    /**
     * Parse a PDF filename and suggest project number and subfolder.
     * E.g. "PSE20231011-PRS-PAR-DTF-00056 R.00 - Monthly Progress Report No.5 as of 20 Nov 2023.pdf"
     * → project_number: PSE20231011, category: Report
     */
    public static function parse(string $filename): array
    {
        $filename = pathinfo($filename, PATHINFO_FILENAME);
        $upper = strtoupper($filename);

        $projectNumber = self::extractProjectNumber($filename);
        $subfolder = self::guessSubfolderFromTitle($filename, $upper);

        return [
            'project_number' => $projectNumber,
            'document_category' => $subfolder,
        ];
    }

    /**
     * Classify folder from first-page OCR/text: title/header, then subject, then body heuristics.
     * Filename is merged separately in classifyForAutomation / suggestPlacementMerged.
     */
    public static function guessSubfolderFromDocumentText(?string $text): string
    {
        if ($text === null || trim($text) === '') {
            return 'Other';
        }

        $normalized = self::stripLegendLines(self::normalizeOcrText($text));
        $correspondence = self::folderFromCorrespondence($normalized);
        if ($correspondence !== 'Other') {
            return $correspondence;
        }
        // Pre-qualification forms often say "laboratory testing" — that is not T&C.
        // A Material Submittal banner must not be stolen by a weak PRE-Q match.
        if (self::textLooksLikePrequalification($normalized) && ! self::textLooksLikeMaterialSubmittal($normalized)) {
            return 'Prequalification';
        }
        // T&C often appears late ("Content of Request"); scan full OCR, not only first 14k chars.
        if (self::textLooksLikeTestingAndCommissioning($normalized)) {
            return 'Testing And Commissioning';
        }
        if (self::textLooksLikeTestingAndCommissioningLoose($normalized)) {
            return 'Testing And Commissioning';
        }
        // Title-style memo / award / WIR / MOM must beat incidental shop-drawing / TOC mentions in the body.
        if (self::looksLikeInternalMemo($normalized)) {
            return 'Internal Memo';
        }
        if (preg_match('/PROJECT\s+AWARD\s+NOTIFICATION|\bPAN\s*REPORT\b|\bPANREPORT\b|\(\s*PAN\s*\)/iu', $normalized)) {
            return 'Project Award Notification';
        }
        $employerInstruction = self::folderFromEmployerInstruction($normalized);
        if ($employerInstruction !== 'Other') {
            return $employerInstruction;
        }
        // Banner titles win before body mentions like "approved shop drawings" or checklist "TOC".
        if (preg_match('/WORK\s*INSPECTION\s*REQUEST|(?:^|\n)\s*WIR\b/iu', $normalized)) {
            return 'Work Inspection';
        }
        if (preg_match('/MATERIAL\s*INSPECTION\s*REQUEST|(?:^|\n)\s*MIR\b/iu', $normalized)) {
            return 'Material Inspection Request';
        }
        if (preg_match('/SHOP\s*DRAWING\s*(?:\/\s*)?(?:SKETCH\s*)?SUBMITTAL|SKETCH\s*SUBMITTAL/iu', $normalized)) {
            return 'Shop Drawing';
        }
        if (preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/iu', $normalized)) {
            return 'MOM';
        }
        if (preg_match('/SHOP\s*DRAWING|(?:^|[^A-Z0-9])SDR(?:[^A-Z0-9]|$)|(?:^|[^A-Z0-9])SD(?:[^A-Z0-9]|$)/iu', $normalized)
            && ! preg_match('/SD\s*=\s*SHOP/iu', $normalized)) {
            // Prefer SD/SDR when it looks like a real drawing code, not a form legend.
            if (preg_match('/SHOP\s*DRAWING\s*SUBMITTAL|(?:^|[^A-Z0-9])SDR(?:[^A-Z0-9]|$)|(?:^|[^A-Z0-9])SD[-_]\d/iu', $normalized)) {
                return 'Shop Drawing';
            }
        }
        // Only treat TOC as the document type when the phrase is near the top (not a mid-form checkbox).
        $head = substr($normalized, 0, min(1200, strlen($normalized)));
        if (preg_match('/TAKING\s*OVER\s*CERTIFICATE|(?:^|\n)\s*TOC\b/i', $head)) {
            return 'Taking Over Certificate';
        }
        // Require the phrase — bare "EI" / legend lines match drawings too often.
        if (self::looksLikeEngineersInstructionDocument($normalized)) {
            return 'Engineers Instruction';
        }
        if (preg_match('/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/i', $normalized)) {
            return 'Operation And Maintenance Manual';
        }
        if (self::textLooksLikePaymentApplication($normalized)) {
            return 'Payment Application';
        }
        if (preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $normalized)) {
            return 'Request For Information';
        }
        if (self::textLooksLikeMaterialSubmittal($normalized)) {
            return 'Material Submittal';
        }
        $window = substr($normalized, 0, 14000);

        // OCR order: title/header first, then explicit subject (filename handled in classifyForAutomation).
        $titleCategory = self::detectCategoryFromTitle($window);
        if ($titleCategory !== 'Other') {
            return $titleCategory;
        }
        $subjectCategory = self::detectCategoryFromSubject($window);
        if ($subjectCategory !== 'Other') {
            return $subjectCategory;
        }

        if (preg_match('/PROJECT\s+AWARD\s+NOTIFICATION|\bPAN\s*REPORT\b|\bPANREPORT\b|\(\s*PAN\s*\)/iu', $window)) {
            return 'Project Award Notification';
        }
        if (preg_match('/(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b/i', $window)) {
            return 'BOQ Bill Of Quantities';
        }
        if (preg_match('/PAYMENT\s*CERTI(?:FICATE|ACATE)|SUBCONTRACTOR\s*PAYMENT\s*CERTI|CERTIFICATE\s*NO\.?\s*[:\-]/iu', $window)) {
            return 'Payment Certificate';
        }
        if (preg_match('/\bNO\s+OBJECTION\b|(?:^|[^A-Z0-9])NOC(?:[^A-Z0-9]|$)|WATER\s+NOC|ELECTRIC(?:ITY)?\s+NOC/iu', $window)) {
            return 'Permit and NOC';
        }
        if (preg_match('/\bPERMIT\b|BUILDING\s+PERMIT|WORK\s+PERMIT|CONSTRUCTION\s+PERMIT/iu', $window)) {
            return 'Permit and NOC';
        }
        $synthetic = self::extractReferenceSyntheticTitle($window);
        $synthetic = trim($synthetic);

        if ($synthetic !== '') {
            $cat = self::guessSubfolderFromTitle($synthetic, strtoupper($synthetic));
            // Synthetic string usually starts with REF/WIR; do not let it hide T&C / incident / etc. in the same OCR window.
            if ($cat !== 'Other' && $cat !== 'Incoming Or Outgoing Letter') {
                if (self::textLooksLikeTestingAndCommissioning($normalized)) {
                    return 'Testing And Commissioning';
                }
                if (self::textLooksLikeTestingAndCommissioningLoose($normalized)) {
                    return 'Testing And Commissioning';
                }
                if (preg_match('/TAKING\s*OVER\s*CERTIFICATE|(?:^|[^A-Z0-9])TOC(?:[^A-Z0-9]|$)/i', $normalized)) {
                    return 'Taking Over Certificate';
                }
                if (self::looksLikeEngineersInstructionDocument($normalized)) {
                    return 'Engineers Instruction';
                }
                if (preg_match('/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/i', $normalized)) {
                    return 'Operation And Maintenance Manual';
                }
                if (self::textLooksLikePaymentApplication($normalized)) {
                    return 'Payment Application';
                }
                if (preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $normalized)) {
                    return 'Request For Information';
                }
                if (preg_match('/SITE[\s\-]*INCIDENT[\s\-]+REPORT|INCIDENT[\s\-]+(?:REPORT|RERPORT)/i', $window)) {
                    return 'Site Incident Report';
                }
                return $cat;
            }
        }

        $base = substr($window, 0, 6000);
        if (self::looksLikeInternalMemo($base)) {
            return 'Internal Memo';
        }
        $reportFromSubject = self::detectReportFromSubject($base);
        if ($reportFromSubject !== null) {
            return $reportFromSubject;
        }
        if (self::looksLikeProjectLetter($base)) {
            return 'Incoming Or Outgoing Letter';
        }

        return self::guessSubfolderFromTitle($base, strtoupper($base));
    }

    /**
     * Form banner printed at the top of the first page (Material Submittal, Shop Drawing, WIR, …).
     * Ignores drawing-legend lines such as "RFI = Request For Information".
     */
    protected static function extractFormBannerCategory(string $text): string
    {
        $normalized = self::normalizeOcrText($text);
        $head = substr($normalized, 0, 2500);
        $correspondence = self::folderFromCorrespondence($normalized);
        if ($correspondence !== 'Other') {
            return $correspondence;
        }
        $employerInstruction = self::folderFromEmployerInstruction($head);
        if ($employerInstruction !== 'Other') {
            return $employerInstruction;
        }
        $lines = preg_split('/\n+/u', $head) ?: [];
        $checked = 0;
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            if (++$checked > 40) {
                break;
            }
            if (preg_match('/^[A-Z]{1,8}\s*=/', $line)) {
                continue;
            }
            $u = strtoupper($line);
            if (preg_match('/MATERIAL\s*(?:TECHNICAL\s*|APPROVAL\s*)?SUBMITTAL+/', $u)) {
                return 'Material Submittal';
            }
            if (preg_match('/^(?:SHOP\s*DRAWING|SKETCH\s*SUBMITTAL)/', $u)
                || preg_match('/SHOP\s*DRAWING\s*(?:\/\s*)?(?:SKETCH\s*)?SUBMITTAL/', $u)) {
                return 'Shop Drawing';
            }
            if (preg_match('/WORK\s*INSPECTION/', $u)) {
                return 'Work Inspection';
            }
            if (preg_match('/MATERIAL\s*INSPECTION\s*REQUEST/', $u)) {
                return 'Material Inspection Request';
            }
            if (preg_match('/METHOD\s*STATEMENT/', $u)) {
                return 'Method Statement';
            }
            if (preg_match('/MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|\bMOM\b/', $u)) {
                return 'MOM';
            }
            if (preg_match('/INTERNAL\s*MEMO/', $u)) {
                return 'Internal Memo';
            }
            if (preg_match('/DOCUMENT\s*TRANSMITTAL/', $u)) {
                if (self::textLooksLikeMonthlyReport(substr($normalized, 0, 8000))) {
                    return 'Monthly Report';
                }

                return 'Document Transmittal';
            }
            if (preg_match('/REQUEST\s+FOR\s+INFORMATION/', $u)) {
                return 'Request For Information';
            }
            if (preg_match('/ENGINEER\S*\s*INSTRUCTION|EMPLOYER\'?S?\s+INSTRUCTION/', $u)) {
                return 'Engineers Instruction';
            }
            if (preg_match('/PRE[\s\-]*QUALIF/', $u)) {
                return 'Prequalification';
            }
            if (preg_match('/TYPE\s+OF\s+SUBMITTAL/', $u) && preg_match('/\bMAT\b|\bMATERIALS\b/', $u)) {
                return 'Material Submittal';
            }
        }

        if (preg_match('/TYPE\s+OF\s+SUBMITTAL/i', $head) && preg_match('/\bMAT\b|\bMATERIALS\b/i', $head)
            && ! preg_match('/PRE[\s\-]*QUALIF/i', $head)) {
            return 'Material Submittal';
        }

        $looksLikeLetterGreeting = (bool) preg_match('/\bDEAR\s+(?:SIR|MADAM|MR|MRS|MS)\b/iu', $head)
            || ((bool) preg_match('/\bATTENTION\s*[:\-]/iu', $head) && (bool) preg_match('/\bSUBJECT\s*[:\-]/iu', $head));
        if ($looksLikeLetterGreeting && self::looksLikeProjectLetter($head)) {
            return 'Incoming Or Outgoing Letter';
        }

        return 'Other';
    }

    /**
     * Classify from OCR title/subject/report lines only (no full-body keyword fallbacks).
     * Used to override filename register codes (e.g. WIR) when the first-page heading disagrees.
     */
    protected static function guessSubfolderFromOcrHeadingsOnly(string $text): string
    {
        $normalized = self::stripLegendLines(self::normalizeOcrText($text));
        $correspondence = self::folderFromCorrespondence($normalized);
        if ($correspondence !== 'Other') {
            return $correspondence;
        }
        if (self::textLooksLikePrequalification($normalized) && ! self::textLooksLikeMaterialSubmittal($normalized)) {
            return 'Prequalification';
        }
        if (self::textLooksLikeTestingAndCommissioning($normalized)) {
            return 'Testing And Commissioning';
        }
        if (self::textLooksLikeTestingAndCommissioningLoose($normalized)) {
            return 'Testing And Commissioning';
        }
        $employerInstruction = self::folderFromEmployerInstruction($normalized);
        if ($employerInstruction !== 'Other') {
            return $employerInstruction;
        }
        $head = substr($normalized, 0, min(1200, strlen($normalized)));
        if (preg_match('/WORK\s*INSPECTION\s*REQUEST|(?:^|\n)\s*WIR\b/iu', $head)) {
            return 'Work Inspection';
        }
        if (preg_match('/MATERIAL\s*INSPECTION\s*REQUEST|(?:^|\n)\s*MIR\b/iu', $head)) {
            return 'Material Inspection Request';
        }
        if (preg_match('/TAKING\s*OVER\s*CERTIFICATE|(?:^|\n)\s*TOC\b/i', $head)) {
            return 'Taking Over Certificate';
        }
        if (preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/iu', $head)) {
            return 'MOM';
        }
        if (self::looksLikeInternalMemo($normalized)) {
            return 'Internal Memo';
        }
        if (preg_match('/PROJECT\s+AWARD\s+NOTIFICATION|\bPAN\s*REPORT\b|\bPANREPORT\b|\(\s*PAN\s*\)/iu', $normalized)) {
            return 'Project Award Notification';
        }
        // Headings-only: require a title-like shop drawing phrase, not body comments
        // like "approved shop drawings shall be attached" on a WIR.
        if (preg_match('/SHOP\s*DRAWING\s*SUBMITTAL|(?:^|\n)\s*SHOP\s*DRAWING\b|(?:^|[^A-Z0-9])SDR(?:[^A-Z0-9]|$)|(?:^|[^A-Z0-9])SD[-_]\d/iu', $head)) {
            return 'Shop Drawing';
        }
        // Require the phrase — bare "EI" matches drawing legends too often.
        if (self::looksLikeEngineersInstructionDocument($normalized)) {
            return 'Engineers Instruction';
        }
        if (preg_match('/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/i', $normalized)) {
            return 'Operation And Maintenance Manual';
        }
        if (self::textLooksLikePaymentApplication($normalized)) {
            return 'Payment Application';
        }
        if (preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $normalized)) {
            return 'Request For Information';
        }
        if (self::textLooksLikeMaterialSubmittal($normalized)) {
            return 'Material Submittal';
        }
        // Do not match bare BOQ here — headings-only should stay title/subject driven.
        $window = substr($normalized, 0, 14000);
        $cat = self::detectCategoryFromTitle($window);
        if ($cat !== 'Other') {
            return $cat;
        }
        $cat = self::detectCategoryFromSubject($window);
        if ($cat !== 'Other') {
            return $cat;
        }
        $reportFromSubject = self::detectReportFromSubject($window);
        if ($reportFromSubject !== null) {
            return $reportFromSubject;
        }

        return 'Other';
    }

    protected static function detectCategoryFromTitle(string $window): string
    {
        $correspondence = self::folderFromCorrespondence($window);
        if ($correspondence !== 'Other') {
            return $correspondence;
        }
        if (self::textLooksLikePrequalification($window) && ! self::textLooksLikeMaterialSubmittal($window)) {
            return 'Prequalification';
        }
        if (self::textLooksLikeTestingAndCommissioningLoose($window)) {
            return 'Testing And Commissioning';
        }
        // Only treat TOC as a title when it appears near the top — form checklists lower
        // on the page often list "Taking Over Certificate" as an option.
        $titleHead = substr($window, 0, min(1200, strlen($window)));
        if (preg_match('/TAKING\s*OVER\s*CERTIFICATE|(?:^|\n)\s*TOC\b/i', $titleHead)) {
            return 'Taking Over Certificate';
        }
        if (preg_match('/ENGINEER\S*\s*INSTRUCTION|(?:^|[^A-Z0-9])EI(?:[^A-Z0-9]|$)/i', $window)) {
            return 'Engineers Instruction';
        }
        if (preg_match('/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/i', $window)) {
            return 'Operation And Maintenance Manual';
        }
        if (self::textLooksLikePaymentApplication($window)) {
            return 'Payment Application';
        }
        if (preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $window)) {
            return 'Request For Information';
        }
        if (self::textLooksLikeMaterialSubmittal($window)) {
            return 'Material Submittal';
        }
        if (self::textLooksLikeMonthlyReport($window)) {
            return 'Monthly Report';
        }
        if (preg_match('/(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b/i', $window)) {
            return 'BOQ Bill Of Quantities';
        }
        // Title scan must cover multi-row forms (REF block + "Content of request" lower on page).
        $scan = strtoupper(substr($window, 0, min(20000, strlen($window))));
        $lines = preg_split('/\n+/u', $scan) ?: [];
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || strlen($line) < 4) {
                continue;
            }
            // Skip ref/date rows; focus on heading-like rows.
            if (preg_match('/^(DATE|REF|REFERENCE|PROJECT|CLIENT|TO|ATTENTION)\b/u', $line)) {
                continue;
            }
            if (!preg_match('/REPORT|MEMO|NOTIFICATION|CERTI(?:FICATE|ACATE)|SUBMITTAL|STATEMENT|INSPECTION|TRANSMITTAL|INVOICE|VOUCHER|REQUEST|DEFECT|LIABILITY|\bDLC\b|VARIATION|COST\s+VARIATION|DESIGN\s+CHANGE|\bCVI\b|\bQOR\b|\bSOR\b|\bSON\b|INCIDENT|TESTING|COMMISSION|TAKING|\bTOC\b|ENGINEER|INSTRUCTION|\bEI\b|OPERATION|MAINTENANCE|\bOMM\b|O\s*&\s*M|PAYMENT|APPLICATION|INTERIM|INFORMATION|\bRFI\b|\bBOQ\b|BILL\s+OF\s+QUANTITIES?|\bPTD\b|PROJECT\s+TECHNICAL|\bNOC\b|NO\s+OBJECTION|\bPERMIT\b/u', $line)) {
                continue;
            }
            $cat = self::guessSubfolderFromTitle($line, $line);
            if (in_array($cat, ['Document Transmittal', 'BOQ Bill Of Quantities'], true)
                && self::textLooksLikeMonthlyReport($window)) {
                return 'Monthly Report';
            }
            if ($cat !== 'Other') {
                return $cat;
            }
        }

        return 'Other';
    }

    protected static function detectCategoryFromSubject(string $window): string
    {
        if (preg_match('/(?:^|\n)\s*SUBJECT\s*[:\-]\s*([^\n]{4,260})/iu', $window, $m)) {
            $subject = trim((string) ($m[1] ?? ''));
            if ($subject !== '') {
                $upper = strtoupper($subject);
                if (preg_match('/\bSNAG(?:S|GING)?\b/u', $upper)) {
                    return 'Snags';
                }
                if (preg_match('/DEFECTS?\s+LIABILITY\s+CERTIFICATE|\bDLC\b|REQUEST\s+FOR\s+DEFECTS?\s+LIABILITY/i', $upper)) {
                    return 'Defect Liability Certificate';
                }
                if (preg_match('/\bVARIATION\b|COST\s+VARIATION|VARIATION\s+FOR|DESIGN\s+CHANGE.*?VARIATION/i', $upper)) {
                    return 'Variation';
                }
                if (preg_match('/(?:^|[^A-Z0-9])CVI(?:[^A-Z0-9]|$)/i', $upper)) {
                    return 'Confirmation Of Verbal Instruction';
                }
                if (preg_match('/(?:^|[^A-Z0-9])QOR(?:[^A-Z0-9]|$)/i', $upper)) {
                    return 'Quality Observation Report';
                }
                if (preg_match('/(?:^|[^A-Z0-9])(?:SOR|SON)(?:[^A-Z0-9]|$)/i', $upper)) {
                    return 'Site Observation Report';
                }
                if (preg_match('/SITE[\s\-]*INCIDENT[\s\-]+REPORT|INCIDENT[\s\-]+(?:REPORT|RERPORT)/i', $upper)) {
                    return 'Site Incident Report';
                }
                if (preg_match('/ENGINEER\S*\s*INSTRUCTION|(?:^|[^A-Z0-9])EI(?:[^A-Z0-9]|$)/i', $upper)) {
                    return 'Engineers Instruction';
                }
                if (preg_match('/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/i', $upper)) {
                    return 'Operation And Maintenance Manual';
                }
                if (self::textLooksLikePaymentApplication($upper)) {
                    return 'Payment Application';
                }
                if (preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $upper)) {
                    return 'Request For Information';
                }
                if (self::textLooksLikeMaterialSubmittal($subject)) {
                    return 'Material Submittal';
                }
                if (preg_match('/(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b/i', $upper)) {
                    return 'BOQ Bill Of Quantities';
                }
                if (preg_match('/TAKING\s*OVER\s*CERTIFICATE|(?:^|\n)\s*TOC\b/i', $upper)) {
                    return 'Taking Over Certificate';
                }
                if (self::textLooksLikeTestingAndCommissioning($upper)) {
                    return 'Testing And Commissioning';
                }
                if (self::textLooksLikeTestingAndCommissioningLoose($subject)) {
                    return 'Testing And Commissioning';
                }
                $cat = self::guessSubfolderFromTitle($subject, $upper);
                if ($cat !== 'Other') {
                    return $cat;
                }
            }
        }

        return 'Other';
    }

    /**
     * Prefer explicit report subjects over generic letter framing.
     */
    protected static function detectReportFromSubject(string $text): ?string
    {
        $upper = strtoupper($text);
        if (preg_match('/(?:^|\n)\s*SUBJECT\s*[:\-]\s*.*\bKPI\b.*$/mi', $upper)) {
            return 'KPI Report';
        }
        if (preg_match('/(?:^|\n)\s*SUBJECT\s*[:\-]\s*.*\b(?:MONTHLY|PROGRESS|MPR)\b.*\bREPORT\b.*$/mi', $upper)) {
            return 'Monthly Report';
        }

        return null;
    }

    /**
     * The attached report, not the workflow-transmittal wrapper that carries it.
     */
    protected static function textLooksLikeMonthlyReport(string $text): bool
    {
        return (bool) preg_match(
            '/MONTHLY\s+PROGRESS\s+REPORT|CONTRACTOR\s+MONTHLY|MONTHLY\s+REPORT|(?:^|[^A-Z0-9])MPR(?:[^A-Z0-9]|$)/i',
            $text
        );
    }

    /**
     * Memos share TO/REF/DATE/SUBJECT blocks with project letters; detect memo first.
     */
    protected static function looksLikeInternalMemo(string $text): bool
    {
        $upper = strtoupper($text);
        if (preg_match('/\bINTERNAL\s+MEMO\b|\bINTER\s*[- ]OFFICE\s+MEMO\b|\bMEMORANDUM\b|^\s*MEMO\s*$/m', $upper)) {
            return true;
        }
        if (preg_match('/\b[A-Z]{2,}(?:-[A-Z]{2,})*-MEM-\d+/u', $upper)) {
            return true;
        }
        // Some memo templates use IMOxxxx/SM/KK/yy reference numbers without the word MEM.
        if (preg_match('/\bIMO\d{3,5}\/SM\/[A-Z]{2}\/\d{2,4}\b/u', $upper)) {
            return true;
        }
        if (preg_match('/(^|\n)\s*MEMO\s*(?:\n|$)/u', $upper)) {
            return true;
        }

        return false;
    }

    /**
     * Drop drawing-legend rows such as "EI = Engineers Instruction".
     */
    protected static function stripLegendLines(string $text): string
    {
        return preg_replace('/(?:^|\n)\s*[A-Z]{1,8}\s*=\s*[^\n]+/u', "\n", $text) ?? $text;
    }

    /**
     * True when OCR looks like an Engineers Instruction document, not a drawing legend.
     */
    protected static function looksLikeEngineersInstructionDocument(string $text): bool
    {
        $upper = strtoupper(self::normalizeOcrText($text));
        // Strip abbreviation legends: "EI = Engineers Instruction", "SD = Shop Drawings".
        $upper = preg_replace(
            '/(?:^|\n)\s*(?:EI|SD|SDR|RFI|WIR|MIR|BOQ)\s*=\s*[^\n]+/u',
            "\n",
            $upper
        ) ?? $upper;

        if (preg_match('/(?:^|\n)\s*(?:ENGINEER\S*\s*INSTRUCTION|EMPLOYER\'?S?\s+INSTRUCTION)\b/u', $upper)) {
            return true;
        }

        // Standalone EI register code (not legend).
        if (preg_match('/(?:^|[^A-Z0-9])EI[-_\/ ]?\d{1,5}(?:[^A-Z0-9]|$)/u', $upper)) {
            return true;
        }

        return false;
    }

    /**
     * A contractor letter (Date, Reference, From, To, Dear Sir).
     * The subject may mention material submittals, and the signatory may be "Eng.",
     * without the file being a Material Submittal or an Engineer's Instruction.
     */
    protected static function folderFromCorrespondence(string $text): string
    {
        if (self::textIsDedicatedForm($text)) {
            return 'Other';
        }
        if (self::textHasCorrespondenceReference($text) || self::looksLikeCorrespondenceLetter($text)) {
            return 'Incoming Or Outgoing Letter';
        }

        return 'Other';
    }

    protected static function textHasCorrespondenceReference(string $text): bool
    {
        $number = '[A-Z]{2,12}\/(?:[A-Z0-9&.]{2,24}\/){1,6}(?:19|20)\d{2}\/\d{3,5}';

        return (bool) preg_match(
            '/(?:REFERENCE(?:\s+NUMBER)?|REF\.?\s*NO\.?)\s*[:.\-]?\s*(?:\R\s*)?(?:'.$number.')/i',
            $text
        );
    }

    /**
     * Form banners only. A letter subject that says "material submittals" is not one of these.
     */
    protected static function textIsDedicatedForm(string $text): bool
    {
        $upper = strtoupper($text);
        if (preg_match(
            '/TYPE\s+OF\s+SUBMITTAL|MATERIAL\s+TITLE\s*[:\-]|WORK\s*INSPECTION\s*REQUEST|MATERIAL\s*INSPECTION\s*REQUEST|SHOP\s*DRAWING\s*(?:\/\s*)?(?:SKETCH\s*)?SUBMITTAL|(?:^|\n)\s*METHOD\s*STATEMENT\b/u',
            $upper
        )) {
            return true;
        }

        return (bool) preg_match(
            '/(?:EMPLOYER|ENGINEER)\'?S?\s+INSTRUCTION(?:_|\s*[-–]\s*EI\b|\s+NO\b)/u',
            $upper
        );
    }

    protected static function looksLikeCorrespondenceLetter(string $text): bool
    {
        $upper = strtoupper($text);
        if (! preg_match('/\bDEAR\s+(?:SIR|SIRS|MADAM|ALL)\b/u', $upper)) {
            return false;
        }
        $hasReference = (bool) preg_match('/(?:^|\n)\s*REFERENCE\b|(?:^|\n)\s*REF\.?\s*(?:NO\.?\s*)?[:.\-]/u', $upper);
        $hasParties = (bool) preg_match('/(?:^|\n)\s*FROM\b/u', $upper)
            && (bool) preg_match('/(?:^|\n)\s*TO\b/u', $upper);

        return $hasReference || $hasParties;
    }

    /**
     * Detect common project-letter structure from OCR text.
     * Requires multiple markers to avoid false positives.
     */
    protected static function looksLikeProjectLetter(string $text): bool
    {
        $upper = strtoupper($text);
        if (self::looksLikeInternalMemo($text)) {
            return false;
        }
        if (preg_match('/PROJECT\s+AWARD\s+NOTIFICATION|\(\s*PAN\s*\)/u', $upper)) {
            return false;
        }
        if (preg_match('/DOCUMENT\s+TRANSMITTAL|TRANSMITTAL\s+NOTE|\bDTF\b|\bTRS\b|\bTRM\b/u', $upper)) {
            return false;
        }
        if (self::textLooksLikePaymentApplication($text)) {
            return false;
        }

        // Submittal/inspection forms also carry TO/DATE/REF/SUBJECT label cells in
        // their title block; without this guard those forms get mis-classified as
        // Letters. Anything that explicitly says it's one of those documents wins.
        $submittalHeader = '/SHOP\s*DRAWING(?:\s*SUBMITTAL)?'
            . '|MATERIAL\s*(?:TECHNICAL\s*)?SUBMITTAL'
            . '|METHOD\s*STATEMENT|STATEMENT\s+SUBMITTAL'
            . '|MATERIAL\s*INSPECTION\s*REQUEST|\bMIR\b'
            . '|WORK\s*INSPECTION\s*REQUEST|\bWIR\b'
            . '|ENGINEER\S*\s*INSTRUCTION|(?:^|[^A-Z0-9])EI(?:[^A-Z0-9]|$)'
            . '|QUALITY\s*OBSERVATION\s*REPORT|\bQOR\b'
            . '|SITE\s*OBSERVATION\s*REPORT|\bSOR\b|\bSON\b'
            . '|SITE\s*INCIDENT\s*REPORT|INCIDENT\s+(?:REPORT|RERPORT)'
            . '|TESTING\s+(?:AND|AS)\s+COMM|TESTING\s+AND\s+COMMISSION'
            . '|TAKING\s*OVER\s*CERTIFICATE|\bTOC\b'
            . '|OPERATION\s+AND\s+MAINTENANCE|\bO\s*&\s*M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)'
            . '|PAYMENT\s*APPLICATION|APPLICATION\s+FOR\s+(?:INTERIM\s+)?(?:PAYMENT|PAYMENTS)|INTERIM\s+PAYMENT\s+APPLICATION|REQUEST\s+FOR\s+(?:INTERIM\s+)?PAYMENT'
            . '|REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)'
            . '|(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b'
            . '|PRE[\s-]*QUALIF(?:ICATION|ICATIONS)?|\bPREQUAL\b'
            . '|AS[\s-]*BUILT(?:\s+DRAWING)?\s*SUBMITTAL?'
            . '|MATERIAL\s*SAMPLE'
            . '/u';
        if (preg_match($submittalHeader, $upper)) {
            return false;
        }

        $score = 0;
        $score += preg_match('/(?:^|\n)\s*(?:OUR\s+)?REF(?:ERENCE)?\s*[:\-]/u', $upper) ? 1 : 0;
        $score += preg_match('/(?:^|\n)\s*DATE\s*[:\-]/u', $upper) ? 1 : 0;
        $score += preg_match('/(?:^|\n)\s*(?:TO|ATTENTION)\s*[:\-]/u', $upper) ? 1 : 0;
        $score += preg_match('/(?:^|\n)\s*SUBJECT\s*[:\-]/u', $upper) ? 1 : 0;
        $score += preg_match('/\bDEAR\s+(?:SIR|MADAM|MR|MRS|MS)\b/u', $upper) ? 1 : 0;

        return $score >= 2;
    }

    /**
     * Normalize OCR output for safer keyword/code matching across noisy layouts.
     */
    protected static function sanitizeOcrText(string $text): string
    {
        $text = str_replace("\0", '', $text);
        if (function_exists('mb_scrub')) {
            return mb_scrub($text, 'UTF-8');
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $text);

            return is_string($converted) ? $converted : '';
        }

        return $text;
    }

    protected static function normalizeOcrText(string $text): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", self::sanitizeOcrText($text));
        $normalized = str_replace(
            ["\u{00A0}", "\u{202F}", "\u{2007}", "\u{2009}", "\u{2019}", "\u{2018}", "\u{2011}", "\u{2010}"],
            [' ', ' ', ' ', ' ', "'", "'", '-', '-'],
            $normalized
        );
        $normalized = preg_replace('/[ \t]+/', ' ', $normalized) ?? $normalized;

        // Join OCR outputs like "M A T E R I A L S" into "MATERIALS".
        $normalized = preg_replace_callback('/\b(?:[A-Za-z]\s+){2,}[A-Za-z]\b/', function (array $m): string {
            return str_replace(' ', '', $m[0]);
        }, $normalized) ?? $normalized;

        $normalized = preg_replace('/\n{3,}/', "\n\n", $normalized) ?? $normalized;

        // Tesseract often misreads "Testing and Commissioning" (AND→AS; broken COMMISSIONING).
        $tncOcrFixes = [
            '/\bTESTIN\s+GD\s+COMIISONIN\s+GI\b/iu' => 'TESTING AND COMMISSIONING',
            '/\bTESTIN\s+G\s+D\s+COMIISONIN\s+GI\b/iu' => 'TESTING AND COMMISSIONING',
            '/\bTESTING\s+AND\s+COMISSIONING\b/iu' => 'TESTING AND COMMISSIONING',
            '/\bTESTING\s+AND\s+COMI{1,2}S+ION(?:I?NG|ING)\b/iu' => 'TESTING AND COMMISSIONING',
            '/\bTESTING\s+AS\s+COMMISIOSNIN\s+G\b/iu' => 'TESTING AND COMMISSIONING',
            '/\bTESTING\s+AS\s+COMM[I1]SSIONING\b/iu' => 'TESTING AND COMMISSIONING',
            '/\bTESTING\s+AS\s+COMMIS+ION(?:I?NG|ING)\b/iu' => 'TESTING AND COMMISSIONING',
            '/\bTESTING\s+&\s+COMMISSIONING\b/iu' => 'TESTING AND COMMISSIONING',
        ];
        foreach ($tncOcrFixes as $pattern => $replacement) {
            $normalized = preg_replace($pattern, $replacement, $normalized) ?? $normalized;
        }

        return trim($normalized);
    }

    /**
     * Detect "Testing and Commissioning" including common OCR garble (e.g. AND→AS, COMMISSIONING split/jumbled).
     */
    /**
     * Pre-qualification / PQ / PREQ — including "Pre-qualification Document for Laboratory Testing".
     */
    protected static function textLooksLikePrequalification(string $text): bool
    {
        $u = strtoupper($text);

        // Require a real pre-qualification title or register code.
        // Do not match "Prepared", "Proscape", or "PAR" fragments on other forms.
        return (bool) preg_match(
            '/PRE[\s\-]*QUALIF(?:ICATION|ICATIONS)?'
            . '|\bPREQUAL(?:IFICATION)?\b'
            . '|(?:^|[^A-Z0-9])(?:PREQ|PREQUL)(?:[^A-Z0-9]|$)'
            . '|(?:^|[^A-Z0-9])PQ[\s\-_]*\d+/u',
            $u
        );
    }

    protected static function textLooksLikeTestingAndCommissioning(string $upper): bool
    {
        if (self::textLooksLikePrequalification($upper)) {
            return false;
        }
        if (preg_match('/TESTING\s+AND\s+COMMISS?IO?N[I1]?(?:ING)?/i', $upper)) {
            return true;
        }
        // Source PDF or OCR typo: one M, double S ("comissioning").
        if (preg_match('/TESTING\s+AND\s+COMI{1,2}SSIONING\b/i', $upper)) {
            return true;
        }
        // AND misread as AS, then "COMMISSIONING" mangled but still COMM… ending NG or space+G.
        if (preg_match('/TESTING\s+AS\s+COMM(?!ERCIAL)(?:[A-Z]{6,22}\s+G|[A-Z]{10,24}G)\b/i', $upper)) {
            return true;
        }
        // Heavy garble: "TESTIN GD COMIISONIN GI", "TESTIN G D COM …", letters dropped/spurious spaces.
        if (preg_match('/TESTIN\s*G?\s*D\s+COM[I1]{2,}[EOSNI]{2,14}(?:\s+GI\b|\s+G\s*I\b|ING\b|NG\b)/i', $upper)) {
            return true;
        }
        if (preg_match('/TESTIN(?:G)?\s+GD\s+COM[I1EOSN]{6,20}(?:\s+GI|\s+G\s+I)\b/i', $upper)) {
            return true;
        }

        return false;
    }

    /**
     * Last-resort T&C detection when strict patterns miss (weak OCR, odd spacing, line breaks).
     */
    protected static function textLooksLikeTestingAndCommissioningLoose(string $text): bool
    {
        if (self::textLooksLikePrequalification($text)) {
            return false;
        }
        if (self::textLooksLikeTestingAndCommissioning(strtoupper($text))) {
            return true;
        }
        $u = strtoupper($text);
        // "Laboratory Testing" alone is not T&C — require TESTING near COMMISSIONING.
        if (! preg_match('/TESTIN(?:G)?/i', $u)) {
            return false;
        }
        if (preg_match('/\bCOMM(?:ERCIAL|ITTEE|UNICATION|ENTS?)\b/', $u)) {
            // Still allow a real T&C phrase elsewhere on the page.
        }

        return (bool) preg_match(
            '/TESTIN(?:G)?[\s\S]{0,80}COM(?:MISS?IO?N(?:ING)?|M+I+S+S+I+O+N(?:I+NG)?|I{1,2}SSIONING|MISSION(?:ING)?)/',
            $u
        );
    }

    /**
     * Interim / monthly payment application forms — not payment certificates.
     * OCR and subjects often say "Application for payment" rather than "Payment application".
     */
    protected static function textLooksLikePaymentApplication(string $text): bool
    {
        $u = strtoupper($text);
        if (preg_match('/PAYMENT\s*CERTI(?:FICATE|ACATE)|SUBCONTRACTOR\s*PAYMENT\s*CERTI/i', $u)) {
            return false;
        }

        return (bool) preg_match(
            '/PAYMENT\s*APPLICATION'
            . '|APPLICATION\s+FOR\s+(?:THE\s+)?(?:INTERIM\s+)?(?:PAYMENT|PAYMENTS)'
            . '|INTERIM\s+PAYMENT\s+APPLICATION'
            . '|MONTHLY\s+PAYMENT\s+APPLICATION'
            . '|REQUEST\s+FOR\s+(?:INTERIM\s+)?PAYMENT(?:\s+APPLICATION)?'
            . '/i',
            $u
        );
    }

    /**
     * Material submittal forms often reference BOQ schedules in the body or checklist.
     * Prefer the headline / early form title over incidental BOQ mentions later in OCR.
     */
    protected static function textLooksLikeMaterialSubmittal(string $text): bool
    {
        $head = substr(self::normalizeOcrText($text), 0, 4000);

        return (bool) preg_match(
            '/MATERIAL\s*(?:TECHNICAL\s*|APPROVAL\s*)?SUBMITTAL+(?:\s+FORM)?'
            .'|(?:^|\n)\s*MATERIAL\s*SUBMITTAL+\b'
            .'|TYPE\s+OF\s+SUBMITTAL[\s\S]{0,120}\bMAT\b'
            .'/iu',
            $head
        );
    }

    /**
     * Extract reference number and subject/title using OCR text first, then filename fallback.
     *
     * @return array{reference_no:string, subject:string}
     */
    public static function extractReferenceAndSubject(?string $ocrText, string $fileName): array
    {
        try {
            return self::extractReferenceAndSubjectFromText($ocrText, $fileName);
        } catch (\Throwable $e) {
            $name = pathinfo($fileName, PATHINFO_FILENAME);

            return [
                'reference_no' => $name !== '' ? $name : '—',
                'subject' => '—',
            ];
        }
    }

    /**
     * Whether Search should run browser OCR to recover a blank Subject.
     * Re-reads when OCR is missing/short, or has form chrome but still no usable subject.
     */
    /**
     * Every PDF with missing Subject (or junk Subject) should be browser-OCR'd on Search.
     */
    public static function shouldAttemptBrowserSubjectOcr(
        ?string $ocrText,
        string $subject,
        string $fileName,
        ?string $referenceNo = null
    ): bool {
        try {
            return self::browserSubjectOcrNeeded($ocrText, $subject, $fileName, $referenceNo);
        } catch (\Throwable) {
            return false;
        }
    }

    protected static function browserSubjectOcrNeeded(
        ?string $ocrText,
        string $subject,
        string $fileName,
        ?string $referenceNo = null
    ): bool {
        if (! preg_match('/\.pdf$/i', $fileName)) {
            return false;
        }

        if ($subject !== '—' && (self::isJunkSubject($subject) || self::looksLikeContractTitleSubject($subject))) {
            $subject = '—';
        }

        $ocr = trim((string) $ocrText);
        $ref = trim((string) ($referenceNo ?? ''));
        // A mail number was stored as the reference. Read the page image so AI can
        // take the field labeled Reference Number instead.
        if (preg_match('/-EMPI-/i', $ref) && ! preg_match('/REFERENCE\s+NUMBER/i', $ocr)) {
            return true;
        }

        // Contract Title in OCR without Material: → still read the page image.
        if ($subject === '—'
            && $ocr !== ''
            && self::looksLikeContractTitleSubject($ocr)
            && self::subjectFromMaterialField($ocr) === '') {
            return true;
        }

        $needsDetails = ($subject === '—') || ($ref === '' || $ref === '—');
        if (! $needsDetails) {
            return false;
        }

        if ($ocr === '' || strlen($ocr) < 40) {
            return true;
        }

        // OCR already has Material: / Description / Title the parser can use.
        if ($subject === '—' && preg_match(
            '/Inspection\s+request\s+for\b|Material\s+Submittal\s+for\b|Material\s+Inspection\s+(?:request|for)\s+\S|(?:^|\n)\s*Material\s*[:\-]\s*[A-Za-z]|Title\s*[\/&]\s*(?:Subject|Description)\s*[:\-]?\s*[A-Za-z0-9].{12,}/i',
            $ocr
        )) {
            // Still re-read if Material: is present but Subject stayed blank (parser miss).
            if (preg_match('/(?:^|\n)\s*Material\s*[:\-]\s*[A-Za-z]/i', $ocr)
                && self::subjectFromMaterialField($ocr) === '') {
                return true;
            }

            return false;
        }

        // Missing Subject (even when Reference is already filled) → read the PDF image.
        return $subject === '—' || $ref === '' || $ref === '—';
    }

    /**
     * @return array{reference_no:string, subject:string}
     */
    protected static function extractReferenceAndSubjectFromText(?string $ocrText, string $fileName): array
    {
        $referenceNo = '';
        $subject = '';

        $ocr = trim(self::sanitizeOcrText((string) $ocrText));
        if (strlen($ocr) > 25000) {
            $ocr = substr($ocr, 0, 25000);
        }
        if ($ocr !== '') {
            $normalized = self::normalizeOcrText($ocr);

            // Universal rule: labeled Ref. No / Ref: is always the document Reference.
            $referenceNo = self::primaryRefNoField($normalized);
            if ($referenceNo === '') {
                $referenceNo = self::attachmentDocumentNumber($normalized);
            }
            if ($referenceNo === '') {
                $referenceNo = self::explicitReferenceNumber($normalized);
            }
            if ($referenceNo !== '' && self::looksLikeContractReference($referenceNo)) {
                $refNo = self::primaryRefNoField($normalized);
                $referenceNo = $refNo !== '' ? $refNo : '';
            }
            // Standalone drawing sheets only — never prefer DRAWING NO when Ref. No exists.
            if ($referenceNo === '' && ! self::looksLikeSubmittalCoverForm($normalized)) {
                $referenceNo = self::drawingNumberFromTitleBlock($normalized);
            }

            $referencePatterns = [
                '/(?:^|\n)\s*IR\s*REF(?:ERENCE)?\s*(?:NO\.?|NUMBER|#)\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*(?:WIR|IR)\s*(?:NO\.?|NUMBER|#|REF(?:ERENCE)?)\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*INSPECTION\s*REQUEST\s*(?:NO\.?|NUMBER|REF(?:ERENCE)?)\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*REL\.?\s*NO\.?\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*REF(?:ERENCE)?\s*\.?\s*(?:NO\.?|NUMBER)\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*REF(?:ERENCE)?\s*\.?\s*[:\-]\s*(.{0,220})/is',
                '/(?:^|\n)\s*DOC(?:UMENT)?\s*(?:NO\.?|NUMBER|#)\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*SUBMITTAL\s*(?:NO\.?|NUMBER)\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*SUBMITTAL\s*(?:NR|NO|NUMBER)\.?\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*MIR\s*NO\.?\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*NCR\s*REF(?:ERENCE)?\s*(?:NO\.?|NUMBER|#)?\s*[:\-]?\s*(.{0,220})/is',
                '/(?:^|\n)\s*DOC(?:UMENT)?\s*TRANS(?:\.|MITTAL)?\s*NO\.?\s*[:\-]?\s*(.{0,220})/is',
                // DRAWING NO last — only if nothing else matched (standalone sheets).
                '/(?:^|\n)\s*DRAWING\s*(?:NO\.?|NUMBER|#)\s*[:\-]?\s*(.{0,220})/is',
            ];
            foreach ($referencePatterns as $re) {
                if ($referenceNo !== '') {
                    break;
                }
                if (preg_match($re, $normalized, $m, PREG_OFFSET_CAPTURE)) {
                    $prefix = strtoupper(substr($normalized, max(0, (int) $m[0][1] - 40), 40));
                    if (preg_match('/(?:CONTRACT|DWG|SPEC(?:IFICATION)?|SPC|BQ|COC|SUBMITTAL|APPROVAL|COMPUTER\s+FILE|FILE\s+REFERENCE)\s*$/', trim($prefix))) {
                        continue;
                    }
                    $candidateProbe = self::firstFormReferenceIn((string) $m[1][0]);
                    if ($candidateProbe !== '' && self::looksLikeContractReference($candidateProbe)) {
                        continue;
                    }
                    $candidate = self::firstFormReferenceIn((string) $m[1][0]);
                    $candidate = self::stripSpuriousReferencePrefix($candidate);
                    if ($candidate !== '') {
                        $referenceNo = $candidate;
                        break;
                    }
                }
            }
            $referenceNo = self::stripSpuriousReferencePrefix($referenceNo);

            $subject = self::extractLabeledSubject($normalized);

            if ($subject === '') {
                $subject = self::extractCoverTitleLine($normalized);
            }

            if ($subject === '') {
                $subjectPatterns = [
                    '/(?:^|\n)\s*SUBMITTAL\s*TITLE\s*[:\-]\s*([^\n]{5,240}(?:\n(?!\s*[A-Z][A-Z0-9\s\/().-]{1,30}\s*:)[^\n]{1,220}){0,2})/i',
                    '/(?:^|\n)\s*SUBJECT\s*[:\-]\s*([^\n]{5,240}(?:\n(?!\s*[A-Z][A-Z0-9\s\/().-]{1,30}\s*:)[^\n]{1,220}){0,2})/i',
                    '/(?:^|\n)\s*DESCRIPTION\s*[:\-]\s*([^\n]{5,240}(?:\n(?!\s*[A-Z][A-Z0-9\s\/().-]{1,30}\s*:)[^\n]{1,220}){0,2})/i',
                ];
                foreach ($subjectPatterns as $re) {
                    if (preg_match($re, $normalized, $m)) {
                        $candidate = trim(preg_replace('/\s+/', ' ', (string) $m[1]));
                        $candidate = preg_replace(
                            '/\s*(?:(?:REV(?:ISION)?(?:\s*(?:NO\.?|NUMBER))?\s*:)|(?:DATE|TO|FROM|CC|REGARDS|PLEASE\s+FIND|ATTACHMENTS?)\s*[:\-]).*$/i',
                            '',
                            $candidate
                        ) ?? $candidate;
                        $candidate = self::cleanOcrSubject(trim($candidate));
                        if ($candidate !== '' && ! self::isJunkSubject($candidate)) {
                            $subject = $candidate;
                            break;
                        }
                    }
                }
            }
        }

        $nameWithoutExt = pathinfo($fileName, PATHINFO_FILENAME);
        $fromName = self::splitFilenameReferenceAndSubject($nameWithoutExt);
        $filenameSubject = self::cleanFilenameSubject($fromName['subject']);
        $filenameReference = trim((string) ($fromName['reference_no'] ?? ''));
        if (self::isJunkSubject($subject)) {
            $subject = '';
        }

        // Page text wins when it has a real value. Filename fills blanks, cut-off codes,
        // catalogue numbers, or a title-block register that is not the uploaded file.
        $pageSubjectMissing = ($subject === '' || self::isJunkSubject($subject));
        $upperStem = strtoupper($nameWithoutExt);
        $filenameHasSubmittalRegister = (bool) preg_match(
            '/METHOD\s*STATEMENT|MATERIAL\s*SUBMITTAL|(?:^|[-_\/])(?:MST|MSS|MOS|MTS|MET|MEST|MAT|MAR)(?:[-_\/]|$)/u',
            $upperStem
        );
        $filenameHasNcrRegister = (bool) preg_match(
            '/(?:^|[-_\/])NCR(?:[-_\/]|$)|NON[\s\-]*CONFORMANCE/u',
            $upperStem
        );
        $filenameHasDrawingRegister = (bool) preg_match('/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/u', $upperStem);
        $filenameMayFillGaps = $ocr === ''
            || $filenameHasSubmittalRegister
            || $filenameHasNcrRegister
            || (bool) preg_match('/\bsoft\s+copy\b|\bsignature\s+and\b|\bcopies?\s+no\.?\b/i', $ocr);
        $filenameMayCorrectRef = $filenameMayFillGaps || $filenameHasDrawingRegister || $filenameHasNcrRegister;
        if (self::looksLikeFormReference($filenameReference)
            && self::shouldPreferFilenameRegister(
                $referenceNo,
                $filenameReference,
                $nameWithoutExt,
                $filenameMayFillGaps,
                $filenameMayCorrectRef,
                $pageSubjectMissing,
                $subject,
                $filenameSubject
            )) {
            $referenceNo = $filenameReference;
        }

        // Always use a descriptive filename title when page Subject is blank/junk
        // (e.g. NCR "JH-…-0001 Pouring substandard…pdf" and Project header was misread).
        if (($pageSubjectMissing || self::subjectLooksLikeVendorChrome($subject))
            && $filenameSubject !== ''
            && ! self::isJunkSubject($filenameSubject)
            && self::looksLikeDescriptiveSubject($filenameSubject)) {
            $subject = $filenameSubject;
        }

        $subject = self::cleanDisplayedSubject($subject === '—' ? '' : $subject, $fileName);
        if (($subject === '' || self::isJunkSubject($subject) || self::subjectLooksLikeVendorChrome($subject))
            && $filenameSubject !== '') {
            $fromFile = self::cleanDisplayedSubject($filenameSubject, $fileName);
            if ($fromFile !== '' && ! self::isJunkSubject($fromFile) && self::looksLikeDescriptiveSubject($fromFile)) {
                $subject = $fromFile;
            }
        }

        $subject = $subject !== '' && ! self::isJunkSubject($subject) ? $subject : '—';
        $referenceNo = $referenceNo !== '' ? $referenceNo : '—';

        return [
            'reference_no' => $referenceNo,
            'subject' => $subject,
        ];
    }

    /**
     * Revision that distinguishes versions of the same document number.
     * Returns a zero-padded value such as 00 or 02, or null when none is found.
     */
    public static function revisionNumber(?string $ocrText, string $fileName, string $reference = ''): ?string
    {
        $reference = trim(preg_replace('/-\(\d{2}\)$/', '', trim($reference)) ?? trim($reference));
        if ($reference === '' || $reference === '—') {
            $split = self::splitFilenameReferenceAndSubject(pathinfo($fileName, PATHINFO_FILENAME));
            $reference = trim((string) ($split['reference_no'] ?? ''));
        }

        $isShopDrawingSheet = (bool) preg_match('/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/i', $fileName)
            || (bool) preg_match('/DRAWING\s+(?:NO\.?|NUMBER)|DRAWING\s*TITLE/i', (string) $ocrText);

        $fromFilename = self::revisionFromFilename($fileName, $reference === '—' ? '' : $reference);

        // Shop drawings: title-block Rev. next to THIS Drawing No, then filename …-03.
        if ($isShopDrawingSheet) {
            $fromTitleBlock = self::revisionFromDrawingTitleBlock($ocrText, $reference === '—' ? '' : $reference);
            if ($fromTitleBlock !== null) {
                // Related-drawing "Rev 00" / AI filler must not beat a real filename issue like -03.
                if ($fromFilename !== null
                    && preg_match('/^0+$/', $fromTitleBlock)
                    && ! preg_match('/^0+$/', $fromFilename)) {
                    return self::formatRevisionToken($fromFilename);
                }

                return self::formatRevisionToken($fromTitleBlock);
            }
            if ($fromFilename !== null) {
                return self::formatRevisionToken($fromFilename);
            }
        }

        $fromTable = self::revisionFromAttachmentTable($ocrText);
        if ($fromTable !== null) {
            return self::formatRevisionToken($fromTable);
        }

        if (! $isShopDrawingSheet) {
            $fromTitleBlock = self::revisionFromDrawingTitleBlock($ocrText, $reference === '—' ? '' : $reference);
            if ($fromTitleBlock !== null) {
                return self::formatRevisionToken($fromTitleBlock);
            }
        }

        $revision = self::revisionFromText($ocrText);
        if ($revision === null) {
            $revision = $fromFilename;
        }
        if ($revision === null && preg_match('/(?:[-_]R(?:EV(?:ISION)?)?\.?(\d{1,2}))$/i', $reference, $m)) {
            $revision = $m[1];
        }
        if ($revision === null) {
            return null;
        }

        return self::formatRevisionToken($revision);
    }

    /**
     * Title-block Rev. / Rev field next to Drawing No (e.g. Rev. 03).
     * Ignores related-drawings lists that come after the title block.
     */
    protected static function revisionFromDrawingTitleBlock(?string $ocrText, string $reference = ''): ?string
    {
        $text = trim(self::sanitizeOcrText((string) $ocrText));
        if ($text === '') {
            return null;
        }

        // Drop related / reference drawing lists — their Rev cells are not THIS sheet.
        $text = preg_split(
            '/\b(?:RELATED\s+DRAWINGS?|REFERENCE\s+DRAWINGS?|DRAWING\s+LIST|SHEET\s+LIST)\b/i',
            $text,
            2
        )[0] ?? $text;

        $reference = strtoupper(trim($reference));

        // Strongest: Rev immediately after THIS sheet's Drawing No.
        if ($reference !== '' && $reference !== '—') {
            $quoted = preg_quote($reference, '/');
            if (preg_match(
                '/'.$quoted.'.{0,240}?\bREV(?:ISION)?\.?\s*(?:NO\.?|NUMBER)?\s*[:\-]?\s*(?:\R\s*)*([A-Z]?\d{1,2})\b/is',
                $text,
                $m
            )) {
                return strtoupper($m[1]);
            }
        }

        // Drawing No block then Rev. (stacked cells on the title block).
        if (preg_match(
            '/DRAWING\s+(?:NO\.?|NUMBER)\s*[:\-]?\s*(?:\R\s*)*([A-Z0-9][A-Z0-9\-\/.]{6,}).{0,240}?\bREV(?:ISION)?\.?\s*(?:NO\.?|NUMBER)?\s*[:\-]?\s*(?:\R\s*)*([A-Z]?\d{1,2})\b/is',
            $text,
            $m
        )) {
            return strtoupper($m[2]);
        }

        // Stacked "REV." / value — use the FIRST hit in the remaining title-block text.
        if (preg_match(
            '/(?:^|\n)\s*REV(?:ISION)?\.?\s*(?:NO\.?|NUMBER)?\s*[:\-]?\s*(?:\n|\r\n?)\s*([A-Z]?\d{1,2})\b/i',
            $text,
            $m
        )) {
            return strtoupper($m[1]);
        }
        if (preg_match(
            '/(?:^|\n)\s*REV(?:ISION)?\.?\s*[:\-]\s*([A-Z]?\d{1,2})\b/i',
            $text,
            $m
        )) {
            return strtoupper($m[1]);
        }

        if (preg_match('/DRAWING\s+(?:NO\.?|NUMBER|TITLE)/i', $text)
            && preg_match('/\bREV(?:ISION)?\.?\s*[:\-]?\s*([A-Z]?\d{1,2})\b/i', $text, $m)) {
            return strtoupper($m[1]);
        }

        return null;
    }

    /**
     * Public helper: Rev. field from a shop-drawing title block / page text.
     */
    public static function revisionFromTitleBlockField(?string $ocrText, string $reference = ''): ?string
    {
        $value = self::revisionFromDrawingTitleBlock($ocrText, $reference);
        if ($value === null) {
            return null;
        }

        return self::formatRevisionToken($value);
    }

    /**
     * Aconex attachment table: Document No, then the Revision cell (C1, C2, C0).
     * That cell wins over a later numeric "Rev: 02" inside the attached report.
     */
    protected static function revisionFromAttachmentTable(?string $ocrText): ?string
    {
        $text = trim((string) $ocrText);
        if ($text === '' || ! preg_match('/DOCUMENT\s+NO/i', $text)) {
            return null;
        }

        if (preg_match('/\bREVISION\b(?!\s*(?:NO\.?|NUMBER|#)\b)\s*[:.\-]?\s*(?<!\[)([A-Z]\d{1,2})\b/i', $text, $m)) {
            return strtoupper($m[1]);
        }

        if (! preg_match_all('/DOCUMENT\s+NO\.?/i', $text, $labels, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        foreach ($labels[0] as $label) {
            $chunk = substr($text, (int) $label[1], 700);
            if (! preg_match_all(
                '/\b(\d[A-Z0-9]{2,}(?:-[A-Z0-9]+)+)\b.{0,160}?\b(?<!\[)([A-Z]\d{1,2})(?![\w-])/is',
                $chunk,
                $found,
                PREG_SET_ORDER
            )) {
                continue;
            }
            foreach ($found as $hit) {
                if (preg_match('/-WTRAN-|-EMPI-/i', (string) $hit[1])) {
                    continue;
                }

                return strtoupper((string) $hit[2]);
            }
        }

        return null;
    }

    protected static function formatRevisionToken(string $token): string
    {
        $token = strtoupper(trim($token));
        if (preg_match('/^\d{1,2}$/', $token)) {
            return str_pad((string) ((int) $token), 2, '0', STR_PAD_LEFT);
        }

        return $token;
    }

    protected static function revisionFromText(?string $ocrText): ?string
    {
        $text = trim((string) $ocrText);
        if ($text === '') {
            return null;
        }
        if (! preg_match(
            '/\bREV(?:ISION)?(?![A-Z])\.?\s*(?:NO\.?|NUMBER|#)?\s*[:.\-]?\s*([A-Z]\d{1,2}|\d{1,2})\b/i',
            $text,
            $m
        )) {
            return null;
        }

        return strtoupper($m[1]);
    }

    protected static function revisionFromFilename(string $fileName, string $reference): ?string
    {
        $stem = pathinfo($fileName, PATHINFO_FILENAME);
        $reference = trim($reference);
        if ($stem === '') {
            return null;
        }

        if ($reference !== '') {
            $pattern = '/'.preg_quote($reference, '/').'(?:\s*R\.?\s*(\d{1,2})(?!\d)|[_\-]R(?:EV(?:ISION)?)?\.?\s*(\d{1,2})(?!\d)|[_\-](\d{2})(?=[_\s(]|-[A-Za-z]|$))/i';
            if (preg_match($pattern, $stem, $m)) {
                foreach ([1, 2, 3] as $group) {
                    if (($m[$group] ?? '') !== '') {
                        return $m[$group];
                    }
                }
            }
        }

        // Shop drawing file ending …-DI-08-03 → revision 03 (Drawing No already ends with sheet no).
        if (preg_match(
            '/(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/i',
            $stem
        ) && preg_match('/-(\d{2})$/u', $stem, $m)) {
            $withoutRev = preg_replace('/-\d{2}$/u', '', $stem) ?? $stem;
            if ($reference === '' || str_ends_with(strtoupper($withoutRev), strtoupper($reference))
                || str_contains(strtoupper($withoutRev), strtoupper($reference))
                || preg_match('/-(?:SD|SDR|SDS)-(?:[A-Z0-9]+-)*\d+$/i', $withoutRev)) {
                return $m[1];
            }
        }

        // -R1-B and -R2 still count when the saved reference is a different code.
        if (preg_match('/(?:^|[-_\s])R(?:EV(?:ISION)?)?\.?\s*(\d{1,2})(?!\d)/i', $stem, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * WIR and Tanseeq IR register codes (3501B-IR-L-1822). Do not treat MAT-IR as work inspection.
     */
    protected static function filenameHasStructuredRegisterCode(string $upper): bool
    {
        return self::filenameHasWorkInspectionCode($upper)
            || self::filenameHasMethodStatementCode($upper)
            || self::filenameHasShopDrawingCode($upper)
            || (bool) preg_match('/(?:^|[-_\/])(?:MAS|MAT|MIR|WIR|RFI|MST|MTS|MSS|SDR|SD)(?:[-_\/]|$)/u', $upper);
    }

    protected static function filenameHasMethodStatementCode(string $upper): bool
    {
        if (preg_match('/METHOD\s*STATEMENT|METHOD\s+OF\s+STATEMENT|\bMS\s*RA\b/u', $upper)) {
            return true;
        }

        return (bool) preg_match('/(?:^|[-_\/])(?:MS|MST|MSS|MOS|MTS|MET|MEST)(?:[-_\/]|$)/u', $upper);
    }

    protected static function filenameHasShopDrawingCode(string $upper): bool
    {
        if (preg_match('/SHOP\s*DRAWING|(?:^|[-_\/])(?:SD|SDR|SDS)(?:[-_\/]|$)/u', $upper)) {
            return true;
        }

        // Tanseeq "ST for Cast-in-situ …" shop/setting-out sheets (not STREET / CAST).
        return (bool) preg_match('/(?:^|[-_\/])ST(?:[-_\/]|$)/u', $upper)
            && (bool) preg_match('/\bST\s+FOR\b/u', $upper);
    }

    protected static function filenameHasWorkInspectionCode(string $upper): bool
    {
        if (preg_match('/WORK\s*INSPECTION|(?:^|[^A-Z0-9])WIR(?:[^A-Z0-9]|$)/u', $upper)) {
            return true;
        }

        if (preg_match('/MAT-IR/u', $upper)) {
            return false;
        }

        return (bool) preg_match('/(?:^|[-_\/])IR(?:[-_\/]|$)/u', $upper);
    }

    /**
     * OCR often captures the printed form label instead of the filled-in value.
     */
    protected static function isGenericFormLabel(string $value): bool
    {
        $value = trim($value);

        if (preg_match(
            '/^(?:contract\s+document\s+ref\.?|contract\s+title|contract\s+no\.?|manufacturer\s*\/?\s*supplier|material\s+description|submittal\s+title|document\s+type|document\s+ref\.?|document\s+no\.?|doc\s+trans\s+no\.?|reference(?:\s*(?:no\.?|number))?|subject|description|date|re-?submittal|new\s+submittal|submittal(?:\s*(?:nr|no\.?|number))?|raised\s+by|contractor(?:\'s)?\s+auth(?:orized)?(?:\s+signature(?:\s*&?\s*stamp)?)?|action\s+required|for\s+approval|for\s+review(?:\s*&?\s*comments)?|for\s+information(?:\s*&?\s*record)?|intended\s+use|rev(?:ision)?(?:\s*no\.?)?)$/i',
            $value
        )) {
            return true;
        }

        // Form / folder type names are not a Title/Description value.
        foreach (self::allDocumentTypes() as $type) {
            if (strcasecmp($type, $value) === 0) {
                return true;
            }
        }

        return (bool) preg_match(
            '/^(?:material\s+submittal|material\s+inspection\s+request|request\s+for\s+information(?:\s*\(rfi\))?|method\s+statement|shop\s+drawing|work\s+inspection(?:\s+request)?|engineers?\s+instruction(?:\s*\(\s*ei\s*\))?(?:\s+form)?|employers?\s+instruction(?:\s*\(\s*ei\s*\))?(?:\s+form)?)$/i',
            $value
        );
    }

    protected static function looksLikeFormReference(string $value): bool
    {
        return self::looksLikeRegisterCode($value)
            || self::looksLikeLetterReference($value)
            || self::looksLikeProjectDocumentCode($value);
    }

    /**
     * Prefer the uploaded register when OCR returned a blank, cut-off, catalogue,
     * Subject-* token, or a sibling title-block number for a different sheet.
     */
    protected static function shouldPreferFilenameRegister(
        string $ocrReference,
        string $filenameReference,
        string $nameWithoutExt,
        bool $filenameMayFillGaps,
        bool $filenameMayCorrectRef,
        bool $pageSubjectMissing,
        string $ocrSubject = '',
        string $filenameSubject = ''
    ): bool {
        if (! self::looksLikeFormReference($filenameReference)) {
            return false;
        }
        if (! self::looksLikeFormReference($ocrReference)) {
            // Non-register OCR token → replace. Blank OCR ref → invent for empty/junk
            // pages, not when the form already gave a clean subject with no Doc No.
            if ($ocrReference !== '') {
                return $filenameMayCorrectRef;
            }
            $filenameSubjectExtendsPage = $filenameSubject !== ''
                && $ocrSubject !== ''
                && mb_strlen($filenameSubject) > mb_strlen($ocrSubject) + 12
                && stripos($filenameSubject, $ocrSubject) === 0;

            return $filenameMayFillGaps
                && ($pageSubjectMissing
                    || self::subjectLooksLikeVendorChrome($ocrSubject)
                    || $filenameSubjectExtendsPage);
        }
        if (! $filenameMayCorrectRef) {
            return false;
        }
        if (strcasecmp($ocrReference, $filenameReference) === 0) {
            return false;
        }
        if (self::referenceExtends($ocrReference, $filenameReference)) {
            return true;
        }
        if (preg_match('/^Subject(?:[-_].*)?$/i', $ocrReference) || preg_match('/^\d{2}-\d{3,}-/', $ocrReference)) {
            return true;
        }
        if (preg_match('/-P\d{2}$/i', $ocrReference) && preg_match('/-PAR-\d{3,}/i', $filenameReference)) {
            return true;
        }

        // Drawing sheet file (EHLD-PSE-SD-…) must beat project-slug OCR like EDEN-HILLS-001.
        if (self::looksLikeDrawingSheetRegister($filenameReference)
            && (self::looksLikeWeakProjectSlugReference($ocrReference)
                || ! self::looksLikeDrawingSheetRegister($ocrReference))) {
            return true;
        }

        // Filename OCR often turns WIM→WIN (M/N). Keep the title-block Drawing No when that
        // is the only difference (PSE1008-WIM-SD-CL-DI-08 beats PSE1008-WIN-… from the file name).
        if (self::referencesDifferOnlyByOcrConfusion($ocrReference, $filenameReference)) {
            return false;
        }

        // Sibling Drawing No on the same sheet (PEE1006-…-048) must not replace the uploaded file
        // (PSE1008-…-DI-08). Filename / this sheet's Drawing No always wins.
        if (self::looksLikeDrawingSheetRegister($filenameReference)
            && self::looksLikeDrawingSheetRegister($ocrReference)
            && ! self::referencesAreSameDocument($ocrReference, $filenameReference)
            && ! self::referenceExtends($ocrReference, $filenameReference)
            && ! self::referenceExtends($filenameReference, $ocrReference)) {
            return true;
        }

        $ocrParts = array_values(array_filter(explode('-', strtoupper($ocrReference))));
        $fileParts = array_values(array_filter(explode('-', strtoupper($filenameReference))));
        $common = 0;
        foreach ($ocrParts as $index => $part) {
            if (($fileParts[$index] ?? null) === $part) {
                $common++;
            } else {
                break;
            }
        }

        // Same project/discipline head, different sheet/document tail → keep the uploaded file.
        return $common >= 3
            && self::filenameHasStructuredRegisterCode(strtoupper($nameWithoutExt));
    }

    /**
     * Shop drawing sheet number, e.g. EHLD-PSE-SD-LD-EGL-001.
     */
    protected static function looksLikeDrawingSheetRegister(string $reference): bool
    {
        $reference = strtoupper(trim($reference));
        if ($reference === '') {
            return false;
        }

        return (bool) preg_match('/-(?:SD|SDR|SDS)-(?:[A-Z0-9]+-)+\d+$/i', $reference)
            || (bool) preg_match('/^EHLD-(?:[A-Z0-9]+-){2,}\d+$/i', $reference);
    }

    /**
     * Project branding slug mistaken for Drawing Number (e.g. EDEN-HILLS-001).
     */
    protected static function looksLikeWeakProjectSlugReference(string $reference): bool
    {
        $reference = strtoupper(trim($reference));
        if ($reference === '' || self::looksLikeDrawingSheetRegister($reference)) {
            return false;
        }

        return (bool) preg_match('/^[A-Z]{3,}-(?:HILLS|VILLAS|ESTATE|BEACH|BAY|GATE)-\d{1,4}$/i', $reference)
            || ((bool) preg_match('/^[A-Z]{3,}-[A-Z]{3,}-\d{1,4}$/i', $reference)
                && substr_count($reference, '-') === 2
                && ! preg_match('/-(?:SD|MAT|MTS|MIR|RFI|WIR|NCR|MST|EMI)-/i', $reference));
    }

    protected static function subjectLooksLikeVendorChrome(string $subject): bool
    {
        $subject = trim($subject);
        if ($subject === '') {
            return false;
        }

        return (bool) preg_match(
            '/^(?:PROJECT\s*:)|KEY\s*PLAN\s*:|PO\s*Box\s*:|TANSEEQ\s+PROJECTS|\bGAF\b|L\.?L\.?C\.?\s+MATERIAL\s+SUBMITTAL|MATERIAL\s+SUBMITTAL\s*$|Urban\s+Design\s*&\s*Landscape|H\s*&\s*H\s+DEVELOPMENT/i',
            $subject
        );
    }

    /**
     * Universal: value of Ref. No / Reference No / Ref: on ANY document.
     * Wins over Contract Ref, Material Submittal Ref, Drawing No, WTRAN.
     */
    public static function primaryRefNoField(string $text): string
    {
        $fromHeader = self::headerSubmittalRefNo($text);
        if ($fromHeader !== '') {
            return $fromHeader;
        }

        return self::letterHeaderRef($text);
    }

    /**
     * Header Ref. No / Reference No on MIR / Shop Drawing / Material Approval / all forms.
     * Must win over Material Submittal Ref. No. and table DRAWING NO.
     */
    protected static function headerSubmittalRefNo(string $text): string
    {
        $patterns = [
            '/(?:^|\n)\s*Ref\.?\s*No\.?\s*[:\-]?\s*([A-Z0-9][A-Z0-9\-_.\/ ]{4,100})/im',
            '/(?:^|\n)\s*Reference\s*No\.?\s*[:\-]?\s*([A-Z0-9][A-Z0-9\-_.\/ ]{4,100})/im',
            '/(?:^|\n)\s*Reference\s*Number\s*[:\-]?\s*([A-Z0-9][A-Z0-9\-_.\/ ]{4,100})/im',
        ];
        $best = '';
        $bestScore = -1;
        foreach ($patterns as $re) {
            if (! preg_match_all($re, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($matches as $m) {
                $full = (string) $m[0][0];
                $offset = (int) $m[0][1];
                $prefix = strtoupper(substr($text, max(0, $offset - 56), 56));
                // Never take Material Submittal / Approval Submittal / Drawing Ref / Contract as Ref. No.
                if (preg_match(
                    '/(?:DRAWING|DWG|SPEC|BQ|COC|COMPUTER\s+FILE|FILE|CONTRACT|APPROVAL|MATERIALS?\s+APPROVAL\s+SUBMITTAL|MATERIAL\s+SUBMITTAL)\s*$/i',
                    trim($prefix)
                )) {
                    continue;
                }
                if (preg_match('/Material\s+Submittal\s+Ref/i', $full)
                    || preg_match('/Materials?\s+Approval\s+Submittal\s+Ref/i', substr($text, max(0, $offset - 40), 80))
                    || preg_match('/Contract\s+Ref/i', substr($text, max(0, $offset - 24), 40))
                    || preg_match('/APPROVAL\s+Reference/i', substr($text, max(0, $offset - 28), 48))) {
                    continue;
                }
                $raw = preg_replace('/\s+/', '', trim((string) $m[1][0])) ?? '';
                $candidate = self::stripSpuriousReferencePrefix($raw);
                if ($candidate === '' || self::looksLikeContractReference($candidate)) {
                    continue;
                }
                if (! self::looksLikeFormReference($candidate) && ! self::looksLikeLetterReference($candidate)) {
                    continue;
                }
                if (self::looksLikeSecondarySubmittalReference($candidate)) {
                    continue;
                }
                $score = self::primaryDocumentRefScore($candidate);
                // Earlier on the page (header) beats later body refs.
                $score += max(0, 20 - (int) floor($offset / 800));
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = strtoupper($candidate);
                }
            }
        }

        return $best;
    }

    /**
     * Linked Material Submittal Ref (MS-…) is not the MIR/WIR document Ref. No.
     */
    public static function looksLikeSecondarySubmittalReference(string $value): bool
    {
        $value = strtoupper(trim($value));
        if ($value === '') {
            return false;
        }

        // Linked MS-/MAS- on an MIR form — not PSE…-MAT-… Material Approval Reference No.
        if (preg_match('/^(?:PSE|DHE|PIC|AMA|EHLD|[A-Z]{2,6}\d*)-/i', $value)
            && preg_match('/-(?:MAT|MTS|MIR|SD)-/i', $value)) {
            return false;
        }

        return (bool) preg_match('/^(?:MS|MAS)-[A-Z0-9]/i', $value)
            && ! preg_match('/^(?:MIR|WIR|RFI|NCR|EMI|LTR)-/i', $value);
    }

    /**
     * Prefer MIR/WIR/RFI/NCR/LTR document refs over linked MS-/project codes.
     */
    protected static function primaryDocumentRefScore(string $value): int
    {
        $value = strtoupper(trim($value));
        if (preg_match('/^(?:MIR|WIR|RFI|NCR|EMI|LTR|LOR)-/i', $value)
            || preg_match('/-(?:MIR|WIR|RFI|NCR|EMI|LTR)-/i', $value)) {
            return 100;
        }
        if (preg_match('/-(?:SD|SDR|SDS|MST|MET)-/i', $value)) {
            return 80;
        }
        if (self::looksLikeSecondarySubmittalReference($value)) {
            return 10;
        }

        return 50;
    }

    /**
     * Cover sheets that carry Ref. No separately from a DRAWING NO table.
     */
    protected static function looksLikeSubmittalCoverForm(string $text): bool
    {
        return (bool) preg_match(
            '/Shop\s+Drawing\s+Submittal|Shop\s+Drawing\(s\)\s+Number\s*(?:&|and)\s*Title|MATERIAL\s+APPROVAL(?:\s+REQUEST)?\b|Material\s+Approval\s+Submittal/i',
            $text
        );
    }

    /**
     * Shop Drawing Submittal: "Shop Drawing(s) Number & Title : …".
     */
    protected static function extractShopDrawingNumberAndTitle(string $normalized): string
    {
        if (! preg_match(
            '/Shop\s+Drawing(?:s|\(s\))?\s+Number\s*(?:&|and)\s*Title\s*[:\-]?\s*([^\n]{8,240})/i',
            $normalized,
            $m
        )) {
            return '';
        }

        $value = trim(preg_replace('/\s+/', ' ', (string) $m[1]) ?? '');
        $value = preg_replace(
            '/\s*(?:SL\s*NO|DRAWING\s*NO|TITLE\s*|REV(?:ISION)?)\s*.*$/i',
            '',
            $value
        ) ?? $value;
        $value = trim($value, " \t-–:|");
        if ($value === '' || self::isJunkSubject($value) || self::isGenericFormLabel($value)) {
            return '';
        }

        return $value;
    }

    /**
     * Title-block Drawing Number or Computer File Reference Number for standalone sheets.
     * Not used when a cover form already has Ref. No.
     */
    protected static function drawingNumberFromTitleBlock(string $text): string
    {
        if (self::primaryRefNoField($text) !== '') {
            return '';
        }
        if (self::looksLikeSubmittalCoverForm($text)) {
            return '';
        }

        $patterns = [
            '/(?:^|\n)\s*DRAWING\s+(?:NO\.?|NUMBER)\s*[:\-]?\s*(?:\R\s*)*([A-Z0-9]+(?:[-_\/.][A-Z0-9]+){2,})/i',
            // COMPUTER FILE REFERENCE NUMBER → EHLD-PSE-SD-LD-EGL-001.DWG
            '/COMPUTER\s+FILE\s+REFERENCE\s+NUMBER\s*[:\-]?\s*(?:\R\s*)*([A-Z0-9]+(?:[-_\/.][A-Z0-9]+){2,}(?:\.(?:DWG|PDF|DXF))?)/i',
        ];
        foreach ($patterns as $re) {
            if (! preg_match($re, $text, $m)) {
                continue;
            }
            $raw = preg_replace('/\.(?:DWG|PDF|DXF)\s*$/i', '', trim((string) $m[1])) ?? trim((string) $m[1]);
            $code = self::stripSpuriousReferencePrefix(strtoupper($raw));
            if ($code !== '' && self::looksLikeDrawingSheetRegister($code)) {
                return $code;
            }
            if ($code !== '') {
                return $code;
            }
        }

        return '';
    }

    /**
     * OCR sometimes glues "Number" onto the next register: NUMBER-EHLD-….
     */
    protected static function stripSpuriousReferencePrefix(string $reference): string
    {
        $reference = trim($reference);
        if ($reference === '') {
            return '';
        }

        $stripped = preg_replace(
            '/^(?:REQUIRED|SERIES|ACTION\s*REQUIRED|NUMBER|REFERENCE|DOCUMENT|DRAWING|NO|DOC)\s*[-_\/.]?\s*/i',
            '',
            $reference
        ) ?? $reference;
        $stripped = trim($stripped);

        // Drop Contract Title / SERIES- / second code glued after a typed register serial.
        if (preg_match(
            '/\b((?:DHE|PSE|PIC|AMA|EHLD|[A-Z]{2,6}\d*)-[A-Z0-9]+-(?:MTS|MAT|MAR|MIR|MST|MET|RFI|WIR|SD|SDR|SDS|MS)-(?:[A-Z0-9]+-)*\d+)\b/i',
            $stripped,
            $typed
        )) {
            return strtoupper($typed[1]);
        }
        if (preg_match(
            '/((?:[A-Z0-9]+-){2,}(?:MTS|MAT|MAR|MIR|MST|MET|RFI|WIR|SD|SDR|SDS|MS)-(?:[A-Z]+-)*\d+)/i',
            $stripped,
            $typed
        )) {
            $code = strtoupper($typed[1]);
            $code = preg_replace('/^(?:REQUIRED|SERIES|NUMBER|DOCUMENT)-/i', '', $code) ?? $code;

            return $code;
        }

        if ($stripped !== '' && self::looksLikeFormReference($stripped)) {
            return strtoupper($stripped);
        }

        return self::looksLikeFormReference($reference) ? strtoupper($reference) : '';
    }

    /**
     * Bare project / memo document ids used as the left side of filenames
     * (e.g. PSE20241028 - Eden Hills - Internal Memo).
     */
    protected static function looksLikeProjectDocumentCode(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || str_contains($value, ' ')) {
            return false;
        }

        return (bool) preg_match('/^(?:PSE|WME|TVD|PRO|PRJ|IMO|MEM|DMS)[A-Z0-9]*\d{5,}$/i', $value)
            || (bool) preg_match('/^[A-Z]{2,6}\d{6,12}$/i', $value);
    }

    /**
     * Workflow transmittal: the attachment Document No is the reference.
     * The mail's REFERENCE NUMBER (AMA…-WTRAN-…) is not.
     */
    protected static function attachmentDocumentNumber(string $text): string
    {
        $text = preg_replace('/(?<=[A-Z0-9])-[ \t\r\n]+(?=[A-Z0-9]{2,})/i', '-', $text) ?? $text;
        $text = preg_replace('/(?<=[A-Z0-9])[ \t\r\n]+(?=[A-Z]{2,6}(?:-[A-Z0-9]+){1,})/i', '-', $text) ?? $text;
        if (! preg_match_all('/DOCUMENT\s+NO\.?/i', $text, $labels, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $best = '';
        foreach ($labels[0] as $label) {
            $pos = (int) $label[1] + strlen((string) $label[0]);
            foreach (self::registerCodesIn(substr($text, $pos, 800)) as $code) {
                if (preg_match('/-WTRAN-|-EMPI-/i', $code)) {
                    continue;
                }
                if (strlen($code) > strlen($best)) {
                    $best = $code;
                }
            }
        }

        return $best;
    }

    /**
     * Aconex header: REFERENCE NUMBER is the document reference. MAIL NUMBER is not.
     */
    protected static function explicitReferenceNumber(string $text): string
    {
        $text = preg_replace('/(?<=[A-Z0-9])-[ \t\r\n]+(?=[A-Z0-9]{2,})/i', '-', $text) ?? $text;
        $text = preg_replace('/(?<=[A-Z0-9])[ \t\r\n]+(?=[A-Z]{2,4}-\d{2,})/i', '-', $text) ?? $text;
        if (! preg_match('/REFERENCE\s+NUMBER/i', $text, $label, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $labelPos = (int) $label[0][1];
        // WTRAN is the mail/workflow number, not the filed document reference.
        // Prefer attachment Document No / EI No from surrounding text instead.

        $mailNumber = '';
        if (preg_match('/MAIL\s+NUMBER\s*[:\-]?\s*(?:\R\s*)?([A-Z0-9]+(?:[-_\/][A-Z0-9]+){2,})/i', $text, $mail)
            && self::looksLikeFormReference((string) $mail[1])) {
            $mailNumber = strtoupper((string) $mail[1]);
        }

        if (preg_match('/MAIL\s+NUMBER\s+REFERENCE\s+NUMBER/i', $text, $label, PREG_OFFSET_CAPTURE)) {
            $pos = (int) $label[0][1];
            $afterCodes = self::registerCodesIn(substr($text, $pos + strlen((string) $label[0][0]), 800));
            if (count($afterCodes) >= 2) {
                return $afterCodes[1];
            }
            $beforeLines = preg_split('/\R/u', substr($text, 0, $pos)) ?: [];
            $checked = 0;
            for ($i = count($beforeLines) - 1; $i >= 0 && $checked < 3; $i--) {
                if (trim($beforeLines[$i]) === '') {
                    continue;
                }
                $checked++;
                $lineCodes = self::registerCodesIn($beforeLines[$i]);
                if (count($lineCodes) >= 2) {
                    return $lineCodes[count($lineCodes) - 1];
                }
            }
            if (count($afterCodes) === 1 && ($mailNumber === '' || $afterCodes[0] !== $mailNumber)) {
                return $afterCodes[0];
            }
        }

        if (! preg_match('/REFERENCE\s+NUMBER(.{0,500})/is', $text, $after)) {
            return '';
        }
        foreach (self::registerCodesIn((string) $after[1]) as $code) {
            if ($mailNumber !== '' && $code === $mailNumber) {
                continue;
            }

            return $code;
        }

        return '';
    }

    /**
     * @return list<string>
     */
    protected static function registerCodesIn(string $blob): array
    {
        if (! preg_match_all('/[A-Z0-9]+(?:[-_\/][A-Z0-9]+){2,}/i', $blob, $found)) {
            return [];
        }
        $codes = [];
        foreach ($found[0] as $code) {
            $code = strtoupper(trim((string) $code));
            if ($code !== '' && self::looksLikeFormReference($code) && ! self::looksLikeDateToken($code)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Mail Type "Employers Instruction" is the folder, even if the letter mentions an inspection.
     */
    protected static function folderFromEmployerInstruction(string $text): string
    {
        $head = substr($text, 0, 2500);
        if (preg_match('/MAIL\s+TYPE\s*[:\-]?\s*(?:\R\s*)?([^\n]{0,80})/i', $head, $mailType)) {
            $value = strtoupper(trim((string) $mailType[1]));
            if (preg_match('/(?:EMPLOYER|ENGINEER)\'?S?\s+INSTRUCTION/', $value)) {
                return 'Engineers Instruction';
            }
        }
        if (preg_match('/(?:^|\n)\s*(?:EMPLOYER|ENGINEER)\'?S?\s+INSTRUCTION\b/i', $head)) {
            return 'Engineers Instruction';
        }
        if (preg_match('/(?:EMPLOYER|ENGINEER)\'?S?\s+INSTRUCTION(?:_|\s*[-–])/i', $head)) {
            return 'Engineers Instruction';
        }

        return 'Other';
    }

    protected static function firstFormReferenceIn(string $blob): string
    {
        $blob = trim($blob);
        if ($blob === '') {
            return '';
        }

        // Rejoin a register code wrapped after a hyphen: "PSE2024-1011-PRS-\nPAR-MIR-HLS-00042".
        $blob = preg_replace('/(?<=[A-Z0-9])-[ \t\r\n]+(?=[A-Z0-9]{2,})/i', '-', $blob) ?? $blob;
        $blob = preg_replace('/(?<=[A-Z0-9])[ \t\r\n]+(?=[A-Z]{2,4}-\d{2,})/i', '-', $blob) ?? $blob;

        $found = [];
        if (preg_match_all('/[A-Z0-9]+(?:[-_\/.][A-Z0-9]+){2,}/i', $blob, $m)) {
            foreach ($m[0] as $token) {
                $token = trim((string) $token);
                if ($token === '' || self::looksLikeDateToken($token) || ! self::looksLikeFormReference($token)) {
                    continue;
                }
                $found[] = $token;
            }
        }

        $found = array_values(array_filter($found, static function (string $code) use ($found): bool {
            $upper = strtoupper($code);
            foreach ($found as $other) {
                $longer = strtoupper($other);
                if ($longer !== $upper && str_starts_with($longer, $upper.'-')) {
                    return false;
                }
            }

            return true;
        }));

        if ($found === []) {
            $direct = trim(preg_replace('/\s+/', ' ', strtok($blob, "\n") ?: $blob));
            $direct = preg_replace('/\s*(?:REV(?:ISION)?|DATE|DISCIPLINE)\s*[:\-].*$/i', '', $direct) ?? $direct;
            $direct = trim($direct);

            return ($direct !== '' && self::looksLikeFormReference($direct)) ? $direct : '';
        }

        usort($found, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $found[0];
    }

    /**
     * True when $candidate is the same register with the wrapped head restored.
     * PAR-MIR-HLS-00042 extends to PSE2024-1011-PRS-PAR-MIR-HLS-00042.
     */
    public static function referenceExtends(string $current, string $candidate): bool
    {
        $current = strtoupper(trim(preg_replace('/-\(\d{2}\)$/', '', trim($current)) ?? trim($current)));
        $candidate = strtoupper(trim(preg_replace('/-\(\d{2}\)$/', '', trim($candidate)) ?? trim($candidate)));
        if ($current === '' || $current === '—' || $candidate === '' || $candidate === '—' || $current === $candidate) {
            return false;
        }
        if (str_ends_with($candidate, $current)) {
            $at = strlen($candidate) - strlen($current);

            return $at > 0 && ($candidate[$at - 1] ?? '') === '-';
        }
        // OCR kept only the start of the register: PSE2024-1011-PRS → …-PAR-MIR-HLS-00006.
        if (str_starts_with($candidate, $current)) {
            return ($candidate[strlen($current)] ?? '') === '-';
        }

        // OCR dropped a middle segment: JH-INF-WIR-PSC-PAR-3104 → JH-INF-WIR-IRR-PSC-PAR-3104.
        return self::sameRegisterWithInsertedSegments($current, $candidate);
    }

    /**
     * Same document number with extra segments in the filename register.
     */
    protected static function sameRegisterWithInsertedSegments(string $current, string $candidate): bool
    {
        $currentParts = array_values(array_filter(explode('-', $current), static fn (string $part): bool => $part !== ''));
        $candidateParts = array_values(array_filter(explode('-', $candidate), static fn (string $part): bool => $part !== ''));
        if (count($currentParts) < 3 || count($candidateParts) <= count($currentParts)) {
            return false;
        }

        $currentTail = $currentParts[array_key_last($currentParts)];
        $candidateTail = $candidateParts[array_key_last($candidateParts)];
        if ($currentTail !== $candidateTail || ! preg_match('/^\d{3,}$/', $currentTail)) {
            return false;
        }

        $index = 0;
        foreach ($currentParts as $part) {
            $found = false;
            while ($index < count($candidateParts)) {
                if ($candidateParts[$index] === $part) {
                    $found = true;
                    $index++;
                    break;
                }
                $index++;
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }

    protected static function looksLikeDateToken(string $value): bool
    {
        return (bool) preg_match(
            '/^\d{1,2}[-.\/](?:[A-Za-z]{3,}|\d{1,2})[-.\/]\d{2,4}$/',
            trim($value)
        );
    }

    protected static function looksLikeLetterReference(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || self::looksLikeContractReference($value)) {
            return false;
        }

        return (bool) preg_match(
            '/(?:\/|-)L\d{3,4}(?:\/|-)\d{2,4}\b|(?:^|[-_\/])LTR[-_\/]|^[A-Z0-9]+(?:-[A-Z0-9]+){2,}\d+$|^[A-Z0-9]+(?:\/[A-Z0-9]+){2,}/i',
            $value
        );
    }

    /**
     * Contract Ref like ALJADA/MWC/519 — not the letter Document Ref.
     */
    public static function looksLikeContractReference(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (preg_match('/(?:^|[-_\/])(?:LTR|LOR|EMI|NCR|RFI|MIR|MAT|MTS|SD)(?:[-_\/]|$)/i', $value)) {
            return false;
        }

        // Slashy contract codes: ALJADA/MWC/519
        return (bool) preg_match('/^[A-Z][A-Z0-9]{2,}(?:\/[A-Z0-9]+){1,4}$/i', $value);
    }

    /**
     * Letterhead "Ref: 700478-P2-S-LTR-0245" — never "Contract Ref: …".
     */
    protected static function letterHeaderRef(string $text): string
    {
        if (! preg_match_all(
            '/(?:^|\n)([^\n]{0,40})(?:\bRef(?:erence)?\b)\s*[:\-]\s*([A-Z0-9][A-Z0-9\-\/]{5,120})/imu',
            $text,
            $matches,
            PREG_SET_ORDER
        )) {
            return '';
        }

        $best = '';
        foreach ($matches as $m) {
            $prefix = trim((string) ($m[1] ?? ''));
            if (preg_match('/Contract\s*$/i', $prefix) || preg_match('/\bContract\b/i', $prefix)) {
                continue;
            }
            $candidate = strtoupper(trim((string) $m[2]));
            $candidate = preg_replace('/\s+/', '', $candidate) ?? $candidate;
            if ($candidate === '' || self::looksLikeContractReference($candidate)) {
                continue;
            }
            if (preg_match('/-LTR-|-LOR-|\bLTR\b/i', $candidate)
                || self::looksLikeLetterReference($candidate)
                || self::looksLikeRegisterCode($candidate)) {
                if (strlen($candidate) > strlen($best)) {
                    $best = $candidate;
                }
            }
        }

        return $best;
    }

    protected static function looksLikeRegisterCode(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || str_contains($value, ' ') || self::isGenericFormLabel($value)) {
            return false;
        }
        if (preg_match('/\.(?:com|html?|php|org|net)\b|aconex|^https?:/i', $value)) {
            return false;
        }
        if (! preg_match('/^[A-Z0-9]+(?:[-_\/.][A-Z0-9]+){1,}$/i', $value)) {
            return false;
        }

        if (preg_match('/^Subject(?:[-_].*)?$/i', $value) || preg_match('/^Ref(?:erence)?(?:[-_].*)?$/i', $value)) {
            return false;
        }
        // Catalogue / inspection sheet numbers, not document registers.
        if (preg_match('/^\d{2}-\d{3,}-[A-Z0-9]+(?:-[A-Z0-9]+)+$/i', $value)) {
            return false;
        }

        foreach (preg_split('/[-_\/.]+/', $value) as $part) {
            if (preg_match('/^(?:submittal|material|description|drawing|revision|cable|armoured|flexible|pipes?|fittings?|accessories|isolator|conduits?|operation|maintenance|manual|hardscape|softscape|package|signage|works|prequalification|finding|instruction|transmittal|subject|com|html?|https?|www|aconex|php|org|net)$/i', $part)) {
                return false;
            }
            if (strlen($part) >= 10 && preg_match('/[AEIOUaeiou].*[AEIOUaeiou]/', $part)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Read Title & Description / Material Description / Drawing Title until the next form box.
     */
    protected static function extractLabeledSubject(string $normalized): string
    {
        // Shop Drawing Submittal cover: "Shop Drawing(s) Number & Title" is Subject (not table TITLE).
        $fromNumberAndTitle = self::extractShopDrawingNumberAndTitle($normalized);
        if ($fromNumberAndTitle !== '') {
            return $fromNumberAndTitle;
        }

        // CVI: Subject line on Confirmation of Verbal Instruction form.
        $fromCviSubject = self::extractCviSubjectField($normalized);
        if ($fromCviSubject !== '') {
            return $fromCviSubject;
        }

        // EI General Information: Subject row (not "Employer Instruction (EI) Form" banner).
        $fromEiSubject = self::extractEmployerInstructionSubject($normalized);
        if ($fromEiSubject !== '') {
            return $fromEiSubject;
        }

        // MATERIAL SUBMITTAL / MATERIAL APPROVAL: Subject = material name, never Contract Title.
        $isMaterialForm = self::pageLooksLikeMaterialSubmittalOrApproval($normalized);
        if ($isMaterialForm) {
            $fromMaterialName = self::extractMaterialNameForSubmittal($normalized);
            if ($fromMaterialName !== '') {
                return $fromMaterialName;
            }
        }

        // MATERIAL APPROVAL: Material: field is Subject (e.g. Steel Reinforcement).
        $fromMatApproval = self::extractMaterialApprovalMaterialField($normalized);
        if ($fromMatApproval !== '') {
            return $fromMatApproval;
        }

        // Form-specific boxes win over later checklist rows and boilerplate paragraphs.
        // Drawing Title first so shop-drawing title blocks are not filled with PROJECT/KEY PLAN.
        $fromDrawingTitle = self::extractDrawingTitleField($normalized);
        if ($fromDrawingTitle !== '') {
            return $fromDrawingTitle;
        }

        // NCR / RFI: Title / Subject is the document description stored in Subject.
        $fromTitleSubject = self::extractTitleSubjectField($normalized);
        if ($fromTitleSubject !== '') {
            return $fromTitleSubject;
        }

        $fromMaterialTitle = self::extractMaterialTitleField($normalized);
        if ($fromMaterialTitle !== '') {
            return $fromMaterialTitle;
        }

        $fromMaterialsForInspection = self::extractMaterialsForInspectionField($normalized);
        if ($fromMaterialsForInspection !== '') {
            return $fromMaterialsForInspection;
        }

        $fromMirInspectionDescription = self::extractDescriptionOfMaterialsForInspectionField($normalized);
        if ($fromMirInspectionDescription !== '') {
            return $fromMirInspectionDescription;
        }

        $fromTitleAndDescription = self::extractTitleAndDescriptionField($normalized);
        if ($fromTitleAndDescription !== '') {
            return $fromTitleAndDescription;
        }

        $fromMirDescription = self::extractMaterialInspectionDescriptionPhrase($normalized);
        if ($fromMirDescription !== '') {
            return $fromMirDescription;
        }

        $fromInspectionItem = self::extractInspectionItemDescriptionField($normalized);
        if ($fromInspectionItem !== '') {
            return $fromInspectionItem;
        }

        $fromInspectionRequestPhrase = self::extractInspectionRequestDescriptionPhrase($normalized);
        if ($fromInspectionRequestPhrase !== '') {
            return $fromInspectionRequestPhrase;
        }

        $fromDescriptionOfMaterial = self::extractDescriptionOfMaterialField($normalized);
        if ($fromDescriptionOfMaterial !== '') {
            return $fromDescriptionOfMaterial;
        }

        // Material Submittal table: "Description" column cell under the header (before Contract Title).
        $fromDescriptionColumn = self::extractTableDescriptionColumn($normalized);
        if ($fromDescriptionColumn !== '') {
            return $fromDescriptionColumn;
        }

        // No Subject / Title / Description → Material: field (e.g. Steel Reinforcement).
        // Prefer material name over Contract Title on every document type.
        $fromMaterial = self::extractMaterialField($normalized);
        if ($fromMaterial !== '') {
            return $fromMaterial;
        }

        // Material Submittal / Approval: never use Contract Title / Project as Subject.
        if (! $isMaterialForm) {
            $fromContractTitle = self::extractContractTitleField($normalized);
            if ($fromContractTitle !== '') {
                return $fromContractTitle;
            }
        }

        // All document types: Subject = Description / Title field on the form.
        $labels = [
            'TITLE\s*/\s*SUBJECT',
            'TITLE\s*(?:AND|OR|&)\s*(?:SUBJECT|DESCRIPTION)',
            'DESCRIPTION\s+OF\s+WORKS?\s+TO\s+BE\s+INSPECTED(?:\s+AND\s*/?\s*OR\s+TESTED)?',
            'DESCRIPTION\s+OF\s+ITEM\s*/\s*AREA\s+TO\s+BE\s+INSPECTED',
            'AREA\s+TO\s+BE\s+INSPECTED',
            'MATERIAL\s*DESCRIPTION',
            'DESCRIPTION\s+OF\s+MATERIALS?',
            'ITEM\s+DESCRIPTION',
            'DRAWING\s*TITLE',
            'TITLE\s+OF\s+(?:THE\s+)?DRAWING',
            'DRAWING\s*DESCRIPTION',
            'DESCRIPTION\s+OF\s+WORKS?',
            'WORK\s*DESCRIPTION',
            'NATURE\s+OF\s+WORKS?',
            'SCOPE\s+OF\s+WORKS?',
            'LOCATION\s+OF\s+WORKS?',
            'MATERIALS?\s+FOR\s+INSPECTION',
            'NATURE\s+OF\s+INSPECTION',
            'METHOD\s*STATEMENT\s*TITLE',
            'TITLE\s+OF\s+METHOD\s+STATEMENT',
            'DESCRIPTION\s+OF\s+ACTIVITY',
            'ACTIVITY\s+DESCRIPTION',
            'SUBJECT\s*[:\-]',
            'TITLE\s*[:\-]',
        ];
        if (! $isMaterialForm) {
            array_splice($labels, -2, 0, ['CONTRACT\s+TITLE']);
        }
        $stop = 'Document\s+Type\s*[:\-]?|Area\s+of\s+Use\s*[:\-]?|Specification(?:\s+Clause)?\s+Ref|Drawing\s+(?:No|Number|Ref(?:erence)?(?:\s*No)?)|Local\s+Supplier'
            .'|Received(?:\s+by)?|Enclosures?|Contractor(?:\'s)?\s+(?:Certification|Remarks)|B\.?O\.?Q\.?\s+Item'
            .'|Section\s+[A-Z0-9]|Submittal\s+Details|DWG\s*Ref|Item\s+Ref(?:\.?\s*No)?'
            .'|Attachments?|\bDate\b|Ref(?:erence)?\.?\s*[:\-]|\bScale\s*[:\-]|\bRev(?:ision)?\s*:'
            .'|With\s+reference|Dear\s+Sir|Date\s+of\s+Inspection|Time\s+of\s+Inspection|Discipline'
            .'|Computer\s+File|KEY\s*PLAN|Drawn\s+By|Checked\s+By|Approved\s+By|Concept\s+Architect|Landscape\s+Architect|Main\s+Contractor';
        $descriptionStop = $stop.'|Manufacturer|Purpose\s*(?:&(?:amp;)?|AND)\s*Location|Submittal\s+Checklist|Table\s+of\s+Contents'
            .'|Location\s+(?:Where\s+Item(?:\s+will\s+be\s+used)?|of\s+(?:the\s+)?(?:item|works?|area)|[A-Z0-9])'
            .'|Where\s+(?:the\s+)?Item\s+will\s+be\s+used|Nature\s+of\s+Inspection|Requested\s+(?:by|date)|Inspection\s+Date'
            .'|(?<![A-Za-z])Location(?=\s*:|\s+[A-Z0-9])';

        foreach ($labels as $label) {
            if (! preg_match(
                '~(?:^|\n)\s*'.$label.'\s*[:\-]?\s*(.{1,700}?)(?=(?:\n|\s+)(?:'.$descriptionStop.')|\z)~is',
                $normalized,
                $m
            )) {
                continue;
            }

            $candidate = trim(preg_replace('/\s+/', ' ', (string) $m[1]));
            $candidate = self::cleanOcrSubject($candidate);
            if ($candidate !== '' && ! self::isJunkSubject($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Cover heading when the page has no Subject: label, such as an O&M manual or prequalification.
     */
    protected static function extractCoverTitleLine(string $text): string
    {
        $patterns = [
            '/(?:^|\n)\s*(Final\s*\(WF-\d+\)[^\n]{10,240})/i',
            '/((?:Operation\s+and\s+Maintenance\s+Manual|O\s*&\s*M\s+Manual)(?:\s+for)?[^\n]{3,200})/i',
            '/((?:Pre[\s\-]*qualification)\s+(?:of|for)\s+[^\n]{3,180})/i',
        ];
        foreach ($patterns as $re) {
            if (! preg_match($re, $text, $m)) {
                continue;
            }
            $candidate = trim(preg_replace('/\s+/', ' ', (string) $m[1]) ?? '');
            $candidate = self::cleanOcrSubject($candidate);
            if ($candidate !== '' && ! self::isJunkSubject($candidate) && mb_strlen($candidate) >= 12) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * MATERIAL APPROVAL (and similar): prefer Material: early when the form is that type.
     */
    protected static function extractMaterialApprovalMaterialField(string $normalized): string
    {
        if (! preg_match('/MATERIAL\s+APPROVAL\b/i', $normalized)) {
            return '';
        }

        return self::extractMaterialField($normalized);
    }

    /**
     * Material Submittal / Material Approval cover pages (banner or Type of Submittal MAT).
     */
    protected static function pageLooksLikeMaterialSubmittalOrApproval(string $normalized): bool
    {
        return (bool) preg_match(
            '/MATERIAL\s+(?:SUBMITTAL|APPROVAL)|TYPE\s+OF\s+SUBMITTAL\s*[:\-]?\s*MAT\b|(?:^|\n)\s*MAT\s*\/\s*MAS\b/i',
            $normalized
        );
    }

    /**
     * Material Submittal Subject = material name (Description / Material Title / Material:).
     * Never Contract Title or Project chrome.
     */
    protected static function extractMaterialNameForSubmittal(string $normalized): string
    {
        $fromMaterial = self::extractMaterialField($normalized);
        if ($fromMaterial !== '') {
            return $fromMaterial;
        }

        $fromMaterialTitle = self::extractMaterialTitleField($normalized);
        if ($fromMaterialTitle !== '') {
            return $fromMaterialTitle;
        }

        $fromDescriptionOfMaterial = self::extractDescriptionOfMaterialField($normalized);
        if ($fromDescriptionOfMaterial !== '') {
            return $fromDescriptionOfMaterial;
        }

        $fromDescriptionColumn = self::extractTableDescriptionColumn($normalized);
        if ($fromDescriptionColumn !== '' && ! self::looksLikeContractTitleSubject($fromDescriptionColumn)) {
            return $fromDescriptionColumn;
        }

        // Labeled Material Description: …
        if (preg_match(
            '~(?:^|\n)\s*MATERIAL\s*DESCRIPTION\s*[:\-]?\s*(.{3,400}?)(?=(?:\n|\s+)(?:Specification|Drawing\s+Ref|Manufacturer|Document\s+Type|Contract\s+Title|Ref(?:erence)?\.?\s*No)|$)~is',
            $normalized,
            $m
        )) {
            $candidate = self::cleanOcrSubject(trim(preg_replace('/\s+/', ' ', (string) $m[1]) ?? ''));
            if ($candidate !== ''
                && ! self::isJunkSubject($candidate)
                && ! self::looksLikeContractTitleSubject($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Contract Title / project works lines mistaken for Document Subject.
     * Example: MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE
     */
    public static function looksLikeContractTitleSubject(string $value): bool
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if ($value === '') {
            return false;
        }
        if (preg_match('/^(?:Material\s+Submittal\s+for|Material\s+Inspection(?:\s+Request)?\s+for)\b/i', $value)) {
            return false;
        }
        if (self::looksLikeProjectHeaderSubject($value)) {
            return true;
        }
        // Job/project codes + project name + supply/install works wording.
        if (preg_match('/\bSUPPLY\s*(?:&|AND)\s*INSTALLATION\b/i', $value)
            && preg_match('/\b(?:JOURI\s+HILLS|EDEN\s+HILLS|DUBAI\s+HILLS|WASL\s+GATE|GOLF\s+ESTATES|VILLAS?\s+DEVELOPMENT)\b/i', $value)) {
            return true;
        }
        // Leading register/job codes then em-dash / hyphen project title.
        if (preg_match('/^[A-Z]{2,}\d{5,}\s*[—–\-]/u', $value)
            && preg_match('/\b(?:HILLS|ESTATE|DEVELOPMENT|VILLAS|PUBLIC\s+REALM|LANDSCAPING\s+WORKS)\b/i', $value)
            && ! preg_match('/\b(?:Material\s+Submittal\s+for|Pouring|Clarification)\b/i', $value)) {
            return true;
        }
        if (preg_match('/\bPublic\s+Realm|\bDubai\s+Hills\s+Estate|\bLandscaping\s+Works\b/i', $value)
            && ! preg_match('/Material\s+Submittal\s+for\b/i', $value)) {
            return true;
        }

        return false;
    }

    /**
     * Public: Material: field as Subject when Title / Subject / Description are missing.
     */
    public static function subjectFromMaterialField(?string $text): string
    {
        $text = trim(self::sanitizeOcrText((string) $text));
        if ($text === '') {
            return '';
        }

        return self::extractMaterialField(self::normalizeOcrText($text));
    }

    /**
     * Material: field — used as Subject when Title / Subject / Description are missing.
     * Example: Steel Reinforcement.
     */
    protected static function extractMaterialField(string $normalized): string
    {
        // Allow "Material" / "Material:" even mid-line after other cells.
        // Also stacked table: Material\nSteel Reinforcement\nManufacturer
        if (! preg_match(
            '/(?:^|\n|[|\t])\s*Material\s*[:\-]\s*([^\n|]{3,120})/i',
            $normalized,
            $m
        ) && ! preg_match(
            '/(?:^|\n)\s*Material\s+([A-Za-z][A-Za-z0-9 \/\-]{2,80}?)(?=\s*(?:Manufacturer|Local\s+Supplier|APPROVAL|BoQ|Further\s+Comments|\n\s*[A-Z][a-z]+\s*:)|\s*$)/i',
            $normalized,
            $m
        ) && ! preg_match(
            '/(?:^|\n)\s*Material\s*(?:\n|\r\n?)\s*([A-Za-z][A-Za-z0-9 \/\-]{2,80}?)\s*(?=(?:\n|\r\n?)\s*(?:Manufacturer|Local\s+Supplier|APPROVAL|BoQ|Further\s+Comments|Discipline|Date\s+Issued))/i',
            $normalized,
            $m
        )) {
            return '';
        }

        $value = trim(preg_replace('/\s+/', ' ', (string) $m[1]) ?? '');
        $value = preg_replace(
            '/\s*(?:Manufacturer|Local\s+Supplier|APPROVAL\s+Reference|BoQ\s+References?|Further\s+Comments|Discipline|Date\s+Issued|Material\s+Title|Material\s+Description|Material\s+Submittal).*$/i',
            '',
            $value
        ) ?? $value;
        $value = trim($value, " \t-–:|");
        if ($value === ''
            || self::isJunkSubject($value)
            || self::isGenericFormLabel($value)
            || self::looksLikeProjectHeaderSubject($value)
            || preg_match('/^(?:MATERIAL\s+APPROVAL|APPROVAL|as\s+per\s+Spec)/i', $value)
            || preg_match('/WASL\s+GATE|JOGGING|CYCLING\s+TRACK/i', $value)
            || preg_match('/^(?:Inspection|Submittal|Title|Description)\b/i', $value)) {
            return '';
        }

        return $value;
    }

    /**
     * Confirmation of Verbal Instruction: Subject line (not stamp clouds / CVI banner).
     */
    protected static function extractCviSubjectField(string $normalized): string
    {
        if (! preg_match(
            '/CONFIRMATION\s+OF\s+VERBAL\s+INSTRUCTION|\bCVI\s*No\.?\b|(?:^|\n)\s*CVI\b/i',
            $normalized
        )) {
            return '';
        }

        if (! preg_match(
            '/(?:^|\n)\s*Subject\s*[:\-]?\s*([^\n]{8,220})/i',
            $normalized,
            $m
        )) {
            return '';
        }

        $value = trim(preg_replace('/\s+/', ' ', (string) $m[1]) ?? '');
        $value = preg_replace(
            '/\s*(?:We\s+acknowledge|Kindly\s+confirm|Initial\s+inspection|Date\s*:|Division\s*:|From\s*:|To\s*:).*$/i',
            '',
            $value
        ) ?? $value;
        $value = trim($value, " \t-–:|");
        if ($value === ''
            || self::isJunkSubject($value)
            || self::isGenericFormLabel($value)
            || self::looksLikeStampAnnotationSubject($value)
            || preg_match('/^confirmation\s+of\s+verbal/i', $value)) {
            return '';
        }

        return $value;
    }

    /**
     * Drawing stamp / cloud text mistaken for Document Subject (e.g. "39 ADDITIONAL TREES IN K006 FF").
     */
    public static function looksLikeStampAnnotationSubject(string $value): bool
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if ($value === '') {
            return false;
        }
        if (preg_match('/^(?:Material\s+Submittal\s+for|Material\s+Inspection|Inspection\s+request|Additional\s+of\s+)/i', $value)) {
            return false;
        }
        // Leading quantity + ALL-CAPS annotation.
        if (preg_match('/^\d{1,4}\s+[A-Z0-9][A-Z0-9 \/\-]{4,70}$/u', $value)) {
            return true;
        }
        // Short all-caps cloud with a location code (K006 FF) and no sentence case.
        if (mb_strlen($value) <= 48
            && preg_match('/^[A-Z0-9][A-Z0-9 \/\-]{6,46}$/u', $value)
            && preg_match('/\b(?:K\d{3}|FF|PODIUM|LEVEL)\b/u', $value)
            && ! preg_match('/[a-z]/', $value)) {
            return true;
        }

        return false;
    }

    /**
     * Employer/Engineers Instruction form: Subject row in General Information.
     * Never the banner "Employer Instruction (EI) Form".
     */
    protected static function extractEmployerInstructionSubject(string $normalized): string
    {
        // CVI pages have their own Subject extractor — do not treat as EI.
        if (preg_match('/CONFIRMATION\s+OF\s+VERBAL\s+INSTRUCTION|\bCVI\s*No\.?\b/i', $normalized)
            && ! preg_match('/MAIL\s+TYPE\s*[:\-]?\s*(?:\R\s*)?(?:EMPLOYER|ENGINEER)\'?S?\s+INSTRUCTION/i', $normalized)) {
            return '';
        }

        if (! preg_match(
            '/(?:^|\n)\s*Subject\s*[:\-]?\s*([^\n]{12,300})/i',
            $normalized,
            $m
        )) {
            return '';
        }

        // Prefer pages that look like EI forms (Aconex Ref / Instruction No / General Information).
        if (! preg_match(
            '/General\s+Information|Aconex\s+Ref|Instruction\s+No\.?|Employers?\s+Instruction|Engineers?\s+Instruction|\bEMI\b|\bEI\b/i',
            $normalized
        )) {
            return '';
        }

        $value = trim(preg_replace('/\s+/', ' ', (string) $m[1]) ?? '');
        $value = preg_replace(
            '/\s*(?:Instruction\s+No\.?|Date\s+Issue|Project\s+Name|Contract\s+Name|Aconex\s+Ref|Issued\s+By|Received\s+By).*$/i',
            '',
            $value
        ) ?? $value;
        $value = trim($value, " \t-–:|");
        if ($value === '' || self::isJunkSubject($value) || self::isGenericFormLabel($value)) {
            return '';
        }
        if (preg_match('/^(?:employers?|engineers?)\s+instruction/i', $value)
            && ! preg_match('/\b(?:Commence|Layer|Works|walkways|pathways|Instruction\s+to)\b/i', $value)) {
            return '';
        }

        return $value;
    }

    /**
     * Shop-drawing title block: Drawing Title cell only (not PROJECT / KEY PLAN).
     * Example: "EXISTING GROUND LEVEL LAYOUT SHEET 01".
     */
    protected static function extractDrawingTitleField(string $normalized): string
    {
        $value = self::fieldValueAfterLabel(
            $normalized,
            '(?:DRAWING\s*TITLE|TITLE\s+OF\s+(?:THE\s+)?DRAWING)\s*[:\-]?\s*',
            '\b(?:Computer\s+File|KEY\s*PLAN|Drawing\s+(?:No|Number)|Document\s+No|Drawn\s+By|Checked\s+By|Approved\s+By|Scale\s*:|Rev(?:ision)?\s*:|Client|Project\s*:|COMPUTER\s+FILE\s+REFERENCE)\b'
        );
        if ($value === '' || self::isJunkSubject($value) || self::looksLikeProjectHeaderSubject($value)) {
            // Multiline title blocks often put LAYOUT SHEET on the next line.
            if (preg_match(
                '/DRAWING\s*TITLE\s*[:\-]?\s*([A-Z0-9][^\n]{3,80})(?:\R\s*([A-Z0-9][^\n]{2,80}))?/i',
                $normalized,
                $m
            )) {
                $value = trim($m[1].(isset($m[2]) ? ' '.$m[2] : ''));
                $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);
            }
        }
        if ($value === '' || self::isJunkSubject($value) || self::looksLikeProjectHeaderSubject($value)) {
            return '';
        }

        return $value;
    }

    /**
     * Material submittal cover: "Material Title : Material Submittal for …".
     * Checklist rows ("… Ref No : Yes No N/A Remark") are not this field.
     */
    protected static function extractMaterialTitleField(string $normalized): string
    {
        return self::fieldValueAfterLabel(
            $normalized,
            'Material\s+Title\s*[:\-]?\s*',
            '\b(?:Manufacturer\s*/?\s*Supplier|Catalogue\s*Ref|Catalog\s*Ref|Sample\s*:|Material\s+Detailed\s+Description|Attachments?\s*:|Date\s*:|Location\s*:|Yes\s+No\s+N/?A)\b'
        );
    }

    /**
     * MIR header cell: "Materials for Inspection | Picnic table Round | Materials Approval Submittal Ref".
     */
    protected static function extractMaterialsForInspectionField(string $normalized): string
    {
        return self::fieldValueAfterLabel(
            $normalized,
            'Materials?\s+for\s+Inspection\s*[:\-]?\s*',
            '\b(?:Materials?\s+Approval\s+Submittal\s+Ref|Location\s+for\s+Inspection|Discipline|Date\s+for\s+Inspection|Time\s+for\s+Inspection|Submitted\s+by|Issued\s+to|Spec(?:ification)?\s*/?\s*Drawing|Description\s+of\s+Materials|Photo\s*\(|Stage\s+\d|We\s+confirm\s+that)\b'
        );
    }

    /**
     * MIR body box under "Description of Materials for Inspection".
     * The next column is "Photo (If Applicable…)" and then a confirmation paragraph.
     */
    protected static function extractDescriptionOfMaterialsForInspectionField(string $normalized): string
    {
        if (! preg_match(
            '~Description\s+of\s+Materials?\s+for\s+Inspection\s*[:\-]?\s*~i',
            $normalized,
            $m,
            PREG_OFFSET_CAPTURE
        )) {
            return '';
        }

        $start = (int) $m[0][1] + strlen($m[0][0]);
        $chunk = substr($normalized, $start, 900);
        $chunk = preg_split(
            '/\b(?:We\s+confirm\s+that|Supplier\s*\/|Test\s+Report|Total\s+Quantity|Delivery\s+Note|Materials?\s+Approval\s+Submittal)\b/i',
            $chunk,
            2
        )[0] ?? $chunk;
        $chunk = preg_replace('/Photo\s*\(\s*If\s+Applicable[^)]*\)/i', ' ', (string) $chunk) ?? (string) $chunk;
        $candidate = trim(preg_replace('/\s+/', ' ', $chunk) ?? '');
        $candidate = self::cleanOcrSubject($candidate);
        if ($candidate === '' || self::isJunkSubject($candidate)) {
            return '';
        }

        return $candidate;
    }

    /**
     * Read the filled value after a form label and stop at the next box.
     */
    protected static function fieldValueAfterLabel(string $normalized, string $labelPattern, string $cutPattern): string
    {
        if (! preg_match_all('~'.$labelPattern.'~i', $normalized, $matches, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        foreach ($matches[0] as $match) {
            $pos = (int) $match[1];
            $len = strlen((string) $match[0]);
            $before = substr($normalized, max(0, $pos - 40), min(40, $pos));
            if (preg_match('/description\s+of\s+$/i', $before)) {
                continue;
            }
            $after = substr($normalized, $pos + $len, 24);
            if (preg_match('/^(?:have\s+been|previously)\b/i', $after)) {
                continue;
            }

            $chunk = substr($normalized, $pos + $len, 700);
            $parts = preg_split('~'.$cutPattern.'~i', $chunk, 2);
            $chunk = (string) ($parts[0] ?? $chunk);
            $chunk = preg_replace('/Photo\s*\(\s*If\s+Applicable[^)]*\)/i', ' ', $chunk) ?? $chunk;
            $candidate = trim(preg_replace('/\s+/', ' ', $chunk) ?? '');
            $candidate = self::cleanOcrSubject($candidate);
            if ($candidate !== '' && ! self::isJunkSubject($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * NCR / RFI / cover forms: "Title / Subject" value (not Project / Client).
     */
    protected static function extractTitleSubjectField(string $normalized): string
    {
        if (! preg_match(
            '~TITLE\s*/\s*SUBJECT\s*[:\-]?\s*~i',
            $normalized,
            $m,
            PREG_OFFSET_CAPTURE
        )) {
            return '';
        }

        $start = (int) $m[0][1] + strlen($m[0][0]);
        $chunk = substr($normalized, $start, 1200);
        $fromWindow = self::collectSubjectFromFieldWindow($chunk, [
            'Section\s+[A-Z]',
            'Description\s+of\s+(?:the\s+)?Non[\-\s]*Conformance',
            'Root\s+Cause',
            'Corrective\s+Action',
            'Preventive\s+Action',
            'NCR\s+Ref',
            'Project\b',
            'Client\b',
            'Consultant\b',
            'Contractor\b',
            'Date\b',
            'Issued\s+To',
            'Attention\b',
            'With\s+reference',
            'Dear\s+Sir',
        ]);

        if ($fromWindow === '' || self::isJunkSubject($fromWindow) || self::looksLikeProjectHeaderSubject($fromWindow)) {
            return '';
        }

        return $fromWindow;
    }

    protected static function looksLikeProjectHeaderSubject(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (preg_match('/\b(?:Pouring|Clarification|Inspection\s+request|Material\s+Submittal\s+for|substandard|rejected\s+concrete)\b/i', $value)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(?:Infrastructure\s+Works|Golf\s+Estates|Jumeirah|Jouri\s+Hills|Eden\s+Hills|Luxury\s+Villas(?:\s+Development)?|Villas\s+Development|Public\s+Realm\s+Main\s+Works)\b/i',
            $value
        ) || (bool) preg_match(
            '/^(?:[A-Z][a-z]+(?:\s+[A-Z][a-z]+){1,4}\s+Development)$/u',
            $value
        );
    }

    /**
     * Grid forms: Description column value under the Description header.
     * Example: "Material Submittal for 16 MM Compression fittings 600 series".
     */
    protected static function extractTableDescriptionColumn(string $normalized): string
    {
        // Prefer the explicit material/works phrasing anywhere in page-1 text.
        if (preg_match(
            '/((?:Material\s+Submittal\s+for|Material\s+Inspection(?:\s+Request)?\s+for|Inspection\s+request\s+for)\b.{8,220}?)(?=\s*(?:Manu(?:facturer)?\s*\/?\s*Supplier|Intended\s+Use|Action\s+Required|Raised\s+By|Contractor(?:\'s)?\s+Auth|For\s+Approval)\b|$)/iu',
            $normalized,
            $match
        )) {
            $candidate = self::cleanOcrSubject(trim(preg_replace('/\s+/', ' ', $match[1]) ?? ''));
            if ($candidate !== '' && ! self::isJunkSubject($candidate)) {
                return $candidate;
            }
        }

        if (! preg_match_all(
            '~(?:^|\n|\r)\s*Description\s*(?:\n|\r|$)~i',
            $normalized,
            $found,
            PREG_OFFSET_CAPTURE
        )) {
            return '';
        }

        foreach ($found[0] as $hit) {
            $start = (int) $hit[1] + strlen((string) $hit[0]);
            $chunk = substr($normalized, $start, 900);
            // Skip "Description of Materials for Inspection" style labels already handled elsewhere.
            if (preg_match('/^\s*of\s+Materials?\b/i', $chunk)) {
                continue;
            }
            $fromWindow = self::collectSubjectFromFieldWindow($chunk, [
                'Manu(?:facturer)?\s*/?\s*Supplier',
                'Intended\s+Use',
                'Action\s+Required',
                'Raised\s+By',
                'Contractor(?:\'s)?\s+Auth',
                'Document\s+No',
                'Rev(?:ision)?\b',
                'For\s+Approval',
                'Contract\s+Title',
            ]);
            if ($fromWindow !== '' && ! self::isJunkSubject($fromWindow)) {
                return $fromWindow;
            }
        }

        return '';
    }

    /**
     * Material Submittal / cover forms: Contract Title box value.
     */
    protected static function extractContractTitleField(string $normalized): string
    {
        if (! preg_match(
            '~CONTRACT\s+TITLE\s*[:\-]?\s*~i',
            $normalized,
            $m,
            PREG_OFFSET_CAPTURE
        )) {
            return '';
        }

        $start = (int) $m[0][1] + strlen($m[0][0]);
        $chunk = substr($normalized, $start, 1200);

        $fromWindow = self::collectSubjectFromFieldWindow($chunk, [
            'Contract\s+No',
            'From\b',
            'To\b',
            'Doc\s+Trans\s+No',
            'Document\s+No',
            'Unifier\s+Record',
            'Description\b',
            'Material\s+Title',
            'Rev(?:ision)?\b',
            'Date\b',
            'Action\s+Required',
        ]);

        return $fromWindow !== '' && ! self::isJunkSubject($fromWindow) ? $fromWindow : '';
    }

    /**
     * Every form type: capture only the Title / Description (or Title & Description) box.
     */
    protected static function extractTitleAndDescriptionField(string $normalized): string
    {
        // OCR variants: Title / Description, Title & Description, Title and Description,
        // Title Description, TITLE8DESCRIPTION, Title/Subject.
        if (! preg_match(
            '~T[I1L]TLE\s*(?:&(?:amp;)?|＆|AND|OR|/|\+|8|\-)?\s*(?:DESCR[I1]PT[I1]ON|SUBJECT)\s*[:\-]?\s*~i',
            $normalized,
            $m,
            PREG_OFFSET_CAPTURE
        )) {
            return '';
        }

        $start = (int) $m[0][1] + strlen($m[0][0]);
        $chunk = substr($normalized, $start, 2200);

        $fromWindow = self::collectSubjectFromFieldWindow($chunk, [
            'Purpose\s*(?:&(?:amp;)?|AND)\s*Location',
            'Manufacturer\s*/?\s*Supplier',
            'Spec(?:ification)?\.?\s*Sec(?:tion)?(?:\s*and\s*Clause)?',
            'Submittal\s+Checklist',
            'Contractor\'?s?\s+Confirmation',
            'BOQ\s*Item',
            'Drawing\s*Ref',
            'Sub\s*Contractor',
            'Attached\s+MAR\s*Ref',
            'You\s+are\s+hereby',
            'Inspection\s+Date',
            'Item\s+No',
            'Received\s+(?:by|from)',
            'Submitted\s+by',
            'Table\s+of\s+Contents',
            'Contract\s+Doc(?:ument)?\.?\s*Ref(?:erence)?',
            'Specification(?:\s+Clause)?\s+Ref',
            'Material\s+Quantity',
            'Material\s+Approval',
            'Description\s+of\s+Works?',
            'Location\s+(?:Where\s+Item(?:\s+will\s+be\s+used)?|of\s+(?:the\s+)?(?:item|works?|area))',
            'Where\s+(?:the\s+)?Item\s+will\s+be\s+used',
            'Nature\s+of\s+Inspection',
            'Requested\s+(?:by|date)',
            'Discipline',
            'Project\s*:',
            'Client\s*:',
            'Consultant\s*:',
            'Main\s+Contractor',
        ]);
        if ($fromWindow !== '') {
            // Prefer the real MIR wording when OCR put a short location (e.g. Tree pits) first.
            $mirPhrase = self::extractMaterialInspectionDescriptionPhrase($chunk);
            if ($mirPhrase !== '' && mb_strlen($mirPhrase) > mb_strlen($fromWindow)) {
                return $mirPhrase;
            }

            return $fromWindow;
        }

        return self::extractMaterialInspectionDescriptionPhrase($chunk);
    }

    /**
     * MIR Title/Description often reads: "Material Inspection request Geotextile as per attached Delivery note".
     */
    protected static function extractMaterialInspectionDescriptionPhrase(string $normalized): string
    {
        if (! preg_match_all(
            '~Material\s+Inspection\s+(?:request|for)\s+[^\n]{3,240}(?:\n[^\n]{0,80})?~i',
            $normalized,
            $matches
        )) {
            return '';
        }

        $best = '';
        foreach ($matches[0] as $raw) {
            $candidate = trim(preg_replace('/\s+/', ' ', (string) $raw));
            $candidate = preg_split(
                '/\s+(?:Purpose\s*(?:&|AND)\s*Location|Manufacturer\s*\/?\s*Supplier|Spec(?:ification)?\.?\s*Sec|You\s+are\s+hereby|Inspection\s+Date|Item\s+No|Contract\s+Doc|Project\s*No|Sub\.?\s*Ref|Client\s*:|Consultant\s*:)/i',
                $candidate,
                2
            )[0] ?? $candidate;
            $candidate = trim((string) $candidate);
            $candidate = self::cleanOcrSubject($candidate);
            if ($candidate === '' || self::isJunkSubject($candidate)) {
                continue;
            }
            // Skip the form banner line ("Material Inspection Request Project No…").
            if (preg_match('/^Material\s+Inspection\s+Request\s+(?:Project|Sub\.?|Client|Date|Rev)\b/i', $candidate)) {
                continue;
            }
            if (
                preg_match('/as\s+per\s+attached|Delivery\s+note|Geotextile|Graphic\s+Paving|In-situ|STREETBOND|\(PT-\d+\)/i', $candidate)
                || mb_strlen($candidate) > mb_strlen($best)
            ) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * WIR/IR: Description of item/area or Proscape "Description of Works to be inspected…".
     */
    protected static function extractInspectionItemDescriptionField(string $normalized): string
    {
        if (! preg_match(
            '~(?:DESCRIPTION\s+OF\s+ITEM\s*/\s*AREA\s+TO\s+BE\s+INSPECTED|'
            .'DESCRIPTION\s+OF\s+WORKS?\s+TO\s+BE\s+INSPECTED(?:\s+AND\s*/?\s*OR\s+TESTED)?|'
            .'DESCRIPTION\s+OF\s+WORKS?\s*[:\-])\s*[:\-]?\s*~i',
            $normalized,
            $m,
            PREG_OFFSET_CAPTURE
        )) {
            return self::extractInspectionRequestDescriptionPhrase($normalized);
        }

        $start = (int) $m[0][1] + strlen($m[0][0]);
        $chunk = substr($normalized, $start, 1600);

        $fromWindow = self::collectSubjectFromFieldWindow($chunk, [
            'Location(?:\s+of\s+(?:the\s+)?(?:item|works?|area))?',
            'Drawing\s*(?:No|Number|Title|Ref(?:erence)?(?:\s*No)?)',
            'Date\s+of\s+Inspection',
            'Time\s+of\s+Inspection',
            'Nature\s+of\s+Inspection',
            'Requested\s+(?:by|date)',
            'Inspection\s+Date',
            'Type\s+of\s+Inspection',
            'Discipline',
            'Name\s+of\s+Inspector',
            'Submitted\s+by',
            'Received\s+(?:by|from)',
            'Table\s+of\s+Contents',
        ]);
        if ($fromWindow !== '') {
            return $fromWindow;
        }

        return self::extractInspectionRequestDescriptionPhrase($normalized);
    }

    /**
     * Proscape IR body line: "Inspection request for Excavation of Palm tree pits…".
     */
    protected static function extractInspectionRequestDescriptionPhrase(string $normalized): string
    {
        if (! preg_match_all(
            '~Inspection\s+request\s+for\s+[^\n]{8,320}~i',
            $normalized,
            $matches
        )) {
            return '';
        }

        $best = '';
        foreach ($matches[0] as $raw) {
            $candidate = trim(preg_replace('/\s+/', ' ', (string) $raw));
            $candidate = preg_split(
                '/\s+(?:Location(?:\s*:)?|Drawing\s+Ref(?:erence)?(?:\s*No)?|Date\s+of\s+Inspection|Time\s+of\s+Inspection|Discipline)\b/i',
                $candidate,
                2
            )[0] ?? $candidate;
            $candidate = self::cleanOcrSubject(trim((string) $candidate));
            if ($candidate === '' || self::isJunkSubject($candidate)) {
                continue;
            }
            if (mb_strlen($candidate) > mb_strlen($best)) {
                $best = $candidate;
            }
        }

        return $best;
    }

    /**
     * MIR / material forms: Description of Material / Material Description box.
     */
    protected static function extractDescriptionOfMaterialField(string $normalized): string
    {
        if (! preg_match_all(
            '~(?:DESCRIPTION\s+OF\s+MATERIALS?|MATERIAL\s*DESCRIPTION)\s*[:\-]?\s*~i',
            $normalized,
            $found,
            PREG_OFFSET_CAPTURE
        )) {
            return '';
        }

        $m = null;
        foreach ($found[0] as $hit) {
            $at = substr($normalized, (int) $hit[1], 80);
            // "Description of Materials for Inspection" is its own box, handled earlier.
            if (preg_match('/^Description\s+of\s+Materials?\s+for\s+Inspection\b/i', $at)) {
                continue;
            }
            $m = $hit;
            break;
        }
        if ($m === null) {
            return '';
        }

        $start = (int) $m[1] + strlen((string) $m[0]);
        $chunk = substr($normalized, $start, 1600);

        return self::collectSubjectFromFieldWindow($chunk, [
            'Material\s+Approval\s*(?:No|Number|Ref|Code)?',
            'Materi(?:al|cl)\s+Submittal\s+Ref',
            'Material\s+Quantity',
            'Technical\s+Submittal',
            'Drawing\s*Ref',
            'Specification(?:\s+Clause)?\s+Ref',
            'Specification\s+or\s+Contract',
            'Section\s+[A-Z]',
            'Manufacturer',
            'Supplier',
            'Area\s*/?\s*Location',
            'Purpose\s*(?:&(?:amp;)?|AND)\s*Location',
            'Location\s+(?:Where\s+Item(?:\s+will\s+be\s+used)?|of\s+(?:the\s+)?(?:item|works?|area))',
            'Where\s+(?:the\s+)?Item\s+will\s+be\s+used',
            'You\s+are\s+hereby',
            'The\s+Contractor\s+hereby',
            'Inspection\s+Date',
            'Item\s+No',
            'Received\s+(?:by|from)',
            'Submitted\s+by',
            'Table\s+of\s+Contents',
            'Contract\s+Doc(?:ument)?\.?\s*Ref(?:erence)?',
        ]);
    }

    /**
     * Two-column forms often put the next label immediately after the field name.
     * Skip those labels until the filled-in wording, then stop at the next box.
     *
     * @param  list<string>  $stopLabels
     */
    protected static function collectSubjectFromFieldWindow(string $chunk, array $stopLabels): string
    {
        $stop = implode('|', $stopLabels).'|Document\s+Type|Area\s+of\s+Use';
        $chunk = preg_replace('~Contract\s+Doc(?:ument)?\.?\s*Ref(?:erence)?\.?\s*[:\-]?~i', "\n", $chunk) ?? $chunk;
        $chunk = preg_replace('~(?<=\S)\s+(?=(?:'.$stop.')\b)~i', "\n", $chunk) ?? $chunk;

        $collected = [];
        foreach (preg_split('/\n+/', $chunk) ?: [] as $line) {
            $line = trim(preg_replace('/\s+/', ' ', $line) ?? '');
            $line = trim($line, " \t:-");
            if ($line === '') {
                continue;
            }

            $isStop = (bool) preg_match('~^(?:'.$stop.')\b~i', $line)
                || (bool) preg_match('~(?:Pavcrete\s+)?Manufacturer\s*/?\s*Supplier\s*:~i', $line)
                || (bool) preg_match('~^Manu(?:facturer)?\s*/?\s*Supplier\b~i', $line)
                || (bool) preg_match('~^Intended\s+Use\b~i', $line)
                || (bool) preg_match('~^Raised\s+By\b~i', $line)
                || (bool) preg_match('~^Contractor(?:\'s)?\s+Auth~i', $line)
                || (bool) preg_match('~^Action\s+Required\b~i', $line)
                || (bool) preg_match('~^Section\s+[A-Z0-9]~i', $line)
                || (bool) preg_match('~^(?:Installer|Concrete\s+Manufacturer)\s*:~i', $line)
                || (bool) preg_match('~^Location\s+Where\s+Item(?:\s+will\s+be\s+used)?\b~i', $line)
                || (bool) preg_match('~^Where\s+(?:the\s+)?Item\s+will\s+be\s+used\b~i', $line)
                || (bool) preg_match('~^Location(?:\s*:|\s+[A-Z0-9])~i', $line)
                || (bool) preg_match('~^Drawing\s+Ref(?:erence)?(?:\s*No)?\b~i', $line)
                || (bool) preg_match('~^Date\s+of\s+Inspection\b~i', $line)
                || (bool) preg_match('~^Document\s+Type\b~i', $line)
                || (bool) preg_match('~^Area\s+of\s+Use\b~i', $line);
            if ($isStop) {
                if ($collected !== []) {
                    break;
                }
                continue;
            }

            // Skip short location-only cells (e.g. "Tree pits") when a longer description follows.
            if (
                $collected === []
                && mb_strlen($line) <= 24
                && ! preg_match('/Material\s+Inspection|Geotextile|as\s+per\s+attached|Delivery\s+note|Graphic\s+Paving|In-situ/i', $line)
                && preg_match('/Material\s+Inspection\s+(?:request|for)\s+/i', $chunk)
            ) {
                continue;
            }

            // Skip Time of Inspection / garble fragments while collecting Description of Works.
            if (
                preg_match('/\b\d{1,2}[.:]\d{2}\s*(?:am|pm)\b/i', $line)
                || preg_match('/^\W*[A-Za-z]{0,4}nmeot\b/i', $line)
                || preg_match('/^(?:time\s+of\s+)?inspection\s*:?\s*$/i', $line)
                || preg_match('/^time\s+of\s+inspection\b/i', $line)
            ) {
                continue;
            }

            $collected[] = $line;
            if (mb_strlen(implode(' ', $collected)) > 400) {
                break;
            }
        }

        $candidate = trim(implode(' ', $collected));
        $candidate = self::cleanOcrSubject($candidate);
        if ($candidate === '' || self::isJunkSubject($candidate)) {
            return '';
        }

        return $candidate;
    }

    /**
     * Drop a following form label that OCR glued onto the subject, such as "Document Type:".
     */
    public static function stripTrailingFormLabels(string $subject): string
    {
        $trimmed = self::trimSubjectAtNextFormField($subject);

        return trim(preg_replace('/\s+/', ' ', $trimmed) ?? '');
    }

    /**
     * Table OCR often continues into the next label (Specification, Drawing Ref, Manufacturer).
     */
    protected static function trimSubjectAtNextFormField(string $subject): string
    {
        $cut = preg_split(
            '/\s+(?:Document\s+Type\s*[:\-]?|Area\s+of\s+Use\s*[:\-]?|Materials?\s+Approval\s+Submittal\s+Ref(?:erence)?|Specification(?:\s+Clause)?\s+Ref\.?|Drawing\s+Ref(?:erence)?(?:\s*No)?\.?|Catalogue\s*Ref(?:erence)?|Computer\s+File(?:\s+Reference)?|KEY\s*PLAN|Drawn\s+By|Checked\s+By|Approved\s+By|Ref(?:erence)?\.?\s*(?:No\.?|Number)?|Local\s+Supplier|Received(?:\s+by)?|Enclosures?|B\.?O\.?Q\.?\s+Item|Contract(?:or)?(?:\'s)?(?:\s+LOA|\s+Certification|\s+Remarks)?|Section\s+[A-Z0-9]|Submittal\s+Details|DWG\s*Ref|Item\s+Ref|Submittal\s+N[ro]|LOA\s+N[ro]|Purpose\s*(?:&|AND)\s*Location|Location\s+(?:Where\s+Item(?:\s+will\s+be\s+used)?|of\s+(?:the\s+)?(?:item|works?|area)|[A-Z0-9])|(?<![A-Za-z])Location(?=\s*:|\s+[A-Z0-9])|Where\s+(?:the\s+)?Item\s+will\s+be\s+used|Date\s+of\s+Inspection|Time\s+of\s+Inspection|Discipline|(?:Pavcrete\s+)?Manufacturer\s*\/?\s*Supplier|Installer\s*:|Submittal\s+Checklist|Table\s+of\s+Contents|\bDate\b|With\s+reference)/i',
            $subject,
            2
        );

        return trim((string) ($cut[0] ?? $subject));
    }

    protected static function cleanOcrSubject(string $subject): string
    {
        $subject = self::trimSubjectAtNextFormField($subject);
        // If a short "Description of Works" label match left the rest of the IR heading in the value.
        $subject = preg_replace(
            '/^to\s+be\s+inspected(?:\s+and\s*\/?\s*or\s+tested)?\s*[:\-]?\s*/i',
            '',
            $subject
        ) ?? $subject;
        $subject = preg_replace(
            '/^(?:[A-Z]{2,}-\d{3,}(?:-[A-Z0-9]+)+\s*|\d{1,2}-[A-Za-z]{3}-\d{2,4}\s*|\b\d{4,}\b\s*)+/',
            '',
            $subject
        ) ?? $subject;

        return self::cleanDisplayedSubject(trim($subject));
    }

    /**
     * Remove a form label or clause header that was saved as the subject.
     */
    public static function cleanDisplayedSubject(string $subject, string $fileName = ''): string
    {
        $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? $subject);
        $subject = preg_replace('/^(?:(?:EI|EMI)\s+)?Subject\s+(?![:\-])/iu', '', $subject) ?? $subject;
        $subject = preg_replace('/^PROJECT\s*:\s*.*$/iu', '', $subject) ?? $subject;
        $subject = preg_replace(
            '/^(?:[A-Z0-9]+(?:[_-][A-Z0-9]+)*[_-])?Sub-?Clause\s+[\d.]+(?:\s*\[[^\]]{1,80}\])?\s*[-–:]\s*/iu',
            '',
            $subject
        ) ?? $subject;
        $subject = self::stripTrailingFormLabels($subject);
        $subject = preg_replace(
            '/\s+(?:Ref\.?\s*No\.?|Catalogue\s*Ref(?:erence)?|Document\s+No\.?)\s*:?\s+[A-Z0-9].*$/iu',
            '',
            $subject
        ) ?? $subject;
        $subject = preg_replace('/\s+\d{2}-\d{3,}-[A-Z0-9]+(?:-[A-Z0-9]+)*\s*\(?\s*$/iu', '', $subject) ?? $subject;
        $subject = trim($subject, " \t-–:");

        return $subject;
    }

    /**
     * Folder named by a document-number segment such as -EMI-, -ABD-, -SDW-, or -LTR-.
     * Only a long register is locked. A short name like "LTR-0174 Taking Over Certificate" is not.
     */
    public static function folderFromFilenameRegisterCode(string $filename): ?string
    {
        $stem = strtoupper(pathinfo(trim($filename), PATHINFO_FILENAME));
        if (! preg_match('/^([A-Z0-9]+(?:-[A-Z0-9]+){3,})/', $stem, $m)) {
            return null;
        }

        $folders = [
            'EMI' => 'Engineers Instruction',
            'ABD' => 'As Built Drawing Submittal',
            'SDW' => 'Shop Drawing',
            'LTR' => 'Incoming Or Outgoing Letter',
            'LOR' => 'Incoming Or Outgoing Letter',
        ];
        foreach (explode('-', (string) $m[1]) as $part) {
            if (isset($folders[$part])) {
                return $folders[$part];
            }
        }

        return null;
    }

    public static function referencesAreSameDocument(string $left, string $right): bool
    {
        $left = trim($left);
        $right = trim($right);
        if ($left === '' || $right === '' || $left === '—' || $right === '—') {
            return false;
        }

        return strcasecmp($left, $right) === 0
            || self::referenceExtends($left, $right)
            || self::referenceExtends($right, $left);
    }

    /**
     * True when two Drawing/Ref codes match except for common OCR letter swaps
     * (WIM↔WIN, O↔0, I↔1, S↔5, B↔8).
     */
    public static function referencesDifferOnlyByOcrConfusion(string $left, string $right): bool
    {
        $left = strtoupper(preg_replace('/\s+/', '', trim($left)) ?? '');
        $right = strtoupper(preg_replace('/\s+/', '', trim($right)) ?? '');
        if ($left === '' || $right === '' || $left === $right || strlen($left) !== strlen($right)) {
            return false;
        }

        $confusable = static function (string $a, string $b): bool {
            if ($a === $b) {
                return true;
            }
            $pairs = ['MN', 'NM', 'O0', '0O', 'I1', '1I', 'L1', '1L', 'S5', '5S', 'B8', '8B'];

            return in_array($a.$b, $pairs, true);
        };

        $diff = 0;
        $len = strlen($left);
        for ($i = 0; $i < $len; $i++) {
            if ($left[$i] === $right[$i]) {
                continue;
            }
            if (! $confusable($left[$i], $right[$i])) {
                return false;
            }
            $diff++;
        }

        return $diff >= 1 && $diff <= 2;
    }

    protected static function cleanFilenameSubject(string $subject): string
    {
        $subject = trim($subject);
        if ($subject === '') {
            return '';
        }

        $subject = preg_replace('/[\s_\-]+AN\b/i', '', $subject) ?? $subject;
        $subject = preg_replace('/\s+HERE\s*$/i', '', $subject) ?? $subject;
        $subject = preg_replace('/\s*\(\d+\)\s*$/', '', $subject) ?? $subject;
        $subject = preg_replace('/[_\-\s]+[AB]\d?\s*$/i', '', $subject) ?? $subject;
        $subject = preg_replace('/(?:\s*[-_]\s*|\s+)\(?\s*copy\s*\)?\s*$/i', '', $subject) ?? $subject;
        // "EI Subject Instruction to Commence…" → keep the real subject text.
        $subject = preg_replace(
            '/^(?:EI\s+)?Subject\s+/i',
            '',
            $subject
        ) ?? $subject;
        $subject = preg_replace(
            '/^(?:Employers?|Engineers?)\s+Instruction(?:\s*\(\s*EI\s*\))?(?:\s+Form)?\s*[-_:]?\s*/i',
            '',
            $subject
        ) ?? $subject;

        return self::cleanDisplayedSubject(trim($subject, " \t-_,."));
    }

    protected static function isJunkSubject(string $value): bool
    {
        try {
            return self::subjectIsJunk($value);
        } catch (\Throwable) {
            return false;
        }
    }

    protected static function subjectIsJunk(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || $value === '—' || self::isGenericFormLabel($value) || self::looksLikeRegisterOrRevisionTail($value)) {
            return true;
        }
        if (preg_match('/^MATERIAL\s+SUBMITTAL$/i', $value)) {
            return true;
        }
        // Material Approval chrome mistaken for Subject.
        if (preg_match('/^(?:APPROVAL|MATERIAL\s+APPROVAL|REFERENCE|REFERENCE\s+NO\.?)$/i', $value)) {
            return true;
        }
        if (preg_match('/^(?:raised\s+by|contractor(?:\'s)?\s+auth)/i', $value)) {
            return true;
        }
        if (mb_strlen($value) <= 64 && preg_match(
            '/^(?:material\s+submittal|material\s+inspection\s+request|request\s+for\s+information(?:\s*\(rfi\))?|method\s+statement|shop\s+drawing|employers?\s+instruction(?:\s*\(\s*ei\s*\))?(?:\s+form)?|engineers?\s+instruction(?:\s*\(\s*ei\s*\))?(?:\s+form)?)$/i',
            $value
        )) {
            return true;
        }
        // Form banner / document-type chrome, not the Subject field value.
        if (preg_match(
            '/^(?:employers?|engineers?)\s+instruction(?:\s*\(\s*ei\s*\))?(?:\s+form)?$/i',
            $value
        )) {
            return true;
        }
        // Truncated Contract Title fragments (not Material Description).
        if (preg_match('/^PA\d+\s*&/i', $value)) {
            return true;
        }
        if (preg_match('/Public\s+Realm|Dubai\s+Hills\s+Estate/i', $value)
            && ! preg_match('/Material\s+Submittal\s+for\b/i', $value)
            && mb_strlen($value) < 100) {
            return true;
        }
        if (str_ends_with(rtrim($value), '&')) {
            return true;
        }
        // Contract Title / project works line is never Document Subject.
        if (self::looksLikeContractTitleSubject($value)) {
            return true;
        }
        // Drawing stamp / cloud annotations are not Document Subject.
        if (self::looksLikeStampAnnotationSubject($value)) {
            return true;
        }
        // NCR header Project line is not Title / Subject.
        if (self::looksLikeProjectHeaderSubject($value)) {
            return true;
        }
        // Shop-drawing title-block chrome (project / client / key plan), not Drawing Title.
        if (self::subjectLooksLikeVendorChrome($value)
            || preg_match('/\bKEY\s*PLAN\s*:/i', $value)
            || preg_match('/\bPO\s*Box\s*:/i', $value)
            || preg_match('/\bTel\.\s*:/i', $value)
            || preg_match('/www\.[a-z0-9.-]+\.[a-z]{2,}/i', $value)) {
            return true;
        }
        // MIR photo column, confirmation paragraph, and checklist Yes/No/N/A rows.
        if (preg_match('/^for\s+inspection\b/i', $value)) {
            return true;
        }
        if (preg_match('/photo\s*\(\s*if\s+applicable/i', $value)) {
            return true;
        }
        if (preg_match('/\bwe\s+confirm\s+that\s+the\s+materials\s+for\s+inspection\b/i', $value)) {
            return true;
        }
        if (preg_match('/\bmaterials?\s+for\s+inspection\s+have\s+been\b/i', $value)) {
            return true;
        }
        if (preg_match('/\byes\s+no\s+n\/?a\b/i', $value) || preg_match('/\bn\/?a\s+remark\b/i', $value)) {
            return true;
        }
        if (preg_match('/materials?\s+approval\s+submittal\s+ref/i', $value)) {
            return true;
        }
        // Method-statement cover stamps / distribution chrome.
        if (preg_match('/\bsoft\s+copy\b|\bsignature\s+and\b|\bcopies?\s+no\.?\b/i', $value)) {
            return true;
        }
        // Filename revision/status tails must never become Subject.
        // Whole-word only — "substandardrejected" must not match "Rejected".
        if (preg_match('/\bApproved\s+as\s+noted\b|\bRejected\b|\bRevise\s+and\s+Resubmit\b/i', $value)) {
            return true;
        }
        if (preg_match('/^R\.?\d{1,3}\b/i', $value) && preg_match('/Approved|Rejected|\([A-Z]\)/i', $value)) {
            return true;
        }
        if (preg_match('/^(?:date|ref(?:erence)?)\s*[:\-]/i', $value)) {
            return true;
        }
        // IR form chrome / bad OCR of "Time of Inspection: 10.00 am" etc.
        if (preg_match('/\b\d{1,2}[.:]\d{2}\s*(?:am|pm)\b/i', $value) && ! preg_match('/inspection\s+request\s+for\b/i', $value)) {
            return true;
        }
        if (preg_match('/^\W*[A-Za-z]{0,4}nmeot\b/i', $value)) {
            return true;
        }
        if (preg_match('/\binspection\s*:\s*\d/i', $value)) {
            return true;
        }
        if (preg_match('/time\s+of\s+inspection/i', $value) && ! preg_match('/inspection\s+request\s+for\b/i', $value)) {
            return true;
        }
        if (preg_match('/^[\|\\\\\/\%\#]+/', $value)) {
            return true;
        }
        if (mb_strlen($value) < 40 && preg_match('/\binspection\s*:/i', $value)) {
            return true;
        }
        if (self::looksLikeContentsDump($value)) {
            return true;
        }
        // Heavy OCR garble: too many tiny tokens / few real words.
        $words = preg_split('/\s+/', $value) ?: [];
        if (count($words) >= 4) {
            $tiny = 0;
            $real = 0;
            foreach ($words as $word) {
                $letters = preg_replace('/[^A-Za-z]/', '', $word) ?? '';
                if (strlen($letters) >= 4) {
                    $real++;
                } elseif ($letters !== '' && strlen($letters) <= 2) {
                    $tiny++;
                }
            }
            if ($real <= 1 && $tiny >= 3) {
                return true;
            }
        }

        $withoutCodes = preg_replace(
            '/[A-Z]{2,}-\d{3,}(?:-[A-Z0-9]+)+|\d{1,2}-[A-Za-z]{3}-\d{2,4}|\b\d{4,}\b/',
            ' ',
            $value
        ) ?? $value;
        $withoutCodes = trim(preg_replace('/\s+/', ' ', $withoutCodes) ?? '');
        if ($withoutCodes === '' || ! preg_match('/[A-Za-z]{3,}/', $withoutCodes)) {
            return true;
        }

        $words = preg_split('/\s+/', $value) ?: [];
        $real = 0;
        $tiny = 0;
        foreach ($words as $word) {
            $letters = preg_replace('/[^A-Za-z]/', '', $word) ?? '';
            if (strlen($letters) >= 4) {
                $real++;
            } elseif ($letters !== '' && strlen($letters) <= 1) {
                $tiny++;
            }
        }

        return $real === 0 || ($real <= 1 && $tiny >= 2);
    }

    public static function isUnusableSubject(string $value): bool
    {
        return self::isJunkSubject($value);
    }

    /**
     * Attached catalogues / later PDF pages must not become the Search subject.
     */
    protected static function looksLikeContentsDump(string $value): bool
    {
        if (preg_match('/table\s+of\s+contents|company\s+profile|trade\s+license|project\s+reference\s+list|technical\s+data\s+sheets|compliance\s+statement/i', $value)) {
            return true;
        }
        if (preg_match('/\.{4,}\s*\d+/', $value)) {
            return true;
        }
        if (preg_match('/^(?:manufacturer|supplier)\b/i', $value) && preg_match('/material\s+submittal|tanseeq|company\s+profile/i', $value)) {
            return true;
        }
        if (mb_strlen($value) > 420) {
            return true;
        }

        return false;
    }

    /**
     * Split "REF - Subject" filenames. Register-only names keep the whole code as the reference.
     *
     * @return array{reference_no:string, subject:string}
     */
    protected static function splitFilenameReferenceAndSubject(string $nameWithoutExt): array
    {
        $name = trim($nameWithoutExt);
        if ($name === '') {
            return ['reference_no' => '', 'subject' => ''];
        }

        // Drawing issue/status tails: 31076[AA](A), 0001[C4], 11077[CO] (B).
        $name = preg_replace('/\s*\[[A-Z0-9]{1,4}\](?:\s*\([A-Z0-9]{1,4}\))?\s*$/iu', '', $name) ?? $name;
        $name = trim($name);
        // PSE20241019-PRS-MAT-HLS-0001- B (2) → strip copy + issue letter, keep register.
        $name = preg_replace('/\s*\(\d+\)\s*$/u', '', $name) ?? $name;
        $name = preg_replace('/[\s\-_]+[A-Z]\d?\s*$/iu', '', $name) ?? $name;
        $name = preg_replace('/-\s+[A-Z]\d?\s*$/iu', '', $name) ?? $name;
        $name = trim($name, " \t-_");

        // Shop drawing sheet with trailing revision: PSE1008-WIM-SD-CL-DI-08-03
        // → Drawing No PSE1008-WIM-SD-CL-DI-08 (Rev 03 is not part of the reference).
        if (preg_match(
            '/^((?:[A-Z0-9]+-){2,}(?:SD|SDR|SDS)(?:-[A-Z0-9]+)*-\d+)-(\d{2})$/iu',
            $name,
            $m
        )) {
            return ['reference_no' => strtoupper(trim((string) $m[1])), 'subject' => ''];
        }

        // Register-only Material Approval / MAT / MIR names (no subject text in filename).
        if (preg_match(
            '/^((?:[A-Z0-9]+-){2,}(?:MAT|MTS|MAR|MIR|MST|MET|SD|SDR|NCR|RFI|WIR|EMI)(?:-[A-Z0-9]+)*-\d+)$/iu',
            $name,
            $m
        )) {
            return ['reference_no' => strtoupper(trim((string) $m[1])), 'subject' => ''];
        }

        // EI / EMI attachment: 1TB02012-012C20-AMA-EMI-CM-0002-C0_Employer's Instruction_…
        // Keep trailing -C0 / -C1 as part of the document reference (not WTRAN).
        if (preg_match(
            '/^((?:[A-Z0-9]+-){2,}EMI(?:-[A-Z0-9]+)*-\d+(?:-C\d)?)\s*[_\-]\s*(.+)$/iu',
            $name,
            $m
        )) {
            $ref = strtoupper(trim((string) $m[1]));
            $right = self::cleanFilenameSubject(trim(str_replace('_', ' ', (string) $m[2])));
            if ($right !== '' && self::looksLikeDescriptiveSubject($right) && ! self::isJunkSubject($right)) {
                return ['reference_no' => $ref, 'subject' => $right];
            }

            return ['reference_no' => $ref, 'subject' => ''];
        }

        // NCR / MIR / RFI / EMI: "JH-INF-NCR-PAR-PSC-0001 Pouring…" / "…-EMI-CM-0002 - EI Subject…"
        if (preg_match(
            '/^((?:[A-Z0-9]+-){2,}(?:NCR|MIR|RFI|MAT|MTS|MST|WIR|SD|EMI)(?:-[A-Z0-9]+)+)\s+(.+)$/iu',
            $name,
            $m
        )) {
            $ref = strtoupper(trim((string) $m[1]));
            $right = self::cleanFilenameSubject(trim((string) $m[2]));
            if ($right !== '' && self::looksLikeDescriptiveSubject($right) && ! self::isJunkSubject($right)) {
                return ['reference_no' => $ref, 'subject' => $right];
            }

            return ['reference_no' => $ref, 'subject' => ''];
        }

        // CMO-PSP-DS21-MET-000005_00_C-Method Statement for …
        // 1150MAS-P4-LSC-MST-GEN-PSC-PAR-0002_01 - MST for Night Work Plan-B
        // Use underscore before the revision so letter years like -L0039-23 stay intact.
        if (preg_match(
            '/^([A-Z0-9]+(?:-[A-Z0-9]+)+)_(\d{2})(?:[_\-][A-Z]\d?)?(?:\s*[-_]\s*|\s+)(.+)$/iu',
            $name,
            $m
        )) {
            $ref = trim((string) $m[1]);
            $right = self::cleanFilenameSubject(trim((string) ($m[3] ?? '')));
            if (self::looksLikeRegisterCode($ref)) {
                return [
                    'reference_no' => $ref,
                    'subject' => ($right !== '' && self::looksLikeDescriptiveSubject($right)) ? $right : '',
                ];
            }
        }

        // C1-C2-CSC-EXLN-MST-001-R01 A_Method statement of hard Landscape works-
        if (preg_match(
            '/^([A-Z0-9]+(?:-[A-Z0-9]+)+)-R(\d{2})(?:\s+[A-Z]\d?)?(?:\s*[_-]?\s*|\s+)(.+)$/iu',
            $name,
            $m
        )) {
            $ref = trim((string) $m[1]);
            $right = self::cleanFilenameSubject(trim(str_replace('_', ' ', (string) ($m[3] ?? ''))));
            if (self::looksLikeRegisterCode($ref)) {
                return [
                    'reference_no' => $ref,
                    'subject' => ($right !== '' && self::looksLikeDescriptiveSubject($right)) ? $right : '',
                ];
            }
        }

        // Tanseeq: 3501B-IR-L-1822_R0_B_20260904
        // 3501B-MAR-L-026 R1_B_20260213 - Graphic Paving
        if (preg_match(
            '/^([A-Z0-9]+(?:-[A-Z0-9]+)+)[_\s]+R\d+_B(?:_\d{6,8})?(?:\s*-\s*(.+?))?(?:\s*\(\d+\))?$/iu',
            $name,
            $m
        )) {
            $ref = trim((string) $m[1]);
            $right = self::cleanFilenameSubject(trim((string) ($m[2] ?? '')));
            if (self::looksLikeRegisterCode($ref)) {
                return [
                    'reference_no' => $ref,
                    'subject' => ($right !== '' && self::looksLikeDescriptiveSubject($right)) ? $right : '',
                ];
            }
        }

        // Arada/Parsons: JH-LSC-MIR-SLS-PSC-PAR-0003_00_B / …_01_B1
        if (preg_match(
            '/^([A-Z0-9]+(?:-[A-Z0-9]+)+)_\d{2}_B\d?(?:\s*-\s*(.+?))?(?:\s*\(\d+\))?$/iu',
            $name,
            $m
        )) {
            $ref = trim((string) $m[1]);
            $right = self::cleanFilenameSubject(trim((string) ($m[2] ?? '')));
            if (self::looksLikeRegisterCode($ref)) {
                return [
                    'reference_no' => $ref,
                    'subject' => ($right !== '' && self::looksLikeDescriptiveSubject($right)) ? $right : '',
                ];
            }
        }

        // TVD-86774-WIM-PAR-MS-MEP-001-R00 Material Submittal…
        // TVD-86774-WIM-PAR-MS-MEP-003-R00-Armoured Cable AN
        if (preg_match('/^([A-Z0-9]+(?:-[A-Z0-9]+)*)-R\d{2}(?:[\s_\-]+(.+))?$/iu', $name, $m)) {
            $ref = trim((string) $m[1]);
            $right = trim((string) ($m[2] ?? ''));
            if (self::looksLikeRegisterCode($ref)) {
                if ($right !== '' && self::looksLikeDescriptiveSubject($right)) {
                    return ['reference_no' => $ref, 'subject' => $right];
                }

                return ['reference_no' => $ref, 'subject' => ''];
            }
        }

        // PSE20241028 - Eden Hills - Internal Memo
        if (preg_match('/^([A-Z]{2,6}\d{5,12})\s+-\s+(.+)$/iu', $name, $m)) {
            $ref = trim((string) $m[1]);
            $right = trim((string) ($m[2] ?? ''));
            $right = preg_replace(
                '/\s*-\s*(?:Internal\s+Memo(?:randum)?|Memorandum|Letter|Email|Correspondence|RFI|Request\s+for\s+Information)\s*$/iu',
                '',
                $right
            ) ?? $right;
            $right = self::cleanFilenameSubject($right);
            if (self::looksLikeProjectDocumentCode($ref)) {
                return [
                    'reference_no' => $ref,
                    'subject' => ($right !== '' && self::looksLikeDescriptiveSubject($right)) ? $right : '',
                ];
            }
        }

        if (preg_match('/^(.+?)\s+-\s+(.+)$/u', $name, $m)) {
            $left = trim((string) $m[1]);
            $right = trim((string) $m[2]);
            if (self::looksLikeDescriptiveSubject($right)
                && (self::looksLikeRegisterCode($left) || self::looksLikeProjectDocumentCode($left))) {
                return ['reference_no' => $left, 'subject' => $right];
            }
        }

        if (preg_match('/^([A-Z0-9]+(?:[-_][A-Z0-9]+){1,})\s+(.+)$/u', $name, $m)) {
            $left = trim((string) $m[1]);
            $right = trim((string) $m[2]);
            if (self::looksLikeRegisterCode($left) || self::looksLikeProjectDocumentCode($left)) {
                if (self::looksLikeDescriptiveSubject($right)) {
                    return ['reference_no' => $left, 'subject' => $right];
                }

                // e.g. "…-00001 R.00 (B)_Approved as noted" — keep register, ignore status tail.
                return ['reference_no' => $left, 'subject' => ''];
            }
        }

        // DXB2-PSP-LS-MAR-00025-00_B&W_B and JH-INF-WIR-GAS-PSC-PAR-6594_00-A.
        // Do not peel LSC-MAS-0605-01_B — there the 01 is part of the register.
        if (preg_match(
            '/^([A-Z0-9]+(?:-[A-Z0-9]+)+)(?:-\d{2}_B&W.*|_\d{2}-[A-Z]\d?)$/iu',
            $name,
            $m
        )) {
            return [
                'reference_no' => trim((string) $m[1]),
                'subject' => '',
            ];
        }

        // 1TB02012-012C20-AMA-EMI-CM-0001_Employerss Instruction_Rate of Progress
        if (preg_match('/^([A-Z0-9]+(?:-[A-Z0-9]+){2,})_(.+)$/u', $name, $m)) {
            $ref = trim((string) $m[1]);
            $right = self::cleanFilenameSubject(trim(str_replace('_', ' ', (string) $m[2])));
            if (self::looksLikeRegisterCode($ref)) {
                return [
                    'reference_no' => $ref,
                    'subject' => ($right !== '' && self::looksLikeDescriptiveSubject($right)) ? $right : '',
                ];
            }
        }

        return [
            'reference_no' => $name,
            'subject' => '',
        ];
    }

    protected static function stripFilenameRevisionSuffix(string $name): string
    {
        $trimmed = trim($name);
        $trimmed = preg_replace('/\s*\[[A-Z0-9]+\](?:\s*\([A-Z0-9]+\))?\s*$/i', '', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/[_-]+R(?:EV(?:ISION)?)?\.?\s*\d.*$/i', '', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/\s+R(?:EV(?:ISION)?)?\.?\s*\d.*$/i', '', $trimmed) ?? $trimmed;

        return trim($trimmed);
    }

    protected static function looksLikeRegisterOrRevisionTail(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return true;
        }

        return (bool) preg_match(
            '/^(?:REV(?:ISION)?\s*)?[A-Z]?\d{1,4}(?:[._-][A-Z0-9]+)*(?:\s*\(\d+\))?$/i',
            $value
        );
    }

    protected static function looksLikeDescriptiveSubject(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || self::isGenericFormLabel($value) || self::looksLikeRegisterOrRevisionTail($value)) {
            return false;
        }
        // Whole-word only — "substandardrejected" must not match "Rejected".
        if (preg_match('/\bApproved\s+as\s+noted\b|\bRejected\b|\bRevise\s+and\s+Resubmit\b/i', $value)) {
            return false;
        }
        if (preg_match('/^R\.?\d{1,3}\b/i', $value)) {
            return false;
        }

        return (bool) preg_match('/[A-Za-z]{3,}/', $value);
    }

    /**
     * Pull reference-like strings from typical title-block labels so codes (DTF, MST, MS, …) can be detected.
     */
    protected static function extractReferenceSyntheticTitle(string $window): string
    {
        $parts = [];
        $labelPatterns = [
            '/REFERENCE\s+NUMBER\s*[:\s]+([^\r\n]{1,220})/ui',
            '/REF(?:ERENCE)?\s*\.?\s*NO\.?\s*[:\s]+([^\r\n]{1,220})/ui',
            '/SUBMITTAL\s+(?:NO\.?|REFERENCE)\s*[:\s]+([^\r\n]{1,220})/ui',
            '/SUBMITTAL\s+REFERENCE\s*[:\s]+([^\r\n]{1,220})/ui',
            '/METHOD\s+STATEMENT\s+NO\.?\s*[:\s]+([^\r\n]{1,220})/ui',
            '/DOC(?:UMENT)?\.?\s*TRANS(?:\.|MITTAL)?\s*NO\.?\s*[:\s]+([^\r\n]{1,220})/ui',
            '/\bREF\s*:\s*([^\r\n]{1,220})/ui',
            '/\bREF\s*\.?\s*NO\.?\s*[:\s]+([^\r\n]{1,220})/ui',
            '/PREVIOUS\s+SUBMITTAL\s+REF\s*NO\.?\s*[:\s]+([^\r\n]{1,220})/ui',
        ];

        foreach ($labelPatterns as $re) {
            if (preg_match_all($re, $window, $m)) {
                foreach ($m[1] as $cap) {
                    $cap = trim(preg_replace('/\s+/', ' ', (string) $cap));
                    if ($cap !== '') {
                        $parts[] = $cap;
                    }
                }
            }
        }

        $merged = implode(' ', array_unique($parts));
        if (strlen($merged) < 24) {
            $merged = trim($merged . ' ' . substr($window, 0, 3500));
        } else {
            $merged = trim($merged . ' ' . substr($window, 0, 1200));
        }

        return $merged;
    }

    /**
     * Filename parse plus first-page text: OCR wins for category when it finds a non-Other type.
     *
     * @return array{entity_id: ?int, project_id: ?int, project_number: ?string, document_category: string, category_source: string}
     */
    public static function suggestPlacementMerged(string $filename, ?string $ocrText): array
    {
        $fromFile = self::suggestPlacement($filename);
        $fileCategory = $fromFile['document_category'] ?? 'Other';

        $contentCategory = 'Other';
        if ($ocrText !== null && trim($ocrText) !== '') {
            $contentCategory = self::guessSubfolderFromDocumentText($ocrText);
        }

        if ($fileCategory !== 'Other') {
            $category = $fileCategory;
            $source = 'filename';
        } elseif ($contentCategory !== 'Other') {
            $category = $contentCategory;
            $source = 'ocr';
        } else {
            $category = 'Other';
            $source = 'none';
        }

        return [
            'entity_id' => $fromFile['entity_id'],
            'project_id' => $fromFile['project_id'],
            'project_number' => $fromFile['project_number'],
            'document_category' => $category,
            'category_source' => $source,
        ];
    }

    /**
     * Automation-oriented classifier with confidence score.
     * Uses filename first when it encodes a clear folder, then OCR (title → subject → body).
     * When the filename uses a register code (WIR, MIR, SD, …) but OCR (headline **or** full
     * document text for key types such as Testing And Commissioning) indicates another folder, OCR wins.
     *
     * @return array{
     *   document_category:string,
     *   category_source:string,
     *   confidence:float,
     *   reference_no:string,
     *   subject:string
     * }
     */
    public static function classifyForAutomation(string $filename, ?string $ocrText): array
    {
        $ocr = trim(self::sanitizeOcrText((string) $ocrText));
        if (strlen($ocr) > 25000) {
            $ocr = substr($ocr, 0, 25000);
        }
        // Once the first page has been read, the filename is not the primary evidence.
        // Structured register codes in the uploaded name still protect against a bad page read.
        $rulesName = $ocr !== '' ? '' : $filename;
        $fileCategory = self::parse($rulesName)['document_category'] ?? 'Other';
        $contentCategory = $ocr !== '' ? self::guessSubfolderFromDocumentText($ocr) : 'Other';
        $ocrHeadlineCategory = $ocr !== '' ? self::guessSubfolderFromOcrHeadingsOnly($ocr) : 'Other';
        $upperName = strtoupper(pathinfo($rulesName, PATHINFO_FILENAME));
        $upperUploadedName = strtoupper(pathinfo($filename, PATHINFO_FILENAME));
        $hasStrongShopDrawingSignal = self::filenameHasShopDrawingCode($upperName)
            || (bool) preg_match(
                '/(?:^|[^A-Z0-9])(?:SD|SDR)(?:[^A-Z0-9]|$)|SHOP\s*DRAWING\s*SUBMITTAL|SHOP\s*DRAWING|\bDWG\b|(?:^|[^A-Z0-9])DS[-_]\d{2,}[-_]\d{2,}|CODE\s+[A-Z0-9]/iu',
                $upperName
            );
        $hasStrongMethodSignal = self::filenameHasMethodStatementCode($upperName)
            || self::filenameHasMethodStatementCode($upperUploadedName);
        $hasStrongMaterialSignal = (bool) preg_match(
            '/(?:^|[^A-Z0-9])(?:MAT|MB)(?:[^A-Z0-9]|$)|MATERIAL\s*(?:TECHNICAL\s*)?SUBMITTAL|SUBMITTAL\s+TITLE\s*[:\-]\s*MATERIAL|(?:COMMENT|COMMENTS?)\s+ON\s+MATERIAL\s+SUBMITTAL|ENGINEER\s+COMMENT\s+ON\s+MATERIAL\s+SUBMITTAL/i',
            $upperName
        );
        $hasStrongTransmittalSignal = (bool) preg_match(
            '/(?:^|[^A-Z0-9])(?:DTF|DT|TRS|TRM)(?:[^A-Z0-9]|$)|DOCUMENT\s*TRANSMITTAL|\bDS[-_]\d{2,}\b.*\bREV\d/iu',
            $upperName
        );
        $hasStrongMirSignal = (bool) preg_match('/(?:^|[^A-Z0-9])MIR(?:[^A-Z0-9]|$)|MATERIAL\s*INSPECTION\s*REQUEST/u', $upperName);
        $hasStrongWirSignal = self::filenameHasWorkInspectionCode($upperName);
        $hasStrongEiSignal = (bool) preg_match('/(?:^|[^A-Z0-9])EI(?:[^A-Z0-9]|$)|ENGINEER\S*\s*INSTRUCTION/i', $upperName);
        $hasStrongRfiSignal = (bool) preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $upperName);
        $hasStrongBoqSignal = (bool) preg_match('/(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b/i', $upperName);
        $hasStrongPanAwardSignal = (bool) preg_match(
            '/PROJECT\s+AWARD\s+NOTIFICATION|\bPAN\s*REPORT\b|\bPANREPORT\b|(?:^|[^A-Z0-9])PAN(?:[^A-Z0-9]|$)/u',
            $upperName
        );
        $hasStrongPanReportSignal = $hasStrongPanAwardSignal;
        $hasStrongReportSignal = (bool) preg_match(
            '/(?:^|[^A-Z0-9])MPR(?:[^A-Z0-9]|$)|\bKPI\b|MONTHLY[\s\-_A-Z0-9]*REPORT|PROGRESS[\s\-_A-Z0-9]*REPORT|MAINTENANCE[\s\-_A-Z0-9]*REPORT/u',
            $upperName
        );
        // Generic bare "REPORT" alone is weak; do not treat PANREPORT as monthly.
        $hasStrongPaymentCertificateSignal = (bool) preg_match('/PAYMENT\s*CERTI(?:FICATE|ACATE)|(?:^|[^A-Z0-9])PC[#\/\-\s]*\d{1,3}(?:[^A-Z0-9]|$)|SUBCONTRACTOR\s*PAYMENT\s*CERTI/u', $upperName);
        $hasStrongDlcSignal = (bool) preg_match('/DEFECTS?\s+LIABILITY\s+CERTIFICATE|\bDLC\b|REQUEST\s+FOR\s+DEFECTS?\s+LIABILITY/i', $upperName);
        $hasStrongVariationSignal = (bool) preg_match('/\bVARIATION\b|COST\s+VARIATION|VARIATION\s+FOR|DESIGN\s+CHANGE.*?VARIATION/i', $upperName);
        $hasStrongCviSignal = (bool) preg_match('/(?:^|[^A-Z0-9])CVI(?:[^A-Z0-9]|$)/i', $upperName);
        $hasStrongQorSignal = (bool) preg_match('/(?:^|[^A-Z0-9])QOR(?:[^A-Z0-9]|$)/i', $upperName);
        $hasStrongSorSonSignal = (bool) preg_match('/(?:^|[^A-Z0-9])(?:SOR|SON)(?:[^A-Z0-9]|$)/i', $upperName);
        $hasStrongSiteIncidentSignal = (bool) preg_match('/SITE[\s\-]*INCIDENT[\s\-]+REPORT|INCIDENT[\s\-]+(?:REPORT|RERPORT)/i', $upperName);
        $hasStrongTocSignal = (bool) preg_match('/TAKING\s*OVER\s*CERTIFICATE|(?:^|[^A-Z0-9])TOC(?:[^A-Z0-9]|$)/i', $upperName);
        $hasStrongOperationAndMaintenanceSignal = (bool) preg_match(
            '/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/iu',
            $upperName
        );
        $hasStrongPaymentApplicationSignal = self::textLooksLikePaymentApplication($upperName);
        // Engineering letter reference numbering ("...-L003-24", "/L0017/25") is a
        // strong indicator the file is a project letter even when the title alone
        // has no obvious letter keyword.
        $hasStrongLetterRefSignal = (bool) preg_match('/(?:^|[^A-Z0-9])L\d{3,4}[-_\/]\d{2,4}(?:[^A-Z0-9]|$)/u', $upperName);
        $hasStrongFilenameCode = $hasStrongShopDrawingSignal || $hasStrongMethodSignal
            || $hasStrongMaterialSignal || $hasStrongTransmittalSignal
            || $hasStrongMirSignal || $hasStrongWirSignal || $hasStrongEiSignal || $hasStrongRfiSignal || $hasStrongBoqSignal
            || $hasStrongLetterRefSignal || $hasStrongPanAwardSignal
            || $hasStrongDlcSignal || $hasStrongVariationSignal
            || $hasStrongCviSignal || $hasStrongQorSignal
            || $hasStrongSorSonSignal || $hasStrongSiteIncidentSignal || $hasStrongTocSignal
            || $hasStrongOperationAndMaintenanceSignal
            || $hasStrongPaymentApplicationSignal;

        // OCR can mistake a submittal title block for a project letter because both
        // carry TO/DATE/REF/SUBJECT labels. If the filename's structured code clearly
        // says otherwise, trust the filename instead of the OCR-as-letter guess.
        if ($contentCategory === 'Incoming Or Outgoing Letter'
            && $fileCategory !== 'Other'
            && $fileCategory !== 'Incoming Or Outgoing Letter'
            && $hasStrongFilenameCode) {
            $contentCategory = 'Other';
        }

        $category = 'Other';
        $source = 'none';
        $confidence = 0.10;
        $formBanner = $ocr !== '' ? self::extractFormBannerCategory($ocr) : 'Other';

        // Read the form title on the page first. Filename codes are only a fallback.
        // Do not treat incidental body keywords (BOQ, RFI legend, letter-like labels) as the form title.
        $insideCategory = 'Other';
        if ($formBanner !== 'Other') {
            $insideCategory = $formBanner;
        } elseif ($ocrHeadlineCategory !== 'Other'
            && ! in_array($ocrHeadlineCategory, [
                'Incoming Or Outgoing Letter',
                'Request For Information',
                'Engineers Instruction',
                'BOQ Bill Of Quantities',
                'Prequalification',
            ], true)) {
            $insideCategory = $ocrHeadlineCategory;
        }

        $incidentalContent = [
            'BOQ Bill Of Quantities',
            'Request For Information',
            'Engineers Instruction',
            'Incoming Or Outgoing Letter',
            'Prequalification',
        ];
        if ($insideCategory !== 'Other') {
            $category = $insideCategory;
            $source = 'ocr';
            $confidence = 0.93;
        } elseif ($ocr !== '' && $contentCategory !== 'Other' && ! in_array($contentCategory, $incidentalContent, true)) {
            $category = $contentCategory;
            $source = 'ocr';
            $confidence = 0.90;
        } elseif ($fileCategory !== 'Other') {
            $category = $fileCategory;
            $source = 'filename';
            $confidence = 0.86;
        } elseif ($contentCategory !== 'Other') {
            $category = $contentCategory;
            $source = 'ocr';
            $confidence = 0.86;
        }

        // Agreement between OCR and filename boosts certainty.
        if ($contentCategory !== 'Other' && $fileCategory !== 'Other' && $contentCategory === $fileCategory) {
            $confidence = 0.95;
        }

        // Filename vs OCR disagree: filename already chosen when non-Other; if OCR-only path, soften when ambiguous.
        if ($fileCategory !== 'Other' && $contentCategory !== 'Other' && $contentCategory !== $fileCategory) {
            $confidence = min($confidence, 0.88);
        }

        // Register filenames often embed WIR/MIR/SD/MAT/MST/DTF codes that do not match the
        // document body. Prefer OCR when (a) headline lines disagree, or (b) headline matches the
        // register code but full-window classification still finds a stronger type (e.g. T&C in body).
        // Work Inspection / MIR are NOT overridable: WIR forms often mention "shop drawings" or TOC
        // in comments/checklists, which must not move the file out of Work Inspection.
        // If the page already has a form title, do not let filename-code rules move it.
        static $filenameCodesOverridableByOcr = [
            'Material Submittal',
            'Document Transmittal',
            'Engineers Instruction',
            'Request For Information',
            'BOQ Bill Of Quantities',
        ];
        static $fullBodyOcrWinsWhenFilenameCodeMatches = [
            'Testing And Commissioning',
            'Site Incident Report',
            'Material Submittal',
            'Payment Application',
        ];
        if ($insideCategory === 'Other'
            && $ocr !== ''
            && $fileCategory !== 'Other'
            && in_array($fileCategory, $filenameCodesOverridableByOcr, true)) {
            $ocrOverride = 'Other';
            if ($ocrHeadlineCategory !== 'Other'
                && $ocrHeadlineCategory !== 'Incoming Or Outgoing Letter'
                && $ocrHeadlineCategory !== $fileCategory) {
                $ocrOverride = $ocrHeadlineCategory;
            }
            if ($ocrOverride === 'Other'
                && $contentCategory !== 'Other'
                && $contentCategory !== 'Incoming Or Outgoing Letter'
                && $contentCategory !== $fileCategory
                && in_array($contentCategory, $fullBodyOcrWinsWhenFilenameCodeMatches, true)) {
                $ocrOverride = $contentCategory;
            }
            if ($fileCategory === 'Material Submittal'
                && ($hasStrongMaterialSignal || self::textLooksLikeMaterialSubmittal($ocr))
                && in_array($ocrOverride, ['BOQ Bill Of Quantities', 'Prequalification'], true)
                && ! $hasStrongBoqSignal) {
                $ocrOverride = 'Other';
            }
            // Minutes title in filename or OCR beats an -SD- register code.
            if (preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/i', $upperName."\n".$ocr)) {
                $category = 'MOM';
                $source = 'filename';
                $confidence = max($confidence, 0.90);
                $ocrOverride = 'Other';
            }
            if ($ocrOverride !== 'Other') {
                $category = $ocrOverride;
                $source = 'ocr';
                $confidence = max($confidence, 0.84);
            }
        }

        // Filename register locks apply only when the page has no form title and
        // we have not already classified from the document contents.
        if ($insideCategory === 'Other' && $source !== 'ocr') {
            $ocrBeatsWir = in_array($contentCategory, ['Testing And Commissioning', 'Prequalification', 'Payment Application', 'Variation'], true)
                || in_array($ocrHeadlineCategory, ['Testing And Commissioning', 'Prequalification', 'Payment Application', 'Variation'], true);
            $filenameHasOtherRegister = $hasStrongShopDrawingSignal
                || $hasStrongMethodSignal
                || $hasStrongMaterialSignal
                || $hasStrongMirSignal
                || preg_match('/(?:^|[-_\/])(?:MAS|ST)(?:[-_\/]|$)/u', $upperName);
            if (! $ocrBeatsWir
                && $hasStrongWirSignal
                && ! $filenameHasOtherRegister) {
                $category = 'Work Inspection';
                $source = 'filename';
                $confidence = max($confidence, 0.92);
            } elseif (! $ocrBeatsWir
                && ! $filenameHasOtherRegister
                && preg_match('/WORK\s*INSPECTION\s*REQUEST/i', $ocr)) {
                $category = 'Work Inspection';
                $source = 'ocr';
                $confidence = max($confidence, 0.92);
            } elseif ($hasStrongMirSignal
                || (! $filenameHasOtherRegister && preg_match('/MATERIAL\s*INSPECTION\s*REQUEST/i', $ocr))) {
                $category = 'Material Inspection Request';
                $source = $hasStrongMirSignal ? 'filename' : 'ocr';
                $confidence = max($confidence, 0.92);
            } elseif (preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/i', $upperName)
                || preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/i', substr($ocr, 0, 1500))) {
                $category = 'MOM';
                $source = preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/i', $upperName) ? 'filename' : 'ocr';
                $confidence = max($confidence, 0.92);
            }

            if ($hasStrongShopDrawingSignal
                && ! preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/i', $upperName."\n".$ocr)) {
                $category = 'Shop Drawing';
                $source = 'filename';
                $confidence = max($confidence, 0.92);
            } elseif ($hasStrongMethodSignal) {
                $category = 'Method Statement';
                $source = 'filename';
                $confidence = max($confidence, 0.92);
            } elseif (preg_match('/(?:^|[-_\/])MAS(?:[-_\/]|$)/u', $upperName) && ! preg_match('/\bSAMPLE\b/i', $upperName)) {
                $category = 'Material Submittal';
                $source = 'filename';
                $confidence = max($confidence, 0.90);
            }
        }

        // A -MST-/-MET- register keeps Method Statement when OCR only mentions an instruction stamp.
        if ($hasStrongMethodSignal
            && in_array($category, ['Engineers Instruction', 'Incoming Or Outgoing Letter', 'Other'], true)
            && ! self::textIsDedicatedForm($ocr)
            && ! preg_match('/MAIL\s+TYPE\s*[:\-]?\s*(?:\R\s*)?(?:EMPLOYER|ENGINEER)\'?S?\s+INSTRUCTION/i', $ocr)) {
            $category = 'Method Statement';
            $source = 'filename';
            $confidence = max($confidence, 0.92);
        }

        // -CVI- / Confirmation of Verbal Instruction must never become Engineers Instruction.
        if ($hasStrongCviSignal
            && in_array($category, ['Engineers Instruction', 'Incoming Or Outgoing Letter', 'Other', 'Work Inspection'], true)) {
            $category = 'Confirmation Of Verbal Instruction';
            $source = 'filename';
            $confidence = max($confidence, 0.95);
        } elseif ($ocr !== ''
            && preg_match('/CONFIRMATION\s+OF\s+VERBAL\s+INSTRUCTION|\bCVI\s*No\.?\b/i', $ocr)
            && in_array($category, ['Engineers Instruction', 'Incoming Or Outgoing Letter', 'Other', 'Work Inspection'], true)
            && ! preg_match('/MAIL\s+TYPE\s*[:\-]?\s*(?:\R\s*)?(?:EMPLOYER|ENGINEER)\'?S?\s+INSTRUCTION/i', $ocr)) {
            $category = 'Confirmation Of Verbal Instruction';
            $source = 'ocr';
            $confidence = max($confidence, 0.93);
        }

        if ($insideCategory === 'Other'
            && $ocr !== ''
            && $fileCategory === 'Incoming Or Outgoing Letter'
            && ($ocrHeadlineCategory === 'Taking Over Certificate' || $contentCategory === 'Taking Over Certificate')) {
            $category = 'Taking Over Certificate';
            $source = 'ocr';
            $confidence = max($confidence, 0.84);
        }

        if ($insideCategory === 'Other'
            && $ocr !== ''
            && $fileCategory === 'Incoming Or Outgoing Letter'
            && ($ocrHeadlineCategory === 'Material Submittal' || $contentCategory === 'Material Submittal')) {
            $category = 'Material Submittal';
            $source = 'ocr';
            $confidence = max($confidence, 0.84);
        }

        if ($insideCategory === 'Other'
            && $ocr !== ''
            && $fileCategory === 'Incoming Or Outgoing Letter'
            && ($ocrHeadlineCategory === 'Engineers Instruction' || $contentCategory === 'Engineers Instruction')) {
            $category = 'Engineers Instruction';
            $source = 'ocr';
            $confidence = max($confidence, 0.84);
        }

        if ($insideCategory === 'Other'
            && $ocr !== ''
            && $fileCategory === 'Incoming Or Outgoing Letter'
            && ($ocrHeadlineCategory === 'Payment Application' || $contentCategory === 'Payment Application')) {
            $category = 'Payment Application';
            $source = 'ocr';
            $confidence = max($confidence, 0.84);
        }

        if ($insideCategory === 'Other'
            && $ocr !== ''
            && $fileCategory === 'Incoming Or Outgoing Letter'
            && ($ocrHeadlineCategory === 'Request For Information' || $contentCategory === 'Request For Information')) {
            $category = 'Request For Information';
            $source = 'ocr';
            $confidence = max($confidence, 0.84);
        }

        if ($insideCategory === 'Other'
            && $ocr !== ''
            && $fileCategory === 'Incoming Or Outgoing Letter'
            && ($ocrHeadlineCategory === 'BOQ Bill Of Quantities' || $contentCategory === 'BOQ Bill Of Quantities')) {
            $category = 'BOQ Bill Of Quantities';
            $source = 'ocr';
            $confidence = max($confidence, 0.84);
        }

        // Structured file names with an explicit type code (e.g. ...-SD-..., -WIR-,
        // -MIR-, -MST-, -MAT-, -DTF-) are usually reliable even when OCR is weak
        // or unavailable. Treat any of those as strong evidence for the matching
        // category so they cross the auto-classification confidence threshold.
        $strongSignalForCategory = [
            'Shop Drawing' => $hasStrongShopDrawingSignal,
            'Work Inspection' => $hasStrongWirSignal,
            'Material Inspection Request' => $hasStrongMirSignal,
            'Engineers Instruction' => $hasStrongEiSignal,
            'Request For Information' => $hasStrongRfiSignal,
            'BOQ Bill Of Quantities' => $hasStrongBoqSignal,
            'Method Statement' => $hasStrongMethodSignal,
            'Material Submittal' => $hasStrongMaterialSignal,
            'Monthly Report' => $hasStrongReportSignal,
            'KPI Report' => $hasStrongReportSignal,
            'Project Award Notification' => $hasStrongPanAwardSignal,
            'Payment Certificate' => $hasStrongPaymentCertificateSignal,
            'Defect Liability Certificate' => $hasStrongDlcSignal,
            'Variation' => $hasStrongVariationSignal,
            'Confirmation Of Verbal Instruction' => $hasStrongCviSignal,
            'Quality Observation Report' => $hasStrongQorSignal,
            'Site Observation Report' => $hasStrongSorSonSignal,
            'Site Incident Report' => $hasStrongSiteIncidentSignal,
            'Taking Over Certificate' => $hasStrongTocSignal,
            'Operation And Maintenance Manual' => $hasStrongOperationAndMaintenanceSignal,
            'Payment Application' => $hasStrongPaymentApplicationSignal,
            'Document Transmittal' => $hasStrongTransmittalSignal,
            'Incoming Or Outgoing Letter' => $hasStrongLetterRefSignal,
            'MOM' => (bool) preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/i', $upperName),
        ];
        if ($source === 'filename'
            && isset($strongSignalForCategory[$category])
            && $strongSignalForCategory[$category]) {
            $confidence = max($confidence, 0.80);
        }

        // Fallback for Folder Master names that have no hard-coded OCR/filename rules:
        // if still unclassified, match subfolder names from the DB tree against filename/OCR.
        if ($category === 'Other') {
            try {
                $catalogMatch = self::matchCatalogSubfolderName($rulesName, $ocr !== '' ? $ocr : null);
            } catch (\Throwable) {
                $catalogMatch = null;
            }
            if ($catalogMatch !== null) {
                $category = $catalogMatch['category'];
                $source = 'catalog_name';
                $confidence = $catalogMatch['confidence'];
            }
        }

        $meta = self::extractReferenceAndSubject($ocrText, $filename);

        return [
            'document_category' => $category,
            'category_source' => $source,
            'confidence' => round($confidence, 2),
            'reference_no' => $meta['reference_no'] ?? '—',
            'subject' => $meta['subject'] ?? '—',
        ];
    }

    /**
     * Match filename/OCR text to a Folder Master subfolder name (longest match wins).
     *
     * @return array{category: string, confidence: float}|null
     */
    protected static function matchCatalogSubfolderName(string $filename, ?string $ocrText): ?array
    {
        $haystack = strtoupper(trim(
            pathinfo($filename, PATHINFO_FILENAME)."\n".trim((string) $ocrText)
        ));
        if ($haystack === '') {
            return null;
        }
        $haystack = preg_replace('/\s+/u', ' ', $haystack) ?? $haystack;

        /** @var list<array{category: string, needle: string}> $pairs */
        $pairs = [];
        foreach (DocumentFolderCatalog::autoClassifyTargets() as $target) {
            $category = trim((string) ($target['category'] ?? ''));
            if ($category === '' || strcasecmp($category, 'Other') === 0) {
                continue;
            }
            foreach ($target['needles'] ?? [] as $needleRaw) {
                $needle = strtoupper(preg_replace('/\s+/u', ' ', trim((string) $needleRaw)) ?? '');
                if ($needle === '') {
                    continue;
                }
                $pairs[] = [
                    'category' => $category,
                    'needle' => $needle,
                ];
            }
        }

        if ($pairs === []) {
            return null;
        }

        usort($pairs, static fn (array $a, array $b): int => mb_strlen($b['needle']) <=> mb_strlen($a['needle']));

        foreach ($pairs as $pair) {
            $needle = $pair['needle'];
            $matched = false;
            // Short single-word needles need a word boundary (avoid "test" matching "latest").
            $useWordBoundary = mb_strlen($needle) <= 8 && ! str_contains($needle, ' ');
            if ($useWordBoundary || mb_strlen($needle) < 4) {
                $pattern = '/(?:^|[^A-Z0-9])'.preg_quote($needle, '/').'(?:[^A-Z0-9]|$)/u';
                $matched = (bool) preg_match($pattern, $haystack);
            } else {
                $matched = str_contains($haystack, $needle);
            }

            if (! $matched) {
                continue;
            }

            $confidence = mb_strlen($needle) >= 12 ? 0.84 : 0.78;

            return [
                'category' => $pair['category'],
                'confidence' => $confidence,
            ];
        }

        return null;
    }

    /**
     * Extract project number: first segment before hyphen (e.g. PSE20231011 from PSE20231011-PRS-PAR-DTF-00056).
     */
    protected static function extractProjectNumber(string $filename): ?string
    {
        $trimmed = trim($filename);
        if ($trimmed === '') {
            return null;
        }
        $parts = preg_split('/\s*-\s*/', $trimmed, 2);
        $first = trim($parts[0] ?? '');
        if ($first === '') {
            return null;
        }
        return $first;
    }

    /**
     * Guess upload subfolder from filename/title keywords and codes.
     */
    protected static function guessSubfolderFromTitle(string $filename, string $upper): string
    {
        // Avoid treating "Submission of … certificates" HR/memo filenames as letters (SUBMISSION alone is too broad).
        $hasLetterToken = (bool) preg_match('/(?:^|[^A-Z0-9])(?:LTR|LOR|LETTER|NOTICE|CORRESP(?:ONDENCE)?|COMMENTS?)(?:[^A-Z0-9]|$)/i', $upper);
        // Engineering letter reference numbering ("...-L003-24", "/L0017/25")
        // is also a strong indicator that a file is a project letter.
        $hasLetterRefNumber = (bool) preg_match('/(?:^|[^A-Z0-9])L\d{3,4}[-_\/]\d{2,4}(?:[^A-Z0-9]|$)/i', $upper);
        $hasLetterToken = $hasLetterToken || $hasLetterRefNumber;
        $hasTransmittalToken = (bool) preg_match('/\bDTF\b|\bDT\b|DOC\.?\s*TRANS|DOCUMENT\s*TRANSMITTAL|TRANSMITTAL\s*NOTE/i', $upper);
        // Register segment ...-L0002-24 sets letter heuristics; explicit material-submittal wording in the title must still win.
        $hasMaterialSubmittalKeyword = (bool) preg_match(
            '/MATERIAL\s*(?:TECHNICAL\s*|APPROVAL\s*)?SUBMITTAL+|SUBMITTAL+\s+TITLE\s*[:\-]\s*MATERIAL|(?:COMMENT|COMMENTS?)\s+ON\s+MATERIAL\s+SUBMITTAL+|ENGINEER\s+COMMENT\s+ON\s+MATERIAL\s+SUBMITTAL+|TYPE\s+OF\s+SUBMITTAL[\s\S]{0,80}\bMAT\b/i',
            $upper
        );

        // Register prefixes used in the sample set (AB-0003, AB-INFRA, …-AB-RW-…).
        if (preg_match('/(?:^|[^A-Z0-9])AB[-_]\d|(?:^|[^A-Z0-9])AB-INFRA|(?:^|-)AB[-_][A-Z]{2,}/i', $upper)
            && ! preg_match('/(?:^|[^A-Z0-9])AB[-_]?(?:SOR|SENCE)/i', $upper)) {
            return 'As Built Drawing Submittal';
        }
        // Keep As-Built docs out of Method Statement even if code contains "-MS-".
        if (preg_match('/\bAS[\s\-]*BUILT\b|\bASBUILT\b/i', $upper) && !$hasLetterToken) {
            return 'As Built Drawing Submittal';
        }
        if (preg_match('/SHOP\s*DRAWING\s*(?:\/\s*)?(?:SKETCH\s*)?SUBMITTAL|SKETCH\s*SUBMITTAL|(?:^|[^A-Z0-9])SDS(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Shop Drawing';
        }
        if (self::textLooksLikeMonthlyReport($upper)) {
            return 'Monthly Report';
        }
        if (preg_match('/(?:^|[^A-Z0-9])BOQ\b|\bBOQ\b|BILL\s+OF\s+QUANTIT/i', $upper)) {
            return 'BOQ Bill Of Quantities';
        }
        if (preg_match('/(?:^|[^A-Z0-9])(?:NCR)(?:[^A-Z0-9]|$)|NON[\s\-]*CONFORMANCE/i', $upper)) {
            return 'NCR';
        }
        if (preg_match('/(?:^|[^A-Z0-9])WAR(?:[^A-Z0-9]|$)|\bWARRANTY\b/i', $upper)) {
            return 'Warranty By Us';
        }
        if (preg_match('/DESIGN\s*CALCULATION|STRUCTURAL\s+DES(?:IGN)?/i', $upper)) {
            return 'Design Calculation';
        }
        if (preg_match('/ENGINEER\S{0,3}\s*INSTRUCTION|ENGINEER\s+INSTRUCTION/i', $upper)) {
            return 'Engineers Instruction';
        }
        if (preg_match('/(?:^|[^A-Z0-9])MEST(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Method Statement';
        }
        if (preg_match('/RE\.?\s*ENGINE|ENGINEER\S*\s*CORRESPONDENCE/i', $upper)) {
            return 'Engineers Correspondences';
        }
        // Letter-style ref + "Payment" in the title (not a payment certificate).
        if (preg_match('/\bPAYMENT\b/i', $upper)
            && ! preg_match('/PAYMENT\s*CERTI/i', $upper)
            && (self::textLooksLikePaymentApplication($upper) || preg_match('/L\d{3,4}[-_\/]\d{2,4}/i', $upper))) {
            return 'Payment Application';
        }

        if (preg_match('/INTERNAL\s*MEMO|MEMORANDUM|\b[A-Z]{2,}(?:-[A-Z]{2,})*-MEM-\d+/u', $upper)) {
            return 'Internal Memo';
        }
        if (preg_match('/\bIMO\d{3,5}\/SM\/[A-Z]{2}\/\d{2,4}\b/u', $upper)) {
            return 'Internal Memo';
        }
        // Project Award Notification / PAN — must win before Monthly Report / bare "REPORT".
        if (preg_match('/PROJECT\s+AWARD\s+NOTIFICATION|\bPAN\s*REPORT\b|\bPANREPORT\b|\(\s*PAN\s*\)|(?:^|[^A-Z0-9])PAN(?:[^A-Z0-9]|$)/u', $upper)) {
            return 'Project Award Notification';
        }
        if (preg_match('/\bTENDER\b|\bTENDER\s+DOCUMENT/i', $upper)) {
            return 'Enquireis';
        }

        // Defect liability / DLC must win before letter-ref heuristics (filenames often contain ...-L0374-24...).
        if (preg_match('/DEFECTS?\s+LIABILITY\s+CERTIFICATE|\bDLC\b|REQUEST\s+FOR\s+DEFECTS?\s+LIABILITY/i', $upper)) {
            return 'Defect Liability Certificate';
        }

        if (preg_match('/\bNO\s+OBJECTION\b|(?:^|[^A-Z0-9])NOC(?:[^A-Z0-9]|$)|WATER\s+NOC|ELECTRIC(?:ITY)?\s+NOC/i', $upper)) {
            return 'Permit and NOC';
        }
        if (preg_match('/\bPERMIT\b|BUILDING\s+PERMIT|WORK\s+PERMIT|CONSTRUCTION\s+PERMIT/i', $upper)) {
            return 'Permit and NOC';
        }

        // Variation / cost variation: filename often still contains ...-L0039-23... letter-style ref.
        if (preg_match('/\bVARIATION\b|COST\s+VARIATION|VARIATION\s+FOR|VARIATION\s+REQUEST|DESIGN\s+CHANGE.*?VARIATION/i', $upper)) {
            return 'Variation';
        }
        // CVI = Confirmation of Verbal Instruction (common ref segment ...-CVI-002...)
        if (preg_match('/(?:^|[^A-Z0-9])CVI(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Confirmation Of Verbal Instruction';
        }
        // QOR = Quality Observation Report (e.g. QOR-PRO-BK-0001_Closed.pdf)
        if (preg_match('/(?:^|[^A-Z0-9])QOR(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Quality Observation Report';
        }
        // SOR / SON = Site Observation Report (common register refs; "Closed" in name is workflow status only)
        if (preg_match('/(?:^|[^A-Z0-9])SOR(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Site Observation Report';
        }
        if (preg_match('/(?:^|[^A-Z0-9])SON(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Site Observation Report';
        }
        // Incident reports: ref segment ...-L0102-24- is a letter pattern but title is "Incident Report" / "Incident Rerport".
        if (preg_match('/SITE[\s\-]*INCIDENT[\s\-]+REPORT|INCIDENT[\s\-]+(?:REPORT|RERPORT)/i', $upper)) {
            return 'Site Incident Report';
        }
        // Explicit minutes titles must beat short register codes like -SD- in the same filename
        // (e.g. "AWAJ-SD-802-... -Minutes of Progress Meeting - 059.pdf").
        if (preg_match('/\bMOM\b|MINUTES\s*OF\s*(?:PROGRESS\s+)?MEETING|MINUTESOFMEETING/i', $upper)) {
            return 'MOM';
        }
        if (self::textLooksLikePrequalification($upper) && ! $hasMaterialSubmittalKeyword) {
            return 'Prequalification';
        }
        if (self::textLooksLikeTestingAndCommissioning($upper)) {
            return 'Testing And Commissioning';
        }
        if (preg_match('/WORK\s*INSPECTION\s*REQUEST|(?:^|[^A-Z0-9])WIR(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Work Inspection';
        }
        // IR register codes belong on short filenames (3501B-IR-L-1822), not random IR text in OCR.
        if (mb_strlen($upper) < 240 && self::filenameHasWorkInspectionCode($upper)) {
            return 'Work Inspection';
        }
        if (preg_match('/MATERIAL\s*INSPECTION\s*REQUEST|(?:^|[^A-Z0-9])MIR(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Material Inspection Request';
        }
        // Require a real TOC title or -TOC- register segment — bare "TOC" in OCR checklists is too noisy.
        if (preg_match('/TAKING\s*OVER\s*CERTIFICATE|(?:^|[^A-Z0-9])TOC(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Taking Over Certificate';
        }

        // Register "OMM" / "O&M" (and spelled-out title) must win over material codes like "MAS" in the same path.
        if (preg_match('/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Operation And Maintenance Manual';
        }

        if (self::textLooksLikePaymentApplication($upper)) {
            return 'Payment Application';
        }
        if (preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Request For Information';
        }
        if (preg_match('/(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b/i', $upper)) {
            return 'BOQ Bill Of Quantities';
        }

        if ($hasMaterialSubmittalKeyword) {
            return 'Material Submittal';
        }

        $hasStructuredRegisterCode = self::filenameHasStructuredRegisterCode($upper);

        // Prioritize clear letter/correspondence documents before generic short-code matches
        // like trailing "/MB" fragments in reference numbers.
        if ($hasLetterToken && ! $hasTransmittalToken && ! $hasStructuredRegisterCode) {
            return 'Incoming Or Outgoing Letter';
        }

        $codeMatches = [];
        preg_match_all('/(?:^|[^A-Z0-9])(DTF|DT|TRS|TRM|MIR|WIR|EMI|EI|RFI|BOQ|MTS|MST|MEST|MSS|MOS|MT|SDW|SDR|SDS|SD|DS|DWG|ABD|ASB|ABS|AB|MAT|MSA|MAS|MB|PQ|PREQ|PREQUL|MIRR|IR)(?:[^A-Z0-9]|$)/i', $upper, $codeMatches);
        $codes = array_unique(array_map('strtoupper', $codeMatches[1] ?? []));
        $hasPrequalificationKeyword = (bool) preg_match('/PRE[\s\-]*QUALIF(?:ICATION|ICATIONS)?|\bPREQUAL\b|\bPREQ\b/i', $upper);
        $hasMethodKeyword = (bool) preg_match('/METHOD\s*STATEMENT|METHOD\s+OF\s+STATEMENT|METHOD\s*ST(?:\.|ATEMENT)?|STATEMENT\s+SUBMITTAL|\bMTS\b|\bMST\b|\bMSS\b|\bMOS\b/i', $upper);
        $hasStrongMethodCode = in_array('MST', $codes, true)
            || in_array('MTS', $codes, true)
            || in_array('MSS', $codes, true)
            || in_array('MOS', $codes, true)
            || in_array('MT', $codes, true);

        // In mixed check-list OCR forms, "Work Method Statement" may appear as an unselected option.
        // If prequalification is present and there is no strong method code, prefer Prequalification.
        if ($hasPrequalificationKeyword && (!$hasMethodKeyword || !$hasStrongMethodCode)) {
            return 'Prequalification';
        }

        // Explicit business-document labels should win over ambiguous short codes
        // like "-MS-" that can also appear in non-submittal naming conventions.
        if (preg_match('/\bKPI\b|\bKEY\s*PERFORMANCE\s*INDICATOR\b/i', $upper)) {
            return 'KPI Report';
        }
        if (preg_match('/(?:^|[^A-Z0-9])MPR(?:[^A-Z0-9]|$)|MONTHLY[\s\-_A-Z0-9]*REPORT|PROGRESS[\s\-_A-Z0-9]*REPORT|MAINTENANCE[\s\-_A-Z0-9]*REPORT/i', $upper)) {
            return 'Monthly Report';
        }

        // Prefer Material Submittal when explicit material indicators exist.
        // This prevents OCR legend text like "SD = Shop Drawings" from overriding
        // actual "Submittal Title: Material Submittal ...".
        if ($hasMaterialSubmittalKeyword || in_array('MAT', $codes, true) || in_array('MB', $codes, true)) {
            return 'Material Submittal';
        }

        if (in_array('DTF', $codes, true)) {
            return 'Document Transmittal';
        }
        if (in_array('DT', $codes, true) || in_array('TRS', $codes, true) || in_array('TRM', $codes, true)) {
            return 'Document Transmittal';
        }
        // Drawing sheet index only when it looks like a sheet trail (e.g. ...-DS-058-01-Code A.pdf),
        // not bare ...-DS-009 Rev... (often document / transmittal register).
        if (in_array('DS', $codes, true)) {
            if (preg_match('/DESIGN\s*CALC|STRUCTURAL\s+DES/i', $upper)) {
                return 'Design Calculation';
            }
            if (preg_match('/SHOP|DRAWING|\bDWG\b|CODE\s+[A-Z0-9]|DS[-_]\d{2,}[-_]\d{2,}/i', $upper)) {
                return 'Shop Drawing';
            }
            // …-DS-0009 Rev00 is usually a design calculation, not a drawing sheet.
            if (preg_match('/DS[-_]\d{3,4}\b/i', $upper)) {
                return 'Design Calculation';
            }
            if (preg_match('/\bREV\d/i', $upper)) {
                return 'Document Transmittal';
            }
        }
        if (in_array('MIR', $codes, true) || in_array('MIRR', $codes, true)) {
            return 'Material Inspection Request';
        }
        if (in_array('EMI', $codes, true) || in_array('EI', $codes, true)) {
            return 'Engineers Instruction';
        }
        if (in_array('RFI', $codes, true)) {
            return 'Request For Information';
        }
        if (in_array('BOQ', $codes, true)) {
            return 'BOQ Bill Of Quantities';
        }
        if (in_array('WIR', $codes, true) || (in_array('IR', $codes, true) && ! in_array('MAT', $codes, true))) {
            return 'Work Inspection';
        }
        if (in_array('ABD', $codes, true) || in_array('ASB', $codes, true) || in_array('ABS', $codes, true) || in_array('AB', $codes, true)) {
            return 'As Built Drawing Submittal';
        }
        if (in_array('SDW', $codes, true) || in_array('SDR', $codes, true) || in_array('SDS', $codes, true) || in_array('SD', $codes, true)) {
            return 'Shop Drawing';
        }
        if (in_array('DWG', $codes, true)) {
            return 'Shop Drawing';
        }
        if (in_array('MST', $codes, true) || in_array('MEST', $codes, true) || in_array('MSS', $codes, true) || in_array('MOS', $codes, true)) {
            return 'Method Statement';
        }
        if (in_array('MTS', $codes, true) || in_array('MT', $codes, true)) {
            return 'Method Statement';
        }
        if (self::filenameHasMethodStatementCode($upper)) {
            return 'Method Statement';
        }
        if (in_array('MAT', $codes, true)) {
            return 'Material Submittal';
        }
        // MAS = Material Approval Submittal in Tanseeq/GCC registers (not a physical sample).
        if (in_array('MAS', $codes, true) || preg_match('/MATERIAL\s+APPROVAL\s+SUBMITTAL|\bMAS\s+OF\b/i', $upper)) {
            return 'Material Submittal';
        }
        if (in_array('MSA', $codes, true)) {
            return 'Material Sample';
        }
        if (self::filenameHasShopDrawingCode($upper)) {
            return 'Shop Drawing';
        }
        if (in_array('MB', $codes, true)) {
            return 'Material Submittal';
        }
        if (in_array('PQ', $codes, true) || in_array('PREQ', $codes, true) || in_array('PREQUL', $codes, true)) {
            return 'Prequalification';
        }

        if (preg_match('/\bDTF\b|\bDT\b|DOC\.?\s*TRANS|DOCUMENT\s*TRANSMITTAL|TRANSMITTAL/i', $upper)) {
            return 'Document Transmittal';
        }
        if (preg_match('/METHOD\s*STATEMENT|METHOD\s+OF\s+STATEMENT|METHOD\s*ST(?:\.|ATEMENT)?|STATEMENT\s+SUBMITTAL|\bMTS\b|\bMST\b|\bMSS\b|\bMOS\b/i', $upper)) {
            return 'Method Statement';
        }
        if (preg_match('/AS\s*BUILT/i', $upper)) {
            return 'As Built Drawing Submittal';
        }
        if (preg_match('/SHOP\s*DRAWING|\bDWG\b|(?:^|[^A-Z0-9])SDR(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Shop Drawing';
        }
        // "WORK INSPECTION REQUEST" contains INSPECTION+REQUEST — classify work before generic MIR phrase.
        if (preg_match('/WORK\s*INSPECTION/i', $upper)) {
            return 'Work Inspection';
        }
        if (preg_match('/MATERIAL\s*INSPECTION\s*REQUEST|\bMIR\b/i', $upper)
            || (preg_match('/INSPECTION\s*REQUEST/i', $upper) && !preg_match('/WORK\s*INSPECTION/i', $upper))) {
            return 'Material Inspection Request';
        }
        if (preg_match('/MATERIAL\s*SUBMITTAL|\bMAT(?:ERIAL)?\s*SUB(?:MITTAL)?\b/i', $upper)) {
            return 'Material Submittal';
        }
        if (preg_match('/SAMPLE/i', $upper)) {
            return 'Material Sample';
        }
        if (preg_match('/INVOICE/i', $upper) && preg_match('/PROFORMA/i', $upper)) {
            return 'Proforma Invoice';
        }
        if (preg_match('/SUPPLIER\s*INVOICE/i', $upper)) {
            return 'Supplier Invoice';
        }
        if (preg_match('/INVOICE/i', $upper)) {
            return 'Invoice';
        }
        if (preg_match('/PAYMENT\s*VOUCHER/i', $upper)) {
            return 'Payment Voucher';
        }
        if (preg_match('/RECEIPT\s*VOUCHER/i', $upper)) {
            return 'Receipt Voucher';
        }
        if (preg_match('/CREDIT\s*NOTE/i', $upper)) {
            return 'Sales Credit Note';
        }
        if (preg_match('/DELIVERY\s*NOTE/i', $upper) && preg_match('/SUPPLIER/i', $upper)) {
            return 'Supplier Delivery Note';
        }
        if (preg_match('/TIME\s*SHEET/i', $upper)) {
            return 'Supplier Time Sheets';
        }
        if (preg_match('/BANK\s*GUA?RANTEE/i', $upper)) {
            return 'Bank Gurantees';
        }
        if (!$hasTransmittalToken && $hasLetterToken) {
            return 'Incoming Or Outgoing Letter';
        }
        if (preg_match('/LETTER/i', $upper)) {
            return 'Incoming Or Outgoing Letter';
        }
        if (preg_match('/INTERNAL\s*MEMO/i', $upper)) {
            return 'Internal Memo';
        }
        if (preg_match('/KPI/i', $upper)) {
            return 'KPI Report';
        }
        if (preg_match('/MONTHLY\s*REPORT|PROGRESS\s*REPORT/i', $upper)) {
            return 'Monthly Report';
        }
        // Fallback: generic "report" only when it is not a PAN / award notification.
        if (preg_match('/\bREPORT\b/i', $upper)
            && ! preg_match('/\bPAN\b|AWARD\s*NOTIFICATION/i', $upper)) {
            return 'Monthly Report';
        }
        if (preg_match('/PAYMENT\s*CERTI(?:FICATE|ACATE)|SUBCONTRACTOR\s*PAYMENT\s*CERTI|(?:^|[^A-Z0-9])PC[#\/\-\s]*\d{1,3}(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Payment Certificate';
        }
        if (preg_match('/AWARD\s*NOTIFICATION|\bPAN\b/i', $upper)) {
            return 'Project Award Notification';
        }
        if (preg_match('/SNAG/i', $upper)) {
            return 'Snags';
        }
        if (preg_match('/SPARE\s*PART/i', $upper)) {
            return 'Spare Parts';
        }
        if (preg_match('/\bNO\s+OBJECTION\b|(?:^|[^A-Z0-9])NOC(?:[^A-Z0-9]|$)|WATER\s+NOC|ELECTRIC(?:ITY)?\s+NOC/i', $upper)) {
            return 'Permit and NOC';
        }
        if (preg_match('/\bPERMIT\b|BUILDING\s+PERMIT|WORK\s+PERMIT|CONSTRUCTION\s+PERMIT/i', $upper)) {
            return 'Permit and NOC';
        }
        if (preg_match('/DEFECTS?\s+LIABILITY\s+CERTIFICATE|\bDLC\b|REQUEST\s+FOR\s+DEFECTS?\s+LIABILITY/i', $upper)) {
            return 'Defect Liability Certificate';
        }
        if (preg_match('/ENGINEER\S*\s*CORRESPONDENCE/i', $upper)) {
            return 'Engineers Correspondences';
        }
        if (preg_match('/ENGINEER\S*\s*INSTRUCTION/i', $upper)) {
            return 'Engineers Instruction';
        }
        if (preg_match('/\bMOM\b|MINUTES\s+OF\s+(?:PROGRESS\s+)?MEETING|MINUTES\s+OF\s+MEETING/i', $upper)) {
            return 'MOM';
        }
        if (preg_match('/\bNCR\b|NON\s*CONFORMANCE/i', $upper)) {
            return 'NCR';
        }
        if (preg_match('/OPERATION\s*AND\s*MAINTENANCE|\bO&M\b|(?:^|[^A-Z0-9])OMM(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Operation And Maintenance Manual';
        }
        if (self::textLooksLikePaymentApplication($upper)) {
            return 'Payment Application';
        }
        if (preg_match('/(?:^|[^A-Z0-9])QOR(?:[^A-Z0-9]|$)|QUALITY\s*OBSERVATION\s*REPORT/i', $upper)) {
            return 'Quality Observation Report';
        }
        if (preg_match('/REQUEST\s*FOR\s*INFORMATION|(?:^|[^A-Z0-9])RFI(?:[^A-Z0-9]|$)/i', $upper)) {
            return 'Request For Information';
        }
        if (preg_match('/(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b/i', $upper)) {
            return 'BOQ Bill Of Quantities';
        }
        if (preg_match('/(?:^|[^A-Z0-9])(?:SOR|SON)(?:[^A-Z0-9]|$)|SITE\s*OBSERVATION\s*REPORT/i', $upper)) {
            return 'Site Observation Report';
        }
        if (preg_match('/SITE[\s\-]*INCIDENT[\s\-]+REPORT|INCIDENT[\s\-]+(?:REPORT|RERPORT)/i', $upper)) {
            return 'Site Incident Report';
        }
        if (self::textLooksLikeTestingAndCommissioning($upper)) {
            return 'Testing And Commissioning';
        }
        if (preg_match('/(?:^|[^A-Z0-9])CVI(?:[^A-Z0-9]|$)|CONFIRMATION\s+OF\s+VERBAL|VERBAL\s*INSTRUCTION/i', $upper)) {
            return 'Confirmation Of Verbal Instruction';
        }
        if (preg_match('/VARIATION/i', $upper)) {
            return 'Variation';
        }
        if (preg_match('/WARRANTY/i', $upper)) {
            return 'Warranty By Us';
        }
        if (preg_match('/PROJECT\s+TECHNICAL\s+DOCUMENTS?|TECHNICAL\s+DOCUMENTATION\s+FOR\s+PROJECT|\bPTD\b/i', $upper)) {
            return 'Project Technical Documents';
        }
        if (preg_match('/DESIGN\s*CALCULATION/i', $upper)) {
            return 'Design Calculation';
        }
        if (preg_match('/CATALOG/i', $upper)) {
            return 'Catalogs';
        }
        if (preg_match('/DELIVERY\s*ORDER/i', $upper)) {
            return 'Delivery Order';
        }
        if (preg_match('/ENQUIR/i', $upper)) {
            return 'Enquireis';
        }
        if (preg_match('/GOOD\s*RECEIPT\s*NOTE|\bGRN\b/i', $upper)) {
            return 'Good Receipt Note';
        }
        if (preg_match('/MATERIAL\s*ISSUE\s*NOTE|\bMIN\b/i', $upper)) {
            return 'Material Issue Note';
        }
        if (preg_match('/MATERIAL\s*RETURN\s*NOTE|\bMRN\b/i', $upper)) {
            return 'Material Return Note';
        }
        // Require explicit "PURCHASE ORDER" or PO followed by a number/NO so
        // letterhead addresses like "P.O. Box 12345" do not trigger this.
        if (preg_match('/PURCHASE\s*ORDER/i', $upper)
            || preg_match('/\bPO\b(?!\s*BOX)\s*(?:NO\.?|NUMBER|#|\d)/i', $upper)) {
            return 'Purchase Order';
        }
        if (preg_match('/PURCHASE\s*REQUEST/i', $upper)
            || preg_match('/\bPR\b(?!\s*OFFICE)\s*(?:NO\.?|NUMBER|#|\d)/i', $upper)) {
            return 'Purchase Request';
        }
        if (preg_match('/QUOTATION/i', $upper)) {
            return 'Quotations';
        }
        if (preg_match('/SALES\s*ORDER/i', $upper)) {
            return 'Sales Order';
        }
        if (preg_match('/TRADE\s*LICENSE/i', $upper)) {
            return 'Trade License certificate';
        }
        if (preg_match('/VAT\s*REGISTRATION/i', $upper)) {
            return 'VAT Registration Certificate';
        }
        if (preg_match('/VENDOR\s*REGISTRATION/i', $upper)) {
            return 'Vendor Registration certificate';
        }
        if (preg_match('/PREQUALIFICATION/i', $upper)) {
            return 'Prequalification';
        }
        if (preg_match('/(?:^|[^A-Z0-9])BOQ(?:[^A-Z0-9]|$)|\bBILL\s+OF\s+QUANTITIES\b|\bBILL\s+OF\s+QUANTITY\b/i', $upper)) {
            return 'BOQ Bill Of Quantities';
        }
        return 'Other';
    }

    /**
     * Suggest entity_id, project_id, document_category from a filename by matching project number in DB.
     */
    public static function suggestPlacement(string $filename): array
    {
        $parsed = self::parse($filename);
        $projectNumber = $parsed['project_number'];
        $category = $parsed['document_category'];

        $project = null;
        if ($projectNumber !== null) {
            $project = Project::with('entity')
                ->where('project_number', $projectNumber)
                ->first();
            if (!$project) {
                $project = Project::with('entity')
                    ->where('project_number', 'like', $projectNumber . '%')
                    ->first();
            }
        }

        return [
            'entity_id' => $project?->entity_id,
            'project_id' => $project?->id,
            'project_number' => $projectNumber,
            'document_category' => $category,
        ];
    }

    /**
     * Main sidebar folder name for a document_type value (subfolder), or null if unknown.
     */
    public static function mainFolderForDocumentType(?string $documentType): ?string
    {
        if ($documentType === null || trim($documentType) === '') {
            return null;
        }
        $trimmed = trim($documentType);
        foreach (self::sidebarFolderTree() as $mainName => $subfolders) {
            if (in_array($trimmed, $subfolders, true)) {
                return $mainName;
            }
        }

        return null;
    }

    /**
     * Human-readable folder column: "Main folder / Subfolder" using stored document_type or filename parse.
     */
    /**
     * Resolve the best "sub folder" label to display for a row from the page
     * contents when OCR is available. Filename is only used before the file
     * has been read, or when the page has no form title.
     *
     * Rows locked by a manual upload always show the stored document_type.
     */
    protected static function resolveSubLabel(?string $documentType, ?string $fileName, ?string $ocrText = null, bool $folderLocked = false): ?string
    {
        $type = $documentType !== null && trim($documentType) !== '' ? trim($documentType) : null;

        if ($folderLocked && $type !== null) {
            return $type;
        }

        $ocr = is_string($ocrText) && trim($ocrText) !== '' ? $ocrText : null;
        if ($ocr !== null) {
            $auto = self::classifyForAutomation((string) ($fileName ?? ''), $ocr);
            $autoCat = (string) ($auto['document_category'] ?? '');
            $autoConf = (float) ($auto['confidence'] ?? 0);
            if ($autoCat === 'Incoming Or Outgoing Letter' && self::textLooksLikePaymentApplication($ocr)) {
                return 'Payment Application';
            }
            if ($autoCat !== '' && $autoCat !== 'Other' && $autoConf >= 0.70) {
                return $autoCat;
            }
            if (self::textLooksLikePaymentApplication($ocr)) {
                return 'Payment Application';
            }

            return $type;
        }

        return $type;
    }

    public static function folderDisplayLabel(?string $documentType, ?string $fileName = null, ?string $ocrText = null, bool $folderLocked = false): string
    {
        try {
            $type = self::resolveSubLabel($documentType, $fileName, $ocrText, $folderLocked);
            if ($type === null) {
                return '—';
            }
            $main = self::mainFolderForDocumentType($type);

            return $main !== null ? $main.' / '.$type : $type;
        } catch (\Throwable $e) {
            $type = $documentType !== null && trim($documentType) !== '' ? trim($documentType) : null;

            return $type ?? '—';
        }
    }

    public static function folderSubLabel(?string $documentType, ?string $fileName = null, ?string $ocrText = null, bool $folderLocked = false): string
    {
        try {
            $type = self::resolveSubLabel($documentType, $fileName, $ocrText, $folderLocked);

            return $type !== null && $type !== '' ? $type : '—';
        } catch (\Throwable $e) {
            $type = $documentType !== null && trim($documentType) !== '' ? trim($documentType) : null;

            return $type !== null && $type !== '' ? $type : '—';
        }
    }

    /**
     * SQL LIKE patterns used when browsing a sidebar folder so rows whose stored
     * document_type is stale still appear when the filename register code matches.
     *
     * @return list<string>
     */
    public static function folderSearchFilenameLikePatterns(string $category): array
    {
        return match ($category) {
            'Material Submittal' => ['%-MAT-%', '%PIC-MAT%', '%-MB-%', '%-MAS-%'],
            'Material Inspection Request' => ['%-MIR-%', '%-MIRR-%'],
            'BOQ Bill Of Quantities' => ['%-BOQ-%'],
            'Work Inspection' => ['%-WIR-%', '%-IR-L-%', '%-IR-%'],
            'Shop Drawing' => ['%-SD-%', '%-DS-%', '%-SDW-%'],
            'Engineers Instruction' => ['%-EMI-%', '%-EI-%'],
            'As Built Drawing Submittal' => ['%-ABD-%', '%-ASB-%', '%-ABS-%'],
            'Incoming Or Outgoing Letter' => ['%-LTR-%', '%-LOR-%'],
            'Document Transmittal' => ['%-DTF-%', '%-TRS-%', '%-TRM-%'],
            'Request For Information' => ['%-RFI-%'],
            'Method Statement' => ['%-MST-%', '%-MTS-%', '%-MSS-%', '%-MS-%'],
            default => [],
        };
    }

    /**
     * Apply sidebar/search folder filter: stored document_type OR filename code,
     * with cross-folder exclusions (e.g. MAT files hidden from BOQ browse).
     * Filename matching never applies to rows locked by a manual upload.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Document>  $query
     * @param  list<string>  $documentTypeFilters
     * @return \Illuminate\Database\Eloquent\Builder<Document>
     */
    public static function applyFolderTypeFilter($query, array $documentTypeFilters)
    {
        if ($documentTypeFilters === []) {
            return $query;
        }

        return $query->where(function ($outer) use ($documentTypeFilters) {
            $outer->where(function ($inner) use ($documentTypeFilters) {
                $inner->where(function ($typeQuery) use ($documentTypeFilters) {
                    foreach ($documentTypeFilters as $type) {
                        $typeQuery->orWhereRaw('LOWER(document_type) = LOWER(?)', [$type]);
                    }
                });
                foreach ($documentTypeFilters as $type) {
                    foreach (self::folderSearchFilenameLikePatterns($type) as $pattern) {
                        $inner->orWhere(function ($byName) use ($pattern) {
                            $byName->where('folder_locked', false)
                                ->where('file_name', 'like', $pattern);
                        });
                    }
                }
            });

            if (in_array('BOQ Bill Of Quantities', $documentTypeFilters, true)) {
                foreach (self::folderSearchFilenameLikePatterns('Material Submittal') as $pattern) {
                    $outer->where(function ($exclude) use ($pattern) {
                        $exclude->where('folder_locked', true)
                            ->orWhere('file_name', 'not like', $pattern);
                    });
                }
            }

            if (in_array('Work Inspection', $documentTypeFilters, true)) {
                $outer->where(function ($exclude) {
                    $exclude->where('folder_locked', true)
                        ->orWhere('file_name', 'not like', '%-MAT-IR-%');
                });
            }
        });
    }

    /**
     * Same subfolder lists as the left navigation (see layouts.app sidebar).
     *
     * @return array<string, list<string>>
     */
    public static function sidebarFolderTree(): array
    {
        return DocumentFolderCatalog::tree();
    }

    /**
     * Flat list of all document-type / subfolder labels (for AI folder classification).
     *
     * @return list<string>
     */
    public static function allDocumentTypes(): array
    {
        $types = [];
        foreach (self::sidebarFolderTree() as $subs) {
            foreach ($subs as $sub) {
                $sub = trim((string) $sub);
                if ($sub !== '') {
                    $types[$sub] = $sub;
                }
            }
        }

        return array_values($types);
    }

    /**
     * Built-in fallback tree used when the folder master tables are empty.
     *
     * @return array<string, list<string>>
     */
    public static function hardcodedSidebarFolderTree(): array
    {
        return [
            'Financial Documents' => [
                'Bank Gurantees',
                'Invoice',
                'Payment Voucher',
                'Proforma Invoice',
                'Receipt Voucher',
                'Sales Credit Note',
                'Supplier Delivery Note',
                'Supplier Invoice',
                'Supplier Time Sheets',
            ],
            'General Correspondence' => [
                'Incoming Or Outgoing Letter',
                'Internal Memo',
                'KPI Report',
                'Monthly Report',
                'Payment Certificate',
                'Project Award Notification',
                'Snags',
                'Spare Parts',
                'Permit and NOC',
            ],
            'Project Correspondence' => [
                'BOQ Bill Of Quantities',
                'Defect Liability Certificate',
                'Engineers Correspondences',
                'Engineers Instruction',
                'MOM',
                'NCR',
                'Operation And Maintenance Manual',
                'Payment Application',
                'Quality Observation Report',
                'Request For Information',
                'Site Observation Report',
                'Site Incident Report',
                'Taking Over Certificate',
                'Testing And Commissioning',
                'Variation',
                'Warranty By Us',
                'Design Calculation',
                'Confirmation Of Verbal Instruction',
                'Project Technical Documents',
            ],
            'Purchase Documents' => [
                'Catalogs',
                'Delivery Order',
                'Enquireis',
                'Good Receipt Note',
                'Material Issue Note',
                'Material Return Note',
                'Purchase Order',
                'Purchase Request',
                'Quotations',
                'Sales Order',
                'Trade License certificate',
                'VAT Registration Certificate',
                'Vendor Registration certificate',
            ],
            'Transmittals Documents' => [
                'As Built Drawing Submittal',
                'Material Submittal',
                'Material Inspection Request',
                'Method Statement',
                'Prequalification',
                'Shop Drawing',
                'Work Inspection',
                'Document Transmittal',
                'Material Sample',
            ],
        ];
    }
}
