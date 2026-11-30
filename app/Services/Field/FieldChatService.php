<?php

namespace App\Services\Field;

use App\Models\User;
use Illuminate\Support\Str;

class FieldChatService
{
    public function reply(User $user, string $message, bool $reportMode): array
    {
        $message = trim($message);
        if (! $reportMode) {
            $isQuestion = preg_match('/^(?:what|who|where|when|how|which|can|could|do|is|are|show|give|list|tell|please)\b/iu', $message) || str_ends_with($message, '?');
            $planTopic = '/\b(plans?|schedule|calendar|agenda|itinerary|route|tour|visits?|calls?|visiting|seeing)\b/iu';
            $shortPlanRequest = preg_match('/^(?:(?:my|today[’\']?s?|the|day)\s+)*(?:plans?|schedule|calendar|agenda|route|tour|visits?|calls?)(?:\s+for\s+today)?[.!]?$/iu', $message);
            if ($shortPlanRequest || ($isQuestion && preg_match($planTopic, $message)) || preg_match('/^what(?:[’\']s| is| do I have) on (?:for )?today\b/iu', $message)) {
                if (preg_match('/\b(tomorrow|yesterday|(?:next|last)\s+(?:week|month|day))\b/iu', $message)) {
                    return ['message' => 'I can show the plan for today. Ask “Who am I visiting today?”'];
                }

                return ['message' => $this->todayPlan($user)];
            }

            if ($isQuestion || preg_match('/^(?:hi|hello|help|report|day report|work note)[.!]?$/iu', $message)) {
                return ['message' => 'Ask for today’s plan, or describe your work in a sentence to draft a daily report entry.'];
            }
        }

        abort_unless($user->can(['ViewAny:SalesDcr', 'View:SalesDcr', 'Update:SalesDcr']), 403, 'You need permission to update daily reports.');
        $category = match (true) {
            (bool) preg_match('/\b(training|trained|workshop)\b/iu', $message) => 'training',
            (bool) preg_match('/\b(travel(?:led|ed|ling|ing)?|drove|commuted)\b/iu', $message) => 'travel',
            (bool) preg_match('/\b(meeting|met|conference)\b/iu', $message) => 'meeting',
            (bool) preg_match('/\b(admin(?:istration)?|paperwork)\b/iu', $message) => 'administration',
            default => 'fieldwork',
        };
        $captured = now();

        return [
            'message' => 'Review this '.$category.' entry for your daily report on '.$captured->toDateString().'.',
            'draft' => [
                'event_id' => (string) Str::uuid(),
                'date' => $captured->toDateString(),
                'captured_at' => $captured->toIso8601String(),
                'remarks' => $message,
                'category' => $category,
            ],
        ];
    }

    private function todayPlan(User $user): string
    {
        $date = today()->toDateString();
        $capabilities = app(FieldPlanningService::class)->capabilities();
        $lines = [];
        if ($capabilities['supports_flexible_plans']) {
            $week = app(FieldFlexiblePlanningService::class)->week($user, $date);
            foreach ($week['entries'] as $entry) {
                if ($entry['date'] === $date && $entry['status'] === 'active') {
                    $lines[] = implode(' · ', array_filter([$entry['account']['name'] ?? 'Account', $entry['patch']['name'] ?? null, $entry['notes']]));
                }
            }
        } elseif ($capabilities['supports_mtp']) {
            foreach (app(FieldTourService::class)->forDate($user, $date) as $detail) {
                $lines[] = implode(' · ', array_filter([$detail->territory?->name, $detail->remarks])) ?: 'Planned tour';
                foreach ($detail->patches as $patch) {
                    $accounts = $patch->companies->pluck('name')->implode(', ');
                    $lines[] = $patch->name.($accounts === '' ? '' : ' — '.$accounts);
                }
            }
        }

        return $lines === [] ? 'You have no planned stops for '.$date.'.' : "Your plan for {$date}\n".implode("\n", $lines);
    }
}
