export interface CustomOfficeAgent {
  id: string;
  name: string;
  purpose: string;
  discord_guild_id: string | null;
  discord_channel_id: string | null;
  discord_error: string | null;
}
