<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * scripts/migrate-prod.php — ด่านยืนยันฐานปลายทางต้องอ่าน "ค่าที่ Laravel ใช้ต่อจริง"
 *
 * config/database.php มี 'url' => env('DB_URL') และ Laravel ให้ค่าใน URL ทับ
 * host/database ตอนต่อจริงผ่าน Illuminate\Support\ConfigurationUrlParser —
 * สคริปต์จึงต้องแสดงและเทียบค่าหลังแปลง URL (รวม port ผ่าน URL) ไม่ใช่
 * DB_HOST/DB_DATABASE ดิบ ๆ ที่อาจชี้คนละฐานกับ URL
 *
 * โหมดไม่โต้ตอบต้องระบุทั้ง --expect-db และ --expect-host ให้ตรงปลายทางจริง
 * ไม่ตรงข้อใดข้อหนึ่ง = exit ไม่เป็น 0 โดยไม่แตะฐาน และ output ต้องไม่มี
 * user/password/URL (ใช้ค่าปลอมทั้งหมดในเทสต์นี้ — ไม่ต่อฐานจริง)
 */
class MigrateProdScriptTest extends TestCase
{
    private const SCRIPT = __DIR__.'/../../scripts/migrate-prod.php';

    private const FAKE_URL = 'postgres://dbuser:dbpass@fake-db-host.example:5432/fakedb';

