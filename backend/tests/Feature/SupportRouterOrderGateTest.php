<?php

namespace Tests\Feature;

use App\Models\CustomerProfile;
use App\Models\Order;
use App\Services\SupportRouter\SupportRouterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GATE ก่อนซื้อ (seq 4580): the Support Router may hand a customer over to
 * Support only when that customer has at least one order. Pre-sale questions
 * (even with "เคลม/ผูกบัตรแดง" wording) must be answered by the sales flow.
 */
class SupportRouterOrderGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_customer_profile_id_is_never_eligible(): void
    {
        $service = app(SupportRouterService::class);

        $this->assertFalse($service->hasOrderForSupport(null));
    }

    public function test_customer_without_any_order_is_not_eligible(): void
    {
        $profile = CustomerProfile::factory()->create();

        $service = app(SupportRouterService::class);

        $this->assertFalse($service->hasOrderForSupport($profile->id));
    }

    public function test_customer_with_an_order_is_eligible(): void
    {
        $profile = CustomerProfile::factory()->create();
        Order::factory()->create(['customer_profile_id' => $profile->id]);

        $service = app(SupportRouterService::class);

        $this->assertTrue($service->hasOrderForSupport($profile->id));
    }
}
