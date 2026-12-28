<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mitra_landing_settings')) {
            Schema::create('mitra_landing_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('mitra_faqs')) {
            Schema::create('mitra_faqs', function (Blueprint $table) {
                $table->id();
                $table->text('pertanyaan_id');
                $table->text('jawaban_id');
                $table->text('pertanyaan_en')->nullable();
                $table->text('jawaban_en')->nullable();
                $table->integer('urutan')->default(0);
                $table->boolean('aktif')->default(true);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mitra_faqs');
        Schema::dropIfExists('mitra_landing_settings');
    }
};
