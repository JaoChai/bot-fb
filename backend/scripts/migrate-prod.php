<?php

// migrate ด้วยค่าที่ตรงกับ production เสมอ ไม่ว่า .env ของเครื่องจะตั้งอย่างไร
// ใช้ผ่าน composer: `composer migrate:prod` (รันได้เหมือนกันทั้ง Windows และ Linux)
//
// ค่าที่บังคับ:
// - TELESCOPE_ENABLED=false — กัน Telescope จด event ระหว่าง migrate แล้วเขียน
//   telescope_entries ใส่ฐานที่ไม่มีตารางนี้ (เหตุ 20 ธ.ค. 2026: 25P02 +
//   telescope_entries ทำ migrate ล้ม)
// - DB_EMULATE_PREPARES=true — ค่าเดียวกับ production (native prepares เสี่ยง
//   พังเมื่อผ่าน connection pooler)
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

$status = $kernel->handle(
    $input = new ArrayInput(['command' => 'migrate', '--force' => true]),
    new ConsoleOutput
);

$kernel->terminate($input, $status);

exit($status);
