<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotAutoDeliveryToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_delivery_enabled_defaults_to_false(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);

        $this->assertFalse($bot->fresh()->auto_delivery_enabled);
    }

    public function test_auto_delivery_enabled_is_fillable_and_cast_to_bool(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);

        $bot->update(['auto_delivery_enabled' => true]);

        $this->assertTrue($bot->fresh()->auto_delivery_enabled);
    }

    public function test_owner_can_toggle_auto_delivery_via_api(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)->putJson("/api/bots/{$bot->id}", [
            'auto_delivery_enabled' => true,
        ]);

        $response->assertOk()->assertJsonPath('data.bot.auto_delivery_enabled', true);
        $this->assertTrue($bot->fresh()->auto_delivery_enabled);
    }
}
