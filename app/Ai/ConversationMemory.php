<?php

namespace App\Ai;

use App\Models\AiAction;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Builds the conversation sent to the model: a short summary of older
 * messages plus the latest ones. Long chats are summarised once instead of
 * being re-sent in full every time.
 */
class ConversationMemory
{
    public function __construct(
        private readonly OpenAiClient $client,
        private readonly AiUsageMeter $usage,
    ) {}

    /** @return list<array> Responses API input items */
    public function input(AiConversation $conversation, User $user): array
    {
        $this->compact($conversation, $user);

        $messages = $this->unsummarised($conversation);
        $items = [];

        if ($conversation->summary) {
            $items[] = ['role' => 'developer', 'content' => "Summary of the earlier part of this conversation:\n".$conversation->summary];
        }
        foreach ($messages as $message) {
            $items[] = ['role' => $message->role === 'user' ? 'user' : 'assistant', 'content' => $this->text($message)];
        }

        return $items;
    }

    /** Fold everything but the latest messages into the summary once the chat gets long. */
    private function compact(AiConversation $conversation, User $user): void
    {
        $keep = max(4, (int) config('ai.history_messages', 16));
        $messages = $this->unsummarised($conversation);
        if ($messages->count() <= $keep + 4) {
            return;
        }

        $old = $messages->slice(0, $messages->count() - $keep);
        $transcript = $old->map(fn (AiMessage $m) => strtoupper($m->role).': '.mb_substr($this->text($m), 0, 1500))->join("\n");

        try {
            $response = $this->client->create([
                'instructions' => 'Summarise this business chat for later context, in under 200 words. Keep every record name, id, reference number, '
                    .'date, quantity and pending question or unfinished request exactly. Note the language the user writes in. Plain text.',
                'input' => [['role' => 'user', 'content' => trim(($conversation->summary ? "Earlier summary:\n{$conversation->summary}\n\n" : '').$transcript)]],
                'max_output_tokens' => 1200,
            ]);
            $this->usage->record($response, $user, $conversation, 'summary');
            $summary = OpenAiResponse::text($response);
        } catch (AiException $e) {
            Log::info('AI summary skipped', ['reason' => $e->reason]);

            return; // the chat still works with the full recent history
        }

        if ($summary !== '') {
            $conversation->forceFill(['summary' => mb_substr($summary, 0, 4000), 'summarized_until_id' => $old->last()->id])->save();
        }
    }

    /** @return Collection<int, AiMessage> */
    private function unsummarised(AiConversation $conversation): Collection
    {
        return $conversation->messages()
            ->when($conversation->summarized_until_id, fn ($q, $id) => $q->where('id', '>', $id))
            ->get()
            ->reject(fn (AiMessage $m) => ($m->meta['error'] ?? null) !== null) // failed replies are not part of the conversation
            ->values();
    }

    /** The message as the model should see it, including what happened to its confirmation cards. */
    private function text(AiMessage $message): string
    {
        $text = $message->content;
        $uuids = $message->meta['actions'] ?? [];
        if ($uuids) {
            $cards = AiAction::query()->whereIn('uuid', $uuids)->get(['uuid', 'title', 'status', 'expires_at', 'result']);
            foreach ($cards as $card) {
                $state = $card->isExpired() ? 'expired' : $card->status;
                $text .= "\n[Confirmation card \"{$card->title}\": {$state}".($card->result['reference'] ?? null ? ', '.$card->result['reference'] : '').']';
            }
        }

        return $text;
    }
}
