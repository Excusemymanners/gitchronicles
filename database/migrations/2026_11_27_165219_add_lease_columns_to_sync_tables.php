<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A claim is a lease: "claim_token" names the current claim (an upload must carry it), "heartbeat_at" is when the
     * worker last said it is still working, "release_count" how many times the lease was taken back.
     * The worker remembers the token of each claim it holds.
     */
    public function up(): void
    {
        Schema::table('repository_requests', function (Blueprint $table) {
            $table->string('claim_token', 64)->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->unsignedSmallInteger('release_count')->default(0);
        });

        Schema::table('sync_publications', function (Blueprint $table) {
            $table->string('claim_token', 64)->nullable();
        });

        Schema::table('sync_uploads', function (Blueprint $table) {
            $table->string('claim_token', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repository_requests', function (Blueprint $table) {
            $table->dropColumn(['claim_token', 'heartbeat_at', 'release_count']);
        });

        Schema::table('sync_publications', function (Blueprint $table) {
            $table->dropColumn('claim_token');
        });

        Schema::table('sync_uploads', function (Blueprint $table) {
            $table->dropColumn('claim_token');
        });
    }
};
