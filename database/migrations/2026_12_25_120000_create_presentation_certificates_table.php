<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('presentation_certificates', function (Blueprint $table) {
            $table->id();
            $table->string('baby_name', 120);
            $table->date('birth_date');
            $table->date('presentation_date');
            $table->char('fingerprint', 64)->unique();
            $table->longText('png_base64');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('presentation_certificates');
    }
};
