<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hasil analisa AI (Claude) untuk tiap huruf Nilai BRIEF per minggu & lingkup:
 * kesimpulan, penyebab utama, dan upaya pimpinan. Satu baris per (huruf, minggu, lingkup);
 * analisa ulang menimpa baris yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analisa_briefs', function (Blueprint $table) {
            $table->id();
            $table->char('huruf', 1); // B, R, I, E, F
            $table->date('minggu'); // Senin minggu yang dianalisa
            $table->date('sampai')->nullable(); // data dihitung s.d. tanggal ini
            $table->string('lingkup', 40)->default('kantor'); // kantor | jabatan:{id}
            $table->string('status', 10)->default('proses'); // proses, selesai, gagal
            $table->unsignedTinyInteger('skor')->nullable();
            $table->text('kesimpulan')->nullable();
            $table->json('penyebab')->nullable();
            $table->json('upaya')->nullable();
            $table->json('data')->nullable(); // data olahan yang dikirim ke AI (tanpa nama/NIP)
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('token_masuk')->default(0);
            $table->unsignedInteger('token_keluar')->default(0);
            $table->text('galat')->nullable();
            $table->date('agenda_tanggal')->nullable(); // dijadikan agenda arahan pada tanggal ini
            $table->foreignId('diminta_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('diminta_at')->nullable();
            $table->timestamp('selesai_at')->nullable();
            $table->timestamps();
            $table->unique(['huruf', 'minggu', 'lingkup']);
            $table->index('agenda_tanggal');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analisa_briefs');
    }
};
