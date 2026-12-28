<?php

namespace Tests\Unit;

use App\Jobs\ProcessCustomerFollowUps;
use PHPUnit\Framework\TestCase;

/**
 * กันงานสแกนตามลูกค้าไปแย่ง worker ที่ตอบแชท
 *
 * เหตุจริง 28 ธ.ค. 2026: สแกนตกบน queue-worker-llm (ตัวเดียวที่รับคิว `llm`
 * ของงานตอบแชท) ทั้งที่ worker fast ว่าง — บล็อกจนโดน timeout แล้วงานแชท
 * ที่คิว llm เริ่มได้ก็ต่อเมื่อ worker respawn ลูกค้ารอ ~102 วินาที
 *
 * สัญญา: คิวของ ProcessCustomerFollowUps ต้องไม่อยู่ใน list ของ
 * queue-worker-llm (ปัจจุบัน = คิว low ซึ่งมีแค่ queue-worker-fast รับ)
 * และต้องมี worker รับคิวนั้นจริงตาม backend/Dockerfile
 */
class ScanQueuePlacementTest extends TestCase
{
    private const DOCKERFILE = __DIR__.'/../../Dockerfile';

    private function workerQueues(string $program): array
    {
        $contents = file_get_contents(self::DOCKERFILE);
        $this->assertNotFalse($contents, 'อ่าน backend/Dockerfile ไม่ได้');

        preg_match('/\[program:'.$program.'\][^\[]*?command=[^\n]*--queue=([a-zA-Z0-9_,-]+)/s', $contents, $matches);
        $this->assertArrayHasKey(1, $matches, 'หา supervisor block '.$program.' ใน backend/Dockerfile ไม่เจอ');

        return explode(',', $matches[1]);
    }

    public function test_scan_queue_is_not_consumed_by_worker_llm_and_has_a_worker(): void
    {
        $scanQueue = (new ProcessCustomerFollowUps)->queue ?? 'default';

        $this->assertNotContains(
            $scanQueue,
            $this->workerQueues('queue-worker-llm'),
            'คิวของสแกน ('.$scanQueue.') ต้องไม่อยู่ใน list ของ queue-worker-llm — สแกนยาวจะบล็อกงานตอบแชทคิว llm ทั้งคิว'
        );

        $this->assertContains(
            $scanQueue,
            $this->workerQueues('queue-worker-fast'),
            'คิวของสแกน ('.$scanQueue.') ต้องมี worker รับจริง (worker-fast)'
        );
    }
}
