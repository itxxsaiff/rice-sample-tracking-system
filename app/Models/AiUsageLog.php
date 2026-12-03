<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tokens and estimated cost of one OpenAI request. */
class AiUsageLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cost_usd' => 'float', 'created_at' => 'datetime'];
    }
}
