<?php

namespace Tests\Feature;

use App\Models\Bot;
use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Flow;
use App\Models\KnowledgeBase;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ทดสอบการเข้าถึงและแก้ไขข้ามเจ้าของด้วย id โดยตรง (ทั้งอ่านและเขียน)
 * ครอบ 5 กลุ่ม: ลูกค้า (VIP), ออเดอร์, ฐานความรู้, flows, บทสนทนา
 * หน้าที่ของเทสต์: ปฏิเสธสิทธิ์ (403/404) และยืนยันว่าข้อมูลในฐานไม่ถูกแตะ
 * (flows เคสอ่าน list ข้ามเจ้าของมีอยู่แล้วที่ FlowApiTest::test_cannot_list_flows_for_other_user_bot)
 */
class CrossOwnerAccessTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected User $otherOwner;

    protected Bot $myBot;

    protected Bot $otherBot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        $this->otherOwner = User::factory()->owner()->create();
        $this->myBot = Bot::factory()->create(['user_id' => $this->owner->id]);
        $this->otherBot = Bot::factory()->create(['user_id' => $this->otherOwner->id]);
    }

    // ---------- ลูกค้า (VIP customers) ----------

    public function test_cannot_list_vip_customers_of_other_owner_bot(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson("/api/bots/{$this->otherBot->id}/vip/customers");

        $response->assertForbidden();
    }

    public function test_cannot_promote_or_revoke_customer_of_other_owner_bot(): void
    {
        $profile = CustomerProfile::factory()->create();
        $conversation = Conversation::factory()->create([
            'bot_id' => $this->otherBot->id,
            'customer_profile_id' => $profile->id,
            'memory_notes' => [[
                'id' => '00000000-0000-0000-0000-000000000001',
                'content' => 'original note',
                'type' => 'memory',
                'source' => 'vip_auto',
                'created_by' => null,
                'created_at' => now()->toISOString(),
                'updated_at' => now()->toISOString(),
            ]],
        ]);

        $promote = $this->actingAs($this->owner)->postJson(
            "/api/bots/{$this->otherBot->id}/vip/customers/{$profile->id}/promote",
            ['content' => 'Hacked VIP note']
        );
        $promote->assertForbidden();

        $revoke = $this->actingAs($this->owner)->postJson(
            "/api/bots/{$this->otherBot->id}/vip/customers/{$profile->id}/revoke"
        );
        $revoke->assertForbidden();

        // โน้ต VIP ในบทสนทนาต้องคงเดิมทั้งก้อน
        $this->assertEquals(
            $conversation->memory_notes,
            $conversation->fresh()->memory_notes
        );
    }

    // ---------- ออเดอร์ ----------

    public function test_cannot_view_other_owner_order_and_index_excludes_it(): void
    {
        $otherOrder = Order::factory()->create(['bot_id' => $this->otherBot->id]);
        Order::factory()->create(['bot_id' => $this->myBot->id]);

        $show = $this->actingAs($this->owner)->getJson("/api/orders/{$otherOrder->id}");
        $show->assertNotFound()->assertJsonMissing(['id' => $otherOrder->id]);

        $index = $this->actingAs($this->owner)->getJson('/api/orders');
        $index->assertOk()->assertJsonMissing(['id' => $otherOrder->id]);
    }

    public function test_cannot_update_other_owner_order(): void
    {
        $otherOrder = Order::factory()->create([
            'bot_id' => $this->otherBot->id,
            'status' => 'completed',
        ]);

        $response = $this->actingAs($this->owner)->putJson("/api/orders/{$otherOrder->id}", [
            'status' => 'refunded',
            'notes' => 'Hacked note',
        ]);
        $response->assertNotFound();

        $this->assertDatabaseHas('orders', [
            'id' => $otherOrder->id,
            'status' => 'completed',
            'notes' => null,
        ]);
    }

    // ---------- ฐานความรู้ ----------

    public function test_cannot_view_search_update_or_delete_other_owner_knowledge_base(): void
    {
        $kb = KnowledgeBase::create([
            'user_id' => $this->otherOwner->id,
            'name' => 'Secret KB',
        ]);

        $show = $this->actingAs($this->owner)->getJson("/api/knowledge-bases/{$kb->id}");
        $show->assertForbidden()->assertJsonMissing(['name' => 'Secret KB']);

        $search = $this->actingAs($this->owner)->postJson("/api/knowledge-bases/{$kb->id}/search", [
            'query' => 'anything',
        ]);
        $search->assertForbidden();

        $update = $this->actingAs($this->owner)->putJson("/api/knowledge-bases/{$kb->id}", [
            'name' => 'Hacked KB',
        ]);
        $update->assertForbidden();

        $delete = $this->actingAs($this->owner)->deleteJson("/api/knowledge-bases/{$kb->id}");
        $delete->assertForbidden();

        $this->assertDatabaseHas('knowledge_bases', ['id' => $kb->id, 'name' => 'Secret KB']);
    }

    // ---------- Flows (เขียน — เคสอ่าน list มีอยู่แล้วใน FlowApiTest) ----------

    public function test_cannot_create_update_or_delete_flow_of_other_owner_bot(): void
    {
        $flow = Flow::factory()->create([
            'bot_id' => $this->otherBot->id,
            'name' => 'Secret Flow',
        ]);

        $store = $this->actingAs($this->owner)->postJson("/api/bots/{$this->otherBot->id}/flows", [
            'name' => 'Hacked Flow',
            'system_prompt' => 'Hacked prompt',
        ]);
        $store->assertForbidden();

        $update = $this->actingAs($this->owner)->putJson(
            "/api/bots/{$this->otherBot->id}/flows/{$flow->id}",
            ['name' => 'Hacked Flow']
        );
        $update->assertForbidden();

        $delete = $this->actingAs($this->owner)->deleteJson(
            "/api/bots/{$this->otherBot->id}/flows/{$flow->id}"
        );
        $delete->assertForbidden();

        $this->assertDatabaseHas('flows', ['id' => $flow->id, 'name' => 'Secret Flow']);
    }

    // ---------- บทสนทนา ----------

    public function test_cannot_view_or_close_other_owner_conversation(): void
    {
        $conversation = Conversation::factory()->create([
            'bot_id' => $this->otherBot->id,
            'status' => 'active',
        ]);

        $index = $this->actingAs($this->owner)->getJson(
            "/api/bots/{$this->otherBot->id}/conversations"
        );
        $index->assertForbidden();

        $show = $this->actingAs($this->owner)->getJson(
            "/api/bots/{$this->otherBot->id}/conversations/{$conversation->id}"
        );
        $show->assertForbidden()
            ->assertJsonMissing(['external_customer_id' => $conversation->external_customer_id]);

        $close = $this->actingAs($this->owner)->postJson(
            "/api/bots/{$this->otherBot->id}/conversations/{$conversation->id}/close"
        );
        $close->assertForbidden();

        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'status' => 'active',
        ]);
    }
}
