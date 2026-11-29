<?php

use App\Enums\FieldPlanningMode;
use App\Events\ApprovalStatusChanged;
use App\Filament\Resources\SalesTourPlans\Pages\ListSalesTourPlans;
use App\Filament\Resources\SalesTourPlans\SalesTourPlanResource;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalSetting;
use App\Models\JobRole;
use App\Models\Position;
use App\Models\SalesTourPlan;
use App\Models\Visit;
use App\Models\VisitPurpose;
use App\Models\VisitType;
use App\Services\Field\FieldMtpService;
use App\Services\Field\FieldPlanningService;
use App\Services\Field\FieldPlanningSettingsService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-01 09:00:00'));
});

function fieldMtpFixture(): array
{
    Event::fake([ApprovalStatusChanged::class]);
    $territory = reportingTerritory('MTP Territory');
    $users = [];
    $roles = [];
    foreach (['Rep', 'Manager', 'Director'] as $index => $name) {
        $role = JobRole::create(['name' => $name, 'code' => 'MTP'.$index, 'level' => $index + 1]);
        $user = reportingUser('MTP'.$name);
        $position = Position::create(['name' => $name, 'code' => 'MTPPOS'.$index, 'job_role_id' => $role->id]);
        $position->territories()->attach($territory->id);
        $user->employee->positions()->attach($position->id, ['is_primary' => true]);
        $users[] = $user->fresh();
        $roles[] = $role;
    }
    foreach (['Create:SalesTourPlan', 'Update:SalesTourPlan'] as $name) {
        $users[0]->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }
    ApprovalSetting::query()->update(['enabled_modules' => ['SalesTourPlan']]);
    if (! ApprovalSetting::query()->exists()) {
        ApprovalSetting::create(['enabled_modules' => ['SalesTourPlan']]);
    }
    $flow = ApprovalFlow::create(['module' => 'SalesTourPlan', 'territory_id' => $territory->id, 'active' => true]);
    foreach ([1, 2] as $index) {
        ApprovalFlowStep::create(['approval_flow_id' => $flow->id, 'step_order' => $index, 'job_role_id' => $roles[$index]->id, 'territory_scope' => 'self']);
    }
    $patch = reportingPatch($territory, 'MTP Patch');
    $type = VisitType::create(['name' => 'Field Work', 'code' => 'MTPFIELD', 'is_active' => true]);
    $purpose = VisitPurpose::create(['name' => 'Doctor calls', 'code' => 'MTPDOC', 'is_active' => true, 'visit_type_id' => $type->id]);
    Sanctum::actingAs($users[0]);
    $body = ['month' => '2026-10', 'details' => [[
        'date' => '2026-10-01', 'territory_id' => $territory->id, 'patch_ids' => [$patch->id],
        'visit_type_id' => $type->id, 'visit_purpose_ids' => [$purpose->id], 'joint_with' => [], 'remarks' => 'Morning route',
    ]]];

    return ['rep' => $users[0], 'manager' => $users[1], 'director' => $users[2], 'body' => $body, 'territory' => $territory];
}

it('creates and edits an owned plan and rejects duplicate months and stale drafts', function () {
    $f = fieldMtpFixture();
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $f['body'])->assertSuccessful()->assertJsonPath('data.details.0.patch_ids.0', $f['body']['details'][0]['patch_ids'][0])->json('data');
    $this->postJson('/api/v1/monthly-tour-plans', $f['body'])->assertConflict();
    $body = [...$f['body'], 'revision' => $plan['revision']];
    $body['details'][0]['remarks'] = 'Changed route';
    $this->putJson('/api/v1/monthly-tour-plans/'.$plan['id'], $body)->assertSuccessful()->assertJsonPath('data.details.0.remarks', 'Changed route');
    $this->putJson('/api/v1/monthly-tour-plans/'.$plan['id'], $body)->assertConflict();
    $this->getJson('/api/v1/monthly-tour-plans?month=2026-10')->assertSuccessful()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/monthly-tour-plans?month=2026-11')->assertJsonCount(0, 'data');
});

