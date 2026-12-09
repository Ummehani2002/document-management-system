<?php

use App\Services\DocumentFilenameParser;

$matFilename = '1TB03300-007C33-PIC-MAT-IR-0002[C0] (B).pdf';

test('mat filename code is not reclassified as boq from incidental ocr text', function () use ($matFilename) {
    $result = DocumentFilenameParser::classifyForAutomation(
        $matFilename,
        "Project form\nBOQ Bill Of Quantities\nSome extracted schedule text"
    );

    expect($result['document_category'])->toBe('BOQ Bill Of Quantities');
    expect($result['category_source'])->toBe('ocr');
});

test('material submittal form title wins over boq mention in ocr body', function () use ($matFilename) {
    $ocr = "Material Submittal Form\nAMAALA\nGeneral Information\nProgram Name: TRIPLE BAY\nRef. No.: 1TB03300-007C33-PIC-MAT-IR-0002\nBill of Quantities schedule attached";

    expect(DocumentFilenameParser::guessSubfolderFromDocumentText($ocr))->toBe('Material Submittal');

    $result = DocumentFilenameParser::classifyForAutomation($matFilename, $ocr);

    expect($result['document_category'])->toBe('Material Submittal');
});

test('mat filename displays as material submittal even when stored type is stale boq', function () use ($matFilename) {
    expect(DocumentFilenameParser::folderSubLabel(
        'BOQ Bill Of Quantities',
        $matFilename,
        "Material Submittal Form\nBill of Quantities schedule attached"
    ))->toBe('Material Submittal');
});

test('pan report filename goes to project award notification not monthly report', function () {
    $result = DocumentFilenameParser::classifyForAutomation('PSE20251025_PANReport.pdf', null);

    expect($result['document_category'])->toBe('Project Award Notification');
    expect($result['confidence'])->toBeGreaterThanOrEqual(0.70);
});

test('sdr filename goes to shop drawing not engineers instruction', function () {
    $filename = '4692-ABC-WIM-EYWA-SDR-ARC-001-00-Main Pool Setting Out Layout Level 1_BSB_B.pdf';
    $ocr = "Drawing legend\nEI = Engineers Instruction\nSD = Shop Drawings\nMain Pool Setting Out";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Other');
});

test('internal memo ocr wins over incidental boq mention', function () {
    $ocr = "INTERNAL MEMO\nTo: Project Team\nSubject: Budget note\nPlease review BOQ Bill Of Quantities attachment.";

    expect(DocumentFilenameParser::guessSubfolderFromDocumentText($ocr))->toBe('Internal Memo');

    $result = DocumentFilenameParser::classifyForAutomation('PSE20261002.pdf', $ocr);

    expect($result['document_category'])->toBe('Internal Memo');
});

test('wir filename stays work inspection even when ocr mentions taking over certificate', function () {
    $filename = 'CMO-PSP-DS21-WIR-000003_00_B.pdf';
    $ocr = "WORK INSPECTION REQUEST\nSubmittal Ref: CMO-PSP-DS21-WIR-000003\nArea: Tower\n"
        ."The Contractor hereby confirms items Comply to Contract Documents.\n"
        ."Sleeve size shall be approved shop drawings.\nApproved irrigation shop drawings shall be attached.\n"
        ."Checklist option: Taking Over Certificate TOC";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Work Inspection');
});

test('minutes of progress meeting beats sd code in filename', function () {
    $filename = 'AWAJ-SD-802-190-25 -Minutes of Progress Meeting - 059.pdf';

    $result = DocumentFilenameParser::classifyForAutomation($filename, null);

    expect($result['document_category'])->toBe('MOM');
    expect($result['confidence'])->toBeGreaterThanOrEqual(0.70);
});

test('minutes ocr title beats sd code even without minutes words in filename stem alone', function () {
    $filename = 'AWAJ-SD-802-190-25-059.pdf';
    $ocr = "MINUTES OF PROGRESS MEETING # 059\nGolf Residence Fortimo\nPage 1 of 9";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('MOM');
});

test('prequalification for laboratory testing is not testing and commissioning', function () {
    $filename = 'DXB2-PSP-LS-SCAR-000001-02_A.pdf';
    $ocr = "Subject: Pre-qualification Document for Laboratory Testing (Independent Laboratory L.L.C)\n"
        ."Document Type: Pre-Qualification\nDescription: Pre-qualification Document for Laboratory Testing\n"
        ."For GHD/RED Engineering COMMENTS\nNo Objection.";

    expect(DocumentFilenameParser::guessSubfolderFromDocumentText($ocr))->toBe('Prequalification');

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Prequalification');
});

test('preq filename code goes to prequalification', function () {
    $result = DocumentFilenameParser::classifyForAutomation('PSE20231011-PRS-PREQ-00001 R.00.pdf', null);

    expect($result['document_category'])->toBe('Prequalification');
});

test('sample register filenames map to the sharepoint folders', function (string $filename, string $folder) {
    $result = DocumentFilenameParser::classifyForAutomation($filename, null);

    expect($result['document_category'])->toBe($folder);
})->with([
    ['AB-0003-R000-Staircase-ST-PO-01-Plan.pdf', 'As Built Drawing Submittal'],
    ['RYM-PRO-POL-DT-0003 R.00 - Health.pdf', 'Document Transmittal'],
    ['DXB2-LOR-PSP-LTR-00001_Programme.pdf', 'Incoming Or Outgoing Letter'],
    ['PSE2024-10111-PRS-PAR-MIR-HLS-00001.pdf', 'Material Inspection Request'],
    ['PSE20241019-WG-PRO-MAS-0001 - Code.pdf', 'Material Submittal'],
    ['P158.01_MAT_INFRA2_CIV-0003-R1.pdf', 'Material Submittal'],
    ['1TB02012-012C20-PIC-MTS-0001[C4].pdf', 'Method Statement'],
    ['C1-C2-CSCEE-XLN-MEST-0055_R00.pdf', 'Method Statement'],
    ['UNEC-PJA-SDS-INF-FRN-001-R1-Sewer.pdf', 'Shop Drawing'],
    ['Al Jada BOQ.pdf', 'BOQ Bill Of Quantities'],
    ['PJE20231001-BK-CVI-0050 Bench.pdf', 'Confirmation Of Verbal Instruction'],
    ['QOR-PRO-BK-0001_Closed.pdf', 'Quality Observation Report'],
    ['NCR 0003.pdf', 'NCR'],
    ['NCR-CIVIL-002 Rev02 AAN.pdf', 'NCR'],
    ['PJE20231001-BK-O&M-0004 Rev01.pdf', 'Operation And Maintenance Manual'],
    ['Coordination MOM No. 008.pdf', 'MOM'],
    ['202406192329 Minutes Of Meeting - PJE2.pdf', 'MOM'],
    ['211106-LWWN-UA-EI-002.pdf', 'Engineers Instruction'],
    ['0009.Engineer\'s Instruction No.002.pdf', 'Engineers Instruction'],
    ['P158.01_RFI_Morocco_CIV-0002-R0.pdf', 'Request For Information'],
    ['F1004_SON_010 - Closed.pdf', 'Site Observation Report'],
    ['PJE20231001-AV-L0039-23 - Cost Variation.pdf', 'Variation'],
    ['MASAS-P2-LSC-WAR-HLS-PSC-PA.pdf', 'Warranty By Us'],
    ['LTR-0174 Section Taking Over Certificate.pdf', 'Taking Over Certificate'],
    ['PSE20231015-F1004-DS-0009 Rev00 AAN.pdf', 'Design Calculation'],
]);

test('shop drawing sketch submittal form goes to shop drawing', function () {
    $filename = 'PIE20241002-7622-PSC-N-SR-0012-REV-01_AAN.pdf';
    $ocr = "SHOP DRAWING / SKETCH SUBMITTAL\nSubmittal No: PIE20241002-7622-PSC-FFN-SR-0012";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Shop Drawing');
});

test('tanseeq ir register filename goes to work inspection', function () {
    $filename = '3501B-IR-L-1822_R0_B_20260904.pdf';

    $result = DocumentFilenameParser::classifyForAutomation($filename, null);

    expect($result['document_category'])->toBe('Work Inspection');
    expect($result['confidence'])->toBeGreaterThanOrEqual(0.70);
    expect($result['reference_no'])->toBe('3501B-IR-L-1822');
});

test('mat-ir material submittal is not classified as work inspection', function () use ($matFilename) {
    $result = DocumentFilenameParser::classifyForAutomation($matFilename, null);

    expect($result['document_category'])->toBe('Material Submittal');
});

test('tanseeq sd filename stays shop drawing when ocr mentions rfi', function () {
    $filename = 'PBET-SPML-GCL-LSC-SD-970647 EXPANSION & CONTROL JOINTS LAYOUT AND DETAILS SHEET 01 OF 03.pdf';
    $ocr = "Drawing legend\nRFI = Request For Information\nSD = Shop Drawings\nExpansion joints";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Other');
});

test('tanseeq ms filename stays method statement when ocr looks like a letter', function () {
    $filename = 'TS-SPML-PBET-LSC-MS-0202-01_B MS RA for Cast-in-Situ Concrete Works at Hardscape areas.pdf';
    $ocr = "TO: Engineer\nFROM: Contractor\nREF: SQM-LA-1187-2026-RPT-000033\nSUBJECT: Please find attached";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Method Statement');
});

