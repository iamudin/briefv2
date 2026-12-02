<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Rhk extends Model
{
    protected $guarded = [];

    public function setup(): BelongsTo
    {
        return $this->belongsTo(SetupJabatan::class, 'setup_jabatan_id');
    }
}
