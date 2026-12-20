// API Response Types

// Contract-derived types for the auth + chat slice. Source of truth:
// contracts/openapi.yaml (operations login / listConversations /
// listConversationMessages + the MessageSent / ConversationUpdated
// broadcasts). Regenerate with `npm run contract:check`; do not hand-edit
// src/types/generated/auth-chat.ts.
import type { components, operations } from './generated/auth-chat';

export interface ApiResponse<T = unknown> {
  data: T;
  message?: string;
  meta?: PaginationMeta;
}

export interface ApiError {
  message: string;
  errors?: Record<string, string[]>;
  status: number;
}

export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface PaginatedResponse<T> extends ApiResponse<T[]> {
  meta: PaginationMeta;
}

// Auth Types — contract-covered: User is the contract's LoginUser, the login
// envelope is the contract's flat LoginResponse, and LoginCredentials is the
// login request body. The exported names are unchanged, so no call site
// churns; the shapes now come from the contract instead of being hand-copied.
export type User = components['schemas']['LoginUser'];

export type LoginCredentials = operations['login']['requestBody']['content']['application/json'];

export interface RegisterCredentials {
  name: string;
  email: string;
  password: string;
  password_confirmation: string;
}

export type AuthResponse = components['schemas']['LoginResponse'];

// Bot Types
export type ReasoningEffort = 'low' | 'medium' | 'high';

// Support Router (Luna Decisions)
export type SupportRouterMode = 'off' | 'shadow' | 'on';

// Model discovered via GET /models (ModelCapabilityService)
export interface AvailableModel {
  model_id: string;
  name: string;
  provider: string;
  description: string;
  supports_vision: boolean;
  supports_reasoning: boolean;
  is_decisions_model?: boolean;
  context_length: number;
  max_output_tokens: number;
  pricing_prompt: number;
  pricing_completion: number;
  source: 'api' | 'config' | 'api+config';
}

export interface Bot {
  id: number;
  name: string;
  description: string | null;
  status: 'active' | 'inactive' | 'paused';
  channel_type: 'line' | 'facebook' | 'testing' | 'telegram';
  webhook_url: string;
  auto_handover: boolean;
  auto_delivery_enabled: boolean;
  // Multi-model LLM configuration
  primary_chat_model: string | null;
  fallback_chat_model: string | null;
  utility_model: string | null;
  reasoning_effort: ReasoningEffort | null;
  // Support Router (Luna Decisions)
  support_router_mode: SupportRouterMode;
  support_router_model: string | null;
  support_handover_message: string | null;
  system_prompt: string | null;
  llm_temperature: number;
  llm_max_tokens: number;
  context_window: number;
  // Knowledge Base Settings
  kb_enabled: boolean;
  kb_relevance_threshold: number;
  kb_max_results: number;
  // Stats
  total_conversations: number;
  total_messages: number;
  last_active_at: string | null;
  // Relationships
  settings?: BotSettings;
  // Owner info (loaded for admins)
  user?: {
    id: number;
    name: string;
    email: string;
  };
  // Admins (loaded for owners)
  admins?: User[];
  created_at: string;
  updated_at: string;
}

// Connection/Bot creation data
export interface CreateConnectionData {
  name: string;
  channel_type: 'line' | 'facebook' | 'testing' | 'telegram';
  primary_chat_model?: string;
  fallback_chat_model?: string;
  utility_model?: string;
  reasoning_effort?: ReasoningEffort;
  support_router_mode?: SupportRouterMode;
  support_router_model?: string | null;
  support_handover_message?: string | null;
  channel_access_token?: string;
  channel_secret?: string;
  auto_handover?: boolean;
  auto_delivery_enabled?: boolean;
}

// Connection/Bot update data
export interface UpdateConnectionData {
  name?: string;
  status?: 'active' | 'inactive' | 'paused';
  channel_type?: 'line' | 'facebook' | 'testing' | 'telegram';
  primary_chat_model?: string;
  fallback_chat_model?: string;
  utility_model?: string;
  reasoning_effort?: ReasoningEffort;
  support_router_mode?: SupportRouterMode;
  support_router_model?: string | null;
  support_handover_message?: string | null;
  channel_access_token?: string;
  channel_secret?: string;
  auto_handover?: boolean;
  auto_delivery_enabled?: boolean;
}