test('tanseeq mas of concrete is material submittal not sample', function () {
    $filename = 'LSC-MAS-0605-01_B MAS of Cast-In-Situ Concrete for Hardscape areas from Ms Tanseeq Projects LLC,GCL.pdf';

    $result = DocumentFilenameParser::classifyForAutomation($filename, null);

    expect($result['document_category'])->toBe('Material Submittal');
});

test('contractor letter goes to incoming or outgoing letter from the page text', function () {
    $filename = 'P18S6G_N.PDF';
    $ocr = "Date: 08.09.2023\nRef.: PSE20231012/NSK/SO/L0089/23\n"
        ."Attention : Mr. George El Khoury - Sr. Project Manager\nDear Sir,\n"
        ."Subject : Changes in the play Equipment's, Fitness Equipment's, Landscape Furniture's\n"
        ."With reference to the aforementioned subject";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe('Incoming Or Outgoing Letter');
    expect($meta['reference_no'])->toBe('PSE20231012/NSK/SO/L0089/23');
    expect($meta['subject'])->toBe("Changes in the play Equipment's, Fitness Equipment's, Landscape Furniture's");
});

test('form title on the page wins over a conflicting filename code', function () {
    $filename = 'TVD-86774-WIM-PAR-MS-CVL-005-R01.pdf';
    $ocr = "MATERIAL SUBMITTALL\nSubmittal Nr: TVD-86774-WIM-PAR-MS-CVL-005-R01\nMaterial Description: Nivoplan plaster";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Material Submittal');
    expect($result['category_source'])->toBe('ocr');
});

test('material submittal form wins over a shop drawing filename code', function () {
    $filename = 'PBET-SPML-GCL-LSC-SD-970647 EXPANSION.pdf';
    $ocr = "MATERIAL SUBMITTAL\nSubmittal Nr: TVD-86774-WIM-PAR-MS-CVL-005-R01\nMaterial Description: Nivoplan plaster";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe('Material Submittal');
    expect($result['category_source'])->toBe('ocr');
    expect($meta['reference_no'])->toBe('TVD-86774-WIM-PAR-MS-CVL-005-R01');
    expect($meta['subject'])->toBe('Nivoplan plaster');
});

test('work inspection form title wins over st-for filename', function () {
    $filename = 'ST-LSC-0540-01_B ST for Cast-in-situ (Option- 2nos) for Hardscape works from Ms CCL.pdf';
    $ocr = "WORK INSPECTION REQUEST\nIR No.: 3501B-IR-L-1822\nRef.: SQM-LA-1187-2026-RPT-000033";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);

    expect($result['document_category'])->toBe('Work Inspection');
});

test('tanseeq st for filename stays shop drawing when the page is not a wir form', function () {
    $filename = 'ST-LSC-0540-01_B ST for Cast-in-situ (Option- 2nos) for Hardscape works from Ms CCL.pdf';

    $result = DocumentFilenameParser::classifyForAutomation($filename, null);

    expect($result['document_category'])->toBe('Shop Drawing');
});

test('ir form number is used as reference instead of the filename stem', function () {
    $filename = '3501B-IR-L-1822_R0_B_20260904.pdf';
    $ocr = "WORK INSPECTION REQUEST\nIR No.: 3501B-IR-L-1822\nDrawing Title: Softscape planting — Zone A\nDate: 04/09/2026";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe('Work Inspection');
    expect($result['reference_no'])->toBe('3501B-IR-L-1822');
    expect($meta['reference_no'])->toBe('3501B-IR-L-1822');
    expect($meta['subject'])->toBe('Softscape planting — Zone A');
});

test('work inspection subject comes from description of item area to be inspected', function () {
    $filename = '3501B-IR-L-1822_R0_B_20260904.pdf';
    $ocr = "WORK INSPECTION REQUEST\nIR No.: 3501B-IR-L-1822\n"
        ."Description of item / area to be inspected\n"
        ."Work inspection for Acrylic modified epoxy paint for Graphic paving (PT-03) works as per the attached highlighted drawings & photos in Area A\n"
        ."Location of Works: Zone 3\nDrawing Title: Softscape planting — Zone A";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('3501B-IR-L-1822');
    expect($meta['subject'])->toStartWith('Work inspection for Acrylic modified epoxy paint for Graphic paving (PT-03)');
    expect($meta['subject'])->toContain('Area A');
    expect($meta['subject'])->not->toContain('Location of Works');
    expect($meta['subject'])->not->toBe('Softscape planting — Zone A');
});

test('register-only filename has no subject when the file has not been read', function () {
    $meta = DocumentFilenameParser::extractReferenceAndSubject(null, '3501B-IR-L-1822_R0_B_20260904.pdf');

    expect($meta['reference_no'])->toBe('3501B-IR-L-1822');
    expect($meta['subject'])->toBe('—');
});

test('filename with reference and subject is split on the title wording', function () {
    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        null,
        'PJE20231001-AV-L0039-23 - Cost Variation.pdf'
    );

    expect($meta['reference_no'])->toBe('PJE20231001-AV-L0039-23');
    expect($meta['subject'])->toBe('Cost Variation');
});

test('material description from the file is used as subject', function () {
    $filename = 'LSC-MAS-0605-01_B.pdf';
    $ocr = "MATERIAL APPROVAL SUBMITTAL\nRef. No.: LSC-MAS-0605-01\nMaterial Description: Cast-in-situ concrete for hardscape areas";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('LSC-MAS-0605-01');
    expect($meta['subject'])->toBe('Cast-in-situ concrete for hardscape areas');
});

test('shop drawing sheet prefers title-block WIM over filename WIN OCR slip', function () {
    $filename = 'PSE1008-WIN-SD-CL-DI-08-03.pdf';
    $ocr = "DRAWING TITLE\nMACHINE ROOM SECTIONS & DETAILS 5/6\n"
        ."DRAWING NO\nPSE1008-WIM-SD-CL-DI-08\n"
        ."REV.\n03\n"
        ."RELATED DRAWINGS\nPEE1006-WIM-SD-CL-048\nRev 00\n";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('PSE1008-WIM-SD-CL-DI-08');
    expect(DocumentFilenameParser::referencesDifferOnlyByOcrConfusion(
        'PSE1008-WIN-SD-CL-DI-08',
        'PSE1008-WIM-SD-CL-DI-08'
    ))->toBeTrue();
    expect(DocumentFilenameParser::revisionFromTitleBlockField($ocr, 'PSE1008-WIM-SD-CL-DI-08'))->toBe('03');
    expect(DocumentFilenameParser::revisionNumber($ocr, $filename, $meta['reference_no']))->toBe('03');
    expect($meta['subject'])->toContain('MACHINE ROOM SECTIONS');
});

test('shop drawing ignores related-drawing Rev 00 and AI Rev filler', function () {
    $filename = 'PSE1008-WIN-SD-CL-DI-08-03.pdf';
    $ocrOnlyRelated = "SHOP DRAWING\nRELATED DRAWINGS\nPEE1006-WIM-SD-CL-048\nRev 00\n";
    $ocrAiFiller = "DRAWING NO\nPSE1008-WIN-SD-CL-DI-08\nRev: 00\n";

    expect(DocumentFilenameParser::revisionNumber($ocrOnlyRelated, $filename, 'PSE1008-WIN-SD-CL-DI-08'))->toBe('03');
    expect(DocumentFilenameParser::revisionNumber($ocrAiFiller, $filename, 'PSE1008-WIN-SD-CL-DI-08'))->toBe('03');
});

test('cvi form is confirmation of verbal instruction not engineers instruction', function () {
    $filename = 'PSE20241002-SOKOON-CVI-011 - Additional of Trees in K006 Podium Level.pdf';
    $ocr = "Confirmation of Verbal Instruction (CVI)\n"
        ."CVI No.: PSE20241002-SOKOON-CVI-011\n"
        ."Subject: Additional of Trees in K006 Podium Level\n"
        ."We acknowledge that the following verbal instruction(s) has/have been received:\n"
        ."39 ADDITIONAL TREES IN K006 FF\n";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe('Confirmation Of Verbal Instruction');
    expect($meta['reference_no'])->toBe('PSE20241002-SOKOON-CVI-011');
    expect($meta['subject'])->toBe('Additional of Trees in K006 Podium Level');
    expect(DocumentFilenameParser::looksLikeStampAnnotationSubject('39 ADDITIONAL TREES IN K006 FF'))->toBeTrue();
    expect(DocumentFilenameParser::isUnusableSubject('39 ADDITIONAL TREES IN K006 FF'))->toBeTrue();
});

test('material submittal subject is material name not contract title', function () {
    $filename = 'PSE20241019-PRS-MAT-HLS-0001- B (2).pdf';
    $ocr = "MATERIAL APPROVAL\nReference No.: PSE20241019-PRS-MAT-HLS-0001\n"
        ."Contract Title: MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE\n"
        ."Material: Steel Reinforcement\nManufacturer: Example Steel LLC";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('PSE20241019-PRS-MAT-HLS-0001');
    expect($meta['subject'])->toBe('Steel Reinforcement');
    expect(DocumentFilenameParser::looksLikeContractTitleSubject(
        'MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE'
    ))->toBeTrue();
    expect(DocumentFilenameParser::isUnusableSubject(
        'MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE'
    ))->toBeTrue();
});

test('material submittal form ignores contract title when material description exists', function () {
    $filename = 'JH-LSC-MAT-HLS-PSC-PAR-0200_01_B.pdf';
    $ocr = "MATERIAL SUBMITTAL\nRef. No: JH-LSC-MAT-HLS-PSC-PAR-0200\n"
        ."Contract Title: MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE\n"
        ."Description\nMaterial Submittal for Aluminium Fence Posts and Gate Hardware\n"
        ."Manufacturer / Supplier\nExample Fencing LLC";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('JH-LSC-MAT-HLS-PSC-PAR-0200');
    expect($meta['subject'])->toStartWith('Material Submittal for Aluminium Fence');
    expect($meta['subject'])->not->toContain('JOURI HILLS');
});

