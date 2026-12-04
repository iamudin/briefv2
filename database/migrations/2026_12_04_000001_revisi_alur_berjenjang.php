<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisi alur berjenjang:
 *  - lampiran pada tugas khusus yang dibagikan atasan;
 *  - rekap harian mencatat apakah SIAP diwajibkan (SIAP baru muncul setelah tugas pertama dari atasan);
 *  - pengajuan Bebas Tugas (cuti / izin / sakit) ke atasan langsung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tugas', function (Blueprint $table) {
            $table->string('lampiran_path')->nullable()->after('output');
            $table->string('lampiran_nama')->nullable()->after('lampiran_path');
        });

        Schema::table('rekap_harians', function (Blueprint $table) {
            // false = belum ada tugas dari atasan sehingga tombol SIAP belum muncul (tidak dinilai)
            $table->boolean('siap_wajib')->default(true)->after('siap_tepat');
        });

        Schema::create('bebas_tugas', function (Blueprint $table) {
            $table->id();
            // Bebas tugas melekat pada orangnya (user); jabatan dicatat untuk konteks & audit
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            // Persetujuan melekat pada jabatan atasan langsung (terlihat oleh pejabat pengganti / Plh)
            $table->foreignId('atasan_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->string('jenis', 10); // cuti, izin, sakit
            $table->date('mulai');
            $table->date('sampai');
            $table->text('keterangan');
            $table->string('bukti_path');
            $table->string('bukti_nama');
            $table->string('bukti_mime', 100)->nullable();
            $table->string('status', 12)->default('menunggu'); // menunggu, disetujui, ditolak, dibatalkan
            $table->timestamp('diputus_at')->nullable();
            $table->foreignId('diputus_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('catatan_putusan')->nullable();
            $table->timestamps();
            $table->index(['status', 'mulai', 'sampai']);
            $table->index(['atasan_jabatan_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bebas_tugas');
        Schema::table('rekap_harians', fn (Blueprint $table) => $table->dropColumn('siap_wajib'));
        Schema::table('tugas', fn (Blueprint $table) => $table->dropColumn(['lampiran_path', 'lampiran_nama']));
    }
};
