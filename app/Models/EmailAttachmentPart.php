<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One base64 slice of an attachment's bytes, in `seq` order.
 */
class EmailAttachmentPart extends Model
{
    public $timestamps = false;

    protected $fillable = ['attachment_id', 'seq', 'data'];

    protected function casts(): array
    {
        return ['seq' => 'integer'];
    }
}
