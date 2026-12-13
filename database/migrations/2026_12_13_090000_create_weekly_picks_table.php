<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The „Top săptămânal” (weekly top): every Monday `weekly:pick` writes down the ten repositories that gained the most
     * stars in the „Descoperă” ranking of the last 7 days and sends them to be documented. A row keeps what the ranking
     * said that week (stars, growth, description), so an old week still reads the same when the repository changed since.
     * The documented copy is found by "url" when the page is shown; "repository_request_id" is only the request that was
     * made for it (cleared when the request is pruned).
     */
    public function up(): void
    {
        Schema::create('weekly_picks', function (Blueprint $table) {
            $table->id();
            $table->date('week_start')->index();
            $table->unsignedTinyInteger('position');
            $table->string('full_name');
            $table->string('url')->index();
            $table->text('description')->nullable();
            $table->string('language')->nullable();
            $table->unsignedInteger('stars');
            $table->integer('growth')->nullable();
            $table->foreignId('repository_request_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['week_start', 'position']);
            $table->unique(['week_start', 'url']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('weekly_picks');
    }
};
