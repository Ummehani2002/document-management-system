<?php

use App\Services\DocumentFilenameParser;

/**
 * Regression bank for past upload failures. Add a fixture when a reviewed
 * correction reveals a new layout so the same mistake cannot return unnoticed.
 */
$fixturesPath = dirname(__DIR__).DIRECTORY_SEPARATOR.'Fixtures'.DIRECTORY_SEPARATOR.'documents'.DIRECTORY_SEPARATOR.'golden_meta.json';
$cases = json_decode((string) file_get_contents($fixturesPath), true);

expect($cases)->toBeArray()->not->toBeEmpty();

foreach ($cases as $case) {
    test('golden meta corpus: '.$case['id'], function () use ($case) {
        $fileName = (string) $case['file_name'];
        $ocr = (string) ($case['ocr'] ?? '');
        $expected = $case['expected'] ?? [];

        if (array_key_exists('folder', $expected)) {
            $folder = DocumentFilenameParser::classifyForAutomation($fileName, $ocr)['document_category'] ?? 'Other';
            expect($folder)->toBe($expected['folder']);
        }

        if (array_key_exists('reference_no', $expected) || array_key_exists('subject', $expected)) {
            $meta = DocumentFilenameParser::extractReferenceAndSubject($ocr, $fileName);
            if (array_key_exists('reference_no', $expected)) {
                expect($meta['reference_no'])->toBe($expected['reference_no']);
            }
            if (array_key_exists('subject', $expected)) {
                expect($meta['subject'])->toBe($expected['subject']);
            }
            if (array_key_exists('revision_no', $expected)) {
                expect(DocumentFilenameParser::revisionNumber(
                    $ocr,
                    $fileName,
                    (string) ($meta['reference_no'] ?? '')
                ))->toBe($expected['revision_no']);
            }
        }
    });
}
