<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pelapor dapat merevisi laporan (hasil, status, bukti) selama belum diverifikasi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laporans', function (Blueprint $table) {
            $table->timestamp('direvisi_at')->nullable()->after('dilaporkan_at');
            $table->unsignedTinyInteger('jumlah_revisi')->default(0)->after('direvisi_at');
        });
    }

    public function down(): void
    {
        Schema::table('laporans', fn (Blueprint $table) => $table->dropColumn(['direvisi_at', 'jumlah_revisi']));
    }
};
