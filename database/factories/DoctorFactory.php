<?php

namespace Database\Factories;

use App\Models\Doctor;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Doctor> */
class DoctorFactory extends Factory
{
    protected $model = Doctor::class;

    public function definition(): array
    {
        return [
            'name' => 'Dr. '.$this->faker->firstName().' '.$this->faker->lastName(),
            'specialty' => 'Cirugía plástica y reconstructiva',
            'professional_id' => (string) $this->faker->numberBetween(1000000, 9999999),
            'active' => true,
        ];
    }
}
