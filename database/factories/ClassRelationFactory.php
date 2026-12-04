<?php

namespace Database\Factories;

use App\Models\ClassRelation;
use App\Models\RepositoryFile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassRelation>
 */
class ClassRelationFactory extends Factory
{
    /**
     * Define the model's default state: a class that creates another one.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repository_file_id' => RepositoryFile::factory(),
            'repository_id' => fn (array $attributes) => RepositoryFile::find($attributes['repository_file_id'])->repository_id,
            'class_name' => 'TaskService',
            'kind' => 'creates',
            'name' => 'TaskItem',
            'line' => fake()->numberBetween(1, 200),
        ];
    }
}
