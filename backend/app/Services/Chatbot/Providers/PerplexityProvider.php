<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Services\Chatbot\Providers;

use App\App;
use GuzzleHttp\Client;
use App\Services\Chatbot\TokenUsage;
use GuzzleHttp\Exception\GuzzleException;

class PerplexityProvider implements ProviderInterface
{
    private $app;
    private $apiKey;
    private $model;
    private $temperature;
    private $maxTokens;
    private $baseUrl;

    public function __construct(
        string $apiKey,
        string $model = 'sonar-pro',
        float $temperature = 0.7,
        int $maxTokens = 2048,
        string $baseUrl = 'https://api.perplexity.ai',
    ) {
        $this->app = App::getInstance(true);
        $this->apiKey = $apiKey;
        $this->model = $model;
        $this->temperature = $temperature;
        $this->maxTokens = $maxTokens;
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * Process a user message and generate a response using Perplexity API.
     *
     * @param string $message User's message
     * @param array $history Chat history
     * @param string $systemPrompt Optional system prompt
     *
     * @return array Response with 'response' and 'model' keys
     */
    public function processMessage(string $message, array $history, string $systemPrompt = ''): array
    {
        try {
            $url = $this->baseUrl . '/chat/completions';
            $payload = $this->buildPayload($message, $history, $systemPrompt);

            $client = new Client([
                'timeout' => 30,
                'verify' => true,
            ]);

            $headers = [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->apiKey,
            ];
            $host = parse_url($this->baseUrl, PHP_URL_HOST);
            if (is_string($host) && strcasecmp($host, 'api.perplexity.ai') === 0) {
                $headers['X-Pplx-Integration'] = 'featherpanel';
            }

            $response = $client->post($url, [
                'headers' => $headers,
                'json' => $payload,
            ]);

            $httpCode = $response->getStatusCode();
            $responseBody = $response->getBody()->getContents();

            if ($httpCode !== 200) {
                $this->app->getLogger()->error("Perplexity API HTTP error: {$httpCode} - Response: {$responseBody}");

                return $this->formatHttpError($httpCode, $responseBody);
            }

            $data = json_decode($responseBody, true);
            $parsed = is_array($data) ? $this->parseCompletionResponse($data, $message) : null;
            if ($parsed === null) {
                $this->app->getLogger()->error("Perplexity API unexpected response: {$responseBody}");

                return [
                    'response' => 'Unexpected response from Perplexity. Please try again.',
                    'model' => 'Perplexity (Error)',
                ];
            }

            return $parsed;
        } catch (GuzzleException $e) {
            $this->app->getLogger()->error('Perplexity API exception: ' . $e->getMessage());

            return [
                'response' => "Error connecting to Perplexity: {$e->getMessage()}",
                'model' => 'Perplexity (Error)',
            ];
        } catch (\Exception $e) {
            $this->app->getLogger()->error('Perplexity API exception: ' . $e->getMessage());

            return [
                'response' => 'Error: ' . $e->getMessage(),
                'model' => 'Perplexity (Error)',
            ];
        }
    }

    /**
     * @param array<int, array{role?: string, content?: string}> $history
     *
     * @return array<int, array{role: string, content: mixed}>
     */
    public function buildMessages(string $message, array $history, string $systemPrompt = ''): array
    {
        $messages = [];

        if (!empty($systemPrompt)) {
            $messages[] = [
                'role' => 'system',
                'content' => $systemPrompt,
            ];
        }

        $recentHistory = array_slice($history, -10);
        foreach ($recentHistory as $msg) {
            $messages[] = [
                'role' => $msg['role'],
                'content' => $msg['content'],
            ];
        }

        $messages[] = [
            'role' => 'user',
            'content' => $message,
        ];

        return $messages;
    }

    /**
     * @param array<int, array{role?: string, content?: string}> $history
     *
     * @return array{model: string, messages: array, temperature: float, max_tokens: int}
     */
    public function buildPayload(string $message, array $history, string $systemPrompt = ''): array
    {
        return [
            'model' => $this->model,
            'messages' => $this->buildMessages($message, $history, $systemPrompt),
            'temperature' => $this->temperature,
            'max_tokens' => $this->maxTokens,
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{response: string, model: string, usage: array}|null
     */
    public function parseCompletionResponse(array $data, string $userMessage): ?array
    {
        if (!isset($data['choices'][0]['message']['content'])) {
            return null;
        }

        $responseText = $data['choices'][0]['message']['content'];

        return [
            'response' => $responseText,
            'model' => "Perplexity {$this->model}",
            'usage' => TokenUsage::fromOpenAiUsage($data['usage'] ?? null, $userMessage, $responseText),
        ];
    }

    /**
     * @return array{response: string, model: string}
     */
    public function formatHttpError(int $httpCode, string $responseBody): array
    {
        $errorDetails = '';
        $errorData = json_decode($responseBody, true);
        if (isset($errorData['error']['message'])) {
            $errorDetails = ': ' . $errorData['error']['message'];
        }

        return [
            'response' => "Error from Perplexity API (HTTP {$httpCode}){$errorDetails}",
            'model' => 'Perplexity (Error)',
        ];
    }
}
