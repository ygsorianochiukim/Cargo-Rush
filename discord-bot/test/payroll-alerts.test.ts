import { ChannelType, MessageFlags, type Client, type Interaction } from "discord.js";
import { expect, it, vi } from "vitest";

import type { CargoClient } from "../src/cargo.js";
import { deliverPayrollAlerts, reviewPayroll } from "../src/payroll-alerts.js";
import type { BotSettings } from "../src/settings.js";

const settings: BotSettings = {
  enabled: true, provider: "deepseek", model: "test", api_key: null, thinking: false, discord_ids: [],
  hr_alerts_enabled: true, discord_hr_channel_id: "hr",
};

function fixture(publicChannel: boolean) {
  const send = vi.fn().mockResolvedValue(undefined);
  const markPayrollAlertDelivered = vi.fn().mockResolvedValue(undefined);
  const cargo = {
    payrollAlerts: async () => ({ data: [{
      id: "alert", run_id: "01JQ0000000000000000000000", event: "draft", status: "draft", scope: "crew", reference: "CP-1",
      period: "6–15 Nov 2026", pay_date: "2026-11-18", paid_date: null,
      gross_cents: 50000, total_cost_cents: 53000, net_cents: 48000,
      payments: [{ name: "Test Crew Member", net_cents: 48000 }],
    }] }),
    markPayrollAlertDelivered,
  } as unknown as CargoClient;
  const client = { channels: { fetch: async () => ({
    type: ChannelType.GuildText, guild: { roles: { everyone: {} } },
    permissionsFor: () => ({ has: () => publicChannel }), send,
  }) } } as unknown as Client;

  return { client, cargo, send, markPayrollAlertDelivered };
}

it("sends names, net payments, and total cost to the private HR channel before acknowledging", async () => {
  const { client, cargo, send, markPayrollAlertDelivered } = fixture(false);
  await deliverPayrollAlerts(client, cargo, settings);
  expect(send).toHaveBeenCalledWith(expect.objectContaining({
    content: expect.stringMatching(/Crew payroll[\s\S]*₱530.00[\s\S]*Test Crew Member — ₱480.00/),
    allowedMentions: { parse: [] },
  }));
  expect(send.mock.calls[0][0].components[0].toJSON().components[0].custom_id).toBe("payroll:run:01JQ0000000000000000000000");
  expect(markPayrollAlertDelivered).toHaveBeenCalledWith("alert", "hr");
  expect(send).toHaveBeenCalledBefore(markPayrollAlertDelivered);
});

it.each(["crew", "office"])("reviews %s privately and opens the exact web run", async (scope) => {
  const { client } = fixture(false);
  const run = "01JQ0000000000000000000000";
  const payrollReview = vi.fn().mockResolvedValue({ data: {
    count: scope === "crew" ? 1 : 2, index: 0, run_id: run, scope, reference: "PR-1", status: "draft",
    period: "6–15 Dec", pay_date: "2026-12-18", gross_cents: 50000, deductions_cents: 3000,
    net_cents: 47000, frontend: "https://app.example.com/",
  } });
  const deferReply = vi.fn();
  const editReply = vi.fn();
  const hr = scope === "crew";
  const interaction = {
    isButton: () => true, inGuild: () => true, client: { ...client, user: { id: "bot" } },
    customId: hr ? "payroll:run:" + run : "payroll:page:0", channelId: hr ? "hr" : "finance",
    message: { author: { id: "bot" }, flags: { has: () => false } }, deferReply, editReply,
  } as unknown as Interaction;
  await reviewPayroll(interaction, { payrollReview } as unknown as CargoClient);
  expect(deferReply).toHaveBeenCalledWith({ flags: MessageFlags.Ephemeral });
  expect(payrollReview).toHaveBeenCalledWith(hr ? "hr" : "finance", hr ? { run_id: run } : { index: 0 });
  const response = editReply.mock.calls[0][0];
  expect(response.content).toContain("₱470.00");
  const buttons = response.components[0].toJSON().components;
  expect(buttons.at(-1)).toMatchObject({
    label: "Proceed to web", url: "https://app.example.com/payroll" + (hr ? "/crew" : "") + "?run=" + run,
  });
  if (!hr) expect(buttons[1].custom_id).toBe("payroll:page:1");
});

it("stops review before loading payroll when a channel becomes public", async () => {
  const { client } = fixture(true);
  const payrollReview = vi.fn();
  const editReply = vi.fn();
  const interaction = {
    isButton: () => true, inGuild: () => true, client: { ...client, user: { id: "bot" } },
    customId: "payroll:page:0", channelId: "finance", deferReply: vi.fn(), editReply,
    message: { author: { id: "bot" }, flags: { has: () => false } },
  } as unknown as Interaction;
  await reviewPayroll(interaction, { payrollReview } as unknown as CargoClient);
  expect(payrollReview).not.toHaveBeenCalled();
  expect(editReply.mock.calls[0][0].components).toEqual([]);
});

it("keeps payroll data and acknowledgements out of publicly visible channels", async () => {
  const { client, cargo, send, markPayrollAlertDelivered } = fixture(true);
  await expect(deliverPayrollAlerts(client, cargo, settings)).rejects.toThrow("private server text channel");
  expect(send).not.toHaveBeenCalled();
  expect(markPayrollAlertDelivered).not.toHaveBeenCalled();
});
