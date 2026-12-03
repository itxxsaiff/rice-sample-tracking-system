<?php

namespace App\Ai\Tools;

use App\Ai\ToolContext;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * One operation the assistant may use. Arguments come from the AI model and
 * are never trusted: every tool validates them and checks permissions itself.
 */
abstract class Tool
{
    abstract public function name(): string;

    abstract public function description(): string;

    /** JSON schema of the arguments. */
    abstract public function parameters(): array;

    /** @return array data returned to the model (kept small) */
    abstract public function run(array $args, ToolContext $context): array;

    /** The definition sent to OpenAI. */
    public function definition(): array
    {
        return [
            'type' => 'function',
            'name' => $this->name(),
            'description' => $this->description(),
            'parameters' => $this->parameters(),
            'strict' => false,
        ];
    }

    // ---- helpers shared by the tools

    protected static function schema(array $properties, array $required = []): array
    {
        return array_filter([
            'type' => 'object',
            'properties' => $properties ?: (object) [],
            'required' => $required ?: null,
            'additionalProperties' => false,
        ], fn ($v) => $v !== null);
    }

    protected static function str(string $description, ?array $enum = null): array
    {
        return array_filter(['type' => 'string', 'description' => $description, 'enum' => $enum]);
    }

    protected static function int(string $description): array
    {
        return ['type' => 'integer', 'description' => $description];
    }

    protected static function num(string $description): array
    {
        return ['type' => 'number', 'description' => $description];
    }

    protected static function date(string $description): array
    {
        return ['type' => 'string', 'description' => $description.' (YYYY-MM-DD)'];
    }

    protected static function limit(): array
    {
        return ['type' => 'integer', 'description' => 'Rows to return (default 10, max '.config('ai.max_rows').')'];
    }

    protected static function rows(array $args, int $default = 10): int
    {
        return max(1, min((int) config('ai.max_rows', 25), (int) ($args['limit'] ?? $default)));
    }

    /** A YYYY-MM-DD date argument, or null. Invalid dates are rejected so the model can correct them. */
    protected static function dateArg(array $args, string $key): ?string
    {
        $value = $args[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', (string) $value)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$key => "Use the date format YYYY-MM-DD for {$key}."]);
        }
    }

    protected static function idArg(array $args, string $key): ?int
    {
        $value = $args[$key] ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** Relative link to a page of the app (the chat shows only links into the app). */
    protected static function path(string $route, mixed $parameters = []): string
    {
        return route($route, $parameters, false);
    }
}
