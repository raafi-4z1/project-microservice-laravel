<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jam pelajaran dihapus secara soft delete, seperti jadwal.
 *
 * Jadwal yang sudah dihapus tetap tampil di endpoint riwayat dan menunjuk baris jam ini. Dulu jam
 * dihapus permanen, jadi hapus jam ditolak 409 selama riwayat itu ada, padahal jadwalnya sudah
 * dihapus dan pengguna tak punya cara lain (temuan app 2026-12-19). Kini jam boleh dihapus bila
 * tak dipakai jadwal AKTIF, dan riwayatnya tetap bisa menampilkan jam ke-berapa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jam_pelajaran', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('jam_pelajaran', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