    /** @var array<string, string> */
    private array $envBackup = [];

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === '') {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name.'='.$value);
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
        $this->envBackup = [];

        parent::tearDown();
    }

    /**
     * รันสคริปต์เป็น subprocess พร้อม env override (ครบชุด ไม่พึ่ง env ภายนอก)
     * คืน [exitCode, output รวม stdout+stderr]
     *
     * @param  array<string, string>  $env
     * @param  list<string>  $args
     * @return array{int, string}
     */
    private function runScript(array $env, array $args = []): array
    {
        $fullEnv = [];
        foreach (getenv() as $name => $value) {
            if (is_string($value)) {
                $fullEnv[$name] = $value;
            }
        }
        // ค่าทดสอบต้องชนะค่าจาก phpunit.xml/.env เสมอ
        $fullEnv['DB_CONNECTION'] = 'pgsql';
        $fullEnv['DB_URL'] = self::FAKE_URL;
        $fullEnv['DB_HOST'] = '127.0.0.1';
        $fullEnv['DB_PORT'] = '5432';
        $fullEnv['DB_DATABASE'] = 'laravel';
        $fullEnv = array_merge($fullEnv, $env);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open(
            array_merge([PHP_BINARY, self::SCRIPT], $args),
            $descriptors,
            $pipes,
            dirname(__DIR__, 2),
            $fullEnv,
        );
        $this->assertIsResource($proc);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $stdout.$stderr];
    }

    private function fakeEnv(): array
    {
        return [
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => self::FAKE_URL,
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_DATABASE' => 'laravel',
        ];
    }

    /** ข้อความปฏิเสธของด่านยืนยัน — ปรากฏเมื่อ gate ออกก่อนแตะฐาน */
    private function assertRefused(int $exit, string $output): void
    {
        $this->assertNotEquals(0, $exit, 'ต้อง exit ไม่เป็น 0 เมื่อไม่ผ่านด่านยืนยัน');
        $this->assertStringNotContainsString('DONE', $output, 'ต้องไม่มี migration ทำงาน');
    }

    private function assertNoSecrets(string $output): void
    {
        foreach (['dbuser', 'dbpass', 'postgres://', self::FAKE_URL] as $secret) {
            $this->assertStringNotContainsString($secret, $output, "output ห้ามมีความลับ: {$secret}");
        }
    }

    public function test_db_url_overrides_db_host_and_db_database_in_display_and_gate(): void
    {
        // DB_HOST/DB_DATABASE ชี้ 127.0.0.1/laravel แต่ DB_URL ชี้ fakedb —
        // สคริปต์ต้องแสดงค่าจาก URL และ gate ผ่านเมื่อระบุตรงกับ URL
        [$exit, $output] = $this->runScript($this->fakeEnv(), [
            '--yes', '--expect-db=fakedb', '--expect-host=fake-db-host.example',
        ]);

        $this->assertStringContainsString('database:   fakedb', $output, 'ต้องแสดง database จาก DB_URL ไม่ใช่ DB_DATABASE');
        $this->assertStringContainsString('host:       fake-db-host.example', $output, 'ต้องแสดง host จาก DB_URL ไม่ใช่ DB_HOST');
        $this->assertStringNotContainsString('โหมดไม่โต้ตอบ', $output, 'ยืนยันถูกทั้งคู่ต้องผ่านด่านยืนยัน');
        $this->assertStringNotContainsString('--expect-db ไม่ตรง', $output);
        // gate ผ่านแล้ว migrate จะพยายามต่อ fake host (ต่อไม่สำเร็จ ตามคาด) — ไม่สำคัญ
        // ที่ exit code แต่ต้องไม่ใช่ทางปฏิเสธ
        $this->assertNoSecrets($output);
    }

    public function test_refuses_when_not_confirmed_non_interactive(): void
    {
        [$exit, $output] = $this->runScript($this->fakeEnv());

        $this->assertRefused($exit, $output);
        $this->assertNoSecrets($output);
    }

    public function test_refuses_when_database_name_is_wrong(): void
    {
        [$exit, $output] = $this->runScript($this->fakeEnv(), [
            '--yes', '--expect-db=otherdb', '--expect-host=fake-db-host.example',
        ]);

        $this->assertRefused($exit, $output);
        $this->assertStringContainsString('ไม่ตรงกับชื่อฐาน', $output, 'ต้องบอกสาเหตุว่าชื่อฐานไม่ตรง');
        $this->assertNoSecrets($output);
    }

    public function test_refuses_when_host_is_wrong(): void
    {
        [$exit, $output] = $this->runScript($this->fakeEnv(), [
            '--yes', '--expect-db=fakedb', '--expect-host=wrong-host.example',
        ]);

        $this->assertRefused($exit, $output);
        $this->assertStringContainsString('--expect-host', $output, 'ต้องบอกสาเหตุว่า host ไม่ตรง');
        $this->assertNoSecrets($output);
    }

    public function test_refuses_when_expect_host_is_missing(): void
    {
        // ระบุชื่อฐานเดียวไม่พอ — staging เป็น Neon branch ชื่อฐานอาจซ้ำกัน
        [$exit, $output] = $this->runScript($this->fakeEnv(), [
            '--yes', '--expect-db=fakedb',
        ]);

        $this->assertRefused($exit, $output);
        $this->assertStringContainsString('--expect-host', $output);
        $this->assertNoSecrets($output);
    }

    public function test_stops_when_db_url_is_malformed(): void
    {
        $env = array_merge($this->fakeEnv(), ['DB_URL' => 'http://']);

        [$exit, $output] = $this->runScript($env, [
            '--yes', '--expect-db=anything', '--expect-host=anything',
        ]);

        $this->assertNotEquals(0, $exit, 'อ่านปลายทางไม่ได้ต้องหยุด');
        $this->assertStringContainsString('อ่านปลายทางฐานข้อมูลไม่สำเร็จ', $output);
        $this->assertNoSecrets($output);
    }

    public function test_stops_when_database_from_url_is_empty(): void
    {
        // URL ไม่มี path = ไม่ระบุฐาน — ถือว่าอ่านปลายทางไม่ได้
        $env = array_merge($this->fakeEnv(), ['DB_URL' => 'postgres://dbuser:dbpass@fake-db-host.example:5432']);

        [$exit, $output] = $this->runScript($env, [
            '--yes', '--expect-db=anything', '--expect-host=fake-db-host.example',
        ]);

        $this->assertNotEquals(0, $exit, 'database ว่างต้องหยุด');
        $this->assertNoSecrets($output);
    }

    public function test_confirmed_correct_values_complete_migration_in_memory(): void
    {
        // sqlite :memory: ปลอดภัยต่อการรัน migrate จริงในชุดเทสต์
        // (phpunit.xml pin DB_CONNECTION=sqlite / DB_DATABASE=:memory: ให้ subprocess นี้)
        // เคลียร์ DB_URL/DB_HOST ออก — ค่าว่าง = ไม่มี URL ให้ parse
        [$exit, $output] = $this->runScript([
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'DB_HOST' => '',
        ], [
            '--yes', '--expect-db=:memory:', '--expect-host=(none)',
        ]);

        $this->assertSame(0, $exit, 'ยืนยันถูกทั้งคู่ต้อง migrate จบ (exit 0)');
        $this->assertStringContainsString('DONE', $output);
        // connection ที่ไม่มี host (sqlite) ต้องแสดง host แบบคงที่เพื่อใช้เทียบ
        $this->assertStringContainsString('host:       (none)', $output);
        $this->assertNoSecrets($output);
    }

    /**
     * รัน artisan command เป็น subprocess ด้วย env override (ค่าปลอม) คืน exit code
     *
     * @param  array<string, string>  $env
     * @param  list<string>  $args
     */
    private function runArtisan(array $env, array $args): int
    {
        $fullEnv = [];
        foreach (getenv() as $name => $value) {
            if (is_string($value)) {
                $fullEnv[$name] = $value;
            }
        }
        $fullEnv = array_merge($fullEnv, $env);

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(
            array_merge([PHP_BINARY, 'artisan'], $args),
            $descriptors,
            $pipes,
            dirname(__DIR__, 2),
            $fullEnv,
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($proc);
    }

    public function test_stops_when_config_cache_is_present(): void
    {
        // config cache ทำให้ค่าบังคับ (TELESCOPE_ENABLED/DB_EMULATE_PREPARES)
        // และปลายทางฐานข้อมูลอาจเป็นค่าเก่าจาก cache — ต้องหยุดก่อนแตะฐาน
        // สร้าง cache ด้วย `php artisan config:cache` จริงจาก env ปลอม (ครบทุกคีย์ —
        // เขียน array เองไม่ครบ ทำให้ provider อื่นพังตอน boot) ผ่าน APP_CONFIG_CACHE
        // ชี้ไฟล์ชั่วคราว ห้ามแตะ bootstrap/cache/config.php ของจริง
        $cachePath = 'storage/framework/migrate-prod-test-config-'.uniqid().'.php';

        $bakeEnv = [
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => 'postgres://dbuser:dbpass@fake-db-host.example:5432/fakedb',
            'DB_HOST' => '127.0.0.1',
            'DB_DATABASE' => 'laravel',
            'APP_CONFIG_CACHE' => $cachePath,
        ];
        $this->assertSame(0, $this->runArtisan($bakeEnv, ['config:cache']));
        $this->assertFileExists($cachePath);

        try {
            [$exit, $output] = $this->runScript(['APP_CONFIG_CACHE' => $cachePath], [
                '--yes', '--expect-db=fakedb', '--expect-host=fake-db-host.example',
            ]);

            $this->assertNotEquals(0, $exit, 'มี config cache ต้องหยุดก่อนแตะฐาน');
            $this->assertStringContainsString('config:clear', $output, 'ต้องแนะนำให้รัน php artisan config:clear');
            $this->assertNoSecrets($output);
            $this->assertStringNotContainsString('dbuser', $output);
            $this->assertStringNotContainsString('dbpass', $output);
            // สคริปต์ห้ามลบ cache เอง
            $this->assertFileExists($cachePath);
        } finally {
            @unlink($cachePath);
        }
    }

    public function test_connection_failure_output_has_no_secrets(): void
    {
        // ยืนยันถูกทั้งคู่ แต่ฐานปลายทางคือ localhost:1 (port ปิด) —
        // connect ล้ม: output ต้องบอกสาเหตุ (SQLSTATE) แต่ห้ามมี user/password/URL
        $env = array_merge($this->fakeEnv(), [
            'DB_URL' => 'postgres://dbuser:dbpass@127.0.0.1:1/fakedb',
        ]);

        [$exit, $output] = $this->runScript($env, [
            '--yes', '--expect-db=fakedb', '--expect-host=127.0.0.1',
        ]);

        $this->assertNotEquals(0, $exit, 'ต่อฐานไม่สำเร็จต้อง exit ไม่เป็น 0');
        $this->assertStringNotContainsString('dbuser', $output);
        $this->assertStringNotContainsString('dbpass', $output);
        $this->assertStringNotContainsString('postgres://', $output);
        $this->assertStringContainsString('ล้มเลิก', $output, 'ต้องบอกว่า migrate ล้มเลิก');
        $this->assertNoSecrets($output);
    }

    public function test_exits_nonzero_when_temp_dir_is_missing(): void
    {
        // เปิดไฟล์ชั่วคราวไม่ได้ (sys_temp_dir ชี้โฟลเดอร์ที่ไม่มีจริง) ต้องหยุด
        // ด้วย exit ไม่เป็น 0 มิฉะนั้นคนหรือระบบที่เรียกเข้าใจว่า migrate สำเร็จ
        // (ทำซ้ำ PM 22 ธ.ค. 2026 ได้ 3 ครั้ง: โค้ดเดิมจบ exit 0 ทั้งที่ฐาน 0 ตาราง)
        // ฐานไม่ถูกแตะจริง — ตัวรันล้มก่อน spawn artisan (ปลายทาง pgsql ปลอม)
        $missingDir = sys_get_temp_dir().'/migrate-prod-missing-'.uniqid();

        $fullEnv = [];
        foreach (getenv() as $name => $value) {
            if (is_string($value)) {
                $fullEnv[$name] = $value;
            }
        }
        $fullEnv = array_merge($fullEnv, [
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => self::FAKE_URL,
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_DATABASE' => 'laravel',
            'LOG_CHANNEL' => 'null',
        ]);

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, '-d', 'sys_temp_dir='.$missingDir, self::SCRIPT,
                '--yes', '--expect-db=fakedb', '--expect-host=fake-db-host.example',
            ],
            $descriptors,
            $pipes,
            dirname(__DIR__, 2),
            $fullEnv,
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        $output = $stdout."\n".$stderr;
        $this->assertNotEquals(0, $exit, 'เปิดไฟล์ชั่วคราวไม่ได้ต้อง exit ไม่เป็น 0');
        $this->assertStringNotContainsString('DONE', $output, 'ต้องไม่มี migration ทำงาน');
        $this->assertNoSecrets($output);
    }
}
