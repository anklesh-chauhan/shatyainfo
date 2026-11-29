<?php

namespace Database\Factories;

use App\Models\AccountMaster;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class TourReturnReminderFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'doctor_id' => AccountMaster::factory(),
            'return_at' => now()->addMinutes(30), 'remind_at' => now()->addMinutes(25)];
    }
}
