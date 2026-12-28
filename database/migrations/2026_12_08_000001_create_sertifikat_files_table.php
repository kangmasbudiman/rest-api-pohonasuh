<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sertifikat_files')) return;
        Schema::create('sertifikat_files', function (Blueprint $table) {
            $table->id();
            $table->string('certnum', 20)->index();
            $table->string('desa', 100)->nullable();
            $table->string('tahun', 4)->nullable();
            $table->string('file_jpg')->nullable();
            $table->string('file_pdf')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sertifikat_files');
    }
};
