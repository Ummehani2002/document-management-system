<?php

use App\Models\Document;
use App\Models\Entity;
use App\Models\Project;
use App\Services\DocumentMetaService;
use App\Services\PdfFirstPageOcrService;
use App\Support\LocalDateTime;
use Illuminate\Support\Facades\Storage;

test('displayFor repairs without throwing', function () {
    $entity = Entity::create(['name' => 'Proscape']);
    $project = Project::create([
        'entity_id' => $entity->id,
        'project_number' => 'P1',
        'project_name' => 'Creek',
    ]);
    $ocr = "Inspection Details\nMIR No. PSE2024-1011-PRS-\nPAR-MIR-HLS-00042 Date 09-Oct-2024\nMaterials for Inspection Fila PW-10 Materials Approval Submittal Ref PSE20241011-PRS-HLS-MAR-00039\n";
    $doc = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'HARD LANDSCAPE',
        'document_type' => 'Material Inspection Request',
        'file_name' => 'PSE2024-1011-PRS-PAR-MIR-HLS-00042 R.00 (B)_Approved as noted.pdf',
        'file_path' => 'docs/a.pdf',
        'reference_no' => 'PAR-MIR-HLS-00042',
        'subject' => 'Fila PW-10 Materials Approval Submittal Ref HLS-MAR-00039',
        'ocr_text' => $ocr,
    ]);

    $shown = $doc->fresh();
    $meta = DocumentMetaService::displayFor($shown);

    expect($meta['reference_no'])->toBe('PSE2024-1011-PRS-PAR-MIR-HLS-00042');
    expect($meta['revision_no'])->toBe('00');
    expect($meta['subject'])->toBe('Fila PW-10');
    expect(LocalDateTime::formatModel($shown, 'updated_at'))->not->toBe('');
});

test('displayFor drops a document type label glued onto the subject', function () {
    $entity = Entity::create(['name' => 'Proscape']);
    $project = Project::create([
        'entity_id' => $entity->id,
        'project_number' => 'DXB2',
        'project_name' => 'Creek Beach',
    ]);
    $doc = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Landscape',
        'document_type' => 'Material Submittal',
        'file_name' => 'DXB2-PSP-LS-MAR-00025-00_B&W_B.pdf',
        'file_path' => 'docs/bubbler.pdf',
        'reference_no' => 'DXB2-PSP-LS-MAR-00025',
        'subject' => 'Material Submittal for PC BUBBLER 1400 SERIES Document Type:',
    ]);

    $meta = DocumentMetaService::displayFor($doc->fresh());

    expect($meta['subject'])->toBe('Material Submittal for PC BUBBLER 1400 SERIES');
    expect($doc->fresh()->subject)->toBe('Material Submittal for PC BUBBLER 1400 SERIES');
});

test('displayFor keeps the filename document number and folder for a proscape register', function () {
    $entity = Entity::create(['name' => 'Proscape']);
    $project = Project::create([
        'entity_id' => $entity->id,
        'project_number' => 'PKE20231003',
        'project_name' => 'Amaala',
    ]);
    $doc = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Landscape',
        'document_type' => 'Work Inspection',
        'file_name' => '1TB02012-012C20-AMA-EMI-CM-0002 - EI Subject Instruction to Commence Layer Works.pdf',
        'file_path' => 'docs/ei.pdf',
        'reference_no' => 'AMA02012-EMPI-000086',
        'subject' => 'Subject Instruction to Commence Layer Works',
        'ocr_text' => "WORK INSPECTION REQUEST\nRef. No.: AMA02012-EMPI-000086",
    ]);

    $meta = DocumentMetaService::displayFor($doc->fresh());
    $saved = $doc->fresh();

    expect($meta['reference_no'])->toBe('AMA02012-EMPI-000086');
    expect($meta['subject'])->toBe('Instruction to Commence Layer Works');
    expect($saved->document_type)->toBe('Work Inspection');
    expect($saved->display_folder)->toBe('Work Inspection');
});

