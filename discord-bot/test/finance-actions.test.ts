import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { ChannelType, MessageFlags, PermissionFlagsBits, type Client, type Interaction } from "discord.js";
import { afterEach, expect, it, vi } from "vitest";
import type { CargoClient } from "../src/cargo.js";
import type { BotSettings } from "../src/settings.js";
import { confirmedCents, financeInteraction, provisionFinance, syncFinance } from "../src/finance-actions.js";

const settings: BotSettings = {
  enabled: false, provider: "deepseek", model: "test", api_key: null, thinking: false, discord_ids: [],
  discord_finance_actions: true, company_id: "company", discord_finance_channel_id: "anchor",
};
const dirs: string[] = [];
afterEach(() => { for (const dir of dirs.splice(0)) rmSync(dir, { recursive: true, force: true }); });

function fixture(isPublic = false) {
  const create = vi.fn().mockResolvedValue({ id: "queue" });
  const list = vi.fn().mockResolvedValue([]);
  const send = vi.fn().mockResolvedValue({ id: "card" });
  const edit = vi.fn().mockResolvedValue({ id: "card" });
  const channel = {
    guild: { id: "server", roles: { everyone: {} }, channels: { fetch: list, create } },
    type: ChannelType.GuildText, permissionsFor: () => ({ has: () => isPublic }),
    id: "queue", client: { user: { id: "bot" } }, send, messages: { edit, fetch: vi.fn().mockResolvedValue(new Map()) },
  };
  const client = { user: { id: "bot" }, channels: { fetch: async () => channel } } as unknown as Client<true>;
  const action = vi.fn().mockResolvedValue({ data: { owner_transfer: false, amount_cents: 12500 } });
  const financeQueue = vi.fn().mockResolvedValue({ data: { actions: [
    { label: "Truck rent", count: 2, amount_cents: 12500, currency: "PHP", path: "/payables", overdue: 1 },
  ] } });
  const cargo = { financeAction: action, financeQueue } as unknown as CargoClient;
  return { client, cargo, action, financeQueue, create, list, send, edit, channel };
}

const billCard = {
  key: "a".repeat(32), version: "b".repeat(24), kind: "rent", plate: "RENT-1",
  owner: "Sample", period: "December 2026", due_on: "2026-12-30", overdue: true,
  truck_cents: 250000, payment_cents: 250000, truck_count: 1,
};

it("maintains one message per truck and disables only the bill that left the queue", async () => {
  const { client, cargo, send, edit, financeQueue } = fixture();
  const dir = mkdtempSync(join(tmpdir(), "finance-trucks-"));
  dirs.push(dir);
  const sync = () => syncFinance(client, cargo, { ...settings, discord_budget_channel_id: "queue" }, join(dir, "state.json"));
  const second = { ...billCard, key: "c".repeat(32), plate: "SUB-1", kind: "owner", truck_count: 2, payment_cents: 350000 };
  const third = { ...second, key: "d".repeat(32), plate: "SUB-2", truck_cents: 100000 };
  const setCards = (truck_cards: typeof billCard[]) => financeQueue.mockResolvedValue({ data: { actions: [], truck_cards } });
  setCards([billCard, second, third]);
  send.mockResolvedValueOnce({ id: "rent" }).mockResolvedValueOnce({ id: "sub1" }).mockResolvedValueOnce({ id: "sub2" });
  await sync();
  setCards([third, billCard, second]);
  await sync();
  expect(send).toHaveBeenCalledTimes(4); // Three trucks and one summary.
  expect(edit).not.toHaveBeenCalled();
  const rent = send.mock.calls[0]![0];
  expect(rent.embeds[0].toJSON().title).toContain("RENT-1");
  expect(rent.components[0].toJSON().components[0].custom_id).toBe("finance:truck:" + billCard.key + ":" + billCard.version);
  expect(send.mock.calls[1]![0].embeds[0].toJSON().fields.at(-1).name).toBe("One transfer for 2 trucks");
  expect(send.mock.calls[2]![0].embeds[0].toJSON().title).toContain("SUB-2");
  setCards([second, third]);
  await sync();
  expect(edit).toHaveBeenCalledExactlyOnceWith("rent", expect.objectContaining({ components: [] }));
  edit.mockImplementation(async (id: string) => ({ id }));
  setCards([{ ...second, version: "e".repeat(24) }, third]);
  await sync();
  expect(edit.mock.calls[1]![0]).toBe("sub1");
  setCards([]);
  await sync();
  expect(edit).toHaveBeenCalledWith("sub1", expect.objectContaining({ components: [] }));
  expect(edit).toHaveBeenCalledWith("sub2", expect.objectContaining({ components: [] }));
  expect(send).toHaveBeenCalledTimes(4);
});

