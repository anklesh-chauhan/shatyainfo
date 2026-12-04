<?php

namespace App\Services\Field;

use App\Models\AccountMaster;
use App\Models\SalesDcr;
use App\Models\User;
use App\Models\Visit;
use App\Services\DateFormatService;
use App\Services\SalespersonAi\VisitVoiceNoteService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class FieldChatVisitService
{
    private const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const DATE_WORD = '(?:day\s+after\s+(?:to+m+[oa]+r+o+w+|tmrw|tmr|2morrow|2mrw)|n(?:e)?xt\s+(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|week|month)|to+m+[oa]+r+o+w+|tmrw|tmr|2morrow|2mrw|monday|tuesday|wednesday|thursday|friday|saturday|sunday|today)';

    private const FOLLOW_UP_CUES = 'f+o+l+[ou]*w*[-\s]*u+p+s?|f[\s\/\-]*u+p+s?|\bfu\b|come\s+(?:back|again)(?:\s+again)?|com+in?g\s+back|return\s+visit|returning(?:\s+visit)?|re[\s-]?visits?|n(?:e)?xt\s+(?:visit|call|meeting|appointment|time)|call(?:ing)?(?:[\s-]*backs?|\s+again)|(?:ring|phone)\s+(?:back|again)|meet(?:ing)?\s+again|meet[\s-]*up|see(?:\s+(?:you|him|her|them|doctor))?\s+again|check\s+back|circle\s+back|touch\s+base|get\s+back\s+to|catch[\s-]*up|(?:drop|stop|swing|pop)\s+(?:by|in)|re[\s-]?schedule|re[\s-]?connect|connect\s+again|reach\s+back|reach\s+out\s+again|ping\s+(?:back|again)|visit\s+again|another\s+(?:visit|meeting|appointment|call)|repeat\s+visit|back\s+again|dobara|dubara|phir\s+se|fir\s+se|wapas\s+(?:aana|aaunga|milna|milenge|milunga)';

    private const SCHEDULING_CUES = self::FOLLOW_UP_CUES.'|return(?:ing)?';

    private const SCHEDULING_PHRASE = '/\b(?:'.self::SCHEDULING_CUES.')\b/iu';

    private const VISIT_REQUEST = '/\b(?:
        (?:asked\s+for|request(?:ed|s|ing)?|schedul(?:e|ed|es|ing)|book(?:ed|ing|s)?|arrang(?:e|ed|es|ing)|fix(?:ed|es|ing)?|set(?:\s+up)?|plan(?:ned|s|ning)?|promis(?:e|ed|es|ing)|expect(?:s|ed|ing)?|wants?|needs?|looking\s+for)\s+(?:(?:a|an|another|the|return|repeat|next|second|fresh|new|follow[\s-]*up)\s+)*(?:visits?|appointments?|meetings?|calls?(?!\s*(?:back|again)))
        |(?:asked|wants?|needs?|requested|told|advised|said|expects?)\s+(?:(?:me|us|him|her|them)\s+)?to\s+(?:re[\s-]?visit|visit|meet|call\s+back|come\s+(?:back|again)|(?:see|call)\s+again|drop\s+by|stop\s+by)(?:\s+again)?
        |(?:will|i(?:\'|\x{2019})?ll|we(?:\'|\x{2019})?ll|please|pls|plz|kindly|need\s+to|needs\s+to|have\s+to|has\s+to|agreed\s+to|should|shall|plan(?:ning)?\s+to|going\s+to|gonna|want(?:s)?\s+to|would\s+like\s+to|let(?:\'|\x{2019})?s)\s+(?:re[\s-]?visit|visit|meet|come\s+(?:back|again)|(?:see|call)\s+again)(?:\s+again)?
        |(?:visit|meet|see|call|come)(?=\s+(?:you\s+|him\s+|her\s+|them\s+|(?:the\s+)?doctor\s+)?(?:(?:on|at|around)\s+)?(?:same\s+time\s+)?'.self::DATE_WORD.'\b)
        |again(?=\s+(?:on\s+|around\s+)?'.self::DATE_WORD.'\b)
        |'.self::FOLLOW_UP_CUES.'
    )\b/ixu';

    public static function canLog(User $user): bool
    {
        return $user->canAccessBusinessPage('View:TodaysTour')
            && $user->can(['ViewAny:Visit', 'View:Visit', 'Update:Visit']);
    }

    public function reply(User $user, string $message, ?string $selectedKey, bool $explicitVisit, array $answer = []): ?array
    {
        abort_unless(self::canLog($user), 403);
        $stops = $this->stops($user);
        if ($selectedKey !== null) {
            $stop = $stops->firstWhere('key', $selectedKey);
            abort_unless($stop, 422, 'This stop has changed. Choose it again from today’s plan.');

            return $this->preview($stop, $message, $answer);
        }

        $query = preg_replace('/^(?:(?:i\s+)?(?:met(?:\s+with)?|visited)|log\s+(?:a\s+)?visit(?:\s+(?:at|to))?)\b\s*/iu', '', $message);
        $matcher = app(FieldChatCustomerMatcher::class);
        $search = $matcher->normalize($query);
        $isHospitalNumber = ctype_digit($search);
        $matches = $stops->filter(function (array $stop) use ($matcher, $search, $isHospitalNumber): bool {
            $name = $matcher->normalize($stop['name']);
            if ($isHospitalNumber) {
                return in_array($search, explode(' ', $name), true);
            }

            return $name !== '' && str_contains(' '.$search.' ', ' '.$name.' ');
        });
        if ($matches->isEmpty() && $search !== '' && ! $isHospitalNumber) {
            $partialName = '/'.preg_quote($search, '/').(ctype_digit(substr($search, -1)) ? '(?!\d)' : '').'/u';
            $matches = $stops->filter(fn (array $stop): bool => preg_match($partialName, $matcher->normalize($stop['name'])) === 1);
        }
        $select = $matches->count() === 1;
        $suggested = false;
        if ($matches->isEmpty() && $search !== '' && ! $isHospitalNumber) {
            $suggestions = $matcher->suggest($stops, $search);
            $matches = $suggestions['choices'];
            $select = $suggestions['select'];
            $suggested = $matches->isNotEmpty();
        }
        if (! $explicitVisit && ! $isHospitalNumber && $matches->isEmpty() && ! preg_match('/\b(visit(?:ed)?|hospital|clinic|doctor|clients?|customers?|route)\b/iu', $message)) {
            return null;
        }
        if ($select) {
            $stop = $matches->first();
            $selection = ['selected_stop' => Arr::only($stop, ['key', 'label'])];
            $name = $matcher->normalize($stop['name']);
            if (str_starts_with($search, $name.' ')) {
                return $selection + $this->preview($stop, $message);
            }

            return $selection + ['message' => 'What did you discuss at '.$stop['label'].'?'];
        }

        $choices = $matches->isEmpty() ? $stops : $matches;

        return [
            'message' => match (true) {
                $stops->isEmpty() => 'There are no available hospitals or visits on your plan today.',
                $suggested => 'Did you mean one of these customers? Choose a stop or type more of the name.',
                $matches->count() > 1 => 'Several stops match. Choose the hospital and route.',
                $isHospitalNumber => 'No hospital matches '.trim($query).' on today’s plan. Choose a stop or check the number.',
                $search !== '' => 'Choose a hospital from today’s stops, or try its name again.',
                default => 'Choose a hospital or say its name using your keyboard mic.',
            },
            'visit_choices' => $choices->map(fn (array $stop): array => Arr::only($stop, ['key', 'label']))->values()->all(),
        ];
    }

    private function preview(array $stop, string $message, array $answer = []): array
    {
        $preferences = app(FieldChatOutcomeSettings::class);
        $settings = $preferences->settings();
        $options = $preferences->options($settings);
        $context = $answer['visit_context'] ?? [];
        $previous = $options->find($context['visit_outcome_id'] ?? null);
        $noteDays = [];
        $note = $this->normalizeVisitRequests($message, $noteDays);
        $answerText = $answer['revision'] ?? $answer['outcome_answer'] ?? null;
        $replyDays = [];
        $reply = $answerText === null ? $note : $this->normalizeVisitRequests($answerText, $replyDays);
        $outcome = $preferences->match($reply, $options);
        $mentionsSchedule = preg_match(self::SCHEDULING_PHRASE, $reply) === 1;
        if ($mentionsSchedule && ! $outcome) {
            $outcome = $preferences->match($reply, $options->where('code', '!=', 'FOLLOW_UP_REQUIRED'));
        }
        if (isset($answer['outcome_id'])) {
            $outcome = $options->find($answer['outcome_id']);
        } elseif (! isset($answer['outcome_answer'])) {
            if ($previous && $outcome?->code === 'FOLLOW_UP_REQUIRED' && $mentionsSchedule && isset($answer['revision'])
                && ! preg_match('/\boutcome\b/i', $reply) && ! str_contains(strtolower($reply), 'required')) {
                $outcome = $previous;
            }
            $outcome ??= $previous;
        }
        $date = null;
        $chooseNextWeek = false;
        $dateReply = preg_match('/^(?:(?:please|actually|make it|make that|change it to|move it to|on|at|this|next|coming|again|fol{1,2}ow[ -]?ups?|fu|call\s?back|callback|come back|come again|re-?visit|next visit|meet again|see again|check back|catch up|return)[,\s]+)*(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|(?:day\s+after\s+)?(?:to+m+[oa]+r+o+w+|tmrw|tmr|2morrow|2mrw)|today|n(?:e)?xt\s+weeks?|in\s+(?:a\s+)?(?:couple(?:\s+of)?|few|\d+)\s+days?|\d{4}-\d{2}-\d{2})[.! ]*$/iu', $reply);
        $clarifyDate = false;
        if ($settings['capture_follow_up']) {
            $date = $context['next_follow_up_date'] ?? (preg_match(self::SCHEDULING_PHRASE, $note) ? $this->followUpDate($note, $chooseNextWeek) : null);
            if (empty($answer['ask_outcome']) && ($mentionsSchedule || ($dateReply && ($previous || $date || isset($answer['revision']))))) {
                $dateText = $chooseNextWeek && $dateReply && preg_match('/\b(?:'.implode('|', self::WEEKDAYS).')\b/iu', $reply)
                    ? $reply.' next week' : $reply;
                $requestWeek = false;
                $newDate = $this->followUpDate($dateText, $requestWeek);
                $clarifyDate = ! $newDate && isset($answer['revision']);
                $date = $requestWeek ? null : ($newDate ?? $date);
                $chooseNextWeek = $requestWeek || ($chooseNextWeek && ! $date);
            }
        }
        if (isset($answer['revision']) && ! ($dateReply && $settings['capture_follow_up'])) {
            $message .= "\n".$answer['revision'];
            abort_if(mb_strlen($message) > 2000, 422, 'Use Edit note to keep the visit note within 2,000 characters.');
        }
        $skip = ($answer['skip_outcome'] ?? false) && ! $settings['require_outcome'];
        if (! $skip && (($answer['ask_outcome'] ?? false) || (! $outcome && ($settings['require_outcome'] || isset($answer['outcome_answer']))))) {
            return [
                'message' => $options->isEmpty() ? 'No visit outcomes are available. Ask an administrator to configure the Field chat outcome choices.'
                    : 'What was the outcome at '.$stop['label'].'? Choose an option or describe what happened.',
                'outcome_prompt' => [
                    'remarks' => $message, 'required' => $settings['require_outcome'],
                    'visit_context' => array_filter(['next_follow_up_date' => $date, 'visit_outcome_id' => $previous?->id]),
                    'options' => $options->map->only(['id', 'label'])->values()->all(),
                ],
            ];
        }
        $fields = [];
        $lines = ['Review your visit to '.$stop['label'], $message];
        if ($outcome && ! $skip) {
            $fields['visit_outcome_id'] = $outcome->id;
            $lines[] = 'Outcome: '.$outcome->label;
        }
        if ($date) {
            $fields['next_follow_up_date'] = $date;
            $lines[] = 'Follow-up: '.CarbonImmutable::parse($date)->format(app(DateFormatService::class)->dateFormat());
        }
        $weekdayChoices = [];
        if ($settings['capture_follow_up']) {
            if ($replyDays && ($mentionsSchedule || isset($answer['revision']) || $outcome?->code === 'FOLLOW_UP_REQUIRED')) {
                $weekdayChoices = $this->weekdayChoices($reply, $replyDays);
            } elseif (! $date && $noteDays && ($outcome?->code === 'FOLLOW_UP_REQUIRED' || preg_match(self::SCHEDULING_PHRASE, $note))) {
                $weekdayChoices = $this->weekdayChoices($note, $noteDays);
            }
        }
        if ($chooseNextWeek && ! $weekdayChoices) {
            $monday = CarbonImmutable::today()->next('Monday');
            $format = app(DateFormatService::class)->dateFormat();
            for ($offset = 0; $offset < 7; $offset++) {
                $day = $monday->addDays($offset);
                $weekdayChoices[] = ['date' => $day->toDateString(), 'label' => $day->format('l · '.$format)];
            }
            $lines[] = 'Which day next week should you follow up? Tap a date.';
        } elseif ($weekdayChoices) {
            $lines[] = 'Which day did you mean? Tap the follow-up date.';
        } elseif ($clarifyDate || (! $date && $settings['capture_follow_up'] && $outcome?->code === 'FOLLOW_UP_REQUIRED' && ! $skip)) {
            if ($date) {
                $lines[] = 'To change the follow-up date, say a day like “next Monday”.';
            } else {
                $lines[] = 'When should you follow up? Say a day like “next Monday”, or save without a date.';
            }
        }

        return ['message' => implode("\n", $lines), 'weekday_choices' => $weekdayChoices, 'draft' => [
            'event_id' => (string) Str::uuid(), 'date' => today()->toDateString(),
            'visit_stop' => $stop['key'], 'remarks' => $message, ...$fields,
        ]];
    }

    private function weekdayChoices(string $text, array $ambiguousDays): array
    {
        $choices = [];
        foreach ($ambiguousDays as $word => $days) {
            foreach ($days as $day) {
                $candidate = preg_replace('/\b'.preg_quote($word, '/').'\b/iu', $day, $text);
                $date = $this->followUpDate($candidate);
                if ($date) {
                    $parsed = CarbonImmutable::parse($date);
                    if ($parsed->englishDayOfWeek === ucfirst($day)) {
                        $choices[$date] = ['date' => $date, 'label' => $parsed->format('l · '.app(DateFormatService::class)->dateFormat())];
                    }
                }
            }
        }

        return count($choices) > 1 ? array_values($choices) : [];
    }

    private function normalizeVisitRequests(string $text, array &$ambiguousDays): string
    {
        $text = preg_replace('/\bfol{1,2}o?uwp\b/iu', 'follow up', $text);
        $text = preg_replace_callback('/\b[a-z]{2,7}(?:day|dya|ady|dy|da|dayy)\b/i', static function (array $match) use (&$ambiguousDays): string {
            $word = strtolower($match[0]);
            if (in_array($word, self::WEEKDAYS, true) || in_array($word, ['today', 'someday', 'midday', 'holiday', 'weekday', 'everyday'], true)) {
                return $match[0];
            }

            $distances = [];
            foreach (self::WEEKDAYS as $day) {
                $distances[$day] = levenshtein($word, $day);
            }
            $distance = min($distances);
            $closest = array_keys($distances, $distance, true);
            if (count($closest) > 1 && $distance <= 2) {
                $ambiguousDays[$word] = $closest;
            }
            if (count($closest) === 1 && ($distance === 1 || ($distance === 2 && strlen($word) >= 6
                && substr($word, 0, 2) === substr($closest[0], 0, 2)))) {
                return $closest[0];
            }

            return $match[0];
        }, $text);

        $visitRequest = self::VISIT_REQUEST;
        if ($ambiguousDays) {
            $dateWords = '(?:'.self::DATE_WORD.'|(?:n(?:e)?xt\s+)?(?:'.implode('|', array_keys($ambiguousDays)).'))';
            $visitRequest = str_replace(self::DATE_WORD, $dateWords, $visitRequest);
        }

        return preg_replace_callback('/[^.!?;\n]+/u', static function (array $match) use ($visitRequest): string {
            $clause = $match[0];
            if (preg_match('/\b(?:last|yesterday|ago|previously|never|not|no|maybe|might|if|cancelled|canceled|declined|didn[’\x27]?t|don[’\x27]?t|can[’\x27]?t|won[’\x27]?t|cannot)\b/iu', $clause)) {
                return $clause;
            }

            return preg_replace($visitRequest, 'follow up', $clause);
        }, $text);
    }

    private function followUpDate(string $text, bool &$chooseNextWeek = false): ?string
    {
        if (preg_match('/\b(?:maybe|might|never|not|no|didn[’\x27]?t|don[’\x27]?t|can[’\x27]?t|cannot)\b[^.!?]*(?:\b(?:'.self::SCHEDULING_CUES.')\b)/iu', $text)) {
            return null;
        }
        if (preg_match(self::SCHEDULING_PHRASE, $text, $cue, PREG_OFFSET_CAPTURE)) {
            $afterCue = substr($text, $cue[0][1] + strlen($cue[0][0]));
            $clause = preg_split('/[.!?;\n]/u', $afterCue, 2)[0];
            $beforeCue = preg_split('/[.!?;\n]/u', substr($text, 0, $cue[0][1]));
            $text = trim($clause, " \t\r,") === '' ? end($beforeCue) : $clause;
        }
        if (preg_match('/\b(?:or|maybe|not|unsure)\b/iu', $text)) {
            return null;
        }
        if (preg_match('/\b(?:last|yesterday|ago|previously|earlier)\b/iu', $text)) {
            return null;
        }
        if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/', $text, $iso)) {
            return checkdate((int) $iso[2], (int) $iso[3], (int) $iso[1]) && $iso[0] >= today()->toDateString() ? $iso[0] : null;
        }
        if (preg_match('/\b(monday|tuesday|wednesday|thursday|friday|saturday|sunday)\s+after\s+next\b/iu', $text, $day)) {
            return today()->next($day[1])->addWeek()->toDateString();
        }
        if (preg_match('/\bday\s+after\s+(?:to+m+[oa]+r+o+w+|tmrw|tmr|2morrow|2mrw)\b/iu', $text)) {
            return today()->addDays(2)->toDateString();
        }
        if (preg_match('/\b(?:to+m+[oa]+r+o+w+|tmrw|tmr|2morrow|2mrw)\b/iu', $text)) {
            return today()->addDay()->toDateString();
        }
        if (preg_match('/\b(?:today|end\s+of\s+(?:the\s+)?day)\b/iu', $text)) {
            return today()->toDateString();
        }
        if (preg_match('/\bend\s+of\s+(?:the\s+)?week\b/iu', $text)) {
            return (today()->isFriday() ? today() : today()->next('Friday'))->toDateString();
        }
        if (preg_match('/\bin\s+(?:a\s+)?couple(?:\s+of)?\s+days?\b/iu', $text)) {
            return today()->addDays(2)->toDateString();
        }
        if (preg_match('/\bin\s+(?:a\s+)?few\s+days?\b/iu', $text)) {
            return today()->addDays(3)->toDateString();
        }
        if (preg_match('/\b(?:n(?:e)?xt|coming)\s+weeks?\b/iu', $text)) {
            if (preg_match('/\b('.implode('|', self::WEEKDAYS).')\b/iu', $text, $weekday)) {
                $offset = array_search(strtolower($weekday[1]), self::WEEKDAYS, true);

                return today()->next('Monday')->addDays($offset)->toDateString();
            }
            $chooseNextWeek = true;

            return null;
        }
        if (preg_match('/\b(monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b/iu', $text, $day)) {
            return today()->next($day[1])->toDateString();
        }

        return app(VisitVoiceNoteService::class)->parseFollowUpDate($text)?->toDateString();
    }

    private function stops(User $user): Collection
    {
        $date = today()->toDateString();
        $caps = app(FieldPlanningService::class)->capabilities();
        $stops = collect();
        if ($caps['supports_mtp']) {
            foreach (app(FieldTourService::class)->forDate($user, $date) as $detail) {
                foreach ($detail->patches as $patch) {
                    foreach ($patch->companies as $account) {
                        $stops->push(['key' => "tour-{$detail->id}-{$patch->id}-{$account->id}", 'name' => $account->name, 'label' => $account->name.' · '.$patch->name,
                            'detail_id' => $detail->id, 'patch_id' => $patch->id, 'account_id' => $account->id]);
                    }
                }
            }
        } elseif ($caps['supports_flexible_plans']) {
            foreach (app(FieldFlexiblePlanningService::class)->week($user, $date)['entries'] as $entry) {
                if ($entry['date'] === $date && $entry['status'] === 'active' && $entry['account']) {
                    $stops->push(['key' => 'flex-'.$entry['id'].'-'.$entry['version'], 'name' => $entry['account']['name'],
                        'label' => implode(' · ', array_filter([$entry['account']['name'], $entry['patch']['name'] ?? null])),
                        'flex_id' => $entry['id'], 'version' => $entry['version'], 'account_id' => $entry['account']['id']]);
                }
            }
        }

        $direct = Visit::query()->where('employee_id', $user->id)->whereDate('visit_date', $date)
            ->whereNull('sales_tour_plan_detail_id')->whereNull('flexible_plan_entry_id')
            ->whereIn('visit_status', ['draft', 'started'])->with('visitables.visitable')->get();
        foreach ($direct as $visit) {
            $account = $visit->visitables->firstWhere('visitable_type', AccountMaster::class)?->visitable;
            if ($account) {
                $stops->push(['key' => 'visit-'.$visit->id, 'visit_id' => $visit->id, 'name' => $account->name,
                    'label' => $account->name.' · Visit '.$visit->document_number]);
            }
        }

        return $stops;
    }

    public function save(User $user, array $data): array
    {
        abort_unless(self::canLog($user), 403);

        return $user->getConnection()->transaction(function () use ($user, $data): array {
            $user->newQuery()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($data['date'] === today()->toDateString(), 422, 'Start a new visit note for today.');
            $stop = $this->stops($user)->firstWhere('key', $data['visit_stop']);
            abort_unless($stop, 422, 'Choose a current stop on your own plan.');
            $visit = $this->openStop($user, $stop, $data);
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            abort_unless($visit->visit_date->toDateString() === $data['date'] && (int) $visit->employee_id === (int) $user->id, 422);
            abort_unless(in_array($visit->visit_status, ['draft', 'started'], true), 422, 'This visit is already closed.');
            $dcr = SalesDcr::query()->where('user_id', $user->id)->whereDate('dcr_date', $data['date'])->lockForUpdate()->findOrFail($visit->sales_dcr_id);
            app(FieldDcrService::class)->assertEditable($dcr);
            app(FieldVisitService::class)->assertPlanning($visit);
            $preferences = app(FieldChatOutcomeSettings::class);
            $settings = $preferences->settings();
            abort_if($settings['require_outcome'] && empty($data['visit_outcome_id']), 422, 'Choose an outcome for this visit.');
            abort_if(isset($data['visit_outcome_id']) && ! $preferences->options($settings)->find($data['visit_outcome_id']), 422, 'Choose a current Field chat outcome.');
            abort_if(isset($data['next_follow_up_date']) && ! $settings['capture_follow_up'], 422, 'Follow-up date capture is disabled in Field chat preferences. Edit the note to refresh the preview.');
            $remarks = filled($visit->remarks) ? $visit->remarks."\n".$data['remarks'] : $data['remarks'];
            abort_if(mb_strlen($remarks) > 2000, 422, 'Shorten the note so the combined visit remarks fit within 2,000 characters.');
            $visit->forceFill(['remarks' => $remarks, 'updated_by' => $user->id, ...Arr::only($data, ['visit_outcome_id'])])->save();
            if (isset($data['next_follow_up_date']) && substr((string) $visit->followUps()->latest('id')->value('next_follow_up_date'), 0, 10) !== $data['next_follow_up_date']) {
                $visit->followUps()->create(['user_id' => $user->id, 'follow_up_date' => now(), 'next_follow_up_date' => $data['next_follow_up_date'], 'interaction' => $data['remarks']]);
            }

            return ['visit_id' => $visit->id, 'dcr_id' => $dcr->id, 'status' => $visit->visit_status,
                'message' => 'Saved '.$stop['name'].' to today’s DCR. Visit status: '.$visit->visit_status.'.'];
        });
    }

    private function openStop(User $user, array $stop, array $data): Visit
    {
        $visits = app(FieldVisitService::class);
        if (isset($stop['visit_id'])) {
            return $visits->findOwned($user, $stop['visit_id']);
        }
        if (isset($stop['detail_id'])) {
            return $visits->openPlanned($user, $stop['detail_id'], $stop['patch_id'], $stop['account_id'], authorizeCreation: true);
        }
        $existing = Visit::query()->where('employee_id', $user->id)->where('flexible_plan_entry_id', $stop['flex_id'])->first();
        if ($existing) {
            return $existing;
        }

        return $visits->openDirect($user, ['client_call_id' => $data['event_id'], 'company_id' => $stop['account_id'],
            'date' => $data['date'], 'flexible_plan_entry_id' => $stop['flex_id'], 'flexible_plan_version' => $stop['version']]);
    }
}