it('allows changes to another day while keeping a day with visits unchanged', function () {
    $f = fieldMtpFixture();
    $body = $f['body'];
    $body['details'][] = [...$body['details'][0], 'date' => '2026-10-02', 'remarks' => 'Second route'];
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $body)->assertSuccessful()->json('data');
    $firstDay = SalesTourPlan::findOrFail($plan['id'])->details()->whereDate('date', '2026-10-01')->firstOrFail();
    Visit::withoutEvents(fn () => Visit::create([
        'document_number' => 'MTP-VISIT-1',
        'employee_id' => $f['rep']->id,
        'territory_id' => $f['territory']->id,
        'patch_id' => $body['details'][0]['patch_ids'][0],
        'sales_tour_plan_id' => $plan['id'],
        'sales_tour_plan_detail_id' => $firstDay->id,
        'visit_date' => '2026-10-01',
        'visit_status' => 'started',
    ]));

    $body['revision'] = $this->getJson('/api/v1/monthly-tour-plans/'.$plan['id'])->assertJsonPath('data.details.0.has_visits', true)->json('data.revision');
    $body['details'][1]['remarks'] = 'Updated second route';
    $updated = $this->putJson('/api/v1/monthly-tour-plans/'.$plan['id'], $body)
        ->assertSuccessful()->assertJsonPath('data.details.1.remarks', 'Updated second route')->json('data');

    $body['revision'] = $updated['revision'];
    $body['details'][0]['remarks'] = 'Changed visited route';
    $this->putJson('/api/v1/monthly-tour-plans/'.$plan['id'], $body)->assertUnprocessable();
});

it('hides other users plans and enforces create permission', function () {
    $f = fieldMtpFixture();
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $f['body'])->json('data');
    Sanctum::actingAs($f['manager']);
    $this->getJson('/api/v1/monthly-tour-plans/'.$plan['id'])->assertNotFound();
    $this->getJson('/api/v1/monthly-tour-plans?month=2026-10')->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/monthly-tour-plans', $f['body'])->assertForbidden();
});

it('reads team plans only through Admin visibility and keeps reviewer actions in the inbox', function () {
    $fixture = fieldMtpFixture();
    $base = '/api/v1/monthly-tour-plans';
    $plan = $this->postJson($base, $fixture['body'])->assertSuccessful()->json('data');
    $this->postJson($base.'/'.$plan['id'].'/submit', ['revision' => $plan['revision']])->assertSuccessful();

    Sanctum::actingAs($fixture['director']);
    $outside = SalesTourPlan::forceCreate([
        'user_id' => $fixture['director']->id, 'month' => '2026-10',
        'approval_status' => 'draft', 'created_by' => $fixture['director']->id,
    ]);
    $outside->details()->create([
        'date' => '2026-10-01',
        'territory_id' => reportingTerritory('Outside Team Scope')->id,
    ]);

    $reviewer = $fixture['manager'];
    Sanctum::actingAs($reviewer);
    $this->getJson($base.'/options')->assertJsonPath('data.can_view_team', false);
    $this->getJson($base.'?month=2026-10&scope=team')->assertForbidden();

    grantPagePermissions($reviewer, 'ViewAny:SalesTourPlan', 'View:SalesTourPlan', 'ViewOwnTerritory:SalesTourPlan');
    Sanctum::actingAs($reviewer->fresh());
    $this->getJson($base.'/options')->assertJsonPath('data.can_view_team', true);
    $this->getJson($base.'?month=2026-10&scope=team')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $plan['id'])
        ->assertJsonPath('data.0.can_edit', false)->assertJsonPath('data.0.can_decide', false);
    $this->getJson($base.'?month=2026-09&scope=team')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($base.'?month=2026-10')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson($base.'/'.$outside->id.'?scope=team')->assertNotFound();
    $this->getJson($base.'/'.$plan['id'].'?scope=team')->assertOk()
        ->assertJsonPath('data.can_decide', false)->assertJsonPath('data.details.0.remarks', 'Morning route');
    $this->getJson($base.'/'.$plan['id'])->assertOk()->assertJsonPath('data.can_decide', true);

    $reviewer->revokePermissionTo('ViewOwnTerritory:SalesTourPlan');
    Sanctum::actingAs($reviewer->fresh());
    $this->getJson($base.'/options')->assertJsonPath('data.can_view_team', false);
    $this->getJson($base.'/'.$plan['id'].'?scope=team')->assertNotFound();
    $this->getJson($base.'/inbox?month=2026-10')->assertOk()->assertJsonPath('data.0.id', $plan['id']);
});

