<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('dictation.parts_table', 'dictation_recording_parts'), function (Blueprint $table) {
            $table->id();
            $table->foreignId('recording_id')->constrained(config('dictation.table', 'dictation_recordings'))->cascadeOnDelete();
            $table->unsignedSmallInteger('index');
            $table->unsignedInteger('offset_ms');
            $table->unsignedInteger('duration_ms');
            $table->string('disk', 64);
            $table->string('path', 512);
            $table->string('mime', 64)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('status', 16)->default('pending');
            $table->text('transcript')->nullable();
            $table->text('raw_text')->nullable();
            $table->json('segments')->nullable();
            $table->string('detected_language', 8)->nullable();
            $table->json('warnings')->nullable();
            $table->string('engine_model', 128)->nullable();
            $table->unsignedInteger('engine_ms')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['recording_id', 'index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('dictation.parts_table', 'dictation_recording_parts'));
    }
};
