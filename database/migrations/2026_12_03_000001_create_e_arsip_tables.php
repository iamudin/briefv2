<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E-Arsip surat masuk & disposisi berjenjang (diadopsi dari newbrief).
 *
 * Alur: Operator Surat (staf ber-peran operator_surat) menginput surat →
 * atasan langsung operator memaraf → Kepala Dinas mendisposisi →
 * penerima membalas / meneruskan ke bawahan / menandai selesai.
 *
 * Kepemilikan: pejabat melekat pada jabatan (*_jabatan_id, ke_user_id null);
 * staf melekat pada user (ke_user_id). Setiap aksi mencatat *_user_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Staf yang diberi akses E-Arsip (pejabat selalu berhak; operator surat otomatis berhak)
            $table->boolean('akses_earsip')->default(false)->after('aktif');
        });

        Schema::create('surat_masuks', function (Blueprint $table) {
            $table->id();
            $table->string('no_agenda', 30)->unique();
            $table->string('nomor_surat', 150);
            $table->date('tanggal_surat');
            $table->date('tanggal_terima');
            $table->string('pengirim', 200);
            $table->text('perihal');
            $table->string('sifat', 15)->default('biasa'); // biasa | segera | sangat_segera | rahasia
            $table->string('file_path');
            $table->string('file_nama');
            // Operator (staf) — melekat pada user; jabatan dicatat agar rekan operator sejabatan dapat melanjutkan
            $table->foreignId('operator_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('operator_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            // Paraf atasan langsung operator (mis. Kasubbag Umum) lalu diteruskan ke Kepala Dinas
            $table->foreignId('verifikator_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->timestamp('paraf_at')->nullable();
            $table->foreignId('paraf_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('catatan_paraf')->nullable();
            $table->foreignId('kadis_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            // Disposisi Kepala Dinas
            $table->timestamp('disposisi_at')->nullable();
            $table->foreignId('disposisi_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('harapan')->nullable();
            $table->text('catatan_disposisi')->nullable();
            $table->timestamps();
            $table->index(['verifikator_jabatan_id', 'paraf_at']);
            $table->index(['kadis_jabatan_id', 'disposisi_at']);
        });

        Schema::create('disposisi_surats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('surat_masuk_id')->constrained('surat_masuks')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('disposisi_surats')->cascadeOnDelete();
            $table->foreignId('dari_jabatan_id')->constrained('jabatans')->cascadeOnDelete();
            $table->foreignId('dari_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('ke_jabatan_id')->constrained('jabatans')->cascadeOnDelete();
            // Diisi hanya bila penerima staf; null = melekat pada jabatan pejabat
            $table->foreignId('ke_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->json('harapan')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamp('dibaca_at')->nullable();
            $table->text('balasan')->nullable();
            $table->timestamp('dibalas_at')->nullable();
            $table->timestamp('diteruskan_at')->nullable();
            $table->timestamp('selesai_at')->nullable();
            // Pemegang jabatan yang terakhir menindaklanjuti (jejak audit)
            $table->foreignId('ditindak_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['ke_jabatan_id', 'selesai_at']);
            $table->index(['ke_user_id', 'selesai_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disposisi_surats');
        Schema::dropIfExists('surat_masuks');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('akses_earsip'));
    }
};
