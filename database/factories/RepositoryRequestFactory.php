<?php

namespace Database\Factories;

use App\Enums\RequestState;
use App\Models\RepositoryRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepositoryRequest>
 */
class RepositoryRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $owner = fake()->unique()->slug(2, false);
        $name = fake()->slug(2, false);

        return [
            'owner' => $owner,
            'name' => $name,
            'url' => "https://github.com/{$owner}/{$name}",
            'state' => RequestState::Received,
            'note' => null,
        ];
    }

    /**
     * A request already in this state (closed ones get their closing time).
     */
    public function inState(RequestState $state): static
    {
        return $this->state(fn (): array => ['state' => $state, 'closed_at' => $state->isClosed() ? now() : null]);
    }
}
