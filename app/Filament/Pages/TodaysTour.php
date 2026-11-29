<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Helpers\SalesDocumentQuickCreate;
use App\Models\AccountMaster;
use App\Models\Quote;
use App\Models\SalesOrder;
use App\Models\SalesTourPlanDetail;
use App\Models\Visit;
use App\Services\DateFormatService;
use App\Services\Field\BackByService;
use App\Traits\HasVisitManagement;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class TodaysTour extends Page implements HasActions, HasForms
{
    protected static ?int $navigationSort = 30;

    protected static string|\UnitEnum|null $navigationGroup = 'My Workspace';

    use HasVisitManagement, InteractsWithActions, InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?string $navigationLabel = 'Today’s Visits';

    protected string $view = 'filament.pages.todays-tour';

    /**
     * Collection of SalesTourPlanDetail for today
     */
    public Collection $todayPlans;

    // Date filter
    public string $selectedDate;

    // Search property
    public ?string $search = '';

    #[Locked]
    public ?array $backByStop = null;

    #[Locked]
    public ?array $backByPreview = null;

    public string $returnTime = '';

    #[Computed]
    public function returnReminder(): ?array
    {
        return app(BackByService::class)->active(Auth::user());
    }

    public function chooseReturnStop(int $detailId, int $patchId, int $doctorId): void
    {
        $this->resetValidation();
        $this->backByStop = ['detail_id' => $detailId, 'patch_id' => $patchId, 'doctor_id' => $doctorId];
        $this->returnTime = now()->addMinutes(40)->format('H:i');
        $this->backByPreview = null;
        $this->dispatch('back-by-selected');
    }

    private function returnInput(): array
    {
        abort_unless($this->backByStop, 422);
        $this->validate(['returnTime' => ['required', 'date_format:H:i']]);

        return $this->backByStop + ['return_at' => today()->setTimeFromTimeString($this->returnTime)->toIso8601String()];
    }

    public function checkReturnTime(): void
    {
        $this->backByPreview = null;
        $this->resetValidation();
        $this->backByPreview = app(BackByService::class)->preview(Auth::user(), $this->returnInput());
    }

    public function setReturnReminder(bool $takeFollowUp): void
    {
        $input = $this->returnInput();
        if (($this->backByPreview['return_at'] ?? null) !== $input['return_at']) {
            $this->checkReturnTime();

            return;
        }
        $input['follow_up_id'] = $takeFollowUp ? ($this->backByPreview['suggestion']['id'] ?? null) : null;
        app(BackByService::class)->save(Auth::user(), $input);
        $this->reset('backByStop', 'backByPreview');
        unset($this->returnReminder);
    }

    public function clearReturnReminder(int $id): void
    {
        app(BackByService::class)->dismiss(Auth::user(), $id);
        unset($this->returnReminder);
    }

    public function closeBackBy(): void
    {
        $this->reset('backByStop', 'backByPreview');
    }

    public function finishReturnFollowUp(int $id): void
    {
        app(BackByService::class)->finish(Auth::user(), $id);
        unset($this->returnReminder);
        Notification::make()->success()->title('Follow-up completed')->send();
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->canAccessBusinessPage('View:TodaysTour') ?? false;
    }

    public function mount(): void
    {
        $this->selectedDate = now()->toDateString();

        $this->loadPlans();
    }

    public function loadPlans(): void
    {
        $this->reset('backByStop', 'backByPreview');
        $this->todayPlans = SalesTourPlanDetail::query()
            ->whereDate('date', $this->selectedDate)
            ->whereHas('tourPlan', fn ($q) => $q->where('user_id', Auth::id()))
            ->with([
                'territory',
                'tourPlan',
                'patches.companies' => function ($query) {
                    // If searching, filter the companies right in the SQL query
                    if (filled($this->search)) {
                        $query->whereLike('name', '%'.$this->search.'%');
                    }
                    $query->with(['typeMaster', 'contactDetails']);
                },
            ])
            ->get();
    }

    // Trigger search update
    public function updatedSearch(): void
    {
        $this->loadPlans();
    }

    // Trigger selected date upadte
    public function updatedSelectedDate(): void
    {
        $this->loadPlans();
    }

    public function previousDay(): void
    {
        $this->selectedDate = Carbon::parse($this->selectedDate)
            ->subDay()
            ->toDateString();

        $this->loadPlans();
    }

    public function nextDay(): void
    {
        $this->selectedDate = Carbon::parse($this->selectedDate)
            ->addDay()
            ->toDateString();

        $this->loadPlans();
    }

    // The status of a specific company
    public function getVisitStatus(int $companyId, int $detailId, int $patchId): string
    {
        $visit = Visit::query()
            ->where('employee_id', Auth::id())
            ->where('sales_tour_plan_detail_id', $detailId)
            ->where('patch_id', $patchId)
            ->whereHas('visitables', fn ($q) => $q->where('visitable_type', AccountMaster::class)
                ->where('visitable_id', $companyId)
            )
            ->first();

        if (! $visit) {
            return 'planned';
        }

        if ($visit->visit_status === 'cancelled' && $visit->reschedule_state !== 'none') {
            return 'rescheduled';
        }

        return $visit->visit_status;
    }

    /**
     * Start or open a Visit for a customer
     */
    public function openVisit(
        int $salesTourPlanDetailId,
        int $salesTourPlanId,
        int $territoryId,
        int $patchId,
        int $companyId
    ) {
        abort_unless(Auth::user()?->can('Update:Visit'), 403);
        $visit = $this->ensureVisitExists($salesTourPlanDetailId, $patchId, $companyId);

        // Redirect to Visit edit page
        return redirect()->route(
            'filament.admin.resources.visits.edit',
            $visit
        );
    }

    public function createQuote(int $salesTourPlanDetailId, int $patchId, int $companyId)
    {
        abort_unless(QuoteResource::canCreate(), 403);

        $visit = $this->ensureVisitExists($salesTourPlanDetailId, $patchId, $companyId);

        $document = SalesDocumentQuickCreate::createFromVisit($visit, Quote::class);

        return redirect()->route('filament.admin.resources.quotes.edit', $document);
    }

    public function createSalesOrder(int $salesTourPlanDetailId, int $patchId, int $companyId)
    {
        abort_unless(SalesOrderResource::canCreate(), 403);

        $visit = $this->ensureVisitExists($salesTourPlanDetailId, $patchId, $companyId);

        $document = SalesDocumentQuickCreate::createFromVisit($visit, SalesOrder::class);

        return redirect()->route('filament.admin.resources.sales-orders.edit', $document);
    }

    public function cancelAction(): Action
    {
        return Action::make('cancel')
            ->authorize(fn (): bool => (bool) Auth::user()?->can('Update:Visit'))
            ->label('Cancel')
            ->icon('heroicon-m-x-mark')
            ->color('danger')
            ->outlined()
            ->size('sm')
            ->form([
                Textarea::make('cancel_reason')
                    ->label('Cancellation Reason')
                    ->required(),
            ])
            ->action(function (array $data, array $arguments) {

                // Use the trait!
                $visit = $this->ensureVisitExists(
                    $arguments['detail_id'],
                    $arguments['patch_id'],
                    $arguments['company_id'],
                    $arguments['visit_id'] ?? null
                );

                $visit->update([
                    'visit_status' => 'cancelled',
                    'reschedule_state' => 'none',
                    'cancel_reason' => $data['cancel_reason'],
                ]);

                Notification::make()
                    ->title('Visit Cancelled')
                    ->danger()
                    ->send();

                $this->loadPlans();
            });
    }

    public function rescheduleAction(): Action
    {
        return Action::make('reschedule')
            ->authorize(fn (): bool => (bool) Auth::user()?->can('Update:Visit'))
            ->label('Reschedule')
            ->color('info')
            ->icon('heroicon-m-calendar-days')
            ->form([
                DatePicker::make('rescheduled_for') // 👈 Ensure this matches $data key
                    ->label('Proposed New Date')
                    ->required()
                    ->native(false)
                    ->minDate(now()->addDay()) // Cannot reschedule to today or the past
                    ->displayFormat(fn (): string => app(DateFormatService::class)->dateFormat()),

                Textarea::make('cancel_reason')
                    ->label('Reason for Rescheduling')
                    ->placeholder('Why are we moving this visit?')
                    ->required(),
            ])
            ->action(function (array $data, array $arguments) {
                // Use the trait!
                $visit = $this->ensureVisitExists(
                    $arguments['detail_id'],
                    $arguments['patch_id'],
                    $arguments['company_id'],
                    $arguments['visit_id'] ?? null
                );

                // 2. Perform the update with safety checks
                $visit->update([
                    'visit_status' => 'cancelled',
                    'reschedule_state' => 'requested',
                    'rescheduled_for' => $data['rescheduled_for'] ?? null, // Use null-coalescing
                    'cancel_reason' => $data['cancel_reason'] ?? 'No reason provided',
                ]);

                Notification::make()
                    ->title('Reschedule Requested')
                    ->info()
                    ->send();

                $this->loadPlans();
            });
    }
}
