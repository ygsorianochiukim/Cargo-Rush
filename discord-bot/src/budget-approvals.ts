import { createHash } from "node:crypto";
import {
  ActionRowBuilder, ButtonBuilder, ButtonStyle, DiscordAPIError, EmbedBuilder, escapeMarkdown,
  MessageFlags, ModalBuilder, RESTJSONErrorCodes, TextInputBuilder, TextInputStyle, type Client, type Interaction,
} from "discord.js";
import { z } from "zod";

import { CargoApiError, type CargoClient } from "./cargo.js";
import { privateTextChannel } from "./channels.js";
import type { BotSettings } from "./settings.js";

const request = z.object({
  id: z.string(),
  kind: z.enum(["cash_advance", "loan"]).optional(),
  channel_approval: z.boolean().optional(),
  status: z.enum(["pending", "approved", "declined"]),
  released: z.boolean().optional(),
  title: z.string(),
  purpose: z.string(),
  amount_cents: z.number(),
  transfer_destination: z.enum(["checking", "cash_on_hand", "coop"]).nullish(),
  budget_subcategory: z.string().nullish(),
  needed_on: z.string().nullable(),
  requester_name: z.string().nullable(),
  reviewer_name: z.string().nullable(),
});
const deliveries = z.object({ data: z.array(request.extend({ message_id: z.string().nullable() })) });
const result = z.object({ data: request });
const amounts = new Intl.NumberFormat("en-PH", { style: "currency", currency: "PHP" });
const linkButton = "budget-approval:link";
const linkModal = "budget-approval:link-code";
const decisions = /^(?:budget-approval|cash-advance):([0-9a-hjkmnp-tv-z]{26}):(approved|declined)$/i;

function requestType(row: z.infer<typeof request>): string {
  if (row.kind === "cash_advance") return "Cash advance";
  if (row.kind === "loan") return "Loan";
  return row.transfer_destination ? "Fund transfer" : "Budget request";
}

function card(row: z.infer<typeof request>) {
  const waiting = row.kind && row.status === "approved" && !row.released;
  const status = row.released ? "Released" : waiting ? "Approved · Awaiting release"
    : { pending: "Pending", approved: "Approved", declined: "Declined · Closed" }[row.status];
  const colors = { pending: 0xe0a32e, approved: 0x17854b, declined: 0xb42318 };
  const destination = row.transfer_destination;
  const embed = new EmbedBuilder()
    .setTitle(requestType(row) + " · " + escapeMarkdown(row.title).slice(0, 235))
    .setDescription(escapeMarkdown(row.purpose).slice(0, 4096))
    .setColor(waiting ? 0xe0a32e : colors[row.status])
    .addFields(
      { name: "Amount", value: amounts.format(row.amount_cents / 100), inline: true },
      { name: "Needed by", value: row.needed_on ?? "Unspecified", inline: true },
      { name: "Status", value: status, inline: true },
      { name: "Requested by", value: escapeMarkdown(row.requester_name ?? "Former user").slice(0, 1024) },
    )
    .setFooter({ text: row.id });
  if (row.status === "declined") {
    embed.addFields({ name: "Request closed", value: "No money was sent. No further action is needed." });
  }
  if (row.kind) {
    if (row.status === "pending") embed.addFields({ name: "After approval", value: "Release separately in Cargo Rush under Fund releases." });
    if (waiting) embed.addFields({ name: "Next step", value: "No money has been sent yet. Open **Fund releases** in Cargo Rush to review and release the funds." });
    if (row.released) embed.addFields({ name: "Payment complete", value: "Treasury released the funds. No further payment is needed." });
  } else {
    embed.addFields({ name: destination ? "Transfer" : "Budget funding", value: `Savings → ${destination === "coop" ? "COOP" : destination === "checking" ? "Checking" : "Cash on hand"}` });
    if (row.budget_subcategory) embed.addFields({ name: "Subcategory", value: escapeMarkdown(row.budget_subcategory) });
  }
  if (row.reviewer_name) embed.addFields({ name: "Decided by", value: escapeMarkdown(row.reviewer_name).slice(0, 1024) });

  const direct = row.kind === "cash_advance" && row.channel_approval;
  const prefix = direct ? "cash-advance" : "budget-approval";
  const controls = new ActionRowBuilder<ButtonBuilder>().addComponents(
    new ButtonBuilder().setCustomId(`${prefix}:${row.id}:approved`).setLabel("Approve").setStyle(ButtonStyle.Success),
    new ButtonBuilder().setCustomId(`${prefix}:${row.id}:declined`).setLabel("Decline").setStyle(ButtonStyle.Danger),
  );
  if (!direct) controls.addComponents(new ButtonBuilder().setCustomId(linkButton).setLabel("Link Cargo Rush").setStyle(ButtonStyle.Secondary));
  const components = row.status === "pending" ? [controls] : [];
  return { embeds: [embed], components, allowedMentions: { parse: [] as [] } };
}

