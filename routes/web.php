<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentBulkController;
use App\Http\Controllers\DocumentDirectUploadController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EntityWorkspaceController;
use App\Http\Controllers\EntityController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\SummaryDashboardController;
use App\Http\Controllers\DisciplineController;
use App\Http\Controllers\FolderController;
use App\Http\Controllers\UserActivityController;
use App\Http\Controllers\UserAccessController;
use App\Http\Controllers\OnlyOfficeController;
use App\Http\Controllers\DocumentTrashController;

Route::get('/', function () {
    return auth()->check() ? redirect()->route('dashboard') : redirect()->route('login');
})->name('home');

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth'])
    ->name('dashboard');

Route::middleware(['auth'])->group(function () {
    Route::post('/dashboard/sector', [DashboardController::class, 'selectSector'])->name('dashboard.sector');
    Route::post('/dashboard/sector/clear', [DashboardController::class, 'clearSector'])->name('dashboard.sector.clear');
    Route::post('/entities/{entity}/enter', [EntityWorkspaceController::class, 'enter'])->name('entities.enter');
    Route::post('/workspace/exit', [EntityWorkspaceController::class, 'exit'])->name('workspace.exit');
});

Route::middleware(['auth', 'entity.require'])->group(function () {
    Route::get('/workspace', [EntityWorkspaceController::class, 'show'])->name('workspace');

    Route::get('/summary-dashboard', [SummaryDashboardController::class, 'index'])->name('summary-dashboard');
    Route::get('/summary-dashboard/download', [SummaryDashboardController::class, 'download'])->name('summary-dashboard.download');
});

Route::get('/documents/{id}/office-source', [OnlyOfficeController::class, 'source'])->name('documents.office-source')->where('id', '[0-9]+');
Route::post('/onlyoffice/callback/{id}', [OnlyOfficeController::class, 'callback'])->name('onlyoffice.callback')->where('id', '[0-9]+');

