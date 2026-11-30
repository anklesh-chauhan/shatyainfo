<?php

namespace App\Services\Field;

use App\Models\AccountMaster;
use App\Models\FollowUp;
use App\Models\FollowUpStatus;
use App\Models\Lead;
use App\Models\SalesTourPlanDetail;
use App\Models\TourReturnReminder;
use App\Models\User;
use App\Models\Visit;
use App\Services\Reports\OverdueFollowUpQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class BackByService
{
    public const TASK_MINUTES = 10;

    public const BUFFER_MINUTES = 5;

    public static function supportsAccount(AccountMaster $account): bool
    {
        return in_array(strtolower(trim($account->typeMaster?->name ?? '')), [
            'doctor', 'hospital', 'clinic', 'nursing home', 'institution / government hospital',
        ], true);
    }

    public function preview(User $user, array $input): array
    {
        abort_unless($user->canAccessBusinessPage('View:TodaysTour'), 403);
        $return = Carbon::parse($input['return_at'])->setTimezone(config('app.timezone'));
        $now = now();
        if (! $return->isSameDay($now) || $return->lessThanOrEqualTo($now)) {
            throw ValidationException::withMessages(['return_at' => 'Choose a future return time today.']);
        }

        $detail = SalesTourPlanDetail::query()->whereDate('date', $now)
            ->whereHas('tourPlan', fn (Builder $q) => $q->where('user_id', $user->id))
            ->findOrFail($input['detail_id']);
        $patch = $detail->patches()->whereKey($input['patch_id'])->firstOrFail();
        $doctor = $patch->companies()->with('typeMaster')->whereKey($input['doctor_id'])->firstOrFail();
        abort_unless(self::supportsAccount($doctor), 404);
        $closed = Visit::query()->where('employee_id', $user->id)
            ->where('sales_tour_plan_detail_id', $detail->id)->where('patch_id', $patch->id)
            ->whereIn('visit_status', ['completed', 'cancelled', 'checked_out_pending'])
            ->whereHas('visitables', fn (Builder $q) => $q->where('visitable_type', AccountMaster::class)->where('visitable_id', $doctor->id))
            ->exists();
        if ($closed) {
            throw ValidationException::withMessages(['doctor_id' => 'This visit has already ended.']);
        }

        $available = (int) $now->diffInMinutes($return);
        $suggestion = $available >= self::TASK_MINUTES + self::BUFFER_MINUTES
            ? $this->suggestion($user, $doctor, $patch->companies()->get()->keyBy('id'), $available)
            : null;
        if ($suggestion) {
            $duration = 2 * $suggestion['walk_minutes'] + self::TASK_MINUTES;
            $suggestion['estimated_return_at'] = $now->copy()->addMinutes($duration)->toIso8601String();
            $suggestion['spare_minutes'] = $available - $duration;
        }

        return [
            'doctor' => $doctor->name, 'return_at' => $return->toIso8601String(),
            'suggestion' => $suggestion,
            'task_minutes' => self::TASK_MINUTES, 'buffer_minutes' => self::BUFFER_MINUTES,
        ];
    }

    private function suggestion(User $user, AccountMaster $doctor, Collection $accounts, int $available): ?array
    {
        if (! $user->can(['ViewAny:FollowUp', 'View:FollowUp', 'Update:FollowUp'])) {
            return null;
        }

        $query = FollowUp::query()->where('user_id', $user->id)
            ->where(fn (Builder $q) => $q->whereNull('follow_up_status_id')
                ->orWhereHas('status', fn (Builder $s) => $s->whereNotIn('name', OverdueFollowUpQuery::CLOSED_STATUSES)))
            ->whereIn('followupable_type', [Lead::class, Visit::class, AccountMaster::class])
            ->with(['followupable' => fn (MorphTo $target) => $target->morphWith([Visit::class => ['visitables']]), 'media:id,name'])
            ->orderByRaw('COALESCE(next_follow_up_date, follow_up_date)')->orderBy('id');
        app(OverdueFollowUpQuery::class)->period($query, null, today()->toDateString());

        $remote = null;
        $nearby = null;
        foreach ($query->lazy(100) as $task) {
            $target = $task->followupable;
            if (! $target) {
                continue;
            }
            $accountId = match (true) {
                $target instanceof Visit => $target->visitables->firstWhere('visitable_type', AccountMaster::class)?->visitable_id,
                $target instanceof Lead => $target->account_master_id,
                default => $target->id,
            };
            $account = $accounts->get($accountId);
            $medium = $task->getRelation('media')?->name;
            $option = ['id' => $task->id, 'label' => $task->interaction ?: 'Follow-up #'.$task->id,
                'account' => $account?->name, 'walk_minutes' => 0];
            if (in_array($medium, ['Phone Call', 'Email', 'WhatsApp', 'Social Media'], true)) {
                $remote ??= $option + ['mode' => 'remote', 'medium' => $medium];

                continue;
            }
            if (! $account || $account->is($doctor) || ! $this->hasLocation($doctor) || ! $this->hasLocation($account)) {
                continue;
            }
            $meters = FieldGeoFenceService::distance($doctor->geo_latitude, $doctor->geo_longitude, $account->geo_latitude, $account->geo_longitude);
            // Allow for indirect streets at a walking speed of 60 metres per minute.
            $walk = max(1, (int) ceil($meters * 1.5 / 60));
            if ($walk <= 15 && 2 * $walk + self::TASK_MINUTES + self::BUFFER_MINUTES <= $available
                && ($nearby === null || $walk < $nearby['walk_minutes'])) {
                $option['walk_minutes'] = $walk;
                $nearby = $option + ['mode' => 'walk', 'medium' => $medium];
            }
        }

        return $nearby ?? $remote;
    }

    private function hasLocation(AccountMaster $account): bool
    {
        return is_numeric($account->geo_latitude) && abs($account->geo_latitude) <= 90
            && is_numeric($account->geo_longitude) && abs($account->geo_longitude) <= 180
            && ((float) $account->geo_latitude !== 0.0 || (float) $account->geo_longitude !== 0.0);
    }

    public function save(User $user, array $input): array
    {
        $preview = $this->preview($user, $input);
        $return = Carbon::parse($preview['return_at']);
        $task = $input['follow_up_id'] ?? null;
        if ($task !== null && (int) $task !== ($preview['suggestion']['id'] ?? null)) {
            throw ValidationException::withMessages(['follow_up_id' => 'The suggested follow-up has changed. Check the available time again.']);
        }
        $walk = $task === null ? 0 : $preview['suggestion']['walk_minutes'];

        $destination = $task === null ? null : $preview['suggestion']['account'];

        return $user->getConnection()->transaction(function () use ($user, $input, $return, $task, $walk, $destination): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = TourReturnReminder::query()->where('user_id', $user->id)->first();
            if ($existing && $existing->return_at->isFuture()) {
                if ($existing->return_at->equalTo($return) && $existing->doctor_id == $input['doctor_id'] && $existing->follow_up_id == $task) {
                    return $this->payload($existing);
                }
                throw ValidationException::withMessages(['return_at' => 'You already have a return reminder. Clear it before setting another.']);
            }
            $existing?->delete();
            $reminder = TourReturnReminder::query()->create(['user_id' => $user->id, 'doctor_id' => $input['doctor_id'],
                'follow_up_id' => $task, 'destination' => $destination, 'walk_minutes' => $walk, 'return_at' => $return,
                'remind_at' => $return->copy()->subMinutes($walk + self::BUFFER_MINUTES)->max(now())]);
            if ($reminder->remind_at->lessThanOrEqualTo(now())) {
                app(TourReturnNotifications::class)->send($reminder);
            }

            return $this->payload($reminder);
        });
    }

    public function active(User $user): ?array
    {
        abort_unless($user->canAccessBusinessPage('View:TodaysTour'), 403);
        $reminder = TourReturnReminder::query()->with('doctor')->where('user_id', $user->id)
            ->where('return_at', '>=', today())->first();

        return $reminder ? $this->payload($reminder) : null;
    }

    private function payload(TourReturnReminder $reminder): array
    {
        $task = $reminder->follow_up_id && $reminder->user->can(['ViewAny:FollowUp', 'View:FollowUp', 'Update:FollowUp'])
            ? FollowUp::query()->where('user_id', $reminder->user_id)->find($reminder->follow_up_id)
            : null;

        return ['id' => $reminder->id, 'doctor' => $reminder->doctor?->name ?? 'the clinic',
            'return_at' => $reminder->return_at->toIso8601String(), 'remind_at' => $reminder->remind_at->toIso8601String(),
            'follow_up_id' => $task?->id, 'follow_up' => $task ? ($task->interaction ?: 'Follow-up #'.$task->id) : null,
            'destination' => $task ? $reminder->destination : null, 'walk_minutes' => $reminder->walk_minutes];
    }

    public function finish(User $user, int $id): void
    {
        abort_unless($user->canAccessBusinessPage('View:TodaysTour') && $user->can(['ViewAny:FollowUp', 'View:FollowUp', 'Update:FollowUp']), 403);
        $user->getConnection()->transaction(function () use ($user, $id): void {
            $reminder = TourReturnReminder::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            if (! $reminder->follow_up_id) {
                return;
            }
            $task = FollowUp::query()->where('user_id', $user->id)->with('status')->lockForUpdate()->findOrFail($reminder->follow_up_id);
            if (! in_array($task->getRelation('status')?->name, OverdueFollowUpQuery::CLOSED_STATUSES, true)) {
                $status = FollowUpStatus::query()->whereIn('name', ['Completed', 'Closed', 'Done'])->orderBy('id')->first();
                if (! $status) {
                    throw ValidationException::withMessages(['follow_up_id' => 'Configure a completed or closed follow-up status first.']);
                }
                app(FieldFollowUpService::class)->update($user, $task, ['follow_up_status_id' => $status->id]);
            }
            $reminder->update(['follow_up_id' => null]);
        });
    }

    public function dismiss(User $user, int $id): void
    {
        abort_unless($user->canAccessBusinessPage('View:TodaysTour'), 403);
        TourReturnReminder::query()->where('user_id', $user->id)->whereKey($id)->delete();
    }
}
