<?php

namespace App\Ai;

use App\Models\AiConversation;
use App\Models\AiUsageLog;
use App\Models\User;

/** Records the tokens and estimated cost of each OpenAI call and enforces the monthly limit. */
class AiUsageMeter
{
    public function record(array $response, ?User $user, ?AiConversation $conversation, string $purpose = 'chat'): AiUsageLog
    {
        $usage = $response['usage'] ?? [];
        $model = (string) ($response['model'] ?? config('ai.model'));
        $input = (int) ($usage['input_tokens'] ?? 0);
        $cached = (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0);
        $output = (int) ($usage['output_tokens'] ?? 0);

        return AiUsageLog::create([
            'user_id' => $user?->id,
            'ai_conversation_id' => $conversation?->id,
            'model' => mb_substr($model, 0, 60),
            'purpose' => $purpose,
            'input_tokens' => $input,
            'cached_tokens' => $cached,
            'output_tokens' => $output,
            'reasoning_tokens' => (int) ($usage['output_tokens_details']['reasoning_tokens'] ?? 0),
            'cost_usd' => $this->cost($model, $input, $cached, $output),
        ]);
    }

    /** A voice message turned into text. */
    public function recordTranscription(array $response, User $user, float $seconds): AiUsageLog
    {
        $model = (string) config('ai.transcribe_model');
        [$in, $out, $perMinute] = array_map('floatval', config("ai.transcribe_prices.{$model}") ?? [3.00, 5.00, 0.006]);
        $usage = $response['usage'] ?? [];
        $input = (int) ($usage['input_tokens'] ?? 0);
        $output = (int) ($usage['output_tokens'] ?? 0);

        $cost = ($usage['type'] ?? null) === 'tokens'
            ? ($input * $in + $output * $out) / 1_000_000
            : (float) ($usage['seconds'] ?? $seconds) / 60 * $perMinute;

        return AiUsageLog::create([
            'user_id' => $user->id,
            'model' => mb_substr($model, 0, 60),
            'purpose' => 'voice',
            'input_tokens' => $input,
            'output_tokens' => $output,
            'cost_usd' => round($cost, 6),
        ]);
    }

    /** Estimated USD cost from the configured per-1M-token prices. */
    public function cost(string $model, int $input, int $cached, int $output): float
    {
        [$in, $cachedIn, $out] = $this->prices($model);

        return round((max(0, $input - $cached) * $in + $cached * $cachedIn + $output * $out) / 1_000_000, 6);
    }

    public function monthSpend(): float
    {
        return (float) AiUsageLog::query()->where('created_at', '>=', now()->startOfMonth())->sum('cost_usd');
    }

    /** @throws AiException when this month's spend has reached the limit */
    public function assertWithinBudget(): void
    {
        $budget = (float) config('ai.monthly_budget_usd');

        if ($budget > 0 && $this->monthSpend() >= $budget) {
            throw AiException::for(AiException::BUDGET);
        }
    }

    /** This month's totals, for the admin usage line. */
    public function monthSummary(): array
    {
        $row = AiUsageLog::query()->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('count(*) as requests, coalesce(sum(input_tokens),0) as input, coalesce(sum(output_tokens),0) as output, coalesce(sum(cost_usd),0) as cost')
            ->first();

        return [
            'requests' => (int) $row->requests,
            'tokens' => (int) $row->input + (int) $row->output,
            'cost' => round((float) $row->cost, 4),
            'budget' => (float) config('ai.monthly_budget_usd'),
        ];
    }

    /** @return array{0: float, 1: float, 2: float} */
    private function prices(string $model): array
    {
        $prices = config('ai.prices', []);

        // "gpt-5-mini-2025-08-07" uses the "gpt-5-mini" price; longest name first.
        $names = array_keys($prices);
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($names as $name) {
            if (str_starts_with($model, $name)) {
                return array_map('floatval', $prices[$name]);
            }
        }

        return array_map('floatval', config('ai.default_price'));
    }
}
