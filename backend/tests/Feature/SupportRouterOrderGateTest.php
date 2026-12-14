<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Order;
use App\Services\SupportRouter\SupportRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * GATE ก่อนซื้อ: the Support Router may hand a customer over to Support only
 * when that customer has at least one order. Pre-sale questions (even with
 * "เคลม/ผูกบัตรแดง" wording) must be answered by the sales flow.
 */
class SupportRouterOrderGateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Bot, 1: CustomerProfile, 2: Conversation}
     */
    private function makeRouterContext(): array
    {
        config(['services.openrouter.api_key' => 'test-key']);

        $bot = Bot::factory()->create([
            'support_router_mode' => 'on',
            'support_router_model' => 'openai/gpt-6-luna-decisions',
        ]);

        $profile = CustomerProfile::factory()->create();

        $conversation = Conversation::factory()->create([
            'bot_id' => $bot->id,
            'customer_profile_id' => $profile->id,
        ]);

        return [$bot, $profile, $conversation];
    }

    public function test_router_skips_customers_without_any_order(): void
    {
        [$bot, , $conversation] = $this->makeRouterContext();

        // ถ้า gate หาย การยิงจะได้คะแนน 0.9/0.1 แล้ว handover → assert จะล้มทันที
        Http::fake([
            '*' => Http::response([
                'answers' => [
                    'support' => ['noul' => 0.9],
                    'buying' => ['noul' => 0.1],
                ],
            ], 200),
        ]);

        $service = app(SupportRouterService::class);

        $decision = $service->decide(
            $bot,
            'ตอนนี้ผูกบัตรแล้วแดง ทางร้านเคลมไหมครับ',
            [],
            $conversation->customer_profile_id,
        );

        $this->assertNull($decision);
        Http::assertNothingSent();
    }

    public function test_router_skips_when_customer_profile_id_is_missing(): void
    {
        [$bot] = $this->makeRouterContext();

        Http::fake([
            '*' => Http::response([
                'answers' => [
                    'support' => ['noul' => 0.9],
                    'buying' => ['noul' => 0.1],
                ],
            ], 200),
        ]);

        $service = app(SupportRouterService::class);

        $decision = $service->decide(
            $bot,
            'ตอนนี้ผูกบัตรแล้วแดง ทางร้านเคลมไหมครับ',
            [],
            null,
        );

        $this->assertNull($decision);
        Http::assertNothingSent();
    }

    public function test_router_proceeds_for_customers_with_an_order(): void
    {
        [$bot, $profile, $conversation] = $this->makeRouterContext();

        Order::factory()->create(['customer_profile_id' => $profile->id]);

        Http::fake([
            '*' => Http::response([
                'answers' => [
                    'support' => ['noul' => 0.9],
                    'buying' => ['noul' => 0.1],
                ],
            ], 200),
        ]);

        $service = app(SupportRouterService::class);

        $decision = $service->decide(
            $bot,
            'ตอนนี้ผูกบัตรแล้วแดง ทางร้านเคลมไหมครับ',
            [],
            $conversation->customer_profile_id,
        );

        $this->assertNotNull($decision);
        $this->assertSame(0.9, $decision['score']);
        $this->assertTrue($decision['handover']);
    }
}
