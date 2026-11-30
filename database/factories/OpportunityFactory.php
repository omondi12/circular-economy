<?php

namespace Database\Factories;

use App\Models\Opportunity;
use App\Models\StateCorporation;
use App\Support\SalesPipeline;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Opportunity>
 */
class OpportunityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'state_corporation_id' => fn () => StateCorporation::create([
                'name' => fake()->unique()->company(), 'classification' => 'State Corporation', 'phase' => StateCorporation::PHASE_TWO,
            ])->id,
            'lot' => 1, // the client already has its lot 0 opportunity from being created
            'stage' => SalesPipeline::PROSPECTING,
            'status' => SalesPipeline::ACTIVE,
            'stage_changed_at' => now(),
        ];
    }

    public function lot(int $lot): static
    {
        return $this->state(['lot' => $lot]);
    }

    public function stage(string $stage): static
    {
        return $this->state(['stage' => $stage]);
    }
}
