-- sanitize-staging-db.sql — bot-fb Cloudflare migration (Plan Task 6)
--
-- ล้างข้อมูลจริง/งานค้างบน Neon Branch `cf-staging` หลังสร้าง branch จาก
-- production เพื่อให้ระบบทดสอบส่งข้อความถึงลูกค้าจริง/กลุ่ม Telegram จริง
-- ไม่ได้ ครบทั้ง 6 ตาราง (Design Spec §6.2):
--   1. bots                          : ล้าง token/secret ปิด auto delivery
--   2. flow_plugins (telegram)       : ปิด + ล้าง access_token/chat_id ใน config
--   3. bot_settings                  : ปิด follow-up และ outage recovery
--   4. user_settings                 : ล้าง LINE credentials และ EasySlip token
--   5. jobs                          : TRUNCATE (งาน production ที่โคลนมา)
--   6. account_deliveries / follow_up_approvals : ปิดแถว pending ให้ terminal
--
-- GUARD: ต้องมีตาราง sentinel `cloudflare_staging_guard` ที่มีแถวค่า
-- 'cf-staging' เท่านั้น จึงจะรันต่อ — ตารางนี้สร้าง "เฉพาะ" บน branch
-- cf-staging (คำสั่งด้านล่าง) ถ้ารันสคริปต์นี้ผิดเชื่อม production จะ abort
-- ทั้ง transaction ทันที
--
-- วิธีรัน (psql, หยุดทันทีเมื่อ error):
--   psql "$STAGING_DB_URL" -v ON_ERROR_STOP=1 -f cloudflare/scripts/sanitize-staging-db.sql
--
-- ห้ามรันผ่าน URL ใด ๆ ที่ไม่ใช่ staging ห้าม hardcode connection string
-- ลงไฟล์หรือบรรทัดคำสั่ง (ส่งผ่าน env เท่านั้น)

BEGIN;

-- ---------------------------------------------------------------------------
-- GUARD (fail-closed)
-- ---------------------------------------------------------------------------
DO $guard$
DECLARE
    v_marker text;
BEGIN
    IF current_database() ILIKE '%prod%' THEN
        RAISE EXCEPTION 'SANITIZE ABORTED: connected database "%" looks like production', current_database();
    END IF;

    BEGIN
        SELECT marker INTO STRICT v_marker FROM cloudflare_staging_guard LIMIT 1;
    EXCEPTION
        WHEN undefined_table THEN
            RAISE EXCEPTION 'SANITIZE ABORTED: guard table cloudflare_staging_guard does not exist. Create it ONLY on the cf-staging Neon branch, then re-run: CREATE TABLE cloudflare_staging_guard (marker text NOT NULL); INSERT INTO cloudflare_staging_guard (marker) VALUES (''cf-staging'')';
        WHEN no_data_found THEN
            RAISE EXCEPTION 'SANITIZE ABORTED: cloudflare_staging_guard is empty (expected the row marker=''cf-staging'')';
    END;

    IF v_marker <> 'cf-staging' THEN
        RAISE EXCEPTION 'SANITIZE ABORTED: guard marker is "%", expected ''cf-staging''', v_marker;
    END IF;
END
$guard$;

-- ---------------------------------------------------------------------------
-- 1. bots: ล้าง LINE/Facebook credentials และปิดส่งบัญชีอัตโนมัติ
-- ---------------------------------------------------------------------------
UPDATE bots
SET channel_access_token = NULL,
    channel_secret = NULL,
    auto_delivery_enabled = false;

-- ---------------------------------------------------------------------------
-- 2. flow_plugins: ปิดปลั๊กอิน Telegram ทั้งหมด และล้าง token/chat_id
--    ใน JSON config (กันแจ้งเตือนเข้ากลุ่ม Telegram จริง)
-- ---------------------------------------------------------------------------
UPDATE flow_plugins
SET enabled = false
WHERE type = 'telegram';

UPDATE flow_plugins
SET config = (config::jsonb - 'access_token' - 'chat_id')::json
WHERE type = 'telegram'
  AND config IS NOT NULL;

-- ---------------------------------------------------------------------------
-- 3. bot_settings: ปิดระบบติดตามลูกค้าและ outage recovery
-- ---------------------------------------------------------------------------
UPDATE bot_settings
SET follow_up_enabled = false,
    outage_recovery_enabled = false;

-- ---------------------------------------------------------------------------
-- 4. user_settings: ล้าง LINE credentials และ EasySlip token
-- ---------------------------------------------------------------------------
UPDATE user_settings
SET line_channel_access_token = NULL,
    line_channel_secret = NULL,
    easyslip_api_token = NULL;

-- ---------------------------------------------------------------------------
-- 5. jobs: ล้างงาน production ที่ถูกโคลนมาพร้อม branch
--    (กัน worker staging เผลอประมวลผลงานจริง เช่น ส่งข้อความ/คิว LLM)
-- ---------------------------------------------------------------------------
TRUNCATE TABLE jobs;

-- ---------------------------------------------------------------------------
-- 6. account_deliveries: ปิดแถวที่ยังไม่จบ (reserving/reserved/delivering/
--    delivery_unknown) เป็น 'canceled' — ค่าตรง AccountDelivery::STATUS_CANCELED
--    เพื่อไม่ให้ delivery:remind หรือ reconcile ทำงานซ้ำบน staging
-- ---------------------------------------------------------------------------
UPDATE account_deliveries
SET status = 'canceled'
WHERE status IN ('reserving', 'reserved', 'delivering', 'delivery_unknown');

-- 6b. follow_up_approvals: ปิดแถวที่ยังไม่จบ — pending/editing เป็น 'expired',
--     approved/sending เป็น 'cancelled' (ค่าตรง FollowUpApproval::STATUS_*)
--     และหยุด Telegram delivery state ที่ยังไม่เสร็จ
UPDATE follow_up_approvals
SET status = 'expired',
    expires_at = now(),
    telegram_delivery_state = 'unknown'
WHERE status IN ('pending', 'editing');

UPDATE follow_up_approvals
SET status = 'cancelled',
    expires_at = now(),
    telegram_delivery_state = 'unknown'
WHERE status IN ('approved', 'sending');

-- ---------------------------------------------------------------------------
-- VERIFICATION (informational — ทุกตัวควรเป็น 0)
-- ---------------------------------------------------------------------------
SELECT 'bots_with_tokens' AS check_name, count(*) AS remaining
FROM bots
WHERE channel_access_token IS NOT NULL OR channel_secret IS NOT NULL
UNION ALL
SELECT 'telegram_plugins_enabled_or_with_config', count(*)
FROM flow_plugins
WHERE type = 'telegram'
  AND (enabled = true OR config::text ILIKE '%access_token%' OR config::text ILIKE '%chat_id%')
UNION ALL
SELECT 'bot_settings_enabled', count(*)
FROM bot_settings
WHERE follow_up_enabled = true OR outage_recovery_enabled = true
UNION ALL
SELECT 'user_settings_with_tokens', count(*)
FROM user_settings
WHERE line_channel_access_token IS NOT NULL
   OR line_channel_secret IS NOT NULL
   OR easyslip_api_token IS NOT NULL
UNION ALL
SELECT 'jobs_remaining', count(*) FROM jobs
UNION ALL
SELECT 'account_deliveries_open', count(*)
FROM account_deliveries
WHERE status IN ('reserving', 'reserved', 'delivering', 'delivery_unknown')
UNION ALL
SELECT 'follow_up_approvals_open', count(*)
FROM follow_up_approvals
WHERE status IN ('pending', 'editing', 'approved', 'sending');

COMMIT;
