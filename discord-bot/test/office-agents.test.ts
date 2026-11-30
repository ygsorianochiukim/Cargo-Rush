import { ChannelType, type Client, Collection, OverwriteType, PermissionFlagsBits } from "discord.js";
import { expect, it, vi } from "vitest";

import { officeAgentTopic, provisionOfficeAgents, sendOfficeLinkCode } from "../src/office-agents.js";

it("delivers the link code privately and reports closed DMs without returning the code", async () => {
  const code = "4cb9ea985f444dd07e6dfadb";
  const cargo = { startOfficeLink: vi.fn().mockResolvedValue(code) };
  const author = { id: "requester", tag: "requester.tag", send: vi.fn().mockResolvedValue(null) };

  await expect(sendOfficeLinkCode(cargo, author)).resolves.toBe("sent");
  expect(cargo.startOfficeLink).toHaveBeenCalledWith(author.id, author.tag);
  expect(author.send).toHaveBeenCalledWith({
    content: expect.stringContaining(code),
    allowedMentions: { parse: [] },
  });

  author.send.mockRejectedValueOnce(new Error("Cannot send messages to this user"));
  await expect(sendOfficeLinkCode(cargo, author)).resolves.toBe("dm_closed");
});

it("creates a private channel once and finds it again if reporting to Cargo Rush fails", async () => {
  const agent = {
    id: "01KB1DABTSWKKBW2SGF5W8A0EY",
    name: "Trip Queue Agent",
    discord_guild_id: "guild",
    discord_channel_id: null,
  };
  const channels = new Collection<string, object>();
  const everyoneCanView = vi.fn(() => false);
  const channel = {
    id: "channel", type: ChannelType.GuildText, topic: officeAgentTopic(agent.id),
    guild: { roles: { everyone: {} } },
    permissionsFor: () => ({ has: everyoneCanView }),
  };
  const create = vi.fn(async (_options: unknown) => {
    channels.set(channel.id, channel);
    return channel;
  });
  const client = {
    user: { id: "bot" },
    guilds: { cache: new Map([["guild", {
      id: "guild", available: true, channels: { fetch: async () => channels, create },
    }]]) },
    channels: { fetch: async () => channel },
  } as unknown as Client<true>;
  const finish = vi.fn().mockRejectedValueOnce(new Error("Cargo Rush is temporarily unavailable"));
  const cargo = { finishOfficeAgentChannel: finish };

  await expect(provisionOfficeAgents(client, cargo, [agent])).rejects.toThrow("temporarily unavailable");
  await provisionOfficeAgents(client, cargo, [agent]);

  expect(create).toHaveBeenCalledTimes(1);
  expect(create).toHaveBeenCalledWith(expect.objectContaining({
    name: "trip-queue-agent",
    type: ChannelType.GuildText,
    permissionOverwrites: [
      { id: "guild", type: OverwriteType.Role, deny: [PermissionFlagsBits.ViewChannel] },
      {
        id: "bot", type: OverwriteType.Member,
        allow: [PermissionFlagsBits.ViewChannel, PermissionFlagsBits.SendMessages, PermissionFlagsBits.ReadMessageHistory],
      },
    ],
  }));
  expect(finish).toHaveBeenLastCalledWith(agent.id, { channel_id: "channel" });

  everyoneCanView.mockReturnValue(true);
  await provisionOfficeAgents(client, cargo, [agent]);
  expect(create).toHaveBeenCalledTimes(1);
  expect(finish).toHaveBeenLastCalledWith(agent.id, { error: expect.stringContaining("private channel") });

  everyoneCanView.mockReturnValue(false);
  finish.mockClear();
  await provisionOfficeAgents(client, cargo, [{ ...agent, discord_guild_id: null }]);
  expect(finish).toHaveBeenNthCalledWith(1, agent.id, { guild_id: "guild" });
  expect(finish).toHaveBeenNthCalledWith(2, agent.id, { channel_id: "channel" });
});
