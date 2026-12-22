<?php

// migrate ด้วยค่าที่ตรงกับ production เสมอ ไม่ว่า .env ของเครื่องจะตั้งอย่างไร
// ใช้ผ่าน composer: `composer migrate:prod -- --yes --expect-db=<ชื่อฐาน> --expect-host=<host>`
// หรือรันแบบโต้ตอบแล้วพิมพ์ yes — รันได้เหมือนกันทั้ง Windows และ Linux
//
// ค่าที่บังคับ:
// - TELESCOPE_ENABLED=false — กัน Telescope จด event ระหว่าง migrate แล้วพยายาม
//   เขียน telescope_entries ใส่ฐานที่ไม่มีตารางนี้: ทำซ้ำได้ว่าเกิด error
//   SQLSTATE[42P01] ใน laravel.log ทุกครั้งที่รัน (reproduce 22 ธ.ค. 2026)
// - DB_EMULATE_PREPARES=true — ค่าเดียวกับ production (native prepares เสี่ยง
//   พังเมื่อผ่าน connection pooler)
//
// หมายเหตุ 25P02: ความเชื่อมโยงกับเหตุ migrate ล้มบน production 20 ธ.ค. 2026
// ยังยืนยันไม่ได้ — สิ่งที่ reproduce ได้มีแค่ 42P01 ข้างบน
//
// ฐานปลายทางที่แสดงและใช้เทียบ = ค่าที่ Laravel ใช้ต่อจริงหลังแปลง URL
// (config/database.php มี 'url' => env('DB_URL') ซึ่งทับ DB_HOST/DB_DATABASE ตอนต่อ —
// ใช้ Illuminate\Support\ConfigurationUrlParser ของ Laravel แปลง ไม่เขียน parser เอง)
// ถ้า config แยก read/write จะแสดงทั้งสองฝั่ง และยืนยันกับฝั่ง write (migrate เขียนลงฝั่งนี้)
// output ห้ามมี user/password/URL เต็ม รวมถึงกรณี URL ผิดรูปแบบ และกรณี migrate ล้ม
// (migrate รันใน subprocess แล้วกรอง output ตอนล้ม ให้เหลือชนิด error/SQLSTATE)
//
// ห้ามรันเมื่อมี config cache — Laravel จะโหลดค่าจาก cache แทน env ทำให้ค่าบังคับ
// ด้านบนและปลายทางฐานข้อมูลอาจเป็นค่าเก่า สคริปต์จะปฏิเสธและแนะนำให้รัน
// `php artisan config:clear` (สคริปต์ไม่ลบ cache เอง)
//
// ตัวแปรต้องตั้งใน $_ENV/$_SERVER ก่อน bootstrap เพราะ Laravel อ่าน env จาก
// ตัวแปรเหล่านี้ก่อน และ Dotenv แบบ immutable จะไม่ทับค่าที่มีอยู่แล้ว

$_ENV['TELESCOPE_ENABLED'] = 'false';
$_SERVER['TELESCOPE_ENABLED'] = 'false';
$_ENV['DB_EMULATE_PREPARES'] = 'true';
$_SERVER['DB_EMULATE_PREPARES'] = 'true';

require __DIR__.'/../vendor/autoload.php';

use App\Support\MigrateProdGate;
use App\Support\MigrateProdPrompt;
use App\Support\MigrateProdRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ConfigurationUrlParser;
use Symfony\Component\Console\Output\ConsoleOutput;

$app = require __DIR__.'/../bootstrap/app.php';

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

// config cache ทำให้ค่า env ที่บังคับด้านบนและปลายทางฐานข้อมูลไม่น่าเชื่อถือ
// — ปฏิเสธก่อนแตะฐาน สคริปต์ไม่ลบ cache เอง
if ($app->configurationIsCached()) {
    (new ConsoleOutput)->getErrorOutput()->writeln('<error>ตรวจพบ config cache — ค่าบังคับของสคริปต์ (TELESCOPE_ENABLED/DB_EMULATE_PREPARES) และปลายทางฐานข้อมูลอาจไม่ตรงกับ env ให้รัน `php artisan config:clear` ก่อนแล้วรันใหม่ (สคริปต์จะไม่ลบ cache เอง) — ไม่แตะฐานข้อมูล</error>');
    exit(1);
}