test('displayFor rereads an employer instruction that was saved as the mail number', function () {
    Storage::fake('local');
    Storage::disk('local')->put('docs/ei-page.pdf', '%PDF-1.4');

    $page = <<<'TXT'
MAIL TYPE
Employers Instruction
MAIL NUMBER
AMA02012-EMPI-000086
REFERENCE NUMBER
AMA02012-WTRAN-180892
Employer's Instruction_EI No. 002_012C20_PIC_Hardscape Package - Subject Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas
TXT;

    $reader = Mockery::mock(PdfFirstPageOcrService::class);
    $reader->shouldReceive('extractTextForClassification')->once()->andReturn($page);
    app()->instance(PdfFirstPageOcrService::class, $reader);

    $entity = Entity::create(['name' => 'Proscape']);
    $project = Project::create([
        'entity_id' => $entity->id,
        'project_number' => 'PKE20231003',
        'project_name' => 'Amaala',
    ]);
    $doc = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Landscape',
        'document_type' => 'Work Inspection',
        'file_name' => '1TB02012-012C20-AMA-EMI-CM-0002 - EI Subject Instruction to Commence Layer Works.pdf',
        'file_path' => 'docs/ei-page.pdf',
        'reference_no' => 'AMA02012-EMPI-000086',
        'subject' => 'Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas',
        'ocr_text' => "WORK INSPECTION REQUEST\nRef. No.: AMA02012-EMPI-000086\nSubject: Subject Instruction to Commence Layer Works to Walkways, Pathways and Decking Areas",
    ]);

    $meta = DocumentMetaService::displayFor($doc->fresh());
    $saved = $doc->fresh();

    expect($meta['reference_no'])->toBe('AMA02012-WTRAN-180892');
    expect($saved->document_type)->toBe('Engineers Instruction');
    expect($saved->display_folder)->toBe('Engineers Instruction');
});

