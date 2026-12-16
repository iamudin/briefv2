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
        $dilihat = [$u->id => true];
        while ($u->parent && ! isset($dilihat[$u->parent_id]) && ! in_array($u->jenis, ['bidang', 'sekretariat', 'pimpinan'])) {
            $u = $u->parent;
            $dilihat[$u->id] = true;
        }

        return $u;
    }

    /** @return array<int> id unit ini beserta seluruh turunannya */
    public function descendantIds(array &$dilihat = []): array
    {
        if (isset($dilihat[$this->id])) {
            return [];
        }
        $dilihat[$this->id] = true;
        $ids = [$this->id];
        foreach ($this->children as $c) {
            $ids = array_merge($ids, $c->descendantIds($dilihat));
        }

        return $ids;
    }

    /** Apakah menjadikan $parentId sebagai induk unit ini akan membentuk siklus. */
    public function akanSiklus(?int $parentId): bool
    {
        $dilihat = [];
        while ($parentId) {
            if ($parentId === $this->id || isset($dilihat[$parentId])) {
                return true;
            }
            $dilihat[$parentId] = true;
            $parentId = static::whereKey($parentId)->value('parent_id');
        }

        return false;
    }
}
