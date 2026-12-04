<?php

namespace App\Services\Field;

use App\Models\IntegrationSetting;
use App\Models\Tenant;
use App\Models\VisitOutcome;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class FieldChatOutcomeSettings
{
    private const DEFAULTS = ['require_outcome' => true, 'outcome_ids' => [], 'capture_follow_up' => true];

    private function key(): string
    {
        return 'field_chat:'.(Tenant::current()?->getKey() ?? 'standalone');
    }

    public function settings(): array
    {
        $stored = IntegrationSetting::query()->where('provider', $this->key())->first();

        return array_replace(self::DEFAULTS, $stored?->credentials ?? []);
    }

    public function store(array $settings): void
    {
        IntegrationSetting::query()->updateOrCreate(['provider' => $this->key()], [
            'is_enabled' => true,
            'credentials' => [
                'require_outcome' => (bool) $settings['require_outcome'],
                'outcome_ids' => array_values(array_map('intval', $settings['outcome_ids'] ?? [])),
                'capture_follow_up' => (bool) $settings['capture_follow_up'],
            ],
        ]);
    }

    public function options(array $settings): Collection
    {
        return VisitOutcome::query()
            ->when($settings['outcome_ids'] !== [], fn ($query) => $query->whereKey($settings['outcome_ids']))
            ->orderBy('label')->orderBy('id')->get(['id', 'label', 'code']);
    }

    public function match(string $text, Collection $options): ?VisitOutcome
    {
        $normalize = static fn (string $value): string => (string) Str::of($value)->lower()
            ->replaceMatches('/[^\pL\pN]+/u', ' ')->squish();
        $text = $normalize($text);
        $text = preg_replace('/\bfol{1,2}ow\s*up\b/u', 'follow up', $text);
        $exact = $options->filter(fn (VisitOutcome $option): bool => $normalize($option->label) === $text);
        if ($exact->count() === 1) {
            return $exact->first();
        }

        $phrases = [
            'ORDER_TAKEN' => ['placed an order', 'took an order', 'they ordered', 'received an order', 'booked an order'],
            'FOLLOW_UP_REQUIRED' => ['come back', 'come again', 'call back', 'follow up', 'call again', 'follow up required', 'next visit', 'revisit', 'meet again', 'see again', 'check back', 'circle back', 'catch up', 'touch base'],
            'NO_REQUIREMENT' => ['nothing needed', 'no requirement', 'do not need anything', 'did not need anything', 'no current need', 'no order needed'],
            'NOT_AVAILABLE' => ['was unavailable', 'was away', 'was absent', 'was not available', 'wasn t available', 'could not meet', 'couldn t meet', 'was out'],
            'VISIT_CANCELLED' => ['cancelled the visit', 'canceled the visit', 'visit was cancelled', 'visit was canceled', 'postponed the visit'],
            'PAYMENT_COLLECTED' => ['collected payment', 'collected the payment', 'they paid', 'received payment'],
            'DEMO_GIVEN' => ['gave a demo', 'demonstrated the product', 'completed product detailing', 'explained the product'],
        ];
        $matches = $options->filter(function (VisitOutcome $option) use ($text, $phrases, $normalize): bool {
            foreach ([$normalize($option->label), ...($phrases[$option->code] ?? [])] as $phrase) {
                if ($phrase !== '' && str_contains(' '.$text.' ', ' '.$phrase.' ')) {
                    return true;
                }
            }

            return false;
        });
        if ($matches->count() !== 1) {
            return null;
        }
        $match = $matches->first();
        $matchedPhrases = [$normalize($match->label), ...($phrases[$match->code] ?? [])];
        $context = str_replace(array_map(fn (string $phrase): string => ' '.$phrase.' ', $matchedPhrases), ' ', ' '.$text.' ');
        if (preg_match('/\b(?:no|not|never|didn t|didnt|don t|dont|wasn t|wasnt|haven t|havent|couldn t|couldnt|won t|wont|can t|cant|might|maybe|if)\b/u', $context)) {
            return null;
        }

        return $match;
    }
}
