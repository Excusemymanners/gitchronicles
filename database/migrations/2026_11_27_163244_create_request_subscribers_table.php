<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Everyone who asked for a repository and wants to be told when it is ready: the first requester and
     * the ones who asked for the same repository later. One row per submission, so the daily limits count
     * these rows. The email address and the hashed IP live only here and are deleted with the request
     * (30 days after it was closed). "ip_hash" is an HMAC, never the address itself.
     */
    public function up(): void
    {
        Schema::create('request_subscribers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_request_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('locale', 5)->default('en');
            $table->string('ip_hash', 64);
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('request_subscribers');
    }
};
