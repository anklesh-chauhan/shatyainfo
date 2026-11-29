<?php

namespace Database\Seeders;

use App\Models\AccountMaster;
use App\Models\TourReturnReminder;
use Illuminate\Database\Seeder;

class TourReturnReminderSeeder extends Seeder
{
    public function run(): void
    {
        $doctor = AccountMaster::query()->whereNotNull('owner_id')
            ->whereHas('typeMaster', fn ($query) => $query->where('name', 'Doctor'))->first();

        if ($doctor) {
            TourReturnReminder::query()->firstOrCreate(['user_id' => $doctor->owner_id], [
                'doctor_id' => $doctor->id, 'return_at' => yesterday()->setTime(11, 0),
                'remind_at' => yesterday()->setTime(10, 55), 'sent_at' => yesterday()->setTime(10, 55),
            ]);
        }
    }
}
