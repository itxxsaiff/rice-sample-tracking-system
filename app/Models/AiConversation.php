<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** One chat with the AI assistant. Each user sees only their own. */
class AiConversation extends Model
{
    protected $fillable = ['title'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (AiConversation $conversation) {
            $conversation->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class)->orderBy('id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(AiAction::class);
    }

    public function displayTitle(): string
    {
        return $this->title ?: 'New chat';
    }

    public function toListItem(): array
    {
        return [
            'id' => $this->uuid,
            'title' => $this->displayTitle(),
            'updated' => ($this->last_message_at ?? $this->created_at)?->diffForHumans(short: true),
        ];
    }
}
