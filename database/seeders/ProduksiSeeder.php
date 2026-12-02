<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\LokasiKerja;
use App\Models\Pengaturan;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Seeder awal untuk penerapan sungguhan: TANPA data contoh.
 * Hanya pengaturan jam/target, lokasi (koordinat perlu disesuaikan), dan satu akun Super Admin.
 * Struktur jabatan dan pegawai lalu diisi lewat menu Master Data → Impor Data.
 *
 *   php artisan migrate:fresh --seeder=ProduksiSeeder
 *
 * Email/kata sandi Super Admin dari env BRIEF_SUPERADMIN_EMAIL / BRIEF_SUPERADMIN_PASSWORD;
 * bila kata sandi kosong, dibuat acak dan ditampilkan sekali di terminal.
 */
class ProduksiSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Pengaturan::BAWAAN as $k => [$v]) {
            Pengaturan::set($k, $v);
        }

        if (! LokasiKerja::exists()) {
            LokasiKerja::create(['nama' => 'Kantor DPMPTSP', 'lat' => 1.4730000, 'lng' => 102.1170000, 'radius_m' => 120]);
            LokasiKerja::create(['nama' => 'Mal Pelayanan Publik', 'lat' => 1.4700000, 'lng' => 102.1135000, 'radius_m' => 100]);
        }

        $email = env('BRIEF_SUPERADMIN_EMAIL', 'superadmin@brief.local');
        $pass = env('BRIEF_SUPERADMIN_PASSWORD') ?: Str::password(14, symbols: false);
        if (! User::where('email', $email)->exists()) {
            User::create([
                'name' => 'Super Admin BRIEF', 'email' => $email, 'role' => Role::SuperAdmin, 'status_kepegawaian' => 'Non-ASN',
                'password' => Hash::make($pass), 'email_verified_at' => now(),
            ]);
            $this->command?->warn("Akun Super Admin: $email".(env('BRIEF_SUPERADMIN_PASSWORD') ? '' : " · kata sandi: $pass (catat sekarang, tidak ditampilkan lagi)"));
        }
        $this->command?->info('Selesai. Masuk sebagai Super Admin → Master Data → Impor Data. Jangan lupa atur titik Lokasi & Radius.');
    }
}
