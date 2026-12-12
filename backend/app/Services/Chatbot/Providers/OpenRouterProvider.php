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

class OpenRouterProvider implements ProviderInterface
{
    private $app;
    private $apiKey;
    private $model;
    private $temperature;
    private $maxTokens;

    public function __construct(string $apiKey, string $model, float $temperature = 0.7, int $maxTokens = 2048)
    {
        $this->app = App::getInstance(true);
        $this->apiKey = $apiKey;
        $this->model = $model;
        $this->temperature = $temperature;
        $this->maxTokens = $maxTokens;
    }

    /**
     * Process a user message and generate a response using OpenRouter API.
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
            $url = 'https://openrouter.ai/api/v1/chat/completions';
            $payload = $this->buildPayload($message, $history, $systemPrompt);

            $client = new Client([
                'timeout' => 30,
                'verify' => true,
            ]);

            $response = $client->post($url, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'HTTP-Referer' => 'https://featherpanel.mythical.systems',
                    'X-Title' => 'FeatherPanel',
                ],
                'json' => $payload,
            ]);

            $httpCode = $response->getStatusCode();
            $responseBody = $response->getBody()->getContents();

            if ($httpCode !== 200) {
                $this->app->getLogger()->error("OpenRouter API HTTP error: {$httpCode} - Response: {$responseBody}");

                return $this->formatHttpError($httpCode, $responseBody);
            }

            $data = json_decode($responseBody, true);
            $parsed = is_array($data) ? $this->parseCompletionResponse($data, $message) : null;
            if ($parsed === null) {
                $this->app->getLogger()->error("OpenRouter API unexpected response: {$responseBody}");

                return [
                    'response' => 'Unexpected response from OpenRouter. Please try again.',
                    'model' => 'OpenRouter (Error)',
                ];
            }

            return $parsed;
        } catch (GuzzleException $e) {
            $this->app->getLogger()->error('OpenRouter API exception: ' . $e->getMessage());

            return [
                'response' => "Error connecting to OpenRouter: {$e->getMessage()}",
                'model' => 'OpenRouter (Error)',
            ];
        } catch (\Exception $e) {
            $this->app->getLogger()->error('OpenRouter API exception: ' . $e->getMessage());

            return [
                'response' => 'Error: ' . $e->getMessage(),
                'model' => 'OpenRouter (Error)',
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
        $modelName = $data['model'] ?? $this->model;
        if (is_array($modelName) && isset($modelName['id'])) {
            $modelName = $modelName['id'];
        }

        return [
            'response' => $responseText,
            'model' => "OpenRouter {$modelName}",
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
            'response' => "Error from OpenRouter API (HTTP {$httpCode}){$errorDetails}",
            'model' => 'OpenRouter (Error)',
        ];
    }
}