test('displayFor replaces truncated morning OCR codes with the filename register', function () {
    $entity = Entity::create(['name' => 'Proscape']);
    $project = Project::create([
        'entity_id' => $entity->id,
        'project_number' => 'PSE20231017',
        'project_name' => 'Creek Beach',
    ]);

    $shop = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Hard Landscape',
        'document_type' => 'Shop Drawing',
        'file_name' => 'EHLD-PSE-SD-HL-SST-002.pdf',
        'file_path' => 'docs/ehld.pdf',
        'reference_no' => 'EHLD-PSE-SD-HL-SST-MP-001',
        'subject' => 'PROJECT : EDEN HILLS LUXURY VILLAS DEVELOPMENT, UNITED ARAB EMIRATES DD-MM-YYYY Urban Design & Landscape Architecture FZ-LLC PO Box : 123868 Dubai, U.A.E. Tel. : +971 4 2770244 www.udla.ae H & H DEVELOPMENT LLC., DUBAI, UAE KEY PLAN: MAIN',
        'ocr_text' => "SHOP DRAWING\nPROJECT : EDEN HILLS LUXURY VILLAS DEVELOPMENT, UNITED ARAB EMIRATES\nKEY PLAN: MAIN\nDRAWING TITLE\nSHADE STRUCTURE LAYOUT (SHEET 02 OF 02)\nComputer File Reference Number\nEHLD-PSE-SD-HL-SST-001 & 002.DWG\nDocument No: EHLD-PSE-SD-HL-SST-MP-001\nDrawing Number\nEHLD-PSE-SD-HL-SST-002",
    ]);

    $upvc = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'MEP',
        'document_type' => 'Material Submittal',
        'file_name' => 'TVD-8674-WIM-PAR-MS-MEP-001 R00 Material Submittal for uPVC Pipes & Fitting AN.pdf',
        'file_path' => 'docs/upvc.pdf',
        'reference_no' => 'TVD-8674-WIM-PAR-MS-ME',
        'subject' => 'uPVC Pipes & Fittings 22-6527-INS-NH08-LA-SPN-00001 (',
        'ocr_text' => "MATERIAL SUBMITTAL\nMaterial Title: Material Submittal for uPVC Pipes & Fittings\nRef No: TVD-8674-WIM-PAR-MS-ME\nCatalogue Ref: 22-6527-INS-NH08-LA-SPN-00001 (",
    ]);

    $matApproval = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Hard Landscape',
        'document_type' => 'Material Submittal',
        'file_name' => 'PSE20241019-PRS-MAT-HLS-0001- B (2).pdf',
        'file_path' => 'docs/mat-approval.pdf',
        'reference_no' => 'PSE20241019-PRS-MAT-HLS-0001',
        'subject' => 'MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE',
        'meta_source' => 'ai',
        'needs_review' => true,
        'ocr_text' => "MATERIAL APPROVAL\nReference No.: PSE20241019-PRS-MAT-HLS-0001\n"
            ."Contract Title: MLI20261082 — PSE20251024- JOURI HILLS- SUPPLY & INSTALLATION OF ALUMINIUM FENCE WITH GATE\n"
            ."Material: Steel Reinforcement\nManufacturer: Example Steel LLC",
    ]);

    $graphic = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Hard Landscape',
        'document_type' => 'Material Submittal',
        'file_name' => '3501B-MAR-L-026 R1_B_20260213 - PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120).pdf',
        'file_path' => 'docs/graphic.pdf',
        'reference_no' => 'Subject-PT-03',
        'revision_no' => '03',
        'subject' => 'STREETBOND SB120 GAF TANSEEQ PROJECTS L.L.C MATERIAL SUBMITTAL',
        'ocr_text' => "MATERIAL SUBMITTAL\nSubject: PT-03 Graphic Paving\nSTREETBOND SB120 GAF TANSEEQ PROJECTS L.L.C MATERIAL SUBMITTAL",
    ]);

    $shopMeta = DocumentMetaService::displayFor($shop->fresh());
    expect($shopMeta['reference_no'])->toBe('EHLD-PSE-SD-HL-SST-002');
    expect($shopMeta['subject'])->toBe('SHADE STRUCTURE LAYOUT (SHEET 02 OF 02)');

    $upvcMeta = DocumentMetaService::displayFor($upvc->fresh());
    expect($upvcMeta['reference_no'])->toBe('TVD-8674-WIM-PAR-MS-MEP-001');
    expect($upvcMeta['subject'])->toBe('Material Submittal for uPVC Pipes & Fittings');

    $matMeta = DocumentMetaService::displayFor($matApproval->fresh());
    expect($matMeta['reference_no'])->toBe('PSE20241019-PRS-MAT-HLS-0001');
    expect($matMeta['subject'])->toBe('Steel Reinforcement');
    expect($matApproval->fresh()->subject)->toBe('Steel Reinforcement');

    $matBlank = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Hard Landscape',
        'document_type' => 'Material Submittal',
        'file_name' => 'PSE20241019-PRS-MAT-HLS-0002.pdf',
        'file_path' => 'docs/mat-blank.pdf',
        'reference_no' => 'PSE20241019-PRS-MAT-HLS-0002',
        'subject' => null,
        'meta_source' => 'ai',
        'needs_review' => true,
        'ocr_text' => "MATERIAL APPROVAL\nReference No.: PSE20241019-PRS-MAT-HLS-0002\n"
            ."Contract Title: MLI20261082 — JOURI HILLS SUPPLY & INSTALLATION\n"
            ."Material:\nSteel Reinforcement\nManufacturer: Example Steel LLC",
    ]);
    $blankMeta = DocumentMetaService::displayFor($matBlank->fresh());
    expect($blankMeta['subject'])->toBe('Steel Reinforcement');

    $graphicMeta = DocumentMetaService::displayFor($graphic->fresh());
    expect($graphicMeta['reference_no'])->toBe('3501B-MAR-L-026');
    expect($graphicMeta['revision_no'])->toBe('01');
    expect($graphicMeta['subject'])->toBe('PT-03 Graphic Paving. In-situ Concrete (STREETBOND SB120)');
});

test('displayFor replaces AI prompt-example Drawing No with shop drawing filename', function () {
    $entity = Entity::create(['name' => 'Proscape']);
    $project = Project::create([
        'entity_id' => $entity->id,
        'project_number' => 'PSE20231017',
        'project_name' => 'Creek Beach',
    ]);

    $shop = Document::create([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'CIVIL WORKS',
        'document_type' => 'Shop Drawing',
        'file_name' => 'EHLD-PSE-SD-HL-SST-002.pdf',
        'file_path' => 'docs/ehld-ai-mismatch.pdf',
        'reference_no' => 'PSE1008-WIM-SD-CL-DI-08',
        'revision_no' => '02',
        'subject' => 'SHADE STRUCTURE LAYOUT',
        'meta_source' => 'ai',
        'meta_confidence' => 0.92,
        'needs_review' => false,
        'ocr_text' => null,
    ]);

    $meta = DocumentMetaService::displayFor($shop->fresh());

    expect($meta['reference_no'])->toBe('EHLD-PSE-SD-HL-SST-002');
    expect($meta['subject'])->toBe('SHADE STRUCTURE LAYOUT');
    expect($shop->fresh()->reference_no)->toBe('EHLD-PSE-SD-HL-SST-002');
});