export async function deliverBudgetApprovals(client: Client, cargo: CargoClient, settings: BotSettings): Promise<void> {
  const channelId = settings.discord_budget_channel_id;
  if (!settings.budget_approvals_enabled || !channelId) return;

  const { data } = deliveries.parse(await cargo.budgetApprovals(channelId));
  if (!data.length) return;
  const channel = await privateTextChannel(client, channelId);
  let failed = false;
  for (const row of data) {
    try {
      if (!row.message_id) {
        const nonce = createHash("sha256").update(`budget:${channelId}:${row.id}`).digest("hex").slice(0, 24);
        const message = await channel.send({ ...card(row), nonce, enforceNonce: true });
        await cargo.budgetApprovalAction(`${row.id}/delivered`, { channel_id: channelId, message_id: message.id });
      } else {
        await channel.messages.edit(row.message_id, card(row)).catch((error: unknown) => {
          if (!(error instanceof DiscordAPIError && error.code === RESTJSONErrorCodes.UnknownMessage)) throw error;
        });
        await cargo.budgetApprovalAction(`${row.id}/resolved`, {
          channel_id: channelId, message_id: row.message_id, ...(row.released ? { released: true } : {}),
        });
      }
    } catch {
      failed = true;
    }
  }
  if (failed) throw new Error("One or more budget cards could not be synchronized.");
}

export async function reviewBudgetRequest(interaction: Interaction, cargo: CargoClient): Promise<void> {
  if (!interaction.inGuild() || !interaction.channelId) return;
  if (interaction.isModalSubmit() && interaction.customId === linkModal) {
    await interaction.deferReply({ flags: MessageFlags.Ephemeral });
    try {
      await privateTextChannel(interaction.client, interaction.channelId);
      await cargo.budgetApprovalAction("link", {
        channel_id: interaction.channelId, discord_user_id: interaction.user.id,
        code: interaction.fields.getTextInputValue("code").trim(),
      });
    } catch (error) {
      await interaction.editReply(error instanceof CargoApiError && error.status < 500
        ? error.apiMessage ?? "Get a new code in Treasury or Budget Approvals."
        : "Use the private budget approvals channel and try again.");
      return;
    }
    await interaction.editReply("Discord account linked. Your Cargo Rush permissions apply here.");
    return;
  }
  if (!interaction.isButton() || interaction.message.author.id !== interaction.client.user.id) return;
  if (interaction.customId === linkButton) {
    await interaction.showModal(new ModalBuilder().setCustomId(linkModal).setTitle("Link Cargo Rush")
      .addComponents(new ActionRowBuilder<TextInputBuilder>().addComponents(
        new TextInputBuilder().setCustomId("code").setLabel("Code from Treasury or Budget Approvals")
          .setStyle(TextInputStyle.Short).setRequired(true).setMaxLength(64),
      )));
    return;
  }
  const match = decisions.exec(interaction.customId);
  if (!match) return;

  const [, id, status] = match;
  const identity = { channel_id: interaction.channelId, message_id: interaction.message.id };
  await interaction.deferReply({ flags: MessageFlags.Ephemeral });
  let row: z.infer<typeof request>;
  try {
    await privateTextChannel(interaction.client, interaction.channelId);
    ({ data: row } = result.parse(await cargo.budgetApprovalAction(`${id}/decision`, {
      ...identity, discord_user_id: interaction.user.id, status,
    })));
  } catch (error) {
    await interaction.editReply(error instanceof CargoApiError && [403, 409, 422].includes(error.status)
      ? error.apiMessage ?? "You cannot decide this budget request."
      : error instanceof CargoApiError && error.status === 404
        ? "This budget card is unavailable. Check Budget Approvals in Cargo Rush."
        : "Could not save the decision. Check the private budget channel and try again.");
    return;
  }

  await interaction.editReply(`${requestType(row)} ${row.status}.`);
  await interaction.message.edit(card(row))
    .then(() => cargo.budgetApprovalAction(`${id}/resolved`, identity))
    .catch(() => undefined); // The next sync will update the card after a temporary failure.
}
