<?php

namespace App\Services\Field;

use App\Jobs\SendApprovalPush;
use App\Models\Tenant;
use App\Models\TourReturnReminder;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;

class TourReturnNotifications
{
    private function due(): Builder
    {
        return TourReturnReminder::query()->whereNull('sent_at')->where('remind_at', '<=', now())
            ->where('return_at', '>', now());
    }

    public function sendDue(): void
    {
        $this->due()->eachById(fn (TourReturnReminder $candidate) => $this->send($candidate));
    }

    public function send(TourReturnReminder $candidate): void
    {
        $candidate->getConnection()->transaction(function () use ($candidate): void {
            $reminder = $this->due()->with(['doctor', 'user'])->lockForUpdate()->find($candidate->id);
            if (! $reminder) {
                return;
            }

            $reminder->update(['sent_at' => now()]);
            $user = $reminder->user;
            if (! $user || ! $user->canAccessBusinessPage('View:TodaysTour')) {
                return;
            }

            $base = url('/');
            if ($domain = Tenant::current()?->domain) {
                $base = parse_url($base, PHP_URL_SCHEME).'://'.$domain;
            }
            $url = $base.route('filament.admin.pages.todays-tour', absolute: false);
            $title = 'Time to return to the clinic';
            $body = 'Be back at '.($reminder->doctor?->name ?? 'the clinic').' by '.$reminder->return_at->format('H:i').'.';

            $user->notifyNow(Notification::make()->title($title)->body(e($body))->warning()
                ->actions([Action::make('tour')->label('Today’s Tour')->url($url)->markAsRead()])->toDatabase());

            if (config('services.firebase.enabled')) {
                SendApprovalPush::dispatch($user->id, [
                    'title' => $title, 'body' => $body, 'url' => $url, 'screen' => 'todays-tour',
                    'reminder_id' => (string) $reminder->id, 'user_id' => (string) $user->id,
                    'expires_at' => (string) $reminder->return_at->timestamp,
                    'field_url' => $base.route('field', absolute: false),
                    'company_domain' => (string) parse_url($base, PHP_URL_HOST),
                ])->onConnection(config('services.firebase.queue_connection'))->onQueue(config('services.firebase.queue'))->afterCommit();
            }
        });
    }
}
