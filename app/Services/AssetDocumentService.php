<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

class AssetDocumentService
{
    /**
     * Store one or more uploaded files (images & documents) on the private local disk.
     * All image uploads are resized down to max width 1920px and encoded as JPEG (quality 80).
     *
     * @param  array<int, UploadedFile>  $files
     * @return Collection<int, AssetDocument>
     */
    public function storeUploadedFiles(Asset $asset, array $files, ?int $uploadedBy = null): Collection
    {
        $disk = Storage::disk('local');
        $directory = 'asset-documents/'.($asset->property_id ?? 'global').'/'.$asset->id;
        $stored = collect();
        $manager = null;

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                continue;
            }

            $uuid = (string) Str::orderedUuid();
            $rawName = basename($file->getClientOriginalName() ?: 'file');
            $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());

            if (str_starts_with($mime, 'image/')) {
                $manager ??= new ImageManager(new Driver);
                $image = $manager->read($file->getRealPath());
                $image->scaleDown(width: 1920);
                $encoded = $image->toJpeg(80);
                $bytes = $encoded->toString();

                $relativePath = $directory.'/'.$uuid.'.jpg';
                $disk->put($relativePath, $bytes);

                $absolutePath = $disk->path($relativePath);
                @chmod(dirname($absolutePath), 0775);
                @chmod($absolutePath, 0664);

                $base = pathinfo($rawName, PATHINFO_FILENAME) ?: 'image';
                $originalName = mb_substr($base, 0, 240).'.jpg';
                $storedMime = 'image/jpeg';
                $storedSize = strlen($bytes);
            } else {
                $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
                $filename = $uuid.'.'.$ext;
                $relativePath = $file->storeAs($directory, $filename, 'local');

                if (! $relativePath) {
                    continue;
                }

                $absolutePath = $disk->path($relativePath);
                @chmod(dirname($absolutePath), 0775);
                @chmod($absolutePath, 0664);

                $originalName = mb_substr($rawName, 0, 255);
                $storedMime = mb_substr($mime !== '' ? $mime : 'application/octet-stream', 0, 127);
                $storedSize = (int) $disk->size($relativePath);
            }

            $stored->push($asset->documents()->create([
                'uuid' => $uuid,
                'property_id' => $asset->property_id,
                'path' => $relativePath,
                'original_name' => $originalName,
                'mime_type' => $storedMime,
                'size' => $storedSize,
                'uploaded_by' => $uploadedBy,
            ]));
        }

        return $stored;
    }
}
