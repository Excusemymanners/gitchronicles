<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * An upload of a repository bundle to the public server. "manifest_hash" identifies the bundle, so the
     * same upload started again is the same row (resume). "received_chunks" lists the chunk numbers already
     * stored. State: open (receiving), imported, failed.
     */
    public function up(): void
    {
        Schema::create('sync_uploads', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('full_name');
            $table->foreignId('repository_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('manifest_hash', 64)->index();
            $table->json('manifest');
            $table->unsignedBigInteger('total_bytes');
            $table->unsignedInteger('chunk_count');
            $table->json('received_chunks');
            $table->string('state')->default('open')->index();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_uploads');
    }
};
