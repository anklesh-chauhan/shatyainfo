<?php

use App\Filament\Pages\FieldChatPreferences;
use App\Filament\Pages\TodaysTour;
use App\Filament\Resources\SalesDcrs\Pages\EditSalesDcr;
use App\Models\FieldDcrEntry;
use App\Models\SalesTourPlan;
use App\Models\SalesTourPlanDetail;
use App\Models\Visit;
use App\Models\VisitOutcome;
use App\Models\VisitPreference;
use App\Services\DateFormatService;
use App\Services\Field\FieldChatOutcomeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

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
    Livewire::test(TodaysTour::class)->assertSee('aria-label="Open Field chat"', false)
        ->assertSee('tour-field-chat.heading')->assertSee('Save to daily report');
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

it('reviews a planned hospital visit and appends to one draft on today’s DCR', function (bool $web) {
    $rep = grantPagePermissions(fieldReportingUser('Hospital Rep'), 'View:TodaysTour');
    $this->actingAs($rep);
    $territory = reportingTerritory('Mumbai');
    $patch = reportingPatch($territory, 'Route 07');
    $hospital = reportingDoctor($rep, 'Sample Hospital 0001');
    $patch->companies()->attach([$hospital->id, reportingDoctor($rep, 'Sample Hospital 0002')->id]);
    $plan = SalesTourPlan::forceCreate(['user_id' => $rep->id, 'month' => now()->format('Y-m'), 'approval_status' => 'approved', 'created_by' => $rep->id, 'updated_by' => $rep->id]);
    $detail = SalesTourPlanDetail::forceCreate(['sales_tour_plan_id' => $plan->id, 'date' => today(), 'territory_id' => $territory->id, 'remarks' => 'Original tour note', 'created_by' => $rep->id, 'updated_by' => $rep->id]);
    $detail->patches()->attach($patch);
    VisitPreference::current()->update(['enable_check_in' => true]);
    if (! $web) {
        Sanctum::actingAs($rep);
    }
    $chat = $web ? route('field-chat.messages') : '/api/v1/todays-tour/chat';
    $save = $web ? route('field-chat.visits') : route('api.field-chat.visits');
    $this->postJson($chat, ['visit_mode' => true, 'message' => 'Log a visit'])
        ->assertSuccessful()->assertJsonCount(2, 'data.visit_choices');
    $this->postJson($chat, ['visit_mode' => true, 'message' => 'Sample Hospital'])
        ->assertSuccessful()->assertJsonMissingPath('data.selected_stop')->assertJsonCount(2, 'data.visit_choices');
    $selection = $this->postJson($chat, ['visit_mode' => false, 'message' => 'I met Sample Hospital 1'])
        ->assertSuccessful()->assertJsonPath('data.selected_stop.label', $hospital->name.' · '.$patch->name)->json('data.selected_stop.key');
    $note = 'Discussed the new product. Come back Friday.';
    $order = VisitOutcome::create(['code' => 'ORDER_TAKEN', 'label' => 'Order Taken']);
    $this->postJson($chat, ['visit_stop' => $selection, 'message' => $note])
        ->assertSuccessful()->assertJsonMissingPath('data.draft')->assertJsonPath('data.outcome_prompt.required', true);
    $this->postJson($chat, ['visit_stop' => $selection, 'message' => $note, 'outcome_answer' => 'They never placed an order'])
        ->assertSuccessful()->assertJsonPath('data.outcome_prompt.options.0.id', $order->id);
    $answer = $web ? ['outcome_answer' => $order->label, 'outcome_id' => $order->id] : ['outcome_answer' => 'The hospital placed an order'];
    $draft = $this->postJson($chat, ['visit_stop' => $selection, 'message' => $note, ...$answer])
        ->assertJsonPath('data.draft.visit_outcome_id', $order->id)
        ->assertSuccessful()->assertJsonPath('data.draft.next_follow_up_date', today()->next('Friday')->toDateString())->json('data.draft');
    $followUp = VisitOutcome::create(['code' => 'FOLLOW_UP_REQUIRED', 'label' => 'Follow-up Required']);
    $exchange = ['visit_stop' => $selection, 'message' => 'nothing'];
    $monday = today()->next('Monday')->toDateString();
    $this->postJson($chat, [...$exchange, 'outcome_answer' => 'folowup at next monday'])
        ->assertSuccessful()->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->assertJsonPath('data.draft.next_follow_up_date', $monday);
    $selected = $this->postJson($chat, [...$exchange, 'outcome_id' => $followUp->id])
        ->assertSuccessful()->json('data.draft');
    $revised = $this->postJson($chat, [...$exchange, 'revision' => 'folowup at next monday',
        'visit_context' => ['visit_outcome_id' => $selected['visit_outcome_id']]])
        ->assertSuccessful()->assertJsonMissingPath('data.outcome_prompt')->assertJsonPath('data.draft.remarks', 'nothing')
        ->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)->assertJsonPath('data.draft.next_follow_up_date', $monday)->json('data.draft');
    $this->postJson($chat, [...$exchange, 'revision' => 'actually Tuesday',
        'visit_context' => collect($revised)->only(['visit_outcome_id', 'next_follow_up_date'])->all()])
        ->assertSuccessful()->assertJsonPath('data.draft.next_follow_up_date', today()->next('Tuesday')->toDateString());
    $draft = $this->postJson($chat, ['visit_stop' => $selection, 'message' => $note, 'revision' => 'folowup at next monday',
        'visit_context' => collect($draft)->only(['visit_outcome_id', 'next_follow_up_date'])->all()])
        ->assertSuccessful()->assertJsonPath('data.draft.visit_outcome_id', $order->id)
        ->assertJsonPath('data.draft.next_follow_up_date', $monday)->json('data.draft');
    $this->postJson($chat, ['visit_stop' => $selection, 'message' => $note, 'ask_outcome' => true,
        'visit_context' => collect($draft)->only(['visit_outcome_id', 'next_follow_up_date'])->all()])
        ->assertSuccessful()->assertJsonPath('data.outcome_prompt.visit_context.next_follow_up_date', $monday);
    expect(Visit::query()->count())->toBe(0);
    $post = fn (array $body) => $this->postJson($save, $body, ['Idempotency-Key' => $body['event_id']]);
    $post(collect($draft)->except('visit_outcome_id')->all())->assertUnprocessable();
    expect(Visit::query()->count())->toBe(0);
    $post($draft)->assertSuccessful()->assertJsonPath('data.status', 'draft');
    $post($draft)->assertSuccessful()->assertHeader('Idempotency-Replayed', 'true');
    $visit = Visit::query()->sole();
    expect($visit->start_time)->toBeNull()->and($visit->end_time)->toBeNull()
        ->and($visit->remarks)->toBe("Original tour note\n".$note)
        ->and($visit->primaryCompany()->id)->toBe($hospital->id)
        ->and($visit->salesDcr->user_id)->toEqual($rep->id)
        ->and($visit->salesDcr->dcr_date->isToday())->toBeTrue()
        ->and($visit->salesDcr->visits_count)->toEqual(1)
        ->and($visit->followUps()->count())->toBe(1)
        ->and(substr((string) $visit->followUps()->sole()->next_follow_up_date, 0, 10))->toBe($monday)
        ->and(FieldDcrEntry::query()->count())->toBe(0);
    $visit->update(['visit_status' => 'started', 'start_time' => now()]);
    $next = [...$draft, 'event_id' => (string) Str::uuid(), 'remarks' => 'Requested a brochure.'];
    $post($next)->assertSuccessful()->assertJsonPath('data.visit_id', $visit->id)->assertJsonPath('data.status', 'started');
    expect($visit->fresh()->remarks)->toEndWith($note."\nRequested a brochure.");
    $visit->salesDcr->forceFill(['approval_status' => 'approved'])->saveQuietly();
    $post([...$next, 'event_id' => (string) Str::uuid()])->assertUnprocessable();
})->with([false, true]);

