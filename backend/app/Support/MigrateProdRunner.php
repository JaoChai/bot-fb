<?php

namespace App\Support;

/**
 * ตัวรัน migrate ใน subprocess — เขียน stdout/stderr ลงไฟล์ชั่วคราวแทนการอ่าน
 * pipe ทันที เพราะการอ่าน stdout จนจบก่อนแล้วค่อยอ่าน stderr ทำให้ค้าง
 * (deadlock): โปรเซสลูกเขียน stderr ยาวจน pipe เต็ม ขณะที่ parent ยังอ่าน
 * stdout อยู่ ทั้งสองฝั่งรอกันไม่จบ ไฟล์ชั่วคราวไม่มีขนาดจำกัดจาก pipe
 * โปรเซสลูกเขียนยาวแค่ไหนก็รันจบเอง · ไม่มี timeout เพราะ migration บนฐาน
 * จริงอาจรันนาน ห้ามตัดกลางทาง
 */
class MigrateProdRunner
{
    /**
     * รันคำสั่ง รอจนจบ แล้วคืน exit code กับ output สองทาง
     *
     * @param  list<string>  $command
     * @param  array<string, string>  $env  ค่าว่าง = สืบทอด env ของโปรเซสปัจจุบัน
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public static function run(string $cwd, array $command, array $env): array
    {
        $stdout = tmpfile();
        if ($stdout === false) {
            throw new \RuntimeException('เปิดไฟล์ชั่วคราวสำหรับ stdout ไม่สำเร็จ');
        }

        $stderr = tmpfile();
        if ($stderr === false) {
            fclose($stdout);

            throw new \RuntimeException('เปิดไฟล์ชั่วคราวสำหรับ stderr ไม่สำเร็จ');
        }

        $pipes = [];
        $proc = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr],
            $pipes,
            $cwd,
            $env === [] ? null : $env,
        );
        if (! is_resource($proc)) {
            fclose($stdout);
            fclose($stderr);

            throw new \RuntimeException('เริ่มโปรเซส migrate ไม่สำเร็จ');
        }
        fclose($pipes[0]);

        $exit = proc_close($proc); // รอจนโปรเซสลูกจบ ไม่มี timeout

        rewind($stdout);
        $stdoutText = (string) stream_get_contents($stdout);
        fclose($stdout);

        rewind($stderr);
        $stderrText = (string) stream_get_contents($stderr);
        fclose($stderr); // tmpfile ลบไฟล์ตัวเองเมื่อปิด

        return ['exit' => $exit, 'stdout' => $stdoutText, 'stderr' => $stderrText];
    }
}
