<?php

namespace App\Services;

use App\Models\ButirTugasRutin;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\SetupJabatan;
use App\Models\Tugas;
use App\Models\User;
use App\Support\Jam;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class TugasService
{
    /**
     * 06.30 — terbitkan tugas rutin dari setup yang disetujui.
     * Butir dengan PIC jabatan staf -> tugas ke setiap pemegang (user);
     * PIC jabatan pejabat -> tugas ke jabatan (dilihat pejabat yang menjabat).
     */
    public function terbitkanRutin(?CarbonInterface $tanggal = null): int
    {
        $tgl = Carbon::parse(($tanggal ?? now())->toDateString());
        if (! Jam::hariKerja($tgl)) {
            return 0;
        }
        $jumlah = 0;
        $setups = SetupJabatan::where('status', 'disetujui')->where('auto_terbit', true)
            ->with(['butir.pic.pegawai', 'jabatan'])->get()
            ->groupBy('jabatan_id')->map(fn ($g) => $g->sortByDesc('versi')->first());

        DB::transaction(function () use ($setups, $tgl, &$jumlah) {
            foreach ($setups as $setup) {
                foreach ($setup->butir as $butir) {
                    if (! $butir->terbitPada($tgl) || ! $butir->pic) {
                        continue;
                    }
                    $jumlah += $this->terbitkanButir($butir, $setup->jabatan, $tgl);
                }
            }
        });

        return $jumlah;
    }

    public function terbitkanButir(ButirTugasRutin $butir, Jabatan $pemberi, CarbonInterface $tgl, ?User $hanyaUntuk = null): int
    {
        $pic = $butir->pic;
        $n = 0;
        $base = [
            'tanggal' => $tgl->toDateString(),
            'judul' => $butir->uraian,
            'sumber' => 'rutin',
            'output' => $butir->output,
            'tenggat' => $butir->tenggat ?: Pengaturan::get('jam.batas_laporan'),
            'pemberi_jabatan_id' => $pemberi->id,
            'butir_rutin_id' => $butir->id,
            'pic_jabatan_id' => $pic->id,
        ];
        if ($pic->isPejabat()) {
            $exists = Tugas::where('tanggal', $base['tanggal'])->where('butir_rutin_id', $butir->id)->whereNull('pic_user_id')->exists();
            if (! $exists) {
                Tugas::create($base);
                $n++;
            }

            return $n;
        }
        $users = $hanyaUntuk ? collect([$hanyaUntuk]) : $pic->pegawai->where('aktif', true);
        foreach ($users as $u) {
            $exists = Tugas::where('tanggal', $base['tanggal'])->where('butir_rutin_id', $butir->id)->where('pic_user_id', $u->id)->exists();
            if (! $exists) {
                Tugas::create($base + ['pic_user_id' => $u->id]);
                $n++;
            }
        }

        return $n;
    }

    /** Buat tugas khusus dari atasan (ke staf atau ke jabatan pejabat). */
    public function beriTugas(array $data, Jabatan $pemberi, User $olehUser, ?User $staf = null, ?Jabatan $kePejabat = null): Tugas
    {
        $tugas = Tugas::create([
            'tanggal' => $data['tanggal'] ?? now()->toDateString(),
            'judul' => $data['judul'],
            'keterangan' => $data['keterangan'] ?? null,
            'sumber' => $data['sumber'] ?? 'atasan',
            'output' => $data['output'] ?? null,
            'tenggat' => $data['tenggat'] ?? Pengaturan::get('jam.batas_laporan'),
            'pic_user_id' => $staf?->id,
            'pic_jabatan_id' => $staf ? $staf->jabatan_id : $kePejabat?->id,
            'pemberi_jabatan_id' => $pemberi->id,
            'pemberi_user_id' => $olehUser->id,
            'arahan_id' => $data['arahan_id'] ?? null,
            'instruksi_id' => $data['instruksi_id'] ?? null,
        ]);
        Notifikasi::kirim($kePejabat, $staf, 'Tugas baru dari '.$pemberi->nama, $tugas->judul.' · tenggat '.$tugas->tenggat, route('hari-ini'), 'tugas');

        return $tugas;
    }

    /** Alihkan tugas (meratakan beban) ke staf lain. */
    public function alihkan(Tugas $tugas, User $ke, Jabatan $oleh, User $olehUser): Tugas
    {
        if ($tugas->pic_user_id === null) {
            // tugas milik jabatan pejabat -> turunkan ke staf sebagai tugas anak
            $tugas->update(['status' => 'dialihkan']);
            $baru = $tugas->replicate(['status', 'selesai_at', 'tepat_waktu']);
            $baru->fill([
                'pic_user_id' => $ke->id, 'pic_jabatan_id' => $ke->jabatan_id, 'induk_id' => $tugas->id,
                'pemberi_jabatan_id' => $oleh->id, 'pemberi_user_id' => $olehUser->id, 'status' => 'baru',
                'sumber' => $tugas->sumber === 'rutin' ? 'rutin' : 'atasan',
            ])->save();
        } else {
            $tugas->update(['pic_user_id' => $ke->id, 'pic_jabatan_id' => $ke->jabatan_id, 'pemberi_jabatan_id' => $oleh->id, 'pemberi_user_id' => $olehUser->id]);
            $baru = $tugas;
        }
        Notifikasi::kirim(null, $ke, 'Tugas dialihkan kepada Anda', $baru->judul.' · tenggat '.$baru->tenggat, route('hari-ini'), 'tugas');

        return $baru;
    }

    /** Catat laporan tugas. */
    public function lapor(Tugas $tugas, User $user, ?Jabatan $jabatan, array $data): Laporan
    {
        $now = now();
        $laporan = Laporan::create([
            'tugas_id' => $tugas->id,
            'user_id' => $user->id,
            'jabatan_id' => $jabatan?->id,
            'tanggal' => $tugas->tanggal->toDateString(),
            'status_hasil' => $data['status_hasil'],
            'hasil' => $data['hasil'],
            'dilaporkan_at' => $now,
            'lat' => $data['lat'] ?? null,
            'lng' => $data['lng'] ?? null,
            'akurasi_m' => $data['akurasi_m'] ?? null,
            'lokasi_kerja_id' => $data['lokasi_kerja_id'] ?? null,
            'jarak_m' => $data['jarak_m'] ?? null,
            'dalam_radius' => $data['dalam_radius'] ?? false,
            'dinas_luar' => $data['dinas_luar'] ?? false,
            'tujuan_dinas_luar' => $data['tujuan_dinas_luar'] ?? null,
            // Laporan pejabat tidak perlu verifikasi bawahan -> langsung diterima
            'verifikasi' => ($jabatan && $jabatan->isPejabat()) ? 'diterima' : 'menunggu',
        ]);
        $tenggat = Jam::pada($tugas->tenggat, $tugas->tanggal);
        $tugas->update([
            'status' => ($jabatan && $jabatan->isPejabat()) && $data['status_hasil'] === 'tuntas' ? 'tuntas' : 'dilaporkan',
            'selesai_at' => $data['status_hasil'] === 'tuntas' ? $now : null,
            'tepat_waktu' => $data['status_hasil'] === 'tuntas' ? $now->lte($tenggat) : null,
        ]);

        return $laporan;
    }

    /** Verifikasi laporan oleh atasan langsung (14.30–15.00). */
    public function verifikasi(Laporan $laporan, string $putusan, Jabatan $oleh, User $olehUser, ?string $catatan = null): void
    {
        $laporan->update([
            'verifikasi' => $putusan,
            'verifikator_jabatan_id' => $oleh->id,
            'verifikator_user_id' => $olehUser->id,
            'diverifikasi_at' => now(),
            'catatan_verifikasi' => $catatan,
        ]);
        $tugas = $laporan->tugas;
        if ($putusan === 'diterima') {
            $tugas->update(['status' => $laporan->status_hasil === 'tuntas' ? 'tuntas' : 'baru']);
        } else {
            $tugas->update(['status' => 'dikembalikan', 'selesai_at' => null, 'tepat_waktu' => null]);
        }
        Notifikasi::kirim(null, $laporan->user, 'Laporan '.($putusan === 'diterima' ? 'diterima' : 'dikembalikan'),
            $tugas->judul.($catatan ? ' · Catatan: '.$catatan : ''), route('hari-ini'), 'verifikasi');
    }

    /** 23.00 — tugas belum tuntas terbawa ke hari kerja berikutnya. */
    public function bawaKeBesok(?CarbonInterface $tanggal = null): int
    {
        $tgl = Carbon::parse(($tanggal ?? now())->toDateString());
        $besok = $tgl->copy()->addDay();
        while ($besok->isWeekend()) {
            $besok->addDay();
        }
        $n = 0;
        $sisa = Tugas::where('tanggal', $tgl->toDateString())->aktif()
            ->whereIn('status', ['baru', 'dikembalikan'])->where('sumber', '!=', 'rutin')->get();
        foreach ($sisa as $t) {
            $baru = $t->replicate(['selesai_at', 'tepat_waktu']);
            $baru->fill(['tanggal' => $besok->toDateString(), 'dibawa_dari' => $t->dibawa_dari ?? $t->tanggal, 'status' => 'baru'])->save();
            $n++;
        }

        return $n;
    }
}
