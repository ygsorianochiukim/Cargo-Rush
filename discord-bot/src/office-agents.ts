import { ChannelType, type Client, OverwriteType, PermissionFlagsBits, type User } from "discord.js";

import { CargoApiError, type CargoClient } from "./cargo.js";
import { privateTextChannel } from "./channels.js";
import type { OfficeAgent } from "./settings.js";

export const OFFICE_AGENT_TOPIC_PREFIX = "Cargo Rush office agent ";

export function officeAgentTopic(id: string): string {
  return OFFICE_AGENT_TOPIC_PREFIX + id;
}

export async function sendOfficeLinkCode(
  cargo: Pick<CargoClient, "startOfficeLink">,
  author: Pick<User, "id" | "tag" | "send">,
): Promise<"sent" | "needs_approval" | "unavailable" | "dm_closed"> {
  let code: string;
  try {
    code = await cargo.startOfficeLink(author.id, author.tag);
  } catch (error) {
    return error instanceof CargoApiError && error.status === 403 ? "needs_approval" : "unavailable";
  }

  try {
    await author.send({
      content: "In Cargo Rush, open your account menu and choose Link Discord. Enter this code and confirm your Discord account:\n\n`" +
        code + "`\n\nThis code expires in 10 minutes.",
      allowedMentions: { parse: [] },
    });
    return "sent";
  } catch {
    return "dm_closed";
  }
}

export async function provisionOfficeAgents(
  client: Client<true>,
  cargo: Pick<CargoClient, "finishOfficeAgentChannel">,
  agents: OfficeAgent[],
  assistantChannel?: string | null,
): Promise<void> {
  for (const agent of agents) {
    if (agent.discord_channel_id !== null) continue;

    let guildId = agent.discord_guild_id;
    if (guildId === null) {
      if (client.guilds.cache.size === 1) {
        guildId = client.guilds.cache.values().next().value?.id ?? null;
      } else if (assistantChannel) {
        guildId = (await privateTextChannel(client, assistantChannel).catch(() => null))?.guildId ?? null;
      }
    }

    if (guildId === null) {
      await cargo.finishOfficeAgentChannel(agent.id, { error: "Choose a Discord server for this agent in Virtual Office." });
      continue;
    }

    const guild = client.guilds.cache.get(guildId);
    if (!guild?.available) {
      await cargo.finishOfficeAgentChannel(agent.id, { error: "The bot cannot reach the selected Discord server." });
      continue;
    }
    if (agent.discord_guild_id === null) {
      try {
        await cargo.finishOfficeAgentChannel(agent.id, { guild_id: guild.id });
      } catch (error) {
        if (error instanceof CargoApiError && error.status === 409) continue;
        throw error;
      }
    }

    const topic = officeAgentTopic(agent.id);
    let channelId: string;
    try {
      // The topic lets a retry recover the same channel if Discord created it before Cargo Rush received the ID.
      const existing = (await guild.channels.fetch()).find((channel) =>
        channel?.type === ChannelType.GuildText && channel.topic === topic);
      if (existing) {
        channelId = existing.id;
      } else {
        const slug = agent.name.toLowerCase().normalize("NFKD").replace(/[\u0300-\u036f]/g, "")
          .replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "");
        const channel = await guild.channels.create({
          name: slug || "agent-" + agent.id.slice(-8).toLowerCase(),
          type: ChannelType.GuildText,
          topic,
          permissionOverwrites: [
            { id: guild.id, type: OverwriteType.Role, deny: [PermissionFlagsBits.ViewChannel] },
            {
              id: client.user.id, type: OverwriteType.Member,
              allow: [PermissionFlagsBits.ViewChannel, PermissionFlagsBits.SendMessages, PermissionFlagsBits.ReadMessageHistory],
            },
          ],
          reason: "Virtual Office agent created in Cargo Rush",
        });
        channelId = channel.id;
      }
      await privateTextChannel(client, channelId);
    } catch {
      await cargo.finishOfficeAgentChannel(agent.id, {
        error: "Could not prepare a private channel. Check the bot’s Manage Channels and message permissions, and keep View Channel disabled for @everyone.",
      });
      continue;
    }

    await cargo.finishOfficeAgentChannel(agent.id, { channel_id: channelId });
  }
}
