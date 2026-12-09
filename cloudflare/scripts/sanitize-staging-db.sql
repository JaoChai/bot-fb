-- sanitize-staging-db.sql — bot-fb Cloudflare migration (Plan Task 6, แก้ตาม QA review I3)
--
-- ล้างข้อมูลจริง/งานค้างบน Neon Branch `cf-staging` หลังสร้าง branch จาก
-- production เพื่อให้ระบบทดสอบ "ส่งข้อความถึงลูกค้าจริง/กลุ่ม Telegram จริง
-- ไม่ได้" และ "ไม่มีข้อมูลส่วนตัวของลูกค้าจริงหลงเหลือ" (PDPA)
--
-- ชื่อตาราง/คอลัมน์ทั้งหมดตรวจจาก migration และ model จริงของ repo
-- (database/migrations/*) ไม่ใช่การเดา:
--   1. bots                          : ล้าง token/secret ปิด auto delivery
--                                      ปิด webhook_url + webhook_forwarder_enabled
--   2. flow_plugins (telegram)       : ปิด + ล้าง access_token/chat_id ใน config
--   3. bot_settings                  : ปิด follow-up และ outage recovery
--   4. bot_hitl_settings             : ปิด lead_recovery_enabled
--   5. user_settings                 : ล้าง LINE credentials และ EasySlip token
--   6. TRUNCATE ข้อมูลลูกค้า/งานค้าง  : conversations, messages, customer_profiles
--                                      (ชื่อ เบอร์ ไอดี LINE/FB ข้อความจริง), งาน
--                                      follow-up/aggregation/lease, คำสั่งซื้อ/สลิป,
--                                      log ที่เก็บข้อความลูกค้า, failed_jobs,
--                                      job_batches, cache/cache_locks (payload
--                                      aggregation + rate limit ต่อลูกค้า),
--                                      sessions/personal_access_tokens/
--                                      password_reset_tokens (QA N2 — ไม่แตะ users),
--                                      ตาราง legacy/backup ที่มีเฉพาะบน production
--                                      (verified_payment_events, checkout_sessions,
--                                      checkout_consent_acceptances และอีก 6 + อีก 32
--                                      ที่เจอ 2026-12-09 รอบ S1 — ดูรายละเอียดข้าง TRUNCATE)
--
-- GUARD (fail-closed): ต้องมีตาราง sentinel `cloudflare_staging_guard` ที่มี
-- แถวค่า 'cf-staging' เท่านั้น จึงจะรันต่อ ตารางนี้สร้าง "เฉพาะ" บน branch
-- cf-staging (คำสั่งด้านล่าง) — ห้ามสร้าง sentinel บน production DB เด็ดขาด
-- ถ้ารันสคริปต์นี้ผิดเชื่อม production จะ abort ทั้ง transaction ทันที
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
-- 1. bots: ล้าง LINE/Facebook credentials ปิดส่งบัญชีอัตโนมัติ
--    และปิด webhook/webhook forwarder (คอลัมน์จริงจาก create_bots_table +
--    add_connection_fields_to_bots_table) กัน staging ยิง webhook ออกนอก
-- ---------------------------------------------------------------------------
UPDATE bots
SET channel_access_token = NULL,
    channel_secret = NULL,
    auto_delivery_enabled = false,
    webhook_url = NULL,
    webhook_forwarder_enabled = false;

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
-- 4. bot_hitl_settings: ปิด lead recovery (คอลัมน์จริงจาก
--    create_bot_hitl_settings_table และ expand_lead_recovery_for_customer_follow_up)
-- ---------------------------------------------------------------------------
UPDATE bot_hitl_settings
SET lead_recovery_enabled = false;

-- ---------------------------------------------------------------------------
-- 5. user_settings: ล้าง LINE credentials และ EasySlip token
-- ---------------------------------------------------------------------------
UPDATE user_settings
SET line_channel_access_token = NULL,
    line_channel_secret = NULL,
    easyslip_api_token = NULL;

-- ---------------------------------------------------------------------------
-- 6. ลบข้อมูลลูกค้าจริง + งานค้างที่ถูกโคลนมาพร้อม branch (TRUNCATE)
--    รวมทุกตารางที่มี FK อ้างถึงกันไว้ในคำสั่งเดียว (Postgres เรียก TRUNCATE
--    พร้อมกันได้เฉพาะตารางที่อ้างถึงกันครบ) — ตรวจ FK ครบจาก migrations:
--      messages/conversations/customer_profiles : ข้อความจริง, ไอดี LINE/FB,
--          ชื่อ/เบอร์/อีเมล รูป, memory_notes/context/tags
--      lead_recovery_logs + follow_up_approvals + follow_up_sales_signals :
--          ข้อความที่ส่ง/ร่างข้อความตามลูกค้า, customer_key, telegram ids
--      message_aggregation_groups + conversation_response_leases :
--          message_ids จริง + lease owner tokens ของ aggregation pipeline
--      orders + order_items : raw_extraction/notes ที่ดึงจากข้อความลูกค้า
--      slip_verifications : receiver_account + raw_response จาก EasySlip
--      account_deliveries + account_delivery_items : ผูกกับ conversation/slip
--      injection_attempts_log : user_input ดิบของลูกค้า
--      rag_cache : query_text/query_embedding/response จากคำถามลูกค้าจริง
--      reply_phase_timings : telemetry ราย conversation (ไร้ตารางแม่ค้างอยู่)
--      activity_logs : metadata/description อาจอ้างข้อมูลลูกค้า
--      notifications : data payload บัตร Telegram (มีร่างข้อความถึงลูกค้า)
--      idempotency_keys : response_payload webhook (มีไอดี LINE/ผู้ส่ง)
--      failed_jobs + job_batches : payload งานที่มีข้อความลูกค้า
--      cache + cache_locks : pending aggregation payloads + rate limit keys
--      sessions + personal_access_tokens + password_reset_tokens : session/API
--          token/reset token ของผู้ใช้จริงที่โคลนมา (กัน session หรือ token
--          เดิมยังใช้ยืนยันตัวตนบน staging ได้) — ไม่แตะ users (QA N2: ข้อมูล
--          แอดมิน, ตั้งค่าใหม่เองได้) — ทั้งสามตารางไม่มี FK ออก/เข้า (sessions.user_id
--          เป็น index ล้วน, personal_access_tokens เป็น morphs) จึง TRUNCATE รวมได้
--      ตาราง legacy/backup ที่มี "เฉพาะบน production จริง" ไม่ได้ถูกสร้างจาก
--          migrations ปัจจุบัน (เจอตอนรันจริงบน Neon 2026-12-09 — transaction
--          ก่อนหน้า abort ที่ verified_payment_events) ที่อ้าง FK ถึงข้อมูลลูกค้า
--          หรือเก็บ token/secret/ข้อความลูกค้า ต้อง TRUNCATE ในคำสั่งเดียวกัน:
--          verified_payment_events (FK→messages/conversations/orders/...),
--          checkout_sessions (FK→conversations/messages),
--          checkout_consent_acceptances (FK→messages),
--          conversations_backup_20261123_notes (memory_notes ลูกค้า),
--          failed_jobs_backup_20261029 (payload งาน), 
--          bots_backup_20261019_handover_msg (token/secret/webhook_url),
--          personal_access_tokens_backup_20261030_testlock (token),
--          cache_locks_backup_20261113_stale_schedule (lock keys),
--          commerce_safety_shadow_observations (reason อาจอ้างข้อความลูกค้า),
--          payment_effects (FK→verified_payment_events — งานส่งต่อ payment event)
--          (ห้ามใช้ CASCADE — ถ้าเจอตารางที่อ้างถึงกันไม่ครบให้ error ชัด ๆ
--          แล้วเพิ่มชื่อเข้าลิสต์นี้ ไม่ลามลบเงียบ ๆ)
-- ---------------------------------------------------------------------------
TRUNCATE TABLE
    messages,
    conversations,
    customer_profiles,
    lead_recovery_logs,
    follow_up_approvals,
    follow_up_sales_signals,
    message_aggregation_groups,
    conversation_response_leases,
    orders,
    order_items,
    slip_verifications,
    account_deliveries,
    account_delivery_items,
    injection_attempts_log,
    rag_cache,
    reply_phase_timings,
    activity_logs,
    notifications,
    idempotency_keys,
    failed_jobs,
    job_batches,
    cache,
    cache_locks,
    sessions,
    personal_access_tokens,
    password_reset_tokens,
    verified_payment_events,
    checkout_sessions,
    checkout_consent_acceptances,
    conversations_backup_20261123_notes,
    failed_jobs_backup_20261029,
    bots_backup_20261019_handover_msg,
    personal_access_tokens_backup_20261030_testlock,
    cache_locks_backup_20261113_stale_schedule,
    commerce_safety_shadow_observations,
    payment_effects,
--      เพิ่ม 2026-12-09 จากผลตรวจจริงบน cf-staging (S1, นับ count(*) ต่อตาราง
--      พบ 32 ตาราง legacy/backup/snapshot ที่ sanitize รอบก่อนไม่ครอบคลุม —
--      ตรวจจากชื่อคอลัมน์เท่านั้น): users_backup (email/password/remember_token
--      ของบัญชีจริง), document_chunks/documents_backup (content/embedding/
--      metadata เอกสาร KB รวม identity), flows_backup (system_prompt),
--      bot_settings_backup (slip_receiver_account), bots_backup (ตั้งค่า router),
--      product_stocks_backup, pv2000_v2_snapshot (content/embedding/price),
--      prompt_deployments (FK→flows/bots ซึ่งไม่ถูก TRUNCATE จึงรวมกลุ่มนี้ได้)
    users_backup_20261030_testlock,
    bots_backup_20261102_router,
    bot_settings_backup_20261122_followup_auto,
    document_chunks_backup_20261110_idv,
    document_chunks_backup_20261110_pv2000,
    document_chunks_backup_20261110_pv2000_v1,
    document_chunks_backup_20261112_identity_support,
    document_chunks_backup_20261123_price,
    document_chunks_backup_20261125_whyprice,
    documents_backup_20261110_idv,
    documents_backup_20261110_pv2000,
    documents_backup_20261110_pv2000_v1,
    documents_backup_20261112_identity_support,
    documents_backup_20261123_price,
    documents_backup_20261125_whyprice,
    flows_backup_20260925_v31,
    flows_backup_20261009_splitset,
    flows_backup_20261017_identity,
    flows_backup_20261110_bmoff,
    flows_backup_20261110_g3d,
    flows_backup_20261110_pv2000,
    flows_backup_20261110_pv2000_v1,
    flows_backup_20261110_terms_url,
    flows_backup_20261111_g3d_general,
    flows_backup_20261112_identity_support,
    flows_backup_20261123_prompt,
    flows_backup_20261125_promptv36,
    flows_backup_20261125_whyprice,
    flows_backup_20261201_promptv37,
    product_stocks_backup_20261110_pv2000,
    pv2000_v2_snapshot_20261110,
    prompt_deployments;

-- 6b. jobs: ล้างงาน production ที่โคลนมา (กัน worker staging เผลอประมวลผล
--     งานจริง เช่น ส่งข้อความ/คิว LLM)
TRUNCATE TABLE jobs;

-- ---------------------------------------------------------------------------
-- VERIFICATION (informational — ทุกตัวควรเป็น 0)
-- ---------------------------------------------------------------------------
SELECT 'bots_with_tokens_or_webhook' AS check_name, count(*) AS remaining
FROM bots
WHERE channel_access_token IS NOT NULL
   OR channel_secret IS NOT NULL
   OR webhook_url IS NOT NULL
   OR webhook_forwarder_enabled = true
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
SELECT 'bot_hitl_lead_recovery_enabled', count(*)
FROM bot_hitl_settings
WHERE lead_recovery_enabled = true
UNION ALL
SELECT 'user_settings_with_tokens', count(*)
FROM user_settings
WHERE line_channel_access_token IS NOT NULL
   OR line_channel_secret IS NOT NULL
   OR easyslip_api_token IS NOT NULL
UNION ALL
SELECT 'customer_conversations_remaining', count(*) FROM conversations
UNION ALL
SELECT 'customer_messages_remaining', count(*) FROM messages
UNION ALL
SELECT 'customer_profiles_remaining', count(*) FROM customer_profiles
UNION ALL
SELECT 'follow_up_rows_remaining', count(*) FROM follow_up_approvals
UNION ALL
SELECT 'orders_remaining', count(*) FROM orders
UNION ALL
SELECT 'slip_verifications_remaining', count(*) FROM slip_verifications
UNION ALL
SELECT 'failed_jobs_remaining', count(*) FROM failed_jobs
UNION ALL
SELECT 'job_batches_remaining', count(*) FROM job_batches
UNION ALL
SELECT 'cache_rows_remaining', count(*) FROM cache
UNION ALL
SELECT 'jobs_remaining', count(*) FROM jobs
UNION ALL
SELECT 'sessions_remaining', count(*) FROM sessions
UNION ALL
SELECT 'personal_access_tokens_remaining', count(*) FROM personal_access_tokens
UNION ALL
SELECT 'password_reset_tokens_remaining', count(*) FROM password_reset_tokens
UNION ALL
SELECT 'verified_payment_events_remaining', count(*) FROM verified_payment_events
UNION ALL
SELECT 'checkout_sessions_remaining', count(*) FROM checkout_sessions
UNION ALL
SELECT 'checkout_consent_acceptances_remaining', count(*) FROM checkout_consent_acceptances
UNION ALL
SELECT 'conversations_backup_notes_remaining', count(*) FROM conversations_backup_20261123_notes
UNION ALL
SELECT 'failed_jobs_backup_remaining', count(*) FROM failed_jobs_backup_20261029
UNION ALL
SELECT 'bots_backup_handover_remaining', count(*) FROM bots_backup_20261019_handover_msg
UNION ALL
SELECT 'personal_access_tokens_backup_remaining', count(*) FROM personal_access_tokens_backup_20261030_testlock
UNION ALL
SELECT 'cache_locks_backup_remaining', count(*) FROM cache_locks_backup_20261113_stale_schedule
UNION ALL
SELECT 'commerce_safety_shadow_remaining', count(*) FROM commerce_safety_shadow_observations
UNION ALL
SELECT 'payment_effects_remaining', count(*) FROM payment_effects
UNION ALL
SELECT 'users_backup_testlock_remaining', count(*) FROM users_backup_20261030_testlock
UNION ALL
SELECT 'bots_backup_router_remaining', count(*) FROM bots_backup_20261102_router
UNION ALL
SELECT 'bot_settings_backup_followup_remaining', count(*) FROM bot_settings_backup_20261122_followup_auto
UNION ALL
SELECT 'document_chunks_backup_remaining', (SELECT count(*) FROM document_chunks_backup_20261110_idv)
 + (SELECT count(*) FROM document_chunks_backup_20261110_pv2000)
 + (SELECT count(*) FROM document_chunks_backup_20261110_pv2000_v1)
 + (SELECT count(*) FROM document_chunks_backup_20261112_identity_support)
 + (SELECT count(*) FROM document_chunks_backup_20261123_price)
 + (SELECT count(*) FROM document_chunks_backup_20261125_whyprice)
UNION ALL
SELECT 'documents_backup_remaining', (SELECT count(*) FROM documents_backup_20261110_idv)
 + (SELECT count(*) FROM documents_backup_20261110_pv2000)
 + (SELECT count(*) FROM documents_backup_20261110_pv2000_v1)
 + (SELECT count(*) FROM documents_backup_20261112_identity_support)
 + (SELECT count(*) FROM documents_backup_20261123_price)
 + (SELECT count(*) FROM documents_backup_20261125_whyprice)
UNION ALL
SELECT 'flows_backup_remaining', (SELECT count(*) FROM flows_backup_20260925_v31)
 + (SELECT count(*) FROM flows_backup_20261009_splitset)
 + (SELECT count(*) FROM flows_backup_20261017_identity)
 + (SELECT count(*) FROM flows_backup_20261110_bmoff)
 + (SELECT count(*) FROM flows_backup_20261110_g3d)
 + (SELECT count(*) FROM flows_backup_20261110_pv2000)
 + (SELECT count(*) FROM flows_backup_20261110_pv2000_v1)
 + (SELECT count(*) FROM flows_backup_20261110_terms_url)
 + (SELECT count(*) FROM flows_backup_20261111_g3d_general)
 + (SELECT count(*) FROM flows_backup_20261112_identity_support)
 + (SELECT count(*) FROM flows_backup_20261123_prompt)
 + (SELECT count(*) FROM flows_backup_20261125_promptv36)
 + (SELECT count(*) FROM flows_backup_20261125_whyprice)
 + (SELECT count(*) FROM flows_backup_20261201_promptv37)
UNION ALL
SELECT 'product_stocks_backup_remaining', count(*) FROM product_stocks_backup_20261110_pv2000
UNION ALL
SELECT 'pv2000_v2_snapshot_remaining', count(*) FROM pv2000_v2_snapshot_20261110
UNION ALL
SELECT 'prompt_deployments_remaining', count(*) FROM prompt_deployments;

COMMIT;
