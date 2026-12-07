<?php

namespace App\Http\Controllers;

use App\Ai\ActionManager;
use App\Ai\AiException;
use App\Ai\AiUsageMeter;
use App\Ai\AssistantService;
use App\Ai\OpenAiClient;
use App\Ai\OpenAiResponse;
use App\Models\AiAction;
use App\Models\AiConversation;
use App\Models\RiceVariety;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
            'voice' => (bool) config('ai.voice'),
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

    /** A voice message: speech to text on the server (the key never reaches the phone). */
    public function transcribe(Request $request, OpenAiClient $client, AiUsageMeter $usage): JsonResponse
    {
        abort_unless(config('ai.voice'), 404);
        $request->validate([
            'audio' => ['required', 'file', 'max:25000'],
            'seconds' => ['nullable', 'numeric', 'min:0', 'max:'.(config('ai.max_voice_seconds') + 10)],
        ], ['audio.max' => 'The recording is too long.']);

        $file = $request->file('audio');
        if (! preg_match('#^(audio|video)/#', (string) $file->getMimeType())) {
            return response()->json(['message' => 'That is not an audio recording.'], 422);
        }

        try {
            $usage->assertWithinBudget();
            $prompt = $this->voicePrompt();
            $result = $client->transcribe($file->getRealPath(), 'voice.'.$this->audioExtension($file), $prompt);
        } catch (AiException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
        }

        $usage->recordTranscription($result, $request->user(), (float) $request->input('seconds', 0));
        $text = trim((string) $result['text']);
        $text = $this->romanUrdu($text, $client, $usage, $request);

        return $text === '' || $this->echoesPrompt($text, $prompt)
            ? response()->json(['message' => 'No speech was heard. Please try again a little closer to the phone.'], 422)
            : response()->json(['text' => $text]);
    }

    /**
     * A short hint for the speech model: the style (Roman Urdu + English) and the
     * business words. Kept short on purpose: long hints get repeated back as text.
     */
    private function voicePrompt(): string
    {
        $varieties = RiceVariety::where('is_active', true)->orderBy('name')->limit(8)->pluck('name')->join(', ');

        return "Salam, ek sample add karna hai, {$varieties}. Dispatch, buyer, mill, maund, bags, truck, rate.";
    }

    /**
     * Urdu speech sometimes comes back in Hindi (Devanagari) or other scripts. People
     * here read Roman Urdu and English, so anything not in English letters is
     * rewritten in Roman Urdu (same words, nothing translated or added).
     */
    private function romanUrdu(string $text, OpenAiClient $client, AiUsageMeter $usage, Request $request): string
    {
        if ($text === '' || ! preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $text)) {
            return $text;
        }

        try {
            $response = $client->create([
                'instructions' => 'Rewrite this transcribed speech from a Pakistani rice-trading office in Roman Urdu (Urdu written with English letters, '
                    .'as Pakistanis type in WhatsApp). Keep English words in English, numbers as digits, names as they are. '
                    .'It may contain Hindi/Devanagari, Urdu or other scripts: write all of it in English letters. Do not translate, '
                    .'answer or add anything. Output only the rewritten text.',
                'input' => [['role' => 'user', 'content' => $text]],
                'max_output_tokens' => 1500,
            ]);
            $usage->record($response, $request->user(), null, 'voice');
            $roman = OpenAiResponse::text($response);
        } catch (AiException) {
            return $text; // still usable: the assistant itself answers in Roman Urdu
        }

        return $roman !== '' ? $roman : $text;
    }

    /** The model sometimes returns its hint instead of the speech (silence, noise). */
    private function echoesPrompt(string $text, string $prompt): bool
    {
        similar_text(mb_strtolower($text), mb_strtolower($prompt), $percent);

        return $percent > 70 || str_contains(mb_strtolower($text), 'dispatch, buyer, mill, maund');
    }

    private function audioExtension($file): string
    {
        return match (true) {
            str_contains((string) $file->getMimeType(), 'mp4'), str_contains((string) $file->getMimeType(), 'm4a') => 'm4a',
            str_contains((string) $file->getMimeType(), 'ogg') => 'ogg',
            str_contains((string) $file->getMimeType(), 'wav') => 'wav',
            str_contains((string) $file->getMimeType(), 'mpeg') => 'mp3',
            default => 'webm',
        };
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

    /** After a confirmation: the assistant carries on with the rest of the request (once per card). */
    public function continueAfter(Request $request, AiAction $action): JsonResponse
    {
        $this->ownAction($request, $action);

        $reply = $action->status === AiAction::DONE && Cache::add('ai-continue-'.$action->id, true, now()->addDay())
            ? $this->assistant->continueAfter($action, $request->user())
            : null;

        return response()->json(['message' => $reply ? $this->assistant->present([$reply])[0] : null]);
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
            'continue' => $action->status === AiAction::DONE ? route('assistant.actions.continue', $action) : null,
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