it('selects clear customer misspellings and ranks ambiguous names from the reps stops', function (bool $web) {
    $rep = grantPagePermissions(fieldReportingUser('Customer Search Rep'), 'View:TodaysTour');
    $this->actingAs($rep);
    if (! $web) {
        Sanctum::actingAs($rep);
    }
    $territory = reportingTerritory('Mumbai');
    $patch = reportingPatch($territory, 'Route 07');
    foreach (['Apollo Hospital 0004', 'Aster Clinic', 'Astor Clinic', 'Lotus Centre', 'Apollo Hospital 0014'] as $index => $name) {
        $account = reportingDoctor($rep, $name);
        $visit = Visit::query()->create(['document_number' => 'SEARCH-'.$index, 'employee_id' => $rep->id,
            'territory_id' => $territory->id, 'patch_id' => $patch->id, 'visit_date' => today(), 'visit_status' => 'draft']);
        $visit->visitables()->create(['visitable_type' => $account::class, 'visitable_id' => $account->id]);
    }
    $chat = $web ? route('field-chat.messages') : '/api/v1/todays-tour/chat';
    $lookup = fn (string $name) => $this->postJson($chat, ['visit_mode' => false, 'message' => 'Visited '.$name])->assertSuccessful();
    expect($lookup('Apolo Hospitl 0004')->json('data.selected_stop.label'))->toStartWith('Apollo Hospital 0004');
    expect($lookup('Louts')->json('data.selected_stop.label'))->toStartWith('Lotus Centre');
    $ambiguous = $lookup('Astir Clinc')->assertJsonMissingPath('data.selected_stop')->assertJsonCount(2, 'data.visit_choices')->json('data.visit_choices');
    expect(collect($ambiguous)->pluck('label')->map(fn (string $label): string => Str::before($label, ' ·'))->sort()->values()->all())
        ->toBe(['Aster Clinic', 'Astor Clinic']);
    $ranked = $lookup('Astor Clinc')->assertJsonMissingPath('data.selected_stop')->assertJsonCount(2, 'data.visit_choices');
    expect($ranked->json('data.visit_choices.0.label'))->toStartWith('Astor Clinic');
    $tentative = $lookup('Centar')->assertJsonMissingPath('data.selected_stop')->assertJsonCount(1, 'data.visit_choices');
    expect($tentative->json('data.visit_choices.0.label'))->toStartWith('Lotus Centre');
    $lookup('Apolo')->assertJsonMissingPath('data.selected_stop')->assertJsonCount(2, 'data.visit_choices');
    $lookup('Apolo Hospital 0099')->assertJsonMissingPath('data.selected_stop');
    $lookup('Zyxwv')->assertJsonMissingPath('data.selected_stop')->assertJsonCount(5, 'data.visit_choices');
})->with([false, true]);

