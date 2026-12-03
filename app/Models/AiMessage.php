<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['role', 'content', 'meta', 'client_id'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    /** What the chat screen shows (action cards are added by the controller). */
    public function toChat(): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'content' => $this->content,
            'links' => $this->meta['links'] ?? [],
            'attachments' => $this->meta['attachments'] ?? [],
            'actions' => $this->meta['actions'] ?? [],
            'error' => $this->meta['error'] ?? null,
            'notice' => $this->meta['notice'] ?? null,
            'time' => $this->created_at?->format('H:i'),
        ];
    }
}
