<?php

namespace App\Support;

/**
 * prompt ตัวจริงของ scripts/migrate-prod.php — รับ output กับ input stream
 * ตรง ๆ เพื่อให้เทสต์เรียกตัวจริงได้ (สคริปต์เดิมส่ง closure ที่ไม่ capture $out
 * ทำให้บนเทอร์มินัลจริงพัง "Call to a member function write() on null")
 */
class MigrateProdPrompt
{
    /** @var object ต้องมี method write(string) เช่น Symfony ConsoleOutput */
    private object $output;

    /** @var resource input stream เช่น STDIN */
    private $input;

    /** @param object $output ต้องมี method write(string) */
    public function __construct(object $output, $input)
    {
        $this->output = $output;
        $this->input = $input;
    }

    /**
     * พิมพ์คำถามออก output แล้วอ่านคำตอบจาก input stream (ตัดช่องว่างหัวท้าย)
     * stdin จบก่อนได้คำตอบ = คืนสตริงว่าง (ไม่พัง)
     */
    public function ask(string $question): string
    {
        $this->output->write($question);

        $line = fgets($this->input);

        return $line === false ? '' : trim($line);
    }
}