it('validates dates territories and purpose relationships without partial writes', function () {
    $f = fieldMtpFixture();
    $invalid = $f['body'];
    $invalid['details'][0]['date'] = '2026-11-01';
    $this->postJson('/api/v1/monthly-tour-plans', $invalid)->assertUnprocessable();
    $invalid = $f['body'];
    $invalid['details'][0]['territory_id'] = reportingTerritory('Other')->id;
    $this->postJson('/api/v1/monthly-tour-plans', $invalid)->assertUnprocessable();
    $invalid = $f['body'];
    $invalid['details'][0]['visit_type_id'] = null;
    $this->postJson('/api/v1/monthly-tour-plans', $invalid)->assertUnprocessable();
    $invalid = $f['body'];
    $invalid['details'][] = $invalid['details'][0];
    $this->postJson('/api/v1/monthly-tour-plans', $invalid)->assertUnprocessable();
    expect(SalesTourPlan::count())->toBe(0);
});

it('creates for a visible employee and edits and submits their plan through the team register', function () {
    $fixture = fieldMtpFixture();
    $manager = $fixture['manager'];
    $rep = $fixture['rep'];
    $rep->employee->positions()->firstOrFail()->update([
        'reports_to_position_id' => $manager->employee->positions()->firstOrFail()->id,
    ]);
    $repTerritory = reportingTerritory('Rep-only planning territory');
    $rep->employee->positions()->firstOrFail()->territories()->attach($repTerritory->id);
    $managerTerritory = reportingTerritory('Manager-only planning territory');
    $manager->employee->positions()->firstOrFail()->territories()->attach($managerTerritory->id);
    grantPagePermissions($manager, 'ViewAny:SalesTourPlan', 'View:SalesTourPlan', 'Create:SalesTourPlan', 'Update:SalesTourPlan');
    Sanctum::actingAs($manager->fresh());
    $base = '/api/v1/monthly-tour-plans';
    $this->getJson($base.'/options')->assertJsonPath('data.can_view_team', true)
        ->assertJsonCount(1, 'data.team_employees')->assertJsonPath('data.team_employees.0.id', $rep->id);
    $this->getJson($base.'/options/employees/'.$rep->id)->assertOk()
        ->assertJsonFragment(['id' => $repTerritory->id, 'name' => $repTerritory->name]);
    $this->getJson($base.'/options/employees/'.$fixture['director']->id)->assertNotFound();

    $body = [...$fixture['body'], 'scope' => 'team', 'user_id' => $rep->id];
    $this->postJson($base, [...$body, 'user_id' => $fixture['director']->id])->assertNotFound();
    $body['details'][0]['territory_id'] = $managerTerritory->id;
    $body['details'][0]['patch_ids'] = [];
    $this->postJson($base, $body)->assertUnprocessable();
    $body['details'][0]['territory_id'] = $repTerritory->id;
    $plan = $this->postJson($base, $body)->assertSuccessful()
        ->assertJsonPath('data.can_edit_team', true)->assertJsonPath('data.can_edit', false)
        ->assertJsonPath('data.can_submit_from_register', true)->json('data');
    $this->assertDatabaseHas('sales_tour_plans', ['id' => $plan['id'], 'user_id' => $rep->id, 'created_by' => $manager->id]);
    $this->postJson($base, $body)->assertConflict();

    $path = $base.'/'.$plan['id'];
    $this->getJson($path)->assertNotFound();
    $this->getJson($path.'/team-options')->assertOk()
        ->assertJsonFragment(['id' => $repTerritory->id, 'name' => $repTerritory->name]);
    $body['revision'] = $plan['revision'];
    $this->putJson($path, $body)->assertUnprocessable();
    unset($body['user_id']);
    $body['details'][0]['remarks'] = 'Manager edited';
    $changed = $this->putJson($path, $body)->assertOk()->assertJsonPath('data.details.0.remarks', 'Manager edited')->json('data');
    $this->putJson($path, $body)->assertConflict();
    $this->postJson($path.'/submit', ['scope' => 'team', 'revision' => $plan['revision']])->assertConflict();

    ApprovalSetting::query()->update(['enabled_modules' => []]);
    $this->postJson($path.'/submit', ['scope' => 'team', 'revision' => $changed['revision']])->assertOk()
        ->assertJsonPath('data.approval_status', 'approved')
        ->assertJsonPath('data.can_edit_team', false)->assertJsonPath('data.can_submit_team', false);
    $this->getJson($path.'/team-options')->assertForbidden();

    $manager->revokePermissionTo('View:SalesTourPlan');
    Sanctum::actingAs($manager->fresh());
    $this->getJson($path.'?scope=team')->assertForbidden();
    $this->putJson($path, $body)->assertForbidden();
    $this->postJson($base, [...$body, 'user_id' => $rep->id])->assertForbidden();
});

