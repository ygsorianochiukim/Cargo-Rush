export type AssistantProvider = 'deepseek' | 'openai';
export type AssistantBotRole = 'accountant' | 'administrator';

export type AssistantChannelField =
  | 'discord_assistant_channel_id'
  | 'discord_finance_channel_id'
  | 'discord_finance_alerts_channel_id'
  | 'discord_billing_channel_id'
  | 'discord_budget_channel_id'
  | 'discord_shareholders_channel_id'
  | 'discord_hr_channel_id';

export interface DiscordBotConfiguration extends Record<AssistantChannelField, string | null> {
  enabled: boolean;
  daily_funds_email?: string | null;
  discord_finance_actions?: boolean;
  discord_payment_alert_pesos: number | null;
  discord_billing_guild_id: string | null;
}

export interface DiscordBotSettings extends DiscordBotConfiguration {
  paired: boolean;
  chat_configured: boolean;
  discord_status: AssistantDiscordStatus | null;
  test_alert?: DiscordTestAlert | null;
  manual_daily_funds?: boolean;
  daily_funds_email_ready?: boolean;
}

export type DailyFundPeriod = 'yesterday' | 'today';

export interface DailyFundPreview {
  date: string;
  channel: string;
  email: string | null;
  email_ready: boolean;
  preview_key: string;
  lines: string[];
}

export interface DailyFundDelivery {
  discord_failed: boolean;
  email_status: 'disabled' | 'unavailable' | 'failed' | 'already_sent' | 'sent';
  changes: number;
  message_url: string | null;
}

export interface DiscordTestAlert {
  id: string;
  target: 'hr' | 'finance';
  status: 'queued' | 'delivered' | 'failed' | 'expired';
  message_url: string | null;
}

export interface AssistantDiscordUser {
  id: string;
  discord_id: string;
  label: string | null;
  may_confirm_receipts: boolean;
  added_at: string | null;
}

export interface AssistantSettings {
  enabled: boolean;
  provider: AssistantProvider;
  model: string | null;
  model_in_use: string;
  has_key: boolean;
  key_needs_replacement?: boolean;
  key_hint: string | null;
  thinking: boolean;
  has_discord_token: boolean;
  discord_token_needs_replacement?: boolean;
  discord_token_hint: string | null;
  bot_role: AssistantBotRole;
  providers: { value: AssistantProvider; label: string; default_model: string }[];
  bot_roles: AssistantBotRole[];
  discord_status: AssistantDiscordStatus | null;
  token: { issued: boolean; created_at: string | null; last_used_at: string | null };
  discord_users: AssistantDiscordUser[];
  pairings: AssistantPairing[];
}

export interface AssistantPairing {
  id: string;
  code: string;
  ip_address: string | null;
  requested_at: string | null;
  expires_at: string;
}

export interface AssistantSettingsPayload extends Partial<Record<AssistantChannelField, string | null>> {
  enabled?: boolean;
  llm_provider?: AssistantProvider;
  llm_model?: string | null;
  llm_thinking?: boolean;
  bot_role?: AssistantBotRole;
  api_key?: string;
  clear_key?: boolean;
  discord_token?: string;
  clear_discord_token?: boolean;
  discord_payment_alert_pesos?: number | null;
}

export interface AssistantDiscordStatus {
  state: 'online' | 'connecting' | 'no_token' | 'refused';
  tag?: string | null;
  servers?: number | null;
  invite_url?: string | null;
  error?: string | null;
  finance_error?: string | null;
  hr_error?: string | null;
  billing_error?: string | null;
  budget_error?: string | null;
  shareholders_error?: string | null;
  guilds?: { id: string; name: string }[];
  reported_at: string;
}
