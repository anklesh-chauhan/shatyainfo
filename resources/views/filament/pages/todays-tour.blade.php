<x-filament-panels::page>
    @include('filament.components.field-chat')
    <div x-data x-on:back-by-selected.window="$nextTick(() => $el.scrollIntoView({block: 'center'}))">
        @if ($reminder = $this->returnReminder)
            <x-filament::section>
                <x-slot name="heading">Back by {{ \Illuminate\Support\Carbon::parse($reminder['return_at'])->format('H:i') }} · {{ $reminder['doctor'] }}</x-slot>
                <div class="space-y-2" wire:key="return-{{ $reminder['id'] }}"
                     x-data="{ due: false, timer: null, init() { const check = () => this.due = Date.now() >= Date.parse(@js($reminder['remind_at'])); check(); this.timer = setInterval(check, 1000) }, destroy() { clearInterval(this.timer) } }">
                    <p role="alert" x-show="due" x-cloak class="font-semibold">Time to return to the clinic.</p>
                    <p>Return reminder at {{ \Illuminate\Support\Carbon::parse($reminder['remind_at'])->format('H:i') }}.</p>
                    @if ($reminder['follow_up_id'] && auth()->user()->can(['ViewAny:FollowUp', 'View:FollowUp', 'Update:FollowUp']))
                        <p>{{ implode(' · ', array_filter([$reminder['destination'], $reminder['follow_up']])) }}</p>
                        <x-filament::button wire:click="finishReturnFollowUp({{ $reminder['id'] }})">Mark follow-up done</x-filament::button>
                        @error('follow_up_id') <p role="alert">{{ $message }}</p> @enderror
                        @error('approval_status') <p role="alert">{{ $message }}</p> @enderror
                    @endif
                    <x-filament::button color="gray" wire:click="clearReturnReminder({{ $reminder['id'] }})">Clear reminder</x-filament::button>
                    @if (config('services.firebase.enabled'))
                        <x-filament::button color="gray" x-on:click="$dispatch('enable-return-alerts')">Enable device alerts</x-filament::button>
                    @else
                        <p class="text-sm">Keep Today’s Tour open for the on-screen reminder.</p>
                    @endif
                </div>
            </x-filament::section>
        @elseif ($backByStop)
            <x-filament::section>
                <x-slot name="heading">Back by</x-slot>
                <div class="space-y-2">
                    <label for="return-time">When did the clinic ask you to return? ({{ config('app.timezone') }})</label>
                    <x-filament::input.wrapper>
                        <x-filament::input id="return-time" type="time" wire:model="returnTime" />
                    </x-filament::input.wrapper>
                    <x-filament::button wire:click="checkReturnTime">Check available time</x-filament::button>
                    <x-filament::button color="gray" wire:click="closeBackBy">Cancel</x-filament::button>
                    @foreach (['returnTime', 'return_at', 'doctor_id', 'follow_up_id'] as $field)
                        @error($field) <p role="alert">{{ $message }}</p> @enderror
                    @endforeach
                    @if ($backByPreview)
                        @php
                            $option = $backByPreview['suggestion'];
                        @endphp
                        @if ($option)
                            <p class="font-semibold">{{ $option['account'] ?? $option['medium'] }} · {{ $option['label'] }}</p>
                            @if ($option['mode'] === 'walk')
                                <p>Estimated {{ $option['walk_minutes'] }} min walk each way, {{ $backByPreview['task_minutes'] }} min for the follow-up, and a {{ $backByPreview['buffer_minutes'] }} min return buffer.</p>
                                <p>Estimated return {{ \Illuminate\Support\Carbon::parse($option['estimated_return_at'])->format('H:i') }} · {{ $option['spare_minutes'] }} min to spare.</p>
                            @else
                                <p>{{ $option['medium'] }} from the clinic · allow {{ $backByPreview['task_minutes'] }} min.</p>
                            @endif
                            <x-filament::button wire:click="setReturnReminder(true)">Take follow-up</x-filament::button>
                        @else
                            <p>No due follow-up fits this window.</p>
                        @endif
                        <x-filament::button color="gray" wire:click="setReturnReminder(false)">Stay here and remind me</x-filament::button>
                    @endif
                </div>
            </x-filament::section>
        @endif
    </div>
    <div class="mb-6 flex items-center justify-between gap-4 w-full relative overflow-hidden h-11 md:h-auto">

        <div class="w-full pr-36 transition-all duration-300 focus-within:pr-0 md:pr-0 md:flex-[3]">
            <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                <x-filament::input
                    type="text"
                    wire:model.live.debounce.500ms="search"
                    placeholder="Search companies by name..."
                />
            </x-filament::input.wrapper>
        </div>

        <div class="absolute right-0 top-1/2 -translate-y-1/2 flex items-center justify-end gap-1 min-w-max transition-all duration-300 pointer-events-auto [div:focus-within~&]:translate-x-full [div:focus-within~&]:opacity-0 md:relative md:top-0 md:translate-y-0 md:flex-[1] md:[div:focus-within~&]:translate-x-0 md:[div:focus-within~&]:opacity-100">
            <x-filament::icon-button
                icon="heroicon-m-chevron-left"
                wire:click="previousDay"
                color="gray"
            />

            <div class="px-2 py-2 text-sm font-semibold whitespace-nowrap">
                {{ \Carbon\Carbon::parse($selectedDate)->format(app(\App\Services\DateFormatService::class)->dateFormat()) }}
            </div>

            <x-filament::icon-button
                icon="heroicon-m-chevron-right"
                wire:click="nextDay"
                color="gray"
            />
        </div>

    </div>

    @php
        // Check if there are ANY companies left across all patches after filtering
        $hasResults = $todayPlans->contains(fn($plan) =>
            $plan->patches->contains(fn($patch) => $patch->companies->isNotEmpty())
        );
    @endphp

    @if (!$hasResults)
        <x-filament::card class="flex flex-col items-center justify-center p-12 text-center space-y-2">
            <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-8 w-8 text-gray-400" />
            <h2 class="text-lg font-bold">No results found</h2>
            <p class="text-sm text-gray-500">Try adjusting your search term "{{ $search }}".</p>
        </x-filament::card>
    @else

        <div class="grid gap-y-6">
            @foreach ($todayPlans as $detail)
                <div class="grid gap-y-2">
                    @foreach ($detail->patches as $patch)
                        <x-filament::section collapsible>
                            <x-slot name="heading">
                                <span class="text-xl font-bold tracking-tight">
                                    Patch: {{ $patch->name }}
                                </span>
                            </x-slot>

                            @if ($patch->companies->isEmpty())
                                <p class="text-sm text-gray-500 italic">No customers mapped to this patch.</p>
                            @else
                                <div class="grid grid-cols-1 md:grid-cols-3 gap-4"> {{-- Increased gap for better spacing --}}
                                    @foreach ($patch->companies as $company)
                                        @php
                                            // Fetch the visit record for this specific company and tour plan detail
                                            // 1. Get the visit record
                                            $visitRecord = \App\Models\Visit::query()
                                                ->where('employee_id', auth()->id())
                                                ->where('sales_tour_plan_detail_id', $detail->id)
                                                ->where('patch_id', $patch->id)
                                                ->whereHas('visitables', fn ($q) =>
                                                    $q->where('visitable_type', \App\Models\AccountMaster::class)
                                                    ->where('visitable_id', $company->id)
                                                )->first();

                                            // 2. Define all UI variables in one place
                                            $status = $this->getVisitStatus($company->id, $detail->id, $patch->id);
                                            $visitId = $visitRecord?->id;

                                            // 3. Fix the $contact variable
                                            $contact = $company->contactDetails->first();
                                        @endphp

                                        <x-filament::card class="relative flex flex-col justify-between space-y-4">

                                            {{-- 🟢 Status Indicator Dot (Top Right) --}}
                                            <div class="absolute top-3 right-3 flex items-center gap-1.5">
                                                @if($status === 'started')
                                                    <span class="relative flex h-2 w-2">
                                                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-warning-400 opacity-75"></span>
                                                        <span class="relative inline-flex rounded-full h-2 w-2 bg-warning-500"></span>
                                                    </span>
                                                    <span class="text-[10px] font-bold text-warning-600 uppercase tracking-wider">Started</span>

                                                @elseif($status === 'completed')
                                                    <span class="relative flex h-2 w-2 rounded-full bg-success-500"></span>
                                                    <span class="text-[10px] font-bold text-success-600 uppercase tracking-wider">Done</span>

                                                @elseif($status === 'cancelled')
                                                    <span class="relative flex h-2 w-2 rounded-full bg-danger-500"></span>
                                                    <span class="text-[10px] font-bold text-danger-600 uppercase tracking-wider">Cancelled</span>

                                                @elseif($status === 'rescheduled')
                                                    <span class="relative flex h-2 w-2 rounded-full bg-info-500"></span>
                                                    <span class="text-[10px] font-bold text-info-600 uppercase tracking-wider">Rescheduled</span>

                                                @else
                                                    <span class="text-[10px] font-bold text-gray-400 uppercase tracking-wider">Planned</span>
                                                @endif
                                            </div>

                                            <div class="space-y-2">
                                                @if ($company->typeMaster?->name)
                                                    <x-filament::badge color="primary" size="sm" class="w-fit">
                                                        {{ $company->typeMaster->name }}
                                                    </x-filament::badge>
                                                @endif

                                                <p class="font-semibold text-gray-900 dark:text-white line-clamp-2 pr-12">
                                                    {{ $company->name }}
                                                </p>

                                                @if ($company->phone_number)
                                                    <div class="flex items-center gap-2">
                                                        <x-filament::icon icon="heroicon-m-phone" class="w-4 h-4 text-gray-400" />
                                                        <a href="tel:{{ $company->phone_number }}"
                                                           class="text-primary-600 hover:underline text-sm font-medium">
                                                            {{ $company->phone_number }}
                                                        </a>
                                                    </div>
                                                @endif

                                                @if ($contact)
                                                    <div class="text-sm text-gray-600 dark:text-gray-300 space-y-1 pt-1 border-t border-gray-100 dark:border-gray-800">
                                                        <div class="flex items-center gap-2">
                                                            <x-filament::icon icon="heroicon-m-user" class="w-4 h-4 text-gray-400" />
                                                            <span class="font-medium text-gray-800 dark:text-gray-200">
                                                                {{ $contact->full_name }}
                                                            </span>
                                                        </div>

                                                        @if ($contact->mobile_number)
                                                            <div class="flex items-center gap-2 pl-6">
                                                                <a href="tel:{{ $contact->mobile_number }}"
                                                                   class="text-xs text-gray-500 hover:underline">
                                                                    {{ $contact->mobile_number }}
                                                                </a>
                                                            </div>
                                                        @endif
                                                    </div>
                                                @else
                                                    <p class="text-xs text-gray-400 italic pt-1 border-t border-gray-100 dark:border-gray-800">No contact person</p>
                                                @endif
                                            </div>

                                            <div class="flex flex-col gap-2 w-full mt-3">
                                                {{-- 1. Main Action Button --}}
                                                <x-filament::button
                                                    size="sm"
                                                    icon="{{ match($status) {
                                                        'completed' => 'heroicon-m-check-badge',
                                                        'cancelled' => 'heroicon-m-x-circle',
                                                        'rescheduled' => 'heroicon-m-arrow-path',
                                                        'draft' => 'heroicon-m-play-pause',
                                                        default => 'heroicon-m-play'
                                                    } }}"
                                                    color="{{ match($status) {
                                                        'completed' => 'gray',
                                                        'cancelled' => 'danger',
                                                        'rescheduled' => 'info',
                                                        'draft' => 'warning',
                                                        default => 'primary'
                                                    } }}"
                                                    wire:click="openVisit({{ $detail->id }}, {{ $detail->sales_tour_plan_id }}, {{ $detail->territory_id }}, {{ $patch->id }}, {{ $company->id }})"
                                                    class="w-full shadow-sm"
                                                    :disabled="!auth()->user()?->can(['ViewAny:Visit', 'View:Visit', 'Update:Visit']) || in_array($status, ['completed', 'cancelled', 'rescheduled'])"
                                                >
                                                    @if($status === 'started')
                                                        Started
                                                    @elseif($status === 'completed')
                                                        Done
                                                    @elseif($status === 'cancelled')
                                                        Cancelled
                                                    @elseif($status === 'rescheduled')
                                                        Rescheduled
                                                    @else
                                                        Planned
                                                    @endif

                                                </x-filament::button>

                                                {{-- 2. Secondary Row (Cancel / Reschedule) --}}
                                                {{-- Only show if the visit is not already finalized --}}
                                                @if(!in_array($status, ['completed', 'cancelled', 'rescheduled']))
                                                    @if (!$this->returnReminder && $selectedDate === today()->toDateString() && \App\Services\Field\BackByService::supportsAccount($company) && $status !== 'checked_out_pending')
                                                        <x-filament::button outlined size="sm" icon="heroicon-o-clock" wire:click="chooseReturnStop({{ $detail->id }}, {{ $patch->id }}, {{ $company->id }})">Back by</x-filament::button>
                                                    @endif
                                                    <div class="flex gap-2 w-full">
                                                        <div class="flex-1">
                                                            {{ ($this->cancelAction)([
                                                                'visit_id' => $visitId,
                                                                'company_id' => $company->id,
                                                                'detail_id' => $detail->id,
                                                                'patch_id' => $patch->id
                                                                ])
                                                            }}
                                                        </div>
                                                        <div class="flex-1">
                                                            {{ ($this->rescheduleAction)([
                                                                'visit_id' => $visitId,
                                                                'company_id' => $company->id,
                                                                'detail_id' => $detail->id,
                                                                'patch_id' => $patch->id
                                                                ])
                                                            }}
                                                        </div>
                                                    </div>
                                                @endif
                                            </div>

                                        </x-filament::card>
                                    @endforeach
                                </div>
                            @endif
                        </x-filament::section>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
