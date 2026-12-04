<?php

namespace App\Services\Field;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class FieldChatCustomerMatcher
{
    public function normalize(string $name): string
    {
        return Str::of($name)->lower()->replaceMatches('/[^\pL\pM\pN]+/u', ' ')
            ->replaceMatches('/\b0+(?=\d)/u', '')->squish()->toString();
    }

    /**
     * @return array{choices: Collection, select: bool}
     */
    public function suggest(Collection $stops, string $search): array
    {
        $words = explode(' ', $search);
        $ranked = collect();
        if (mb_strlen($search) >= 3 && mb_strlen($search) <= 120) {
            preg_match_all('/\d+/u', $search, $numbers);
            foreach ($stops as $stop) {
                $name = $this->normalize($stop['name']);
                preg_match_all('/\d+/u', $name, $customerNumbers);
                if ($numbers[0] !== [] && $numbers[0] !== $customerNumbers[0]) {
                    continue;
                }
                $score = $this->nameScore($words, explode(' ', $name));
                if ($score >= 0.65) {
                    $ranked->push(['stop' => $stop, 'score' => $score]);
                }
            }
        }
        $ranked = $ranked->sortByDesc('score')->values();
        $best = $ranked[0]['score'] ?? 0;
        $runnerUp = $ranked[1]['score'] ?? 0;

        return [
            'choices' => $ranked->take(5)->pluck('stop'),
            'select' => $best >= 0.80 && $best - $runnerUp >= 0.12,
        ];
    }

    private function nameScore(array $queryWords, array $nameWords): float
    {
        $count = count($queryWords);
        $best = 0.0;
        for ($start = 0; $start <= count($nameWords) - $count; $start++) {
            $sum = 0.0;
            foreach ($queryWords as $offset => $word) {
                $score = $this->wordScore($word, $nameWords[$start + $offset]);
                if ($score < 0.60) {
                    continue 2;
                }
                $sum += $score;
            }
            $best = max($best, $sum / $count);
        }

        return $best;
    }

    private function wordScore(string $word, string $candidate): float
    {
        if ($word === $candidate) {
            return 1.0;
        }
        if (ctype_digit($word) || ctype_digit($candidate) || mb_strlen($word) < 3) {
            return 0.0;
        }
        $left = Str::transliterate($word);
        $right = Str::transliterate($candidate);
        if ($left === '' || $right === '' || str_contains($left.$right, '?')) {
            return 0.0;
        }
        $distance = levenshtein($left, $right);
        if ($distance === 2 && count_chars($left, 1) === count_chars($right, 1)) {
            $distance = 1;
        }

        return 1 - $distance / max(strlen($left), strlen($right));
    }
}
