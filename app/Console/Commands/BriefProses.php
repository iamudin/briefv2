<?php

namespace App\Console\Commands;

use App\Services\ProsesService;
use App\Support\Jam;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('brief:proses {proses : kunci proses, lihat ProsesService::daftar() (mis. terbit, arahan_kadis, pengingat_eselon3, pengingat_laporan, evaluasi)} {--paksa : jalankan walau bukan hari kerja}')]
#[Description('Jalankan proses otomatis BRIEF (dipanggil scheduler).')]
class BriefProses extends Command
{
    public function handle(ProsesService $svc): int
    {
        $p = $this->argument('proses');
        if (! array_key_exists($p, ProsesService::daftar())) {
            $this->error('Proses tidak dikenal.');

            return self::FAILURE;
        }
        if ($p !== 'retensi' && ! Jam::hariKerja(now()) && ! $this->option('paksa')) {
            $this->info('Bukan hari kerja, dilewati.');

            return self::SUCCESS;
        }
        $this->info($svc->jalankan($p));

        return self::SUCCESS;
    }
}
