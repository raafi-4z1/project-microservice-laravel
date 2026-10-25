<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // NIP PNS 18 digit (mis. 192035302035300000) tidak muat di kolom 16 karakter:
        // MySQL menolak dengan "Data too long" dan form Tambah Guru dibalas 500.
        // Disamakan dengan karyawans.nip (20). Index unique-nya tidak ikut berubah.
        Schema::table('gurus', function (Blueprint $table) {
            $table->string('nip', 20)->change();
        });
    }

    public function down(): void
    {
        Schema::table('gurus', function (Blueprint $table) {
            $table->string('nip', 16)->change();
        });
    }
};
