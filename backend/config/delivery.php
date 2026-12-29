<?php

// Auto Account Delivery — ส่งบัญชีจาก stock mhha_acc_db ให้ลูกค้าอัตโนมัติ
return [
    'enabled' => (bool) env('ACCOUNT_DELIVERY_ENABLED', false),

    'remind_after_minutes' => (int) env('ACCOUNT_DELIVERY_REMIND_MINUTES', 30),

    // กันขายซ้ำข้าม dispatch path (EasySlip auto-pass vs manual confirm): บล็อกงานส่งยอดเดียวกัน
    // บน conversation เดิมที่เพิ่งสร้างภายในกี่นาที
    'dedup_window_minutes' => (int) env('ACCOUNT_DELIVERY_DEDUP_MINUTES', 30),

    // เพดานจำนวนต่อรายการ กัน summary เพี้ยน (qty สูงผิดปกติ) จองรัวจน stock หมดในงานเดียว
    'max_qty' => (int) env('ACCOUNT_DELIVERY_MAX_QTY', 30),

    // ส่งบัญชีแบ่ง 2 รอบ (2 push) เมื่อจำนวนบัญชีถึงค่านี้: ครึ่งแรกได้เศษ (15 → 8+7), support ไปท้ายรอบสอง
    // แต่ละรอบปิด delivered/sold ของตัวเองทันทีที่ส่งถึง — รอบหลังพัง กดส่งใหม่ได้เฉพาะที่เหลือ
    'split_from' => (int) env('ACCOUNT_DELIVERY_SPLIT_FROM', 10),

    // หน่วง job จองสต๊อก+ส่งการ์ดปุ่ม เพื่อให้ข้อความ "ออเดอร์ใหม่!" จาก Telegram plugin
    // (ส่งใน executePlugins หลังตอบลูกค้า) ไปถึงก่อนการ์ดเสมอ — ปุ่มจะได้อยู่ล่างสุดของแชท
    'card_delay_seconds' => (int) env('ACCOUNT_DELIVERY_CARD_DELAY_SECONDS', 15),

    // ชั้น 2 fallback: เมื่อ regex ดึง total ได้แต่ items ว่าง เรียก utility_model ช่วยดึงรายการสินค้า
    // (ยัง gated ด้วย utility_model ต้องตั้งค่าไว้ก่อนถึงจะยิงจริง)
    'llm_item_fallback_enabled' => (bool) env('DELIVERY_LLM_ITEM_FALLBACK', true),

    // ข้อความที่ส่งให้ลูกค้าแทน credential เมื่อสินค้าเป็นเพจ (PAGE)
    // {customer} = ชื่อลูกค้าจากโปรไฟล์ LINE (ไม่มีชื่อจะตัด placeholder ทิ้ง)
    'support_link_template' => env('ACCOUNT_DELIVERY_SUPPORT_TEMPLATE') ?: "รบกวนคุณพี่อ่าน แล้วทำความเข้าใจตามขั้นตอนด้านล่างด้วยนะครับ\n\nรบกวนพี่ {customer} แจ้งทีมงาน Support เพิ่มเพจให้ได้เลยพร้อมกับจำนวนที่พี่ซื้อเพจไปนะครับ\n\nLINK LINE -> https://lin.ee/sTD5TQL\n\nID LINE SUPPORT -> @743ddeqy\n\nและ ท่านพี่มีคำถามเพิ่มเติมแจ้งทีมงาน Support ได้เลยครับ",

    // ข้อความปิดท้ายเมื่อออเดอร์มีแต่บัญชี (ไม่มีเพจ) — ชี้ช่องทาง Support เรื่องบัญชี/ตั้งค่า
    'account_support_template' => env('ACCOUNT_DELIVERY_ACCOUNT_SUPPORT_TEMPLATE') ?: "เรียนท่านพี่ ที่มีปัญหา ทางด้านบัญชี หรือ ต้องการให้ทีมงานช่วยตั้งค่า และสอบถามรายละเอียดต่างๆ รบกวนพี่แจ้งทีมงาน Support ได้เลยครับ\n\nLINK LINE -> https://lin.ee/sTD5TQL\n\nID LINE SUPPORT -> @743ddeqy\n\nท่านพี่มีคำถามเพิ่มเติมแจ้งทีมงาน Support ได้เลยครับ",

    // Auto-retry ตรวจสลิปซ้ำเมื่อ EasySlip คืน SLIP_PENDING (ธนาคารยังไม่ขึ้นธุรกรรม)
    // รูปสลิปเก็บถาวรบน R2 → re-verify URL เดิมได้โดยลูกค้าไม่ต้องส่งซ้ำ
    'pending_retry' => [
        'enabled' => (bool) env('SLIP_PENDING_RETRY_ENABLED', true),
        // วินาที: ระยะรอก่อน verify แต่ละรอบ (incremental). จำนวน element = จำนวนรอบ
        // ตรวจครบทุกรอบยัง pending → แจ้งแอดมิน. verify ที่ ~t+1.5น, +4.5น, +9.5น
        'delays' => [90, 180, 300],
    ],

    // บอทปล่อยบล็อก [[ORDER]]{json}[[/ORDER]] ท้ายข้อความสรุปยอด → ระบบตัดออกก่อนส่ง
    // แล้วใช้เป็นแหล่งความจริงของจำนวนสินค้าแทนการอ่านประโยคด้วย regex
    // ปิดไว้ก่อน เปิดพร้อมกับที่อัปเดตพรอมต์ flow 24 (ดู Task 11)
    'order_payload_enabled' => (bool) env('ORDER_PAYLOAD_ENABLED', false),

    // ส่งของแทนคนเมื่อผ่านด่านตายตัว + Decisions API (สวิตช์ตัวเดียวคือ bots.auto_send_mode — off|shadow|on)
    // ห้ามเพิ่มสวิตช์แยกอีก (จุดแก้ 1 ของใบสั่ง build): ร้านปิด = ให้คนกดเสมอ, PAGE = ส่งเองได้เมื่อผ่านทุกด่าน
    'auto_send' => [
        'decisions_model' => env('ACCOUNT_DELIVERY_AUTO_SEND_MODEL', 'google/gemini-decision-2'),
        'connect_timeout_seconds' => 3,
        'timeout_seconds' => 8,
        'min_match_score' => 0.85,
        'max_risk_score' => 0.25,
        'max_ambiguous_score' => 0.25,
        // เพดานจำนวนบัญชีต่องานที่ส่งเองได้ (ต้องไม่เกิน split_from - 1 เพื่อให้จบใน 1 push)
        'max_stock_qty' => 9,
        // เพดานยอดเงินต่องานที่ส่งเองได้ (บาท) — เกินนี้ให้คนตรวจอีกชั้น
        'max_amount' => 5000,
        // เพดานอายุงาน (นาที) นับจากเวลาที่สลิปผ่าน (created_at ของแถวสลิป) ถึงตอนตัดสิน —
        // งานค้างคิวนานเกินนี้ให้คนเช็คแชทว่าส่งไปแล้วหรือยัง (ค่าตายตัว ไม่เพิ่มสวิตช์/env)
        'max_age_minutes' => 15,
    ],
];
