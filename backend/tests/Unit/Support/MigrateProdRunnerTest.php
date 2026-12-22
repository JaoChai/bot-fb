<?php

namespace Tests\Unit\Support;

use App\Support\MigrateProdRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * ตัวรัน migrate ของ scripts/migrate-prod.php ต้องอ่าน stdout และ stderr
 * พร้อมกัน (ไม่งั้น child เขียน stderr จน pipe เต็ม ขณะ parent อ่าน stdout
 * อยู่ จะรอกันไม่จบ = deadlock) รองรับ migration ที่รันนาน (timeout ควบคุมได้)
 * และส่ง env เข้าโปรเซสลูกครบ
 */
class MigrateProdRunnerTest extends TestCase
{
    private const MB = 1048577; // > 1MB

    public function test_completes_when_child_writes_over_1mb_on_both_streams(): void
    {
        $result = MigrateProdRunner::run(
            dirname(__DIR__, 2),
            [PHP_BINARY, '-r', 'fwrite(STDOUT, str_repeat("O", '.self::MB.')); fwrite(STDERR, str_repeat("E", '.self::MB.'));'],
            [],
            null,
        );

        $this->assertSame(0, $result['exit']);
        $this->assertSame(self::MB, strlen($result['stdout']));
        $this->assertSame(self::MB, strlen($result['stderr']));
    }

    public function test_returns_exit_code_and_stderr_when_child_fails(): void
    {
        $result = MigrateProdRunner::run(
            dirname(__DIR__, 2),
            [PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("E", '.self::MB.')); fwrite(STDOUT, str_repeat("O", '.self::MB.')); exit(3);'],
            [],
            null,
        );

        $this->assertSame(3, $result['exit']);
        $this->assertSame(self::MB, strlen($result['stderr']));
        $this->assertSame(self::MB, strlen($result['stdout']));
    }

    public function test_env_is_passed_to_child_completely(): void
    {
        $result = MigrateProdRunner::run(
            dirname(__DIR__, 2),
            [PHP_BINARY, '-r', 'echo getenv("MIGRATE_TEST_MARKER"), "|", getenv("DB_EMULATE_PREPARES"), "|", getenv("TELESCOPE_ENABLED");'],
            ['MIGRATE_TEST_MARKER' => 'abc123', 'DB_EMULATE_PREPARES' => 'true', 'TELESCOPE_ENABLED' => 'false'],
            null,
        );

        $this->assertSame(0, $result['exit']);
        $this->assertSame('abc123|true|false', $result['stdout']);
    }

    public function test_timeout_cuts_a_hanging_child_with_full_stderr(): void
    {
        // stderr 1MB + หลับ 30 วิ — timeout 3 วิ ต้องตัดได้ (จำลอง child ค้าง)
        $this->expectException(ProcessTimedOutException::class);

        MigrateProdRunner::run(
            dirname(__DIR__, 2),
            [PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("E", '.self::MB.')); sleep(30);'],
            [],
            3.0,
        );
    }
}
