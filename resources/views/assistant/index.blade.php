{{-- AI Business Assistant: chats on the left (a drawer on phones), the conversation on the right. --}}
<x-layouts.app title="AI Assistant">
    @php
        $suggestions = [
            ['Today\'s activity', "Give me today's factory activity summary"],
            ['Pending dispatches', 'Show me all pending dispatches'],
            ['Add a buyer', 'A new buyer has arrived. Add him to the system.'],
            ['Add a sample', 'A sample has arrived from a mill. Add it and tell me its sample number.'],
            ['Top buyer', 'Which buyer purchased the most rice this month?'],
            ['Trucks today', 'Aaj kitne trucks load hue?'],
        ];
        $endpoints = [
            'send' => route('assistant.messages.store'),
            'list' => route('assistant.conversations'),
            'show' => route('assistant.conversations.show', '__ID__'),
            'destroy' => route('assistant.conversations.destroy', '__ID__'),
            'confirm' => route('assistant.actions.confirm', '__ID__'),
            'cancel' => route('assistant.actions.cancel', '__ID__'),
            'page' => route('assistant.index'),
            'voice' => $voice ? route('assistant.voice') : null,
        ];
    @endphp
    <div class="assistant" data-assistant data-endpoints="{{ json_encode($endpoints) }}"
         data-initial="{{ request('c') }}">

        <aside class="assistant-chats offcanvas-lg offcanvas-start" tabindex="-1" id="assistantChats" aria-label="Chats">
            <div class="assistant-chats-head">
                <button type="button" class="btn btn-primary flex-grow-1" data-new-chat><i class="bi bi-plus-lg me-1"></i> New chat</button>
                <button type="button" class="btn-close d-lg-none ms-2" data-bs-dismiss="offcanvas" data-bs-target="#assistantChats" aria-label="Close"></button>
            </div>
            <div class="assistant-chats-label">Recent chats</div>
            <nav class="assistant-chat-list" data-chat-list>
                @forelse ($conversations as $c)
                    <div class="assistant-chat-item" data-chat-id="{{ $c['id'] }}">
                        <button type="button" class="assistant-chat-open" data-open-chat="{{ $c['id'] }}"><span class="text-truncate">{{ $c['title'] }}</span><small>{{ $c['updated'] }}</small></button>
                        <button type="button" class="assistant-chat-delete" data-delete-chat="{{ $c['id'] }}" aria-label="Delete chat" title="Delete chat"><i class="bi bi-trash3"></i></button>
                    </div>
                @empty
                    <p class="assistant-chats-empty" data-chats-empty>No chats yet.</p>
                @endforelse
            </nav>
            @if ($usage)
                <div class="assistant-usage" title="Estimated OpenAI cost this month ({{ $model }})">
                    <i class="bi bi-speedometer2"></i>
                    This month: ${{ number_format($usage['cost'], 2) }}@if ($usage['budget'] > 0) of ${{ number_format($usage['budget'], 2) }}@endif
                    · {{ number_format($usage['requests']) }} requests
                </div>
            @endif
        </aside>

        <section class="assistant-main">
            <header class="assistant-head">
                <button type="button" class="btn btn-light btn-icon d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#assistantChats" aria-label="Show chats"><i class="bi bi-chat-left-text"></i></button>
                <div class="min-w-0 flex-grow-1">
                    <h1 class="assistant-title text-truncate" data-chat-title>New chat</h1>
                    <p class="assistant-sub d-none d-sm-block">Answers come from your records. Nothing is saved until you press Confirm.</p>
                </div>
                <button type="button" class="btn btn-light btn-icon d-lg-none" data-new-chat aria-label="New chat"><i class="bi bi-plus-lg"></i></button>
            </header>

            <div class="assistant-offline" data-offline-banner hidden role="status">
                <i class="bi bi-wifi-off"></i>
                <div><strong>No internet connection.</strong> The assistant will answer again as soon as you are back online. Adding samples, dispatches and loadings still works offline from the menu.</div>
            </div>
            <div class="assistant-scroll" data-scroll>
                @unless ($configured)
                    <div class="alert alert-warning m-3 d-flex gap-2" role="alert">
                        <i class="bi bi-exclamation-triangle"></i>
                        <span>The assistant is not set up yet. An administrator needs to add <code>OPENAI_API_KEY</code> to the server's <code>.env</code> file.</span>
                    </div>
                @endunless
                <div class="assistant-welcome" data-welcome>
                    <h2>How can I help?</h2>
                    <p>
                        Ask about samples, dispatches, buyers, mills and trucks, or ask me to add records. English, Urdu or Roman Urdu.
                        @if ($voice)
                            Type, or tap <i class="bi bi-mic"></i> and speak.
                        @endif
                    </p>
                    <div class="assistant-suggestions">
                        @foreach ($suggestions as [$label, $prompt])
                            <button type="button" class="assistant-suggestion" data-suggestion="{{ $prompt }}"><strong>{{ $label }}</strong><span>{{ $prompt }}</span></button>
                        @endforeach
                    </div>
                </div>
                <div class="assistant-messages" data-messages aria-live="polite"></div>
            </div>

            <form class="assistant-composer" data-composer autocomplete="off">
                <textarea class="form-control" name="message" rows="1" maxlength="{{ config('ai.max_message_chars', 4000) }}" placeholder="Message the assistant…" aria-label="Message" data-input @disabled(! $configured)></textarea>
                @if ($voice)
                    <button type="button" class="btn btn-light btn-icon" aria-label="Voice message" title="Voice message (English / Urdu)" data-voice hidden @disabled(! $configured)><i class="bi bi-mic"></i></button>
                @endif
                <button type="submit" class="btn btn-primary btn-icon" aria-label="Send" data-send @disabled(! $configured)><i class="bi bi-arrow-up"></i></button>
                <div class="assistant-recording" data-recording hidden>
                    <span class="assistant-rec-dot"></span>
                    <span class="assistant-rec-time" data-rec-time>0:00</span>
                    <span class="assistant-rec-label text-muted small flex-grow-1" data-rec-label>Listening… speak in English or Urdu</span>
                    <button type="button" class="btn btn-light btn-icon" aria-label="Cancel recording" data-rec-cancel><i class="bi bi-x-lg"></i></button>
                    <button type="button" class="btn btn-primary btn-icon" aria-label="Stop and send" data-rec-stop><i class="bi bi-arrow-up"></i></button>
                </div>
            </form>
        </section>
    </div>
</x-layouts.app>
