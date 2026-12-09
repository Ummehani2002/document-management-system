<?php

namespace App\Http\Controllers;

use App\Models\Discipline;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Project;
use App\Models\User;
use App\Models\UserActivity;
use App\Jobs\ProcessOCR;
use App\Jobs\SendSharedDocumentEmail;
use App\Services\DocumentAccessService;
use App\Services\EntityContextService;
use App\Services\CompanyEmailDomain;
use App\Services\DocumentDeletionService;
use App\Services\DocumentFilenameParser;
use App\Services\DocumentMetaService;
use App\Services\FormFieldVisionExtractor;
use App\Services\OfficeDocumentTextExtractionService;
use App\Services\PdfFirstPageOcrService;
use App\Services\DocumentFileReplacer;
use App\Services\DocumentFileVersioning;
use App\Services\DocumentLocationResolver;
use App\Services\DocumentPreviewUrl;
use App\Services\MicrosoftGraphMailService;
use App\Services\MicrosoftGraphPeopleService;
use App\Services\DocumentVersionPromoter;
use App\Services\DocumentVersionSaver;
use App\Services\OnlyOfficeService;
use App\Services\SharedDocumentMailBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Http\UploadedFile;
use App\Services\UserActivityLogger;


class DocumentController extends Controller
{
    public function __construct(
        protected DocumentAccessService $access,
        protected EntityContextService $entityContext
    ) {}

    protected function authorizeDocument(?Document $document): void
    {
        if ($document === null) {
            abort(404, 'Document not found.');
        }

        if (! $this->access->canAccessDocument(Auth::user(), $document)) {
            abort(403, 'You do not have access to this document.');
        }
    }

    /** Document categories = folder names under entity/project */
    protected static function documentCategories(): array
    {
        return [
            'Document Transmittal',
            'Form',
            'Method Submittal',
            'Drawing',
            'Specification',
            'Report',
            'Correspondence',
            'Other',
        
        ];
    }

    public function create(Request $request)
    {
        $user = Auth::user();
        $currentEntityId = $this->entityContext->getId($user);

        $entityQuery = Entity::orderBy('name');
        if (! $this->access->isAdmin($user)) {
            $entityIds = $this->access->accessibleEntityIds($user);
            $entityQuery->whereIn('id', $entityIds);
        }
        if ($currentEntityId !== null) {
            $entityQuery->where('id', $currentEntityId);
        }
        $entities = $entityQuery->get(['id', 'name']);

        $projects = Project::with('entity:id,name')->orderBy('project_number');
        if (! $this->access->isAdmin($user)) {
            $entityIds = $this->access->accessibleEntityIds($user);
            $projects->whereIn('entity_id', $entityIds);
        }
        if ($currentEntityId !== null) {
            $projects->where('entity_id', $currentEntityId);
            if (! $this->access->isAdmin($user)) {
                $restrictedEntityIds = $this->access->entitiesWithProjectRestrictions($user);
                if (in_array($currentEntityId, $restrictedEntityIds, true)) {
                    $allowedProjectIds = $this->access->allowedProjectIdsForEntity($user, $currentEntityId);
                    $projects->whereIn('id', $allowedProjectIds);
                }
            }
        }
        $projects = $projects->get();
        $folderTree = $this->access->accessibleSidebarFolderTree($user);
        $folderTreesByEntity = [];
        foreach ($entities as $entity) {
            $folderTreesByEntity[$entity->id] = $this->access->accessibleFolderTreeForEntity($user, (int) $entity->id);
        }
        $disciplines = Discipline::orderBy('name')->get(['id', 'name']);
        $mode = (string) $request->query('mode', old('upload_mode', 'auto'));
        if (! in_array($mode, ['auto', 'manual'], true)) {
            $mode = 'auto';
        }

        $directUploadEnabled = config('filesystems.default') === 's3';
        $directUploadMinMb = max(1, (int) env('DOC_DIRECT_UPLOAD_MIN_MB', 20));

        return view('documents.upload', compact(
            'entities', 'projects', 'folderTree', 'folderTreesByEntity', 'mode', 'disciplines',
            'directUploadEnabled', 'directUploadMinMb', 'currentEntityId'
        ));
    }

    /**
     * Suggest entity, project, and folder from a document filename (e.g. PSE20231011-PRS-PAR-DTF-00056 R.00 - Monthly Progress Report....pdf).
     */
    public function suggestFromFilename(Request $request)
    {
        $filename = $request->input('filename', '');
        $filename = is_string($filename) ? trim($filename) : '';
        if ($filename === '') {
            return response()->json(['entity_id' => null, 'project_id' => null, 'document_category' => 'Other', 'message' => 'No filename']);
        }
        $suggestion = DocumentFilenameParser::suggestPlacementMerged($filename, null);
        return response()->json($suggestion);
    }