$out = new ConsoleOutput;
$connection = (string) config('database.default');
$baseConfig = (array) config("database.connections.{$connection}", []);
$parser = new ConfigurationUrlParser;

// แปลงปลายทางด้วยตัวแปลงของ Laravel — URL (เช่น DB_URL) จะทับ host/database/port
// ถ้า config แยก read/write ให้ parse แต่ละฝั่งเหมือนที่ Laravel ทำตอนต่อจริง
try {
    if (isset($baseConfig['read']) || isset($baseConfig['write'])) {
        $targets = [];
        foreach (['read', 'write'] as $role) {
            if (! isset($baseConfig[$role])) {
                continue;
            }
            $parsed = $parser->parseConfiguration(
                array_merge($baseConfig, (array) $baseConfig[$role])
            );
            $targets[$role] = $parsed;
        }
    } else {
        $targets = ['write' => $parser->parseConfiguration($baseConfig)];
    }
} catch (Throwable) {
    // ห้ามพิมพ์ exception/URL — ข้อความของ InvalidArgumentException ไม่มีค่า config อยู่แล้ว
    $out->writeln('<error>อ่านปลายทางฐานข้อมูลไม่สำเร็จ (config หรือ DB_URL ผิดรูปแบบ) — หยุด ไม่แตะฐานข้อมูล</error>');
    exit(1);
}

// จัดรูปปลายทางต่อฝั่ง — host ว่างของ driver ที่ไม่ใช้ host (sqlite) แสดงเป็น (none)
// database ว่าง = อ่านปลายทางไม่ได้ ต้องหยุด
$targets = array_map(function (array $parsed): array {
    $database = (string) ($parsed['database'] ?? '');
    $driver = (string) ($parsed['driver'] ?? '');

    $host = isset($parsed['host']) && $parsed['host'] !== ''
        ? (string) $parsed['host']
        : ($driver === 'sqlite' ? '(none)' : '');

    return ['host' => $host, 'database' => $database];
}, $targets);

$broken = array_filter($targets, fn (array $t): bool => $t['database'] === '' || $t['host'] === '');
if ($broken !== []) {
    $out->writeln('<error>อ่านปลายทางฐานข้อมูลไม่สำเร็จ (host/database ว่าง) — หยุด ไม่แตะฐานข้อมูล</error>');
    exit(1);
}

// แสดงฐานปลายทางทุกครั้งก่อนรัน — connection, host, database เท่านั้น
// (ห้ามพิมพ์ user/password หรือ URL เต็ม)
$out->writeln('<comment>migrate --force จะรันกับฐานปลายทาง:</comment>');
foreach ($targets as $role => $target) {
    $prefix = count($targets) > 1 ? "  [{$role}]" : ' ';
    $out->writeln("{$prefix} connection: {$connection}");
    $out->writeln("{$prefix} host:       {$target['host']}");
    $out->writeln("{$prefix} database:   {$target['database']}");
}

// migrate เขียนลงฝั่ง write — ด่านยืนยันจึงเทียบฝั่งนี้
$gate = $targets['write'] ?? $targets[array_key_first($targets)];

// ตัดสินใจผ่านคลาสที่ทดสอบได้ — ส่ง expected มาแล้วไม่ครบ/ไม่ตรง ต้อง REFUSE
// ทุกโหมด (แม้บนเทอร์มินัลจริง) ห้ามไปถาม yes ต่อ
// prompt ตัวจริง — คลาสเดียวกับที่เทสต์ (MigrateProdPromptTest) เรียก สร้าง instance
// ก่อน closure จึงไม่มีปัญหา capture ตัวแปร (บั๊กเดิม: closure ไม่ capture $out → write() on null)
$prompt = new MigrateProdPrompt($out, STDIN);

