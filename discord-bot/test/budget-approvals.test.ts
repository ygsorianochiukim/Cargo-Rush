import { ChannelType, type Client, type Interaction } from "discord.js";
import { expect, it, vi } from "vitest";

import { deliverBudgetApprovals, reviewBudgetRequest } from "../src/budget-approvals.js";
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

function fixture(publicChannel = false, destination = "checking") {
  const send = vi.fn().mockResolvedValue({ id: "new-card" });
  const edit = vi.fn().mockResolvedValue(undefined);
  const acknowledge = vi.fn().mockResolvedValue(undefined);
  const cargo = {
    budgetApprovals: async () => ({ data: [
      { ...pending, transfer_destination: destination },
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

it("uses only decision buttons for channel-approved cash advances and keeps the real Discord actor", async () => {
  const { send, cargo, client, acknowledge } = fixture();
  const advance = { ...pending, kind: "cash_advance", channel_approval: true };
  cargo.budgetApprovals = async () => ({ data: [advance, { ...advance, kind: "loan" }] });
  await deliverBudgetApprovals(client, cargo, settings);
  const buttons = send.mock.calls[0]?.[0].components[0].toJSON().components;
  expect(buttons.map((b: { label: string }) => b.label)).toEqual(["Approve", "Decline"]);
  expect(send.mock.calls[1]?.[0].components[0].toJSON().components).toHaveLength(3);
  const edit = vi.fn().mockResolvedValue(undefined);
  const interaction = {
    inGuild: () => true, isModalSubmit: () => false, isButton: () => true,
    channelId: "budget", customId: buttons[0].custom_id, user: { id: "channel-user" },
    client: { channels: client.channels, user: { id: "bot" } },
    message: { author: { id: "bot" }, id: "advance", edit }, deferReply: vi.fn(), editReply: vi.fn(),
  } as unknown as Interaction;
  acknowledge.mockResolvedValueOnce({ data: { ...advance, status: "approved" } });
  await reviewBudgetRequest(interaction, cargo);
  expect(acknowledge).toHaveBeenCalledWith(`${pending.id}/decision`, {
    channel_id: "budget", message_id: "advance", discord_user_id: "channel-user", status: "approved",
  });
  expect(edit).toHaveBeenCalledWith(expect.objectContaining({ components: [] }));
  const { client: publicClient } = fixture(true);
  acknowledge.mockClear();
  await reviewBudgetRequest({
    ...interaction, client: { channels: publicClient.channels, user: { id: "bot" } },
  } as unknown as Interaction, cargo);
  expect(acknowledge).not.toHaveBeenCalled();
});

it("shows how approval affects cash before a reviewer decides", async () => {
  const { send, cargo, client } = fixture();
  cargo.budgetApprovals = async () => ({ data: [
    { ...pending, budget_subcategory: "Operational" }, { ...pending, id: "loan", kind: "loan" },
  ] });
  await deliverBudgetApprovals(client, cargo, settings);
  expect(send.mock.calls[0]?.[0].embeds[0].toJSON().fields).toEqual(expect.arrayContaining([
    { name: "Budget funding", value: "Savings → Cash on hand" }, { name: "Subcategory", value: "Operational" },
  ]));
  expect(send.mock.calls[1]?.[0].embeds[0].toJSON().fields).toContainEqual({
    name: "After approval", value: "Release separately in Cargo Rush under Fund releases.",
  });
});

it("distinguishes approved, declined and released requests without adding payment buttons", async () => {
  const { edit, acknowledge, cargo, client } = fixture();
  const advance = { ...pending, kind: "cash_advance", status: "approved", message_id: "advance-card" };
  cargo.budgetApprovals = async () => ({ data: [
    advance, { ...advance, id: "second", message_id: "declined-card", status: "declined" },
    { ...advance, id: "third", message_id: "released-card", released: true },
  ] });
  await deliverBudgetApprovals(client, cargo, settings);
  const cards = edit.mock.calls.map(([, message]) => message.embeds[0].toJSON());
  expect(cards[0].fields).toContainEqual({ name: "Next step", value: expect.stringContaining("Fund releases") });
  expect(cards[1].fields).toContainEqual({ name: "Request closed", value: expect.stringContaining("No money was sent") });
  expect(cards[2].fields).toContainEqual({ name: "Status", value: "Released", inline: true });
  expect(edit.mock.calls.every(([, message]) => message.components.length === 0)).toBe(true);
  expect(acknowledge).toHaveBeenCalledWith("third/resolved", { channel_id: "budget", message_id: "released-card", released: true });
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

it("labels a COOP funding request correctly", async () => {
  const { send, cargo, client } = fixture(false, "coop");
  await deliverBudgetApprovals(client, cargo, settings);
  expect(send.mock.calls[0]?.[0].embeds[0].toJSON().fields)
    .toContainEqual({ name: "Transfer", value: "Savings → COOP" });
});
