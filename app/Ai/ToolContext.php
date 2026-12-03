<?php

namespace App\Ai;

use App\Models\AiConversation;
use App\Models\User;

/** What a tool call knows about (the signed-in user, the chat) and what it adds to the reply. */
final class ToolContext
{
    /** @var list<array{label: string, url: string}> PDF downloads to show under the reply */
    public array $attachments = [];

    /** @var list<string> uuids of confirmation cards created during this reply */
    public array $actions = [];

    public function __construct(
        public readonly User $user,
        public readonly AiConversation $conversation,
    ) {}

    public function attach(string $label, string $url): void
    {
        foreach ($this->attachments as $existing) {
            if ($existing['url'] === $url) {
                return;
            }
        }
        $this->attachments[] = ['label' => $label, 'url' => $url];
    }
}
