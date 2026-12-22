<?php

namespace App\Support;

/**
 * ตรรกะตัดสินใจของด่านยืนยัน migrate:prod — แยกจาก scripts/migrate-prod.php
 * เพื่อทดสอบได้โดยไม่ต้องมี TTY จริง
 *
 * กติกา: ส่ง --yes/--expect-db/--expect-host มาแล้วต้องตรงปลายทางทั้งหมดจึง PROCEED —
 * ถ้าส่งมาแล้วไม่ครบหรือไม่ตรง (แม้บนเทอร์มินัลจริง) ต้อง REFUSE ทันที ห้ามไปถาม yes ต่อ
 * เพราะฐานที่ผู้ใช้ตั้งใจกับฐานที่จะ migrate ไม่ตรงกัน — การถาม yes ใช้เฉพาะเมื่อ
 * ไม่ได้ส่ง flags ใด ๆ มาเลย (และเป็น TTY)
 */
class MigrateProdGate
{
    public const PROCEED = 'proceed';

    public const ASK = 'ask';

    public const REFUSE = 'refuse';

    /**
     * @param  array<string, mixed>  $options  ผลของ getopt (มี/ไม่มี yes, expect-db, expect-host)
     * @param  array{host: string, database: string}  $gate  ปลายทางฝั่ง write หลังแปลง URL แล้ว
     * @param  bool  $isTty  STDIN เป็นเทอร์มินัลจริงหรือไม่
     * @param  callable(): string|null  $prompt  อ่านคำตอบจากเทอร์มินัล (ใช้เมื่อ ASK)
     * @return array{confirmed: bool, mode: string, reason: string}
     */
    public static function decide(array $options, array $gate, bool $isTty, ?callable $prompt = null): array
    {
        $flagsGiven = isset($options['yes']) || isset($options['expect-db']) || isset($options['expect-host']);

        if (isset($options['yes'], $options['expect-db'], $options['expect-host'])
            && (string) $options['expect-db'] === $gate['database']
            && (string) $options['expect-host'] === $gate['host']) {
            return ['confirmed' => true, 'mode' => self::PROCEED, 'reason' => 'flags_match'];
        }

        if ($flagsGiven) {
            // ส่ง expected มาแล้วแต่ไม่ครบ/ไม่ตรง → REFUSE ทุกโหมด ห้ามถาม yes ต่อ
            $missing = [];
            if (! isset($options['yes'])) {
                $missing[] = '--yes';
            }
            if (! isset($options['expect-db'])) {
                $missing[] = '--expect-db';
            }
            if (! isset($options['expect-host'])) {
                $missing[] = '--expect-host';
            }

            $parts = [];
            if ($missing !== []) {
                $parts[] = 'ขาด '.implode(', ', $missing);
            }
            if (isset($options['expect-db']) && (string) $options['expect-db'] !== $gate['database']) {
                $parts[] = '--expect-db ไม่ตรงกับชื่อฐานปลายทาง';
            }
            if (isset($options['expect-host']) && (string) $options['expect-host'] !== $gate['host']) {
                $parts[] = '--expect-host ไม่ตรงกับ host ปลายทาง';
            }

            return ['confirmed' => false, 'mode' => self::REFUSE, 'reason' => implode(' · ', $parts)];
        }

        if ($isTty) {
            // โหมดโต้ตอบล้วน — ถาม yes รับเฉพาะคำตอบ yes เท่านั้น (ส่งคำถามให้ prompt ด้วย)
            $question = 'ยืนยันจะ migrate ฐานนี้? พิมพ์ yes เพื่อดำเนินการ: ';
            $answer = $prompt !== null ? trim((string) $prompt($question)) : '';
            $confirmed = $answer === 'yes';

            return [
                'confirmed' => $confirmed,
                'mode' => self::ASK,
                'reason' => $confirmed ? 'interactive_yes' : 'interactive_refused',
            ];
        }

        return ['confirmed' => false, 'mode' => self::REFUSE, 'reason' => 'โหมดไม่โต้ตอบ: ต้องส่ง --yes พร้อม --expect-db=<ชื่อฐาน> และ --expect-host=<host> ให้ตรงกับฐานปลายทาง (หรือรันแบบโต้ตอบเพื่อพิมพ์ยืนยัน)'];
    }
}