test('material submittal form keeps filename reference and uses material description as subject', function () {
    $filename = 'TVD-86774-WIM-PARPAR-MS-CVL-005-R01.pdf';
    $ocr = "MATERIAL SUBMITTALL\nSubmittal Nr: TVD-86774-WIM-PARPAR-MS-CVL-005-R01\n"
        ."Material Description\nNivoplan - Premixed Plaster For NH08 & NH09 Adult Pool and Kid's\n"
        ."Pool Plastering\nSpecification Clause Ref. SECTION 07 16 13\n"
        ."Drawing Ref. WME20261008-SD-SP-STR-0033\nManufacturer MAPEI CONSTRUCTION CHEMICALS LLC";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe('Material Submittal');
    expect($meta['reference_no'])->toBe('TVD-86774-WIM-PARPAR-MS-CVL-005-R01');
    expect($meta['subject'])->toBe("Nivoplan - Premixed Plaster For NH08 & NH09 Adult Pool and Kid's Pool Plastering");
});

test('material submittal filename reference stops at revision even when ocr is a form label', function () {
    $cases = [
        [
            'TVD-86774-WIM-PAR-MS-MEP-001-R00 Material Submittal for uPVC Pipes & Fitting AN.pdf',
            "MATERIAL SUBMITTAL\nSubmittal Nr: Date\nMaterial Description: uPVC Pipes & Fittings",
            'TVD-86774-WIM-PAR-MS-MEP-001-R00',
            'uPVC Pipes & Fittings',
        ],
        [
            'TVD-86774-WIM-PAR-MS-MEP-001-R00-Material Submittal for uPVC Pipes & Fitting.pdf',
            "MATERIAL SUBMITTAL\nMaterial Description: uPVC Pipes & Fittings",
            'TVD-86774-WIM-PAR-MS-MEP-001-R00',
            'uPVC Pipes & Fittings',
        ],
        [
            'TVD-86774-WIM-PAR-MS-MEP-003-R00-Armoured Cable AN.pdf',
            "MATERIAL SUBMITTAL\nMaterial Description: Material Submittal for Armoured Cable (Cu/XLPE/SWA/PVC) & Single Core cable (Cu/PVC)",
            'TVD-86774-WIM-PAR-MS-MEP-003-R00',
            'Material Submittal for Armoured Cable (Cu/XLPE/SWA/PVC) & Single Core cable (Cu/PVC)',
        ],
        [
            'TVD-86774-WIM-PAR-MS-MEP-005-R00-PVC Conduits AN.pdf',
            "MATERIAL SUBMITTAL\nSubmittal Nr: Re-Submittal\nMaterial Description: Material Submittal for PVC conduits & fittings",
            'TVD-86774-WIM-PAR-MS-MEP-005-R00',
            'Material Submittal for PVC conduits & fittings',
        ],
        [
            'TVD-86774-WIM-PAR-MS-MEP-006-R01-Cable Tray-Trunking & Accessories-AN.pdf',
            "MATERIAL SUBMITTAL\nMaterial Description: Material Submittal for Cable tray, Trunking & Accessories",
            'TVD-86774-WIM-PAR-MS-MEP-006-R01',
            'Material Submittal for Cable tray, Trunking & Accessories',
        ],
    ];

    foreach ($cases as [$filename, $ocr, $reference, $subject]) {
        $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);
        expect($meta['reference_no'])->toBe('—');
        expect($meta['subject'])->toBe($subject);
    }
});

test('subject ignores register dates and broken ocr then uses the filename title', function () {
    $cases = [
        [
            'TVD-86774-WIM-PAR-MS-CVL-005-R01-Nivoplan AN.pdf',
            "MATERIAL SUBMITTAL\nMaterial Description\nTVD-86774-WIM-PAR-MS-CVL-005\n24-Feb-26",
            '—',
            '—',
        ],
        [
            'TVD-86774-WIM-PAR-MS-CVL-009-R00 - Bitumen Coating AN HERE.pdf',
            "MATERIAL SUBMITTAL\nMaterial Description: TVD-86774-WIM-PAR-MS-CVL-009 24-Feb-26 86774",
            '—',
            '—',
        ],
        [
            'TVD-86774-WIM-PAR-MS-CVL-010-R00 - Polythene Sheet AN.pdf',
            "MATERIAL SUBMITTAL\nMaterial Description\nTVD-86774-WIM-PAR-MS-CVL-010\n24-Feb-26 86774\n"
            ."Polythene Sheet (1000 Gauge) NH08 & NH09 Adult Pool and Kid's Pool\n(Vapor Barrier)\n"
            ."Specification Clause Ref. SECTION 03 3000\nDrawing Ref. N/A\nManufacturer MAPLE LEAF PLASTIC INDUSTRY",
            '—',
            "Polythene Sheet (1000 Gauge) NH08 & NH09 Adult Pool and Kid's Pool (Vapor Barrier)",
        ],
        [
            'TVD-86774-WIM-PAR-SD-MEP-0001-R01 AN.(2).pdf',
            "SHOP DRAWING\nDrawing Title: water m t",
            '—',
            '—',
        ],
        [
            'TVD-86774-WIM-PAR-SD-MEP-0002-R03-AN.pdf',
            "SHOP DRAWING\nDrawing Title:\nDate: 02-Apr-26",
            '—',
            '—',
        ],
        [
            'TVD-86774-WIM-PAR-SD-0004-R01-POOL SHOWER & FOOT WASH ARCHITECTURAL DETAILS-AN.pdf',
            "SHOP DRAWING\nDrawing Title: POOL SHOWER & FOOT WASH ARCHITECTURAL DETAILS",
            '—',
            'POOL SHOWER & FOOT WASH ARCHITECTURAL DETAILS',
        ],
    ];

    foreach ($cases as [$filename, $ocr, $reference, $subject]) {
        $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);
        expect($meta['reference_no'])->toBe($reference);
        expect($meta['subject'])->toBe($subject);
    }
});

test('every document type takes subject from the form body field', function () {
    $cases = [
        [
            'TVD-86774-WIM-PAR-MS-CVL-010-R00.pdf',
            "MATERIAL SUBMITTAL\nMaterial Description\nPolythene Sheet (1000 Gauge) NH08 & NH09 Adult Pool and Kid's Pool (Vapor Barrier)\nSpecification Clause Ref. SECTION 03 3000",
            "Polythene Sheet (1000 Gauge) NH08 & NH09 Adult Pool and Kid's Pool (Vapor Barrier)",
        ],
        [
            'TVD-86774-WIM-PAR-SD-0004-R01.pdf',
            "SHOP DRAWING / SKETCH SUBMITTAL\nDrawing Title: POOL SHOWER & FOOT WASH ARCHITECTURAL DETAILS\nDrawing No: TVD-86774-WIM-PAR-SD-0004",
            'POOL SHOWER & FOOT WASH ARCHITECTURAL DETAILS',
        ],
        [
            '3501B-IR-L-1822_R0_B_20260904.pdf',
            "WORK INSPECTION REQUEST\nIR No.: 3501B-IR-L-1822\nDescription of Works: Softscape planting — Zone A\nDate: 04/09/2026",
            'Softscape planting — Zone A',
        ],
        [
            'TS-SPML-PBET-LSC-MS-0202-01_B.pdf',
            "METHOD STATEMENT\nMethod Statement Title: Cast-in-Situ Concrete Works at Hardscape areas\nRev: 01",
            'Cast-in-Situ Concrete Works at Hardscape areas',
        ],
        [
            'PSE2024-10111-PRS-PAR-MIR-HLS-01.pdf',
            "MATERIAL INSPECTION REQUEST\nMaterials for Inspection: uPVC pipes and fittings for pool water supply\nDate: 02-Apr-26",
            'uPVC pipes and fittings for pool water supply',
        ],
    ];

    foreach ($cases as [$filename, $ocr, $subject]) {
        $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);
        expect($meta['subject'])->toBe($subject);
    }
});

test('material description from the submittal form is used in full as the subject', function () {
    $filename = 'TVD-86774-WIM-PAR-MS-CVL-010-R00 - Polythene Sheet AN.pdf';
    $ocr = "MATERIAL SUBMITTAL\nB.O.Q. Item Ref.\nContract LOA Nr: 86774\n"
        ."Material Description\nPolythene Sheet (1000 Gauge) NH08 & NH09 Adult Pool and Kid's Pool (Vapor Barrier)\n"
        ."Specification Clause Ref. SECTION 03 3000\nDrawing Ref. N/A\n"
        ."Manufacturer MAPLE LEAF PLASTIC INDUSTRY\nLocal Supplier BISMARK TRADING CO LLC";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('—');
    expect($meta['subject'])->toBe("Polythene Sheet (1000 Gauge) NH08 & NH09 Adult Pool and Kid's Pool (Vapor Barrier)");
});

test('ir form ocr labels are not used as reference or subject', function () {
    $filename = '3501B-IR-L-2022_R0_B_20260907.pdf';
    $ocr = "WORK INSPECTION REQUEST\nIR No.: 3501B-IR-L-2022\nDescription of Works: Softscape planting inspection\n"
        ."Ref.: Contract Document Ref.\nSubject: Manufacturer / Supplier";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe('Work Inspection');
    expect($meta['reference_no'])->toBe('3501B-IR-L-2022');
    expect($meta['subject'])->toBe('Softscape planting inspection');
});

