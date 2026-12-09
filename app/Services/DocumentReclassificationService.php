<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * After first-page OCR, re-assign document_type and move storage when header/reference text implies a better folder.
 */
class DocumentReclassificationService
{
    public function refineAfterOcr(Document $document): void
    {
        $document->refresh();
        if ($document->folder_locked) {
            Log::info('Document reclassification skipped: folder locked by manual upload', [
                'document_id' => $document->id,
                'document_type' => $document->document_type,
            ]);

            return;
        }
        // Vision AI already chose the folder — do not overwrite with OCR keywords.
        if (strcasecmp((string) ($document->meta_source ?? ''), 'ai') === 0) {
            Log::info('Document reclassification skipped: folder set by AI vision', [
                'document_id' => $document->id,
                'document_type' => $document->document_type,
            ]);

            return;
        }
        $ocr = trim((string) $document->ocr_text);
        $minConfidence = (float) env('DOC_AUTO_CLASSIFY_MIN_CONFIDENCE', 0.70);

        Log::info('Document reclassification started', [
            'document_id' => $document->id,
            'file_name' => $document->file_name,
            'current_type' => $document->document_type,
            'has_ocr_text' => $ocr !== '',
        ]);

        // Automated mixed-format classification with confidence gating.
        $placement = DocumentFilenameParser::classifyForAutomation(
            (string) $document->file_name,
            $ocr !== '' ? $ocr : null
        );
        $newCategory = $placement['document_category'] ?? 'Other';
        $confidence = (float) ($placement['confidence'] ?? 0.0);

        if ($newCategory === 'Other') {
            Log::info('Document reclassification skipped: classifier returned Other', [
                'document_id' => $document->id,
                'file_name' => $document->file_name,
                'confidence' => $confidence,
                'source' => $placement['category_source'] ?? 'unknown',
            ]);

            return;
        }
        if ($confidence < $minConfidence) {
            Log::info('Document reclassification skipped: low confidence', [
                'document_id' => $document->id,
                'file_name' => $document->file_name,
                'suggested_category' => $newCategory,
                'confidence' => $confidence,
                'threshold' => $minConfidence,
                'source' => $placement['category_source'] ?? 'unknown',
            ]);

            return;
        }

        $this->moveToCategory($document, $newCategory, 'ocr');
    }

    /**
     * Set document_type and move the stored file into that folder path.
     * Used by OCR reclassification and by vision AI folder assignment.
     */
    public function moveToCategory(Document $document, string $newCategory, string $source = 'auto'): void
    {
        $newCategory = trim($newCategory);
        if ($newCategory === '' || $newCategory === '—' || $newCategory === 'Other') {
            return;
        }

        $allowed = DocumentFilenameParser::allDocumentTypes();
        $matched = null;
        foreach ($allowed as $type) {
            if (strcasecmp($type, $newCategory) === 0) {
                $matched = $type;
                break;
            }
        }
        if ($matched === null) {
            Log::info('Document folder move skipped: category not in folder list', [
                'document_id' => $document->id,
                'category' => $newCategory,
                'source' => $source,
            ]);

            return;
        }
        $newCategory = $matched;

        if ($document->folder_locked) {
            return;
        }

        if ($newCategory === $document->document_type) {
            Log::info('Document folder move skipped: already in target category', [
                'document_id' => $document->id,
                'category' => $newCategory,
                'source' => $source,
            ]);

            return;
        }

        $document->loadMissing(['entity', 'project']);
        $entity = $document->entity;
        $project = $document->project;
        if (! $entity || ! $project) {
            Log::warning('Document folder move skipped: missing entity/project', [
                'document_id' => $document->id,
                'entity_id' => $document->entity_id,
                'project_id' => $document->project_id,
            ]);

            return;
        }

        $oldPath = (string) $document->file_path;
        if ($oldPath === '') {
            Log::warning('Document folder move skipped: empty file_path', [
                'document_id' => $document->id,
            ]);

            return;
        }

        $location = DocumentLocationResolver::resolve($oldPath);
        if ($location === null || ($location['source'] ?? '') !== 'disk') {
            Log::warning('Document folder move skipped: source file not found on a managed disk', [
                'document_id' => $document->id,
                'old_path' => $oldPath,
                'resolved' => $location,
            ]);
            $document->update(['document_type' => $newCategory]);

            return;
        }

        $disk = $location['disk'];
        $oldPath = $location['path'];

        $folderPath = 'documents/'
            .Str::slug($entity->name).'/'
            .Str::slug($project->project_number).'/'
            .Str::slug($newCategory);

        $storedFileName = DocumentFileVersioning::buildVersionedFilename($document->file_name, $project->id, $newCategory);
        $newPath = $folderPath.'/'.$storedFileName;

        if ($oldPath === $newPath) {
            $document->update(['document_type' => $newCategory]);

            return;
        }

        $newPath = $this->ensureUniqueStoragePath($disk, $newPath);
        $storedFileName = basename($newPath);

        $moveSucceeded = $this->moveOnDisk($disk, $oldPath, $newPath, $folderPath, $document->id);
        if (! $moveSucceeded) {
            $sourceGone = false;
            try {
                $sourceGone = ! Storage::disk($disk)->exists($oldPath);
            } catch (\Throwable) {
                $sourceGone = false;
            }

            // Source disappeared during move (R2) — point the row at the destination key
            // so Search/view use the new path instead of a deleted object.
            if ($sourceGone) {
                Log::warning('Document folder move inconclusive but source gone; updating path to destination', [
                    'document_id' => $document->id,
                    'old_path' => $oldPath,
                    'planned_path' => $newPath,
                    'category' => $newCategory,
                    'source' => $source,
                ]);
                $document->update([
                    'document_type' => $newCategory,
                    'file_path' => $newPath,
                    'file_name' => $storedFileName,
                ]);

                return;
            }

            Log::warning('Document folder move failed; updating document_type only', [
                'document_id' => $document->id,
                'old_path' => $oldPath,
                'planned_path' => $newPath,
                'category' => $newCategory,
                'source' => $source,
            ]);
            $document->update(['document_type' => $newCategory]);

            return;
        }

        $document->update([
            'document_type' => $newCategory,
            'file_path' => $newPath,
            'file_name' => $storedFileName,
        ]);

        Log::info('Document folder move succeeded', [
            'document_id' => $document->id,
            'category' => $newCategory,
            'new_path' => $newPath,
            'source' => $source,
        ]);
    }

