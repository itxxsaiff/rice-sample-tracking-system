<?php

namespace App\Console\Commands;

use App\Ai\AiException;
use App\Ai\AiUsageMeter;
use App\Ai\OpenAiClient;
use App\Ai\OpenAiResponse;
use Illuminate\Console\Command;

/** Checks the OpenAI key, model and credit with one tiny request (costs a fraction of a cent). */
class AiCheck extends Command
{
    protected $signature = 'ai:check';

    protected $description = 'Check that the AI assistant can reach OpenAI with the configured key and model';

    public function handle(OpenAiClient $client, AiUsageMeter $usage): int
    {
        $this->line('Model: '.$client->model());
        $this->line('Key:   '.($client->configured() ? 'set (…'.substr((string) config('ai.api_key'), -4).')' : 'missing'));

        try {
            $response = $client->create([
                'instructions' => 'Reply with the single word OK.',
                'input' => [['role' => 'user', 'content' => 'Connection test']],
                'max_output_tokens' => 300,
            ]);
        } catch (AiException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $log = $usage->record($response, null, null, 'check');
        $this->info('OpenAI answered: '.(OpenAiResponse::text($response) ?: '(empty)'));
        $this->line(sprintf('Tokens: %d in / %d out · estimated cost $%.6f', $log->input_tokens, $log->output_tokens, $log->cost_usd));
        $summary = $usage->monthSummary();
        $this->line(sprintf('This month: $%.4f of $%.2f budget', $summary['cost'], $summary['budget']));

        return self::SUCCESS;
    }
}
