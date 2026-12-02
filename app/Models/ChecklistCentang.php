<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;

class ChecklistCentang extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['tanggal' => Tanggal::class, 'dicentang_at' => 'datetime'];
    }
}
