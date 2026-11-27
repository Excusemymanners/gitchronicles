<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A request for a repository, made on the public server. "token" is the unguessable part of the status page
     * address. "repository_id" is the published copy, set when the request becomes "published" (it is cleared
     * when that copy is deleted). "closed_at" is when it reached a final state: the privacy prune counts from it.
     */
    public function up(): void
    {
        Schema::create('repository_requests', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->string('owner');
            $table->string('name');
            $table->string('url')->index();
            $table->string('state')->default('received')->index();
            $table->text('failure_reason')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('repository_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('repository_requests');
    }
};
