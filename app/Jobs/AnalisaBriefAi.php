<?php

namespace App\Jobs;

use App\Models\AnalisaBrief;
use App\Services\AnalisaBriefService;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Panggil Claude untuk satu analisa Nilai BRIEF.
 * Dijalankan setelah respons terkirim (dispatchAfterResponse) sehingga tidak bergantung
 * pada queue worker dan tidak terkena batas waktu request; halaman memantau statusnya.
 */
class AnalisaBriefAi
{
    use Queueable;

    public function __construct(public int $analisaId) {}

    public function handle(AnalisaBriefService $svc): void
    {
        $a = AnalisaBrief::find($this->analisaId);
        if ($a && $a->status === 'proses') {
            $svc->jalankan($a);
        }
    }
}
