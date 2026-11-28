<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One file attached to a batch's message. The bytes live in its parts.
 */
class EmailAttachment extends Model
{
    protected $fillable = ['batch_id', 'file_name', 'mime_type', 'size'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(EmailBatch::class, 'batch_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(EmailAttachmentPart::class, 'attachment_id');
    }

    /**
     * Reassemble the file's raw bytes from its stored parts.
     *
     * Each part is base64 of an independent slice, so parts are decoded one
     * at a time and joined, never concatenated as base64.
     *
     * @return string the original file contents
     */
    public function contents(): string
    {
        return $this->parts()
            ->orderBy('seq')
            ->pluck('data')
            ->map(fn (string $data) => base64_decode($data, true) ?: '')
            ->implode('');
    }
}
