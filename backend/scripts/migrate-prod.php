<?php

// migrate ด้วยค่าที่ตรงกับ production เสมอ ไม่ว่า .env ของเครื่องจะตั้งอย่างไร
// ใช้ผ่าน composer: `composer migrate:prod -- --yes --expect-db=<ชื่อฐาน>` หรือรัน
// แบบโต้ตอบแล้วพิมพ์ yes — รันได้เหมือนกันทั้ง Windows และ Linux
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
// ตัวแปรต้องตั้งใน $_ENV/$_SERVER ก่อน bootstrap เพราะ Laravel อ่าน env จาก
// ตัวแปรเหล่านี้ก่อน และ Dotenv แบบ immutable จะไม่ทับค่าที่มีอยู่แล้ว

$_ENV['TELESCOPE_ENABLED'] = 'false';
$_SERVER['TELESCOPE_ENABLED'] = 'false';
$_ENV['DB_EMULATE_PREPARES'] = 'true';
$_SERVER['DB_EMULATE_PREPARES'] = 'true';

require __DIR__.'/../vendor/autoload.php';

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$app = require __DIR__.'/../bootstrap/app.php';

$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

// แสดงฐานปลายทางทุกครั้งก่อนรัน — connection, host, database เท่านั้น
// (ห้ามพิมพ์ user/password หรือ URL เต็ม)
$connection = (string) config('database.default');
$dbConfig = (array) config("database.connections.{$connection}", []);
$database = (string) ($dbConfig['database'] ?? '');
$host = (string) ($dbConfig['host'] ?? ($connection === 'sqlite' ? '(ไฟล์ sqlite)' : '(ไม่ระบุ)'));

$out = new ConsoleOutput;
$out->writeln('<comment>migrate --force จะรันกับฐานปลายทาง:</comment>');
$out->writeln("  connection: {$connection}");
$out->writeln("  host:       {$host}");
$out->writeln("  database:   {$database}");

$confirmed = false;
$options = getopt('', ['yes', 'expect-db:']);

if (isset($options['yes']) && array_key_exists('expect-db', $options)
    && (string) $options['expect-db'] === $database && $database !== '') {
    // รันอัตโนมัติ: ยืนยันด้วยชื่อฐานที่ตรงกับปลายทางจริง
    $confirmed = true;
} elseif (isset($options['yes']) || array_key_exists('expect-db', $options)) {
    $out->writeln('<error>--expect-db ไม่ตรงกับชื่อฐานปลายทางด้านบน (หรือขาด --yes) — หยุด ไม่แตะฐานข้อมูล</error>');
} elseif (stream_isatty(STDIN)) {
    // รันแบบโต้ตอบ: รอคนพิมพ์ยืนยัน
    $out->write('<question>ยืนยันจะ migrate ฐานนี้? พิมพ์ yes เพื่อดำเนินการ: </question>');
    $answer = trim((string) fgets(STDIN));
    $confirmed = $answer === 'yes';
    if (! $confirmed) {
        $out->writeln('<error>ยกเลิก — ไม่แตะฐานข้อมูล</error>');
    }
} else {
    $out->writeln('<error>โหมดไม่โต้ตอบ: ต้องส่ง --yes พร้อม --expect-db=<ชื่อฐาน> ให้ตรงกับฐานปลายทาง (หรือรันแบบโต้ตอบเพื่อพิมพ์ยืนยัน) — ไม่แตะฐานข้อมูล</error>');
}

if (! $confirmed) {
    exit(1);
}

$input = new ArrayInput(['command' => 'migrate', '--force' => true]);
$status = $kernel->handle($input, $out);

$kernel->terminate($input, $status);

exit($status);