it('checks each selected revision before deleting and reports skipped bulk submissions', function () {
    $fixture = fieldMtpFixture();
    $manager = $fixture['manager'];
    $base = '/api/v1/monthly-tour-plans';
    $first = $this->postJson($base, $fixture['body'])->assertSuccessful()->json('data');
    $second = SalesTourPlan::forceCreate([
        'user_id' => $fixture['director']->id, 'month' => '2026-10',
        'approval_status' => 'draft', 'created_by' => $manager->id,
    ]);
    $second->details()->create(['date' => '2026-10-01', 'territory_id' => $fixture['territory']->id, 'remarks' => 'Second route']);

    grantPagePermissions($manager, 'ViewAny:SalesTourPlan', 'View:SalesTourPlan', 'ViewOwnTerritory:SalesTourPlan', 'Update:SalesTourPlan');
    Sanctum::actingAs($manager->fresh());
    $secondRevision = $this->getJson($base.'/'.$second->id.'?scope=team')
        ->assertJsonPath('data.can_delete', false)->json('data.revision');
    $payload = ['scope' => 'team', 'action' => 'delete', 'plans' => [
        ['id' => $first['id'], 'revision' => $first['revision']],
        ['id' => $second->id, 'revision' => str_repeat('f', 64)],
    ]];
    $this->postJson($base.'/register-actions', $payload)->assertForbidden();

    grantPagePermissions($manager, 'Delete:SalesTourPlan');
    Sanctum::actingAs($manager->fresh());
    $this->postJson($base.'/register-actions', $payload)->assertConflict();
    $this->assertNotSoftDeleted('sales_tour_plans', ['id' => $first['id']]);
    $payload['plans'][1]['revision'] = $secondRevision;
    $this->postJson($base.'/register-actions', $payload)->assertOk()->assertJsonPath('data.completed', 2);
    $this->assertSoftDeleted('sales_tour_plans', ['id' => $first['id']]);
    $this->assertSoftDeleted('sales_tour_plans', ['id' => $second->id]);

    ApprovalSetting::query()->update(['enabled_modules' => []]);
    Sanctum::actingAs($fixture['rep']);
    $replacement = $this->postJson($base, $fixture['body'])->assertSuccessful()->json('data');
    $payload['action'] = 'submit';
    $payload['plans'][0] = ['id' => $replacement['id'], 'revision' => $replacement['revision']];
    Sanctum::actingAs($manager->fresh());
    $this->postJson($base.'/register-actions', $payload)->assertOk()
        ->assertJsonPath('data.completed', 1)->assertJsonPath('data.skipped', 1);
    expect(SalesTourPlan::findOrFail($replacement['id'])->isApproved())->toBeTrue();
});

