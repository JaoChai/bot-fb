<?php

namespace Tests\Feature\FollowUp;

use App\Jobs\ProcessCustomerFollowUps;
use App\Models\Bot;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowPlugin;
use App\Models\User;
use App\Services\FollowUp\FollowUpReservationService;
use App\Services\FollowUp\FollowUpSalesProjector;
use App\Services\FollowUp\FollowUpTelegramService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ล็อกกันสแกนซ้อนขณะ "ทำงานจริง" ของ ProcessCustomerFollowUps (QA REWORK)
 *
 * สัญญา:
 * - job ต้องมี middleware() ล็อก WithoutOverlapping ด้วย key คงที่ ณ เวลา worker
 *   รันจริง — ไม่ใช่ปลอดภัยแค่ตอน schedule ส่งเข้าคิว (Schedule::withoutOverlapping
 *   ปลดล็อกตั้งแต่ dispatch และไม่ครอบงานเก่าที่ serialize ไว้ก่อน deploy)
 * - งานที่สองเมื่อล็อกถูกถืออยู่ รันผ่าน queue pipeline จริงแล้วต้องถูกลบ (ไม่ปล่อย
 *   กลับคิว ไม่นับ failed) และไม่มีผลข้างเคียงของการสแกนเพิ่มเลย
 * - payload แบบเก่า (คิว default, timeout 120) กับแบบใหม่ (low, timeout 240)
 *   ใช้ล็อกตัวเดียวกัน เพราะ middleware ถูกเรียกจาก class ปัจจุบันตอนรัน
 * - สแกนจบหรือโยน exception → ล็อกถูกปลด รอบถัดไปทำงานได้ · ล็อกค้างจาก
 *   worker ตาย → หมดอายุเองตาม TTL ที่ตั้ง (ต้องอยู่ระหว่าง timeout 240 กับ
 *   DB_QUEUE_RETRY_AFTER 360)
 */
class ScanOverlapLockTest extends TestCase
{
    use RefreshDatabase;

    private Bot $bot;

    protected function setUp(): void
    {
        parent::setUp();

        // ปุ่มเวลาไม่ขึ้นกับนาฬิกาจริง: ประตูสแกน (FollowUpCapabilities
        // SEND_START/END) เปิดเฉพาะ 08:00-22:00 กรุงเทพฯ — ถ้าไม่ตรึงนาฬิกา
        // ผลเทสต์จะขึ้นกับเวลาจริงที่รัน (ล้มทุกครั้งที่รันหลัง 22:00/ก่อน 08:00)
        // ตรึงเฉพาะช่วงที่สแกนใช้นาฬิกา (Seed + dispatchAndWork) ที่เที่ยงวัน
        // กรุงเทพฯ (ในหน้าต่าง) ส่วนการถือล็อก/หมดอายุของ file store ทดสอบ
        // บนนาฬิกาจริงเหมือนเดิม — ล็อกที่เขียนตอนนาฬิกาตรึงมีวันหมดอายุ
        // 2026 จึงหมดอายุเองทันทีเมื่อนาฬิกาจริงเดินต่อ (ไม่ค้างข้ามเทสต์)
        config(['cache.default' => 'file', 'queue.default' => 'database']);
        $this->withFrozenClock(fn () => $this->seedScannableBot());

        // เคลียร์ล็อกค้างจากเทสต์ก่อนหน้า (file store ไม่โดน RefreshDatabase)
        Cache::store('file')->forget('file-store-lock:'.$this->lockKey());
    }

