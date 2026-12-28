<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('mitra_faqs')->count() > 0) return;
        DB::table('mitra_faqs')->insert([
            [
                'pertanyaan_id' => 'Siapa yang dapat menjadi Mitra Pohon Asuh?',
                'jawaban_id' => 'Siapa saja: perusahaan, organisasi, komunitas, lembaga pendidikan, institusi pemerintah, dan lembaga desa.',
                'pertanyaan_en' => 'Who can become a Pohon Asuh partner?',
                'jawaban_en' => 'Anyone: companies, organizations, communities, educational institutions, government institutions, and village institutions.',
                'urutan' => 1,
                'aktif' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'pertanyaan_id' => 'Apakah Mitra dapat membuat lebih dari satu program?',
                'jawaban_id' => 'Ya. Satu akun mitra dapat mengelola beberapa program, masing-masing dengan periode, pengadopsi, dan desain tagging sendiri.',
                'pertanyaan_en' => 'Can a partner create more than one program?',
                'jawaban_en' => 'Yes. One partner account can manage several programs, each with its own period, adopters, and tagging design.',
                'urutan' => 2,
                'aktif' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'pertanyaan_id' => 'Bisakah desain tagging pohon disesuaikan dengan identitas organisasi?',
                'jawaban_id' => 'Tentu. Anda dapat mengunggah desain tagging sendiri atau memilih template standar dari platform.',
                'pertanyaan_en' => "Can tree tagging design be customized with the organization's identity?",
                'jawaban_en' => "Yes. You can upload your own tagging design or choose the platform's standard template.",
                'urutan' => 3,
                'aktif' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'pertanyaan_id' => 'Bagaimana Mitra memantau dampak program?',
                'jawaban_id' => 'Melalui halaman Laporan di portal mitra Anda — menampilan total pohon ditahan, adopsi tercatat, sertifikat terbit, rekap per program, dan ekspor CSV.',
                'pertanyaan_en' => 'How does a partner monitor program impact?',
                'jawaban_en' => 'Through the Report page in your partner portal — showing total trees held, adoptions recorded, certificates issued, per-program recap, and CSV export.',
                'urutan' => 4,
                'aktif' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
    }
};