it('submits locks edits and requires sequential assigned approvals', function () {
    $f = fieldMtpFixture();
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $f['body'])->json('data');
    $path = '/api/v1/monthly-tour-plans/'.$plan['id'];
    $submitted = $this->postJson($path.'/submit', ['revision' => $plan['revision']])->assertSuccessful()->assertJsonPath('data.approval_status', 'pending')->json('data');
    $this->postJson($path.'/submit', ['revision' => $plan['revision']])->assertForbidden();
    expect(SalesTourPlan::findOrFail($plan['id'])->approval()->count())->toBe(1);
    $this->putJson($path, [...$f['body'], 'revision' => $submitted['revision']])->assertForbidden();
    $this->postJson($path.'/approve', ['revision' => $submitted['revision']])->assertForbidden();
    Sanctum::actingAs($f['director']);
    $this->getJson('/api/v1/monthly-tour-plans/inbox?month=2026-10')->assertJsonCount(0, 'data');
    $this->postJson($path.'/approve', ['revision' => $submitted['revision']])->assertNotFound();
    Sanctum::actingAs($f['manager']);
    $this->getJson('/api/v1/monthly-tour-plans/inbox?month=2026-10')->assertSuccessful()->assertJsonCount(1, 'data');
    $next = $this->postJson($path.'/approve', ['revision' => $submitted['revision'], 'comments' => 'Checked'])->assertSuccessful()->assertJsonPath('data.approval_status', 'pending')->json('data');
    Sanctum::actingAs($f['director']);
    $this->getJson('/api/v1/monthly-tour-plans/inbox?month=2026-10')->assertJsonCount(1, 'data');
    $this->postJson($path.'/approve', ['revision' => $next['revision']])->assertSuccessful()->assertJsonPath('data.approval_status', 'approved');
    expect(SalesTourPlan::find($plan['id'])->approved_by)->toBe($f['director']->id);
    Event::assertDispatched(ApprovalStatusChanged::class);
});

it('allows the plan owner to execute a tour day after the final bulk approval, including previously approved plans', function () {
    $fixture = fieldMtpFixture();
    $rep = $fixture['rep'];
    $rep->givePermissionTo(Permission::findOrCreate('Manage:FieldPlanningPreference', 'web'));
    $settings = app(FieldPlanningSettingsService::class);
    $revision = $settings->saveProposal($rep, [
        'mode' => FieldPlanningMode::FormalMtp->value,
        'rules' => app(FieldPlanningService::class)->preset(FieldPlanningMode::FormalMtp),
        'reason' => 'Require approved monthly plans', 'proposed_effective_on' => null,
    ], 0);
    $settings->activate($rep, $revision->id, 1);

    $draft = $this->postJson('/api/v1/monthly-tour-plans', $fixture['body'])->assertSuccessful()->json('data');
    $this->postJson('/api/v1/monthly-tour-plans/'.$draft['id'].'/submit', ['revision' => $draft['revision']])->assertSuccessful();
    $plan = SalesTourPlan::findOrFail($draft['id']);
    $detail = $plan->details()->sole();
    $visit = new Visit([
        'document_number' => 'BULK-MTP-VISIT', 'employee_id' => $rep->id, 'visit_date' => $detail->date,
        'visit_type' => 'planned', 'territory_id' => $detail->territory_id, 'patch_id' => $detail->patches()->sole()->id,
        'sales_tour_plan_id' => $plan->id, 'sales_tour_plan_detail_id' => $detail->id, 'visit_status' => 'draft',
    ]);

    Sanctum::actingAs($fixture['manager']);
    $this->postJson('/api/v1/my-approvals/bulk-decision', [
        'steps' => [$plan->approval->currentStep()->id], 'decision' => 'approve',
    ])->assertOk();
    Sanctum::actingAs($rep);
    expect(fn () => $visit->save())->toThrow(ValidationException::class, 'The monthly tour plan must be approved before execution.');

    Sanctum::actingAs($fixture['director']);
    $this->postJson('/api/v1/my-approvals/bulk-decision', [
        'steps' => [$plan->approval->currentStep()->id], 'decision' => 'approve', 'comments' => 'Route checked',
    ])->assertOk();
    $plan->refresh();
    expect($plan->approval_status)->toBe('approved')
        ->and($plan->approved_by)->toBe($fixture['director']->id)
        ->and($plan->approved_at)->not->toBeNull()
        ->and($plan->manager_remarks)->toBe('Route checked');

    // Reproduce the stale plan status left by an earlier bulk approval.
    SalesTourPlan::query()->whereKey($plan->id)->update(['approval_status' => 'pending']);
    Sanctum::actingAs($rep);
    expect($visit->save())->toBeTrue()
        ->and($visit->fresh()->sales_tour_plan_detail_id)->toBe($detail->id);
});

