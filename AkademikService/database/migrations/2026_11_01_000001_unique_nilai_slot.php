<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satu nilai per (siswa_kelas, pengampu) — termasuk baris terhapus, karena
 * NilaiController::store memulihkan baris lama alih-alih membuat baru.
 *
 * Dulu hanya indeks biasa: dua request nyaris bersamaan (ketuk "Simpan" dua kali di
 * app) sama-sama lolos cek "sudah ada?" lalu sama-sama INSERT -> dua baris nilai untuk
 * mapel yang sama -> raport mendobel mapel & rata-rata/ranking ikut miring.
 *
 * Unik dibuat DULU, baru indeks lama dibuang: foreign key siswa_kelas_id boleh jadi
 * bersandar pada idx_nilai_slot, dan MySQL menolak membuangnya tanpa pengganti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nilai', function (Blueprint $table) {
            $table->unique(['siswa_kelas_id', 'pengampu_mapel_id'], 'unique_nilai_slot');
        });
        Schema::table('nilai', function (Blueprint $table) {
            $table->dropIndex('idx_nilai_slot');
        });
    }

    public function down(): void
    {
        Schema::table('nilai', function (Blueprint $table) {
            $table->index(['siswa_kelas_id', 'pengampu_mapel_id'], 'idx_nilai_slot');
        });
        Schema::table('nilai', function (Blueprint $table) {
            $table->dropUnique('unique_nilai_slot');
        });
    }
};