test('arada material submittal form is not prequalification and uses title subject', function () {
    $filename = 'JH-LSC-MAT-HLS-PSC-PAR-0134_01_B1.pdf';
    $ocr = "ARADA PARSONS PROSCAPE\nProject: Jouri Hills at Jumeirah Golf Estate\nMATERIAL SUBMITTAL\n"
        ."Contract: Landscape Works\nRef. No: Date: 14-March-2026 Rev: 01\n"
        ."JH-LSC-MAT-HLS-PSC-PAR-0134\n"
        ."Contract Ref: ARADA/JH/CONT/6883\nConsultant Parsons Overseas Limited\n"
        ."Contractor: Proscape LLC\nType of Submittal MAT Materials (Refer to attached Material Checklist Form)\n"
        ."Title / Subject\nMaterial Submittal for P02 - Pavcrete 700 Exposed Aggregate Topping Color: 605 Sabalight Grey (25mm Topping) "
        ."with 100 mm Thk Concrete (With 30/10 Concrete Mix) at Parks, Pools and Sikka Areas.\n"
        ."Section A - Submittal Details\nDWG Ref: 351704-PAR-P121-LA-LS-DR-210005\n"
        ."Prepared by: Mr. Prabhakar Misra\nDesignation: Project Manager";

    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe('Material Submittal');
    expect($result['category_source'])->toBe('ocr');
    expect($meta['reference_no'])->toBe('JH-LSC-MAT-HLS-PSC-PAR-0134');
    expect($meta['subject'])->toStartWith('Material Submittal for P02 - Pavcrete 700 Exposed Aggregate Topping');
    expect(DocumentFilenameParser::folderSubLabel('Prequalification', $filename, $ocr))->toBe('Material Submittal');
});

test('after the page is read the full filename is not used as the reference', function () {
    $filename = 'JH-LSC-MAT-HLS-PSC-PAR-0134_01_B1.pdf';
    $ocr = "MATERIAL SUBMITTAL\nType of Submittal MAT\nTitle / Subject\nPavcrete topping\nSection A - Submittal Details";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->not->toBe('JH-LSC-MAT-HLS-PSC-PAR-0134_01_B1');
    expect($meta['subject'])->toStartWith('Pavcrete topping');
});

test('tanseeq revision filenames keep the register and take the title as subject', function () {
    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        null,
        '3501B-MAR-L-026 R1_B_20260213 - PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120) (2).pdf'
    );

    expect($meta['reference_no'])->toBe('3501B-MAR-L-026');
    expect($meta['subject'])->toBe('PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120)');
});

test('title slash subject on the form is read even when ocr text is present', function () {
    $ocr = "MATERIAL SUBMITTAL\nTitle / Subject\nGraphic Paving in-situ concrete\nSection A - Submittal Details";
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, '3501B-MAR-L-026 R1_B_20260213.pdf');

    expect($meta['reference_no'])->toBe('—');
    expect($meta['subject'])->toBe('Graphic Paving in-situ concrete');
});

test('material submittal title subject pavcrete wording is the subject', function () {
    $filename = 'JH-LSC-MAT-HLS-PSC-PAR-0134_01_B1.pdf';
    $ocr = "MATERIAL SUBMITTAL\nRef. No: JH-LSC-MAT-HLS-PSC-PAR-0134\nType of Submittal MAT\n"
        ."Title / Subject\n"
        ."Material Submittal for P02 - Pavcrete 700 Exposed Aggregate Topping Color: 605 Sabalight Grey "
        ."(25mm Topping) with 100 mm Thk Concrete (With 30/10 Concrete Mix) at Parks, Pools and Sikka Areas.\n"
        ."Pavcrete Manufacturer/Supplier: M/s. Creative Concrete\n"
        ."Section A – Submittal Details\nDWG Ref: 351704-PAR";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('JH-LSC-MAT-HLS-PSC-PAR-0134');
    expect($meta['subject'])->toStartWith('Material Submittal for P02 - Pavcrete 700');
    expect($meta['subject'])->toContain('Sabalight Grey');
    expect($meta['subject'])->not->toContain('Section A');
});

test('title slash description is the subject for every document type', function () {
    $cases = [
        "MATERIAL INSPECTION REQUEST\nTitle / Description\nSoftscape soil mix Zone B\nPurpose & Location : Landscape",
        "WORK INSPECTION REQUEST\nTitle & Description\nAcrylic paint for Graphic paving (PT-03)\nPurpose & Location : Area A",
        "SHOP DRAWING SUBMITTAL\nTitle/Description : Hardscape paving layout sheet 3\nSpec. Sec. and Clause : 32 13 13",
        "METHOD STATEMENT\nTitle Description\nInstallation of STREETBOND SB120\nDiscipline : Landscape",
    ];

    foreach ($cases as $ocr) {
        $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, 'any-register-code.pdf');
        expect($meta['subject'])->not->toBe('—');
        expect($meta['subject'])->not->toContain('Purpose & Location');
        expect($meta['subject'])->not->toContain('Spec. Sec');
        expect($meta['subject'])->not->toContain('Discipline');
    }
});

test('title and description on the form is used as the subject', function () {
    $filename = '3501B-MAR-L-026 R1_B_20260213 - PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120) (2).pdf';
    $ocr = "MATERIAL APPROVAL REQUEST\nRef. No.: 3501B-MAR-L-026\n"
        ."Title & Description : PT-03 Graphic Paving, In-situ Concrete (STREETBOND SB120) ,\n"
        ."120mm thick, Color 1: SR Irish Cream, Color 2: SR Sun Baked Clay,\n"
        ."Color 3: Cobalt Blue, Color 4: Gun Metal\n"
        ."Specification Clause Ref. SECTION 32 13 13";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('3501B-MAR-L-026');
    expect($meta['subject'])->toBe(
        'PT-03 Graphic Paving, In-situ Concrete (STREETBOND SB120) , 120mm thick, Color 1: SR Irish Cream, Color 2: SR Sun Baked Clay, Color 3: Cobalt Blue, Color 4: Gun Metal'
    );
});

test('title and description is not replaced by the rest of the pdf', function () {
    $filename = '3501B-MAR-L-026 R1_B_20260213 - PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120) (2).pdf';
    $ocr = "TECHNICAL SUBMISSION\nProject No. 3501B Sub. Ref. MAR\n"
        ."Title & Description : Contract Doc. Ref. :\n"
        ."PT-03 Graphic Paving, In-situ Concrete (STREETBOND SB120) ,\n"
        ."120mm thick, Color 1: SR Irish Cream, Color 2: SR Sun Baked Clay,\n"
        ."Color 3: Cobalt Blue, Color 4: Gun Metal\n"
        ."Purpose & Location : Ground, First & Second Floor\n"
        ."Manufacturer/ Supplier : M/s. GAF / TANSEEQ PROJECTS L.L.C\n"
        ."MATERIAL SUBMITTAL Table of Contents 1. COMPANY PROFILE .......... 3 2. TRADE LICENSE\n"
        ."4 3. PROJECT REFERENCE LIST .......... 5 4. PROJECT SPECIFICATION";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('—');
    expect($meta['subject'])->toBe(
        'PT-03 Graphic Paving, In-situ Concrete (STREETBOND SB120) , 120mm thick, Color 1: SR Irish Cream, Color 2: SR Sun Baked Clay, Color 3: Cobalt Blue, Color 4: Gun Metal'
    );
    expect($meta['subject'])->not->toContain('Table of Contents');
    expect($meta['subject'])->not->toContain('COMPANY PROFILE');
});

test('arada mir filename keeps the register without revision tail', function () {
    $meta = DocumentFilenameParser::extractReferenceAndSubject(null, 'JH-LSC-MIR-SLS-PSC-PAR-0003_00_B.pdf');

    expect($meta['reference_no'])->toBe('JH-LSC-MIR-SLS-PSC-PAR-0003');
    expect($meta['subject'])->toBe('—');
});

test('mir title description geotextile wording is used as the subject', function () {
    $filename = 'JH-LSC-MIR-SLS-PSC-PAR-0003_00_B.pdf';
    $ocr = "MATERIAL INSPECTION REQUEST\nTitle & Description : Contract Doc. Ref. :\n"
        ."Purpose & Location : Tree pits\n"
        ."Material Inspection request Geotextile as per attached\nDelivery note\n"
        ."Manufacturer/ Supplier : M/s. Local\nYou are hereby Requested to Inspect";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['subject'])->toBe('Material Inspection request Geotextile as per attached Delivery note');
    expect($meta['subject'])->not->toBe('Tree pits');
});

test('arada mir material description field is used as the subject', function () {
    $filename = 'JH-LSC-MIR-SLS-PSC-PAR-0003_00_B.pdf';
    $ocr = "Rel.No: JH-LSC-MIR-SLS-PSC-PAR-0003\nSection A — Material Details\n"
        ."Material Description: Material Inspection request Geotextile as per attached\n"
        ."Delivery note\n"
        ."Matericl Submittal Ref: JH-LSC-MAT-SLS-PSC-PAR-0015_02_B Drawing Ref:\n"
        ."Material Approval Code: B - Approved as Noted";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('JH-LSC-MIR-SLS-PSC-PAR-0003');
    expect($meta['subject'])->toBe('Material Inspection request Geotextile as per attached Delivery note');
    expect($meta['subject'])->not->toContain('Submittal Ref');
});