    /** ตรึงนาฬิกาที่เที่ยงวันกรุงเทพฯ (ในหน้าต่างสแกน) เฉพาะช่วงของ $callback */
    private function withFrozenClock(callable $callback): void
    {
        Carbon::setTestNow('2026-12-30 12:00:00', 'Asia/Bangkok');

        try {
            $callback();
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function test_second_scan_while_lock_is_held_is_deleted_without_side_effects(): void
    {
        // รอบแรกผ่าน queue pipeline จริง — สแกนเขียน projection + คิวร่าง 1 งาน
        $this->dispatchAndWork();
        $this->assertSame(1, DB::table('follow_up_sales_signals')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());
        $projectedAt = DB::table('follow_up_sales_signals')->value('projected_at');

        // worker ตายทิ้งล็อก — ถือล็อกเดียวกับ middleware ไว้ก่อนรอบสอง
        $lock = Cache::lock($this->lockKey(), 300);
        $this->assertTrue($lock->get(), 'ต้องถือล็อกเดียวกับ middleware ได้ (key ต้องตรง)');

        // รอบสองผ่าน queue pipeline จริงขณะล็อกถูกถือ
        $this->dispatchAndWork();

        $lock->release();

        // งานซ้ำถูกลบ (ไม่ปล่อยกลับคิว) ไม่นับ failed และไม่มีผลข้างเคียงใหม่
        $this->assertSame(0, DB::table('jobs')->where('queue', 'low')->count(), 'งานซ้ำต้องถูกลบ ไม่ปล่อยกลับคิว (dontRelease)');
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'งานที่ถูกข้ามต้องไม่นับ failed');
        $this->assertSame(1, DB::table('follow_up_sales_signals')->count(), 'สแกนรอบสองต้องไม่เขียนแถวเพิ่ม');
        $this->assertSame(
            $projectedAt,
            DB::table('follow_up_sales_signals')->value('projected_at'),
            'สแกนรอบสองต้องไม่แตะ projection เดิมเลย'
        );
        $this->assertSame(
            1,
            DB::table('jobs')->where('queue', 'default')->count(),
            'สแกนรอบสองต้องไม่ส่งงานลูกเพิ่ม'
        );
    }

    #[Test]
    public function test_old_and_new_payloads_share_the_same_overlap_lock(): void
    {
        $old = new ProcessCustomerFollowUps;
        $old->queue = 'default';
        $old->timeout = 120;

        $new = new ProcessCustomerFollowUps;
        $new->queue = 'low';
        $new->timeout = 240;

        $this->assertSame($this->lockKeyFor($old), $this->lockKeyFor($new), 'payload เก่า/ใหม่ต้องใช้ล็อก key เดียวกัน');
    }

    #[Test]
    public function test_lock_is_released_after_completion_and_after_failure(): void
    {
        // จบปกติ → ล็อกถูกปลด
        $this->dispatchAndWork();
        $this->assertTrue(
            Cache::lock($this->lockKey(), 5)->get(),
            'สแกนจบแล้วล็อกต้องถูกปลด รอบถัดไปต้องทำงานได้'
        );

        // โยน exception → ล็อกยังต้องถูกปลด (finally) และงานนับ failed ตาม tries=1
        // (subclass ตั้งชื่อ — payload คิว serialize ไม่ได้กับ anonymous class)
        dispatch(new ThrowingScanJob);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'low', '--once' => true]);