/**
 * Server defaults for the outage texts (response-only). Stored overrides that
 * are null mean "inherit from here"; outage_defaults itself is never sent on PUT.
 */
export interface OutageTextDefaults {
  outage_recovery_message_th: string;
  outage_recovery_message_en: string;
  outage_down_message: string;
}

// Team holidays ("วันหยุดทีมงาน") — PR 2 per the Tech Lead plan §4. Contract:
// GET/POST /api/bots/{bot}/holidays, PUT/DELETE /api/bots/{bot}/holidays/{holiday}.
// Dates are YYYY-MM-DD inclusive on both ends, read in the bot's
// response_hours_timezone; `status` is computed by the backend.
export type BotHolidayStatus = 'upcoming' | 'active' | 'past';

export interface BotHoliday {
  id: number;
  bot_id: number;
  name: string | null;
  start_date: string;
  end_date: string;
  // Null = silent mode: the bot stops replying but sends no holiday message.
  message: string | null;
  status: BotHolidayStatus;
  created_at: string;
  updated_at: string;
}

export interface BotHolidaysResponse {
  data: BotHoliday[];
  meta?: { timezone: string; today: string };
}

export interface BotHolidayPayload {
  name: string | null;
  start_date: string;
  end_date: string;
  message: string | null;
}

export interface BotHolidayUpdatePayload extends BotHolidayPayload {
  id: number;
}

// Customer follow-up — contract-derived aliases (backend B5/B6, web F1a).
// Shapes come from the generated contract only; nothing hand-copied here.
export type CustomerFollowUpRules = components['schemas']['CustomerFollowUpRules'];
export type CustomerFollowUpCapabilities = components['schemas']['CustomerFollowUpCapabilities'];

// The settings response carries these four keys since the backend feature
// (CustomerFollowUpSettingsFields). The production API predates the feature,
// so every consumer treats them as optional (D123).
type FollowUpSettingsFields = components['schemas']['CustomerFollowUpSettingsFields'];

// Bot Settings Types
export interface BotSettings {
  id: number;
  bot_id: number;
  // Usage limits
  daily_message_limit: number;
  per_user_limit: number;
  rate_limit_per_minute: number;
  max_tokens_per_response: number;
  // HITL settings
  hitl_enabled: boolean;
  hitl_triggers: string[] | null;
  // Lead Recovery settings
  lead_recovery_enabled: boolean;
  lead_recovery_timeout_hours: number;
  lead_recovery_mode: 'static' | 'ai';
  lead_recovery_message: string | null;
  lead_recovery_max_attempts: number;
  // Response hours
  response_hours_enabled: boolean;
  response_hours: Record<string, { start: string; end: string }[]> | null;
  response_hours_timezone: string;
  offline_message: string | null;
  // Auto-responses
  welcome_message: string | null;
  fallback_message: string | null;
  rate_limit_bot_message: string | null;
  rate_limit_user_message: string | null;
  typing_indicator: boolean;
  typing_delay_ms: number;
  // Content moderation
  blocked_keywords: string[] | null;
  // Analytics
  analytics_enabled: boolean;
  save_conversations: boolean;
  // Language and style
  language: 'th' | 'en' | 'zh' | 'ja' | 'ko';
  response_style: 'professional' | 'casual' | 'friendly' | 'formal';
  // Conversation management
  auto_archive_days: number | null;
  // Multiple bubbles
  multiple_bubbles_enabled: boolean;
  multiple_bubbles_min: number;
  multiple_bubbles_max: number;
  multiple_bubbles_delimiter: string | null;
  wait_multiple_bubbles_enabled: boolean;
  wait_multiple_bubbles_ms: number;
  // Smart aggregation
  smart_aggregation_enabled: boolean;
  smart_min_wait_ms: number;
  smart_max_wait_ms: number;
  smart_early_trigger_enabled: boolean;
  smart_per_user_learning_enabled: boolean;
  // Reply sticker
  reply_sticker_enabled: boolean;
  reply_sticker_message: string | null;
  reply_sticker_mode: string;
  reply_sticker_ai_prompt: string | null;
  // Slip verification settings
  slip_verification_enabled: boolean;
  slip_receiver_account: string | null;
  slip_amount_tolerance: number;
  slip_success_message: string | null;
  slip_fail_message: string | null;
  // Outage notices (null override = inherit outage_defaults)
  outage_recovery_enabled: boolean;
  outage_recovery_message_th: string | null;
  outage_recovery_message_en: string | null;
  outage_down_message: string | null;
  // Response-only: server defaults for null overrides (never part of the PUT payload)
  outage_defaults: OutageTextDefaults;
  // Customer follow-up, optional: the API returns none of the four keys before
  // the backend feature ships; absent keys read off/approve (D123)
  follow_up_enabled?: FollowUpSettingsFields['follow_up_enabled'];
  follow_up_mode?: FollowUpSettingsFields['follow_up_mode'];
  follow_up_started_at?: FollowUpSettingsFields['follow_up_started_at'];
  follow_up_capabilities?: FollowUpSettingsFields['follow_up_capabilities'];
  // Auto-assignment settings
  auto_assignment_enabled: boolean;
  auto_assignment_mode: 'round_robin' | 'load_balanced';
  auto_assignment_max_per_admin: number | null;
  created_at: string;
  updated_at: string;
}

