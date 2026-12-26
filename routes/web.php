<?php

use App\Http\Controllers\AssetController;
use App\Http\Controllers\AssetDocumentController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BulkAssetEntryController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OcrScanController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\QrController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\AssetImportController;
use Illuminate\Support\Facades\Route;

// Redirect home to assets index
Route::get('/', fn() => to_route('assets.index'));

// Localization (i18n)
Route::get('/lang/{locale}', [LanguageController::class, 'switchLang'])->name('lang.switch');

// Authenticated Routes
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Profile Management
    Route::controller(ProfileController::class)->group(function () {
        Route::get('/profile', 'edit')->name('profile.edit');
        Route::patch('/profile', 'update')->name('profile.update');
        Route::patch('/profile/notifications', 'updateNotifications')->name('profile.update.notifications');
        Route::delete('/profile', 'destroy')->name('profile.destroy');
    });

    // Notifications
    Route::controller(NotificationController::class)->name('notifications.')->group(function () {
        Route::post('/notifications/mark-all-read', 'markAllAsRead')->name('markAllAsRead');
        Route::post('/notifications/clear-all', 'clearAll')->name('clearAll');
    });

    // Asset Management
    Route::controller(AssetController::class)->prefix('assets')->name('assets.')->group(function () {
        Route::get('/export', 'export')->name('export');
        Route::post('/bulk-delete', 'bulkDelete')->name('bulk-delete');
        Route::get('/{asset}/history', 'history')->name('history');
        Route::get('/{asset}/history/export', 'exportHistory')->name('history.export');
    });

    // Asset Additional Documents (Multi-Format, Private Local Disk)
    Route::controller(AssetDocumentController::class)->prefix('assets')->name('assets.documents.')->group(function () {
        Route::post('/{asset}/documents', 'store')->name('store');
        Route::get('/{asset}/documents/{document}/preview', 'preview')->name('preview');
        Route::get('/{asset}/documents/{document}/download', 'download')->name('download');
        Route::delete('/{asset}/documents/{document}', 'destroy')->name('destroy');
    });

    // User DataGrid Bulk Actions (before Route::resources)
    Route::controller(UserController::class)->prefix('users')->name('users.')->group(function () {
        Route::post('/bulk-delete', 'bulkDelete')->name('bulk-delete');
    });

    // Master Data DataGrid Bulk Actions (before Route::resources)
    Route::post('/categories/bulk-delete', [CategoryController::class, 'bulkDelete'])->name('categories.bulk-delete');
    Route::post('/departments/bulk-delete', [DepartmentController::class, 'bulkDelete'])->name('departments.bulk-delete');
    Route::post('/roles/bulk-delete', [RoleController::class, 'bulkDelete'])->name('roles.bulk-delete');

    // Smart Import Workflow
    Route::controller(AssetImportController::class)->prefix('assets')->name('assets.')->group(function () {
        Route::post('/import-parse', 'parse')->name('import-parse');
        Route::get('/import/mapping', 'mapping')->name('import-mapping');
        Route::post('/import/mapping', 'processMapping')->name('import.process-mapping');
        Route::post('/import/cancel', 'cancel')->name('import.cancel');
        Route::get('/import/status', 'status')->name('import-status');
        Route::get('/import-rapid-add', 'rapidAdd')->name('import-rapid-add');
        Route::post('/import-rapid-add', 'storeRapidAdd')->name('import-rapid-add.store');
        Route::post('/import/quick-add-entity', 'quickAddEntity')->name('import.quick-add-entity');
        Route::get('/import-review', 'review')->name('import-review');
        Route::post('/import/store-batch', 'storeBatch')->name('import-store-batch');
        Route::post('/import-calculate-validation', 'calculateValidation')->name('import-calculate-validation');
        Route::post('/import/update-row', 'updateSingleRow')->name('import.update-row');
        Route::post('/import/bulk-update-rows', 'bulkUpdateRows')->name('import.bulk-update-rows');
        Route::post('/import/delete-rows', 'deleteRows')->name('import.delete-rows');
    });

    // Bulk Add Manual (standalone — never touches temporary_asset_imports).
    // Must be declared before Route::resources below, or GET /assets/{asset}
    // would swallow /assets/bulk-manual.
    Route::controller(BulkAssetEntryController::class)->prefix('assets')->name('assets.')->group(function () {
        Route::get('/bulk-manual', 'create')->name('bulk-manual');
        Route::post('/bulk-manual', 'store')->name('bulk-manual.store');
    });

    // OCR Analysis
    Route::post('/assets/ocr-scan', [OcrScanController::class, 'scan'])->name('assets.ocr-scan');

    // QR Codes
    Route::get('assets/{asset}/qr', [QrController::class, 'image'])->name('assets.qr');
    Route::view('scan', 'qr.scan')->name('qr.scan');

    // Resources
    Route::resources([
        'assets' => AssetController::class,
        'roles' => RoleController::class,
        'departments' => DepartmentController::class,
        'categories' => CategoryController::class,
        'users' => UserController::class,
        'properties' => PropertyController::class,
    ]);

    // Tenancy (Property Switching)
    Route::controller(PropertyController::class)->group(function () {
        Route::post('/properties/switch', 'switchProperty')->name('properties.switch');
    });

    // Global Backup/Restore
    Route::controller(BackupController::class)->prefix('backup')->name('backup.')->group(function () {
        Route::post('/download', 'download')->name('download');
        Route::post('/restore', 'restore')->name('restore');
    });
});

// Public Public Signed Resolution
Route::get('/qr/resolve/{uuid}', [QrController::class, 'resolve'])->name('qr.resolve');

// OAuth (Guest Only)
Route::middleware('guest')->group(function () {
    Route::get('/auth/google', [GoogleLoginController::class, 'redirectToGoogle'])->name('login.google');
    Route::get('/auth/google/callback', [GoogleLoginController::class, 'handleGoogleCallback']);
});

require __DIR__ . '/auth.php';