it('reads a requested return visit and its date directly from the initial note', function (bool $web) {
    $rep = grantPagePermissions(fieldReportingUser('Return Visit Rep'), 'View:TodaysTour');
    $this->actingAs($rep);
    if (! $web) {
        Sanctum::actingAs($rep);
    }
    $territory = reportingTerritory('Mumbai');
    $patch = reportingPatch($territory, 'Route 07');
    $hospital = reportingDoctor($rep, 'Sample Hospital 0004');
    $visit = Visit::query()->create(['document_number' => 'RETURN-VISIT', 'employee_id' => $rep->id,
        'territory_id' => $territory->id, 'patch_id' => $patch->id, 'visit_date' => today(),
        'visit_type' => 'unplanned', 'visit_status' => 'draft', 'approval_status' => 'draft']);
    $visit->visitables()->create(['visitable_type' => $hospital::class, 'visitable_id' => $hospital->id]);
    $followUp = VisitOutcome::create(['code' => 'FOLLOW_UP_REQUIRED', 'label' => 'Follow-up Required']);
    $order = VisitOutcome::create(['code' => 'ORDER_TAKEN', 'label' => 'Order Taken']);
    $chat = $web ? route('field-chat.messages') : '/api/v1/todays-tour/chat';
    $similar = reportingDoctor($rep, 'Sample Hospital 0014');
    $otherVisit = $visit->replicate();
    $otherVisit->document_number = 'SIMILAR-NUMBER';
    $otherVisit->save();
    $otherVisit->visitables()->create(['visitable_type' => $similar::class, 'visitable_id' => $similar->id]);
    $select = fn () => $this->postJson($chat, ['visit_mode' => false, 'message' => 'visited 0004'])->assertSuccessful();
    $key = $select()->assertJsonPath('data.selected_stop.key', 'visit-'.$visit->id)->json('data.selected_stop.key');
    $sendNote = fn (string $note) => $this->postJson($chat, ['visit_stop' => $key, 'message' => $note])->assertSuccessful();
    foreach (['Visited last Monday.', 'They did not ask for a visit next Monday.', 'They requested a visit last Monday.'] as $pastOrDeclined) {
        $sendNote($pastOrDeclined)->assertJsonMissingPath('data.draft')->assertJsonMissingPath('data.outcome_prompt.visit_context.next_follow_up_date');
    }
    $sendNote('Asked me to visit again tomorrow.')->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->assertJsonPath('data.draft.next_follow_up_date', today()->addDay()->toDateString());
    $sendNote('They placed an order and requested another visit next Friday.')->assertJsonPath('data.draft.visit_outcome_id', $order->id)
        ->assertJsonPath('data.draft.next_follow_up_date', today()->next('Friday')->toDateString());
    $sendNote('They requested a visit. Their shipment arrives Friday.')->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->assertJsonMissingPath('data.draft.next_follow_up_date');
    $typed = 'next follouwp on next seturday';
    $saturday = today()->next('Saturday');
    $preview = $sendNote($typed)->assertJsonMissingPath('data.outcome_prompt')
        ->assertJsonPath('data.draft.remarks', $typed)->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->assertJsonPath('data.draft.next_follow_up_date', $saturday->toDateString())->json('data.message');
    expect($preview)->toEndWith('Follow-up: '.$saturday->format(app(DateFormatService::class)->dateFormat()));
    $unclear = 'follow up on sonday';
    $choices = $sendNote($unclear)->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->assertJsonMissingPath('data.draft.next_follow_up_date')->assertJsonCount(2, 'data.weekday_choices')->json('data.weekday_choices');
    foreach (['Monday', 'Sunday'] as $index => $weekday) {
        $day = today()->next($weekday);
        expect($choices[$index])->toBe(['date' => $day->toDateString(), 'label' => $day->format('l · '.app(DateFormatService::class)->dateFormat())]);
        $this->postJson($chat, ['visit_stop' => $key, 'message' => $unclear, 'revision' => $choices[$index]['date'],
            'visit_context' => ['visit_outcome_id' => $followUp->id]])->assertSuccessful()
            ->assertJsonCount(0, 'data.weekday_choices')->assertJsonPath('data.draft.remarks', $unclear)
            ->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)->assertJsonPath('data.draft.next_follow_up_date', $day->toDateString());
    }
    $sendNote('Come on next sonday')->assertJsonCount(2, 'data.weekday_choices');
    $weekNote = 'product disscussion and folloup next week';
    $week = $sendNote($weekNote)->assertJsonCount(7, 'data.weekday_choices')
        ->assertJsonMissingPath('data.draft.next_follow_up_date')->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->json('data.weekday_choices');
    $nextMonday = today()->next('Monday');
    foreach ($week as $offset => $choice) {
        $day = $nextMonday->copy()->addDays($offset);
        expect($choice)->toBe(['date' => $day->toDateString(), 'label' => $day->format('l · '.app(DateFormatService::class)->dateFormat())]);
    }
    $chooseDay = fn (string $revision) => $this->postJson($chat, ['visit_stop' => $key, 'message' => $weekNote,
        'revision' => $revision, 'visit_context' => ['visit_outcome_id' => $followUp->id]])->assertSuccessful();
    foreach ([$week[6]['date'], 'Sunday'] as $reply) {
        $chooseDay($reply)->assertJsonCount(0, 'data.weekday_choices')->assertJsonPath('data.draft.next_follow_up_date', $week[6]['date'])
            ->assertJsonPath('data.draft.remarks', $weekNote);
    }
    $sendNote('Follow up Wednesday next week')->assertJsonCount(0, 'data.weekday_choices')->assertJsonPath('data.draft.next_follow_up_date', $week[2]['date']);
    $this->postJson($chat, ['visit_stop' => $key, 'message' => 'Discussed samples.', 'revision' => 'next week',
        'visit_context' => ['visit_outcome_id' => $order->id, 'next_follow_up_date' => today()->toDateString()]])->assertSuccessful()
        ->assertJsonCount(7, 'data.weekday_choices')->assertJsonMissingPath('data.draft.next_follow_up_date')
        ->assertJsonPath('data.draft.visit_outcome_id', $order->id);
    $this->postJson($chat, ['visit_stop' => $key, 'message' => $unclear, 'revision' => 'actually seturday',
        'visit_context' => ['visit_outcome_id' => $followUp->id]])->assertSuccessful()
        ->assertJsonPath('data.draft.remarks', $unclear)->assertJsonPath('data.draft.next_follow_up_date', $saturday->toDateString());
    $note = 'asked for visit next monday';
    $monday = today()->next('Monday')->toDateString();
    foreach (array_keys(DateFormatService::FORMATS) as $format) {
        app(DateFormatService::class)->save($format);
        $message = $sendNote($note)->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
            ->assertJsonPath('data.draft.next_follow_up_date', $monday)->json('data.message');
        expect($message)->toEndWith('Follow-up: '.today()->next('Monday')->format($format));
    }
    $note = 'product disscussion and they asked for come at next monday';
    $draft = $sendNote($note)->assertJsonMissingPath('data.outcome_prompt')
        ->assertJsonPath('data.draft.remarks', $note)->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->assertJsonPath('data.draft.next_follow_up_date', $monday)->json('data.draft');
    expect($visit->followUps()->exists())->toBeFalse();
    $this->postJson($web ? route('field-chat.visits') : route('api.field-chat.visits'), $draft, ['Idempotency-Key' => $draft['event_id']])
        ->assertSuccessful()->assertJsonPath('data.status', 'draft');
    expect($visit->fresh()->remarks)->toBe($note)
        ->and(substr((string) $visit->followUps()->sole()->next_follow_up_date, 0, 10))->toBe($monday);
    expect($otherVisit->followUps()->exists())->toBeFalse();
    app(FieldChatOutcomeSettings::class)->store(['require_outcome' => true, 'outcome_ids' => [$order->id], 'capture_follow_up' => false]);
    $sendNote($note)->assertJsonMissingPath('data.draft')->assertJsonPath('data.outcome_prompt.options.0.id', $order->id)
        ->assertJsonMissingPath('data.outcome_prompt.visit_context.next_follow_up_date');
    $visit->update(['visit_status' => 'completed']);
    $select()->assertJsonMissingPath('data.selected_stop')->assertJsonMissingPath('data.draft')
        ->assertJsonPath('data.visit_choices.0.key', 'visit-'.$otherVisit->id);
})->with([false, true]);

