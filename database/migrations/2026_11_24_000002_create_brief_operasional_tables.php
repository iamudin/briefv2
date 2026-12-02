<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel operasional BRIEF.
 *
 * Kolom *_jabatan_id  = pemilik data (dilihat oleh pemegang jabatan saat ini & berikutnya).
 * Kolom *_user_id     = siapa yang melakukan aksi saat itu (jejak audit),
 *                       sekaligus pemilik data untuk STAF.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------- Setup jabatan (Formulir F1–F6), berversi ----------
        Schema::create('setup_jabatans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jabatan_id')->constrained('jabatans')->cascadeOnDelete();
            $table->unsignedSmallInteger('versi')->default(1);
            $table->string('status', 20)->default('draf'); // draf, diajukan, disetujui, ditolak, arsip
            $table->unsignedTinyInteger('langkah')->default(1);
            $table->string('dasar_penetapan')->nullable();          // F1
            $table->json('bawahan_ids')->nullable();                // F2 jabatan bawahan terkonfirmasi
            $table->json('tim_kerja')->nullable();                  // F2 [{nama, anggota}]
            $table->text('fungsi')->nullable();                     // F3
            $table->foreignId('plh_user_id')->nullable()->constrained('users')->nullOnDelete(); // F5
            $table->boolean('auto_terbit')->default(true);          // F5
            $table->foreignId('diisi_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('diajukan_at')->nullable();
            $table->foreignId('penyetuju_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('penyetuju_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('disetujui_at')->nullable();
            $table->text('catatan_penyetuju')->nullable();
            $table->timestamp('diingatkan_at')->nullable();
            $table->timestamps();
            $table->unique(['jabatan_id', 'versi']);
        });

        Schema::create('butir_tugas_rutins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setup_jabatan_id')->constrained('setup_jabatans')->cascadeOnDelete();
            $table->string('uraian');
            $table->string('frekuensi', 20)->default('harian'); // harian, mingguan, bulanan, kondisional
            $table->unsignedTinyInteger('hari')->nullable();    // mingguan: 1=Senin..5; bulanan: tanggal
            $table->string('output')->nullable();
            $table->foreignId('pic_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->string('kode_rhk', 20)->nullable();
            $table->string('tenggat', 5)->default('14.30');
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->timestamps();
        });

        Schema::create('rhks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setup_jabatan_id')->constrained('setup_jabatans')->cascadeOnDelete();
            $table->string('kode', 20)->nullable();
            $table->string('rhk_atasan');
            $table->string('rhk_saya');
            $table->string('indikator');
            $table->string('target_bulanan', 40);
            $table->timestamps();
        });

        // ---------- Arahan berjenjang ----------
        Schema::create('arahans', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal');
            $table->string('tingkat', 10); // kadis, eselon3, eselon4
            $table->foreignId('pengirim_jabatan_id')->constrained('jabatans')->cascadeOnDelete();
            $table->foreignId('pengirim_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('induk_id')->nullable()->constrained('arahans')->nullOnDelete();
            $table->text('isi');
            $table->timestamp('dikirim_at');
            $table->timestamp('diperbarui_at')->nullable();
            $table->timestamp('batas_at');
            $table->boolean('terlambat')->default(false);
            $table->timestamps();
            $table->unique(['tanggal', 'pengirim_jabatan_id']);
        });

        Schema::create('instruksi_prioritas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('arahan_id')->constrained('arahans')->cascadeOnDelete();
            $table->text('isi');
            $table->foreignId('tujuan_jabatan_id')->constrained('jabatans')->cascadeOnDelete();
            $table->string('tenggat', 5);
            $table->timestamp('batas_tanggap_at');
            $table->timestamp('ditanggapi_at')->nullable();
            $table->foreignId('ditanggapi_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('tindak_lanjut')->nullable();
            $table->timestamp('tuntas_at')->nullable();
            $table->string('status', 20)->default('baru'); // baru, ditanggapi, tuntas
            $table->timestamps();
        });

        // ---------- Tugas, laporan, verifikasi ----------
        Schema::create('tugas', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal');
            $table->string('judul');
            $table->text('keterangan')->nullable();
            $table->string('sumber', 20); // rutin, atasan, prioritas, inisiatif
            $table->string('output')->nullable();
            $table->string('tenggat', 5)->default('14.30');
            // Penerima: staf -> pic_user_id; pejabat -> pic_jabatan_id (pic_user_id null)
            $table->foreignId('pic_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('pic_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('pemberi_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('pemberi_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('arahan_id')->nullable()->constrained('arahans')->nullOnDelete();
            $table->foreignId('instruksi_id')->nullable()->constrained('instruksi_prioritas')->nullOnDelete();
            $table->foreignId('butir_rutin_id')->nullable()->constrained('butir_tugas_rutins')->nullOnDelete();
            $table->foreignId('induk_id')->nullable()->constrained('tugas')->nullOnDelete(); // dialihkan dari
            $table->date('dibawa_dari')->nullable(); // tugas tertunda yang terbawa
            $table->string('status', 20)->default('baru'); // baru, dilaporkan, tuntas, dikembalikan, dialihkan, batal
            $table->string('status_inisiatif', 20)->nullable(); // menunggu, disetujui, ditolak
            $table->foreignId('disetujui_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->timestamp('selesai_at')->nullable();
            $table->boolean('tepat_waktu')->nullable();
            $table->timestamps();
            $table->index(['tanggal', 'pic_user_id']);
            $table->index(['tanggal', 'pic_jabatan_id']);
        });

        Schema::create('laporans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tugas_id')->constrained('tugas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->date('tanggal');
            $table->string('status_hasil', 20); // tuntas, sebagian, kendala
            $table->text('hasil');
            $table->timestamp('dilaporkan_at');
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->unsignedInteger('akurasi_m')->nullable();
            $table->foreignId('lokasi_kerja_id')->nullable()->constrained('lokasi_kerjas')->nullOnDelete();
            $table->unsignedInteger('jarak_m')->nullable();
            $table->boolean('dalam_radius')->default(false);
            $table->boolean('dinas_luar')->default(false);
            $table->string('tujuan_dinas_luar')->nullable();
            $table->unsignedSmallInteger('jumlah_bukti')->default(0);
            $table->string('verifikasi', 20)->default('menunggu'); // menunggu, diterima, dikembalikan
            $table->foreignId('verifikator_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('verifikator_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('diverifikasi_at')->nullable();
            $table->text('catatan_verifikasi')->nullable();
            $table->timestamps();
            $table->index(['tanggal', 'verifikasi']);
        });

        Schema::create('laporan_buktis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laporan_id')->constrained('laporans')->cascadeOnDelete();
            $table->string('path');
            $table->string('nama');
            $table->string('mime', 100)->nullable();
            $table->unsignedInteger('ukuran')->default(0);
            $table->timestamps();
        });

        // ---------- SIAP + geotag ----------
        Schema::create('siaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->date('tanggal');
            $table->timestamp('waktu');
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->unsignedInteger('akurasi_m')->nullable();
            $table->foreignId('lokasi_kerja_id')->nullable()->constrained('lokasi_kerjas')->nullOnDelete();
            $table->unsignedInteger('jarak_m')->nullable();
            $table->boolean('dalam_radius')->default(false);
            $table->boolean('dinas_luar')->default(false);
            $table->string('tujuan_dinas_luar')->nullable();
            $table->boolean('terlambat')->default(false);
            $table->text('rencana_kerja')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'tanggal']);
        });

        // ---------- Checklist tim pendukung ----------
        Schema::create('checklist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jabatan_id')->constrained('jabatans')->cascadeOnDelete(); // jabatan pendukung
            $table->string('uraian');
            $table->string('batas', 5)->default('08.00');
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->boolean('aktif')->default(true);
            $table->timestamps();
        });

        Schema::create('checklist_centangs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('checklist_item_id')->constrained('checklist_items')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('tanggal');
            $table->timestamp('dicentang_at');
            $table->timestamps();
            $table->unique(['checklist_item_id', 'user_id', 'tanggal']);
        });

        Schema::create('pesan_pendukungs', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal');
            $table->text('isi');
            $table->foreignId('pengirim_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('pengirim_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // ---------- Pembinaan ----------
        Schema::create('kelompok_pembinaans', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal');
            $table->string('nama');
            $table->string('kanal', 20); // panggilan, wa
            $table->timestamp('jadwal_at');
            $table->text('pesan');
            $table->foreignId('pembuat_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('pembuat_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('kelompok_anggotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kelompok_pembinaan_id')->constrained('kelompok_pembinaans')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->string('kategori', 20); // siap, lapor, area
            $table->boolean('hadir')->nullable();
            $table->timestamps();
        });

        Schema::create('pesan_langsungs', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 20); // teguran, arahan, dialog, undangan
            $table->foreignId('pengirim_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('pengirim_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Penerima pejabat -> penerima_jabatan_id; penerima staf -> penerima_user_id
            $table->foreignId('penerima_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('penerima_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('tembusan_jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('kelompok_pembinaan_id')->nullable()->constrained('kelompok_pembinaans')->nullOnDelete();
            $table->text('isi');
            $table->string('kanal', 20)->default('brief'); // brief, brief+wa
            $table->string('konteks')->nullable();
            $table->date('tenggat')->nullable();
            $table->timestamp('dibaca_at')->nullable();
            $table->timestamp('selesai_at')->nullable();
            $table->text('catatan_selesai')->nullable();
            $table->timestamps();
        });

        // ---------- Rekap harian (dikunci 15.00) ----------
        Schema::create('rekap_harians', function (Blueprint $table) {
            $table->id();
            $table->date('tanggal');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('jabatan_id')->nullable()->constrained('jabatans')->nullOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->boolean('siap')->default(false);
            $table->boolean('siap_tepat')->default(false);
            $table->string('lokasi', 10)->nullable(); // radius, dinas, luar, null
            $table->unsignedSmallInteger('tugas_total')->default(0);
            $table->unsignedSmallInteger('tugas_tuntas')->default(0);
            $table->unsignedSmallInteger('tugas_tepat')->default(0);
            $table->unsignedSmallInteger('laporan')->default(0);
            $table->unsignedSmallInteger('laporan_bukti')->default(0);
            $table->unsignedSmallInteger('inisiatif')->default(0);
            $table->boolean('patuh')->default(true);
            $table->string('kategori', 20)->nullable(); // siap, lapor, area
            $table->unsignedTinyInteger('skor')->default(0);
            $table->timestamps();
            $table->unique(['tanggal', 'user_id']);
        });
    }

    public function down(): void
    {
        foreach (['rekap_harians', 'pesan_langsungs', 'kelompok_anggotas', 'kelompok_pembinaans', 'pesan_pendukungs',
            'checklist_centangs', 'checklist_items', 'siaps', 'laporan_buktis', 'laporans', 'tugas',
            'instruksi_prioritas', 'arahans', 'rhks', 'butir_tugas_rutins', 'setup_jabatans'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
