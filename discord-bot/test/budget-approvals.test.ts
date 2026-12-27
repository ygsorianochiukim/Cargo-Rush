import { ChannelType, type Client } from "discord.js";
import { expect, it, vi } from "vitest";

import { deliverBudgetApprovals } from "../src/budget-approvals.js";
import type { CargoClient } from "../src/cargo.js";
import type { BotSettings } from "../src/settings.js";

const settings: BotSettings = {
  enabled: false, provider: "deepseek", model: "test", api_key: null, thinking: false, discord_ids: [],
  budget_approvals_enabled: true, discord_budget_channel_id: "budget",
};
const pending = {
  id: "01kdnm8mqq0000000000000000", title: "Fuel", purpose: "Dispatch fuel", amount_cents: 150025,
  needed_on: null, requester_name: "Treasury", reviewer_name: null, status: "pending", message_id: null,
};

function fixture(publicChannel = false) {
  const send = vi.fn().mockResolvedValue({ id: "new-card" });
  const edit = vi.fn().mockResolvedValue(undefined);
  const acknowledge = vi.fn().mockResolvedValue(undefined);
  const cargo = {
    budgetApprovals: async () => ({ data: [
      { ...pending, transfer_destination: "checking" },
      { ...pending, id: "decided", status: "declined", message_id: "old-card", reviewer_name: "CEO" },
    ] }),
    budgetApprovalAction: acknowledge,
  } as unknown as CargoClient;
  const client = { channels: { fetch: async () => ({
    type: ChannelType.GuildText, guild: { roles: { everyone: {} } },
    permissionsFor: () => ({ has: () => publicChannel }), send, messages: { edit },
  }) } } as unknown as Client;
  return { send, edit, acknowledge, cargo, client };
}

it("posts budget decisions as buttons and closes cards decided in Cargo Rush", async () => {
  const { send, edit, acknowledge, cargo, client } = fixture();
  await deliverBudgetApprovals(client, cargo, settings);
  const posted = send.mock.calls[0]?.[0];
  expect(posted.embeds[0].toJSON()).toMatchObject({
    title: "Fund transfer · Fuel", fields: expect.arrayContaining([{ name: "Transfer", value: "Savings → Checking" }]),
  });
  expect(posted.components[0].toJSON().components.map((button: { label: string }) => button.label))
    .toEqual(["Approve", "Decline", "Link Cargo Rush"]);
  expect(posted.allowedMentions).toEqual({ parse: [] });
  expect(posted.enforceNonce).toBe(true);
  expect(acknowledge).toHaveBeenCalledWith(`${pending.id}/delivered`, { channel_id: "budget", message_id: "new-card" });
  expect(edit).toHaveBeenCalledWith("old-card", expect.objectContaining({ components: [] }));
  expect(acknowledge).toHaveBeenCalledWith("decided/resolved", { channel_id: "budget", message_id: "old-card" });
});

it("keeps budget requests out of public channels", async () => {
  const { send, edit, acknowledge, cargo, client } = fixture(true);
  await expect(deliverBudgetApprovals(client, cargo, settings)).rejects.toThrow("private server text channel");
  expect(send).not.toHaveBeenCalled();
  expect(edit).not.toHaveBeenCalled();
  expect(acknowledge).not.toHaveBeenCalled();
});

it("posts a closed card when approval precedes the first delivery", async () => {
  const { send, acknowledge, cargo, client } = fixture();
  cargo.budgetApprovals = async () => ({ data: [{ ...pending, status: "approved", reviewer_name: "OIC" }] });
  await deliverBudgetApprovals(client, cargo, settings);
  expect(send.mock.calls[0]?.[0].components).toEqual([]);
  expect(send.mock.calls[0]?.[0].embeds[0].toJSON().fields).toContainEqual({ name: "Decided by", value: "OIC" });
  expect(acknowledge).toHaveBeenCalledWith(`${pending.id}/delivered`, { channel_id: "budget", message_id: "new-card" });
});
