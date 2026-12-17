import { ChannelType, type Client } from "discord.js";
import { expect, it, vi } from "vitest";

import type { CargoClient } from "../src/cargo.js";
import type { BotSettings } from "../src/settings.js";
import { deliverShareholderResolutions } from "../src/shareholder-resolutions.js";

const settings: BotSettings = {
  enabled: true, provider: "deepseek", model: "test", api_key: null, thinking: false, discord_ids: [],
  discord_shareholders_channel_id: "shareholders",
};

function fixture(publicChannel = false, canMention = true) {
  const send = vi.fn().mockResolvedValue({ id: "message" });
  const acknowledge = vi.fn().mockResolvedValue(undefined);
  const cargo = {
    shareholderResolutions: async () => ({
      data: [{ id: "resolution", number: "SR-2026-0001", change: "New memo", body: "Private details" }],
      meta: { register_url: "https://shareholders.example.test/shareholder/resolutions" },
    }),
    markShareholderResolutionDelivered: acknowledge,
  } as unknown as CargoClient;
  const everyone = {};
  const client = { user: { id: "bot" }, channels: { fetch: async () => ({
    type: ChannelType.GuildText, guild: { roles: { everyone } },
    permissionsFor: (target: unknown) => ({ has: () => target === everyone ? publicChannel : canMention }), send,
  }) } } as unknown as Client;

  return { send, acknowledge, cargo, client };
}

it("posts a numbered notice in the private channel and uses the same nonce on retry", async () => {
  const { send, acknowledge, cargo, client } = fixture();
  acknowledge.mockRejectedValueOnce(new Error("temporary API error"));
  await expect(deliverShareholderResolutions(client, cargo, settings)).rejects.toThrow("temporary API error");
  await deliverShareholderResolutions(client, cargo, settings);

  const [first, retry] = send.mock.calls.map(([call]) => call);
  expect(first.content).toContain("SR-2026-0001");
  expect(first.content).toContain("@everyone");
  expect(first.content).toContain("https://shareholders.example.test/shareholder/resolutions?number=SR-2026-0001");
  expect(first.content).not.toContain("Private details");
  expect(first.allowedMentions).toEqual({ parse: ["everyone"] });
  expect(first.enforceNonce).toBe(true);
  expect(retry.nonce).toBe(first.nonce);
  expect(acknowledge).toHaveBeenLastCalledWith("resolution", "shareholders", "message");
});

it("keeps notices queued until the bot can notify everyone in the private channel", async () => {
  const { send, acknowledge, cargo, client } = fixture(false, false);
  await expect(deliverShareholderResolutions(client, cargo, settings)).rejects.toThrow("mention @everyone");
  expect(send).not.toHaveBeenCalled();
  expect(acknowledge).not.toHaveBeenCalled();
});

it("keeps shareholder notices out of public channels", async () => {
  const { send, acknowledge, cargo, client } = fixture(true);
  await expect(deliverShareholderResolutions(client, cargo, settings)).rejects.toThrow("private server text channel");
  expect(send).not.toHaveBeenCalled();
  expect(acknowledge).not.toHaveBeenCalled();
});
