<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Data contoh BRIEF. Semua akun memakai kata sandi "password"
     * (lihat StrukturSeeder::PASSWORD). Ganti sebelum dipakai sungguhan.
     */
    public function run(): void
    {
        $struktur = new StrukturSeeder;
        $struktur->run();
        $this->command?->info('Struktur, jabatan, dan 105 pegawai dibuat.');

        (new SetupSeeder)->run($struktur);
        $this->command?->info('Setup jabatan (F1–F6) contoh dibuat.');

        (new RiwayatSeeder)->run($struktur);
        $this->command?->info('Riwayat 30 hari kerja dan kondisi hari ini dibuat.');

        (new EArsipSeeder)->run($struktur);
        $this->command?->info('Contoh E-Arsip (surat masuk & disposisi) dibuat.');
    }
}
