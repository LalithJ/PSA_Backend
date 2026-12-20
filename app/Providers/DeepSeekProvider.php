<?php

namespace App\Providers;

use App\Contracts\AIProvider;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * DeepSeek implementation of the AIProvider contract.
 *
 * DeepSeek exposes an OpenAI-compatible Chat Completions endpoint, so we call
 * it through Laravel's HTTP client. Configuration comes from config/services.php
 * (populated from .env):
 *     DEEPSEEK_API_KEY=
 *     DEEPSEEK_BASE_URL=https://api.deepseek.com
 *     DEEPSEEK_MODEL=deepseek-v4-flash
 *     DEEPSEEK_MAX_TOKENS=500
 *     DEEPSEEK_THINKING=0   (0 = disabled [default], 1 = enabled)
 */
class DeepSeekProvider implements AIProvider
{
    public function generate(string $systemInstructions, string $userPrompt): array
    {
        $apiKey = config('services.deepseek.api_key');
        $baseUrl = rtrim((string) config('services.deepseek.base_url', 'https://api.deepseek.com'), '/');
        $model = config('services.deepseek.model', 'deepseek-v4-flash');

        if (empty($apiKey)) {
            throw new RuntimeException('DeepSeek API key is not configured.');
        }

        // Controlled by DEEPSEEK_THINKING in .env (parsed to a boolean in config).
        // 0 -> disabled (cheap plain text), 1 -> enabled (reasoning experiment).
        $thinkingEnabled = (bool) config('services.deepseek.thinking', false);

        $response = Http::timeout(config('services.deepseek.timeout', 60))
            ->withToken($apiKey)
            ->post("{$baseUrl}/chat/completions", [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemInstructions],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                // Thinking (chain-of-thought reasoning) is off by default because
                // this feature only needs plain text generation: it saves tokens/
                // latency and keeps temperature effective (temps are ignored while
                // thinking is on). Toggle via DEEPSEEK_THINKING=1 to compare.
                'thinking' => ['type' => $thinkingEnabled ? 'enabled' : 'disabled'],
                // Keep the generated message short and controlled.
                'max_tokens' => (int) config('services.deepseek.max_tokens', 500),
                'temperature' => 0.7,
                'response_format' => ['type' => 'json_object'],
            ]);

        if ($response->failed()) {
            throw new RuntimeException(
                'DeepSeek request failed: ' . $response->status() . ' ' . $response->body()
            );
        }

        $data = $response->json();

        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new RuntimeException('DeepSeek returned an empty response.');
        }

        // The system prompt instructs the model to return strict JSON: {subject, body}.
        $parsed = json_decode($content, true);
        if (!is_array($parsed) || !isset($parsed['subject'], $parsed['body'])) {
            throw new RuntimeException('DeepSeek returned an invalid message structure.');
        }

        $subject = trim((string) $parsed['subject']);
        $body = trim((string) $parsed['body']);

        if ($subject === '' || $body === '') {
            throw new RuntimeException('DeepSeek returned an empty subject/body.');
        }

        return [
            'subject' => $subject,
            'body' => $body,
            'provider' => 'deepseek',
            'model' => $model,
            'raw' => $data, // keep for token-usage capture / later cost analysis
        ];
    }
}
