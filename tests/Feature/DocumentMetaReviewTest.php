<?php

use App\Models\Document;
use App\Models\Entity;
use App\Models\Project;
use App\Models\User;
use App\Services\DocumentMetaService;
use Database\Seeders\RoleSeeder;

function makeMetaReviewDocument(array $overrides = []): Document
{
    $entity = Entity::create(['name' => 'Proscape Meta '.uniqid()]);
    $project = Project::create([
        'entity_id' => $entity->id,
        'project_number' => 'PSE-META-'.uniqid(),
        'project_name' => 'Meta Review',
    ]);

    return Document::create(array_merge([
        'entity_id' => $entity->id,
        'project_id' => $project->id,
        'discipline' => 'Landscape',
        'document_type' => 'Material Submittal',
        'file_name' => 'CMO-PSP-DS21-MAT-000041_04_B - Wooden Decking Paving - Copy.pdf',
        'file_path' => 'docs/meta.pdf',
        'ocr_text' => 'MATERIAL SUBMITTAL',
    ], $overrides));
}

test('syncFromText flags weak meta for review and scores confidence', function () {
    $doc = makeMetaReviewDocument([
        'ocr_text' => 'x',
        'file_name' => 'mystery-scan.pdf',
        'document_type' => 'Other',
    ]);

    $meta = app(DocumentMetaService::class)->syncFromText($doc->fresh(), 'x', null, 'upload');
    $saved = $doc->fresh();

    expect($meta['needs_review'])->toBeTrue();
    expect($saved->needs_review)->toBeTrue();
    expect((float) $saved->meta_confidence)->toBeLessThan(0.75);
});

test('manual meta edit clears needs review and protects displayFor', function () {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole('Admin');

    $doc = makeMetaReviewDocument([
        'reference_no' => 'WRONG-REF',
        'subject' => 'PROJECT : EDEN HILLS LUXURY VILLAS DEVELOPMENT KEY PLAN: MAIN',
        'needs_review' => true,
        'meta_confidence' => 0.2,
        'ocr_text' => "SHOP DRAWING\nDRAWING TITLE\nSHADE STRUCTURE LAYOUT (SHEET 02 OF 02)\nDrawing Number\nEHLD-PSE-SD-HL-SST-002",
        'file_name' => 'EHLD-PSE-SD-HL-SST-002.pdf',
        'document_type' => 'Shop Drawing',
    ]);

    $this->actingAs($user)
        ->patchJson(route('documents.meta.update', ['id' => $doc->id]), [
            'reference_no' => 'EHLD-PSE-SD-HL-SST-002',
            'revision_no' => '00',
            'subject' => 'SHADE STRUCTURE LAYOUT (SHEET 02 OF 02)',
            'document_type' => 'Shop Drawing',
        ])
        ->assertOk()
        ->assertJson([
            'ok' => true,
            'reference_no' => 'EHLD-PSE-SD-HL-SST-002',
            'subject' => 'SHADE STRUCTURE LAYOUT (SHEET 02 OF 02)',
            'needs_review' => false,
        ]);

    $saved = $doc->fresh();
    expect($saved->needs_review)->toBeFalse();
    expect($saved->meta_source)->toBe('manual');
    expect($saved->meta_reviewed_by)->toBe($user->id);

    // Auto repair must not overwrite a reviewed row.
    $saved->ocr_text = "SHOP DRAWING\nDocument No: EHLD-PSE-SD-HL-SST-MP-001\nDrawing Title: Wrong Title From OCR";
    $saved->save();
    $shown = DocumentMetaService::displayFor($saved->fresh());
    expect($shown['reference_no'])->toBe('EHLD-PSE-SD-HL-SST-002');
    expect($shown['subject'])->toBe('SHADE STRUCTURE LAYOUT (SHEET 02 OF 02)');
});

test('search can filter documents that need review', function () {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole('Admin');

    $flagged = makeMetaReviewDocument([
        'file_name' => 'needs-review-doc.pdf',
        'needs_review' => true,
        'reference_no' => 'FLAG-1',
        'subject' => 'Needs a look',
    ]);
    Document::create([
        'entity_id' => $flagged->entity_id,
        'project_id' => $flagged->project_id,
        'discipline' => 'Landscape',
        'document_type' => 'Material Submittal',
        'file_name' => 'clean-doc.pdf',
        'file_path' => 'docs/clean.pdf',
        'needs_review' => false,
        'reference_no' => 'CLEAN-1',
        'subject' => 'Fine',
    ]);

    $this->actingAs($user)
        ->post(route('entities.enter', $flagged->entity_id))
        ->assertRedirect();

    $this->actingAs($user)
        ->get(route('documents.search', [
            'entity_id' => $flagged->entity_id,
            'needs_review' => 1,
        ]))
        ->assertOk()
        ->assertSee('needs-review-doc.pdf')
        ->assertDontSee('clean-doc.pdf');
});
