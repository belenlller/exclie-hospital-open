<?php

namespace Database\Factories;

use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Paciente de PRUEBA. Datos ficticios: nunca CURP, NSS ni RFC reales —
 * ni siquiera inventados con formato válido, para que no se puedan confundir.
 *
 * @extends Factory<Patient>
 */
class PatientFactory extends Factory
{
    protected $model = Patient::class;

    public function definition(): array
    {
        return [
            'first_name' => $this->faker->firstName(),
            'paternal_last_name' => $this->faker->lastName(),
            'maternal_last_name' => $this->faker->lastName(),
            'birth_date' => $this->faker->dateTimeBetween('-70 years', '-18 years')->format('Y-m-d'),
            'gender' => $this->faker->randomElement(['F', 'M']),
            'municipality' => 'Chihuahua',
            'state' => 'Chihuahua',
            'phone_primary' => '6140000000',
        ];
    }
}
