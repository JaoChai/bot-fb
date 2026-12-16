<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotUtilityModelApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_set_utility_model_via_api(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)->putJson("/api/bots/{$bot->id}", [
            'utility_model' => 'anthropic/claude-3-haiku',
        ]);

        $response->assertOk()->assertJsonPath('data.bot.utility_model', 'anthropic/claude-3-haiku');
        $this->assertSame('anthropic/claude-3-haiku', $bot->fresh()->utility_model);
    }

    public function test_bot_resource_returns_utility_model_field(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create([
            'user_id' => $user->id,
            'utility_model' => 'anthropic/claude-3-haiku',
        ]);

        $response = $this->actingAs($user)->getJson("/api/bots/{$bot->id}");

        $response->assertOk()->assertJsonPath('data.utility_model', 'anthropic/claude-3-haiku');
    }

    public function test_gemini_decision_models_are_rejected_in_every_chat_field(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);

        $decisionsModels = [
            'google/gemini-decision-2',
            '~google/gemini-decision-latest',
            'openai/gpt-6-luna-decisions',
        ];

        foreach (['primary_chat_model', 'fallback_chat_model', 'utility_model'] as $field) {
            foreach ($decisionsModels as $model) {
                $response = $this->actingAs($user)->putJson("/api/bots/{$bot->id}", [
                    $field => $model,
                ]);

                $response->assertStatus(422)->assertJsonValidationErrors([$field]);
            }
        }
    }

    public function test_utility_model_still_accepts_chat_alias(): void
    {
        $user = User::factory()->owner()->create();
        $bot = Bot::factory()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user)->putJson("/api/bots/{$bot->id}", [
            'utility_model' => '~openai/gpt-luna-latest',
        ]);

        $response->assertOk()->assertJsonPath('data.bot.utility_model', '~openai/gpt-luna-latest');
        $this->assertSame('~openai/gpt-luna-latest', $bot->fresh()->utility_model);
    }
}
