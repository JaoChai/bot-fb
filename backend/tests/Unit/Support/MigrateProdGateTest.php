<?php

namespace Tests\Unit\Support;

use App\Support\MigrateProdGate;
use PHPUnit\Framework\TestCase;

/**
 * ตรรกะตัดสินใจของด่านยืนยัน migrate:prod — แยกออกจากสคริปต์เพื่อทดสอบได้
 * โดยไม่ต้องมี TTY จริง (CI run ก่อนหน้าพบว่าระบุ expected ผิดบนเทอร์มินัลจริง
 * แล้วสคริปต์ไปถาม yes ต่อ ทำให้ฐานที่ระบุผิดถูกข้ามด้วยการตอบ yes)
 *
 * กติกา: ส่ง --yes/--expect-db/--expect-host มาแล้วต้องตรงทั้งหมดจึง PROCEED —
 * ถ้าส่งมาแล้วไม่ครบหรือไม่ตรง (แม้บน TTY) ต้อง REFUSE ทันที การถาม yes ใช้
 * เฉพาะเมื่อไม่ได้ส่ง flags ใด ๆ มาเลย (และเป็น TTY)
 */
class MigrateProdGateTest extends TestCase
{
    /** @var array{host: string, database: string} */
    private array $gate = ['host' => 'g.example', 'database' => 'gdb'];

    public function test_correct_flags_proceed_without_prompt(): void
    {
        $decision = MigrateProdGate::decide([
            'yes' => false, 'expect-db' => 'gdb', 'expect-host' => 'g.example',
        ], $this->gate, isTty: false);

        $this->assertTrue($decision['confirmed']);
        $this->assertSame(MigrateProdGate::PROCEED, $decision['mode']);
    }

    public function test_wrong_database_refuses_even_on_tty(): void
    {
        $decision = MigrateProdGate::decide([
            'yes' => false, 'expect-db' => 'other', 'expect-host' => 'g.example',
        ], $this->gate, isTty: true, prompt: fn () => 'yes');

        $this->assertFalse($decision['confirmed']);
        $this->assertSame(MigrateProdGate::REFUSE, $decision['mode']);
        $this->assertStringContainsString('ไม่ตรงกับชื่อฐาน', $decision['reason']);
    }

    public function test_wrong_host_refuses_even_on_tty(): void
    {
        $decision = MigrateProdGate::decide([
            'yes' => false, 'expect-db' => 'gdb', 'expect-host' => 'wrong.example',
        ], $this->gate, isTty: true, prompt: fn () => 'yes');

        $this->assertFalse($decision['confirmed']);
        $this->assertSame(MigrateProdGate::REFUSE, $decision['mode']);
        $this->assertStringContainsString('ไม่ตรงกับ host', $decision['reason']);
    }

    public function test_partial_flags_refuse_even_on_tty(): void
    {
        // ส่ง --yes อย่างเดียว ไม่มี expect — ต้องหยุดไม่ใช่ถาม
        $decision = MigrateProdGate::decide(['yes' => false], $this->gate, isTty: true, prompt: fn () => 'yes');

        $this->assertFalse($decision['confirmed']);
        $this->assertSame(MigrateProdGate::REFUSE, $decision['mode']);
        $this->assertStringContainsString('ขาด --expect-db, --expect-host', $decision['reason']);
    }

    public function test_no_flags_on_tty_asks_for_confirmation(): void
    {
        $asked = false;
        $receivedQuestion = null;
        $decision = MigrateProdGate::decide([], $this->gate, isTty: true, prompt: function (string $question) use (&$asked, &$receivedQuestion) {
            $asked = true;
            $receivedQuestion = $question;

            return 'yes';
        });

        $this->assertTrue($asked, 'โหมดโต้ตอบต้องถามยืนยัน');
        $this->assertStringContainsString('ยืนยันจะ migrate', (string) $receivedQuestion, 'gate ต้องส่งคำถามให้ prompt');
        $this->assertTrue($decision['confirmed']);
        $this->assertSame(MigrateProdGate::ASK, $decision['mode']);
    }

    public function test_no_flags_on_tty_refusing_answer_cancels(): void
    {
        $decision = MigrateProdGate::decide([], $this->gate, isTty: true, prompt: fn () => 'no');

        $this->assertFalse($decision['confirmed']);
        $this->assertSame(MigrateProdGate::ASK, $decision['mode']);
    }

    public function test_no_flags_without_tty_refuses(): void
    {
        $decision = MigrateProdGate::decide([], $this->gate, isTty: false);

        $this->assertFalse($decision['confirmed']);
        $this->assertSame(MigrateProdGate::REFUSE, $decision['mode']);
        $this->assertStringContainsString('ไม่โต้ตอบ', $decision['reason']);
    }
}
