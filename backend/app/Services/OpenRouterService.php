<?php

namespace App\Services;

use App\Exceptions\OpenRouterException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenRouterService
{
    /** timeout ของ probe กุญแจ (GET /key) หน่วยวินาที — spec การ์ด t_44675510 กำหนด 10 วิ */
    private const KEY_PROBE_TIMEOUT_SECONDS = 10;

    protected string $baseUrl;

    protected string $siteUrl;

    protected string $siteName;

    protected int $timeout;

    protected int $maxTokens;

    public function __construct(
        private ModelCapabilityService $modelCapability,
        private OpenRouterCredentials $credentials,
    ) {
        $this->baseUrl = rtrim(config_string('services.openrouter.base_url', 'https://openrouter.ai/api/v1'), '/');
        $this->siteUrl = config_string('services.openrouter.site_url', config_string('app.url'));
        $this->siteName = config_string('services.openrouter.site_name', config_string('app.name', 'BotFacebook'));
        $this->timeout = config_int('services.openrouter.timeout', 60);
        $this->maxTokens = config_int('services.openrouter.max_tokens', 4096);
    }

    /**
     * Send a chat completion request to OpenRouter.
     *
     * @param  array  $messages  Chat messages
     * @param  string|null  $model  Model ID (e.g., 'openai/gpt-4o-mini')
     * @param  float|null  $temperature  Sampling temperature
     * @param  int|null  $maxTokens  Maximum tokens in response
     * @param  bool  $useFallback  Whether to try fallback model on failure
     * @param  string|null  $fallbackModelOverride  Override fallback model (from bot settings)
     * @param  int|null  $timeout  Request timeout in seconds (null uses default)
     * @param  array|null  $reasoning  Reasoning config for o1/deepseek-r1 models: ['effort' => 'low'|'medium'|'high']
     * @param  array|null  $responseFormat  Response format config: ['type' => 'json_object'] for structured JSON output
     */
    public function chat(
        array $messages,
        ?string $model = null,
        ?float $temperature = null,
        ?int $maxTokens = null,
        bool $useFallback = true,
        ?string $fallbackModelOverride = null,
        ?int $timeout = null,
        ?array $reasoning = null,
        ?array $responseFormat = null,
        ?ReplyPhaseTimingCollector $timing = null
    ): array {
        // Model comes ONLY from caller (Connection Settings form) — no config substitution.
        // OpenRouterException (not InvalidArgumentException) so webhook paths reply with a
        // friendly error message instead of failing the job into retries.
        if (! $model) {
            throw new OpenRouterException('Chat model is required — set it in Connection Settings', 400);
        }

        $temperature = $temperature ?? 0.7;
        $maxTokens = $maxTokens ?? $this->maxTokens;
        // Fallback model comes ONLY from bot settings (Connection Settings form) — no config substitution
        $fallbackModel = $fallbackModelOverride;
        $requestTimeout = $timeout ?? $this->timeout;

        $primaryStart = $timing?->nowMs();

        try {
            // Build payload with native fallback support (OpenRouter Best Practice)
            $payload = [
                'messages' => $messages,
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
                // Enable detailed usage tracking (OpenRouter Best Practice)
                'usage' => [
                    'include' => true,
                ],
            ];

            // Use models array for server-side fallback (faster than client-side retry)
            if ($useFallback && $fallbackModel && $model !== $fallbackModel) {
                $payload['models'] = [$model, $fallbackModel];
                Log::debug('Using native fallback', ['primary' => $model, 'fallback' => $fallbackModel]);
            } else {
                $payload['model'] = $model;
            }

            // Use ModelCapabilityService for dynamic capability checks
            $capService = app(ModelCapabilityService::class);

            // ส่ง reasoning เฉพาะเมื่อ caller ขอ (bot setting / intent) และโมเดลรองรับ
            // caller ที่ไม่ขอ = ไม่ส่ง param เลย ให้โมเดลใช้ default ของตัวเอง: effort ที่เราเติมให้เอง
            // ถูกคิดรวมใน max_tokens จน helper ที่ตั้ง token ต่ำ (plugin 256, order 300) ได้ JSON ขาดกลางทาง
            // ข้อจำกัด: payload เดียวใช้ร่วมทั้ง models[] — native fallback จึงได้ reasoning เดียวกับ primary
            // (OpenRouter ignore param ที่โมเดลไม่รองรับ; ส่วน client-side fallback ด้านล่างส่ง reasoning:null แยกแล้ว)
            // effort "none" (งานเบื้องหลัง) ส่งเฉพาะโมเดลที่ปิด reasoning ได้ — โมเดล mandatory ตอบ 400
            // ข้อจำกัดเดิม: ถ้า OpenRouter ถอยไป native fallback ที่ปิดไม่ได้ (เช่น glm) request นั้น fail
            $reasoningOffBlocked = ($reasoning['effort'] ?? null) === 'none' && ! $capService->supportsReasoningOff($model);
            if ($reasoning !== null && ! $reasoningOffBlocked && $capService->supportsReasoning($model)) {
                $payload['reasoning'] = $reasoning;
                Log::debug('Using reasoning mode', ['model' => $model, 'reasoning' => $payload['reasoning']]);
            }

            // Add response_format for structured output (JSON mode)
            if ($responseFormat !== null && $capService->supportsStructuredOutput($model)) {
                $payload['response_format'] = $responseFormat;
                Log::debug('Using structured output', ['model' => $model, 'format' => $responseFormat]);
            }

            // Add provider preferences for routing optimization (OpenRouter Best Practice)
            $providerPrefs = $this->buildProviderPreferences();
            if (! empty($providerPrefs)) {
                $payload['provider'] = $providerPrefs;
            }

            $response = $this->client($requestTimeout)->post('/chat/completions', $payload);

            if ($response->failed()) {
                $error = $response->json('error.message', 'Unknown error');

                Log::warning('OpenRouter API failed', [
                    'model' => $model,
                    'status' => $response->status(),
                    'error' => $error,
                ]);

                throw new OpenRouterException("OpenRouter API error: {$error}", $response->status());
            }

            $data = $response->json();

            $timing?->addMs('primary_ms', $timing->nowMs() - $primaryStart);

            return $this->parseResponse($data, $model);
        } catch (OpenRouterException $e) {
            $timing?->addMs('primary_ms', $timing->nowMs() - $primaryStart);

            throw $e;
        } catch (\Exception $e) {
            $timing?->addMs('primary_ms', $timing->nowMs() - $primaryStart);

            // A read-timeout on the primary model raises ConnectionException and aborts the
            // request client-side — before OpenRouter's server-side `models` fallback can
            // engage (that only triggers on provider errors, not slow generation). So try the
            // fallback model directly here. useFallback:false + no fallbackOverride means the
            // fallback attempt has no fallback of its own and cannot recurse.
            if ($e instanceof ConnectionException && $fallbackModel && $model !== $fallbackModel) {
                Log::warning('Primary model timed out — falling back client-side', [
                    'primary' => $model,
                    'fallback' => $fallbackModel,
                ]);

                $fallbackStart = $timing?->nowMs();
                try {
                    return $this->chat(
                        $messages,
                        $fallbackModel,
                        $temperature,
                        $maxTokens,
                        useFallback: false,
                        fallbackModelOverride: null,
                        timeout: config('services.openrouter.timeout', 45), // fast escape — ไม่ inherit high 90s
                        reasoning: null, // fallback ใช้ default effort ของตัวเอง ไม่รับ high มา (กัน worst-case + กัน gemini-2.5 ได้ high)
                        responseFormat: $responseFormat,
                    );
                } finally {
                    // Wave 2: fallback time is recorded even when the fallback
                    // itself fails — the 90+45s worst case must still reach the
                    // report instead of vanishing.
                    $timing?->addMs('fallback_ms', $timing->nowMs() - $fallbackStart);
                }
            }

            Log::error('OpenRouter request failed', [
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            throw new OpenRouterException("OpenRouter request failed: {$e->getMessage()}", 500, $e);
        }
    }

    /**
     * Simple chat method that returns just the response content.
     */
    public function chatSimple(
        array $messages,
        ?string $model = null,
        ?float $temperature = null
    ): string {
        $result = $this->chat($messages, $model, $temperature);

        return $result['content'];
    }

    /**
     * Outage recovery probe (การ์ด t_44675510): กุญแจที่ตั้งไว้ใช้ได้อีกแล้วหรือยัง?
     * GET {base_url}/key ด้วยกุญแจปัจจุบัน — HTTP 200 = ใช้ได้ หมดอายุ/timeout/สถานะอื่น
     * (401/403/5xx) = ยังไม่ฟื้น ล้มด้วยทุกกรณี ไม่โยน exception
     */
    public function keyWorks(): bool
    {
        try {
            return $this->client(self::KEY_PROBE_TIMEOUT_SECONDS)->get('/key')->status() === 200;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Send a chat completion request with tools (function calling).
     *
     * Used for agentic mode where AI can decide to call tools.
     *
     * @param  array  $messages  Chat messages
     * @param  array  $tools  Tool definitions in OpenAI format
     * @param  string|null  $model  Model ID
     * @param  float|null  $temperature  Sampling temperature
     * @param  int|null  $maxTokens  Maximum tokens in response
     * @param  string  $toolChoice  Tool calling behavior: 'auto', 'none', 'required'
     * @param  bool  $useFallback  Whether to try fallback model on failure
     * @param  string|null  $fallbackModelOverride  Override fallback model
     * @return array Response with possible tool_calls
     */
    public function chatWithTools(
        array $messages,
        array $tools,
        ?string $model = null,
        ?float $temperature = null,
        ?int $maxTokens = null,
        string $toolChoice = 'auto',
        bool $useFallback = true,
        ?string $fallbackModelOverride = null,
        ?int $timeout = null
    ): array {
        // Model comes ONLY from caller (Connection Settings form) — no config substitution.
        // OpenRouterException (not InvalidArgumentException) so webhook paths reply with a
        // friendly error message instead of failing the job into retries.
        if (! $model) {
            throw new OpenRouterException('Chat model is required — set it in Connection Settings', 400);
        }

        $temperature = $temperature ?? 0.7;
        $maxTokens = $maxTokens ?? $this->maxTokens;
        // Fallback model comes ONLY from bot settings (Connection Settings form) — no config substitution
        $fallbackModel = $fallbackModelOverride;
        $requestTimeout = $timeout ?? $this->timeout;

        try {
            // Build payload with native fallback support (OpenRouter Best Practice)
            $payload = [
                'messages' => $messages,
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
                // Enable detailed usage tracking (OpenRouter Best Practice)
                'usage' => [
                    'include' => true,
                ],
            ];

            // Use models array for server-side fallback
            if ($useFallback && $fallbackModel && $model !== $fallbackModel) {
                $payload['models'] = [$model, $fallbackModel];
                Log::debug('Using native fallback for tools', ['primary' => $model, 'fallback' => $fallbackModel]);
            } else {
                $payload['model'] = $model;
            }

            // Add tools if provided
            if (! empty($tools)) {
                $payload['tools'] = $tools;
                $payload['tool_choice'] = $toolChoice;
            }

            // Add provider preferences for routing optimization (OpenRouter Best Practice)
            $providerPrefs = $this->buildProviderPreferences();
            if (! empty($providerPrefs)) {
                $payload['provider'] = $providerPrefs;
            }

            $response = $this->client($requestTimeout)->post('/chat/completions', $payload);

            if ($response->failed()) {
                $error = $response->json('error.message', 'Unknown error');

                Log::warning('OpenRouter API with tools failed', [
                    'model' => $model,
                    'status' => $response->status(),
                    'error' => $error,
                ]);

                throw new OpenRouterException("OpenRouter API error: {$error}", $response->status());
            }

            $data = $response->json();

            return $this->parseToolResponse($data, $model);
        } catch (OpenRouterException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('OpenRouter request with tools failed', [
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            throw new OpenRouterException("OpenRouter request failed: {$e->getMessage()}", 500, $e);
        }
    }

    /**
     * Generate a bot response with system prompt and conversation history.
     *
     * @param  string  $userMessage  The user's message
     * @param  string|null  $systemPrompt  System prompt for the bot
     * @param  array  $conversationHistory  Previous messages
     * @param  string|null  $model  Primary model to use
     * @param  string|null  $fallbackModel  Fallback model if primary fails
     * @param  float|null  $temperature  Sampling temperature
     * @param  int|null  $maxTokens  Maximum tokens in response
     * @param  array|null  $reasoning  Reasoning config: ['effort' => 'low'|'medium'|'high'] (null = model default)
     * @param  int|null  $timeout  Request timeout in seconds (null uses default)
     */
    public function generateBotResponse(
        string $userMessage,
        ?string $systemPrompt = null,
        array $conversationHistory = [],
        ?string $model = null,
        ?string $fallbackModel = null,
        ?float $temperature = null,
        ?int $maxTokens = null,
        ?array $reasoning = null,
        ?int $timeout = null,
        ?ReplyPhaseTimingCollector $timing = null
    ): array {
        $messages = [];

        // Add system prompt if provided
        if ($systemPrompt) {
            $messages[] = [
                'role' => 'system',
                'content' => $systemPrompt,
            ];
        }

        // Add conversation history
        foreach ($conversationHistory as $msg) {
            $messages[] = [
                'role' => $msg['sender'] === 'user' ? 'user' : 'assistant',
                'content' => $msg['content'],
            ];
        }

        // Add current user message
        $messages[] = [
            'role' => 'user',
            'content' => $userMessage,
        ];

        return $this->chat($messages, $model, $temperature, $maxTokens, true, $fallbackModel, $timeout, $reasoning, timing: $timing);
    }

    /**
     * List available models from OpenRouter.
     */
    public function listModels(): array
    {
        $response = $this->client()->get('/models');

        if ($response->failed()) {
            throw new OpenRouterException('Failed to fetch models', $response->status());
        }

        return $response->json('data', []);
    }

    /**
     * Get model information.
     */
    public function getModel(string $modelId): ?array
    {
        $models = $this->listModels();

        foreach ($models as $model) {
            if ($model['id'] === $modelId) {
                return $model;
            }
        }

        return null;
    }

    /**
     * Estimate cost based on token usage.
     */
    public function estimateCost(int $promptTokens, int $completionTokens, ?string $model = null): float
    {
        // Pricing per 1M tokens (approximate, check OpenRouter for current prices)
        $pricing = [
            'anthropic/claude-3.5-sonnet' => ['prompt' => 3.00, 'completion' => 15.00],
            'anthropic/claude-3-opus' => ['prompt' => 15.00, 'completion' => 75.00],
            'openai/gpt-4o' => ['prompt' => 2.50, 'completion' => 10.00],
            'openai/gpt-4o-mini' => ['prompt' => 0.15, 'completion' => 0.60],
            'meta-llama/llama-3.1-70b-instruct' => ['prompt' => 0.52, 'completion' => 0.75],
        ];

        $modelPricing = $pricing[$model] ?? ['prompt' => 1.00, 'completion' => 2.00];

        $promptCost = ($promptTokens / 1_000_000) * $modelPricing['prompt'];
        $completionCost = ($completionTokens / 1_000_000) * $modelPricing['completion'];

        return round($promptCost + $completionCost, 6);
    }

    /**
     * Real cost from OpenRouter usage accounting when present, estimate as
     * fallback.
     *
     * usage.cost is a number only when OpenRouter returned accounting data
     * (all request builders here send usage.include = true). 0 is a REAL
     * value — the call happened and cost nothing — so only a missing or
     * non-numeric cost falls back to estimateCost(). Callers record
     * cost_source on the message row so the number can be audited later.
     *
     * @param  array<string, mixed>|null  $usage
     * @return array{cost: float, cost_source: string}
     */
    public function resolveCost(?array $usage, ?string $model = null): array
    {
        $cost = $usage['cost'] ?? null;

        if (is_numeric($cost)) {
            return ['cost' => (float) $cost, 'cost_source' => 'openrouter'];
        }

        return [
            'cost' => $this->estimateCost(
                (int) ($usage['prompt_tokens'] ?? 0),
                (int) ($usage['completion_tokens'] ?? 0),
                $model
            ),
            'cost_source' => 'estimate',
        ];
    }

    /**
     * Send a chat completion request with vision/image analysis support.
     *
     * @param  array  $messages  Chat messages (can include multimodal content)
     * @param  array  $imageUrls  Array of image URLs to analyze
     * @param  string|null  $model  Model ID (must be vision-capable)
     * @param  float|null  $temperature  Sampling temperature
     * @param  int|null  $maxTokens  Maximum tokens in response
     * @param  bool  $useFallback  Whether to try fallback model on failure
     * @param  string|null  $fallbackModelOverride  Override fallback model (must be vision-capable)
     * @return array Response with content and usage
     */
    public function chatWithVision(
        array $messages,
        array $imageUrls,
        ?string $model = null,
        ?float $temperature = null,
        ?int $maxTokens = null,
        bool $useFallback = true,
        ?string $fallbackModelOverride = null,
        ?array $responseFormat = null
    ): array {
        if (! $model) {
            throw new \InvalidArgumentException('Vision model is required');
        }

        $temperature = $temperature ?? 0.7;
        $maxTokens = $maxTokens ?? $this->maxTokens;
        $fallbackModel = $fallbackModelOverride;

        // Build multimodal messages
        $visionMessages = $this->buildVisionMessages($messages, $imageUrls);

        try {
            // Build payload with native fallback support (OpenRouter Best Practice)
            $payload = [
                'messages' => $visionMessages,
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
                // Enable detailed usage tracking (OpenRouter Best Practice)
                'usage' => [
                    'include' => true,
                ],
            ];

            // Add response_format for structured output (JSON mode) — same contract as chat():
            // gate on model capability here so callers don't have to know about support
            if ($responseFormat !== null && app(ModelCapabilityService::class)->supportsStructuredOutput($model)) {
                $payload['response_format'] = $responseFormat;
                Log::debug('Using structured output for vision', ['model' => $model]);
            }

            // Use models array for server-side fallback
            if ($useFallback && $fallbackModel && $model !== $fallbackModel) {
                $payload['models'] = [$model, $fallbackModel];
                Log::debug('Using native fallback for vision', ['primary' => $model, 'fallback' => $fallbackModel]);
            } else {
                $payload['model'] = $model;
            }

            // Add provider preferences for routing optimization (OpenRouter Best Practice)
            $providerPrefs = $this->buildProviderPreferences();
            if (! empty($providerPrefs)) {
                $payload['provider'] = $providerPrefs;
            }

            $response = $this->client()->post('/chat/completions', $payload);

            if ($response->failed()) {
                $error = $response->json('error.message', 'Unknown error');

                Log::warning('OpenRouter Vision API failed', [
                    'model' => $model,
                    'status' => $response->status(),
                    'error' => $error,
                ]);

                throw new OpenRouterException("OpenRouter Vision API error: {$error}", $response->status());
            }

            $data = $response->json();

            return $this->parseResponse($data, $model);
        } catch (OpenRouterException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('OpenRouter Vision request failed', [
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            throw new OpenRouterException("OpenRouter Vision request failed: {$e->getMessage()}", 500, $e);
        }
    }

    /**
     * Build multimodal messages with image URLs for vision models.
     *
     * Attaches image URLs only to the last user message to avoid token waste.
     * Format follows OpenRouter/OpenAI vision API spec.
     *
     * @param  array  $messages  Original messages
     * @param  array  $imageUrls  Array of image URLs
     * @return array Multimodal messages
     */
    protected function buildVisionMessages(array $messages, array $imageUrls): array
    {
        if (empty($imageUrls)) {
            return $messages;
        }

        // Find index of last user message with string content
        $lastUserIndex = null;
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]['role'] === 'user' && is_string($messages[$i]['content'])) {
                $lastUserIndex = $i;
                break;
            }
        }

        if ($lastUserIndex === null) {
            return $messages;
        }

        $visionMessages = [];

        foreach ($messages as $index => $message) {
            if ($index === $lastUserIndex) {
                // Convert only the last user message to multimodal format
                $content = [
                    ['type' => 'text', 'text' => $message['content']],
                ];

                foreach ($imageUrls as $imageUrl) {
                    $content[] = [
                        'type' => 'image_url',
                        'image_url' => ['url' => $imageUrl],
                    ];
                }

                $visionMessages[] = [
                    'role' => 'user',
                    'content' => $content,
                ];
            } else {
                // Keep all other messages as-is
                $visionMessages[] = $message;
            }
        }

        return $visionMessages;
    }

    /**
     * Check if a model supports vision/image analysis.
     *
     * This method delegates to ModelCapabilityService which:
     * 1. Checks cache first (24hr TTL)
     * 2. Queries OpenRouter API if not cached
     * 3. Falls back to config (llm-models.php)
     * 4. Uses pattern-based detection as last resort
     *
     * @param  string  $model  Model ID
     * @return bool Whether the model supports vision
     */
    public function supportsVision(string $model): bool
    {
        return $this->modelCapability->supportsVision($model);
    }

    /**
     * Check if a model supports reasoning.
     * Delegates to ModelCapabilityService for dynamic resolution.
     */
    public function supportsReasoning(string $model): bool
    {
        return $this->modelCapability->supportsReasoning($model);
    }

    /**
     * Check if a model supports structured output (JSON mode).
     * Delegates to ModelCapabilityService for dynamic resolution.
     */
    public function supportsStructuredOutput(string $model): bool
    {
        return $this->modelCapability->supportsStructuredOutput($model);
    }

    /**
     * Check if a model has mandatory reasoning (cannot be disabled).
     * Delegates to ModelCapabilityService for dynamic resolution.
     */
    public function isMandatoryReasoning(string $model): bool
    {
        return $this->modelCapability->isMandatoryReasoning($model);
    }

    /**
     * Check if the service is properly configured.
     */
    public function isConfigured(): bool
    {
        return $this->credentials->isConfigured();
    }

    /**
     * Test the API connection.
     */
    public function testConnection(): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $response = $this->chat([
                ['role' => 'user', 'content' => 'Say "OK" if you can read this.'],
            ], 'openai/gpt-4o-mini', 0, 10, false);

            return ! empty($response['content']);
        } catch (\Exception $e) {
            Log::warning('OpenRouter connection test failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Parse OpenRouter API response with enhanced usage tracking.
     *
     * Extracts standard response fields plus OpenRouter-specific usage details:
     * - cached_tokens: Tokens read from prompt cache (cheaper pricing)
     * - reasoning_tokens: Tokens used for reasoning (o1, deepseek-r1)
     * - cost: Actual cost charged by OpenRouter
     *
     * @param  array  $data  Raw API response
     * @param  string  $requestedModel  The model that was requested
     * @return array Parsed response with enhanced usage data
     */
    protected function parseResponse(array $data, string $requestedModel): array
    {
        $usage = $data['usage'] ?? [];
        $promptDetails = $usage['prompt_tokens_details'] ?? [];
        $completionDetails = $usage['completion_tokens_details'] ?? [];
        $message = $data['choices'][0]['message'] ?? [];

        return [
            'content' => $message['content'] ?? '',
            // Reasoning content from o1/deepseek-r1 models (OpenRouter Best Practice)
            'reasoning' => $message['reasoning'] ?? null,
            'model' => $data['model'] ?? $requestedModel,
            'usage' => [
                'prompt_tokens' => $usage['prompt_tokens'] ?? 0,
                'completion_tokens' => $usage['completion_tokens'] ?? 0,
                'total_tokens' => $usage['total_tokens'] ?? 0,
                // Enhanced usage tracking (OpenRouter Best Practice)
                'cached_tokens' => $promptDetails['cached_tokens'] ?? 0,
                'reasoning_tokens' => $completionDetails['reasoning_tokens'] ?? 0,
                'cost' => $usage['cost'] ?? null,
            ],
            'id' => $data['id'] ?? null,
            'finish_reason' => $data['choices'][0]['finish_reason'] ?? null,
        ];
    }

    /**
     * Parse OpenRouter API response for tool calls.
     *
     * Similar to parseResponse() but includes tool_calls field.
     *
     * @param  array  $data  Raw API response
     * @param  string  $requestedModel  The model that was requested
     * @return array Parsed response with tool calls
     */
    protected function parseToolResponse(array $data, string $requestedModel): array
    {
        $response = $this->parseResponse($data, $requestedModel);

        $choice = $data['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $finishReason = $choice['finish_reason'] ?? 'stop';

        $response['tool_calls'] = null;

        // Include tool calls if present
        if ($finishReason === 'tool_calls' && isset($message['tool_calls'])) {
            $response['tool_calls'] = $message['tool_calls'];
        }

        return $response;
    }

    /**
     * Build provider preferences for OpenRouter routing optimization.
     *
     * Returns preferences for:
     * - preferred_max_latency: Max acceptable latency in seconds
     * - preferred_min_throughput: Min tokens per second
     * - data_collection: 'allow' or 'deny' for model providers
     *
     * @return array Provider preferences (empty if none configured)
     */
    protected function buildProviderPreferences(): array
    {
        $config = config('services.openrouter.provider_preferences', []);
        $provider = [];

        if (! empty($config['preferred_max_latency'])) {
            $provider['preferred_max_latency'] = (int) $config['preferred_max_latency'];
        }

        if (! empty($config['preferred_min_throughput'])) {
            $provider['preferred_min_throughput'] = (int) $config['preferred_min_throughput'];
        }

        if (! empty($config['data_collection'])) {
            $provider['data_collection'] = $config['data_collection'];
        }

        return $provider;
    }

    /**
     * Get configured HTTP client.
     *
     * @param  int|null  $timeout  Request timeout in seconds (null uses default)
     */
    protected function client(?int $timeout = null): PendingRequest
    {
        $requestTimeout = $timeout ?? $this->timeout;

        return Http::baseUrl($this->baseUrl)
            ->withHeaders(array_merge($this->credentials->authHeaders(), [
                'HTTP-Referer' => $this->siteUrl,
                'X-Title' => $this->siteName,
            ]))
            ->timeout($requestTimeout)
            ->retry(3, function (int $attempt) {
                return $attempt * 200;
            }, throw: false, when: function (\Throwable $e, $request) {
                // Deliberately NOT retrying ConnectionException (read-timeout): a slow model
                // just times out again, burning another full timeout window before the
                // client-side fallback in chat() can switch to a faster model. Only retry
                // fast, transient provider errors (rate-limit / 5xx).
                if ($e instanceof RequestException) {
                    $status = $e->response?->status();

                    return $status === 429 || ($status !== null && $status >= 500);
                }

                return false;
            })
            ->acceptJson();
    }
}
