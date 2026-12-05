<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Study> */
class StudyFactory extends Factory
{
    protected $model = Study::class;

    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'branch_id' => Branch::factory(),
            'payer_id' => Payer::factory(),
            'study_date' => now(),
        ];
    }
}
