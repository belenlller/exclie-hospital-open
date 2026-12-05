<?php

namespace Database\Factories;

use App\Models\Payer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Payer> */
class PayerFactory extends Factory
{
    protected $model = Payer::class;

    public function definition(): array
    {
        return ['name' => 'Público en General'];
    }
}
