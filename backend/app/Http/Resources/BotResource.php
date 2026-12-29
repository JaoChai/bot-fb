<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BotResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isOwner = $request->user()?->id === $this->user_id;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status,
            'channel_type' => $this->channel_type,
            'page_id' => $this->page_id,
            'webhook_url' => $this->webhook_url,

            // Channel credentials - always masked, reveal via separate endpoint
            'channel_access_token' => $this->channel_access_token ? '••••••••' : null,
            'channel_secret' => $this->channel_secret ? '••••••••' : null,
            'credentials_visible' => $isOwner,

            // LLM Settings
            'system_prompt' => $this->system_prompt,
            'llm_temperature' => $this->llm_temperature,
            'llm_max_tokens' => $this->llm_max_tokens,
            'context_window' => $this->context_window,

            // LLM Models (from Connection Settings UI)
            'primary_chat_model' => $this->primary_chat_model,
            'fallback_chat_model' => $this->fallback_chat_model,
            'utility_model' => $this->utility_model,
            'reasoning_effort' => $this->reasoning_effort,

            // Support Router (Luna Decisions) settings
            'support_router_mode' => $this->support_router_mode ?? 'off',
            'support_router_model' => $this->support_router_model,
            'support_handover_message' => $this->support_handover_message,

            // Knowledge Base (RAG) Settings
            'kb_enabled' => $this->kb_enabled ?? false,
            'kb_relevance_threshold' => $this->kb_relevance_threshold ?? 0.7,
            'kb_max_results' => $this->kb_max_results ?? 3,

            // Auto handover setting
            'auto_handover' => $this->auto_handover ?? false,

            // Auto account delivery setting
            'auto_delivery_enabled' => $this->auto_delivery_enabled ?? false,
            'auto_send_mode' => $this->auto_send_mode ?? 'off',

            // Stats
            'total_conversations' => $this->total_conversations ?? 0,
            'total_messages' => $this->total_messages ?? 0,
            'last_active_at' => $this->last_active_at?->toISOString(),

            // Relationships
            'settings' => $this->whenLoaded('settings'),
            'default_flow' => $this->whenLoaded('defaultFlow'),
            'knowledge_base' => new KnowledgeBaseResource($this->whenLoaded('knowledgeBase')),

            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
