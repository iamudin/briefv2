<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tim pendukung (satpam, cleaning service, pengemudi) bekerja seperti staf lain: butir checklist
 * hariannya menjadi butir tupoksi jabatan (terbit sebagai tugas rutin, dilaporkan, diverifikasi atasan).
 * Tabel checklist_items, checklist_centangs, dan pesan_pendukungs dibiarkan sebagai arsip.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('checklist_items')->orderBy('jabatan_id')->orderBy('urutan')->get() as $i) {
            $sudahAda = DB::table('butir_tugas_rutins')->where('pic_jabatan_id', $i->jabatan_id)
                ->where('uraian', $i->uraian)->where('status', '!=', 'arsip')->exists();
            if ($sudahAda) {
                continue;
            }
            DB::table('butir_tugas_rutins')->insert([
                'pic_jabatan_id' => $i->jabatan_id,
                'uraian' => $i->uraian,
                'frekuensi' => 'harian',
                'tenggat' => $i->batas,
                'status' => $i->aktif ? 'aktif' : 'nonaktif',
                'urutan' => $i->urutan,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Butir hasil pemindahan diarsipkan, bukan dihapus: tugas yang sudah terbit menautnya
        foreach (DB::table('checklist_items')->get() as $i) {
            DB::table('butir_tugas_rutins')->where('pic_jabatan_id', $i->jabatan_id)->where('uraian', $i->uraian)->update(['status' => 'arsip']);
        }
    }
};
