<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mitra_sertifikat_designs')) return;
        Schema::create('mitra_sertifikat_designs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('mitra_id')->unique();
            $table->string('logo_file')->nullable();
            $table->string('nama_organisasi')->nullable();
            $table->text('ucapan')->nullable();
            $table->string('status')->default('pending');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mitra_sertifikat_designs');
    }
};
