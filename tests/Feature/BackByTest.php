<?php

use App\Filament\Pages\TodaysTour;
use App\Jobs\SendApprovalPush;
use App\Models\AccountMaster;
use App\Models\FollowUp;
use App\Models\FollowUpMedia;
use App\Models\FollowUpStatus;
use App\Models\SalesTourPlan;
use App\Models\SalesTourPlanDetail;
use App\Models\TourReturnReminder;
use App\Models\TypeMaster;
use App\Models\Visit;
use App\Services\Field\TourReturnNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(today()->setTime(10, 20));
    $this->rep = grantPagePermissions(reportingUser('Back By Rep'), 'View:TodaysTour', 'ViewAny:FollowUp', 'View:FollowUp', 'Update:FollowUp');
    $this->actingAs($this->rep);
    $territory = reportingTerritory('Back By');
    $patch = reportingPatch($territory, 'Clinic road');
    $this->clinic = reportingDoctor($this->rep, 'Dr Mehta');
    $this->chemist = reportingDoctor($this->rep, 'Shah Medical');
    $this->clinic->update(['geo_latitude' => 23.0, 'geo_longitude' => 72.0]);
    $this->chemist->update(['geo_latitude' => 23.002, 'geo_longitude' => 72.0]);
    $patch->companies()->attach([$this->clinic->id, $this->chemist->id]);
    $plan = SalesTourPlan::forceCreate(['user_id' => $this->rep->id, 'month' => today()->format('Y-m'), 'approval_status' => 'approved']);
    $detail = SalesTourPlanDetail::forceCreate(['sales_tour_plan_id' => $plan->id, 'date' => today(), 'territory_id' => $territory->id]);
    $detail->patches()->attach($patch->id);
    $this->input = ['detail_id' => $detail->id, 'patch_id' => $patch->id, 'doctor_id' => $this->clinic->id,
        'return_at' => today()->setTime(11, 0)->toIso8601String()];
    $this->task = FollowUp::create(['followupable_type' => AccountMaster::class, 'followupable_id' => $this->chemist->id,
        'user_id' => $this->rep->id, 'follow_up_date' => today(), 'interaction' => 'Confirm delivery']);
    $this->endpoint = '/api/v1/todays-tour/back-by';
});

it('accepts a nearby task across the web and mobile API and reminds once at departure time', function (): void {
    Livewire::test(TodaysTour::class)->assertSee('Back by')
        ->call('chooseReturnStop', $this->input['detail_id'], $this->input['patch_id'], $this->clinic->id)
        ->set('returnTime', '11:00')->call('checkReturnTime')->assertSee('Confirm delivery')
        ->call('setReturnReminder', true)->assertHasNoErrors()->assertSee('10:49');
    Sanctum::actingAs($this->rep);
    $id = $this->getJson($this->endpoint)->assertOk()->assertJsonPath('data.walk_minutes', 6)->json('data.id');
    $this->postJson($this->endpoint, $this->input + ['follow_up_id' => $this->task->id])->assertOk()->assertJsonPath('data.id', $id);
    $this->postJson($this->endpoint, $this->input)->assertUnprocessable();
    $closed = FollowUpStatus::create(['name' => 'Closed']);
    $this->postJson($this->endpoint.'/'.$id.'/finish')->assertOk()->assertJsonPath('data.follow_up_id', null);
    $this->postJson($this->endpoint.'/'.$id.'/finish')->assertOk();
    expect($this->task->fresh()->follow_up_status_id)->toBe($closed->id);
    expect(Visit::count())->toBe(0);
    $notify = app(TourReturnNotifications::class);
    $notify->sendDue();
    expect($this->rep->notifications()->count())->toBe(0);
    $this->travelTo(today()->setTime(10, 49));
    $notify->sendDue();
    $notify->sendDue();
    expect($this->rep->notifications()->count())->toBe(1)
        ->and($this->rep->notifications()->first()->data['body'])->toContain('Dr Mehta', '11:00');
    $this->deleteJson($this->endpoint.'/'.$id)->assertOk();
    $this->getJson($this->endpoint)->assertJsonPath('data', null);
});

