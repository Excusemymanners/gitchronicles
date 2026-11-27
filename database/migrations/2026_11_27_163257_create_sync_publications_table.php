<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * On the worker: the requests of the public server this computer claimed. "remote_request_id" is the id
     * on the public server; "repository_id" is the local repository that is processed for it. State:
     * processing, pushing (the bundle is being uploaded), published, failed.
     */
    public function up(): void
    {
        Schema::create('sync_publications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('remote_request_id')->unique();
            $table->foreignId('repository_id')->nullable()->constrained()->nullOnDelete();
            $table->string('state')->default('processing')->index();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_publications');
    }
};
