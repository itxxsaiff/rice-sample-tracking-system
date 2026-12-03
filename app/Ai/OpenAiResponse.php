<?php

namespace App\Ai;

/** Reading the parts of a Responses API result. */
final class OpenAiResponse
{
    /** The assistant's text (all output_text parts). */
    public static function text(array $response): string
    {
        $parts = [];
        foreach ($response['output'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'message') {
                foreach ($item['content'] ?? [] as $content) {
                    if (($content['type'] ?? null) === 'output_text') {
                        $parts[] = $content['text'];
                    }
                }
            }
        }

        return trim(implode("\n\n", $parts));
    }

    /** @return list<array{call_id: string, name: string, arguments: string}> */
    public static function functionCalls(array $response): array
    {
        return array_values(array_filter($response['output'] ?? [], fn ($item) => ($item['type'] ?? null) === 'function_call'));
    }
}
