<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengiriman WhatsApp bertahap (anti-blokir): tiap pesan diberi jadwal kirim berjeda acak, sehingga
 * notifikasi massal (mis. pengingat SIAP ke ±90 pegawai) tidak keluar dari satu nomor dalam beberapa detik.
 * Status baru "ditahan" dipakai saat rem darurat aktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_pesans', function (Blueprint $table) {
            $table->timestamp('jadwal_at')->nullable()->after('percobaan');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_pesans', function (Blueprint $table) {
            $table->dropColumn('jadwal_at');
        });
    }
};
