import { createHash } from "node:crypto";
import { ActionRowBuilder, ButtonBuilder, ButtonStyle, type Client, escapeMarkdown, type Interaction, MessageFlags } from "discord.js";
import { z } from "zod";

import type { CargoClient } from "./cargo.js";
import { privateTextChannel } from "./channels.js";
import type { BotSettings } from "./settings.js";

const alerts = z.object({
  data: z.array(z.object({
    id: z.string(),
    run_id: z.string().optional(),
    event: z.enum(["draft", "approved", "paid", "due"]),
    status: z.enum(["draft", "approved", "paid"]),
    scope: z.enum(["office", "crew"]),
    reference: z.string(),
    period: z.string(),
    pay_date: z.string(),
    paid_date: z.string().nullable(),
    gross_cents: z.number(),
    total_cost_cents: z.number(),
    net_cents: z.number(),
    payments: z.array(z.object({ name: z.string(), net_cents: z.number() })),
  })),
});

const labels = { draft: "Draft prepared", approved: "Approved", paid: "Marked paid", due: "Pay date reminder" };
const amounts = new Intl.NumberFormat("en-PH", { style: "currency", currency: "PHP" });
const money = (cents: number) => amounts.format(cents / 100);
const singleLine = (value: string) => value.replace(/\s+/g, " ").trim();

const review = z.object({ data: z.union([
  z.object({ count: z.literal(0), frontend: z.string().nullish() }),
  z.object({
    count: z.number().positive(), index: z.number(), run_id: z.string().ulid(), frontend: z.string().nullish(),
    scope: z.enum(["office", "crew"]), reference: z.string(), period: z.string(), pay_date: z.string().nullable(),
    status: z.enum(["draft", "approved", "paid"]), gross_cents: z.number(), deductions_cents: z.number(), net_cents: z.number(),
  }),
]) });

const page = (index: number, label: string) => new ButtonBuilder().setStyle(ButtonStyle.Secondary)
  .setCustomId("payroll:page:" + index).setLabel(label);

export function payrollButton(runId?: string) {
  const button = runId
    ? new ButtonBuilder().setCustomId("payroll:run:" + runId).setLabel("Review payroll")
    : page(0, "Review payroll");
  return new ActionRowBuilder<ButtonBuilder>().addComponents(button.setStyle(ButtonStyle.Primary));
}

export async function reviewPayroll(interaction: Interaction, cargo: CargoClient): Promise<void> {
  if (!interaction.isButton() || !interaction.inGuild() || interaction.message.author.id !== interaction.client.user.id) return;
  const match = /^payroll:(?:run:([0-9A-HJKMNP-TV-Z]{26})|page:(\d{1,8}))$/i.exec(interaction.customId);
  if (!match) return;
  if (interaction.message.flags.has(MessageFlags.Ephemeral)) await interaction.deferUpdate();
  else await interaction.deferReply({ flags: MessageFlags.Ephemeral });

  try {
    await privateTextChannel(interaction.client, interaction.channelId);
    const { data } = review.parse(await cargo.payrollReview(interaction.channelId,
      match[1] ? { run_id: match[1] } : { index: Number(match[2]) }));
    const controls = new ActionRowBuilder<ButtonBuilder>();
    let path = "/payroll";
    let content = match[1] ? "This run is no longer available." : "No draft or approved payroll runs are waiting for review.";
    if ("run_id" in data) {
      const crew = data.scope === "crew";
      path = (crew ? "/payroll/crew" : "/payroll") + "?run=" + data.run_id;
      content = "**" + (crew ? "Crew" : "Office") + " payroll · " + escapeMarkdown(data.reference) + "**\n" +
        escapeMarkdown(data.period) + " · " + data.status + " · Pay date " + (data.pay_date ?? "pending") + "\n" +
        "Gross " + money(data.gross_cents) + " · Deductions " + money(data.deductions_cents) +
        " · **Net " + money(data.net_cents) + "**\n" +
        (data.status === "draft" ? "Review deductions and approve in Cargo Rush."
          : data.status === "approved" ? "Verify payment in Cargo Rush before recording it." : "Already paid.");
      if (data.count > 1) {
        content += "\nRun " + (data.index + 1) + " of " + data.count;
        controls.addComponents(page(Math.max(0, data.index - 1), "Previous").setDisabled(data.index === 0),
          page(data.index + 1, "Next").setDisabled(data.index + 1 >= data.count));
      }
    }
    if (data.frontend && /^https:\/\//i.test(data.frontend)) {
      controls.addComponents(new ButtonBuilder().setLabel("Proceed to web").setStyle(ButtonStyle.Link)
        .setURL(data.frontend.replace(/\/$/, "") + path));
    } else {
      content += "\nAn administrator needs to set the HTTPS Cargo Rush web address to enable this link.";
    }
    await interaction.editReply({ content, components: controls.components.length ? [controls] : [], allowedMentions: { parse: [] } });
  } catch {
    await interaction.editReply({ content: "Payroll review is unavailable. Check the private channel and payroll access.", components: [] });
  }
}

export async function deliverPayrollAlerts(client: Client, cargo: CargoClient, settings: BotSettings): Promise<void> {
  const id = settings.discord_hr_channel_id;
  if (!settings.hr_alerts_enabled || !id) return;

  const { data } = alerts.parse(await cargo.payrollAlerts(id));
  if (data.length === 0) return;

  const channel = await privateTextChannel(client, id);
  for (const alert of data) {
    const scope = alert.scope === "crew" ? "Crew payroll" : "Office payroll";
    const header = "**" + scope + " · " + labels[alert.event] + "**\n" +
      escapeMarkdown(alert.reference + " · " + alert.period) + "\n" +
      "Planned pay date " + alert.pay_date + (alert.paid_date ? " · Paid " + alert.paid_date : "") + "\n" +
      "Current status: " + alert.status + "\n" +
      "Total payroll cost **" + money(alert.total_cost_cents) + "** · Gross " + money(alert.gross_cents) +
      " · Net payments **" + money(alert.net_cents) + "**";
    const rows = alert.payments.map(({ name, net_cents }) => "• " + escapeMarkdown(singleLine(name)) + " — " + money(net_cents));
    const full = header + "\n\n" + (rows.length ? rows.join("\n") : "No employees on this run.");
    const nonce = createHash("sha256").update(id + ":" + alert.id).digest("hex").slice(0, 24);
    await channel.send({
      content: full.length <= 2000 ? full : header + "\n\nThe employee payment list is attached.",
      files: full.length <= 2000 ? [] : [{
        attachment: Buffer.from(alert.payments.map(({ name, net_cents }) => singleLine(name) + " — " + money(net_cents)).join("\n")),
        name: scope.toLowerCase().replace(" ", "-") + "-payments.txt",
      }],
      components: alert.run_id ? [payrollButton(alert.run_id)] : [],
      nonce, enforceNonce: true, allowedMentions: { parse: [] },
    });
    await cargo.markPayrollAlertDelivered(alert.id, id);
  }
}
