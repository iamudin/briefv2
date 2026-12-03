<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log pengiriman WhatsApp lewat WA gateway mimamch/wa-gateway v5 (diadopsi dari newbrief).
 * subject = data sumber (surat masuk / disposisi) agar status kirimnya tampil di daftar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_pesans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tujuan', 30);
            $table->text('teks');
            $table->string('jenis', 30)->default('info'); // arsip_paraf | arsip_kadis | disposisi | uji
            $table->string('status', 10)->default('antre'); // antre | terkirim | gagal | dilewati
            $table->unsignedTinyInteger('percobaan')->default(0);
            $table->text('galat')->nullable();
            $table->string('gateway_id', 100)->nullable(); // data.key.id dari wa-gateway (untuk webhook message.status)
            $table->timestamp('terkirim_at')->nullable();
            $table->nullableMorphs('subject');
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_pesans');
    }
};
