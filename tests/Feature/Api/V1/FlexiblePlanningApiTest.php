<?php

use App\Enums\FieldPlanningMode;
use App\Filament\Pages\FlexiblePlanning;
use App\Models\FieldUserHq;
use App\Models\FlexiblePlanEntry;
use App\Models\SalesDcr;
use App\Models\Visit;
use App\Models\VisitPreference;
use App\Services\Field\FieldChatOutcomeSettings;
use App\Services\Field\FieldPlanningService;
use App\Services\Field\FieldPlanningSettingsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-08 12:00:00'));
    $this->rep = fieldReportingUser('FlexibleRep');
    $this->other = fieldReportingUser('FlexibleOther');
    foreach (['Create:Visit', 'ViewAny:AccountMaster', 'View:AccountMaster', 'ViewOwn:AccountMaster', 'Manage:FieldPlanningPreference'] as $name) {
        Permission::findOrCreate($name, 'web');
        $this->rep->givePermissionTo($name);
        $this->other->givePermissionTo($name);
    }
    Sanctum::actingAs($this->rep);
    $this->doctor = reportingDoctor($this->rep, 'Planned Doctor');
    $this->settings = app(FieldPlanningSettingsService::class);
    $revision = $this->settings->saveProposal($this->rep, ['mode' => 'flexible', 'rules' => app(FieldPlanningService::class)->preset(FieldPlanningMode::Flexible), 'reason' => 'Flexible pilot'], 0);
    $this->settings->activate($this->rep, $revision->id, 1);
    VisitPreference::current()->update(['require_gps' => false, 'enforce_geo_fencing' => false, 'field_rules' => [],
        'enable_check_in' => true, 'enable_check_out' => true, 'require_check_in_image' => false,
        'require_check_out_image' => false, 'require_general_visit_image' => false]);
    $this->proposal = ['client_plan_id' => (string) Str::uuid(), 'expected_version' => 0, 'account_id' => $this->doctor->id,
        'date' => today()->toDateString(), 'status' => 'active', 'notes' => 'Weekly intention'];
});
function openFlexibleCall($test, array $entry, array $overrides = [])
{
    return $test->postJson('/api/v1/visits/direct', [...[
        'client_call_id' => (string) Str::uuid(), 'company_id' => $test->doctor->id,
        'date' => $entry['date'], 'flexible_plan_entry_id' => $entry['id'], 'flexible_plan_version' => $entry['version'],
    ], ...$overrides]);
}
it('saves optional intentions idempotently without creating a visit or DCR', function () {
    $first = $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful()->assertJsonPath('data.version', 1)->json('data.id');
    $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful()->assertJsonPath('data.id', $first);
    expect(FlexiblePlanEntry::query()->count())->toBe(1)->and(Visit::query()->count())->toBe(0)->and(SalesDcr::query()->count())->toBe(0);
    $this->getJson('/api/v1/me')->assertJsonPath('data.field_planning.supports_flexible_plans', true)->assertJsonPath('data.field_planning.supports_direct_calls', true);
});
it('versions edits and cancellation and rejects stale writes', function () {
    $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful();
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 1, 'notes' => 'Changed'])->assertSuccessful()->assertJsonPath('data.version', 2);
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 1, 'notes' => 'Stale'])->assertConflict();
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 2, 'status' => 'cancelled'])->assertSuccessful()->assertJsonPath('data.execution_status', 'cancelled');
    expect(FlexiblePlanEntry::query()->sole()->history)->toHaveCount(3);
});