// Knowledge Base Types
export interface KnowledgeBase {
  id: number;
  bot_id: number;
  name: string;
  description: string | null;
  document_count: number;
  chunk_count: number;
  embedding_model: string;
  embedding_dimensions: number;
  documents?: Document[];
  created_at: string;
  updated_at: string;
}

export interface Document {
  id: number;
  knowledge_base_id: number;
  filename: string;
  original_filename: string;
  mime_type: string;
  file_size: number;
  file_size_formatted: string;
  status: 'pending' | 'processing' | 'completed' | 'failed';
  error_message: string | null;
  chunk_count: number;
  created_at: string;
  updated_at: string;
}

// Flow Types
interface FlowKnowledgeBase {
  id: number;
  name: string;
  kb_top_k: number;
  kb_similarity_threshold: number;
}

export interface Flow {
  id: number;
  bot_id: number;
  name: string;
  description: string | null;
  system_prompt: string;
  temperature: number;
  max_tokens: number;
  knowledge_bases?: FlowKnowledgeBase[];
  is_default: boolean;
  created_at: string;
  updated_at: string;
}

export interface FlowTemplate {
  id: string;
  name: string;
  description: string;
  system_prompt: string;
  temperature: number;
  language: string;
}

export interface CreateFlowKnowledgeBaseData {
  id: number;
  kb_top_k?: number;
  kb_similarity_threshold?: number;
}

export interface CreateFlowData {
  name: string;
  description?: string;
  system_prompt: string;
  temperature?: number;
  max_tokens?: number;
  knowledge_bases?: CreateFlowKnowledgeBaseData[];
  is_default?: boolean;
}

export type UpdateFlowData = Partial<CreateFlowData>;

// Semantic Search Types
export interface SearchResult {
  id: number;
  document_id: number;
  document_name: string;
  content: string;
  chunk_index: number;
  similarity: number;
  metadata: Record<string, unknown> | null;
}

export interface SearchResponse {
  query: string;
  results: SearchResult[];
  count: number;
  message?: string;
}

// Conversation Types

export type VipSource = 'vip_auto' | 'vip_manual';

// Note/Memory types
export interface ConversationNote {
  id: string;
  content: string;
  type: 'note' | 'memory' | 'reminder';
  source?: VipSource | null;
  created_by: number | null;
  created_at: string;
  updated_at: string;
}

export interface CreateNoteData {
  content: string;
  type?: 'note' | 'memory' | 'reminder';
}

export interface UpdateNoteData {
  content: string;
  type?: 'note' | 'memory' | 'reminder';
}

export interface AddTagsData {
  tags: string[];
}

export interface CustomerProfile {
  id: number;
  external_id: string;
  channel_type: 'line' | 'facebook' | 'demo' | 'telegram';
  display_name: string | null;
  picture_url: string | null;
  phone: string | null;
  email: string | null;
  interaction_count: number;
  first_interaction_at: string | null;
  last_interaction_at: string | null;
  metadata: Record<string, unknown> | null;
  tags: string[];
  notes: string | null;
  created_at: string;
  updated_at: string;
}