Route::middleware('auth')->group(function () {

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::middleware('role:Admin')->group(function () {
        Route::resource('entities', EntityController::class)->except(['destroy']);
        Route::delete('/entities/{entity}', [EntityController::class, 'destroy'])->name('entities.destroy');

        // Register list/create/store before {project} routes so /projects/create is never captured as an ID.
        Route::middleware('entity.require')->group(function () {
            Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
            Route::get('/projects/create', [ProjectController::class, 'create'])->name('projects.create');
            Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
        });

        Route::get('/projects/{project}/edit', [ProjectController::class, 'edit'])->name('projects.edit')->whereNumber('project');
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update')->whereNumber('project');
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy')->whereNumber('project');

        Route::resource('disciplines', DisciplineController::class)->except(['show']);
        Route::get('/user-activities', [UserActivityController::class, 'index'])->name('user-activities.index');
    });

    Route::middleware('role:Admin')->prefix('admin')->group(function () {
        Route::get('/user-access', [UserAccessController::class, 'index'])->name('user-access.index');
        Route::get('/user-access/create', [UserAccessController::class, 'create'])->name('user-access.create');
        Route::post('/user-access', [UserAccessController::class, 'store'])->name('user-access.store');
        Route::get('/user-access/{user}/edit', [UserAccessController::class, 'edit'])->name('user-access.edit');
        Route::put('/user-access/{user}', [UserAccessController::class, 'update'])->name('user-access.update');

        Route::get('/folders', [FolderController::class, 'index'])->name('folders.index');
        Route::get('/folders/create', [FolderController::class, 'create'])->name('folders.create');
        Route::post('/folders', [FolderController::class, 'store'])->name('folders.store');
        Route::get('/folders/{folder}/edit', [FolderController::class, 'edit'])->name('folders.edit');
        Route::put('/folders/{folder}', [FolderController::class, 'update'])->name('folders.update');
        Route::delete('/folders/{folder}', [FolderController::class, 'destroy'])->name('folders.destroy');
        Route::get('/folders/{folder}/subfolders/create', [FolderController::class, 'createSubfolder'])->name('folders.subfolders.create');
        Route::post('/folders/{folder}/subfolders', [FolderController::class, 'storeSubfolder'])->name('folders.subfolders.store');
        Route::get('/folders/subfolders/{subfolder}/edit', [FolderController::class, 'editSubfolder'])->name('folders.subfolders.edit');
        Route::put('/folders/subfolders/{subfolder}', [FolderController::class, 'updateSubfolder'])->name('folders.subfolders.update');
        Route::delete('/folders/subfolders/{subfolder}', [FolderController::class, 'destroySubfolder'])->name('folders.subfolders.destroy');
    });

    // Document routes:
    // - Keep /documents/... as canonical (named) routes used by Blade links.
    // - Keep legacy /download/pdf/... URLs as fallback for older links/bookmarks.
    Route::get('/documents/trash', [DocumentTrashController::class, 'index'])->name('documents.trash');
    Route::post('/documents/trash/{id}/restore', [DocumentTrashController::class, 'restore'])->name('documents.trash.restore')->where('id', '[0-9]+');
    Route::delete('/documents/trash/{id}', [DocumentTrashController::class, 'forceDestroy'])->name('documents.trash.force-destroy')->where('id', '[0-9]+');
    Route::post('/documents/{id}/restore', [DocumentController::class, 'restore'])->name('documents.restore')->where('id', '[0-9]+');
    Route::get('/documents/{id}/download', [DocumentController::class, 'download'])->name('documents.download')->where('id', '[0-9]+');
    Route::get('/download/pdf/{id}', [DocumentController::class, 'download'])->where('id', '[0-9]+');
    Route::get('/documents/{id}/view', [DocumentController::class, 'viewPdf'])->name('documents.view')->where('id', '[0-9]+');
    Route::post('/documents/{id}/ocr-text', [DocumentController::class, 'storeOcrText'])->name('documents.ocr-text')->where('id', '[0-9]+');
    Route::patch('/documents/{id}/meta', [DocumentController::class, 'updateMeta'])->name('documents.meta.update')->where('id', '[0-9]+');
    Route::post('/documents/extract-form-fields', [DocumentController::class, 'extractFormFields'])->name('documents.extract-form-fields');
    Route::get('/documents/{id}/preview-url', [DocumentController::class, 'previewUrl'])->name('documents.preview-url')->where('id', '[0-9]+');
    Route::get('/download/pdf/{id}/view', [DocumentController::class, 'viewPdf'])->where('id', '[0-9]+');
    Route::get('/documents/{id}/versions', [DocumentController::class, 'versions'])->name('documents.versions')->where('id', '[0-9]+');
    Route::post('/documents/{id}/promote-version', [DocumentController::class, 'promoteVersion'])->name('documents.promote-version')->where('id', '[0-9]+');
    Route::get('/documents/{id}/version-save-status', [DocumentController::class, 'versionSaveStatus'])->name('documents.version-save-status')->where('id', '[0-9]+');
    Route::post('/documents/{id}/office-forcesave', [OnlyOfficeController::class, 'forceSave'])->name('documents.office-forcesave')->where('id', '[0-9]+');
    Route::get('/documents/{id}/edit', [DocumentController::class, 'edit'])->name('documents.edit')->where('id', '[0-9]+');
    Route::post('/documents/{id}/overwrite', [DocumentController::class, 'overwrite'])->name('documents.overwrite')->where('id', '[0-9]+');
    Route::post('/documents/{id}/replace', [DocumentController::class, 'replace'])->name('documents.replace')->where('id', '[0-9]+');
    Route::middleware('entity.require')->group(function () {
        Route::get('/upload', [DocumentController::class, 'create'])->name('documents.upload');
        Route::post('/upload', [DocumentController::class, 'store'])->name('documents.store');
        Route::post('/upload/presign', [DocumentDirectUploadController::class, 'presign'])->name('documents.upload.presign');
        Route::post('/upload/complete', [DocumentDirectUploadController::class, 'complete'])->name('documents.upload.complete');
        Route::post('/upload/chunk-init', [DocumentDirectUploadController::class, 'chunkInit'])->name('documents.upload.chunk-init');
        Route::post('/upload/chunk', [DocumentDirectUploadController::class, 'chunkStore'])->name('documents.upload.chunk');
        Route::post('/upload/chunk-finish', [DocumentDirectUploadController::class, 'chunkFinish'])->name('documents.upload.chunk-finish');
        Route::get('/upload/suggest', [DocumentController::class, 'suggestFromFilename'])->name('documents.suggest');
        Route::get('/search', [DocumentController::class, 'search'])->name('documents.search');
    });
    Route::get('/share/email-suggestions', [DocumentController::class, 'shareEmailSuggestions'])->name('documents.share.email-suggestions');
    Route::post('/documents/{id}/share', [DocumentController::class, 'share'])->name('documents.share')->where('id', '[0-9]+');
    Route::delete('/documents/{id}', [DocumentController::class, 'destroy'])->name('documents.destroy')->where('id', '[0-9]+');
    Route::post('/documents/bulk/download', [DocumentBulkController::class, 'download'])->name('documents.bulk.download');
    Route::post('/documents/bulk/move', [DocumentBulkController::class, 'move'])->name('documents.bulk.move');
    Route::post('/documents/bulk/copy', [DocumentBulkController::class, 'copy'])->name('documents.bulk.copy');
    Route::post('/documents/bulk/delete', [DocumentBulkController::class, 'destroy'])->name('documents.bulk.delete');
});

require __DIR__ . '/auth.php';