it('saves a reviewed chat note against the current flexible stop only', function () {
    app(FieldChatOutcomeSettings::class)->store(['require_outcome' => false, 'capture_follow_up' => true, 'outcome_ids' => []]);
    grantPagePermissions($this->rep, 'View:TodaysTour');
    $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful();
    $chat = '/api/v1/todays-tour/chat';
    $draft = $this->postJson($chat, ['visit_mode' => false, 'message' => 'I visited Planned Doctor and discussed stock.'])
        ->assertSuccessful()->json('data.draft');
    expect($draft['remarks'])->toBe('I visited Planned Doctor and discussed stock.');
    $save = fn (array $data) => $this->postJson(route('api.field-chat.visits'), $data, ['Idempotency-Key' => $data['event_id']]);
    Sanctum::actingAs(grantPagePermissions($this->other, 'View:TodaysTour'));
    $save($draft)->assertUnprocessable();
    Sanctum::actingAs($this->rep);
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 1, 'notes' => 'New details'])->assertSuccessful();
    $save($draft)->assertUnprocessable();
    expect(Visit::query()->count())->toBe(0);
    $review = $this->postJson($chat, ['visit_mode' => true, 'message' => $draft['remarks']])->assertSuccessful()->json('data.draft');
    $save($review)->assertSuccessful()->assertJsonPath('data.status', 'draft');
    expect(Visit::query()->sole()->flexible_plan_entry_id)->toEqual(FlexiblePlanEntry::query()->sole()->id);
});
it('executes an intention through the usual call lifecycle without MTP approval', function () {
    $entry = $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful()->json('data');
    $id = openFlexibleCall($this, $entry)->assertSuccessful()->assertJsonPath('data.visit_type', 'planned')->assertJsonPath('data.sales_tour_plan_detail_id', null)->json('data.id');
    $this->postJson('/api/v1/visits/'.$id.'/check-in', ['latitude' => 22, 'longitude' => 73])->assertSuccessful();
    $this->postJson('/api/v1/visits/'.$id.'/check-out', ['latitude' => 22, 'longitude' => 73])->assertSuccessful();
    $this->getJson('/api/v1/flexible-plans?start='.today()->toDateString())->assertSuccessful()->assertJsonPath('data.completed', 1);
    $this->getJson('/api/v1/field-coverage?month='.today()->format('Y-m'))->assertSuccessful()->assertJsonPath('data.customers.0.pending_calls', 1);
    $dcrId = Visit::query()->findOrFail($id)->sales_dcr_id;
    $this->postJson('/api/v1/dcrs/'.$dcrId.'/submit')->assertSuccessful();
    $this->getJson('/api/v1/field-coverage?month='.today()->format('Y-m'))->assertSuccessful()->assertJsonPath('data.customers.0.completed_calls', 1);
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 1, 'status' => 'cancelled'])->assertUnprocessable();
});
it('rejects stale cancelled wrong customer and wrong date execution targets', function () {
    $entry = $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful()->json('data');
    $updated = $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 1, 'notes' => 'New notes'])->assertSuccessful()->json('data');
    openFlexibleCall($this, $entry)->assertConflict();
    openFlexibleCall($this, $updated, ['date' => today()->addDay()->toDateString()])->assertUnprocessable();
    $otherDoctor = reportingDoctor($this->rep, 'Different doctor');
    openFlexibleCall($this, $updated, ['company_id' => $otherDoctor->id])->assertConflict();
    $cancelled = $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 2, 'status' => 'cancelled'])->assertSuccessful()->json('data');
    openFlexibleCall($this, $cancelled)->assertConflict();
    expect(Visit::query()->count())->toBe(0);
});
it('enforces own plans customer visibility and protected plan identity', function () {
    $entry = $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful()->json('data');
    Sanctum::actingAs($this->other);
    $this->getJson('/api/v1/flexible-plans?user_id='.$this->rep->id)->assertForbidden();
    $this->getJson('/api/v1/flexible-plans?include_team=1')->assertOk()
        ->assertJsonMissingPath('data.team_review');
    openFlexibleCall($this, $entry)->assertNotFound();
    $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertNotFound();
});
it('requires reasons for unplanned calls and keeps them separate from intentions', function () {
    $call = ['client_call_id' => (string) Str::uuid(), 'company_id' => $this->doctor->id, 'date' => today()->toDateString()];
    $this->postJson('/api/v1/visits/direct', $call)->assertUnprocessable();
    $id = $this->postJson('/api/v1/visits/direct', [...$call, 'unplanned_reason' => 'Doctor requested a call'])->assertSuccessful()->json('data.id');
    $this->postJson('/api/v1/visits/'.$id.'/check-in', ['latitude' => 22, 'longitude' => 73])->assertSuccessful();
    $this->getJson('/api/v1/flexible-plans?start='.today()->toDateString())->assertSuccessful()->assertJsonPath('data.intended', 0)->assertJsonCount(1, 'data.unplanned_visits');
});
it('reports missed intentions and prevents retrospective planning', function () {
    $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful();
    $this->travelTo(now()->addDay());
    $this->getJson('/api/v1/flexible-plans?start=2026-11-08')->assertSuccessful()->assertJsonPath('data.missed', 1);
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 1, 'status' => 'cancelled'])->assertUnprocessable();
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'client_plan_id' => (string) Str::uuid()])->assertUnprocessable();
});
it('rejects a patch outside the selected customer', function () {
    $patch = reportingPatch(reportingTerritory('Patch territory'), 'Other patch');
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'patch_id' => $patch->id])->assertUnprocessable();
});
it('renders the Admin planner saves a draft and reviews the week', function () {
    $this->actingAs($this->rep);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(FlexiblePlanning::class)->fillForm($this->proposal)->call('save')->assertHasNoFormErrors()->assertNotified()->assertSee('Planned Doctor');
});

