<?php

namespace Tests\Unit\Services;

use App\Services\OpenRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * resolveCost() is the single shared decision "real cost vs estimate" for
 * every message-save path: usage.cost from OpenRouter accounting wins when it
 * is a number (0 is a real value — the call happened and cost nothing),
 * estimateCost() is only the fallback when no cost came back.
 */
class OpenRouterServiceCostResolutionTest extends TestCase
{
    use RefreshDatabase;

    private OpenRouterService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.openrouter.api_key' => 'test-api-key']);
        $this->service = app(OpenRouterService::class);
    }

    #[Test]
    public function test_uses_openrouter_cost_when_numeric(): void
    {
        $resolved = $this->service->resolveCost([
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'cost' => 0.0123,
        ], 'some/model');

        $this->assertSame(0.0123, $resolved['cost']);
        $this->assertSame('openrouter', $resolved['cost_source']);
    }

    #[Test]
    public function test_zero_is_a_real_openrouter_cost_not_a_missing_value(): void
    {
        $resolved = $this->service->resolveCost([
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'cost' => 0,
        ], 'some/model');

        $this->assertSame(0.0, $resolved['cost']);
        $this->assertSame('openrouter', $resolved['cost_source']);
    }

    #[Test]
    public function test_estimates_when_cost_key_missing(): void
    {
        $resolved = $this->service->resolveCost([
            'prompt_tokens' => 1_000_000,
            'completion_tokens' => 500_000,
        ], 'unknown/model');

        // estimateCost() mid price $1 prompt / $2 completion per 1M tokens
        $this->assertSame(2.0, $resolved['cost']);
        $this->assertSame('estimate', $resolved['cost_source']);
    }

    #[Test]
    public function test_estimates_when_cost_is_null(): void
    {
        $resolved = $this->service->resolveCost([
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
            'cost' => null,
        ], 'unknown/model');

        $this->assertSame(0.00002, $resolved['cost']);
        $this->assertSame('estimate', $resolved['cost_source']);
    }

    #[Test]
    public function test_estimates_when_usage_is_missing_entirely(): void
    {
        $resolved = $this->service->resolveCost(null, 'unknown/model');

        $this->assertSame(0.0, $resolved['cost']);
        $this->assertSame('estimate', $resolved['cost_source']);
    }
}