test('mir description of material is used as the subject', function () {
    $filename = 'JH-LSC-MIR-SLS-PSC-PAR-0003_00_B.pdf';
    $ocr = "MATERIAL INSPECTION REQUEST\nMIR No.: JH-LSC-MIR-SLS-PSC-PAR-0003\n"
        ."Description of Material:\nSoftscape planting soil mix for Zone B\n"
        ."Material Quantity: 12 m3\nManufacturer: Local supplier";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('JH-LSC-MIR-SLS-PSC-PAR-0003');
    expect($meta['subject'])->toBe('Softscape planting soil mix for Zone B');
});

test('material inspection request subject comes from title and description', function () {
    $filename = '3501B-MIR-L-061_R0_B_20260819.pdf';
    $ocr = "MATERIAL INSPECTION REQUEST\nProject No. 3501B Sub. Ref. MIR Contractor Ref. 061\n"
        ."Title & Description : Contract Doc. Ref. :\n"
        ."Purpose & Location : Landscape areas\n"
        ."Spec. Sec. and Clause : Fluid applied resinous flooring 096700\n"
        ."Manufacturer/ Supplier : M/s. TANSEEQ PROJECTS L.L.C\n"
        ."Material Inspection for (PT-03) Graphic Paving, In-situ Concrete (STREETBOND SB120)\n"
        ."Color 1: SR Irish Cream, Color 2: SR Sun Baked Clay, Color 3: Cobalt Blue, Color 4: Gun Metal, Color 5: Avocado (Green)\n"
        ."You are hereby Requested to Inspect Material as Listed below:\n"
        ."Inspection Date: 01-Aug-2026";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('—');
    expect($meta['subject'])->toStartWith('Material Inspection for (PT-03) Graphic Paving');
    expect($meta['subject'])->toContain('Avocado (Green)');
    expect($meta['subject'])->not->toContain('Landscape areas');
    expect($meta['subject'])->not->toContain('You are hereby');
});

test('table of contents pages are not used as the subject', function () {
    $filename = '3501B-MAR-L-026 R1_B_20260213 - PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120) (2).pdf';
    $ocr = "Manufacturer Supplier STREETBOND SB120 GAF TANSEEQ PROJECTS L.L.C MATERIAL SUBMITTAL "
        ."Table of Contents 1. COMPANY PROFILE .......... 3 2. TRADE LICENSE .......... 4 "
        ."3. PROJECT REFERENCE LIST .......... 5";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['subject'])->toBe('PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120)');
    expect($meta['subject'])->not->toContain('Table of Contents');
});

test('code-only TVD filenames keep the register when OCR has material description', function () {
    $ocr = "MATERIAL SUBMITTAL\nSubmittal Nr: Date\n"
        ."Material Description: Black Washed Sand\n"
        ."Specification Clause Ref. SECTION 03 3000";

    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        $ocr,
        'TVD-8674-WIM-PAR-MS-CVL-004-R00.pdf'
    );

    expect($meta['reference_no'])->toBe('—');
    expect($meta['subject'])->toBe('Black Washed Sand');
});

test('code-only TVD with junk material description keeps the register and blank subject', function () {
    $ocr = "MATERIAL SUBMITTAL\nSubmittal Nr: TVD-8674-WIM-PAR-MS-CVL-002\n"
        ."Material Description\nTVD-8674-WIM-PAR-MS-CVL-002\n24-Feb-26";

    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        $ocr,
        'TVD-8674-WIM-PAR-MS-CVL-002-R00.pdf'
    );

    expect($meta['reference_no'])->toBe('TVD-8674-WIM-PAR-MS-CVL-002');
    expect($meta['subject'])->toBe('—');
});

test('internal memo filename supplies project reference and title', function () {
    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        null,
        'PSE20241028 - Eden Hills - Internal Memo.pdf'
    );

    expect($meta['reference_no'])->toBe('PSE20241028');
    expect($meta['subject'])->toBe('Eden Hills');
});

test('material submittal subject stops before location where item will be used', function () {
    $ocr = "MATERIAL SUBMITTAL\nTitle / Subject\n"
        ."Material Submittal for DECODER CABLE Location Where Item will be used For Irrigation Works\n"
        ."Manufacturer / Supplier: AWG";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, 'AWG CABLE SUBMITTAL.pdf');

    expect($meta['subject'])->toBe('Material Submittal for DECODER CABLE');
    expect($meta['subject'])->not->toContain('Location Where Item');
    expect($meta['subject'])->not->toContain('Irrigation Works');
});

test('inspection request description of works is the subject', function () {
    $filename = 'PSE2023-1017-PRS-IR-SLS-00001.pdf';
    $ocr = "INSPECTION REQUEST\nDubai Creek Harbour Development\n"
        ."IR Ref No. PSE2023-1017-PRS-IR-SLS-00001 Rev. 00 Issue Date: 18.03.2024\n"
        ."Client: EMAAR Contractor: Proscape LLC\n"
        ."Description of Works to be inspected and /or tested:\n"
        ."Inspection request for Excavation of Palm tree pits - 08 Nos. as shown in the attached drawing and site pictures.\n"
        ."Location Creek Beach New Beach\n"
        ."Drawing Ref No PSE20231017-DB-PL-PLT-05\n"
        ."Date of Inspection: 19.03.2024 Time of Inspection: 10.00 am\n"
        ."Discipline: Others";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('PSE2023-1017-PRS-IR-SLS-00001');
    expect($meta['subject'])->toBe(
        'Inspection request for Excavation of Palm tree pits - 08 Nos. as shown in the attached drawing and site pictures.'
    );
    expect($meta['subject'])->not->toContain('Location');
    expect($meta['subject'])->not->toContain('Drawing Ref');
});

test('inspection request subject is recovered from the inspection request for phrase alone', function () {
    $ocr = "INSPECTION REQUEST\nIR Ref No. PSE2023-1017-PRS-IR-SLS-00001\n"
        ."Inspection request for Excavation of Palm tree pits - 08 Nos. as shown in the attached drawing and site pictures. "
        ."Location Creek Beach New Beach Drawing Ref No PSE20231017-DB-PL-PLT-05";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, 'PSE2023-1017-PRS-IR-SLS-00001.pdf');

    expect($meta['subject'])->toBe(
        'Inspection request for Excavation of Palm tree pits - 08 Nos. as shown in the attached drawing and site pictures.'
    );
});

test('time of inspection ocr garble is not used as the subject', function () {
    $ocr = "INSPECTION REQUEST\nIR Ref No. PSE2023-1017-PRS-IR-SLS-00001\n"
        ."|nmeot inspection: 10.00 am i a\n"
        ."Time of Inspection: 10.00 am\n"
        ."Discipline: Others";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, 'PSE2023-1017-PRS-IR-SLS-00001.pdf');

    expect($meta['subject'])->toBe('—');
    expect(DocumentFilenameParser::shouldAttemptBrowserSubjectOcr($ocr, '—', 'PSE2023-1017-PRS-IR-SLS-00001.pdf'))->toBeTrue();
});

test('mir materials for inspection cell is the subject not the confirmation paragraph', function () {
    $filename = 'PSE2024-1011-PRS-PAR-MIR-HLS-00074 R.01 (B)_Approved as noted.pdf';
    $ocr = "Inspection Details\n"
        ."MIR No. PSE2024-1011-PRS-PAR-MIR-HLS-00074 Date 10-Dec-2024 Rev No. 01\n"
        ."Materials for Inspection Picnic table Round Materials Approval Submittal Ref PSE20241011-PRS-HLS-MAR-00026\n"
        ."Location for Inspection Plot 16 Discipline Hard Landscape\n"
        ."Description of Materials for Inspection Photo (If Applicable - Sample Item)\n"
        ."Picnic table Round\n"
        ."We confirm that the materials for inspection have been previously approved and meet design/specification requirements\n"
        ."Supplier / Manufacturer Tanseeq Test Report / Certificates Yes";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['subject'])->toBe('Picnic table Round');
    expect($meta['subject'])->not->toContain('We confirm');
    expect($meta['subject'])->not->toContain('Photo');
    expect($meta['subject'])->not->toContain('Test Report');
});

test('material title is the subject and checklist rows are ignored', function () {
    $filename = 'ISOLATOR SUBMITTAL.pdf';
    $ocr = "MATERIAL SUBMITTAL (MAR)\n"
        ."Project Name : LOC Project\n"
        ."MSU No. : LOC-PSC-MAR-WFT-GEN-GRF-00004 Rev: 00 Date: 19-MAY-2025\n"
        ."Material Title : Material Submittal for Isolator for Swimming Pool and Water Features\n"
        ."Manufacturer / Supplier : ABB/Power Energy Switch Gear Trading LLC\n"
        ."Catalogue Ref : NA\n"
        ."Material Detailed Description : Isolator\n"
        ."Location : Swimming Pool and Water Features\n"
        ."Description: Material Submittal for PVC Conduits & Accessories Ref No : Yes No N/A Remark 1";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['subject'])->toBe('Material Submittal for Isolator for Swimming Pool and Water Features');
    expect($meta['subject'])->not->toContain('PVC');
    expect($meta['subject'])->not->toContain('Yes No');
});

