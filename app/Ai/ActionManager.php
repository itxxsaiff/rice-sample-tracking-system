<?php

namespace App\Ai;

use App\Ai\Tools\AddDirectoryEntryTool;
use App\Ai\Tools\WriteTool;
use App\Exceptions\WorkflowException;
use App\Models\AiAction;
use App\Models\AiAuditLog;
use App\Models\AiMessage;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Proposed record changes: the model proposes, the user confirms. A change
 * runs at most once, inside a transaction, after being validated again, and
 * is written to the AI audit log.
 */
class ActionManager
{
    public function __construct(private readonly ToolRegistry $tools) {}

    /** Called when the model uses a write tool: validate and show a confirmation card. */
    public function propose(WriteTool $tool, array $args, ToolContext $context): array
    {
        $repeat = (bool) ($args['allow_repeat'] ?? false);
        unset($args['allow_repeat']);

        $draft = $tool->prepare($args, $context->user);
        $fingerprint = hash('sha256', $tool->name().'|'.json_encode(self::sorted($draft->arguments)));

        // The same card is already waiting: don't show a second one.
        $waiting = AiAction::query()->where('ai_conversation_id', $context->conversation->id)
            ->where('fingerprint', $fingerprint)->where('status', AiAction::PENDING)
            ->where('expires_at', '>', now())->latest('id')->first();
        if ($waiting) {
            $context->actions[] = $waiting->uuid;

            return ['status' => 'awaiting_confirmation', 'note' => 'This confirmation card is already shown. Ask the user to check it and press Confirm.'];
        }

        // Exactly the same change was already made recently (e.g. the user asked twice).
        if (! ($repeat && $tool->allowsRepeat())) {
            $done = AiAction::query()->where('user_id', $context->user->id)->where('fingerprint', $fingerprint)
                ->where('status', AiAction::DONE)->where('executed_at', '>=', now()->subDay())->latest('id')->first();
            if ($done) {
                return array_filter([
                    'status' => 'already_done',
                    'message' => 'This exact record was already created: '.($done->result['message'] ?? $done->title),
                    'url' => $done->result['url'] ?? null,
                    'hint' => $tool->allowsRepeat() ? 'Only if the user clearly wants another identical one, call again with allow_repeat=true.' : null,
                ]);
            }
        }

        $action = new AiAction([
            'tool' => $tool->name(),
            'arguments' => $draft->arguments,
            'fingerprint' => $fingerprint,
            'title' => mb_substr($draft->title, 0, 150),
            'summary' => $draft->rows,
            'expires_at' => now()->addMinutes((int) config('ai.action_ttl_minutes', 120)),
        ]);
        $action->ai_conversation_id = $context->conversation->id;
        $action->user_id = $context->user->id;
        $action->save();
        $context->actions[] = $action->uuid;

        return array_filter([
            'status' => 'awaiting_confirmation',
            'card' => $draft->title,
            'details' => collect($draft->rows)->mapWithKeys(fn ($r) => [$r[0] => $r[1]])->all(),
            'similar_existing' => $tool instanceof AddDirectoryEntryTool ? ($tool->similar($draft->arguments) ?: null) : null,
            'next' => 'A confirmation card is shown to the user. Briefly ask them to check it and press Confirm. It is NOT saved yet.',
        ]);
    }

    /**
     * The user pressed Confirm. Safe to call twice: the second call returns the first result.
     *
     * @return array{0: AiAction, 1: ?AiMessage}
     */
    public function confirm(AiAction $action, User $user): array
    {
        try {
            $action = DB::transaction(function () use ($action, $user) {
                $locked = AiAction::query()->lockForUpdate()->findOrFail($action->id);

                if ($locked->status !== AiAction::PENDING) {
                    return $locked; // already done / cancelled: nothing runs again
                }
                if ($locked->isExpired()) {
                    $locked->status = AiAction::EXPIRED;
                    $locked->save();

                    return $locked;
                }

                $tool = $this->tools->writeTool($locked->tool);
                $draft = $tool->prepare($locked->arguments, $user); // the data may have changed since the card was shown
                $outcome = $tool->execute($draft->arguments, $user);

                $locked->status = AiAction::DONE;
                $locked->result = collect($outcome)->only(['message', 'reference', 'url', 'subject_type', 'subject_id', 'details'])->all();
                $locked->executed_at = now();
                $locked->save();

                AiAuditLog::create([
                    'user_id' => $user->id,
                    'ai_conversation_id' => $locked->ai_conversation_id,
                    'ai_action_id' => $locked->id,
                    'operation' => $locked->tool,
                    'subject_type' => $outcome['subject_type'] ?? null,
                    'subject_id' => $outcome['subject_id'] ?? null,
                    'reference' => isset($outcome['reference']) ? mb_substr($outcome['reference'], 0, 60) : null,
                    'details' => ['arguments' => $draft->arguments, 'result' => $outcome['details'] ?? null],
                    'ip_address' => request()?->ip(),
                ]);

                return $locked;
            });
        } catch (ValidationException|AuthorizationException|WorkflowException $e) {
            $action->refresh();
            $action->status = AiAction::FAILED;
            $action->error = $e instanceof ValidationException
                ? collect($e->errors())->flatten()->unique()->join(' ')
                : ($e instanceof AuthorizationException ? 'You are not allowed to do this.' : $e->getMessage());
            $action->save();
        } catch (Throwable $e) {
            Log::error('AI action failed', ['action' => $action->id, 'tool' => $action->tool, 'error' => $e->getMessage()]);
            $action->refresh();
            $action->status = AiAction::FAILED;
            $action->error = 'Something went wrong while saving. Nothing was changed. Please try again or use the normal form.';
            $action->save();
        }

        return [$action, $this->note($action)];
    }

    public function cancel(AiAction $action): array
    {
        $changed = AiAction::query()->whereKey($action->id)->where('status', AiAction::PENDING)
            ->update(['status' => AiAction::CANCELLED, 'updated_at' => now()]);
        $action->refresh();

        return [$action, $changed ? $this->note($action) : null];
    }

    /**
     * A short message in the chat after the card was used, so the conversation (and the
     * model, on the next message) knows what happened. Written once per action.
     */
    private function note(AiAction $action): ?AiMessage
    {
        if (AiMessage::query()->where('ai_conversation_id', $action->ai_conversation_id)->where('client_id', $action->uuid)->exists()) {
            return null;
        }

        [$content, $meta] = match ($action->status) {
            AiAction::DONE => [$action->result['message'] ?? 'Saved.', ['links' => array_values(array_filter([
                isset($action->result['url']) ? ['label' => 'Open '.($action->result['reference'] ?? 'record'), 'url' => $action->result['url']] : null,
            ])), 'notice' => 'success']],
            AiAction::CANCELLED => ['Cancelled: '.$action->title.'. Nothing was saved.', ['notice' => 'muted']],
            AiAction::EXPIRED => ['This confirmation expired; nothing was saved. Ask again if you still want it.', ['notice' => 'muted']],
            AiAction::FAILED => ['Could not save "'.$action->title.'": '.$action->error, ['notice' => 'error']],
            default => [null, null],
        };
        if ($content === null) {
            return null;
        }

        $message = new AiMessage(['role' => 'assistant', 'content' => $content, 'meta' => $meta, 'client_id' => $action->uuid]);
        $message->ai_conversation_id = $action->ai_conversation_id;
        $message->save();
        $action->conversation()->update(['last_message_at' => now()]);

        return $message;
    }

    private static function sorted(array $value): array
    {
        ksort($value);

        return array_map(fn ($v) => is_array($v) ? self::sorted($v) : $v, $value);
    }
}
