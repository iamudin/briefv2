<?php

namespace App\Models\Concerns;

use App\Models\WhatsappPesan;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Data yang memicu notifikasi WhatsApp (surat masuk, disposisi). */
trait PunyaWhatsapp
{
    public function whatsappPesan(): MorphMany
    {
        return $this->morphMany(WhatsappPesan::class, 'subject')->latest('id');
    }

    /** Pesan WA terakhir untuk jenis tertentu (mis. arsip_paraf / arsip_kadis). */
    public function whatsappUntuk(?string $jenis = null): ?WhatsappPesan
    {
        $daftar = $this->relationLoaded('whatsappPesan') ? $this->whatsappPesan : $this->whatsappPesan()->get();

        return $jenis ? $daftar->firstWhere('jenis', $jenis) : $daftar->first();
    }
}
