<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tour_return_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained('account_masters')->cascadeOnDelete();
            $table->foreignId('follow_up_id')->nullable()->constrained()->nullOnDelete();
            $table->string('destination')->nullable();
            $table->unsignedSmallInteger('walk_minutes')->default(0);
            $table->timestamp('return_at');
            $table->timestamp('remind_at');
            $table->timestamp('sent_at')->nullable();
            $table->index(['sent_at', 'remind_at']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tour_return_reminders');
    }
};
