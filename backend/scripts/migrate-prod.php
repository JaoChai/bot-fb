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
// output ห้ามมี user/password/URL เต็ม รวมถึงกรณี URL ผิดรูปแบบ
//
// ตัวแปรต้องตั้งใน $_ENV/$_SERVER ก่อน bootstrap เพราะ Laravel อ่าน env จาก
// ตัวแปรเหล่านี้ก่อน และ Dotenv แบบ immutable จะไม่ทับค่าที่มีอยู่แล้ว

$_ENV['TELESCOPE_ENABLED'] = 'false';
$_SERVER['TELESCOPE_ENABLED'] = 'false';
$_ENV['DB_EMULATE_PREPARES'] = 'true';
$_SERVER['DB_EMULATE_PREPARES'] = 'true';

require __DIR__.'/../vendor/autoload.php';

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ConfigurationUrlParser;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$app = require __DIR__.'/../bootstrap/app.php';

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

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

$confirmed = false;
$options = getopt('', ['yes', 'expect-db:', 'expect-host:']);

if (isset($options['yes'])
    && (string) ($options['expect-db'] ?? '') === $gate['database']
    && (string) ($options['expect-host'] ?? '') === $gate['host']) {
    // รันอัตโนมัติ: ยืนยันด้วยชื่อฐาน + host ที่ตรงกับปลายทางจริงทั้งคู่
    $confirmed = true;
} elseif (stream_isatty(STDIN)) {
    // รันแบบโต้ตอบ: รอคนพิมพ์ยืนยัน
    $out->write('<question>ยืนยันจะ migrate ฐานนี้? พิมพ์ yes เพื่อดำเนินการ: </question>');
    $answer = trim((string) fgets(STDIN));
    $confirmed = $answer === 'yes';
    if (! $confirmed) {
        $out->writeln('<error>ยกเลิก — ไม่แตะฐานข้อมูล</error>');
    }
} elseif (isset($options['yes']) || isset($options['expect-db']) || isset($options['expect-host'])) {
    $out->writeln('<error>--expect-db / --expect-host ไม่ตรงกับชื่อฐานและ host ปลายทางด้านบน (หรือขาด --yes) — หยุด ไม่แตะฐานข้อมูล</error>');
} else {
    $out->writeln('<error>โหมดไม่โต้ตอบ: ต้องส่ง --yes พร้อม --expect-db=<ชื่อฐาน> และ --expect-host=<host> ให้ตรงกับฐานปลายทาง (หรือรันแบบโต้ตอบเพื่อพิมพ์ยืนยัน) — ไม่แตะฐานข้อมูล</error>');
}

if (! $confirmed) {
    exit(1);
}

$input = new ArrayInput(['command' => 'migrate', '--force' => true]);
$status = $kernel->handle($input, $out);

$kernel->terminate($input, $status);

exit($status);