it('requires rejection remarks and allows corrected resubmission', function () {
    $f = fieldMtpFixture();
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $f['body'])->json('data');
    $path = '/api/v1/monthly-tour-plans/'.$plan['id'];
    $submitted = $this->postJson($path.'/submit', ['revision' => $plan['revision']])->assertSuccessful()->json('data');
    Sanctum::actingAs($f['manager']);
    $this->postJson($path.'/reject', ['revision' => $submitted['revision']])->assertUnprocessable();
    $rejected = $this->postJson($path.'/reject', ['revision' => $submitted['revision'], 'comments' => 'Revise route'])->assertSuccessful()->assertJsonPath('data.approval_status', 'rejected')->json('data');
    Sanctum::actingAs($f['rep']);
    $body = [...$f['body'], 'revision' => $rejected['revision']];
    $body['details'][0]['remarks'] = 'Revised route';
    $updated = $this->putJson($path, $body)->assertSuccessful()->json('data');
    $this->postJson($path.'/submit', ['revision' => $updated['revision']])->assertSuccessful()->assertJsonPath('data.approval_status', 'pending');
});

it('keeps the draft intact when no approval flow is configured', function () {
    $f = fieldMtpFixture();
    ApprovalFlow::query()->where('module', 'SalesTourPlan')->update(['active' => false]);
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $f['body'])->json('data');
    $this->postJson('/api/v1/monthly-tour-plans/'.$plan['id'].'/submit', ['revision' => $plan['revision']])->assertUnprocessable();
    expect(SalesTourPlan::find($plan['id'])->approval_status)->toBe('draft');
});

it('does not submit an empty generated month and validates missing nullable fields', function () {
    $f = fieldMtpFixture();
    $body = $f['body'];
    unset($body['details'][0]['territory_id']);
    $this->postJson('/api/v1/monthly-tour-plans', $body)->assertUnprocessable();
    $body = $f['body'];
    $body['details'][0]['visit_type_id'] = null;
    $body['details'][0]['visit_purpose_ids'] = [];
    $body['details'][0]['remarks'] = null;
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $body)->assertSuccessful()->json('data');
    $this->postJson('/api/v1/monthly-tour-plans/'.$plan['id'].'/submit', ['revision' => $plan['revision']])->assertUnprocessable();
});

it('finalizes a monthly plan without a workflow when approvals are disabled and can enable them again', function () {
    $f = fieldMtpFixture();
    $setting = ApprovalSetting::instance();
    $setting->update(['enabled_modules' => []]);
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $f['body'])
        ->assertSuccessful()->assertJsonPath('data.approval_required', false)->json('data');
    $this->postJson('/api/v1/monthly-tour-plans/'.$plan['id'].'/submit', ['revision' => $plan['revision']])
        ->assertSuccessful()->assertJsonPath('data.approval_status', 'approved')
        ->assertJsonPath('data.approval_required', false)->assertJsonPath('data.can_edit', false)
        ->assertJsonCount(0, 'data.approval_steps');
    expect(SalesTourPlan::findOrFail($plan['id'])->approval)->toBeNull();
    expect(ApprovalFlow::where('module', 'SalesTourPlan')->where('active', true)->exists())->toBeTrue();

    $setting->update(['enabled_modules' => ['SalesTourPlan']]);
    $body = $f['body'];
    $body['month'] = '2026-11';
    $body['details'][0]['date'] = '2026-11-01';
    $next = $this->postJson('/api/v1/monthly-tour-plans', $body)
        ->assertSuccessful()->assertJsonPath('data.approval_required', true)->json('data');
    $this->postJson('/api/v1/monthly-tour-plans/'.$next['id'].'/submit', ['revision' => $next['revision']])
        ->assertSuccessful()->assertJsonPath('data.approval_status', 'pending')->assertJsonCount(2, 'data.approval_steps');
});