export interface VipCustomer {
  customer_profile_id: number;
  display_name: string | null;
  picture_url: string | null;
  channel_type: string | null;
  order_count: number;
  total_amount: number;
  last_order_at: string | null;
  note_content: string;
  note_source: VipSource;
  bot_id: number;
}

export interface VipCustomersResponse {
  data: VipCustomer[];
}

/**
 * Contract Message (schema `Message`), adapted for the client:
 * - `type` keeps the legacy display-only values 'photo' | 'voice' |
 *   'contact' | 'poll' that channel adapters switch on. The backend never
 *   sends them today (the contract enum ends at postback), but removing
 *   them would break rendering code outside this card's scope.
 * - The usage-tracking keys stay optional: optimistic and echo-derived
 *   messages are built client-side without them. API responses always
 *   carry them (contract: required, nullable).
 */
export type Message = Omit<
  components['schemas']['Message'],
  'type' | 'cached_tokens' | 'reasoning_tokens' | 'reasoning_content'
> & {
  type: components['schemas']['Message']['type'] | 'photo' | 'voice' | 'contact' | 'poll';
  cached_tokens?: number | null;
  reasoning_tokens?: number | null;
  reasoning_content?: string | null;
};

/**
 * Contract Conversation (schema `Conversation`), adapted for the client:
 * - `customer_profile` / `assigned_user` are typed with the existing manual
 *   CustomerProfile / User shapes (the contract leaves them untyped objects).
 * - `last_message` uses the client Message alias (see above).
 * - Optional fields the UI reads but the resource does not send today are
 *   kept as tolerated extras (telegram headers, assignment bookkeeping,
 *   eager relations) so existing components compile unchanged.
 */
export type Conversation = Omit<
  components['schemas']['Conversation'],
  'customer_profile' | 'assigned_user' | 'last_message' | 'memory_notes'
> & {
  customer_profile?: CustomerProfile | null;
  assigned_user?: User | null;
  last_message?: Message | null;
  memory_notes: ConversationNote[] | null;
  telegram_chat_type?: 'private' | 'group' | 'supergroup' | 'channel' | null;
  telegram_chat_title?: string | null;
  assignment_method?: 'manual' | 'claimed' | 'auto' | null;
  assigned_at?: string | null;
  bot?: Bot;
  current_flow?: Flow;
  messages?: Message[];
};

export interface ConversationStatusCounts {
  active: number;
  closed: number;
  handover: number;
  total: number;
  needs_response?: number;
  waiting_customer?: number;
}

export interface ConversationFilters {
  status?: string | string[];
  channel_type?: string;
  telegram_chat_type?: string | string[];
  is_handover?: boolean;
  assigned_user_id?: number;
  tags?: string[];
  search?: string;
  from_date?: string;
  to_date?: string;
  sort_by?: 'last_message_at' | 'created_at' | 'message_count' | 'status';
  sort_direction?: 'asc' | 'desc';
  per_page?: number;
  page?: number;
}

// User Settings Types
export interface UserSettings {
  line_configured: boolean;
  line_channel_secret_masked: string | null;
  line_channel_access_token_masked: string | null;
  easyslip_configured: boolean;
  easyslip_token_masked: string | null;
  quiet_hours_enabled: boolean;
  quiet_hours_start: string; // 'HH:MM'
  quiet_hours_end: string; // 'HH:MM'
}

export interface TestConnectionResponse {
  success: boolean;
  message: string;
  bot_name?: string;
  quota?: { used: number | null; max: number | null; remaining: number | null };
}

// Cost Analytics Types
interface CostSummary {
  total_responses: number;
  total_cost: number;
  total_prompt_tokens: number;
  total_completion_tokens: number;
  avg_cost_per_response: number;
  today_cost: number;
  week_cost: number;
  month_cost: number;
  // Enhanced cost tracking (OpenRouter Best Practice)
  total_actual_cost?: number;
  total_cached_tokens?: number;
  total_reasoning_tokens?: number;
  cost_savings?: number | null;
  enhanced_data_coverage?: number;
}

interface CostByModel {
  model_used: string | null;
  response_count: number;
  total_cost: number;
  prompt_tokens: number;
  completion_tokens: number;
}

