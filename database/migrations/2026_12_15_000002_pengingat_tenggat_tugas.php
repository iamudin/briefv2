<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengingat laporan per tenggat tugas: 15 menit sebelum tenggat, tugas yang belum dilaporkan dengan tenggat
 * yang sama dirangkum dalam satu notifikasi per orang. Kolom ini menandai tugas yang sudah diingatkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tugas', function (Blueprint $table) {
            $table->timestamp('pengingat_lapor_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tugas', function (Blueprint $table) {
            $table->dropColumn('pengingat_lapor_at');
        });
    }
};