it('understands everyday follow-up wording and the date typed beside it', function () {
    $rep = grantPagePermissions(fieldReportingUser('Wording Rep'), 'View:TodaysTour');
    $this->actingAs($rep);
    Sanctum::actingAs($rep);
    $territory = reportingTerritory('Mumbai');
    $patch = reportingPatch($territory, 'Route 07');
    $hospital = reportingDoctor($rep, 'Sample Hospital 0004');
    $visit = Visit::query()->create(['document_number' => 'WORDING-VISIT', 'employee_id' => $rep->id,
        'territory_id' => $territory->id, 'patch_id' => $patch->id, 'visit_date' => today(),
        'visit_type' => 'unplanned', 'visit_status' => 'draft', 'approval_status' => 'draft']);
    $visit->visitables()->create(['visitable_type' => $hospital::class, 'visitable_id' => $hospital->id]);
    $followUp = VisitOutcome::create(['code' => 'FOLLOW_UP_REQUIRED', 'label' => 'Follow-up Required']);
    $order = VisitOutcome::create(['code' => 'ORDER_TAKEN', 'label' => 'Order Taken']);
    $send = fn (string $note) => $this->postJson('/api/v1/todays-tour/chat', ['visit_stop' => 'visit-'.$visit->id, 'message' => $note])->assertSuccessful();
    $friday = today()->next('Friday')->toDateString();
    $scheduled = [
        'Come again tomorrow.' => today()->addDay()->toDateString(),
        'Please visit on Wensday.' => today()->next('Wednesday')->toDateString(),
        'Come back next Fridya.' => $friday,
        'Doctor told us to meet again next Monday.' => today()->next('Monday')->toDateString(),
        'Pls revisit next Friday.' => $friday,
        'fu on Friday' => $friday,
        'f/up Friday' => $friday,
        'callback next Tuesday' => today()->next('Tuesday')->toDateString(),
        'Will visit again day after tomorrow.' => today()->addDays(2)->toDateString(),
        'folow up tommorow' => today()->addDay()->toDateString(),
        'Asked for an appointment next Wednesday.' => today()->next('Wednesday')->toDateString(),
        'see you next Thursday' => today()->next('Thursday')->toDateString(),
        'come back in 3 days' => today()->addDays(3)->toDateString(),
        'check back in a couple of days' => today()->addDays(2)->toDateString(),
        'follow up end of the week' => (today()->isFriday() ? today() : today()->next('Friday'))->toDateString(),
        'meet again Monday after next' => today()->next('Monday')->addWeek()->toDateString(),
        'phir se monday milna' => today()->next('Monday')->toDateString(),
        'nxt visit on Friday' => $friday,
        'circle back today' => today()->toDateString(),
        'need to come back tmrw' => today()->addDay()->toDateString(),
    ];
    foreach ($scheduled as $note => $date) {
        $send($note)->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
            ->assertJsonPath('data.draft.remarks', $note)
            ->assertJsonPath('data.draft.next_follow_up_date', $date);
    }
    $send('Let\'s meet again next week')->assertJsonCount(7, 'data.weekday_choices')
        ->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)->assertJsonMissingPath('data.draft.next_follow_up_date');
    $send('They placed an order. Next visit on Friday.')->assertJsonPath('data.draft.visit_outcome_id', $order->id)
        ->assertJsonPath('data.draft.next_follow_up_date', $friday);
    $send('follow up last Friday')->assertJsonPath('data.draft.visit_outcome_id', $followUp->id)
        ->assertJsonMissingPath('data.draft.next_follow_up_date');
    foreach (['Do not come again Friday.', 'Don\'t ask to come back Monday.', 'Maybe call back Tuesday.'] as $declined) {
        $send($declined)->assertJsonMissingPath('data.draft')->assertJsonMissingPath('data.outcome_prompt.visit_context.next_follow_up_date');
    }
});

it('keeps chat settings separate from visit field rules and limits management to admins', function () {
    $user = reportingUser('Chat Preferences');
    $this->actingAs($user);
    Livewire::test(FieldChatPreferences::class)->assertForbidden();
    $user->assignRole(Role::findOrCreate('administration_admin', 'web'));
    $prefs = VisitPreference::current()->refresh();
    $before = $prefs->getRawOriginal();
    $allowed = VisitOutcome::create(['code' => 'DEMO_GIVEN', 'label' => 'Product Detailing Completed']);
    VisitOutcome::create(['code' => 'ORDER_TAKEN', 'label' => 'Order Taken']);
    Livewire::test(FieldChatPreferences::class)
        ->fillForm(['require_outcome' => false, 'outcome_ids' => [$allowed->id], 'capture_follow_up' => false])
        ->call('save')->assertHasNoFormErrors();
    $service = app(FieldChatOutcomeSettings::class);
    $settings = $service->settings();
    expect($settings['require_outcome'])->toBeFalse()->and($settings['capture_follow_up'])->toBeFalse()
        ->and($service->options($settings)->modelKeys())->toBe([$allowed->id])
        ->and($prefs->fresh()->getRawOriginal())->toBe($before);
});
