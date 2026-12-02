<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    protected $guarded = [];

    public const JENIS = [
        'pimpinan' => 'Pimpinan',
        'sekretariat' => 'Sekretariat',
        'bidang' => 'Bidang',
        'subbagian' => 'Subbagian',
        'tim' => 'Tim Kerja',
        'pendukung' => 'Tim Pendukung',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Unit::class, 'parent_id')->orderBy('urutan');
    }

    public function jabatans(): HasMany
    {
        return $this->hasMany(Jabatan::class);
    }

    /** Unit induk tingkat bidang/sekretariat (untuk pengelompokan dashboard). */
    public function bidang(): Unit
    {
        $u = $this;
        while ($u->parent && ! in_array($u->jenis, ['bidang', 'sekretariat', 'pimpinan'])) {
            $u = $u->parent;
        }

        return $u;
    }

    /** @return array<int> id unit ini beserta seluruh turunannya */
    public function descendantIds(): array
    {
        $ids = [$this->id];
        foreach ($this->children as $c) {
            $ids = array_merge($ids, $c->descendantIds());
        }

        return $ids;
    }
}