it('creates a monthly plan only when the selected method supports it', function (FieldPlanningMode $mode) {
    $fixture = fieldMtpFixture();
    $user = $fixture['rep'];
    $user->givePermissionTo(Permission::findOrCreate('Manage:FieldPlanningPreference', 'web'));
    $settings = app(FieldPlanningSettingsService::class);
    $revision = $settings->saveProposal($user, [
        'mode' => $mode->value,
        'rules' => app(FieldPlanningService::class)->preset($mode),
        'reason' => 'Verify plan creation', 'proposed_effective_on' => null,
    ], 0);
    $settings->activate($user, $revision->id, 1);
    $response = $this->postJson('/api/v1/monthly-tour-plans', $fixture['body']);
    if ($mode === FieldPlanningMode::FormalMtp) {
        $response->assertSuccessful();
    } else {
        $response->assertForbidden();
        expect(SalesTourPlan::query()->count())->toBe(0);
    }
})->with([FieldPlanningMode::DirectDcr, FieldPlanningMode::Flexible, FieldPlanningMode::FormalMtp]);

it('hides existing monthly plans after switching to direct reporting', function () {
    $fixture = fieldMtpFixture();
    $plan = $this->postJson('/api/v1/monthly-tour-plans', $fixture['body'])->assertSuccessful()->json('data');
    grantPagePermissions($fixture['rep'], 'View:TodaysTour', 'View:SalesAssistant');
    $this->getJson('/api/v1/todays-tour')->assertSuccessful()->assertJsonCount(1, 'data');
    $user = $fixture['rep'];
    $user->givePermissionTo(Permission::findOrCreate('Manage:FieldPlanningPreference', 'web'));
    $settings = app(FieldPlanningSettingsService::class);
    $revision = $settings->saveProposal($user, [...$settings->initialProposal(), 'reason' => 'Switch to direct reporting'], 0);
    $settings->activate($user, $revision->id, 1);
    $this->getJson('/api/v1/todays-tour')->assertSuccessful()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/monthly-tour-plans/'.$plan['id'])->assertForbidden();
    $this->getJson('/api/v1/day-route')->assertSuccessful()->assertJsonPath('data.stops', []);
    $this->getJson('/api/v1/todays-priorities')->assertSuccessful()->assertJsonPath('data.items', []);
    expect(SalesTourPlanResource::canViewAny())->toBeFalse()
        ->and(SalesTourPlanResource::canCreate())->toBeFalse()
        ->and(SalesTourPlan::query()->whereKey($plan['id'])->exists())->toBeTrue();
});