it('keeps started but incomplete past intentions in the missed list', function () {
    $entry = $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful()->json('data');
    openFlexibleCall($this, $entry)->assertSuccessful();
    $this->travelTo(now()->addDay());
    $this->getJson('/api/v1/flexible-plans?start=2026-11-08')->assertSuccessful()->assertJsonPath('data.missed', 1);
});
it('prevents duplicate daily intentions and retroactive relinking of captured calls', function () {
    $entry = $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful()->json('data');
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'client_plan_id' => (string) Str::uuid()])->assertConflict();
    $id = openFlexibleCall($this, $entry)->assertSuccessful()->json('data.id');
    $visit = Visit::query()->findOrFail($id);
    expect(fn () => $visit->update(['flexible_plan_entry_id' => null, 'flexible_plan_version' => null, 'visit_type' => 'unplanned', 'unplanned_reason' => 'Retag']))
        ->toThrow(ValidationException::class);
});

it('checks the selected patch again before starting an intention', function () {
    $patch = reportingPatch(reportingTerritory('Flexible territory'), 'Flexible patch');
    $this->doctor->patches()->attach($patch->id);
    $entry = $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'patch_id' => $patch->id])->assertSuccessful()->json('data');
    $this->doctor->patches()->detach($patch->id);
    openFlexibleCall($this, $entry)->assertConflict();
    $updated = $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'expected_version' => 1, 'patch_id' => null])->assertSuccessful()->json('data');
    openFlexibleCall($this, $updated)->assertSuccessful();
});
it('shares HQ and representative review between Admin and mobile without granting actions on other plans', function () {
    Permission::findOrCreate('Manage:FieldTeam', 'web');
    $this->rep->givePermissionTo('Manage:FieldTeam');
    $one = reportingLocation('First HQ');
    $two = reportingLocation('Second HQ');
    FieldUserHq::query()->create(['user_id' => $this->rep->id, 'location_master_id' => $one->id, 'updated_by' => $this->rep->id]);
    FieldUserHq::query()->create(['user_id' => $this->other->id, 'location_master_id' => $two->id, 'updated_by' => $this->rep->id]);
    $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful();
    Sanctum::actingAs($this->other);
    $doctor = reportingDoctor($this->other, 'Other HQ doctor');
    $otherProposal = [...$this->proposal, 'client_plan_id' => (string) Str::uuid(), 'account_id' => $doctor->id];
    $entry = $this->postJson('/api/v1/flexible-plans', $otherProposal)->assertSuccessful()->json('data');

    Sanctum::actingAs($this->rep->fresh());
    $base = '/api/v1/flexible-plans';
    $this->getJson($base)->assertOk()->assertJsonMissingPath('data.team_review')
        ->assertJsonPath('data.can_act_on_intentions', true)
        ->assertJsonPath('data.entries.0.editable', true);
    $teamUrl = $base.'?include_team=1&user_id='.$this->other->id;
    $this->getJson($teamUrl)->assertOk()
        ->assertJsonPath('data.user_id', $this->other->id)
        ->assertJsonPath('data.hq.id', $two->id)
        ->assertJsonPath('data.entries.0.account.name', 'Other HQ doctor')
        ->assertJsonPath('data.entries.0.editable', false)
        ->assertJsonPath('data.can_act_on_intentions', false)
        ->assertJsonPath('data.intended', 1)
        ->assertJsonPath('data.team_review.hqs.0.id', $one->id)
        ->assertJsonPath('data.team_review.hqs.1.id', $two->id)
        ->assertJsonFragment(['id' => $this->other->id, 'name' => $this->other->name, 'hq_id' => $two->id]);
    $this->getJson($base.'?user_id=999999')->assertNotFound();
    $this->postJson($base, [...$otherProposal, 'expected_version' => $entry['version'], 'status' => 'cancelled'])->assertNotFound();
    openFlexibleCall($this, $entry, ['company_id' => $doctor->id])->assertNotFound();

    $this->actingAs($this->rep);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = Livewire::test(FlexiblePlanning::class)->set('hqFilter', $two->id)->assertSet('userId', $this->other->id)->assertSee('Other HQ doctor');
    $page->call('cancelIntention', $entry['id'], $entry['version'])->assertStatus(404);
    expect(FlexiblePlanEntry::query()->findOrFail($entry['id'])->status)->toBe('active');

    $this->rep->revokePermissionTo('Manage:FieldTeam');
    Sanctum::actingAs($this->rep->fresh());
    $this->getJson($teamUrl)->assertForbidden();
    $this->getJson($base.'?include_team=1')->assertOk()->assertJsonMissingPath('data.team_review');
});

