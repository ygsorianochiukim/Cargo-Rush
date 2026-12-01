import { mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { ChannelType, type Client, type Message } from "discord.js";
import { afterEach, expect, it, vi } from "vitest";

import type { LlmFactory } from "../src/assistant.js";
import { BillingFuelWorkflow } from "../src/billing-fuel.js";
import type { CargoClient } from "../src/cargo.js";
import type { BotSettings, RemoteSettings } from "../src/settings.js";

const cutoff = { start: "2026-11-16", end: "2026-11-25", billing_to: "2026-11-28" };
const settings: BotSettings = {
  company_id: "test-company", enabled: true, provider: "openai", model: "test",
  api_key: null, thinking: false, discord_ids: ["uploader"], discord_billing_channel_id: "billing",
};
const remote = { get: async () => settings } as unknown as RemoteSettings;
const clientFor = (send = vi.fn(), publicChannel = false) => ({
  channels: { fetch: async () => ({
    type: ChannelType.GuildText, guild: { roles: { everyone: {} } },
    permissionsFor: () => ({ has: () => publicChannel }), send,
  }) },
}) as unknown as Client<true>;

afterEach(() => vi.unstubAllGlobals());

it("transcribes an image into a review without applying the prices in Discord", async () => {
  const rows = [{ date: "2026-11-20", cdo_cents: 8600, butuan_cents: 8700 }];
  const billingFuelContext = vi.fn().mockResolvedValue({ data: { ...cutoff, reference_date: "2026-11-26" } });
  const billingFuelWrite = vi.fn().mockResolvedValue({
    data: { rows, status: "pending", cutoff_start: cutoff.start, review_url: "https://cargo.example.test/billing?fuel=2026-11-16" },
  });
  const create = vi.fn().mockResolvedValue({ choices: [{ message: { content: JSON.stringify({ rows, unreadable: false }) } }] });
  const reply = vi.fn();
  vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response(new Uint8Array([1, 2, 3]))));

  const bot = new BillingFuelWorkflow({ billingFuelContext, billingFuelWrite } as unknown as CargoClient, remote,
    (() => ({ chat: { completions: { create } } })) as unknown as LlmFactory, "");
  await bot.receive({
    channelId: "billing", author: { id: "uploader" }, client: clientFor(), content: "cutoff 2026-11-16", reply,
    attachments: { size: 1, first: () => ({
      id: "attachment", url: "https://cdn.discordapp.com/fuel.png", name: "fuel.png", contentType: "image/png", size: 3,
    }) },
  } as unknown as Message, settings);

  expect(billingFuelContext).toHaveBeenCalledWith(expect.objectContaining({ cutoff: "2026-11-16" }));
  expect(billingFuelWrite).toHaveBeenCalledWith("assistant/billing-fuel", expect.objectContaining({ rows }));
  expect(reply).toHaveBeenCalledWith(expect.objectContaining({ content: expect.stringContaining("Review in Billing") }));
});

it("answers in the private channel and keeps the date for a market follow-up", async () => {
  const billingFuelOverview = vi.fn().mockResolvedValue({ data: {
    ...cutoff, billing_from: "2026-11-27", reminder_on: "2026-11-25", pending_count: 1,
    approved_changes_count: 2, review_url: null,
    approved_prices: [{ date: "2026-11-20", cdo_cents: 8600, butuan_cents: 8700 }],
    submitted_prices: [{ date: "2026-11-20", cdo_cents: 8900, butuan_cents: 9100 }],
  } });
  const reply = vi.fn();
  const bot = new BillingFuelWorkflow({ billingFuelOverview } as unknown as CargoClient, remote, () => {
    throw new Error("Prices must come from Cargo Rush");
  }, "");
  const message = {
    channelId: "billing", author: { id: "uploader" }, client: clientFor(), reply, attachments: { size: 0 },
  };
  await bot.receive({ ...message, content: "What was the CDO price on 2026-11-20?" } as unknown as Message, settings);
  await bot.receive({ ...message, content: "What about Butuan?" } as unknown as Message, settings);
  expect(billingFuelOverview).toHaveBeenLastCalledWith(expect.objectContaining({ date: "2026-11-20", cutoff: "2026-11-16" }));
  expect(reply.mock.lastCall?.[0].content).toMatch(/Approved[\s\S]*Butuan ₱87.00[\s\S]*awaiting review[\s\S]*Butuan ₱91.00/);
  expect(reply.mock.lastCall?.[0].content).not.toContain("CDO");
});

it("delivers each cutoff reminder once in the private billing channel", async () => {
  const directory = mkdtempSync(join(tmpdir(), "cargo-billing-fuel-"));
  try {
    const send = vi.fn();
    const billingFuelReminder = vi.fn().mockResolvedValue({ data: { reminder: { ...cutoff, invoice_count: 2 } } });
    const bot = new BillingFuelWorkflow({ billingFuelReminder } as unknown as CargoClient, remote, () => {
      throw new Error("Reminders must not use the AI provider");
    }, join(directory, "reminders.json"));
    await expect(bot.tick(clientFor(send, true), settings)).rejects.toThrow("private server text channel");
    await bot.tick(clientFor(send), settings);
    await bot.tick(clientFor(send), settings);
    expect(send).toHaveBeenCalledOnce();
    expect(send).toHaveBeenCalledWith(expect.objectContaining({ content: expect.stringContaining("2026-11-28") }));
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});
