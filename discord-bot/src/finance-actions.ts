import { createHash } from "node:crypto";
import { mkdirSync, readFileSync, renameSync, writeFileSync } from "node:fs";
import { dirname } from "node:path";
import {
  ActionRowBuilder, ButtonBuilder, ButtonStyle, ChannelType, DiscordAPIError, EmbedBuilder, escapeMarkdown,
  MessageFlags, ModalBuilder, OverwriteType, PermissionFlagsBits, RESTJSONErrorCodes, TextInputBuilder, TextInputStyle,
  type Client, type Interaction,
} from "discord.js";
import { z } from "zod";

import { CargoApiError, type CargoClient } from "./cargo.js";
import { privateTextChannel } from "./channels.js";
import type { BotSettings } from "./settings.js";
import { payrollButton } from "./payroll-alerts.js";
import { syncTruckCards, truckButton, truckCard } from "./truck-cards.js";

const queue = z.object({ data: z.object({
  frontend: z.string().nullish(),
  truck_cards: z.array(truckCard).optional(),
  actions: z.array(z.object({
    label: z.string(), count: z.number(), amount_cents: z.number().optional(), currency: z.string().optional(),
    overdue: z.number().optional(), path: z.string(), tab: z.string().nullish(), cutoff: z.string().nullish(),
  })),
}) });
const review = z.object({ data: z.union([z.object({ count: z.literal(0) }), z.object({
  count: z.number().positive(), index: z.number(), token: z.string().length(32),
  categories: z.record(z.string(), z.array(z.string())),
  bill: z.object({ name: z.string(), detail: z.string(), due_on: z.string().nullable(), amount_cents: z.number(),
    settle_at: z.string(), id: z.string(), credit_card_label: z.string().nullish(),
    trucks: z.array(z.object({ plate: z.string().nullable(), net_cents: z.number().int() })).default([]) }),
})]) });
const state = z.object({ channel: z.string(), message: z.string(), digest: z.string() });
const money = (cents: number) => (cents / 100).toLocaleString("en-PH", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const button = (id: string, label: string) => new ButtonBuilder().setCustomId(id).setLabel(label).setStyle(ButtonStyle.Secondary);
const link = () => button("budget-approval:link", "Link Cargo Rush");

export async function provisionFinance(client: Client<true>, cargo: CargoClient, settings: BotSettings): Promise<void> {
  if (!settings.discord_finance_actions || settings.discord_budget_channel_id) return;
  const anchor = settings.discord_finance_channel_id;
  if (!anchor || !settings.company_id) throw new Error("Configure a private Finance channel first.");
  const { guild } = await privateTextChannel(client, anchor);
  const topic = "Cargo Rush finance approvals " + settings.company_id;
  const existing = (await guild.channels.fetch()).find(c => c?.type === ChannelType.GuildText && c.topic === topic);
  const channel = existing ?? await guild.channels.create({
    type: ChannelType.GuildText, name: "finance-approvals", topic,
    permissionOverwrites: [
      { id: guild.id, type: OverwriteType.Role, deny: [PermissionFlagsBits.ViewChannel] },
      { id: client.user.id, type: OverwriteType.Member, allow: [PermissionFlagsBits.ViewChannel,
        PermissionFlagsBits.SendMessages, PermissionFlagsBits.ReadMessageHistory, PermissionFlagsBits.EmbedLinks] },
    ],
    reason: "Private Cargo Rush finance approvals and payment reviews",
  });
  await privateTextChannel(client, channel.id);
  await cargo.financeAction("channel", { channel_id: channel.id, finance_channel_id: anchor });
}

export async function syncFinance(client: Client<true>, cargo: CargoClient, settings: BotSettings, file: string): Promise<void> {
  if (!settings.discord_finance_actions) return;
  const id = settings.discord_budget_channel_id;
  if (!id) return provisionFinance(client, cargo, settings);
  const { data: { truck_cards, ...data } } = queue.parse(await cargo.financeQueue(id));
  const channel = await privateTextChannel(client, id);
  if (truck_cards) {
    const scope = createHash("sha256").update(settings.company_id + ":" + id).digest("hex").slice(0, 24);
    await syncTruckCards(channel, file + "." + scope + ".trucks.json", truck_cards);
  }
  const digest = createHash("sha256").update(JSON.stringify(["payroll-review", settings.company_id, data])).digest("hex");
  let prior: z.infer<typeof state> | undefined;
  try { prior = state.parse(JSON.parse(readFileSync(file, "utf8"))); } catch { /* First delivery. */ }
  const lines = data.actions.map(a => {
    const amount = a.amount_cents === undefined ? "" : " · " + a.currency + " " + money(a.amount_cents);
    const overdue = a.overdue ? " · " + a.overdue + " overdue" : "";
    return "**" + escapeMarkdown(a.label) + "** · " + a.count + amount + overdue;
  });
  const embed = new EmbedBuilder().setTitle("Finance · payment queue").setColor(lines.length ? 0x3677ca : 0x17854b)
    .setDescription(lines.join("\n").slice(0, 4000) || "No outstanding payments or requests.")
    .setFooter({ text: "In-transit amounts excluded. Record only payments already made." }).setTimestamp();
  const controls = new ActionRowBuilder<ButtonBuilder>().addComponents(
    button("finance:review:0", "Review settlements").setStyle(ButtonStyle.Primary), link(),
  );
  if (data.frontend && /^https:\/\//.test(data.frontend)) {
    for (const [label, path] of [["Treasury", "/treasury/dashboard"], ["Payables", "/payables"], ["Fund releases", "/treasury/fund-releases"]] as const) {
      controls.addComponents(new ButtonBuilder().setLabel(label).setStyle(ButtonStyle.Link).setURL(data.frontend.replace(/\/$/, "") + path));
    }
  }
  const body = { embeds: [embed], components: [controls, payrollButton()], allowedMentions: { parse: [] as [] } };
  let message: string | undefined;
  if (prior?.channel === id) {
    try {
      if (prior.digest === digest) {
        await channel.messages.fetch({ message: prior.message, force: true });
        return;
      }
      message = (await channel.messages.edit(prior.message, body)).id;
    } catch (error) {
      if (!(error instanceof DiscordAPIError && error.code === RESTJSONErrorCodes.UnknownMessage)) throw error;
    }
  }
  if (!message) {
    const nonce = createHash("sha256").update("finance:" + id + ":" + digest).digest("hex").slice(0, 24);
    message = (await channel.send({ ...body, nonce, enforceNonce: true })).id;
  }
  mkdirSync(dirname(file), { recursive: true });
  writeFileSync(file + ".tmp", JSON.stringify({ channel: id, message, digest }));
  renameSync(file + ".tmp", file);
}

export function confirmedCents(value: string): number {
  const match = /^(\d{1,10})(?:\.(\d{1,2}))?$/.exec(value.trim());
  if (!match) return 0;
  return Number(match[1]) * 100 + Number((match[2] ?? "").padEnd(2, "0"));
}

export async function financeInteraction(interaction: Interaction, cargo: CargoClient): Promise<void> {
  if (!interaction.inGuild() || !interaction.channelId || !(interaction.isButton() || interaction.isModalSubmit())
      || !interaction.customId.startsWith("finance:")) return;
  const identity = { channel_id: interaction.channelId, discord_user_id: interaction.user.id };
  const modal = /^finance:record:([a-zA-Z0-9]{32}):(owner|shared|expense)$/.exec(interaction.customId);
  if (interaction.isButton()) {
    if (interaction.message.author.id !== interaction.client.user.id) return;
    if (modal) {
      const field = (id: string, label: string, max: number) => new ActionRowBuilder<TextInputBuilder>().addComponents(
        new TextInputBuilder().setCustomId(id).setLabel(label).setStyle(TextInputStyle.Short).setRequired(true).setMaxLength(max));
      const shared = modal[2] === "shared";
      const form = new ModalBuilder().setCustomId(interaction.customId).setTitle(shared ? "Record one transfer for all trucks" : "Record a completed payment").addComponents(
        field("amount", shared ? "Confirm full owner total in PHP" : "Confirm amount in PHP (e.g. 1250.50)", 13),
        field("source", "Account: checking, savings or cash_on_hand", 12),
        field("category", "Budget subcategory as shown", 60),
      );
      if (modal[2] !== "expense") form.addComponents(field("reference", "Bank transfer reference", 120));
      await interaction.showModal(form);
      return;
    }
  }
  const page = /^finance:review:(\d+)$/.exec(interaction.customId);
  const truck = truckButton.exec(interaction.customId);
  if ((!(page || truck) || !interaction.isButton()) && (!modal || !interaction.isModalSubmit())) return;
  const updating = interaction.isButton() && interaction.message.flags.has(MessageFlags.Ephemeral);
  if (interaction.isButton() && updating) await interaction.deferUpdate();
  else await interaction.deferReply({ flags: MessageFlags.Ephemeral });
  try {
    await privateTextChannel(interaction.client, identity.channel_id);
    if (interaction.isModalSubmit() && modal) {
      const value = (id: string) => interaction.fields.getTextInputValue(id).trim();
      const cents = confirmedCents(value("amount"));
      if (!cents) throw new Error("Enter a positive peso amount without commas.");
      const response = z.object({ data: z.object({ owner_transfer: z.boolean(), amount_cents: z.number() }) })
        .parse(await cargo.financeAction("settle", {
          ...identity, token: modal[1], amount_cents: cents, funding_source: value("source").toLowerCase(),
          budget_subcategory: value("category"), reference: modal[2] === "expense" ? null : value("reference"),
        }));
      await interaction.editReply("Recorded PHP " + money(response.data.amount_cents) +
        (response.data.owner_transfer ? " in transit. Confirm receipt in the owner wallet." : " as paid.") + " No bank transfer was initiated.");
      return;
    }
    const target = truck ? { truck_key: truck[1], version: truck[2] } : { index: Number(page?.[1]) };
    const { data } = review.parse(await cargo.financeAction("review", { ...identity, ...target }));
    if (!("bill" in data)) {
      await interaction.editReply({ content: "No eligible unpaid expenses or owner transfers. Use Cargo Rush for other payment types.", embeds: [], components: [] });
      return;
    }
    const bill = data.bill;
    const owner = bill.settle_at === "/payables/owners";
    const shared = owner && bill.trucks.length > 1;
    const embed = new EmbedBuilder().setTitle(escapeMarkdown(bill.name || "Expense").slice(0, 240))
      .setDescription(escapeMarkdown(bill.detail).slice(0, 2000) || "Expense")
      .addFields({ name: shared ? "Full owner transfer" : "Amount", value: "PHP " + money(bill.amount_cents), inline: true },
        { name: owner ? "Billing date" : "Due date", value: bill.due_on ?? "Unspecified", inline: true },
        { name: "Funding options", value: Object.entries(data.categories).map(([key, values]) =>
          key + " · " + values.join(", ")).join("\n").slice(0, 1024) },
        { name: "Reference", value: bill.id })
      .setFooter({ text: "Review " + (data.index + 1) + "/" + data.count + " · Expires in 5 minutes. This records a payment, it does not send funds." });
    if (bill.credit_card_label) embed.addFields({ name: "Credit card", value: escapeMarkdown(bill.credit_card_label).slice(0, 256) });
    if (shared) {
      const breakdown = bill.trucks.map(t => escapeMarkdown(t.plate ?? "Unplated truck") + " · PHP " + money(t.net_cents)).join("\n");
      if (breakdown.length > 1024) {
        await interaction.editReply({ content: "Open Payables in Cargo Rush to review this owner's complete truck breakdown.", embeds: [], components: [] });
        return;
      }
      embed.addFields({ name: "One payment covers all " + bill.trucks.length + " trucks", value: breakdown });
    }
    const controls = new ActionRowBuilder<ButtonBuilder>();
    if (!truck) controls.addComponents(button("finance:review:" + Math.max(0, data.index - 1), "Previous").setDisabled(!data.index));
    controls.addComponents(button("finance:record:" + data.token + (shared ? ":shared" : owner ? ":owner" : ":expense"),
      shared ? "Record full owner transfer" : owner ? "Record bank transfer" : "Record expense payment").setStyle(ButtonStyle.Primary));
    if (!truck) controls.addComponents(button("finance:review:" + (data.index + 1), "Next").setDisabled(data.index + 1 >= data.count));
    await interaction.editReply({ embeds: [embed], components: [controls], allowedMentions: { parse: [] } });
  } catch (error) {
    const message = error instanceof CargoApiError && error.status < 500 ? error.apiMessage
      : error instanceof Error && error.message.startsWith("Enter a positive") ? error.message : null;
    await interaction.editReply({ content: message || "Could not verify the payment. Review the current queue before retrying.", components: [], embeds: [] });
  }
}