it('routes a legacy pending plan submitted in Admin to the same assigned mobile inbox', function () {
    $fixture = fieldMtpFixture();
    $plan = SalesTourPlan::findOrFail($this->postJson('/api/v1/monthly-tour-plans', $fixture['body'])->assertSuccessful()->json('data.id'));
    $plan->update(['approval_status' => 'pending']);
    $rep = $fixture['rep'];
    $rep->givePermissionTo(Permission::findOrCreate('ViewAny:SalesTourPlan', 'web'));
    $this->actingAs($rep, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $action = TestAction::make('submit_tour_plan')->table($plan);

    Livewire::test(ListSalesTourPlans::class)
        ->callAction($action)
        ->assertNotified('Tour plan submitted for approval')
        ->assertActionHidden($action);

    $approval = $plan->fresh()->approval;
    expect($approval->requested_by)->toBe($rep->id)
        ->and($approval->steps->pluck('assigned_user_id')->all())->toBe([$fixture['manager']->id, $fixture['director']->id]);

    Sanctum::actingAs($fixture['manager']);
    $this->getJson('/api/v1/monthly-tour-plans/inbox?month=2026-10')->assertSuccessful()->assertJsonPath('data.0.id', $plan->id);
});

it('finalizes an Admin bulk submission when tour-plan approvals are disabled', function () {
    $fixture = fieldMtpFixture();
    $plan = SalesTourPlan::findOrFail($this->postJson('/api/v1/monthly-tour-plans', $fixture['body'])->assertSuccessful()->json('data.id'));
    ApprovalSetting::instance()->update(['enabled_modules' => []]);
    $rep = $fixture['rep'];
    $rep->givePermissionTo(Permission::findOrCreate('ViewAny:SalesTourPlan', 'web'));
    $this->actingAs($rep, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListSalesTourPlans::class)
        ->selectTableRecords([$plan])
        ->callAction(TestAction::make('submit_tour_plans')->table()->bulk())
        ->assertNotified('Tour plans submitted: 1. Skipped: 0.');

    $plan->refresh();
    expect($plan->approval_status)->toBe('approved')
        ->and($plan->approved_at)->not->toBeNull()
        ->and($plan->approval)->toBeNull();
});

it('rejects an Admin submission without an approval route or update permission', function () {
    $fixture = fieldMtpFixture();
    $plan = SalesTourPlan::findOrFail($this->postJson('/api/v1/monthly-tour-plans', $fixture['body'])->assertSuccessful()->json('data.id'));
    ApprovalFlow::query()->where('module', 'SalesTourPlan')->update(['active' => false]);
    $rep = $fixture['rep'];
    $rep->givePermissionTo(Permission::findOrCreate('ViewAny:SalesTourPlan', 'web'));
    $this->actingAs($rep, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $action = TestAction::make('submit_tour_plan')->table($plan);

    Livewire::test(ListSalesTourPlans::class)->callAction($action)->assertNotified('Tour plan could not be submitted');

    $rep->revokePermissionTo('Update:SalesTourPlan');
    Livewire::test(ListSalesTourPlans::class)->assertActionHidden($action);
    expect(fn () => app(FieldMtpService::class)->submitFromAdmin($rep, $plan->id))
        ->toThrow(HttpException::class, 'This tour plan cannot be submitted.');
    expect($plan->fresh()->approval_status)->toBe('draft')
        ->and($plan->approval()->exists())->toBeFalse();
});

it('restores a stranded pending plan when approval configuration is missing and ignores a repeated submit', function () {
    $fixture = fieldMtpFixture();
    $plan = SalesTourPlan::findOrFail($this->postJson('/api/v1/monthly-tour-plans', $fixture['body'])->assertSuccessful()->json('data.id'));
    $plan->update(['approval_status' => 'pending']);
    ApprovalFlow::query()->where('module', 'SalesTourPlan')->update(['active' => false]);
    $rep = $fixture['rep'];
    $rep->givePermissionTo(Permission::findOrCreate('ViewAny:SalesTourPlan', 'web'));
    $this->actingAs($rep, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $action = TestAction::make('submit_tour_plan')->table($plan);

    Livewire::test(ListSalesTourPlans::class)->callAction($action)->assertNotified('Tour plan could not be submitted');
    expect($plan->fresh()->approval_status)->toBe('draft')
        ->and($plan->approval()->exists())->toBeFalse();

    ApprovalFlow::query()->where('module', 'SalesTourPlan')->update(['active' => true]);
    Livewire::test(ListSalesTourPlans::class)
        ->callAction($action)
        ->assertNotified('Tour plan submitted for approval');

    $approval = $plan->fresh()->approval;
    $stepIds = $approval->steps->pluck('assigned_user_id')->all();
    expect($approval->requested_by)->toBe($rep->id)
        ->and($stepIds)->toBe([$fixture['manager']->id, $fixture['director']->id]);

    expect(fn () => app(FieldMtpService::class)->submitFromAdmin($rep, $plan->id))
        ->toThrow(HttpException::class, 'This tour plan cannot be submitted.');
    $plan->refresh();
    expect($plan->approval_status)->toBe('pending')
        ->and($plan->approval->id)->toBe($approval->id)
        ->and($plan->approval->steps->pluck('assigned_user_id')->all())->toBe($stepIds);

    Sanctum::actingAs($rep);
    $this->postJson('/api/v1/monthly-tour-plans/'.$plan->id.'/submit', [
        'revision' => app(FieldMtpService::class)->revision($plan),
    ])->assertForbidden();
    expect($plan->fresh()->approval->id)->toBe($approval->id);
});