    /**
     * Move a file. Prefers the underlying Flysystem driver so that real errors
     * (e.g. S3 AccessDenied on CopyObject) bubble up with their message instead
     * of being swallowed by the Storage wrapper which only returns false.
     * Falls back to copy + delete when move is not supported by the driver.
     */
    protected function moveOnDisk(string $disk, string $from, string $to, string $folderPath, int $documentId): bool
    {
        try {
            Storage::disk($disk)->makeDirectory($folderPath);
        } catch (\Throwable $e) {
            Log::debug('Document reclassification makeDirectory ignored', [
                'document_id' => $documentId,
                'disk' => $disk,
                'folder' => $folderPath,
                'error' => $e->getMessage(),
            ]);
        }

        $driver = Storage::disk($disk)->getDriver();

        try {
            $driver->move($from, $to);
            if (Storage::disk($disk)->exists($to)) {
                return true;
            }
            // Cloudflare R2 / S3: move can succeed while a follow-up exists() is briefly false.
            // If the source is already gone, do NOT fall through to copy (that orphans the file).
            if (! Storage::disk($disk)->exists($from)) {
                Log::warning('Document reclassification move: source gone after move; treating destination as success', [
                    'document_id' => $documentId,
                    'disk' => $disk,
                    'from' => $from,
                    'to' => $to,
                ]);

                return true;
            }
            Log::warning('Document reclassification primary move returned without raising but destination missing', [
                'document_id' => $documentId,
                'disk' => $disk,
                'from' => $from,
                'to' => $to,
            ]);
        } catch (\Throwable $e) {
            // Move may have relocated the object even when the driver threw (R2 quirks).
            try {
                if (! Storage::disk($disk)->exists($from) && Storage::disk($disk)->exists($to)) {
                    return true;
                }
                if (! Storage::disk($disk)->exists($from)) {
                    Log::warning('Document reclassification move threw but source is gone; treating as success', [
                        'document_id' => $documentId,
                        'disk' => $disk,
                        'from' => $from,
                        'to' => $to,
                        'error' => $this->describeThrowable($e),
                    ]);

                    return true;
                }
            } catch (\Throwable) {
                // continue to copy fallback
            }
            Log::warning('Document reclassification primary move failed, attempting copy+delete', [
                'document_id' => $documentId,
                'disk' => $disk,
                'from' => $from,
                'to' => $to,
                'error' => $this->describeThrowable($e),
            ]);
        }

        // Source already gone — copying would fail and leave DB on the old path.
        try {
            if (! Storage::disk($disk)->exists($from)) {
                Log::warning('Document reclassification copy skipped: source missing (likely moved already)', [
                    'document_id' => $documentId,
                    'disk' => $disk,
                    'from' => $from,
                    'to' => $to,
                ]);

                // Prefer destination if visible; otherwise still succeed so DB can point at $to.
                return true;
            }
        } catch (\Throwable) {
            // continue
        }

        try {
            $driver->copy($from, $to);
            if (Storage::disk($disk)->exists($to)) {
                $this->safeDeleteSource($disk, $from, $documentId);

                return true;
            }
            Log::warning('Document reclassification copy returned without raising but destination missing', [
                'document_id' => $documentId,
                'disk' => $disk,
                'from' => $from,
                'to' => $to,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Document reclassification driver copy failed, attempting stream copy', [
                'document_id' => $documentId,
                'disk' => $disk,
                'from' => $from,
                'to' => $to,
                'error' => $this->describeThrowable($e),
            ]);
        }

        // Final fallback: manual GetObject + PutObject + DeleteObject. This avoids the
        // Flysystem visibility/ACL pre-check that fails on Cloudflare R2 (R2 returns
        // 501 NotImplemented for GetObjectAcl), while still working on real S3.
        return $this->streamCopyAndDelete($disk, $from, $to, $documentId);
    }

