<?php

namespace App\Contracts;

/**
 * Contract for any AI message-generation provider.
 *
 * The rest of the application interacts with this interface only, so providers
 * (OpenAI, DeepSeek, ...) can be swapped via configuration without touching
 * controllers or services.
 */
interface AIProvider
{
    /**
     * Generate a targeted B2B message.
     *
     * @param  string  $systemInstructions Anti-hallucination + format instructions.
     * @param  string  $userPrompt          Contact context + user objective + tone + length.
     * @return array{subject: string, body: string, provider: string, model: string, raw: mixed}
     *
     * @throws \RuntimeException On provider failure / invalid response.
     */
    public function generate(string $systemInstructions, string $userPrompt): array;
}
