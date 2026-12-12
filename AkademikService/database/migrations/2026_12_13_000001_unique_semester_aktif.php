<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satu baris per (tahun_ajaran, semester).
 *
 * Dulu `POST semester/aktif` selalu INSERT, jadi mengaktifkan ulang semester lama
 * menambah baris baru dan riwayat semester di app berulang (temuan app 2026-12-12).
 *
 * Duplikat dibersihkan dulu — disisakan baris yang AKTIF, atau bila tak ada yang aktif
 * baris tertua (tanggal aslinya). Tidak ada tabel lain yang merujuk id tabel ini.
 * Penghapusan ini tidak bisa dibatalkan oleh down(): backup database sebelum migrate.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('semester_aktif')
            ->orderByDesc('is_aktif')->orderBy('id')
            ->get(['id', 'tahun_ajaran', 'semester'])
            ->groupBy(fn ($r) => $r->tahun_ajaran . '|' . $r->semester)
            ->each(function ($grup) {
                $buang = $grup->slice(1)->pluck('id');
                if ($buang->isNotEmpty()) {
                    DB::table('semester_aktif')->whereIn('id', $buang)->delete();
                }
            });

        Schema::table('semester_aktif', function (Blueprint $table) {
            $table->unique(['tahun_ajaran', 'semester'], 'unique_semester_periode');
        });
        // Tercakup indeks unik di atas.
        Schema::table('semester_aktif', function (Blueprint $table) {
            $table->dropIndex('idx_sa_periode');
        });
    }

    public function down(): void
    {
        Schema::table('semester_aktif', function (Blueprint $table) {
            $table->index(['tahun_ajaran', 'semester'], 'idx_sa_periode');
        });
        Schema::table('semester_aktif', function (Blueprint $table) {
            $table->dropUnique('unique_semester_periode');
        });
    }
};