test('wrapped mir number uses the full filename register and not the submittal ref', function () {
    $filename = 'PSE2024-1011-PRS-PAR-MIR-HLS-00042 R.00 (B)_Approved as noted.pdf';
    $ocr = "Inspection Details\n"
        ."MIR No. PSE2024-1011-PRS-\n"
        ."PAR-MIR-HLS-00042 Date 09-Oct-2024 Rev No. 00\n"
        ."Materials for Inspection Fila PW-10 Materials Approval Submittal Ref PSE20241011-PRS-HLS-MAR-00039\n"
        ."Location for Inspection Plot 88/16 Discipline Hard Landscape\n"
        ."Description of Materials for Inspection\n"
        ."Fila Sealer PW-10\n";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['reference_no'])->toBe('PSE2024-1011-PRS-PAR-MIR-HLS-00042');
    expect($meta['subject'])->toBe('Fila PW-10');
    expect($meta['subject'])->not->toContain('Submittal');
    expect($meta['subject'])->not->toContain('HLS-MAR');
    expect(DocumentFilenameParser::referenceExtends('PAR-MIR-HLS-00042', $meta['reference_no']))->toBeTrue();
});

test('subject stops before the document type label on the next line', function () {
    $filename = 'DXB2-PSP-LS-MAR-00025-00_B&W_B.pdf';
    $ocr = "To: GHD\n"
        ."Ref. No.: DXB2-PSP-LS-MAR-00025 Date 08-Feb-23 Rev. 00\n"
        ."Subject: Material Submittal for PC BUBBLER 1400 SERIES\n"
        ."Document Type: Material Technical Submittal\n"
        ."Discipline: Landscape\n"
        ."Description: Material Submittal for PC BUBBLER 1400 SERIES\n"
        ."Area of Use: Project Wide Area\n";

    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($meta['subject'])->toBe('Material Submittal for PC BUBBLER 1400 SERIES');
    expect($meta['subject'])->not->toContain('Document Type');
    expect(DocumentFilenameParser::stripTrailingFormLabels(
        'Material Submittal for PC BUBBLER 1400 SERIES Document Type:'
    ))->toBe('Material Submittal for PC BUBBLER 1400 SERIES');
});

test('site filename revisions are shown on the reference', function () {
    $cases = [
        ['DXB2-PSP-LS-MAR-00025-00_B&W_B.pdf', null, 'DXB2-PSP-LS-MAR-00025'],
        ['PSE2024-1011-PRS-PAR-MIR-HLS-00018 R.00 (B)_Approved as noted.pdf', null, 'PSE2024-1011-PRS-PAR-MIR-HLS-00018'],
        ['PSE2024-1011-PRS-PAR-MIR-HLS-00006 R.00 (B)_Approved as noted.pdf', null, 'PSE2024-1011-PRS-PAR-MIR-HLS-00006'],
        ['JH-INF-WIR-GAS-PSC-PAR-6594_00-A.pdf', null, 'JH-INF-WIR-GAS-PSC-PAR-6594'],
        ['JH-INF-WIR-IRR-PSC-PAR-0618_02-A.pdf', "Ref. No: JH-INF-WIR-IRR-PSC-PAR-0618\nRev: 02\n", 'JH-INF-WIR-IRR-PSC-PAR-0618'],
        ['PSE2024-1011-PRS-PAR-DT-PQ-00001 R.00 - Pre-Qualification for Axendo.pdf', null, 'PSE2024-1011-PRS-PAR-DT-PQ-00001'],
    ];

    $revisions = ['00', '00', '00', '00', '02', '00'];
    foreach ($cases as $index => [$file, $ocr, $expected]) {
        $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $file);
        expect($meta['reference_no'])->toBe($expected);
        expect(DocumentFilenameParser::revisionNumber($ocr, $file, $expected))->toBe($revisions[$index]);
    }

    $full = DocumentFilenameParser::extractReferenceAndSubject(
        null,
        'PSE2024-1011-PRS-PAR-MIR-HLS-00006 R.00 (B)_Approved as noted.pdf'
    );
    expect(DocumentFilenameParser::referenceExtends('PSE2024-1011-PRS', $full['reference_no']))->toBeTrue();
});

test('a dropped middle segment still keeps the filename revision', function () {
    $file = 'JH-INF-WIR-IRR-PSC-PAR-3104_01-A.pdf';
    $meta = DocumentFilenameParser::extractReferenceAndSubject(null, $file);

    expect($meta['reference_no'])->toBe('JH-INF-WIR-IRR-PSC-PAR-3104');
    expect(DocumentFilenameParser::revisionNumber(null, $file, $meta['reference_no']))->toBe('01');
    expect(DocumentFilenameParser::referenceExtends(
        'JH-INF-WIR-PSC-PAR-3104',
        $meta['reference_no']
    ))->toBeTrue();
});

test('reference includes the revision from the rev box', function () {
    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        "To: GHD\nRef. No.: DXB2-PSP-LS-MAR-00025\nDate: 08-Feb-23\nRev: 00\n"
        ."Subject: Material Submittal for PC BUBBLER 1400 SERIES\n",
        'DXB2-PSP-LS-MAR-00025-00_B&W_B.pdf'
    );

    expect($meta['reference_no'])->toBe('DXB2-PSP-LS-MAR-00025');
    expect(DocumentFilenameParser::revisionNumber(
        "Ref. No.: DXB2-PSP-LS-MAR-00025\nRev: 00\n",
        'DXB2-PSP-LS-MAR-00025-00_B&W_B.pdf',
        'DXB2-PSP-LS-MAR-00025'
    ))->toBe('00');

    $ocr = "WORK INSPECTION REQUEST (WIR)\nRef. No: JH-INF-WIR-GAS-PSC-PAR-6594\nDate: 15-07-2026\nRev: 02\n";
    $revised = DocumentFilenameParser::extractReferenceAndSubject($ocr, 'JH-INF-WIR-GAS-PSC-PAR-6594.pdf');

    expect($revised['reference_no'])->toBe('JH-INF-WIR-GAS-PSC-PAR-6594');
    expect(DocumentFilenameParser::revisionNumber($ocr, 'JH-INF-WIR-GAS-PSC-PAR-6594.pdf', $revised['reference_no']))->toBe('02');
});

test('filename approval status is never used as the subject', function () {
    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        null,
        'PSE2023-1017-PRS-IR-SLS-00001 R.00 (B)_Approved as noted.pdf'
    );

    expect($meta['reference_no'])->toBe('PSE2023-1017-PRS-IR-SLS-00001');
    expect($meta['subject'])->toBe('—');
    expect($meta['subject'])->not->toContain('Approved as noted');
});

test('first page decides folder reference and subject without the filename', function (string $filename, string $ocr, string $reference, string $folder, string $subject) {
    $result = DocumentFilenameParser::classifyForAutomation($filename, $ocr);
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $filename);

    expect($result['document_category'])->toBe($folder);
    expect($meta['reference_no'])->toBe($reference);
    expect($meta['subject'])->toBe($subject);
})->with([
    [
        '1TB02012-012C20-AMA-EMI-CM-0001_Employerss Instruction_Rate of Progress-Proscape.pdf',
        "EMPLOYER'S INSTRUCTION\nRef. No.: AMA02012-EMPI-000045\nSubject: Employer's Instruction for Hardscape Package - Rate of Progress – Clause 8.6",
        'AMA02012-EMPI-000045',
        'Engineers Instruction',
        "Employer's Instruction for Hardscape Package - Rate of Progress – Clause 8.6",
    ],
    [
        '1TB02012-012C20-AMA-EMI-CM-0002 - EI Subject Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas.pdf',
        "WORK INSPECTION REQUEST\nRef. No.: AMA02012-EMPI-000086\nSubject: Subject Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas",
        'AMA02012-EMPI-000086',
        'Work Inspection',
        'Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas',
    ],
    [
        '1TB02012-012C20-PIC-LTR-0122 - Response to Notice of Delay – Delay in Submission of Project Handover (Closeout) Documentation.pdf',
        "INTERNAL MEMO\nSubject: 012C20_PIC_Sub-Clause 1.3 [Communications] - Notice of Delay – Delay in Submission of Project Handover (Closeout) Documentation",
        '—',
        'Internal Memo',
        'Notice of Delay – Delay in Submission of Project Handover (Closeout) Documentation',
    ],
    [
        '1TB02012-012C20-PIC-LTR-0123 - Extension of Time Claim EOT-03 Rev-02 (Contractors EOT-07 Rev-01) - Reply.pdf',
        "INTERNAL MEMO\nSubject: Extension of Time Claim EOT-03 Rev-02 (Contractor's EOT-07 Rev-01) - Reply",
        '—',
        'Internal Memo',
        "Extension of Time Claim EOT-03 Rev-02 (Contractor's EOT-07 Rev-01) - Reply",
    ],
    [
        '1TB02012-012C20-PIC-00-ZZ-ABD-LS-31076[AA](A).pdf',
        "SHOP DRAWING\nDrawing Title: Assembly Point Sign Details Drawing.",
        '—',
        'Shop Drawing',
        'Assembly Point Sign Details Drawing.',
    ],
    [
        '1TB02012-012C20-PIC-06-ZZ-SDW-LS-11077[CO] (B).pdf',
        "WORK INSPECTION REQUEST\nSubject: Inspection request for Excavation of Palm tree pits - 08 Nos. as shown in the attached drawing and site pictures.",
        '—',
        'Work Inspection',
        'Inspection request for Excavation of Palm tree pits - 08 Nos. as shown in the attached drawing and site pictures.',
    ],
]);

