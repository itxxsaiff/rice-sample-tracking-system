<?php

namespace App\Ai;

use App\Models\AiAction;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One turn of the chat: save the user's message, let the model call tools
 * (looked up and checked on the server) until it can answer, save the reply.
 */
class AssistantService
{
    public function __construct(
        private readonly OpenAiClient $client,
        private readonly ToolRegistry $tools,
        private readonly ConversationMemory $memory,
        private readonly AiUsageMeter $usage,
    ) {}

    /**
     * @return array{conversation: AiConversation, user: AiMessage, reply: AiMessage}
     *
     * @throws AiException before anything is saved (not configured, budget reached, busy)
     */
    public function reply(User $user, ?AiConversation $conversation, string $text, ?string $clientId = null): array
    {
        if (! $this->client->configured()) {
            throw AiException::for(AiException::NOT_CONFIGURED);
        }

        // The same message sent again (double tap, retry after a timeout): return the first answer.
        if ($clientId) {
            $existing = AiMessage::query()->with('conversation')->where('client_id', $clientId)->where('role', 'user')
                ->whereHas('conversation', fn ($q) => $q->where('user_id', $user->id))->first();
            if ($existing) {
                $conversation = $existing->conversation;
                $reply = $conversation->messages()->where('id', '>', $existing->id)->where('role', 'assistant')->first();
                if ($reply) {
                    return ['conversation' => $conversation, 'user' => $existing, 'reply' => $reply];
                }

                throw new AiException(AiException::RATE_LIMITED, 'This message is still being answered. Please wait a moment.', 409);
            }
        }

        $this->usage->assertWithinBudget();

        $conversation ??= $this->start($user, $text);
        $lock = Cache::lock('ai-conversation-'.$conversation->id, 150);
        if (! $lock->get()) {
            throw new AiException(AiException::RATE_LIMITED, 'The assistant is still answering your previous message. Please wait a moment.', 409);
        }

        try {
            $userMessage = $this->save($conversation, 'user', $text, null, $clientId);
            $reply = $this->answer($conversation, $user);
        } finally {
            $lock->release();
        }

        return ['conversation' => $conversation->refresh(), 'user' => $userMessage, 'reply' => $reply];
    }

    /** Said by the model when, after a confirmation, nothing is left to do (no message is saved). */
    public const NOTHING_LEFT = 'NOTHING_LEFT';

    /**
     * After the user confirmed a card: let the assistant carry on with the rest of
     * the request (e.g. the sample after its new mill). Returns null when nothing is
     * left or the AI can't be reached (the confirmation itself is already saved).
     */
    public function continueAfter(AiAction $action, User $user): ?AiMessage
    {
        $conversation = $action->conversation()->first();
        if (! $conversation || $action->status !== AiAction::DONE || ! $this->client->configured()) {
            return null;
        }

        try {
            $this->usage->assertWithinBudget();
        } catch (AiException) {
            return null;
        }

        $lock = Cache::lock('ai-conversation-'.$conversation->id, 150);
        if (! $lock->get()) {
            return null;
        }

        try {
            $reply = $this->answer($conversation, $user, [[
                'role' => 'developer',
                'content' => "The user pressed Confirm on \"{$action->title}\" and it was saved: ".($action->result['message'] ?? '')
                    .' If the user\'s request still has steps left, continue now (call the next propose_* tool). '
                    .'If nothing is left, reply with exactly '.self::NOTHING_LEFT.'.',
            ]], quiet: true);
        } finally {
            $lock->release();
        }

        return $reply;
    }

    private function answer(AiConversation $conversation, User $user, array $extra = [], bool $quiet = false): ?AiMessage
    {
        $context = new ToolContext($user, $conversation);
        $input = [...$this->memory->input($conversation, $user), ...$extra];
        $maxRounds = max(1, (int) config('ai.max_tool_rounds', 8));

        try {
            for ($round = 1; ; $round++) {
                $last = $round >= $maxRounds;
                $response = $this->client->create([
                    'instructions' => SystemPrompt::for($user),
                    'input' => $input,
                    'tools' => $this->tools->definitions(),
                    'tool_choice' => $last ? 'none' : 'auto',
                    'parallel_tool_calls' => true,
                    'max_output_tokens' => (int) config('ai.max_output_tokens', 2500),
                ]);
                $this->usage->record($response, $user, $conversation);

                $calls = $last ? [] : OpenAiResponse::functionCalls($response);
                if (! $calls) {
                    $text = OpenAiResponse::text($response);
                    if ($quiet && (trim($text, " .\n") === self::NOTHING_LEFT || $text === '') && ! $context->actions && ! $context->attachments) {
                        return null;
                    }
                    if ($text === '' && ($response['status'] ?? null) === 'incomplete') {
                        $text = 'That answer would be too long. Please ask for a shorter period or fewer details.';
                    }

                    return $this->save($conversation, 'assistant', $text !== '' ? $text : 'Sorry, I could not prepare an answer. Please rephrase.', $this->meta($context));
                }

                // Give the model its own output back (reasoning + calls), then each call's result.
                foreach ($response['output'] as $item) {
                    if (in_array($item['type'] ?? null, ['reasoning', 'function_call'], true)) {
                        $input[] = $item;
                    }
                }
                foreach ($calls as $call) {
                    $result = $this->tools->call($call['name'], (string) ($call['arguments'] ?? '{}'), $context);
                    $input[] = [
                        'type' => 'function_call_output',
                        'call_id' => $call['call_id'],
                        'output' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    ];
                }
            }
        } catch (AiException $e) {
            if ($quiet && ! $context->actions) {
                return null;
            }

            // Cards already created during this turn stay usable.
            return $this->save($conversation, 'assistant', $e->getMessage(), $this->meta($context) + ['error' => $e->reason]);
        }
    }

    private function start(User $user, string $text): AiConversation
    {
        $conversation = new AiConversation(['title' => Str::limit(preg_replace('/\s+/', ' ', trim($text)), 60, '…')]);
        $conversation->user_id = $user->id;
        $conversation->save();

        return $conversation;
    }

    private function save(AiConversation $conversation, string $role, string $content, ?array $meta = null, ?string $clientId = null): AiMessage
    {
        $message = new AiMessage(['role' => $role, 'content' => $content, 'meta' => $meta ?: null, 'client_id' => $clientId]);
        $message->ai_conversation_id = $conversation->id;
        $message->save();
        $conversation->forceFill(['last_message_at' => now()])->save();

        return $message;
    }

    private function meta(ToolContext $context): array
    {
        return array_filter([
            'attachments' => $context->attachments ?: null,
            'actions' => array_values(array_unique($context->actions)) ?: null,
        ]);
    }

    /** Messages for the chat screen, with the current state of their confirmation cards. */
    public function transcript(AiConversation $conversation): array
    {
        $messages = $conversation->messages()->get();

        return $this->present($messages->all());
    }

    /** @param  list<AiMessage>  $messages */
    public function present(array $messages): array
    {
        $uuids = collect($messages)->flatMap(fn (AiMessage $m) => $m->meta['actions'] ?? [])->unique()->values();
        $cards = $uuids->isEmpty() ? collect() : AiAction::query()->whereIn('uuid', $uuids)->get()->keyBy('uuid');

        return collect($messages)->map(function (AiMessage $m) use ($cards) {
            $data = $m->toChat();
            $data['actions'] = collect($data['actions'])->map(fn ($uuid) => $cards->get($uuid)?->toCard())->filter()->values()->all();

            return $data;
        })->all();
    }
}
