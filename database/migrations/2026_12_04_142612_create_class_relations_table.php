<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * How the classes of a repository fit together, as the code analyzer read it: one row per fact about a class
     * (class_name), found at a line of a file. "kind" is extends, implements, inherits (the syntax does not say
     * which), includes (a trait or mixin), creates, uses, or method (a public method; "name" is then the method).
     * The names are not resolved here: a fact may sit in another file than its class (a Rust `impl`, a C++
     * `Class::method`), and the class it names may be added later, so App\Analysis\ClassGraph resolves them when
     * they are read, like the imports. The rows are written again at every analysis.
     */
    public function up(): void
    {
        Schema::create('class_relations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repository_file_id')->constrained()->cascadeOnDelete();
            $table->string('class_name');
            $table->string('kind', 20);
            $table->string('name');
            $table->unsignedInteger('line');

            $table->index('repository_id');
            $table->index('repository_file_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('class_relations');
    }
};
