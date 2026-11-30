<?php

use App\Filament\Pages\TodaysTour;
use App\Filament\Resources\SalesDcrs\Pages\EditSalesDcr;
use App\Models\FieldDcrEntry;
use App\Models\SalesTourPlan;
use App\Models\SalesTourPlanDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('answers a field chat plan question using only the signed-in user and today', function () {
    $rep = grantPagePermissions(fieldReportingUser('Chat Rep'), 'View:TodaysTour');
    $other = fieldReportingUser('Other Rep');
    $territory = reportingTerritory('West district');
    $patch = reportingPatch($territory, 'Station Road');
    $doctor = reportingDoctor($rep, 'Dr Shah');
    $patch->companies()->attach($doctor);
    foreach ([[$rep, today(), 'Morning clinic'], [$rep, today()->addDay(), 'Future clinic'], [$other, today(), 'Private clinic']] as [$owner, $date, $remarks]) {
        $this->actingAs($owner);
        $plan = SalesTourPlan::forceCreate(['user_id' => $owner->id, 'month' => $date->format('Y-m'), 'approval_status' => 'approved', 'created_by' => $owner->id, 'updated_by' => $owner->id]);
        $detail = SalesTourPlanDetail::forceCreate(['sales_tour_plan_id' => $plan->id, 'date' => $date, 'remarks' => $remarks, 'territory_id' => $territory->id, 'created_by' => $owner->id, 'updated_by' => $owner->id]);
        $detail->patches()->attach($patch);
    }

    Sanctum::actingAs($rep);
    $reply = $this->postJson('/api/v1/todays-tour/chat', ['message' => 'Who am I visiting today?'])
        ->assertSuccessful()->assertJsonMissingPath('data.draft')->json('data.message');
    expect($reply)->toContain('Morning clinic', 'Station Road', 'Dr Shah')->not->toContain('Future clinic', 'Private clinic');
});

it('renders the web field chat and saves a reviewed work note once', function () {
    $rep = grantPagePermissions(fieldReportingUser('Web Chat'), 'View:TodaysTour');
    $this->actingAs($rep);
    Livewire::test(TodaysTour::class)->assertSee('Field chat')->assertSee('Save to daily report');
    $note = 'Attended product training with the team.';
    $draft = $this->postJson(route('field-chat.messages'), ['message' => $note])
        ->assertSuccessful()->assertJsonPath('data.draft.category', 'training')->json('data.draft');
    expect(FieldDcrEntry::query()->count())->toBe(0);
    $save = fn () => $this->postJson(route('field-chat.reports'), $draft, ['Idempotency-Key' => $draft['event_id']]);
    $dcrId = $save()->assertSuccessful()->assertJsonPath('data.field_entries.0.remarks', $note)->json('data.id');
    $save()->assertSuccessful()->assertHeader('Idempotency-Replayed', 'true');
    expect(FieldDcrEntry::query()->sole()->user_id)->toEqual($rep->id);
    Livewire::test(EditSalesDcr::class, ['record' => $dcrId])->assertSee($note);
});

it('enforces chat and report permissions on each entry point', function () {
    $rep = reportingUser('Read Only Chat');
    Sanctum::actingAs($rep);
    $this->postJson('/api/v1/todays-tour/chat', ['message' => 'My plan'])->assertForbidden();
    $this->actingAs(grantPagePermissions($rep, 'View:TodaysTour'));
    $this->postJson(route('field-chat.messages'), ['message' => 'My plan'])->assertSuccessful()->assertJsonMissingPath('data.draft');
    $this->postJson(route('field-chat.messages'), ['message' => 'Worked in the field'])->assertForbidden();
    $this->postJson(route('field-chat.reports'), [])->assertForbidden();
    $this->postJson(route('field-chat.messages'), ['message' => ' '])->assertUnprocessable();
});
