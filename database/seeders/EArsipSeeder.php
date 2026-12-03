<?php

namespace Database\Seeders;

use App\Models\SuratMasuk;
use App\Models\User;
use App\Services\EArsipService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Contoh E-Arsip: tiga surat masuk pada tahap berbeda
 * (menunggu paraf, menunggu disposisi Kadis, sudah didisposisi & diteruskan berjenjang).
 */
class EArsipSeeder extends Seeder
{
    public function run(StrukturSeeder $s): void
    {
        $svc = app(EArsipService::class);
        $operator = User::where('email', 'operator.surat@brief.test')->firstOrFail();
        $kasubbag = User::where('email', 'kasubbag.umum@brief.test')->firstOrFail();
        $kadis = User::where('email', 'kadis@brief.test')->firstOrFail();
        $sekretaris = User::where('email', 'sekretaris@brief.test')->firstOrFail();
        $stafUmum = User::where('email', 'staf.umum@brief.test')->firstOrFail();

        $contoh = [
            ['Dinas Lingkungan Hidup Kab. Bengkalis', '660/DLH/XII/2026/118', 'Permohonan rekomendasi teknis UKL-UPL untuk perizinan berusaha PT Sawit Makmur', 'segera', 1],
            ['Kementerian Investasi/BKPM', 'B-412/D.6/AI.03/2026', 'Undangan rapat koordinasi percepatan pelaporan LKPM triwulan IV', 'sangat_segera', 2],
            ['Inspektorat Kabupaten Bengkalis', '700/INSP/2026/233', 'Penyampaian jadwal monitoring tindak lanjut hasil pemeriksaan', 'biasa', 4],
        ];

        $surat = [];
        foreach ($contoh as $i => [$pengirim, $nomor, $perihal, $sifat, $hariLalu]) {
            $path = 'surat/contoh/surat-'.($i + 1).'.pdf';
            Storage::disk('local')->put($path, Pdf::loadHTML(
                '<div style="font-family:serif;padding:40px"><h2 style="text-align:center">'.e(mb_strtoupper($pengirim)).'</h2><hr>'
                .'<p>Nomor: '.e($nomor).'<br>Sifat: '.e(SuratMasuk::SIFAT[$sifat]).'<br>Perihal: '.e($perihal).'</p>'
                .'<p>Kepada Yth. Kepala DPMPTSP Kabupaten Bengkalis</p><p>Dengan hormat, ... (contoh isi surat).</p></div>'
            )->setPaper('a4')->output());

            $surat[] = SuratMasuk::create([
                'no_agenda' => EArsipService::noAgendaBerikut(), 'nomor_surat' => $nomor,
                'tanggal_surat' => today()->subDays($hariLalu + 2), 'tanggal_terima' => today()->subDays($hariLalu),
                'pengirim' => $pengirim, 'perihal' => $perihal, 'sifat' => $sifat,
                'file_path' => $path, 'file_nama' => 'surat-'.($i + 1).'.pdf',
                'operator_user_id' => $operator->id, 'operator_jabatan_id' => $operator->jabatan_id,
                'verifikator_jabatan_id' => $operator->jabatan->atasan_id,
            ]);
        }

        // Surat 2: diparaf, menunggu disposisi Kadis
        $svc->paraf($kasubbag, $kasubbag->jabatan, $surat[1], 'Mohon arahan Bapak.');

        // Surat 3: diparaf → disposisi Kadis ke Sekretaris → diteruskan ke Kasubbag Umum → staf
        $svc->paraf($kasubbag, $kasubbag->jabatan, $surat[2]);
        $svc->disposisi($kadis, $kadis->jabatan, $surat[2], ['j'.$s->jab['SEK']->id, 'j'.$s->jab['KB_PEL']->id],
            ['Tindak lanjuti sesuai ketentuan/prosedur', 'Siapkan bahan/data'], 'Pastikan data tindak lanjut lengkap sebelum jadwal monitoring.');
        $dSek = $surat[2]->disposisi()->where('ke_jabatan_id', $s->jab['SEK']->id)->first();
        $svc->teruskan($sekretaris, $sekretaris->jabatan, $dSek, ['j'.$s->jab['KS_UM']->id], 'Kumpulkan dokumen tindak lanjut dari tiap bidang.');
        $svc->balas($sekretaris, $sekretaris->jabatan, $dSek, 'Siap, sudah diteruskan ke Kasubbag Umum untuk penyiapan bahan.');
        $dKs = $dSek->children()->first();
        $svc->teruskan($kasubbag, $kasubbag->jabatan, $dKs, ['u'.$stafUmum->id], 'Rekap dokumen tindak lanjut per bidang.');
    }
}
