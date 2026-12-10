<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('missions', function (Blueprint $table) {
            // Cara progres misi dihitung otomatis oleh sistem.
            // login        = membuka aplikasi / login harian
            // setor        = jumlah transaksi setor yang disetujui
            // kuis         = jumlah kuis yang lulus
            // tukar_reward = jumlah penukaran reward yang selesai
            $table->string('syarat')->default('manual')->after('tipe');
        });

        // Isi data lama supaya misi yang sudah ada tetap berjalan.
        DB::table('missions')
            ->whereRaw('LOWER(judul) LIKE ?', ['%login%'])
            ->update(['syarat' => 'login']);

        DB::table('missions')
            ->whereRaw('LOWER(judul) LIKE ?', ['%kuis%'])
            ->update(['syarat' => 'kuis']);

        DB::table('missions')
            ->whereRaw('LOWER(judul) LIKE ?', ['%setor%'])
            ->update(['syarat' => 'setor']);
    }

    public function down(): void
    {
        Schema::table('missions', function (Blueprint $table) {
            $table->dropColumn('syarat');
        });
    }
};
