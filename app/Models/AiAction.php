<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A record change proposed by the assistant. Nothing is written until the
 * user presses Confirm on its card; it then runs once (status pending → done).
 */
class AiAction extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    protected $fillable = ['tool', 'arguments', 'fingerprint', 'title', 'summary', 'expires_at'];

    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'summary' => 'array',
            'result' => 'array',
            'expires_at' => 'datetime',
            'executed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (AiAction $action) {
            $action->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING && ! $this->isExpired();
    }

    public function isExpired(): bool
    {
        return $this->status === self::EXPIRED
            || ($this->status === self::PENDING && $this->expires_at && $this->expires_at->isPast());
    }

    /** The confirmation card on the chat screen. */
    public function toCard(): array
    {
        return [
            'id' => $this->uuid,
            'title' => $this->title,
            'rows' => $this->summary,
            'status' => $this->isExpired() ? self::EXPIRED : $this->status,
            'result' => $this->result,
            'error' => $this->error,
        ];
    }
}
