<?php

// Telescope ปิดเป็นค่าเริ่มต้นของ repo นี้ (แตกต่างจาก default ของ package ที่เปิด)
// เปิดได้เฉพาะเมื่อตั้ง TELESCOPE_ENABLED=true ชัดเจนใน .env ของเครื่องนั้น
//
// เหตุผล (เหตุ 20 ธ.ค. 2026): Telescope จด event ของคำสั่ง artisan (รวม migrate
// ที่ไม่ได้อยู่ในรายการ ignore ของมัน) แล้วพยายาม INSERT ลง telescope_entries
// ตอน terminate — บนฐานที่ไม่มีตารางนี้ (เครื่อง dev ที่ยังไม่ publish migration
// หรือฐานจริงที่ไม่เคยมี) มันพังเงียบ ๆ ทุกคำสั่งใน log และในเคสที่ transaction
// ยังค้างอยู่จะกลายเป็น 25P02 จน migrate ล้ม
return [

    'enabled' => env('TELESCOPE_ENABLED', false),

];