it("restores only the bot's own active truck cards when local state is missing", async () => {
  const { client, cargo, send, channel, financeQueue } = fixture();
  const dir = mkdtempSync(join(tmpdir(), "finance-restore-"));
  dirs.push(dir);
  const message = { id: "existing", author: { id: "bot" }, embeds: [{ title: "Rent" }],
    components: [{ components: [{ customId: "finance:truck:" + billCard.key + ":" + billCard.version }] }] };
  channel.messages.fetch.mockResolvedValueOnce(new Map([["existing", message]]));
  financeQueue.mockResolvedValue({ data: { actions: [], truck_cards: [billCard] } });
  await syncFinance(client, cargo, { ...settings, discord_budget_channel_id: "queue" }, join(dir, "state.json"));
  expect(send).toHaveBeenCalledOnce();
  expect(send.mock.calls[0]![0].embeds[0].toJSON().title).toContain("payment queue");
});

it("opens the exact bill privately and shows the full combined amount before a shared transfer", async () => {
  const { client, cargo, action } = fixture();
  action.mockResolvedValue({ data: { count: 1, index: 0, token: "x".repeat(32), categories: { checking: ["Operational"] },
    bill: { id: "id", name: "Owner", detail: "6–15 Dec", amount_cents: 55000, due_on: "2027-01-09",
      settle_at: "/payables/owners", trucks: [{ plate: "SUB-1", net_cents: 60000 }, { plate: "SUB-2", net_cents: -5000 }] } } });
  const event = {
    client, channelId: "queue", user: { id: "staff" }, customId: "finance:truck:" + billCard.key + ":" + billCard.version,
    isButton: () => true, isModalSubmit: () => false, inGuild: () => true,
    message: { author: client.user, flags: { has: () => false } }, deferReply: vi.fn(), editReply: vi.fn(),
  };
  await financeInteraction(event as unknown as Interaction, cargo);
  expect(event.deferReply).toHaveBeenCalledWith({ flags: MessageFlags.Ephemeral });
  expect(action).toHaveBeenCalledWith("review", { channel_id: "queue", discord_user_id: "staff",
    truck_key: billCard.key, version: billCard.version });
  const response = event.editReply.mock.calls[0]![0];
  const fields = response.embeds[0].toJSON().fields;
  expect(fields[0].value).toBe("PHP 550.00");
  expect(fields.at(-1).value).toContain("PHP -50.00");
  const controls = response.components[0].toJSON().components;
  expect(controls).toHaveLength(1);
  expect(controls[0].label).toBe("Record full owner transfer");
  const showModal = vi.fn();
  await financeInteraction({ ...event, customId: controls[0].custom_id, showModal } as unknown as Interaction, cargo);
  const form = showModal.mock.calls[0]![0].toJSON();
  expect(form.title).toContain("all trucks");
  expect(form.components).toHaveLength(4);
});

it("creates only an opted-in private finance channel and recovers the same channel on retry", async () => {
  const { client, cargo, action, create, list } = fixture();
  await provisionFinance(client, cargo, { ...settings, discord_finance_actions: false });
  expect(create).not.toHaveBeenCalled();
  await provisionFinance(client, cargo, settings);
  const options = create.mock.calls[0]![0];
  expect(options.name).toBe("finance-approvals");
  expect(options.permissionOverwrites[0]).toMatchObject({ id: "server", deny: [PermissionFlagsBits.ViewChannel] });
  expect(action).toHaveBeenCalledWith("channel", { finance_channel_id: "anchor", channel_id: "queue" });
  list.mockResolvedValue([{ id: "queue", type: ChannelType.GuildText, topic: options.topic }]);
  await provisionFinance(client, cargo, settings);
  expect(create).toHaveBeenCalledTimes(1);
});

