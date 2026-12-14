<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tupoksi dikelola admin: butir tugas rutin melekat langsung ke jabatan pelaksananya
 * (pic_jabatan_id), tidak lagi lewat formulir setup F1–F6 yang diisi & diajukan pejabat.
 *
 * Isi formulir lama dipindahkan:
 *  - butir dari setup yang berlaku (disetujui)            -> aktif;
 *  - butir dari formulir yang belum disetujui             -> nonaktif, tinggal diaktifkan admin;
 *  - butir versi lama                                     -> arsip (riwayat tugas tetap menautnya).
 * Tabel setup_jabatans dan rhks dibiarkan sebagai arsip.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jabatans', function (Blueprint $table) {
            $table->text('fungsi')->nullable()->after('nama_tim');
        });

        Schema::table('butir_tugas_rutins', function (Blueprint $table) {
            $table->dropForeign(['setup_jabatan_id']);
        });
        Schema::table('butir_tugas_rutins', function (Blueprint $table) {
            $table->unsignedBigInteger('setup_jabatan_id')->nullable()->change();
            $table->foreign('setup_jabatan_id')->references('id')->on('setup_jabatans')->nullOnDelete();
            $table->string('status', 10)->default('aktif')->after('urutan'); // aktif, nonaktif, arsip
        });

        $this->pindahkanFormulir();
    }

    protected function pindahkanFormulir(): void
    {
        DB::table('butir_tugas_rutins')->update(['status' => 'arsip']);

        foreach (DB::table('setup_jabatans')->orderByDesc('versi')->get()->groupBy('jabatan_id') as $jabatanId => $versi) {
            $berlaku = $versi->firstWhere('status', 'disetujui');
            $terbaru = $versi->first();

            if ($fungsi = $berlaku->fungsi ?? $terbaru->fungsi) {
                DB::table('jabatans')->where('id', $jabatanId)->update(['fungsi' => $fungsi]);
            }

            $aktif = collect();
            if ($berlaku) {
                $q = DB::table('butir_tugas_rutins')->where('setup_jabatan_id', $berlaku->id)->whereNotNull('pic_jabatan_id');
                $aktif = $q->get()->map(fn ($b) => $b->pic_jabatan_id.'|'.mb_strtolower($b->uraian));
                // "Terbit otomatis" dulu dimatikan per formulir; padanannya kini frekuensi kondisional (dipilih sendiri)
                $q->update(['status' => 'aktif'] + ($berlaku->auto_terbit ? [] : ['frekuensi' => 'kondisional', 'hari' => null]));
            }

            if (in_array($terbaru->status, ['draf', 'diajukan', 'ditolak'], true)) {
                $baru = DB::table('butir_tugas_rutins')->where('setup_jabatan_id', $terbaru->id)->whereNotNull('pic_jabatan_id')->get()
                    ->reject(fn ($b) => $aktif->contains($b->pic_jabatan_id.'|'.mb_strtolower($b->uraian)));
                DB::table('butir_tugas_rutins')->whereIn('id', $baru->pluck('id'))->update(['status' => 'nonaktif']);
            }
        }
    }

    public function down(): void
    {
        // Butir yang dibuat admin tidak punya formulir, jadi tidak punya tempat di skema lama
        DB::table('butir_tugas_rutins')->whereNull('setup_jabatan_id')->delete();

        Schema::table('butir_tugas_rutins', function (Blueprint $table) {
            $table->dropForeign(['setup_jabatan_id']);
        });
        Schema::table('butir_tugas_rutins', function (Blueprint $table) {
            $table->dropColumn('status');
            $table->unsignedBigInteger('setup_jabatan_id')->nullable(false)->change();
            $table->foreign('setup_jabatan_id')->references('id')->on('setup_jabatans')->cascadeOnDelete();
        });
        Schema::table('jabatans', fn (Blueprint $table) => $table->dropColumn('fungsi'));
    }
};
