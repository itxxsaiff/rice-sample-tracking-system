<?php

namespace App\Http\Controllers;

use App\Ai\ActionManager;
use App\Ai\AiException;
use App\Ai\AiUsageMeter;
use App\Ai\AssistantService;
use App\Ai\OpenAiClient;
use App\Models\AiAction;
use App\Models\AiConversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The AI Business Assistant page and its JSON endpoints (each user sees only their own chats). */
class AssistantController extends Controller
{
    public function __construct(
        private readonly AssistantService $assistant,
        private readonly ActionManager $actions,
    ) {}

    public function index(Request $request, OpenAiClient $client, AiUsageMeter $usage): View
    {
        return view('assistant.index', [
            'conversations' => $this->list($request),
            'configured' => $client->configured(),
            'usage' => $request->user()->isAdmin() ? $usage->monthSummary() : null,
            'model' => $client->model(),
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        return response()->json(['conversations' => $this->list($request)]);
    }

    public function show(Request $request, AiConversation $conversation): JsonResponse
    {
        $this->own($request, $conversation);

        return response()->json([
            'conversation' => $conversation->toListItem(),
            'messages' => $this->assistant->transcript($conversation),
        ]);
    }

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:'.config('ai.max_message_chars', 4000)],
            'conversation' => ['nullable', 'uuid', Rule::exists('ai_conversations', 'uuid')->where('user_id', $request->user()->id)],
            'client_id' => ['nullable', 'uuid'],
        ], ['message.required' => 'Type a message first.']);

        $conversation = isset($data['conversation']) ? AiConversation::where('uuid', $data['conversation'])->first() : null;

        try {
            $turn = $this->assistant->reply($request->user(), $conversation, trim($data['message']), $data['client_id'] ?? null);
        } catch (AiException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
        }

        return response()->json([
            'conversation' => $turn['conversation']->toListItem(),
            'messages' => $this->assistant->present([$turn['user'], $turn['reply']]),
        ]);
    }

    public function destroy(Request $request, AiConversation $conversation): JsonResponse
    {
        $this->own($request, $conversation);
        $conversation->delete();

        return response()->json(['deleted' => true]);
    }

    public function confirm(Request $request, AiAction $action): JsonResponse
    {
        $this->ownAction($request, $action);
        [$action, $note] = $this->actions->confirm($action, $request->user());

        return $this->actionResponse($action, $note);
    }

    public function cancel(Request $request, AiAction $action): JsonResponse
    {
        $this->ownAction($request, $action);
        [$action, $note] = $this->actions->cancel($action);

        return $this->actionResponse($action, $note);
    }

    private function actionResponse(AiAction $action, $note): JsonResponse
    {
        return response()->json([
            'card' => $action->toCard(),
            'message' => $note ? $this->assistant->present([$note])[0] : null,
        ]);
    }

    private function list(Request $request): array
    {
        return AiConversation::query()->where('user_id', $request->user()->id)
            ->latest('last_message_at')->latest('id')->limit(60)->get()
            ->map->toListItem()->all();
    }

    private function own(Request $request, AiConversation $conversation): void
    {
        abort_unless($conversation->user_id === $request->user()->id, 404);
    }

    private function ownAction(Request $request, AiAction $action): void
    {
        abort_unless($action->user_id === $request->user()->id, 404);
    }
}
