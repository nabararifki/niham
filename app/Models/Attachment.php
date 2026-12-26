<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'asset_id',
        'path',
        'type',
        'original_name',
    ];

    protected static function booted(): void
    {
        static::deleting(function (Attachment $attachment): void {
            if ($attachment->path && Storage::disk('public')->exists($attachment->path)) {
                Storage::disk('public')->delete($attachment->path);
            }
        });
    }

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }
}