test('employer instruction keeps the reference number and not the mail number', function () {
    $filename = '1TB02012-012C20-AMA-EMI-CM-0002 - EI Subject Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas.pdf';
    $stacked = <<<'TXT'
MAIL TYPE
Employers Instruction
MAIL NUMBER
AMA02012-EMPI-000086
REFERENCE NUMBER
AMA02012-WTRAN-180892
Employer's Instruction_EI No. 002_012C20_PIC_Hardscape Package - Subject Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas
Please arrange the work inspection for the layer works.
TXT;
    $stackedMeta = DocumentFilenameParser::extractReferenceAndSubject($stacked, $filename);
    $stackedFolder = DocumentFilenameParser::classifyForAutomation($filename, $stacked);
    expect($stackedMeta['reference_no'])->toBe('AMA02012-WTRAN-180892');
    expect($stackedFolder['document_category'])->toBe('Engineers Instruction');

    $row = "MAIL TYPE MAIL NUMBER REFERENCE NUMBER\nEmployers Instruction AMA02012-EMPI-000086 AMA02012-WTRAN-180892\nEmployer's Instruction_EI No. 002_012C20_PIC_Hardscape Package";
    $rowMeta = DocumentFilenameParser::extractReferenceAndSubject($row, $filename);
    $rowFolder = DocumentFilenameParser::classifyForAutomation($filename, $row);
    expect($rowMeta['reference_no'])->toBe('AMA02012-WTRAN-180892');
    expect($rowFolder['document_category'])->toBe('Engineers Instruction');

    $above = "Employers Instruction AMA02012-EMPI-000086 AMA02012-WTRAN-180892\nMAIL TYPE MAIL NUMBER REFERENCE NUMBER\nEmployer's Instruction_EI No. 002";
    $aboveMeta = DocumentFilenameParser::extractReferenceAndSubject($above, $filename);
    expect($aboveMeta['reference_no'])->toBe('AMA02012-WTRAN-180892');

    $curly = "MAIL TYPE\nEmployer\u{2019}s Instruction\nREFERENCE NUMBER\nAMA02012-WTRAN-180892";
    expect(DocumentFilenameParser::classifyForAutomation($filename, $curly)['document_category'])->toBe('Engineers Instruction');
    expect(DocumentFilenameParser::extractReferenceAndSubject($curly, $filename)['reference_no'])->toBe('AMA02012-WTRAN-180892');

    expect(DocumentFilenameParser::shouldAttemptBrowserSubjectOcr(
        "WORK INSPECTION REQUEST\nRef. No.: AMA02012-EMPI-000086\nSubject: Instruction to Commence Layer Works",
        'Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas',
        $filename,
        'AMA02012-EMPI-000086'
    ))->toBeTrue();
});

test('omm and prequalification keep the document number and the cover title', function () {
    $omm = "OPERATION AND MAINTENANCE MANUAL\nDocument No. 1TB02012-012C20-PIC-OMM-LS-0006\n012C20_PIC_Operation and Maintenance Manual for Metal Works\n";
    $ommMeta = DocumentFilenameParser::extractReferenceAndSubject(
        $omm,
        '1TB02012-012C20-PIC-OMM-LS-0006[C0] (A) - OMM for Metal Works.pdf'
    );
    expect($ommMeta['reference_no'])->toBe('1TB02012-012C20-PIC-OMM-LS-0006');
    expect($ommMeta['subject'])->toBe('Operation and Maintenance Manual for Metal Works');

    $prq = "PREQUALIFICATION\nDocument No: 1TB02012-012C20-PIC-PRQ-LS-0004\n012C20_PIC_PRQ_HARDSCAPE\nPrequalification for Hardscape Works\n";
    $prqMeta = DocumentFilenameParser::extractReferenceAndSubject(
        $prq,
        '1TB02012-012C20-PIC-PRQ-LS-0004[C0] (B).pdf'
    );
    expect($prqMeta['reference_no'])->toBe('1TB02012-012C20-PIC-PRQ-LS-0004');
    expect($prqMeta['subject'])->toBe('Prequalification for Hardscape Works');
});

test('aconex reference number is not the website address or the attachment file name', function () {
    $page = <<<'TXT'
ksa1.aconex.com/hub/index.html
MAIL TYPE MAIL NUMBER REFERENCE NUMBER
Transmittal AMA02012-EMPI-000010 AMA02012-WTRAN-207159
FILE ATTACHMENTS
1TB02012-012C20-PIC-PRQ-LS-0005[C1] (B).pdf
TXT;
    $meta = DocumentFilenameParser::extractReferenceAndSubject(
        $page,
        '1TB02012-012C20-PIC-PRQ-LS-0005[C1] (B).pdf'
    );
    expect($meta['reference_no'])->toBe('AMA02012-WTRAN-207159');

    $withDocumentNo = <<<'TXT'
MAIL TYPE
Workflow Transmittal
MAIL NUMBER
AMA02012-WTRAN-043238
REFERENCE NUMBER
AMA02012-WTRAN-043238
Final (WF-014175) Hardscape Work Package - Decking Work Subcontractor's Prequalification - M/s. Timber Decking LLC
DOCUMENT ATTACHMENTS
File Document No Revision Title Status
1TB02012-012C20-PIC-
PRQ-AR-0002
C0
Hardscape Work Package - Decking Work Subcontractor's Prequalification - M/s. Timber Decking LLC
TXT;
    $docNo = DocumentFilenameParser::extractReferenceAndSubject(
        $withDocumentNo,
        '1TB02012-012C20-PIC-PRQ-AR-0002[C0] (B).pdf'
    );
    expect($docNo['reference_no'])->toBe('1TB02012-012C20-PIC-PRQ-AR-0002');

    $split = "Document No.\n1TB02012-012C20-PIC-PRQ\nLS-0004\nksa1.aconex.com/hub/index.html";
    $splitMeta = DocumentFilenameParser::extractReferenceAndSubject(
        $split,
        '1TB02012-012C20-PIC-PRQ-LS-0004[C0] (B).pdf'
    );
    expect($splitMeta['reference_no'])->toBe('1TB02012-012C20-PIC-PRQ-LS-0004');
    expect($splitMeta['reference_no'])->not->toBe('ksa1.aconex.com/hub/index.html');
});

test('a monthly progress report keeps the attachment revision and is not a transmittal', function () {
    $page = <<<'TXT'
MAIL TYPE
Workflow Transmittal
MAIL NUMBER
AMA02012-WTRAN-030162
REFERENCE NUMBER
AMA02012-WTRAN-030162
Final (WF-030162) 012C20_PIC_AMA_Monthly Report Submittals_Hardscape Work Package (PIC)_Contractor Monthly
DOCUMENT ATTACHMENTS
File Document No Revision Title Status
1TB02012-012C20-PIC-RPT-PM-0005[C2] (A).pdf
1TB02012-012C20-PIC-RPT-PM-0005 C1 Hardscape Work Package - Contractor Monthly Progress Report for May 2024 Accepted
Rev: 02
TXT;
    $file = '1TB02012-012C20-PIC-RPT-PM-0005[C1] (A) - Monthly Progress Report of May 2024.pdf';
    $meta = DocumentFilenameParser::extractReferenceAndSubject($page, $file);
    $folder = DocumentFilenameParser::classifyForAutomation($file, $page);

    expect($meta['reference_no'])->toBe('1TB02012-012C20-PIC-RPT-PM-0005');
    expect(DocumentFilenameParser::revisionNumber($page, $file, $meta['reference_no']))->toBe('C1');
    expect($folder['document_category'])->toBe('Monthly Report');

    $stacked = <<<'TXT'
MAIL TYPE Workflow Transmittal
DOCUMENT ATTACHMENTS
Document No
1TB02012-012C20-PIC-RPT-PM-0001
Revision
C2
Title
Hardscape Work Package - Contractor Monthly Progress Report for April 2024
TXT;
    $stackedFile = '1TB02012-012C20-PIC-RPT-PM-0001[C2] (B) - Monthly Progress Report of April 2024.pdf';
    $stackedMeta = DocumentFilenameParser::extractReferenceAndSubject($stacked, $stackedFile);

    expect($stackedMeta['reference_no'])->toBe('1TB02012-012C20-PIC-RPT-PM-0001');
    expect(DocumentFilenameParser::revisionNumber($stacked, $stackedFile, $stackedMeta['reference_no']))->toBe('C2');
    expect(DocumentFilenameParser::classifyForAutomation($stackedFile, $stacked)['document_category'])->toBe('Monthly Report');
});

