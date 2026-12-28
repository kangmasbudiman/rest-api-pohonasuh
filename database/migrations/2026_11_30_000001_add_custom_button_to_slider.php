<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('slider', 'button_label')) {
            Schema::table('slider', function (Blueprint $table) {
                $table->string('button_label')->nullable()->after('gambar');
                $table->string('button_url')->nullable()->after('button_label');
                $table->boolean('button_aktif')->default(false)->after('button_url');
            });
        }
    }

    public function down(): void
    {
        Schema::table('slider', function (Blueprint $table) {
            $table->dropColumn(['button_label', 'button_url', 'button_aktif']);
        });
    }
};
