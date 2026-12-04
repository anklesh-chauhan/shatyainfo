<div class="fixed z-40 right-[max(1rem,env(safe-area-inset-right))] bottom-[max(1rem,env(safe-area-inset-bottom))]">
<x-filament::modal id="tour-field-chat" width="lg" teleport="body">
    <x-slot name="trigger">
        <button type="button" title="Field chat" aria-label="Open Field chat" aria-haspopup="dialog"
                class="grid size-14 cursor-pointer place-items-center rounded-full bg-primary-600 text-white shadow-lg hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600">
            <x-heroicon-s-chat-bubble-left-right class="size-6" aria-hidden="true" />
        </button>
    </x-slot>
    <x-slot name="heading">Field chat</x-slot>
    <div class="space-y-3" x-data="{
        messages: [], input: '', draft: null, busy: false, error: '', reportMode: false,
        visitMode: false, choices: [], weekdayChoices: [], stop: null, outcomePrompt: null, editingVisit: false,
        choose(stop) {
            this.error = '';
            this.stop = stop;
            this.choices = [];
            this.visitMode = true;
            this.add('Field chat', 'What did you discuss at ' + stop.label + '?');
            this.$nextTick(() => this.$refs.input.focus());
        },
        resetVisit() { this.visitMode = false; this.choices = []; this.stop = null; this.outcomePrompt = null; this.editingVisit = false; this.input = ''; },
        async post(url, data, key) {
            const response = await fetch(url, {
                method: 'POST', headers: {
                    'Content-Type': 'application/json', Accept: 'application/json',
                    'X-CSRF-TOKEN': @js(csrf_token()), ...(key ? { 'Idempotency-Key': key } : {})
                }, body: JSON.stringify(data)
            });
            if (!response.ok) {
                const result = await response.json().catch(() => ({}));
                throw new Error(result.message || 'The request failed. Please try again.');
            }
            return await response.json();
        },
        add(speaker, text) {
            this.messages.push({ speaker, text });
            this.$nextTick(() => this.$refs.history.scrollTop = this.$refs.history.scrollHeight);
        },
        async send(text, reportMode, visitMode = this.visitMode, action = {}) {
            if (this.busy || (this.draft && !this.draft.visit_stop) || !text.trim()) return;
            this.busy = true;
            this.error = '';
            try {
                const { data } = await this.post(@js(route('field-chat.messages')), {
                    message: this.editingVisit ? text.trim() : this.outcomePrompt?.remarks ?? this.draft?.remarks ?? text.trim(), report_mode: reportMode, visit_mode: visitMode,
                    ...(this.draft?.visit_stop ? {
                        visit_context: {visit_outcome_id: this.draft.visit_outcome_id, next_follow_up_date: this.draft.next_follow_up_date},
                        ...(!this.editingVisit && !action.ask_outcome ? {revision: text.trim()} : {})
                    } : this.outcomePrompt?.visit_context ? {visit_context: this.outcomePrompt.visit_context} : {}),
                    ...(this.outcomePrompt ? {outcome_answer: text.trim()} : {}), ...action,
                    ...(this.stop ? {visit_stop: this.stop.key} : {})
                });
                this.add('You', text.trim());
                this.add('Field chat', data.message);
                this.draft = data.draft || null;
                this.weekdayChoices = data.weekday_choices || [];
                this.editingVisit = false;
                this.outcomePrompt = data.outcome_prompt || null;
                this.choices = data.visit_choices || [];
                this.stop = data.selected_stop || this.stop;
                this.visitMode = !!(this.stop || this.choices.length);
                this.reportMode = false;
                this.input = '';
            } catch (e) { this.error = e.message; } finally { this.busy = false; }
        },
        async save() {
            if (this.busy || !this.draft) return;
            this.busy = true;
            this.error = '';
            try {
                const url = this.draft.visit_stop ? @js(route('field-chat.visits')) : @js(route('field-chat.reports'));
                const { data } = await this.post(url, this.draft, this.draft.event_id);
                this.add('Field chat', this.draft.visit_stop ? data.message : 'Saved to your daily report for ' + this.draft.date + '.');
                this.draft = null;
                this.resetVisit();
                this.$nextTick(() => this.$refs.input.focus());
            } catch (e) { this.error = e.message; } finally { this.busy = false; }
        },
        edit() {
            this.input = this.draft.remarks;
            this.editingVisit = !!this.draft.visit_stop;
            if (!this.editingVisit) this.draft = null;
            this.reportMode = !this.stop;
            this.error = '';
            this.$nextTick(() => this.$refs.input.focus());
        }
    }">
        <div x-ref="history" role="log" aria-label="Field chat messages" class="max-h-72 space-y-2 overflow-y-auto">
            <template x-for="(message, index) in messages" :key="index">
                <div>
                    <strong class="text-sm" x-text="message.speaker"></strong>
                    <p class="whitespace-pre-line break-words" x-text="message.text"></p>
                    <template x-if="index === messages.length - 1 && draft && !editingVisit && weekdayChoices.length">
                        <div class="mt-2 flex flex-wrap gap-2">
                            <template x-for="choice in weekdayChoices" :key="choice.date">
                                <x-filament::button type="button" color="gray" outlined x-bind:disabled="busy || !!input.trim()" x-on:click="send(choice.label, false, true, {revision: choice.date})"><span x-text="choice.label"></span></x-filament::button>
                            </template>
                        </div>
                    </template>
                </div>
            </template>
        </div>
        <form x-show="!draft || draft.visit_stop" x-on:submit.prevent="send(input, reportMode)" class="space-y-2">
            <div x-show="outcomePrompt" class="max-h-48 overflow-y-auto flex flex-wrap gap-2">
                <template x-for="option in outcomePrompt?.options ?? []" :key="option.id">
                    <x-filament::button color="gray" outlined x-bind:disabled="busy" x-on:click="send(option.label, false, true, {outcome_id: option.id})"><span x-text="option.label"></span></x-filament::button>
                </template>
                <x-filament::button color="gray" x-show="outcomePrompt && !outcomePrompt.required" x-bind:disabled="busy" x-on:click="send('Skip outcome', false, true, {skip_outcome: true})">Skip outcome</x-filament::button>
            </div>
            <div x-show="choices.length" class="max-h-48 overflow-y-auto flex flex-wrap gap-2">
                <template x-for="choice in choices" :key="choice.key">
                    <button type="button" class="text-sm underline" x-bind:disabled="busy" x-on:click="choose(choice)" x-text="choice.label"></button>
                </template>
            </div>
            <label for="field-chat-input" x-text="draft?.visit_stop && !editingVisit ? 'Add or correct visit details' : outcomePrompt ? 'Describe the outcome' : stop ? 'Visit details for ' + stop.label : visitMode ? 'Hospital name' : reportMode ? 'Describe your work for today’s daily report' : 'Ask for today’s plan or describe your work'"></label>
            <x-filament::input.wrapper>
                <x-filament::input id="field-chat-input" x-ref="input" x-model="input" maxlength="2000" x-bind:disabled="busy" placeholder="Type or use your keyboard mic" />
            </x-filament::input.wrapper>
            <div class="flex flex-wrap gap-2">
                <x-filament::button type="submit" x-bind:disabled="busy || !input.trim()">Send</x-filament::button>
                <x-filament::button color="gray" x-show="!visitMode && !input.trim()" x-bind:disabled="busy" x-on:click="send('Show my plan for today', false)">Today’s plan</x-filament::button>
                @if (\App\Services\Field\FieldChatVisitService::canLog(auth()->user()))
                    <x-filament::button color="gray" x-show="!visitMode && !input.trim()" x-bind:disabled="busy" x-on:click="send('Log a visit', false, true)">Log a visit</x-filament::button>
                @endif
                <x-filament::button color="gray" x-show="visitMode && (!draft || editingVisit)" x-bind:disabled="busy" x-on:click="draft = null; resetVisit(); error = ''">Cancel visit</x-filament::button>
                @if (auth()->user()->can(['ViewAny:SalesDcr', 'View:SalesDcr', 'Update:SalesDcr']))
                    <x-filament::button color="gray" x-show="!visitMode && !reportMode" x-bind:disabled="busy" x-on:click="reportMode = true; $refs.input.focus()">Write a report</x-filament::button>
                @endif
            </div>
        </form>
        <div x-show="draft && !editingVisit" x-cloak class="flex flex-wrap gap-2">
            <x-filament::button x-bind:disabled="busy || !!input.trim()" x-on:click="save()"><span x-show="draft?.visit_stop">Save visit details</span><span x-show="!draft?.visit_stop">Save to daily report</span></x-filament::button>
            <x-filament::button color="gray" x-bind:disabled="busy" x-on:click="edit()">Edit note</x-filament::button>
            <x-filament::button color="gray" x-show="draft?.visit_stop" x-bind:disabled="busy" x-on:click="send('Choose outcome', false, true, {ask_outcome: true})">Choose outcome</x-filament::button>
            <x-filament::button color="gray" x-bind:disabled="busy" x-on:click="draft = null; resetVisit(); error = ''; add('Field chat', 'Draft discarded.')">Discard</x-filament::button>
        </div>
        <p role="status" x-show="busy" x-cloak>Working…</p>
        <p role="alert" x-show="error" x-text="error"></p>
    </div>
</x-filament::modal>
</div>