    public function store(Request $request)
    {
        $maxFileMb = max(1, (int) env('DOC_UPLOAD_MAX_FILE_MB', 1024)); // default 1 GB per file
        $maxTotalMb = max($maxFileMb, (int) env('DOC_UPLOAD_MAX_TOTAL_MB', 2048)); // default 2 GB total request
        $maxFileKb = $maxFileMb * 1024;

        $folderTree = DocumentFilenameParser::sidebarFolderTree();
        $validMainFolders = array_keys($folderTree);
        $validSubfolders = array_values(array_unique(array_merge(
            ['Other'],
            ...array_values($folderTree)
        )));

        $request->validate([
            'upload_mode'       => ['nullable', 'string', Rule::in(['auto', 'manual'])],
            'entity_id'         => 'required|exists:entities,id',
            'project_id'        => 'required|exists:projects,id',
            'discipline_id'     => 'nullable|exists:disciplines,id',
            'main_folder'       => ['nullable', 'string', Rule::in($validMainFolders)],
            'document_type'     => ['nullable', 'string', Rule::in($validSubfolders)],
            'documents'         => 'required|array|min:1',
            'documents.*'       => [
                'file',
                'max:' . $maxFileKb,
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!$value instanceof UploadedFile) {
                        $fail('Invalid file upload.');
                        return;
                    }

                    $allowed = ['pdf', 'doc', 'docx', 'xls', 'xlsx'];
                    $originalExt = strtolower((string) $value->getClientOriginalExtension());
                    $guessedExt = strtolower((string) $value->guessExtension());

                    if (in_array($originalExt, $allowed, true) || in_array($guessedExt, $allowed, true)) {
                        return;
                    }

                    $fail('The file must be one of: pdf, doc, docx, xls, xlsx.');
                },
            ],
        ]);

        $uploadMode = (string) $request->input('upload_mode', 'auto');
        $manualMainFolder = trim((string) $request->input('main_folder', ''));
        $manualSubfolder = trim((string) $request->input('document_type', ''));
        if ($uploadMode === 'manual') {
            if ($manualMainFolder === '' || $manualSubfolder === '') {
                return back()->withErrors([
                    'main_folder' => 'Select category and folder for manual upload.',
                ])->withInput();
            }
            $allowedSubfolders = $folderTree[$manualMainFolder] ?? [];
            if (!in_array($manualSubfolder, $allowedSubfolders, true)) {
                return back()->withErrors([
                    'document_type' => 'Selected folder does not belong to selected category.',
                ])->withInput();
            }
        }

        // Multi-file upload + per-file OCR can exceed default max_execution_time; allow the request to finish.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $entity = Entity::findOrFail($request->entity_id);
        $project = Project::where('id', $request->project_id)->where('entity_id', $entity->id)->firstOrFail();

        if (! $this->access->canAccessEntity(Auth::user(), (int) $entity->id)) {
            abort(403, 'You do not have access to this entity.');
        }

        $disciplineName = null;
        if ($request->filled('discipline_id')) {
            $disciplineName = Discipline::whereKey((int) $request->discipline_id)->value('name');
        }

        $files = $request->file('documents', []);
        if (! is_array($files)) {
            $files = array_filter([$files]);
        }

        $totalBytes = 0;
        foreach ($files as $uploadedFile) {
            if ($uploadedFile && method_exists($uploadedFile, 'getSize')) {
                $size = (int) $uploadedFile->getSize();
                if ($size > 0) {
                    $totalBytes += $size;
                }
            }
        }
        $maxTotalBytes = $maxTotalMb * 1024 * 1024;
        if ($totalBytes > $maxTotalBytes) {
            return back()->withErrors([
                'documents' => 'Total selected files size is too large. Maximum allowed is ' . $maxTotalMb . ' MB per upload.',
            ])->withInput();
        }

        $uploaded = 0;
        $replacedExisting = 0;
        $skippedDuplicates = 0;
        $failedUploads = 0;
        $detectedFolders = [];
        $detectedProjects = [];
        $enableDeepDuplicateCheck = (bool) env('DOC_DEEP_DUP_CHECK', false);
        $disk = config('filesystems.default');
        foreach ($files as $file) {
            $originalName = $file->getClientOriginalName();
            $targetEntity = $entity;
            $targetProject = $project;
            $category = 'Other';

            $extractedText = $this->extractUploadTextForClassification($file, $originalName);
            if ($uploadMode === 'manual') {
                $category = $manualSubfolder;
            } else {
                $category = $this->predictUploadCategory($file, $originalName, $validSubfolders, $extractedText);
            }

            $mainFolder = $uploadMode === 'manual'
                ? $manualMainFolder
                : (DocumentFilenameParser::mainFolderForDocumentType($category) ?? '');
            if (! $this->access->canAccessFolder(Auth::user(), (int) $entity->id, $mainFolder, $category)) {
                return back()->withErrors([
                    'document_type' => 'You do not have permission to upload to this folder.',
                ])->withInput();
            }

            $folderPath = 'documents/'
                . Str::slug($targetEntity->name) . '/'
                . Str::slug($targetProject->project_number) . '/'
                . Str::slug($category);

            // Duplicate / re-attach policy on the candidate set sharing the same logical filename
            // for this project, ACROSS ALL document_type folders (auto-classified uploads start in
            // 'Other' and may have already been reclassified into a different folder previously):
            // - existing file with same content (anywhere in the project) => skip as already uploaded
            // - existing row whose stored file is MISSING and same version number => re-attach to
            //   that row using the orphan's existing folder so search keeps finding the same record
            // - same logical file already in this project => replace that row (one entity + one
            //   project keeps a single copy; Rev01 / REV-02 do not create a second document)
            $uploadedBase = pathinfo($originalName, PATHINFO_FILENAME);
            $targetKey = DocumentFileVersioning::versionKey($uploadedBase);
            $uploadedVersion = DocumentFileVersioning::extractVersionNumber($uploadedBase);

            $candidates = Document::query()
                ->where('project_id', $targetProject->id)
                ->get(['id', 'file_name', 'file_path', 'document_type', 'entity_id']);

            $uploadedHash = $enableDeepDuplicateCheck ? $this->uploadedFileHash($file) : null;
            if ($uploadedHash !== null) {
                $isDuplicate = false;
                foreach ($candidates as $candidate) {
                    $existingBase = pathinfo((string) $candidate->file_name, PATHINFO_FILENAME);
                    if (DocumentFileVersioning::versionKey($existingBase) !== $targetKey) {
                        continue;
                    }
                    $existingHash = $this->storedFileHash((string) $candidate->file_path);
                    if ($existingHash !== null && hash_equals($uploadedHash, $existingHash)) {
                        $isDuplicate = true;
                        break;
                    }
                }

                if ($isDuplicate) {
                    $skippedDuplicates++;
                    continue;
                }
            }

            $orphanCandidate = null;
            foreach ($candidates as $candidate) {
                $existingBase = pathinfo((string) $candidate->file_name, PATHINFO_FILENAME);
                if (DocumentFileVersioning::versionKey($existingBase) !== $targetKey) {
                    continue;
                }
                if (DocumentFileVersioning::extractVersionNumber($existingBase) !== $uploadedVersion) {
                    continue;
                }
                if ($this->resolveDocumentLocation((string) $candidate->file_path) !== null) {
                    continue;
                }
                $orphanCandidate = $candidate;
                break;
            }

            if ($orphanCandidate !== null) {
                // Manual upload must keep the folder the user selected, even when re-attaching.
                $orphanCategory = $uploadMode === 'manual'
                    ? $category
                    : (string) ($orphanCandidate->document_type ?: $category);
                $reattachFolder = 'documents/'
                    . Str::slug($targetEntity->name) . '/'
                    . Str::slug($targetProject->project_number) . '/'
                    . Str::slug($orphanCategory);
                $reattachName = (string) $orphanCandidate->file_name;
                try {
                    $reattachPath = $file->storeAs($reattachFolder, $reattachName, $disk);
                } catch (\Throwable $e) {
                    Log::warning('Document re-attach failed: storage write exception', [
                        'disk' => $disk,
                        'document_id' => $orphanCandidate->id,
                        'original_name' => $originalName,
                        'target_path' => $reattachFolder . '/' . $reattachName,
                        'error' => $e->getMessage(),
                    ]);
                    $failedUploads++;
                    continue;
                }

                if (!is_string($reattachPath) || trim($reattachPath) === '') {
                    Log::warning('Document re-attach failed: empty storage path returned', [
                        'disk' => $disk,
                        'document_id' => $orphanCandidate->id,
                        'original_name' => $originalName,
                        'target_path' => $reattachFolder . '/' . $reattachName,
                    ]);
                    $failedUploads++;
                    continue;
                }

                $document = Document::find($orphanCandidate->id);
                if ($document) {
                    $document->entity_id = $targetEntity->id;
                    $document->project_id = $targetProject->id;
                    if ($disciplineName !== null) {
                        $document->discipline = $disciplineName;
                    }
                    $document->document_type = $orphanCategory;
                    if ($uploadMode === 'manual') {
                        $document->folder_locked = true;
                    }
                    $document->file_path = $reattachPath;
                    $document->ocr_text = null;
                    $document->modified_by_user_id = Auth::id();
                    $document->save();

                    UserActivityLogger::reattached($document, ['upload_mode' => $uploadMode]);

            try {
                $this->dispatchProcessOcr($document->id, $uploadMode === 'manual');
            } catch (\Throwable $e) {
                \Log::warning('ProcessOCR on re-attach failed', ['document_id' => $document->id, 'error' => $e->getMessage()]);
            }
                }

                $uploaded++;
                $detectedFolders[$orphanCategory] = true;
                $detectedProjects[$targetProject->project_number] = true;
                continue;
            }

            $familyMembers = $candidates->filter(
                static fn ($candidate) => DocumentFileVersioning::logicalFamilyKey((string) $candidate->file_name)
                    === DocumentFileVersioning::logicalFamilyKey($originalName)
            );
            if ($familyMembers->isNotEmpty()) {
                $survivorId = (int) ($familyMembers
                    ->sort(fn ($left, $right) => DocumentFileVersioning::compareFilenames(
                        (string) $right->file_name,
                        (string) $left->file_name
                    ))
                    ->first()
                    ->id);
                $survivor = Document::find($survivorId);
                if ($survivor === null) {
                    $failedUploads++;
                    continue;
                }

                if (! DocumentFileVersioning::isNewerFilename($originalName, (string) $survivor->file_name)) {
                    $skippedDuplicates++;
                    continue;
                }

                $replaced = app(DocumentFileReplacer::class)->replaceIncomingUpload(
                    $survivor,
                    $file,
                    $originalName,
                    $folderPath,
                    $disk,
                    [
                        'entity_id' => $targetEntity->id,
                        'project_id' => $targetProject->id,
                        'discipline' => $disciplineName,
                        'document_type' => $category,
                        'folder_locked' => $uploadMode === 'manual',
                    ],
                    $uploadMode === 'manual'
                );
                if (! $replaced) {
                    $failedUploads++;
                    continue;
                }

                $replacedExisting++;
                $detectedFolders[$category] = true;
                $detectedProjects[$targetProject->project_number] = true;
                continue;
            }

            $storedFileName = $originalName;
            try {
                $path = $file->storeAs($folderPath, $storedFileName, $disk);
            } catch (\Throwable $e) {
                Log::warning('Document upload failed: storage write exception', [
                    'disk' => $disk,
                    'original_name' => $originalName,
                    'target_path' => $folderPath . '/' . $storedFileName,
                    'error' => $e->getMessage(),
                ]);
                $failedUploads++;
                continue;
            }

            if (!is_string($path) || trim($path) === '') {
                Log::warning('Document upload failed: empty storage path returned', [
                    'disk' => $disk,
                    'original_name' => $originalName,
                    'target_path' => $folderPath . '/' . $storedFileName,
                ]);
                $failedUploads++;
                continue;
            }

            $document = Document::create([
                'entity_id'     => $targetEntity->id,
                'project_id'    => $targetProject->id,
                'discipline'    => $disciplineName,
                'document_type' => $category,
                'folder_locked' => $uploadMode === 'manual',
                'file_name'     => $storedFileName,
                'file_path'     => $path,
                'ocr_text'      => $extractedText,
                'modified_by_user_id' => Auth::id(),
            ]);
            // Seed Reference/Subject now (filename/Title text); AI vision upgrades after response.
            app(DocumentMetaService::class)->syncFromText($document, $extractedText, null, 'upload');
            UserActivityLogger::uploaded($document, ['upload_mode' => $uploadMode]);
            try {
                $this->dispatchProcessOcr($document->id, $uploadMode === 'manual');
            } catch (\Throwable $e) {
                \Log::warning('ProcessOCR on upload failed', ['document_id' => $document->id, 'error' => $e->getMessage()]);
            }
            $uploaded++;
            $detectedFolders[$category] = true;
            $detectedProjects[$targetProject->project_number] = true;
        }

        $parts = [];
        if ($uploaded > 0) {
            $parts[] = $uploaded === 1
                ? '1 file uploaded successfully.'
                : $uploaded.' files uploaded successfully.';
        }
        if ($replacedExisting > 0) {
            $parts[] = $replacedExisting === 1
                ? '1 existing document in this project was updated instead of creating a second copy.'
                : $replacedExisting.' existing documents in this project were updated instead of creating second copies.';
        }
        $msg = $parts !== [] ? implode(' ', $parts) : 'No new files were added.';
        if ($skippedDuplicates > 0) {
            $msg .= ' '.$skippedDuplicates.' duplicate file(s) were already uploaded and skipped.';
        }
        if ($failedUploads > 0) {
            $msg .= ' '.$failedUploads.' file(s) failed to upload to storage. Please check server logs and storage credentials.';
        }

        return back()->with('success', $msg);
    }

    protected function uploadedFileHash($file): ?string
    {
        $realPath = $file?->getRealPath();
        if (!$realPath || !is_file($realPath)) {
            return null;
        }
        $hash = @hash_file('sha256', $realPath);

        return is_string($hash) ? $hash : null;
    }

    protected function storedFileHash(string $path): ?string
    {
        $location = $this->resolveDocumentLocation($path);
        if ($location === null) {
            return null;
        }

        if ($location['source'] === 'disk') {
            $stream = Storage::disk($location['disk'])->readStream($location['path']);
            if ($stream === false || !is_resource($stream)) {
                return null;
            }
        } else {
            $stream = @fopen($location['path'], 'rb');
            if ($stream === false || !is_resource($stream)) {
                return null;
            }
        }

        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }

    public function search(Request $request)
    {
        $keyword = trim($request->keyword ?? '');
        $projectId = $request->project_id ? (int) $request->project_id : null;
        $entityId = $request->entity_id ? (int) $request->entity_id : null;
        $currentEntityId = $this->entityContext->getId(Auth::user());
        if ($entityId === null && $currentEntityId !== null) {
            $entityId = $currentEntityId;
        }
        $discipline = trim($request->discipline ?? '');
        $documentType = trim($request->document_type ?? '');
        $mainFolder = trim((string) $request->input('main_folder', ''));
        $filterName = trim((string) $request->input('filter_name', ''));
        $filterReference = trim((string) $request->input('filter_reference', ''));
        $filterRevision = trim((string) $request->input('filter_revision', ''));
        $filterSubject = trim((string) $request->input('filter_subject', ''));
        $filterFolder = trim((string) $request->input('filter_folder', ''));
        $filterProject = trim((string) $request->input('filter_project', ''));
        $sort = strtolower(trim((string) $request->input('sort', '')));
        $sortDir = strtolower(trim((string) $request->input('dir', 'asc'))) === 'desc' ? 'desc' : 'asc';
        $allowedSorts = [
            'name' => 'documents.file_name',
            'reference' => 'documents.reference_no',
            'revision' => 'documents.revision_no',
            'subject' => 'documents.subject',
            'folder' => 'documents.document_type',
            'project' => 'projects.project_number',
            'modified' => 'documents.updated_at',
            'modified_by' => 'users.name',
        ];
        $needsReviewOnly = $request->boolean('needs_review');
        $fromSidebar = (bool) $request->boolean('from_sidebar');
        $folderTree = DocumentFilenameParser::sidebarFolderTree();
        $needsProjectSelection = $fromSidebar
            && ($documentType !== '' || $mainFolder !== '')
            && (! $projectId || ! $entityId);
        $hasColumnFilters = $filterName !== ''
            || $filterReference !== ''
            || $filterRevision !== ''
            || $filterSubject !== ''
            || $filterFolder !== ''
            || $filterProject !== '';
        $hasSearchFilters = $keyword !== ''
            || $projectId
            || $entityId
            || $discipline !== ''
            || $documentType !== ''
            || $mainFolder !== ''
            || $hasColumnFilters
            || $needsReviewOnly;
        // Keep aliases tight so browsing one folder does not pull unrelated types.
        $documentTypeAliases = [
            'Method Statement' => ['Method Statement', 'Method Submittal'],
            'Shop Drawing' => ['Shop Drawing'],
            'Incoming Or Outgoing Letter' => ['Incoming Or Outgoing Letter'],
            'Monthly Report' => ['Monthly Report'],
            'Permit and NOC' => ['Permit and NOC', 'Permit', 'NOC'],
        ];
        $documentTypeFilters = [];
        if ($documentType !== '') {
            $documentTypeFilters = $documentTypeAliases[$documentType] ?? [$documentType];
        } elseif ($mainFolder !== '') {
            // Browse whole main category (e.g. all Financial Documents subfolders).
            $documentTypeFilters = array_values($folderTree[$mainFolder] ?? []);
            if ($documentTypeFilters === []) {
                $documentTypeFilters = ['__no_matching_subfolder__'];
            }
        }

        // Project options are loaded for all accessible projects so entity/project
        // entity/project dropdowns can filter client-side when the user switches entity
        // (otherwise only the initially selected entity's projects exist in the DOM).
        $projects = Project::query()
            ->orderBy('project_number');
        $entities = Entity::orderBy('name');
        $user = Auth::user();
        if (! $this->access->isAdmin($user)) {
            $entityIds = $this->access->accessibleEntityIds($user);
            $entities->whereIn('id', $entityIds);
            $projects->whereIn('entity_id', $entityIds);
        }
        if ($currentEntityId !== null) {
            $entities->where('id', $currentEntityId);
            $projects->where('entity_id', $currentEntityId);
        }

        // Sidebar browse: only show entities/projects that have documents in the selected folder.
        $presenceEntityIds = null;
        $presenceProjectIds = null;
        if ($fromSidebar && $documentTypeFilters !== []) {
            $presence = $this->access->entityAndProjectIdsWithDocuments(
                $user,
                $documentTypeFilters
            );
            $presenceEntityIds = $presence['entity_ids'];
            $presenceProjectIds = $presence['project_ids'];

            // Keep the current selection visible so the user can switch away from empty results.
            if ($entityId) {
                $presenceEntityIds[] = $entityId;
            }
            if ($projectId) {
                $presenceProjectIds[] = $projectId;
            }
            $presenceEntityIds = array_values(array_unique($presenceEntityIds));
            $presenceProjectIds = array_values(array_unique($presenceProjectIds));

            if ($presenceEntityIds !== []) {
                $entities->whereIn('id', $presenceEntityIds);
            } else {
                $entities->whereRaw('1 = 0');
            }
            if ($presenceProjectIds !== []) {
                $projects->whereIn('id', $presenceProjectIds);
            } else {
                $projects->whereRaw('1 = 0');
            }
        }

        $projects = $projects->get(['id', 'entity_id', 'project_number', 'project_name']);
        $entities = $entities->get(['id', 'name']);
        $fromMaster = Discipline::orderBy('name')->pluck('name');
        $fromDocuments = Document::whereNotNull('discipline')->where('discipline', '!=', '')
            ->distinct()->orderBy('discipline')->pluck('discipline');
        $disciplines = $fromMaster->merge($fromDocuments)->unique()->sort()->values();
        $documentTypes = Document::whereNotNull('document_type')->where('document_type', '!=', '')
            ->distinct()->orderBy('document_type')->pluck('document_type');

        // When browsing a main folder, limit the doc-type dropdown to that category's subfolders
        // that actually have documents for the selected entity/project (if any).
        if ($fromSidebar && $mainFolder !== '' && isset($folderTree[$mainFolder])) {
            $categoryTypes = $folderTree[$mainFolder];
            if ($entityId || $projectId) {
                $presenceTree = $this->access->filterFolderTreeByDocumentPresence(
                    $user,
                    [$mainFolder => $categoryTypes],
                    $entityId,
                    $projectId
                );
                $documentTypes = collect($presenceTree[$mainFolder] ?? []);
            } else {
                $documentTypes = collect($categoryTypes);
            }
        }

        $documents = null;
        $documentsLimited = false;
        if (!$needsProjectSelection && $hasSearchFilters) {
            if ($entityId && ! $this->access->canAccessEntity($user, $entityId)) {
                abort(403, 'You do not have access to this entity.');
            }
            if ($documentType !== '' && $entityId) {
                if ($mainFolder === '') {
                    $mainFolder = DocumentFilenameParser::mainFolderForDocumentType($documentType) ?? '';
                }
                if (! $this->access->canAccessFolder($user, $entityId, $mainFolder, $documentType)) {
                    abort(403, 'You do not have access to this folder.');
                }
            }
            if ($documentType === '' && $mainFolder !== '' && $entityId) {
                if (! $this->access->canAccessFolder($user, $entityId, $mainFolder, null)) {
                    abort(403, 'You do not have access to this folder.');
                }
            }

            $query = Document::with(['project', 'entity', 'modifiedBy']);
            $this->access->scopeAccessible($query, $user);

            if ($entityId) {
                $query->where('entity_id', $entityId);
            }
            if ($projectId) {
                $query->where('project_id', $projectId);
            }
            if ($discipline !== '') {
                $query->where('discipline', $discipline);
            }
            if (!empty($documentTypeFilters)) {
                DocumentFilenameParser::applyFolderTypeFilter($query, $documentTypeFilters);
            }

            if ($keyword !== '') {
                // Tokenize on whitespace so multi-word searches like "shop drawing pool"
                // require all words to appear (in any field), but each word is matched
                // as a substring (LIKE) so partial reference numbers still hit.
                $rawTokens = preg_split('/\s+/u', $keyword) ?: [];
                $tokens = [];
                foreach ($rawTokens as $rawToken) {
                    $rawToken = trim((string) $rawToken);
                    if ($rawToken === '') {
                        continue;
                    }
                    $tokens[] = $rawToken;
                }
                if (empty($tokens)) {
                    $tokens = [$keyword];
                }

                foreach ($tokens as $token) {
                    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $token) . '%';
                    $useFullText = $this->supportsOcrFullText();
                    $query->where(function ($q) use ($like, $token, $useFullText) {
                        if ($useFullText) {
                            $q->whereRaw(
                                'MATCH(ocr_text) AGAINST (? IN BOOLEAN MODE)',
                                [$this->toFullTextBooleanTerm($token)]
                            )->orWhereRaw('LOWER(ocr_text) LIKE LOWER(?)', [$like]);
                        } else {
                            $q->whereRaw('LOWER(ocr_text) LIKE LOWER(?)', [$like]);
                        }

                        $q->orWhereRaw('LOWER(file_name) LIKE LOWER(?)', [$like])
                          ->orWhereRaw('LOWER(document_type) LIKE LOWER(?)', [$like])
                          ->orWhereRaw('LOWER(COALESCE(discipline, \'\')) LIKE LOWER(?)', [$like])
                          ->orWhereHas('entity', fn ($eq) => $eq->whereRaw('LOWER(name) LIKE LOWER(?)', [$like]))
                          ->orWhereHas('project', fn ($pq) => $pq
                              ->whereRaw('LOWER(project_number) LIKE LOWER(?)', [$like])
                              ->orWhereRaw('LOWER(project_name) LIKE LOWER(?)', [$like])
                              ->orWhereRaw('LOWER(COALESCE(client_name, \'\')) LIKE LOWER(?)', [$like])
                              ->orWhereRaw('LOWER(COALESCE(consultant, \'\')) LIKE LOWER(?)', [$like])
                              ->orWhereRaw('LOWER(COALESCE(project_manager, \'\')) LIKE LOWER(?)', [$like])
                              ->orWhereRaw('LOWER(COALESCE(document_controller, \'\')) LIKE LOWER(?)', [$like]));
                    });
                }
            }

            if ($filterName !== '') {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filterName) . '%';
                $query->whereRaw('LOWER(file_name) LIKE LOWER(?)', [$like]);
            }
            if ($filterReference !== '') {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filterReference) . '%';
                $query->where(function ($q) use ($like) {
                    $q->whereRaw('LOWER(COALESCE(reference_no, \'\')) LIKE LOWER(?)', [$like])
                        ->orWhereRaw('LOWER(file_name) LIKE LOWER(?)', [$like]);
                });
            }
            if ($filterRevision !== '') {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filterRevision) . '%';
                $query->whereRaw('LOWER(COALESCE(revision_no, \'\')) LIKE LOWER(?)', [$like]);
            }
            if ($filterSubject !== '') {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filterSubject) . '%';
                $query->where(function ($q) use ($like) {
                    $q->whereRaw('LOWER(COALESCE(subject, \'\')) LIKE LOWER(?)', [$like])
                        ->orWhereRaw('LOWER(COALESCE(ocr_text, \'\')) LIKE LOWER(?)', [$like]);
                });
            }
            if ($filterFolder !== '') {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filterFolder) . '%';
                $query->whereRaw('LOWER(COALESCE(document_type, \'\')) LIKE LOWER(?)', [$like]);
            }
            if ($filterProject !== '') {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $filterProject) . '%';
                $query->whereHas('project', function ($pq) use ($like) {
                    $pq->whereRaw('LOWER(project_number) LIKE LOWER(?)', [$like])
                        ->orWhereRaw('LOWER(project_name) LIKE LOWER(?)', [$like]);
                });
            }
            if ($needsReviewOnly) {
                $query->where('needs_review', true);
            }

            $latestIds = DocumentFileVersioning::pickLatestDocumentIds(
                (clone $query)->toBase()->select(['id', 'file_name', 'project_id'])->cursor()
            );
            if ($latestIds !== []) {
                $query->whereIn('id', $latestIds);
            }

            if (isset($allowedSorts[$sort])) {
                if ($sort === 'project') {
                    $query->orderBy(
                        Project::query()
                            ->select('project_number')
                            ->whereColumn('projects.id', 'documents.project_id')
                            ->limit(1),
                        $sortDir
                    );
                } elseif ($sort === 'modified_by') {
                    $query->orderBy(
                        User::query()
                            ->select('name')
                            ->whereColumn('users.id', 'documents.modified_by_user_id')
                            ->limit(1),
                        $sortDir
                    );
                } else {
                    $query->orderBy($allowedSorts[$sort], $sortDir);
                }
                $query->orderByDesc('documents.id');
            } else {
                $query->orderByDesc('documents.updated_at')->orderByDesc('documents.id');
            }

            // Continuous list (no pagination). Cap protects Cloud memory on huge folders.
            $searchListLimit = 1000;
            $documents = $query
                ->select([
                    'documents.id',
                    'documents.entity_id',
                    'documents.project_id',
                    'documents.discipline',
                    'documents.document_type',
                    'documents.folder_locked',
                    'documents.file_name',
                    'documents.file_path',
                    'documents.reference_no',
                    'documents.revision_no',
                    'documents.subject',
                    'documents.meta_source',
                    'documents.meta_confidence',
                    'documents.needs_review',
                    'documents.meta_reviewed_at',
                    'documents.meta_reviewed_by',
                    'documents.modified_by_user_id',
                    'documents.created_at',
                    'documents.updated_at',
                    'documents.deleted_at',
                ])
                ->limit($searchListLimit + 1)
                ->get();
            $documentsLimited = $documents->count() > $searchListLimit;
            if ($documentsLimited) {
                $documents = $documents->take($searchListLimit)->values();
            }
            $collection = $documents;
            $familyCounts = DocumentFileVersioning::familyCountsForDocuments($collection);
            $missingModifierIds = $collection
                ->filter(fn (Document $document) => $document->modified_by_user_id === null)
                ->pluck('id');

            $activityUsers = collect();
            if ($missingModifierIds->isNotEmpty()) {
                $activityUsers = UserActivity::query()
                    ->whereIn('document_id', $missingModifierIds)
                    ->whereIn('action', [
                        UserActivity::ACTION_UPLOADED,
                        UserActivity::ACTION_REPLACED,
                        UserActivity::ACTION_REATTACHED,
                    ])
                    ->with('user:id,name,username')
                    ->orderByDesc('created_at')
                    ->get()
                    ->groupBy('document_id')
                    ->map(fn ($group) => $group->first()?->user);
            }

            $collection->transform(function (Document $document) use ($activityUsers, $familyCounts) {
                // Avoid Storage::exists / R2 HEAD per row — that hangs Search behind Cloud's proxy.
                // Non-empty file_path = show as available; view/download still resolve for real.
                $path = ltrim(str_replace('\\', '/', (string) $document->file_path), '/');
                $document->file_available = $path !== '';

                if ($document->modifiedBy === null && $activityUsers->has($document->id)) {
                    $document->setRelation('modifiedBy', $activityUsers->get($document->id));
                }

                $familyKey = ((int) $document->project_id).'|'.DocumentFileVersioning::logicalFamilyKey((string) $document->file_name);
                $document->older_versions_count = max(0, ($familyCounts[$familyKey] ?? 1) - 1);

                return $document;
            });

            // Light filename seed only (no vision/ProcessOCR here — that caused Search 500/OOM).
            $backfilled = 0;
            foreach ($collection as $document) {
                if ($backfilled >= 5) {
                    break;
                }
                try {
                    if ($document->metaIsManuallyReviewed()) {
                        continue;
                    }
                    $subject = trim((string) ($document->subject ?? ''));
                    if ($subject !== '' && $subject !== '—'
                        && ! DocumentFilenameParser::isUnusableSubject($subject)) {
                        continue;
                    }
                    if (! preg_match('/\.pdf$/i', (string) $document->file_name)) {
                        continue;
                    }

                    $parsed = DocumentFilenameParser::extractReferenceAndSubject(
                        null,
                        (string) $document->file_name
                    );
                    $seedSubject = trim((string) ($parsed['subject'] ?? ''));
                    $seedRef = trim((string) ($parsed['reference_no'] ?? ''));
                    if ($seedSubject === '' || $seedSubject === '—'
                        || DocumentFilenameParser::isUnusableSubject($seedSubject)) {
                        continue;
                    }

                    $updates = [
                        'subject' => mb_substr($seedSubject, 0, 1000),
                        'needs_review' => false,
                    ];
                    if ($seedRef !== '' && $seedRef !== '—') {
                        $updates['reference_no'] = mb_substr($seedRef, 0, 255);
                    }
                    Document::whereKey($document->id)->update($updates);
                    $document->subject = $updates['subject'];
                    if (isset($updates['reference_no'])) {
                        $document->reference_no = $updates['reference_no'];
                    }
                    $document->needs_review = false;
                    $backfilled++;
                } catch (\Throwable $e) {
                    \Log::warning('Search subject seed failed', [
                        'document_id' => $document->id ?? null,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $totalDocuments = Document::count();
        $documentsWithoutOcr = Document::where(function ($q) {
            $q->whereNull('ocr_text')->orWhere('ocr_text', '');
        })->count();
        $needsReviewCountQuery = Document::query()->where('needs_review', true);
        $this->access->scopeAccessible($needsReviewCountQuery, $user);
        if ($currentEntityId !== null) {
            $needsReviewCountQuery->where('entity_id', $currentEntityId);
        }
        $needsReviewCount = $needsReviewCountQuery->count();
        $allDocumentTypes = DocumentFilenameParser::allDocumentTypes();

        $bulkEntities = Entity::query()->orderBy('name');
        $bulkProjects = Project::query()->orderBy('project_number');
        if (! $this->access->isAdmin($user)) {
            $bulkEntityIds = $this->access->accessibleEntityIds($user);
            $bulkEntities->whereIn('id', $bulkEntityIds);
            $bulkProjects->whereIn('entity_id', $bulkEntityIds);
        }
        if ($currentEntityId !== null) {
            $bulkEntities->where('id', $currentEntityId);
            $bulkProjects->where('entity_id', $currentEntityId);
        }
        $bulkEntities = $bulkEntities->get(['id', 'name']);
        $bulkProjects = $bulkProjects->get(['id', 'entity_id', 'project_number', 'project_name']);

        return view('documents.search', compact(
            'documents', 'documentsLimited', 'keyword', 'projects', 'entities',
            'disciplines', 'documentTypes', 'totalDocuments', 'documentsWithoutOcr',
            'fromSidebar', 'needsProjectSelection', 'currentEntityId', 'entityId',
            'bulkEntities', 'bulkProjects', 'needsReviewCount', 'needsReviewOnly',
            'allDocumentTypes'
        ));
    }

    /**
     * Confirm or correct reference / revision / subject / folder after upload.
     */
    public function updateMeta(Request $request, int $id)
    {
        $document = Document::find($id);
        $this->authorizeDocument($document);

        $allowedTypes = DocumentFilenameParser::allDocumentTypes();
        $data = $request->validate([
            'reference_no' => ['nullable', 'string', 'max:255'],
            'revision_no' => ['nullable', 'string', 'max:16'],
            'subject' => ['nullable', 'string', 'max:1000'],
            'document_type' => ['nullable', 'string', Rule::in($allowedTypes)],
        ]);

        $saved = app(DocumentMetaService::class)->applyManualMeta(
            $document,
            $data,
            Auth::id()
        );

        return response()->json([
            'ok' => true,
            'reference_no' => $saved['reference_no'],
            'revision_no' => $saved['revision_no'],
            'subject' => $saved['subject'],
            'document_type' => $saved['document_type'],
            'display_folder' => $document->fresh()->display_folder,
            'needs_review' => false,
        ]);
    }

    public function edit(Request $request, int $id)
    {
        $document = Document::with(['project', 'entity'])->find($id);

        if (! $document) {
            abort(404, 'Document not found.');
        }

        $this->authorizeDocument($document);

        $fileAvailable = $this->resolveDocumentLocation((string) $document->file_path) !== null;
        $previewUrl = $fileAvailable ? DocumentPreviewUrl::inlineUrl($document) : null;
        $fileSizeBytes = $fileAvailable ? DocumentPreviewUrl::fileSizeBytes($document) : null;

        $isPdf = strtolower(pathinfo($document->file_name, PATHINFO_EXTENSION)) === 'pdf';

        $onlyOffice = app(OnlyOfficeService::class);
        $onlyOfficeServerUrl = $onlyOffice->serverUrl();
        $onlyOfficeReachable = $onlyOffice->isEnabled() && $onlyOffice->isReachable();
        // OnlyOffice PDF editing is unreliable on many files; PDFs use download → edit → save-version instead.
        $onlyOfficeEnabled = $onlyOfficeReachable
            && $fileAvailable
            && ! $isPdf
            && $onlyOffice->supportsFile($document->file_name);
        $onlyOfficeConfig = $onlyOfficeEnabled
            ? $onlyOffice->editorConfig($document, $request->user())
            : null;
        $nextVersionName = DocumentFileVersioning::buildNextEditVersionFilename(
            $document->file_name,
            (int) $document->project_id,
            (string) ($document->document_type ?: 'Other')
        );

        return view('documents.edit', [
            'document' => $document,
            'fileAvailable' => $fileAvailable,
            'isPdf' => $isPdf,
            'previewUrl' => $previewUrl,
            'downloadUrl' => route('documents.download', ['id' => $document->id]),
            'fileSizeMb' => $fileSizeBytes !== null ? round($fileSizeBytes / 1024 / 1024, 1) : null,
            'onlyOfficeEnabled' => $onlyOfficeEnabled,
            'onlyOfficeReachable' => $onlyOfficeReachable,
            'onlyOfficeConfigured' => $onlyOffice->isEnabled(),
            'onlyOfficeServerUrl' => $onlyOfficeServerUrl,
            'onlyOfficeConfig' => $onlyOfficeConfig,
            'nextVersionName' => $nextVersionName,
            'pdfEditorUrl' => route('documents.download', ['id' => $document->id]),
        ]);
    }

    public function versionSaveStatus(int $id)
    {
        $document = Document::find($id);
        if ($document === null) {
            abort(404);
        }

        $this->authorizeDocument($document);

        $payload = \Illuminate\Support\Facades\Cache::get('doc_version_saved_from_'.$id);
        if (! is_array($payload)) {
            return response()->json(['saved' => false]);
        }

        return response()->json([
            'saved' => true,
            'new_document_id' => (int) ($payload['new_document_id'] ?? 0),
            'new_file_name' => (string) ($payload['new_file_name'] ?? ''),
        ]);
    }

    public function versions(Request $request, int $id)
    {
        $document = Document::query()->find($id);

        if ($document === null) {
            abort(404, 'Document not found.');
        }

        $this->authorizeDocument($document);

        $user = $request->user();
        $olderVersions = DocumentFileVersioning::versionFamilyDocuments($document)
            ->filter(fn (Document $row) => (int) $row->id !== (int) $document->id)
            ->filter(fn (Document $row) => $this->access->canAccessDocument($user, $row))
            ->sort(fn (Document $left, Document $right) => DocumentFileVersioning::compareFilenames(
                (string) $right->file_name,
                (string) $left->file_name
            ))
            ->values()
            ->map(function (Document $row) {
                $available = $this->resolveDocumentLocation((string) $row->file_path) !== null;

                return [
                    'id' => $row->id,
                    'file_name' => $row->file_name,
                    'updated_at' => format_model_datetime($row, 'updated_at'),
                    'file_available' => $available,
                    'view_url' => $available ? route('documents.view', ['id' => $row->id]) : null,
                    'download_url' => $available ? route('documents.download', ['id' => $row->id]) : null,
                    'promote_url' => route('documents.promote-version', ['id' => $row->id]),
                ];
            });

        return response()->json([
            'current' => [
                'id' => $document->id,
                'file_name' => $document->file_name,
                'is_latest' => DocumentFileVersioning::isLatestInFamily($document),
            ],
            'older_versions' => $olderVersions,
        ]);
    }

    public function promoteVersion(Request $request, int $id)
    {
        $document = Document::query()->find($id);

        if ($document === null) {
            abort(404, 'Document not found.');
        }

        $this->authorizeDocument($document);

        if (DocumentFileVersioning::isLatestInFamily($document)) {
            return response()->json([
                'success' => true,
                'document_id' => $document->id,
                'file_name' => $document->file_name,
                'message' => 'This version is already the latest.',
            ]);
        }

        try {
            $promoted = (new DocumentVersionPromoter)->promoteAsLatest($document);
        } catch (\Throwable $e) {
            Log::warning('Document version promote failed', [
                'document_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Could not set this version as latest. Please try again.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'document_id' => $promoted->id,
            'file_name' => $promoted->file_name,
            'message' => 'This version is now the latest.',
        ]);
    }

    /**
     * Overwrite the stored file in place (same document row). Used when OnlyOffice
     * auto-save is unavailable or the user uploads an edited Excel/Word file.
     */
    public function overwrite(Request $request, int $id, DocumentFileReplacer $replacer)
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $document = Document::find($id);

        if (! $document) {
            abort(404, 'Document not found.');
        }

        $this->authorizeDocument($document);

        $maxFileMb = max(1, (int) env('DOC_UPLOAD_MAX_FILE_MB', 1024));
        $maxFileKb = $maxFileMb * 1024;

        $request->validate([
            'file' => [
                'required',
                'file',
                'max:'.$maxFileKb,
                function (string $attribute, mixed $value, \Closure $fail) use ($document): void {
                    if (! $value instanceof UploadedFile) {
                        $fail('Invalid file upload.');

                        return;
                    }

                    $allowed = ['pdf', 'doc', 'docx', 'xls', 'xlsx'];
                    $originalExt = strtolower((string) $value->getClientOriginalExtension());
                    $guessedExt = strtolower((string) $value->guessExtension());
                    $currentExt = strtolower(pathinfo((string) $document->file_name, PATHINFO_EXTENSION));

                    if (! in_array($originalExt, $allowed, true) && ! in_array($guessedExt, $allowed, true)) {
                        $fail('The file must be one of: pdf, doc, docx, xls, xlsx.');

                        return;
                    }

                    if ($currentExt !== '' && $originalExt !== '' && $originalExt !== $currentExt) {
                        $fail('Please upload a .'.$currentExt.' file to replace this document.');
                    }
                },
            ],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        try {
            $replacer->replace($document, $file);
            $document->refresh();
        } catch (\Throwable $e) {
            Log::warning('Document overwrite failed', [
                'document_id' => $id,
                'error' => $e->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()
                ->withErrors(['file' => $e->getMessage()])
                ->withInput();
        }

        $returnUrl = $request->input('return_url');
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'document_id' => $document->id,
                'file_name' => $document->file_name,
                'message' => 'Changes saved to '.$document->file_name,
            ]);
        }

        if (is_string($returnUrl) && $returnUrl !== '' && str_starts_with($returnUrl, url('/'))) {
            return redirect($returnUrl)->with('success', 'Changes saved to '.$document->file_name);
        }

        return redirect()
            ->route('documents.edit', ['id' => $document->id])
            ->with('success', 'Changes saved to '.$document->file_name);
    }

    /**
     * Save uploaded edits as a new version (V1, V2, …). Prior versions are kept.
     */
    public function replace(Request $request, int $id)
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $document = Document::find($id);

        if (! $document) {
            abort(404, 'Document not found.');
        }

        $this->authorizeDocument($document);

        $maxFileMb = max(1, (int) env('DOC_UPLOAD_MAX_FILE_MB', 1024));
        $maxFileKb = $maxFileMb * 1024;

        $request->validate([
            'file' => [
                'required',
                'file',
                'max:'.$maxFileKb,
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        $fail('Invalid file upload.');

                        return;
                    }

                    $allowed = ['pdf', 'doc', 'docx', 'xls', 'xlsx'];
                    $originalExt = strtolower((string) $value->getClientOriginalExtension());
                    $guessedExt = strtolower((string) $value->guessExtension());

                    if (in_array($originalExt, $allowed, true) || in_array($guessedExt, $allowed, true)) {
                        return;
                    }

                    $fail('The file must be one of: pdf, doc, docx, xls, xlsx.');
                },
            ],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        try {
            $newDocument = (new DocumentVersionSaver)->saveFromUpload($document, $file);
        } catch (\Throwable $e) {
            Log::warning('Document version save failed', [
                'document_id' => $id,
                'error' => $e->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()
                ->withErrors(['file' => $e->getMessage()])
                ->withInput();
        }

        $returnUrl = $request->input('return_url');
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'new_document_id' => $newDocument->id,
                'new_file_name' => $newDocument->file_name,
                'message' => 'Saved as '.$newDocument->file_name,
            ]);
        }

        if (is_string($returnUrl) && $returnUrl !== '' && str_starts_with($returnUrl, url('/'))) {
            return redirect($returnUrl)->with('success', 'Saved as '.$newDocument->file_name.'. Search text will refresh after OCR completes.');
        }

        return redirect()
            ->route('documents.edit', ['id' => $newDocument->id])
            ->with('success', 'Saved as '.$newDocument->file_name.'. Search text will refresh after OCR completes.');
    }

    public function download(int $id)
    {
        $document = Document::find($id);

        if (!$document) {
            Log::warning('Document download failed: missing database row', [
                'document_id' => $id,
                'url' => request()->fullUrl(),
                'host' => request()->getHost(),
            ]);
            abort(404, 'Document not found. Use Search to find a file and click Download from the result.');
        }

        $this->authorizeDocument($document);

        $path = (string) $document->file_path;
        $location = $this->resolveDocumentLocation($path);

        if ($location === null) {
            Log::warning('Document download failed: file path not found', [
                'document_id' => $id,
                'stored_path' => $path,
                'url' => request()->fullUrl(),
                'host' => request()->getHost(),
            ]);
            abort(404, 'File not found on disk: ' . $path);
        }

        $mimeType = $this->detectMimeType($location, $document->file_name);
        if ($location['source'] === 'disk') {
            return Storage::disk($location['disk'])->download($location['path'], $document->file_name, [
                'Content-Type' => $mimeType,
            ]);
        }

        return response()->download($location['path'], $document->file_name, [
            'Content-Type' => $mimeType,
        ]);
    }

    /** Serve file with inline disposition where browser supports preview. */
    public function previewUrl(int $id)
    {
        $document = Document::find($id);

        if (! $document) {
            abort(404, 'Document not found.');
        }

        $this->authorizeDocument($document);

        if ($this->resolveDocumentLocation((string) $document->file_path) === null) {
            abort(404, 'File not found on disk.');
        }

        $url = DocumentPreviewUrl::inlineUrl($document);
        if ($url === null) {
            abort(404, 'Preview unavailable.');
        }

        return response()->json(['url' => $url]);
    }

    /** Serve file with inline disposition where browser supports preview. */
    public function viewPdf(int $id)
    {
        $document = Document::with(['entity', 'project'])->find($id);

        if (!$document) {
            Log::warning('Document view failed: missing database row', [
                'document_id' => $id,
                'url' => request()->fullUrl(),
                'host' => request()->getHost(),
            ]);
            abort(404, 'Document not found.');
        }

        $this->authorizeDocument($document);

        $path = (string) $document->file_path;
        $location = $this->resolveDocumentLocation($path);

        if ($location === null) {
            Log::warning('Document view failed: file path not found', [
                'document_id' => $id,
                'stored_path' => $path,
                'url' => request()->fullUrl(),
                'host' => request()->getHost(),
            ]);
            abort(404, 'File not found on disk: ' . $path);
        }

        // Excel/Word: never redirect to a raw R2 URL. Edge opens Office Online, and
        // "Edit a copy" saves to OneDrive/SharePoint — not the DMS.
        if (
            DocumentPreviewUrl::isOfficeFile((string) $document->file_name)
            && ! request()->boolean('raw')
            && ! request()->boolean('download')
        ) {
            $readOnlyViewerUrl = DocumentPreviewUrl::microsoftReadOnlyViewerUrl($document);

            return view('documents.office-open', [
                'document' => $document,
                'readOnlyViewerUrl' => $readOnlyViewerUrl,
                'editUrl' => route('documents.edit', [
                    'id' => $document->id,
                    'return_url' => request()->headers->get('referer') ?: route('documents.search'),
                ]),
                'downloadUrl' => route('documents.download', ['id' => $document->id]),
            ]);
        }

        $presigned = DocumentPreviewUrl::presignedRedirectUrl($document);
        if ($presigned !== null && ! request()->boolean('proxy')) {
            return redirect()->away($presigned);
        }

        $mimeType = $this->detectMimeType($location, $document->file_name);
        if ($location['source'] === 'disk') {
            return Storage::disk($location['disk'])->response(
                $location['path'],
                $document->file_name,
                ['Content-Type' => $mimeType],
                'inline'
            );
        }

        return response()->file(
            $location['path'],
            ['Content-Type' => $mimeType]
        );
    }

    public function destroy(int $id, DocumentDeletionService $deletions)
    {
        $document = Document::find($id);

        if (!$document) {
            return back()->with('success', 'File not found');
        }

        $this->authorizeDocument($document);

        $deletions->delete($document);

        return back()->with('success', 'File moved to Trash. You can restore it from Trash or the Activity Log.');
    }

    public function restore(int $id, DocumentDeletionService $deletions)
    {
        $document = Document::onlyTrashed()->find($id);

        if (! $document) {
            return back()->withErrors(['restore' => 'Deleted file not found.']);
        }

        $this->authorizeDocument($document);
        $deletions->restore($document);

        return back()->with('success', 'File restored successfully.');
    }

    protected function shareErrorResponse(Request $request, int $id, string $message, ?Document $document = null)
    {
        return back()
            ->withErrors(['share_email_' . $id => $message])
            ->withInput($request->only('email', 'message'))
            ->with('share_context', [
                'id' => $id,
                'file_name' => $document?->file_name ?? 'Document',
                'project_number' => $document?->project?->project_number ?? '',
            ]);
    }

    public function shareEmailSuggestions(Request $request, MicrosoftGraphPeopleService $people)
    {
        $query = trim((string) $request->query('q', ''));
        if ($query === '') {
            return response()->json(['suggestions' => [], 'hint' => null]);
        }

        $user = $request->user();
        if ($user === null) {
            return response()->json(['suggestions' => []], 401);
        }

        return response()->json($people->searchWithMeta($user, $query));
    }

    public function share(Request $request, int $id, MicrosoftGraphMailService $graphMail)
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $email = strtolower(trim((string) $validated['email']));
        $personalMessage = trim((string) ($validated['message'] ?? ''));

        if (! CompanyEmailDomain::allows($email)) {
            return $this->shareErrorResponse(
                $request,
                $id,
                CompanyEmailDomain::shareMessage()
            );
        }

        $sender = $request->user();
        if ($sender === null) {
            abort(403);
        }

        if (! $graphMail->canSendAsUser($sender)) {
            return redirect()->route('login.microsoft.mail')->withErrors([
                'share_email_' . $id => 'Allow Microsoft mail access first, then try Share again.',
            ]);
        }

        $document = Document::with(['entity', 'project'])->find($id);
        if (!$document) {
            return $this->shareErrorResponse($request, $id, 'Document not found.');
        }

        $this->authorizeDocument($document);

        $path = (string) $document->file_path;
        $location = $this->resolveDocumentLocation($path);
        if ($location === null) {
            return $this->shareErrorResponse($request, $id, 'File not found in storage.', $document);
        }

        try {
            $meta = DocumentMetaService::displayFor($document);
            $referenceNo = $meta['reference_no'] ?? null;
            $documentSubject = $meta['subject'] ?? null;
            $projectNumber = (string) ($document->project?->project_number ?? '');
            $projectName = (string) ($document->project?->project_name ?? '');
            $entityName = (string) ($document->entity?->name ?? '');
            $folderLabel = DocumentFilenameParser::folderDisplayLabel($document->document_type, $document->file_name, $document->ocr_text, (bool) $document->folder_locked);

            $fromAddress = (string) $sender->email;
            $fromName = (string) ($sender->name ?: $sender->username ?: $sender->email);
            $subject = SharedDocumentMailBuilder::subject($document->file_name, $referenceNo, $projectNumber);

            SendSharedDocumentEmail::dispatchSync(
                documentId: $id,
                senderUserId: $sender->id,
                recipient: $email,
                subject: $subject,
                fileName: $document->file_name,
                fromAddress: $fromAddress,
                fromName: $fromName,
                mailData: [
                    'referenceNo' => $referenceNo,
                    'documentSubject' => $documentSubject,
                    'projectNumber' => $projectNumber,
                    'projectName' => $projectName,
                    'entityName' => $entityName,
                    'folderLabel' => $folderLabel,
                    'personalMessage' => $personalMessage,
                ]
            );

            UserActivityLogger::shared($document, [
                'shared_by' => $fromName,
                'shared_by_email' => $fromAddress,
                'shared_to' => $email,
                'share_message' => $personalMessage !== '' ? $personalMessage : null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Document share failed', [
                'document_id' => $id,
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            $message = config('app.debug')
                ? 'Could not send email: '.$e->getMessage()
                : 'Could not send email. Check mail settings and try again.';

            return $this->shareErrorResponse($request, $id, $message, $document);
        }

        return back()->with('success', 'Email sent successfully.');
    }

    protected function detectMimeType(array $location, string $fileName): string
    {
        try {
            if (($location['source'] ?? '') === 'disk') {
                $mime = Storage::disk($location['disk'])->mimeType($location['path']);
                if (is_string($mime) && trim($mime) !== '') {
                    return $mime;
                }
            } elseif (($location['source'] ?? '') === 'file') {
                $mime = @mime_content_type($location['path']);
                if (is_string($mime) && trim($mime) !== '') {
                    return $mime;
                }
            }
        } catch (\Throwable $e) {
            Log::debug('Mime type detect failed', ['error' => $e->getMessage(), 'file_name' => $fileName]);
        }

        return match (strtolower(pathinfo($fileName, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/octet-stream',
        };
    }

    /**
     * Resolve a document path across the configured disk and legacy local paths.
     *
     * @return array{source:'disk',disk:string,path:string}|array{source:'file',path:string}|null
     */
    protected function resolveDocumentLocation(string $path): ?array
    {
        return DocumentLocationResolver::resolve($path);
    }

    /**
     * Always OCR in-process so scanned MIR/IR subjects are stored without a queue worker.
     * Manual uploads set $preserveFolder so OCR text is stored but the chosen folder is kept.
     */
    protected function dispatchProcessOcr(int $documentId, bool $preserveFolder = false): void
    {
        if ((string) config('queue.default') === 'sync') {
            (new ProcessOCR($documentId, $preserveFolder))->handle();

            return;
        }

        dispatch(function () use ($documentId, $preserveFolder) {
            try {
                (new ProcessOCR($documentId, $preserveFolder))->handle();
            } catch (\Throwable $e) {
                \Log::warning('ProcessOCR afterResponse failed', [
                    'document_id' => $documentId,
                    'error' => $e->getMessage(),
                ]);
            }
        })->afterResponse();
    }

    /**
     * Vision AI: extract Reference + Subject (Description/Title) from a page-1 form image.
     */
    public function extractFormFields(Request $request, FormFieldVisionExtractor $vision)
    {
        if (! $vision->enabled()) {
            return response()->json([
                'ok' => false,
                'enabled' => false,
                'message' => 'Vision AI is not configured (set OPENAI_API_KEY).',
            ], 503);
        }

        $data = $request->validate([
            'image' => ['required', 'string', 'min:100', 'max:9000000'],
            'mime' => ['nullable', 'string', 'max:40'],
            'document_id' => ['nullable', 'integer', 'min:1'],
            'page_text' => ['nullable', 'string', 'max:20000'],
        ]);

        if (! empty($data['document_id'])) {
            $document = Document::find((int) $data['document_id']);
            $this->authorizeDocument($document);
        }

        $pageTextHint = trim((string) ($data['page_text'] ?? ''));
        $result = $vision->extractFromImageBase64(
            (string) $data['image'],
            (string) ($data['mime'] ?? 'image/jpeg'),
            $pageTextHint !== '' ? $pageTextHint : null
        );

        if ($result === null) {
            return response()->json([
                'ok' => false,
                'enabled' => true,
                'message' => 'Could not read form fields from the page image.',
            ], 422);
        }

        if (! empty($data['document_id'])) {
            $document = Document::find((int) $data['document_id']);
            if ($document) {
                $synced = app(DocumentMetaService::class)->syncFromAiResult($document, $result);
                if (! $document->folder_locked && ! empty($synced['folder'])) {
                    $document->document_type = $synced['folder'];
                    $document->save();
                }
                $result['reference_no'] = $synced['reference_no'];
                $result['subject'] = $synced['subject'];
            }
        }

        return response()->json([
            'ok' => true,
            'enabled' => true,
            'folder' => $result['folder'] ?? '—',
            'reference_no' => $result['reference_no'],
            'subject' => $result['subject'],
            'ocr_text' => $result['ocr_text'],
        ]);
    }

    /**
     * Store browser-side OCR text (Laravel Cloud has no Tesseract binary).
     */
    public function storeOcrText(Request $request, int $id)
    {
        $document = Document::find($id);
        $this->authorizeDocument($document);

        $data = $request->validate([
            'ocr_text' => ['required', 'string', 'min:20', 'max:200000'],
        ]);

        $text = trim((string) $data['ocr_text']);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]+/', ' ', $text) ?? $text;
        if (mb_strlen($text) > 50000) {
            $text = mb_substr($text, 0, 50000);
        }

        $existing = trim((string) ($document->ocr_text ?? ''));
        $existingDisplay = DocumentMetaService::displayFor($document);
        $newMeta = DocumentFilenameParser::extractReferenceAndSubject($text, (string) $document->file_name);
        $newHasSubject = isset($newMeta['subject']) && $newMeta['subject'] !== '' && $newMeta['subject'] !== '—';
        $existingHasSubject = ($existingDisplay['subject'] ?? '—') !== '—';
        // Keep richer OCR when a weaker re-read would wipe a good Subject.
        if ($existing !== '' && $existingHasSubject && ! $newHasSubject && mb_strlen($existing) >= mb_strlen($text)) {
            $text = $existing;
        }

        // Browser OCR must not overwrite AI/manual reference + subject.
        if ($document->metaLocksAutoMeta()) {
            $document->ocr_text = $text;
            $document->save();

            return response()->json([
                'ok' => true,
                'reference_no' => $document->reference_no ?: '—',
                'revision_no' => $document->revision_no ?: '—',
                'subject' => $document->subject ?: '—',
                'folder' => (string) ($document->document_type ?: '—'),
                'meta_locked' => true,
            ]);
        }

        $meta = app(DocumentMetaService::class)->syncFromText($document, $text, null, 'ocr');
        $folder = (string) $document->document_type;
        if (! $document->folder_locked) {
            $classified = DocumentFilenameParser::classifyForAutomation((string) $document->file_name, $text);
            $next = (string) ($classified['document_category'] ?? '');
            if ($next !== '' && $next !== 'Other') {
                $folder = $next;
                if ($folder !== (string) $document->document_type) {
                    $document->document_type = $folder;
                    $document->save();
                }
            }
        }

        return response()->json([
            'ok' => true,
            'reference_no' => $meta['reference_no'] ?? '—',
            'revision_no' => $meta['revision_no'] ?? '—',
            'subject' => $meta['subject'] ?? '—',
            'folder' => $folder !== '' ? $folder : '—',
        ]);
    }

    protected function supportsOcrFullText(): bool
    {
        return in_array(Document::query()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Build a MySQL BOOLEAN MODE term for keyword search.
     */
    protected function toFullTextBooleanTerm(string $token): string
    {
        $clean = preg_replace('/[^\p{L}\p{N}\-_]+/u', '', $token) ?? '';
        $clean = trim($clean);
        if ($clean === '') {
            return '""';
        }

        return '+'.$clean.'*';
    }

    /**
     * Auto Upload: the first page chooses the folder. The filename is not used.
     *
     * @param  array<int, string>  $validSubfolders
     */
    protected function predictUploadCategory($file, string $originalName, array $validSubfolders, ?string $extractedText = null): string
    {
        $ocr = $extractedText;
        if ($ocr === null) {
            $ocr = $this->extractUploadTextForClassification($file, $originalName);
        }
        if (! is_string($ocr) || trim($ocr) === '') {
            return 'Other';
        }
        $result = DocumentFilenameParser::classifyForAutomation($originalName, $ocr);
        $predicted = trim((string) ($result['document_category'] ?? 'Other'));
        if ($predicted === '' || ! in_array($predicted, $validSubfolders, true)) {
            return 'Other';
        }

        return $predicted;
    }

    protected function extractUploadTextForClassification($file, string $originalName): ?string
    {
        $path = is_object($file) && method_exists($file, 'getRealPath') ? $file->getRealPath() : null;
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return null;
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'docx', 'xlsx', 'doc', 'xls'], true)) {
            return null;
        }

        try {
            $text = $ext === 'pdf'
                ? trim(app(PdfFirstPageOcrService::class)->extractTextForClassification($path))
                : trim(app(OfficeDocumentTextExtractionService::class)->extractText($path, $ext));

            return $text !== '' ? $text : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}