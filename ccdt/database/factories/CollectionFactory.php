<?php

namespace Database\Factories;

use App\Models\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data for App\Models\Collection. Replaces the pre-Laravel 8
 * $factory->define() definition in ModelFactory.php.
 */
class CollectionFactory extends Factory
{
    protected $model = Collection::class;

    public function definition()
    {
        return [
            'clctnName' => $this->faker->name,
            'isCms' => false,
        ];
    }
}
