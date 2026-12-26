<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetDocument;
use App\Services\AssetDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class AssetDocumentController extends Controller
{
    public function __construct(
        private readonly AssetDocumentService $documentService
    ) {
        $this->middleware(['auth']);
    }

    /**
     * Enforce department-level isolation matching AssetController rules.
     */
    private function ensureAssetDepartmentAccess(Asset $asset): void
    {
        $user = Auth::user();

        if (! $user->isSuperAdmin()
            && ! $user->isRole('admin')
            && ! $user->hasExecutiveOversight()
            && (int) $asset->department_id !== (int) $user->department_id
        ) {
            abort(403);
        }
    }

    public function store(Request $request, Asset $asset)
    {
        $this->authorize('update', $asset);
        $this->ensureAssetDepartmentAccess($asset);

        $request->validate([
            'documents' => 'required|array|min:1|max:10',
            'documents.*' => 'file|mimes:jpg,jpeg,png,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv|max:10240',
        ]);

        $this->documentService->storeUploadedFiles(
            $asset,
            $request->file('documents', []),
            Auth::id()
        );

        return back()->with('ok', __('messages.documents_uploaded'));
    }

    public function preview(Asset $asset, AssetDocument $document)
    {
        $this->authorize('view', $asset);
        $this->ensureAssetDepartmentAccess($asset);
        abort_unless($document->asset_id === $asset->id, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        $safeName = basename($document->original_name) ?: basename($document->path);
        $safeHeaderName = str_replace(['"', "\r", "\n"], '', $safeName);

        if ($document->isImage() || $document->isPdf()) {
            return response()->file(Storage::disk('local')->path($document->path), [
                'Content-Type' => $document->mime_type,
                'Content-Disposition' => 'inline; filename="'.$safeHeaderName.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return Storage::disk('local')->download($document->path, $safeName);
    }

    public function download(Asset $asset, AssetDocument $document)
    {
        $this->authorize('view', $asset);
        $this->ensureAssetDepartmentAccess($asset);
        abort_unless($document->asset_id === $asset->id, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        $safeName = basename($document->original_name) ?: basename($document->path);

        return Storage::disk('local')->download($document->path, $safeName);
    }

    public function destroy(Asset $asset, AssetDocument $document)
    {
        $this->authorize('update', $asset);
        $this->ensureAssetDepartmentAccess($asset);
        abort_unless($document->asset_id === $asset->id, 404);

        $document->delete();

        return back()->with('ok', __('messages.document_deleted'));
    }
}