$decision = MigrateProdGate::decide(
    getopt('', ['yes', 'expect-db:', 'expect-host:']),
    $gate,
    stream_isatty(STDIN),
    fn (string $question): string => $prompt->ask($question)
);

if ($decision['mode'] === MigrateProdGate::REFUSE) {
    $out->writeln('<error>'.$decision['reason'].' — หยุด ไม่แตะฐานข้อมูล</error>');
    exit(1);
}

if ($decision['mode'] === MigrateProdGate::ASK && ! $decision['confirmed']) {
    $out->writeln('<error>ยกเลิก — ไม่แตะฐานข้อมูล</error>');
    exit(1);
}

// รัน migrate ใน subprocess แล้วกรอง output — กรณีล้ม (ต่อฐานไม่สำเร็จ หรือ
// migration ล้มกลางทาง) Laravel พิมพ์ stack trace ที่มี DSN รวม username จึง
// ไม่ echo raw output กลับ แต่สรุปชนิด error/SQLSTATE ให้พอวินิจฉัยได้
$childEnv = [];
foreach (getenv() as $name => $value) {
    if (is_string($value)) {
        $childEnv[$name] = $value;
    }
}
foreach ($_ENV as $name => $value) {
    if (is_string($value)) {
        $childEnv[$name] = $value;
    }
}
$childEnv['TELESCOPE_ENABLED'] = 'false';
$childEnv['DB_EMULATE_PREPARES'] = 'true';

// ตัวรันเขียน output ลงไฟล์ชั่วคราวแทนการอ่าน pipe ทันที กัน deadlock
// แบบอ่าน stdout จนจบก่อนแล้วค่อยอ่าน stderr: child เขียน stderr ยาวจน
// pipe เต็ม ขณะ parent ยังอ่าน stdout อยู่ ทั้งคู่จะรอกันไม่จบ · ไม่มี
// timeout เพราะ migration บนฐานจริงอาจรันนาน ห้ามตัดกลางทาง
try {
    $result = MigrateProdRunner::run(dirname(__DIR__), [PHP_BINARY, 'artisan', 'migrate', '--force'], $childEnv);
} catch (Throwable $e) {
    // เริ่ม migrate ไม่ได้ (เช่น เปิดไฟล์ชั่วคราวหรือ spawn โปรเซสลูกไม่สำเร็จ)
    // ต้องจบ exit ไม่เป็น 0 กันคนที่เรียกเข้าใจว่า migrate สำเร็จ · แสดงได้
    // แค่ชื่อคลาส ไม่พิมพ์ message หรือ stack trace กัน DSN/path หลุดจอ
    fwrite(STDERR, 'เริ่ม migrate ไม่สำเร็จ: '.get_class($e).PHP_EOL);
    exit(1);
}
$code = $result['exit'];
$childStdout = $result['stdout'];
$childStderr = $result['stderr'];

if ($code !== 0) {
    $sqlstate = '';
    if (preg_match('/SQLSTATE\\[[^\\]]+\\]/', $childStdout."\n".$childStderr, $m)) {
        $sqlstate = $m[0];
    }
    $exception = '';
    if (preg_match('/[A-Za-z0-9_\\\\]+Exception/', $childStdout."\n".$childStderr, $m)) {
        $exception = $m[0];
    }
    $err = $out->getErrorOutput();
    $err->writeln('<error>migrate ล้มเลิก'.($sqlstate !== '' ? ' — '.$sqlstate : '').($exception !== '' ? ' ('.$exception.')' : '').' — output ดิบถูกซ่อนเพราะอาจมีข้อมูลการเชื่อมต่อ ดูรายละเอียดใน laravel.log</error>');

    exit($code);
}

$out->write($childStdout);
if (trim($childStderr) !== '') {
    $out->write($childStderr);
}

exit(0);