it('offers a return time for a hospital but excludes a stockist on the same tour', function (): void {
    foreach ([[$this->clinic, 'Hospital'], [$this->chemist, 'Stockist']] as [$account, $name]) {
        $type = TypeMaster::query()->firstOrCreate(['name' => $name, 'typeable_type' => AccountMaster::class]);
        $account->update(['type_master_id' => $type->id]);
    }

    Livewire::test(TodaysTour::class)->assertSee('Back by')
        ->call('chooseReturnStop', $this->input['detail_id'], $this->input['patch_id'], $this->clinic->id)
        ->set('returnTime', '11:00')->call('checkReturnTime')->assertHasNoErrors();
    Sanctum::actingAs($this->rep);
    $accounts = collect($this->getJson('/api/v1/todays-tour')->assertOk()->json('data.0.patches.0.companies'))->keyBy('id');
    expect($accounts[$this->clinic->id]['supports_back_by'])->toBeTrue()
        ->and($accounts[$this->chemist->id]['supports_back_by'])->toBeFalse();
    $this->postJson($this->endpoint.'/preview', [...$this->input, 'doctor_id' => $this->chemist->id])->assertNotFound();
    $this->postJson($this->endpoint, $this->input)->assertOk()->assertJsonPath('data.doctor', $this->clinic->name);
});

it('falls back to a remote task when walking cannot fit or locations are missing', function (): void {
    Sanctum::actingAs($this->rep);
    $remote = $this->task->replicate();
    $remote->follow_up_media_id = FollowUpMedia::create(['name' => 'Phone Call'])->id;
    $remote->save();
    $url = $this->endpoint.'/preview';
    $this->postJson($url, [...$this->input, 'return_at' => today()->setTime(10, 36)])->assertOk()->assertJsonPath('data.suggestion.mode', 'remote');
    $this->clinic->update(['geo_latitude' => null]);
    $this->postJson($url, $this->input)->assertOk()->assertJsonPath('data.suggestion.id', $remote->id);
    $remote->update(['follow_up_status_id' => FollowUpStatus::create(['name' => 'Closed'])->id]);
    $this->postJson($url, $this->input)->assertOk()->assertJsonPath('data.suggestion', null);
    $this->postJson($this->endpoint, $this->input + ['follow_up_id' => $this->task->id])->assertUnprocessable();
    $id = $this->postJson($this->endpoint, $this->input)->assertOk()->assertJsonPath('data.walk_minutes', 0)->json('data.id');
    $this->deleteJson($this->endpoint.'/'.$id)->assertOk();
    $this->travelTo(today()->setTime(10, 55));
    app(TourReturnNotifications::class)->sendDue();
    expect($this->rep->notifications()->count())->toBe(0);
});

it('rejects other reps tours, expired deadlines and inaccessible or reassigned follow-ups', function (): void {
    $other = reportingUser('Other Rep');
    Sanctum::actingAs($other);
    $this->getJson($this->endpoint)->assertForbidden();
    Sanctum::actingAs(grantPagePermissions($other, 'View:TodaysTour'));
    $this->postJson($this->endpoint.'/preview', $this->input)->assertNotFound();
    Sanctum::actingAs($this->rep);
    $this->postJson($this->endpoint, [...$this->input, 'return_at' => now()->subMinute()])->assertUnprocessable();
    $this->task->update(['user_id' => $other->id]);
    $this->postJson($this->endpoint.'/preview', $this->input)->assertOk()->assertJsonPath('data.suggestion', null);
    $id = $this->postJson($this->endpoint, $this->input)->assertOk()->json('data.id');
    Sanctum::actingAs($other);
    $this->deleteJson($this->endpoint.'/'.$id)->assertOk();
    expect(TourReturnReminder::find($id))->not->toBeNull();
});

it('queues an expiring reminder immediately when a clinic asks for a return within five minutes', function (): void {
    Queue::fake([SendApprovalPush::class]);
    config(['services.firebase.enabled' => true]);
    Sanctum::actingAs($this->rep);
    $return = now()->addMinutes(3);
    $id = $this->postJson($this->endpoint, [...$this->input, 'return_at' => $return->copy()->utc()->toIso8601String()])
        ->assertOk()->assertJsonPath('data.return_at', $return->toIso8601String())->json('data.id');
    app(TourReturnNotifications::class)->sendDue();
    Queue::assertPushed(SendApprovalPush::class, 1);
    Queue::assertPushed(SendApprovalPush::class, fn (SendApprovalPush $job): bool => $job->userId === $this->rep->id
        && $job->payload['reminder_id'] === (string) $id && $job->payload['expires_at'] === (string) $return->timestamp
        && $job->payload['screen'] === 'todays-tour' && str_ends_with($job->payload['field_url'], '/field'));
});
