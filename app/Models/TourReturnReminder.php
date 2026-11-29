<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TourReturnReminder extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'doctor_id', 'follow_up_id', 'destination', 'walk_minutes', 'return_at', 'remind_at', 'sent_at'];

    protected function casts(): array
    {
        return ['return_at' => 'datetime', 'remind_at' => 'datetime', 'sent_at' => 'datetime', 'walk_minutes' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(AccountMaster::class, 'doctor_id');
    }
}
