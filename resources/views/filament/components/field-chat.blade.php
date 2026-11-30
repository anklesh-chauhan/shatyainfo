<x-filament::section collapsible collapsed icon="heroicon-o-chat-bubble-left-right">
    <x-slot name="heading">Field chat</x-slot>
    <div class="space-y-3" x-data="{
        messages: [], input: '', draft: null, busy: false, error: '', reportMode: false,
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
        async send(text, reportMode) {
            if (this.busy || this.draft || !text.trim()) return;
            this.busy = true;
            this.error = '';
            try {
                const { data } = await this.post(@js(route('field-chat.messages')), { message: text.trim(), report_mode: reportMode });
                this.add('You', text.trim());
                this.add('Field chat', data.message);
                this.draft = data.draft || null;
                this.reportMode = false;
                this.input = '';
            } catch (e) { this.error = e.message; } finally { this.busy = false; }
        },
        async save() {
            if (this.busy || !this.draft) return;
            this.busy = true;
            this.error = '';
            try {
                await this.post(@js(route('field-chat.reports')), this.draft, this.draft.event_id);
                this.add('Field chat', 'Saved to your daily report for ' + this.draft.date + '.');
                this.draft = null;
            } catch (e) { this.error = e.message; } finally { this.busy = false; }
        },
        edit() {
            this.input = this.draft.remarks;
            this.draft = null;
            this.reportMode = true;
            this.error = '';
            this.$nextTick(() => this.$refs.input.focus());
        }
    }">
        <div x-ref="history" role="log" aria-label="Field chat messages" class="max-h-72 space-y-2 overflow-y-auto">
            <template x-for="(message, index) in messages" :key="index">
                <div>
                    <strong class="text-sm" x-text="message.speaker"></strong>
                    <p class="whitespace-pre-line break-words" x-text="message.text"></p>
                </div>
            </template>
        </div>
        <form x-show="!draft" x-on:submit.prevent="send(input, reportMode)" class="space-y-2">
            <label for="field-chat-input" x-text="reportMode ? 'Describe your work for today’s daily report' : 'Ask for today’s plan or describe your work'"></label>
            <x-filament::input.wrapper>
                <x-filament::input id="field-chat-input" x-ref="input" x-model="input" maxlength="2000" x-bind:disabled="busy" placeholder="Type or use your keyboard mic" />
            </x-filament::input.wrapper>
            <div class="flex flex-wrap gap-2">
                <x-filament::button type="submit" x-bind:disabled="busy || !input.trim()">Send</x-filament::button>
                <x-filament::button color="gray" x-show="!input.trim()" x-bind:disabled="busy" x-on:click="send('Show my plan for today', false)">Today’s plan</x-filament::button>
                @if (auth()->user()->can(['ViewAny:SalesDcr', 'View:SalesDcr', 'Update:SalesDcr']))
                    <x-filament::button color="gray" x-show="!reportMode" x-bind:disabled="busy" x-on:click="reportMode = true; $refs.input.focus()">Write a report</x-filament::button>
                @endif
            </div>
        </form>
        <div x-show="draft" x-cloak class="flex flex-wrap gap-2">
            <x-filament::button x-bind:disabled="busy" x-on:click="save()">Save to daily report</x-filament::button>
            <x-filament::button color="gray" x-bind:disabled="busy" x-on:click="edit()">Edit note</x-filament::button>
            <x-filament::button color="gray" x-bind:disabled="busy" x-on:click="draft = null; error = ''; add('Field chat', 'Draft discarded.')">Discard</x-filament::button>
        </div>
        <p role="status" x-show="busy" x-cloak>Working…</p>
        <p role="alert" x-show="error" x-text="error"></p>
    </div>
</x-filament::section>
