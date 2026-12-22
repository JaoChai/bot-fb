<?php

namespace Tests\Unit\Support;

use App\Support\MigrateProdPrompt;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * prompt ตัวจริงที่ scripts/migrate-prod.php ใช้บนเทอร์มินัล (รอบ REWORK 2 —
 * สคริปต์เดิมส่ง closure ที่ไม่ capture $out ทำให้พิมพ์คำถามแล้วพัง
 * "Call to a member function write() on null" บน TTY จริง) —
 * คลาสนี้รับ output กับ input stream ตรง ๆ เพื่อให้เทสต์เรียกตัวจริงได้
 */
class MigrateProdPromptTest extends TestCase
{
    public function test_ask_writes_question_and_returns_trimmed_answer(): void
    {
        $output = new BufferedOutput;
        $input = fopen('php://memory', 'r+');
        fwrite($input, "yes\n");
        rewind($input);

        $prompt = new MigrateProdPrompt($output, $input);
        $answer = $prompt->ask('ยืนยันจะ migrate ฐานนี้? พิมพ์ yes เพื่อดำเนินการ: ');

        $this->assertSame('yes', $answer);
        $this->assertStringContainsString('ยืนยันจะ migrate ฐานนี้? พิมพ์ yes เพื่อดำเนินการ: ', $output->fetch());
        fclose($input);
    }

    public function test_ask_trims_trailing_whitespace_of_answer(): void
    {
        $output = new BufferedOutput;
        $input = fopen('php://memory', 'r+');
        fwrite($input, "no\r\n");
        rewind($input);

        $prompt = new MigrateProdPrompt($output, $input);

        $this->assertSame('no', $prompt->ask('คำถาม: '));
        fclose($input);
    }

    public function test_answer_missing_input_yields_empty_string(): void
    {
        // stdin จบก่อนได้คำตอบ (Ctrl-D / pipe ปิด) — ต้องคืน '' ไม่พัง
        $output = new BufferedOutput;
        $input = fopen('php://memory', 'r+');

        $prompt = new MigrateProdPrompt($output, $input);

        $this->assertSame('', $prompt->ask('คำถาม: '));
        fclose($input);
    }
}