    protected function streamCopyAndDelete(string $disk, string $from, string $to, int $documentId): bool
    {
        $stream = null;
        try {
            $stream = Storage::disk($disk)->readStream($from);
            if ($stream === false || !is_resource($stream)) {
                Log::warning('Document reclassification stream copy failed: cannot open source stream', [
                    'document_id' => $documentId,
                    'disk' => $disk,
                    'from' => $from,
                ]);

                return false;
            }

            $put = Storage::disk($disk)->put($to, $stream);
            if ($put === false) {
                Log::warning('Document reclassification stream copy failed: put returned false', [
                    'document_id' => $documentId,
                    'disk' => $disk,
                    'from' => $from,
                    'to' => $to,
                ]);

                return false;
            }

            if (!Storage::disk($disk)->exists($to)) {
                Log::warning('Document reclassification stream copy failed: destination missing after put', [
                    'document_id' => $documentId,
                    'disk' => $disk,
                    'from' => $from,
                    'to' => $to,
                ]);

                return false;
            }
        } catch (\Throwable $e) {
            Log::warning('Document reclassification stream copy threw', [
                'document_id' => $documentId,
                'disk' => $disk,
                'from' => $from,
                'to' => $to,
                'error' => $this->describeThrowable($e),
            ]);

            return false;
        } finally {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }

        $this->safeDeleteSource($disk, $from, $documentId);

        return true;
    }

    protected function safeDeleteSource(string $disk, string $from, int $documentId): void
    {
        try {
            Storage::disk($disk)->delete($from);
        } catch (\Throwable $e) {
            Log::warning('Document reclassification delete-source after copy failed (file still moved logically)', [
                'document_id' => $documentId,
                'disk' => $disk,
                'from' => $from,
                'error' => $this->describeThrowable($e),
            ]);
        }
    }

    /**
     * Build a flat string that walks the exception's `previous` chain so the
     * underlying SDK error (e.g. AwsException from S3) is captured in logs.
     */
    protected function describeThrowable(\Throwable $e, int $depth = 0): string
    {
        $line = get_class($e) . ': ' . $e->getMessage();
        $previous = $e->getPrevious();
        if ($previous && $depth < 5) {
            $line .= ' || caused by ' . $this->describeThrowable($previous, $depth + 1);
        }

        return $line;
    }

    /**
     * Find a storage path that does not already exist by appending " (n)"
     * before the extension if necessary. Limits attempts to keep it bounded.
     */
    protected function ensureUniqueStoragePath(string $disk, string $path): string
    {
        if (!Storage::disk($disk)->exists($path)) {
            return $path;
        }

        $directory = ltrim((string) pathinfo($path, PATHINFO_DIRNAME), '.');
        $extension = (string) pathinfo($path, PATHINFO_EXTENSION);
        $base = (string) pathinfo($path, PATHINFO_FILENAME);

        for ($i = 1; $i <= 50; $i++) {
            $candidate = $base . ' (' . $i . ')' . ($extension !== '' ? ('.' . $extension) : '');
            $candidatePath = $directory !== '' ? ($directory . '/' . $candidate) : $candidate;
            if (!Storage::disk($disk)->exists($candidatePath)) {
                return $candidatePath;
            }
        }

        return $path;
    }
}
