<?php

namespace App\Ai;

use RuntimeException;

/**
 * A problem talking to the AI service, with a message that can be shown to
 * the user as it is (never contains the key or raw API output).
 */
class AiException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const AUTH = 'auth';

    public const QUOTA = 'quota';

    public const RATE_LIMITED = 'rate_limited';

    public const BUDGET = 'budget';

    public const UNAVAILABLE = 'unavailable';

    public const BAD_REQUEST = 'bad_request';

    public function __construct(public readonly string $reason, string $message, public readonly int $status = 503)
    {
        parent::__construct($message);
    }

    public static function for(string $reason): self
    {
        return match ($reason) {
            self::NOT_CONFIGURED => new self($reason, 'The AI assistant is not set up yet. An administrator needs to add the OpenAI API key to the server settings (.env).'),
            self::AUTH => new self($reason, 'The OpenAI API key was not accepted. An administrator needs to check the key in the server settings.'),
            self::QUOTA => new self($reason, 'The OpenAI account has run out of credit. Please add credit to the OpenAI account, then try again.', 402),
            self::RATE_LIMITED => new self($reason, 'The AI service is busy right now. Please wait a few seconds and try again.', 429),
            self::BUDGET => new self($reason, 'The monthly AI usage limit for this app has been reached. An administrator can raise it (AI_MONTHLY_BUDGET_USD).', 402),
            self::BAD_REQUEST => new self($reason, 'The AI service could not process this request. Please rephrase it or start a new chat.', 422),
            default => new self(self::UNAVAILABLE, 'The AI service could not be reached. Please check the internet connection and try again.'),
        };
    }
}