        $this->assertSame(1, DB::table('failed_jobs')->count(), 'job ที่โยน exception ต้องนับ failed');
        $this->assertTrue(
            Cache::lock($this->lockKeyFor(new ThrowingScanJob), 5)->get(),
            'สแกนโยน exception แล้วล็อกต้องถูกปลดด้วย (finally)'
        );
    }

    #[Test]
    public function test_overlap_lock_ttl_sits_between_timeout_and_retry_after(): void
    {
        $mw = $this->overlapMiddleware();

        $this->assertGreaterThan(240, $mw->expiresAfter, 'TTL ต้องมากกว่า $timeout 240 เพื่อครอบการทำงานยาวสุด');
        $this->assertLessThan(360, $mw->expiresAfter, 'TTL ต้องน้อยกว่า DB_QUEUE_RETRY_AFTER 360');
        $this->assertSame(300, $mw->expiresAfter);
        $this->assertNull($mw->releaseAfter, 'ต้องตั้ง dontRelease — งานซ้ำถูกลบไม่ปล่อยกลับคิว');
    }

    #[Test]
    public function test_file_store_lock_expires_so_a_dead_worker_never_sticks(): void
    {
        // TTL สั้นบน file store — พิสูจน์ว่าล็อกค้างหมดอายุเองได้จริง
        $lock = Cache::lock($this->lockKey(), 1);
        $this->assertTrue($lock->get());

        usleep(1_150_000);

        $this->assertTrue(
            Cache::lock($this->lockKey(), 300)->get(),
            'ล็อกค้างจาก worker ตายต้องหมดอายุเองตาม TTL ของ file store'
        );
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function overlapMiddleware(): WithoutOverlapping
    {
        $this->assertTrue(
            method_exists(ProcessCustomerFollowUps::class, 'middleware'),
            'job ต้องมี middleware() ล็อก WithoutOverlapping ขณะ worker ทำงานจริง'
        );

        $mw = (new ProcessCustomerFollowUps)->middleware()[0] ?? null;
        $this->assertInstanceOf(WithoutOverlapping::class, $mw, 'middleware ต้องเป็น WithoutOverlapping');

        return $mw;
    }

    private function lockKeyFor(ProcessCustomerFollowUps $job): string
    {
        $mw = $this->overlapMiddleware();

        $jobName = method_exists($job, 'displayName')
            ? hash('xxh128', $job->displayName())
            : get_class($job);

        return $mw->prefix.$jobName.':'.$mw->key;
    }

    private function lockKey(): string
    {
        return $this->lockKeyFor(new ProcessCustomerFollowUps);
    }

    /** ส่งงานเข้าคิว database แล้วประมวลผลด้วย worker จริง 1 งาน (pipeline เต็ม) */
    private function dispatchAndWork(): void
    {
        // สแกนอ่านนาฬิกาจริงใน handle() — ต้องอยู่ในหน้าต่าง 08:00-22:00
        // กรุงเทพฯ เสมอ จึงตรึงนาฬิกาเฉพาะช่วงนี้ (ดู setUp)
        $this->withFrozenClock(function (): void {
            dispatch(new ProcessCustomerFollowUps);
            $this->assertSame(1, DB::table('jobs')->where('queue', 'low')->count(), 'งานต้องลงคิว low ก่อน worker รัน');

            $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'low', '--once' => true])
                ->assertExitCode(0);
        });
    }

    private function seedScannableBot(): void
    {
        $user = User::factory()->owner()->create();
        $this->bot = Bot::factory()->active()->line()->create([
            'user_id' => $user->id,
            'primary_chat_model' => 'openai/gpt-6-luna-writer',
        ]);
        config([
            'customer_follow_up.bot_ids' => [$this->bot->id],
            'customer_follow_up.admin_web_url' => 'https://admin.example.test',
            'services.telegram_alert.secret' => 'webhook-secret-test',
        ]);
        DB::table('bot_settings')->insert([
            'bot_id' => $this->bot->id,
            'follow_up_enabled' => true,
            'follow_up_mode' => 'approve',
            'follow_up_started_at' => '2026-10-17 10:00:00',
            'follow_up_activation_message_id' => 0,
            'follow_up_activated_at' => '2026-10-17 10:00:00',
            'created_at' => '2026-10-17 10:00:00',
            'updated_at' => '2026-10-17 10:00:00',
        ]);

        $flow = Flow::factory()->create(['bot_id' => $this->bot->id]);
        $this->bot->update(['default_flow_id' => $flow->id]);
        FlowPlugin::create([
            'flow_id' => $flow->id,
            'type' => 'telegram',
            'name' => 'แจ้งเตือน',
            'enabled' => true,
            'trigger_condition' => 'always',
            'config' => ['access_token' => 'tok-'.md5($this->bot->id), 'chat_id' => '999', 'authorized_user_ids' => ['555']],
        ]);

        // ห้องเงียบ ~25 ชม. นับจากเวลาจริงของ job (handle ใช้ now() จริง) —
        // อยู่ในกรอบ projection 30 วัน + ผ่าน eligibility
        $now = CarbonImmutable::now('Asia/Bangkok');
        $room = Conversation::factory()->line()->create([
            'bot_id' => $this->bot->id,
            'external_customer_id' => 'OL1',
        ]);
        $this->addMessage($room->id, 'user', $now->subHours(25)->subMinutes(5)->format('Y-m-d H:i:s'), 'สนใจสินค้าครับ');
        $this->addMessage($room->id, 'user', $now->subHours(25)->subMinutes(2)->format('Y-m-d H:i:s'), 'ประเมินราคาให้หน่อยครับ');
        FollowUpSalesProjector::refresh($room, $now->subHour());

        // เงียบพอแล้ว → รอบสแกนจะคิวร่าง 1 งาน (step C อ้างแถว candidate ที่ยังไม่เกิน 7 วัน)
        app(FollowUpReservationService::class)->candidate($room, $now->subMinutes(2));
    }

    private function addMessage(int $conversationId, string $sender, string $at, string $content): int
    {
        return DB::table('messages')->insertGetId([
            'conversation_id' => $conversationId,
            'sender' => $sender,
            'content' => $content,
            'type' => 'text',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function at(string $localBangkok): CarbonImmutable
    {
        return CarbonImmutable::parse($localBangkok, 'Asia/Bangkok')->startOfSecond();
    }
}

/** ใช้ทดสอบเส้นทาง exception — ชื่อคลาสต้องระบุ (payload คิว serialize ไม่ได้กับ anonymous class) */
class ThrowingScanJob extends ProcessCustomerFollowUps
{
    public function handle(FollowUpReservationService $reservations, FollowUpTelegramService $telegram): void
    {
        throw new \RuntimeException('probe');
    }
}