it('combines missed and patch review filters and shows an empty filtered view without changing totals', function () {
    $patch = reportingPatch(reportingTerritory('Review territory'), 'Review patch');
    $this->doctor->patches()->attach($patch->id);
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'patch_id' => $patch->id])->assertSuccessful();
    $unpatched = reportingDoctor($this->rep, 'Patchless missed doctor');
    $cancelled = reportingDoctor($this->rep, 'Cancelled review doctor');
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'client_plan_id' => (string) Str::uuid(), 'account_id' => $unpatched->id])->assertSuccessful();
    $this->postJson('/api/v1/flexible-plans', [...$this->proposal, 'client_plan_id' => (string) Str::uuid(), 'account_id' => $cancelled->id, 'status' => 'cancelled'])->assertSuccessful();
    $this->travel(1)->days();
    $this->actingAs($this->rep);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $page = Livewire::test(FlexiblePlanning::class)->set('weekStart', '2026-11-08')
        ->set('statusFilter', 'missed')->assertSee('Planned Doctor')->assertSee('Patchless missed doctor')
        ->assertDontSee('Cancelled review doctor')->assertSee('Intended 2')->assertSee('Missed 2');
    $page->set('patchFilter', $patch->id)->assertSee('Planned Doctor')->assertDontSee('Patchless missed doctor')
        ->set('statusFilter', 'completed')->assertSee('No intentions in this view.')->assertSee('Missed 2')
        ->set('patchFilter', null)->set('statusFilter', 'cancelled')->assertSee('Cancelled review doctor')
        ->assertDontSee('Patchless missed doctor');
    expect(FlexiblePlanEntry::query()->count())->toBe(3)->and(Visit::query()->count())->toBe(0);
});

it('keeps the Admin review available and refuses a new intention when flexible planning is off', function () {
    $this->postJson('/api/v1/flexible-plans', $this->proposal)->assertSuccessful();
    $revision = $this->settings->saveProposal($this->rep, [
        'mode' => FieldPlanningMode::DirectDcr->value,
        'rules' => app(FieldPlanningService::class)->preset(FieldPlanningMode::DirectDcr),
        'reason' => 'Turn flexible planning off',
    ], 1);
    $this->settings->activate($this->rep, $revision->id, 2);

    $this->getJson('/api/v1/flexible-plans')->assertOk()
        ->assertJsonPath('data.can_act_on_intentions', false)
        ->assertJsonPath('data.entries.0.editable', false);

    $this->actingAs($this->rep);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    expect(FlexiblePlanning::shouldRegisterNavigation())->toBeFalse()
        ->and(FlexiblePlanning::canAccess())->toBeTrue();

    $page = Livewire::test(FlexiblePlanning::class)
        ->assertSee('Planned Doctor')
        ->assertSee('Flexible planning is not enabled')
        ->assertDontSee('Save intention');

    $page->fillForm([...$this->proposal, 'client_plan_id' => (string) Str::uuid()])
        ->call('save')
        ->assertStatus(422);
    expect(FlexiblePlanEntry::query()->count())->toBe(1);
});
