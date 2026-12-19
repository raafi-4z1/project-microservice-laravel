<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Izin keluar bisa dibatalkan (DELETE absensi/keluar/{id}, sejak 2026-12-19): soft delete, supaya
 * catatan yang dibatalkan tetap ada untuk ditelusuri. Siapa yang membatalkan dicatat audit Gateway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absensi_keluar', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('absensi_keluar', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
