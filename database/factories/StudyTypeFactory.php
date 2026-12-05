<?php

namespace Database\Factories;

use App\Models\Modality;
use App\Models\StudyType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StudyType> */
class StudyTypeFactory extends Factory
{
    protected $model = StudyType::class;

    public function definition(): array
    {
        return [
            'name' => 'Rinoplastia funcional',
            'modality_id' => Modality::factory(),
        ];
    }
}
