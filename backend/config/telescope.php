<?php

// Telescope ปิดเป็นค่าเริ่มต้นของ repo นี้ (แตกต่างจาก default ของ package ที่เปิด)
// เปิดได้เฉพาะเมื่อตั้ง TELESCOPE_ENABLED=true ชัดเจนใน .env ของเครื่องนั้น
//
// เหตุผล: Telescope จด event ของคำสั่ง artisan (รวม migrate ที่ไม่ได้อยู่ใน
// รายการ ignore ของมัน) แล้วพยายาม INSERT ลง telescope_entries ตอน terminate —
// บนฐานที่ไม่มีตารางนี้เกิด error SQLSTATE[42P01] ใน laravel.log (reproduce ได้
// ซ้ำ ๆ, migrate ยัง exit 0) ที่ migrate ล้มด้วย 25P02 บน production 20 ธ.ค. 2026
// ยังเชื่อมโยงกลไกไม่ได้ จึงยังถือเป็นข้อสมมติที่ยืนยันไม่ได้
return [

    'enabled' => env('TELESCOPE_ENABLED', false),

];
