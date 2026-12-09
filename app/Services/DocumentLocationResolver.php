<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DocumentLocationResolver
{
    /**
     * Resolve a document path across the configured disk and legacy local paths.
     *
     * @return array{source:'disk',disk:string,path:string}|array{source:'file',path:string}|null
     */
    public static function resolve(string $path): ?array
    {
        $rawPath = trim($path);
        if ($rawPath === '') {
            return null;
        }

        $rawPath = str_replace('\\', '/', $rawPath);

        if (is_file($rawPath)) {
            return ['source' => 'file', 'path' => $rawPath];
        }

        $normalizedPath = ltrim($rawPath, '/');
        if ($normalizedPath === '') {
            return null;
        }

        $relativeCandidates = [];
        $relativeCandidates[] = $normalizedPath;
        foreach (['storage/', 'app/', 'app/private/', 'app/public/', 'public/', 'private/'] as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                $relativeCandidates[] = substr($normalizedPath, strlen($prefix));
            }
        }
        $relativeCandidates = array_values(array_unique(array_filter($relativeCandidates)));

        $candidateDisks = array_values(array_unique(array_filter([
            config('filesystems.default'),
            'local',
            'public',
        ])));

        foreach ($candidateDisks as $disk) {
            foreach ($relativeCandidates as $candidatePath) {
                try {
                    if (Storage::disk($disk)->exists($candidatePath)) {
                        return ['source' => 'disk', 'disk' => $disk, 'path' => $candidatePath];
                    }
                } catch (\Throwable $e) {
                    Log::warning('Document lookup disk probe failed', [
                        'disk' => $disk,
                        'path' => $candidatePath,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // After a folder move, DB may still point at the old documents/{entity}/{project}/{folder}/file
        // while the object already lives under a sibling folder. Probe a few common siblings.
        foreach ($candidateDisks as $disk) {
            foreach (self::siblingFolderCandidates($normalizedPath) as $candidatePath) {
                try {
                    if (Storage::disk($disk)->exists($candidatePath)) {
                        Log::info('Document lookup resolved via sibling folder', [
                            'disk' => $disk,
                            'requested' => $normalizedPath,
                            'found' => $candidatePath,
                        ]);

                        return ['source' => 'disk', 'disk' => $disk, 'path' => $candidatePath];
                    }
                } catch (\Throwable $e) {
                    Log::warning('Document lookup sibling probe failed', [
                        'disk' => $disk,
                        'path' => $candidatePath,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $absoluteCandidates = [];
        foreach ($relativeCandidates as $candidatePath) {
            $absoluteCandidates[] = storage_path('app/' . $candidatePath);
            $absoluteCandidates[] = storage_path('app/private/' . $candidatePath);
            $absoluteCandidates[] = storage_path('app/public/' . $candidatePath);
            $absoluteCandidates[] = public_path($candidatePath);
            $absoluteCandidates[] = base_path($candidatePath);
        }
        $absoluteCandidates = array_values(array_unique($absoluteCandidates));

        foreach ($absoluteCandidates as $absolutePath) {
            if (is_file($absolutePath)) {
                return ['source' => 'file', 'path' => $absolutePath];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    protected static function siblingFolderCandidates(string $normalizedPath): array
    {
        if (! preg_match('#^(documents/[^/]+/[^/]+/)([^/]+)(/[^/]+)$#', $normalizedPath, $m)) {
            return [];
        }

        $prefix = $m[1];
        $currentFolder = strtolower($m[2]);
        $file = $m[3];
        $folders = [
            'other',
            'material-submittal',
            'material-inspection-request',
            'shop-drawing',
            'work-inspection',
            'request-for-information',
            'incoming-or-outgoing-letter',
            'method-statement',
            'ncr',
            'engineers-instruction',
            'as-built-drawing-submittal',
            'document-transmittal',
        ];

        $out = [];
        foreach ($folders as $folder) {
            if ($folder === $currentFolder) {
                continue;
            }
            $out[] = $prefix.$folder.$file;
        }

        return $out;
    }
}
