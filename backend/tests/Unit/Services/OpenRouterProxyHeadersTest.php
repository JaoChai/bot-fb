<?php

namespace Tests\Unit\Services;

use App\Services\EmbeddingService;
use App\Services\FollowUp\FollowUpDecisionsService;
use App\Services\ModelCapabilityService;
use App\Services\OpenRouterCredentials;
use App\Services\OpenRouterService;
use App\Services\Streaming\StreamingResponseOrchestrator;
use App\Services\SupportRouter\SupportRouterService;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Task 3 of the OpenRouter Singapore Proxy plan: every OpenRouter call goes out
 * with OpenRouterCredentials::authHeaders() (Authorization always, X-Proxy-Secret
 * only when OPENROUTER_PROXY_SECRET is configured) and never hits a hardcoded
 * openrouter.ai URL. Without the secret configured the headers are exactly the
 * pre-proxy ones, so Railway keeps its current behavior.
 */
class OpenRouterProxyHeadersTest extends TestCase
{
    private const KEY = 'sk-or-test-key-123';

    private const SECRET = 'proxy-secret-abc';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openrouter.api_key' => self::KEY,
            'services.openrouter.base_url' => 'https://proxy.test/api/v1',
            'services.openrouter.proxy_secret' => null,
            'customer_follow_up.decisions_url' => 'https://proxy.test/api/alpha/decisions',
            'customer_follow_up.decisions_model' => 'test/decision-model',
            'customer_follow_up.http_connect_timeout_seconds' => 2,
            'customer_follow_up.decisions_timeout_seconds' => 2,
        ]);
    }

    /**
     * Case 1 — backwards compatibility: without a configured proxy secret the
     * auth headers are byte-identical to the pre-proxy headers (Railway).
     */
    public function test_auth_headers_send_authorization_only_without_proxy_secret(): void
    {
        foreach ([null, '', '   '] as $secret) {
            config(['services.openrouter.proxy_secret' => $secret]);

            $headers = (new OpenRouterCredentials)->authHeaders();

            $this->assertSame(['Authorization' => 'Bearer '.self::KEY], $headers);
        }
    }

    /**
     * Case 2 — staging through the proxy: both headers ride along.
     */
    public function test_auth_headers_attach_proxy_secret_when_configured(): void
    {
        config(['services.openrouter.proxy_secret' => self::SECRET]);

        $headers = (new OpenRouterCredentials)->authHeaders();

        $this->assertSame('Bearer '.self::KEY, $headers['Authorization']);
        $this->assertSame(self::SECRET, $headers['X-Proxy-Secret']);
        $this->assertCount(2, $headers);
    }

    /**
     * Case 3 — the Http-based services send the proxy secret and never produce
     * double slashes from a trailing-slash base_url.
     */
    public function test_http_services_send_proxy_secret_and_trim_base_url_trailing_slash(): void
    {
        config([
            'services.openrouter.base_url' => 'https://proxy.test/api/v1/',
            'services.openrouter.proxy_secret' => self::SECRET,
        ]);

        Http::fake([
            'https://proxy.test/api/v1/embeddings' => Http::response([
                'data' => [['embedding' => [0.1, 0.2]]],
            ]),
            'https://proxy.test/api/v1/models' => Http::response([
                'data' => [['id' => 'vendor/model-x', 'name' => 'Model X']],
            ]),
            'https://proxy.test/api/alpha/decisions' => Http::response([
                'answers' => [
                    'group' => ['choice' => 'G1', 'confidence' => 0.9],
                    'declined' => ['noul' => 0.1],
                ],
            ]),
            // Anything outside the three expected URLs is a bug: fail loudly.
            '*' => Http::response([], 500),
        ]);

        (new EmbeddingService(new OpenRouterCredentials))->generate('hello');

        $this->app->make(OpenRouterService::class)->listModels();

        $response = (new FollowUpDecisionsService(new OpenRouterCredentials))
            ->sort(['ลูกค้า: สวัสดีครับ'], false, false);
        $this->assertNotNull($response, 'FollowUpDecisionsService::sort() should decide on a valid response');

        $requests = array_column(Http::recorded()->all(), 0);
        $urls = array_map(fn ($request) => $request->url(), $requests);

        $this->assertContains('https://proxy.test/api/v1/embeddings', $urls);
        $this->assertContains('https://proxy.test/api/v1/models', $urls);
        $this->assertContains('https://proxy.test/api/alpha/decisions', $urls);
        $this->assertNotContains('https://proxy.test/api/v1//embeddings', $urls);
        $this->assertNotContains('https://proxy.test/api/v1//models', $urls);
        $this->assertCount(3, $requests, 'Only the three expected OpenRouter calls may go out');

        foreach ($requests as $request) {
            $this->assertTrue($request->hasHeader('X-Proxy-Secret', self::SECRET), $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.self::KEY), $request->url());
        }

        // SupportRouterService builds its pool headers through the same seam.
        config(['services.openrouter.proxy_secret' => self::SECRET]);
        $router = $this->app->make(SupportRouterService::class);
        $method = new ReflectionMethod($router, 'decisionsHeaders');
        $method->setAccessible(true);

        $headers = $method->invoke($router);

        $this->assertSame('Bearer '.self::KEY, $headers['Authorization']);
        $this->assertSame(self::SECRET, $headers['X-Proxy-Secret']);
    }

    /**
     * Case 4 — ModelCapabilityService must use services.openrouter.base_url
     * (previously hardcoded to openrouter.ai) with the proxy secret attached.
     */
    public function test_model_capability_service_fetches_models_from_configured_base_url(): void
    {
        config([
            'services.openrouter.base_url' => 'https://proxy.test/api/v1',
            'services.openrouter.proxy_secret' => self::SECRET,
        ]);

        Http::fake([
            'https://proxy.test/api/v1/models' => Http::response([
                'data' => [
                    [
                        'id' => 'vendor/model-x',
                        'name' => 'Model X',
                        'description' => 'test model',
                        'context_length' => 8192,
                        'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
                        'pricing' => ['prompt' => '0.1', 'completion' => '0.2'],
                    ],
                ],
            ]),
            'https://openrouter.ai/*' => Http::response([], 500),
        ]);

        $result = $this->app->make(ModelCapabilityService::class)->warmAllModelsCache();

        $this->assertSame('api', $result['source']);
        Http::assertSent(fn ($request) => $request->url() === 'https://proxy.test/api/v1/models');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'openrouter.ai'));
        Http::assertSent(fn ($request) => $request->hasHeader('X-Proxy-Secret', self::SECRET));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.self::KEY));
    }

    /**
     * Case 5 — the Guzzle streaming request goes to the trimmed base_url with
     * authHeaders() merged into its headers.
     */
    public function test_streaming_orchestrator_trims_base_url_and_sends_auth_headers(): void
    {
        config([
            'services.openrouter.base_url' => 'https://proxy.test/api/v1/',
            'services.openrouter.proxy_secret' => self::SECRET,
        ]);

        $orchestrator = $this->app->make(StreamingResponseOrchestrator::class);

        $property = new ReflectionProperty($orchestrator, 'openRouterBaseUrl');
        $property->setAccessible(true);
        $this->assertSame('https://proxy.test/api/v1', $property->getValue($orchestrator));

        $method = new ReflectionMethod($orchestrator, 'streamHeaders');
        $method->setAccessible(true);

        $headers = $method->invoke($orchestrator);

        $this->assertSame('Bearer '.self::KEY, $headers['Authorization']);
        $this->assertSame(self::SECRET, $headers['X-Proxy-Secret']);
        $this->assertSame('application/json', $headers['Content-Type']);
    }
}