export interface CostTimeSeries {
  period: string;
  response_count: number;
  total_cost: number;
  prompt_tokens: number;
  completion_tokens: number;
}

interface CostByBot {
  bot_id: number;
  bot_name: string;
  response_count: number;
  total_cost: number;
}

export interface CostAnalyticsData {
  summary: CostSummary;
  by_model: CostByModel[];
  time_series: CostTimeSeries[];
  by_bot: CostByBot[] | null;
  period: {
    from: string;
    to: string;
    group_by: 'day' | 'week' | 'month';
  };
}

export interface CostAnalyticsFilters {
  from_date?: string;
  to_date?: string;
  group_by?: 'day' | 'week' | 'month';
  bot_id?: number;
}

// Dashboard Types
interface DashboardSummary {
  total_bots: number;
  active_bots: number;
  total_conversations: number;
  active_conversations: number;
  messages_today: number;
  messages_yesterday?: number;
  vip_customers: number;
  vip_total_spent: number;
}

export interface DashboardBotSummary {
  id: number;
  name: string;
  status: 'active' | 'inactive' | 'paused';
  channel_type: 'line' | 'facebook' | 'testing' | 'telegram';
  last_active_at: string | null;
  conversation_count: number;
  active_conversations: number;
  handover_count: number;
  messages_today: number;
}

export interface DashboardData {
  summary: DashboardSummary;
  bots: DashboardBotSummary[];
}

// Product Stock
export interface ProductStock {
  id: number;
  name: string;
  slug: string;
  aliases: string[];
  in_stock: boolean;
  display_order: number;
  created_at: string;
  updated_at: string;
}

// Orders
interface OrderItem {
  id: number;
  order_id: number;
  product_name: string;
  category: string;
  quantity: number;
  unit_price: number | null;
  subtotal: number | null;
}

export interface Order {
  id: number;
  bot_id: number;
  conversation_id: number;
  customer_profile_id: number | null;
  message_id: number | null;
  total_amount: number;
  payment_method: string | null;
  status: string;
  channel_type: string | null;
  raw_extraction: Record<string, unknown> | null;
  notes: string | null;
  created_at: string;
  updated_at: string;
  items: OrderItem[];
  customer_profile?: {
    id: number;
    display_name: string | null;
    picture_url: string | null;
  };
}

interface OrderSummary {
  total_orders: number;
  total_revenue: number;
  today_orders: number;
  today_revenue: number;
  yesterday_orders?: number;
  yesterday_revenue?: number;
  this_week_orders: number;
  this_week_revenue: number;
  this_month_orders: number;
  this_month_revenue: number;
  all_time_orders?: number;
  all_time_revenue?: number;
}

export interface OrderTimeSeries {
  date: string;
  orders: number;
  revenue: number;
}

export interface OrderSummaryData {
  summary: OrderSummary;
  time_series: OrderTimeSeries[];
}

export interface CustomerOrderBreakdown {
  customer_profile_id: number;
  customer_name: string;
  picture_url: string | null;
  order_count: number;
  total_spent: number;
  last_order_at: string;
  is_vip: boolean;
}

export interface ProductOrderBreakdown {
  product_name: string;
  category: string;
  quantity_sold: number;
  total_revenue: number;
  order_count: number;
}

export interface OrderFilters {
  bot_id?: number;
  start_date?: string;
  end_date?: string;
  status?: string;
  category?: string;
  customer_profile_id?: number;
  search?: string;
  page?: number;
  per_page?: number;
}

// Slips
export interface Slip {
  id: number;
  created_at: string;
  status: string;
  status_label: string;
  amount: number | null;
  trans_ref: string | null;
  receiver_account: string | null;
  conversation_id: number | null;
  customer_name: string | null;
  raw: Record<string, unknown> | null;
}

interface SlipSummary {
  total_amount_passed: number;
  count_total: number;
  count_abnormal: number;
  count_system_error: number;
}

interface SlipMeta extends PaginationMeta {
  summary: SlipSummary;
}

export interface SlipsResponse {
  data: Slip[];
  meta: SlipMeta;
}

export interface SlipFilters {
  bot_id?: number;
  status?: string;
  date_from?: string;
  date_to?: string;
  search?: string;
  page?: number;
  per_page?: number;
}
