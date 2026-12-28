<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tagging_templates')) return;
        Schema::create('tagging_templates', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->string('file');
            $table->boolean('aktif')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tagging_templates');
    }
};