it("keeps one summary after restart, then updates it when payments clear", async () => {
  const { client, cargo, send, edit, financeQueue } = fixture();
  const dir = mkdtempSync(join(tmpdir(), "finance-queue-"));
  dirs.push(dir);
  const sync = () => syncFinance(client, cargo, { ...settings, discord_budget_channel_id: "queue" }, join(dir, "state.json"));
  await sync();
  await sync();
  expect(send).toHaveBeenCalledTimes(1);
  expect(send.mock.calls[0]![0].embeds[0].toJSON().description).toContain("PHP 125.00");
  expect(send.mock.calls[0]![0].components[1].toJSON().components[0]).toMatchObject({
    label: "Review payroll", custom_id: "payroll:page:0",
  });
  expect(edit).not.toHaveBeenCalled();
  financeQueue.mockResolvedValue({ data: { actions: [] } });
  await sync();
  expect(edit).toHaveBeenCalledOnce();
  expect(edit.mock.calls[0]![1].embeds[0].toJSON().description).toContain("No outstanding");
});

it("rejects public destinations before registration or delivery", async () => {
  const { client, cargo, action, send } = fixture(true);
  await expect(provisionFinance(client, cargo, settings)).rejects.toThrow("private");
  await expect(syncFinance(client, cargo, { ...settings, discord_budget_channel_id: "queue" }, "unused")).rejects.toThrow("private");
  expect(action).not.toHaveBeenCalled();
  expect(send).not.toHaveBeenCalled();
});

it("shows the individual bill privately before opening a confirmation form", async () => {
  const { client, cargo, action } = fixture();
  const token = "b".repeat(32);
  action.mockResolvedValue({ data: { count: 1, index: 0, token, categories: { checking: ["Operational"] },
    bill: { id: "bill", name: "Fuel", detail: "Truck", amount_cents: 50000, due_on: null,
      settle_at: "/expenses", credit_card_label: "Fleet Visa 0412" } } });
  const event = {
    client, channelId: "queue", user: { id: "reviewer" }, customId: "finance:review:0",
    isButton: () => true, isModalSubmit: () => false, inGuild: () => true,
    message: { author: client.user, flags: { has: () => false } },
    deferReply: vi.fn(), editReply: vi.fn(), showModal: vi.fn(),
  };
  await financeInteraction(event as unknown as Interaction, cargo);
  expect(event.deferReply).toHaveBeenCalledWith({ flags: MessageFlags.Ephemeral });
  const result = event.editReply.mock.calls[0]![0];
  expect(result.embeds[0].toJSON().fields).toContainEqual({ name: "Credit card", value: "Fleet Visa 0412" });
  event.customId = result.components[0].toJSON().components[1].custom_id;
  await financeInteraction(event as unknown as Interaction, cargo);
  const form = event.showModal.mock.calls[0]![0].toJSON();
  expect(form.custom_id).toBe("finance:record:" + token + ":expense");
  expect(form.components).toHaveLength(3);
  expect(action).toHaveBeenCalledTimes(1);
});

it("sends a reviewed payment only through a private modal with exact cent precision", async () => {
  const { client, cargo, action } = fixture();
  const token = "a".repeat(32);
  const fields = { amount: "123.05", category: "Operational", source: "checking", reference: "TX-1" };
  const event = {
    client, channelId: "queue", user: { id: "reviewer" }, customId: "finance:record:" + token + ":owner",
    isButton: () => false, isModalSubmit: () => true, inGuild: () => true, deferReply: vi.fn(), editReply: vi.fn(),
    fields: { getTextInputValue: (key: keyof typeof fields) => fields[key] },
  };
  await financeInteraction(event as unknown as Interaction, cargo);
  expect(event.deferReply).toHaveBeenCalledWith({ flags: MessageFlags.Ephemeral });
  expect(action).toHaveBeenCalledWith("settle", { token, channel_id: "queue", discord_user_id: "reviewer",
    amount_cents: 12305, funding_source: "checking", budget_subcategory: "Operational", reference: "TX-1" });
  expect(confirmedCents("1.5")).toBe(150);
  for (const invalid of ["-5", "0.005", "1e4", "1,20", ""]) expect(confirmedCents(invalid)).toBe(0);
});
