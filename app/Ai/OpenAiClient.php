<?php

namespace App\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thin client for the OpenAI Responses API (POST /responses). Requests are
 * stateless (store: false): the app keeps the conversation itself.
 */
class OpenAiClient
{
    public function configured(): bool
    {
        return filled(config('ai.api_key'));
    }

    public function model(): string
    {
        return (string) config('ai.model');
    }

    /** gpt-5*, o1/o3/o4… accept reasoning settings; older chat models do not. */
    public function isReasoningModel(?string $model = null): bool
    {
        return (bool) preg_match('/^(gpt-5|o\d)/i', $model ?? $this->model());
    }

    /**
     * @param  array  $payload  Responses API body without "model"/"store"
     * @return array the decoded response
     *
     * @throws AiException
     */
    public function create(array $payload): array
    {
        if (! $this->configured()) {
            throw AiException::for(AiException::NOT_CONFIGURED);
        }

        $model = $payload['model'] ?? $this->model();
        $body = ['model' => $model, 'store' => false] + $payload;

        if ($this->isReasoningModel($model)) {
            $body['reasoning'] ??= ['effort' => config('ai.reasoning_effort', 'low')];
            // Lets the model's reasoning be passed back between tool calls without storing it at OpenAI.
            $body['include'] = ['reasoning.encrypted_content'];
        } else {
            unset($body['reasoning']);
        }

        try {
            $response = Http::withToken((string) config('ai.api_key'))
                ->when(config('ai.organization'), fn ($http, $org) => $http->withHeaders(['OpenAI-Organization' => $org]))
                ->acceptJson()
                ->timeout((int) config('ai.timeout', 60))
                ->connectTimeout(10)
                ->retry(3, 1000, fn (Throwable $e) => $this->shouldRetry($e), throw: false)
                ->post(config('ai.base_url').'/responses', $body);
        } catch (ConnectionException $e) {
            Log::warning('OpenAI connection failed', ['error' => $e->getMessage()]);

            throw AiException::for(AiException::UNAVAILABLE);
        }

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $data = $response->json();
        if (! is_array($data) || ! isset($data['output'])) {
            throw AiException::for(AiException::UNAVAILABLE);
        }

        return $data;
    }

    /**
     * Speech to text (POST /audio/transcriptions). Mixed Urdu / English speech is
     * written the way people type it here (Roman Urdu and English) thanks to the prompt.
     *
     * @throws AiException
     */
    public function transcribe(string $path, string $filename, string $prompt = ''): array
    {
        if (! $this->configured()) {
            throw AiException::for(AiException::NOT_CONFIGURED);
        }

        try {
            $response = Http::withToken((string) config('ai.api_key'))
                ->when(config('ai.organization'), fn ($http, $org) => $http->withHeaders(['OpenAI-Organization' => $org]))
                ->acceptJson()
                ->timeout((int) config('ai.timeout', 60))
                ->connectTimeout(10)
                ->retry(2, 1000, fn (Throwable $e) => $this->shouldRetry($e), throw: false)
                ->attach('file', fopen($path, 'r'), $filename)
                ->post(config('ai.base_url').'/audio/transcriptions', array_filter([
                    'model' => config('ai.transcribe_model'),
                    'prompt' => $prompt ?: null,
                    'response_format' => 'json',
                ]));
        } catch (ConnectionException $e) {
            Log::warning('OpenAI transcription connection failed', ['error' => $e->getMessage()]);

            throw AiException::for(AiException::UNAVAILABLE);
        }

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $data = $response->json();

        return is_array($data) && isset($data['text']) ? $data : throw AiException::for(AiException::UNAVAILABLE);
    }

    /** Connection problems, server errors and short rate limits are worth one more try; no credit is not. */
    private function shouldRetry(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        $response = $e->response ?? null;
        if (! $response instanceof Response) {
            return false;
        }

        return $response->serverError() || ($response->status() === 429 && ! $this->isOutOfCredit($response));
    }

    private function failure(Response $response): AiException
    {
        $code = $this->errorCode($response);

        Log::warning('OpenAI request failed', [
            'status' => $response->status(),
            'code' => $code,
            'message' => mb_substr((string) $response->json('error.message'), 0, 300),
        ]);

        return match (true) {
            $this->isOutOfCredit($response) => AiException::for(AiException::QUOTA),
            $response->status() === 401, $response->status() === 403 => AiException::for(AiException::AUTH),
            $response->status() === 429 => AiException::for(AiException::RATE_LIMITED),
            $response->status() === 400, $response->status() === 404, $response->status() === 422 => AiException::for(AiException::BAD_REQUEST),
            default => AiException::for(AiException::UNAVAILABLE),
        };
    }

    /** insufficient_quota, credit_balance_exhausted, billing_hard_limit_reached … (OpenAI uses several codes). */
    private function isOutOfCredit(Response $response): bool
    {
        $code = strtolower((string) $this->errorCode($response));
        $message = strtolower((string) $response->json('error.message'));

        return (bool) preg_match('/quota|credit|billing/', $code)
            || str_contains($message, 'no credits') || str_contains($message, 'exceeded your current quota');
    }

    private function errorCode(Response $response): ?string
    {
        return $response->json('error.code') ?? $response->json('error.type');
    }
}
