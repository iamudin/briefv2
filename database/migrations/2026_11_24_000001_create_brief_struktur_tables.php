<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Struktur organisasi: unit, jabatan, pegawai, riwayat pemegang jabatan,
 * lokasi kerja (geofence) dan pengaturan jam batas.
 *
 * Prinsip: data pejabat melekat pada JABATAN (jabatan_id) agar dapat
 * dilihat pejabat berikutnya; data staf melekat pada PEGAWAI (user_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('singkatan', 40)->nullable();
            $table->string('jenis', 20); // pimpinan, sekretariat, bidang, subbagian, tim, pendukung
            $table->foreignId('parent_id')->nullable()->constrained('units')->nullOnDelete();
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->timestamps();
        });

        Schema::create('jabatans', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('kode', 40)->nullable()->unique(); // KADIS, SEKRETARIS (penanda khusus)
            $table->string('jenjang', 20); // kadis, eselon3, jf_madya, eselon4, jf_muda, staf, pendukung
            $table->string('eselon', 10)->nullable(); // III.a, IV.a ...
            $table->foreignId('unit_id')->constrained('units');
            $table->foreignId('atasan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->string('nama_tim')->nullable(); // untuk Ketua Tim / JF
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->boolean('aktif')->default(true);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('nip', 30)->nullable()->unique()->after('name');
            $table->string('no_wa', 20)->nullable()->after('email');
            $table->string('status_kepegawaian', 20)->default('PNS')->after('no_wa'); // PNS, PPPK, Non-ASN
            $table->string('role', 20)->default('pegawai')->after('status_kepegawaian'); // super_admin, admin, pegawai
            $table->foreignId('jabatan_id')->nullable()->after('role')->constrained('jabatans')->nullOnDelete();
            $table->boolean('aktif')->default(true)->after('jabatan_id');
        });

        Schema::table('jabatans', function (Blueprint $table) {
            // Pelaksana harian / tugas bila pejabat definitif berhalangan
            $table->foreignId('plh_user_id')->nullable()->after('nama_tim')->constrained('users')->nullOnDelete();
            $table->date('plh_mulai')->nullable()->after('plh_user_id');
            $table->date('plh_sampai')->nullable()->after('plh_mulai');
        });

        Schema::create('riwayat_jabatans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('jabatan_id')->constrained('jabatans')->cascadeOnDelete();
            $table->date('mulai');
            $table->date('selesai')->nullable();
            $table->string('dasar')->nullable(); // nomor SK
            $table->foreignId('dicatat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['jabatan_id', 'selesai']);
        });

        Schema::create('lokasi_kerjas', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedInteger('radius_m')->default(100);
            $table->boolean('aktif')->default(true);
            $table->timestamps();
        });

        Schema::create('pengaturans', function (Blueprint $table) {
            $table->id();
            $table->string('kunci')->unique();
            $table->text('nilai')->nullable();
            $table->string('label')->nullable();
            $table->string('grup', 40)->default('umum');
            $table->timestamps();
        });

        Schema::create('notifikasis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete(); // staf
            $table->foreignId('jabatan_id')->nullable()->constrained('jabatans')->cascadeOnDelete(); // pejabat
            $table->string('jenis', 30)->default('info');
            $table->string('judul');
            $table->text('isi')->nullable();
            $table->string('url')->nullable();
            $table->timestamp('dibaca_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'dibaca_at']);
            $table->index(['jabatan_id', 'dibaca_at']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->string('aksi', 60);
            $table->string('subjek_type')->nullable();
            $table->unsignedBigInteger('subjek_id')->nullable();
            $table->json('data')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['subjek_type', 'subjek_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('notifikasis');
        Schema::dropIfExists('pengaturans');
        Schema::dropIfExists('lokasi_kerjas');
        Schema::dropIfExists('riwayat_jabatans');
        Schema::table('jabatans', fn (Blueprint $t) => $t->dropConstrainedForeignId('plh_user_id'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('jabatan_id');
            $table->dropColumn(['nip', 'no_wa', 'status_kepegawaian', 'role', 'aktif']);
        });
        Schema::dropIfExists('jabatans');
        Schema::dropIfExists('units');
    }
};