test('a correspondence letter stays a letter when the subject mentions materials or the signatory is an engineer', function () {
    $materials = <<<'TXT'
DATE 08 May 2025
REFERENCE
UNEC/33408341/PROSCAPE/2025/0072
FROM M/S. UNITED ENGINEERING CONSTRUCTION CO (L.L.C.) UNEC
TO M/S PROSCAPE LLC
ATTENTION Mr. Mohamed Nasar Ahmed
SUBJECT Material submittals for DEWA WD Approval
Dear Sir,
With reference to the subject mentioned above, please find attached the ERC letter regarding the material submittals for DEWA WD Approval.
Regards,
Eng. Hussam Alfhili
TXT;
    $materialsFile = 'PROSCAPE-0072 - Material submittals for DEWA WD Approval.pdf';
    expect(DocumentFilenameParser::classifyForAutomation($materialsFile, $materials)['document_category'])
        ->toBe('Incoming Or Outgoing Letter');

    $reply = <<<'TXT'
DATE 03 JUNE 2025
REFERENCE UNEC/33408341/PROSCAPE/2025/0095
FROM M/S. UNITED ENGINEERING CONSTRUCTION CO (L.L.C.) UNEC
TO M/S PROSCAPE LLC
SUBJECT RE: Assignment of Project Proceeds- Frond K
Dear Sir,
With reference to the above-mentioned Subject and your letter regarding the Assignment of Project Proceeds.
Regards,
Eng. Hussam Alfhili Project Director
TXT;
    $replyFile = 'PROSCAPE-0095-RE- Assignment of Project Proceeds- Frond K.pdf';
    expect(DocumentFilenameParser::classifyForAutomation($replyFile, $reply)['document_category'])
        ->toBe('Incoming Or Outgoing Letter');

    $savedAsSubmittal = "DOCUMENT FORM PAGE 1\nMATERIAL SUBMITTAL\nRef. No: UNEC/33408341/PROSCAPE/2025/0072\nTitle / Subject\nMaterial submittals for DEWA WD Approval\nMaterial Description:\nMaterial submittals for DEWA WD Approval";
    expect(DocumentFilenameParser::classifyForAutomation('', $savedAsSubmittal)['document_category'])
        ->toBe('Incoming Or Outgoing Letter');

    $savedAsInstruction = "MAIL TYPE\nEmployers Instruction\nEmployer's Instruction\nREFERENCE NUMBER\nUNEC/33408341/PROSCAPE/2025/0095\nRE: Assignment of Project Proceeds- Frond K";
    expect(DocumentFilenameParser::classifyForAutomation('', $savedAsInstruction)['document_category'])
        ->toBe('Incoming Or Outgoing Letter');
});

test('a monthly progress report stays out of the boq folder when the letter lists a boq', function () {
    $page = <<<'TXT'
Ref: P158.01_MPR_BB_Report-0011
Subject: Monthly Progress Report No.0011 – June 2025
We are sending herewith under separate cover the drawings / documents / samples listed below:
ITEM DWGS. SPECS
1 BOQ Bill of Quantities for the backbone roads
TXT;
    $file = 'P158.01_MPR_BB_Report-0011-R2.pdf';

    expect(DocumentFilenameParser::classifyForAutomation($file, $page)['document_category'])->toBe('Monthly Report');
    expect(DocumentFilenameParser::revisionNumber($page, $file, 'P158.01_MPR_BB_Report-0011'))->toBe('02');
});

test('filename R1 is the revision when the saved reference is a different code', function () {
    expect(DocumentFilenameParser::revisionNumber(
        "MATERIAL INSPECTION REQUEST\nDescription of Works to be inspected and /or tested\n",
        'UNEC-PJA-MIR-FRN-INF-0001-R1-B.pdf',
        'UNEC-PJA-MAT-INF-FRN-INF-001'
    ))->toBe('01');

    expect(DocumentFilenameParser::revisionNumber(
        "Inspection request for preparation of the top existing surface\n",
        'P158.01_CIR_ST_CIV-0008-R1-B.pdf',
        'SPM/AIR/006/00'
    ))->toBe('01');
});

test('method statement filenames keep the register subject and folder', function () {
    $bamboo = 'CMO-PSP-DS21-MET-000005_00_C-Method Statement for Landscape Bamboo Decking Works.pdf';
    $bambooMeta = DocumentFilenameParser::extractReferenceAndSubject(
        "METHOD STATEMENT\nSoft Copy Signature Signature and\n",
        $bamboo
    );
    expect($bambooMeta['reference_no'])->toBe('CMO-PSP-DS21-MET-000005');
    expect($bambooMeta['subject'])->toBe('Method Statement for Landscape Bamboo Decking Works');
    expect(DocumentFilenameParser::revisionNumber("METHOD STATEMENT\n", $bamboo, $bambooMeta['reference_no']))->toBe('00');
    expect(DocumentFilenameParser::classifyForAutomation($bamboo, "METHOD STATEMENT\nSoft Copy Signature")['document_category'])
        ->toBe('Method Statement');

    $hardscape = 'C1-C2-CSC-EXLN-MST-001-R01 A_Method statement of hard Landscape works-.pdf';
    $hardscapeMeta = DocumentFilenameParser::extractReferenceAndSubject(
        "Copies No. 01 Method Statement for Hard Landscape Works Soft Copy Signature Signature and",
        $hardscape
    );
    expect($hardscapeMeta['reference_no'])->toBe('C1-C2-CSC-EXLN-MST-001');
    expect($hardscapeMeta['subject'])->toBe('Method statement of hard Landscape works');
    expect($hardscapeMeta['subject'])->not->toContain('Soft Copy');
    expect(DocumentFilenameParser::revisionNumber('', $hardscape, $hardscapeMeta['reference_no']))->toBe('01');

    $night = '1150MAS-P4-LSC-MST-GEN-PSC-PAR-0002_01 - MST for Night Work Plan-B.pdf';
    $nightOcr = "ENGINEER'S INSTRUCTION\nNight work approval note\n";
    $nightMeta = DocumentFilenameParser::extractReferenceAndSubject($nightOcr, $night);
    expect($nightMeta['reference_no'])->toBe('1150MAS-P4-LSC-MST-GEN-PSC-PAR-0002');
    expect($nightMeta['subject'])->toBe('MST for Night Work Plan');
    expect(DocumentFilenameParser::classifyForAutomation($night, $nightOcr)['document_category'])
        ->toBe('Method Statement');
    expect(DocumentFilenameParser::revisionNumber($nightOcr, $night, $nightMeta['reference_no']))->toBe('01');
});

test('a material submittal keeps the register and title when the page leaves them blank', function () {
    $file = 'CMO-PSP-DS21-MAT-000041_04_B - Wooden Decking Paving - Copy.pdf';
    $ocr = "MATERIAL SUBMITTAL\nType of Submittal MAT\n";
    $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $file);

    expect($meta['reference_no'])->toBe('CMO-PSP-DS21-MAT-000041');
    expect($meta['subject'])->toBe('Wooden Decking Paving');
    expect($meta['subject'])->not->toContain('Copy');
    expect(DocumentFilenameParser::revisionNumber($ocr, $file, $meta['reference_no']))->toBe('04');
    expect(DocumentFilenameParser::classifyForAutomation($file, $ocr)['document_category'])
        ->toBe('Material Submittal');
});

test('morning uploads keep the filename register instead of truncated page codes', function () {
    $shop = DocumentFilenameParser::extractReferenceAndSubject(
        "SHOP DRAWING\nPROJECT : EDEN HILLS LUXURY VILLAS DEVELOPMENT, UNITED ARAB EMIRATES\nUrban Design & Landscape Architecture FZ-LLC\nPO Box : 123868 Dubai, U.A.E.\nKEY PLAN: MAIN\nDRAWING TITLE\nSHADE STRUCTURE LAYOUT (SHEET 02 OF 02)\nComputer File Reference Number\nEHLD-PSE-SD-HL-SST-001 & 002.DWG\nDocument No: EHLD-PSE-SD-HL-SST-MP-001\nDrawing Number\nEHLD-PSE-SD-HL-SST-002",
        'EHLD-PSE-SD-HL-SST-002.pdf'
    );
    expect($shop['reference_no'])->toBe('EHLD-PSE-SD-HL-SST-002');
    expect($shop['reference_no'])->not->toContain('MP-001');
    expect($shop['subject'])->toBe('SHADE STRUCTURE LAYOUT (SHEET 02 OF 02)');
    expect($shop['subject'])->not->toContain('PROJECT');
    expect($shop['subject'])->not->toContain('KEY PLAN');
    expect($shop['subject'])->not->toContain('Computer File');

    $upvc = DocumentFilenameParser::extractReferenceAndSubject(
        "MATERIAL SUBMITTAL\nMaterial Title: Material Submittal for uPVC Pipes & Fittings\nRef No: TVD-8674-WIM-PAR-MS-ME\nCatalogue Ref: 22-6527-INS-NH08-LA-SPN-00001",
        'TVD-8674-WIM-PAR-MS-MEP-001 R00 Material Submittal for uPVC Pipes & Fitting AN.pdf'
    );
    expect($upvc['reference_no'])->toBe('TVD-8674-WIM-PAR-MS-MEP-001');
    expect($upvc['subject'])->toBe('Material Submittal for uPVC Pipes & Fittings');
    expect($upvc['subject'])->not->toContain('22-6527');

    $pavcrete = DocumentFilenameParser::extractReferenceAndSubject(
        "MATERIAL SUBMITTAL\nTitle / Subject: Pavcrete\nRef: JH-LSC-MAT-HLS-PSC-P02",
        'JH-LSC-MAT-HLS-PSC-PAR-0134_01_B.pdf'
    );
    expect($pavcrete['reference_no'])->toBe('JH-LSC-MAT-HLS-PSC-PAR-0134');
    expect($pavcrete['subject'])->toBe('Pavcrete');
    expect($pavcrete['subject'])->not->toContain('Ref:');

    $graphic = DocumentFilenameParser::extractReferenceAndSubject(
        "MATERIAL SUBMITTAL\nSubject: PT-03 Graphic Paving\nSTREETBOND SB120 GAF TANSEEQ PROJECTS L.L.C MATERIAL SUBMITTAL",
        '3501B-MAR-L-026 R1_B_20260213 - PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120).pdf'
    );
    expect($graphic['reference_no'])->toBe('3501B-MAR-L-026');
    expect($graphic['reference_no'])->not->toContain('Subject');
    expect($graphic['subject'])->toBe('PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120)');
    expect(DocumentFilenameParser::revisionNumber(
        "MATERIAL SUBMITTAL\nSubject: PT-03 Graphic Paving\n",
        '3501B-MAR-L-026 R1_B_20260213 - PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120).pdf',
        $graphic['reference_no']
    ))->toBe('01');
});
