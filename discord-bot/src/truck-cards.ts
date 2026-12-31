import { createHash } from "node:crypto";
import { mkdirSync, readFileSync, renameSync, writeFileSync } from "node:fs";
import { dirname } from "node:path";
import {
  ActionRowBuilder, ButtonBuilder, ButtonStyle, DiscordAPIError, EmbedBuilder, escapeMarkdown,
  RESTJSONErrorCodes, type TextChannel,
} from "discord.js";
import { z } from "zod";

export const truckButton = /^finance:truck:([a-f0-9]{32}):([a-f0-9]{24})$/;
export const truckCard = z.object({
  key: z.string().regex(/^[a-f0-9]{32}$/), version: z.string().regex(/^[a-f0-9]{24}$/),
  kind: z.enum(["owner", "rent"]), plate: z.string(), owner: z.string().nullish(),
  period: z.string(), due_on: z.string().nullable(), overdue: z.boolean(),
  truck_cents: z.number().int().positive(), payment_cents: z.number().int().positive(),
  truck_count: z.number().int().positive(),
});
type TruckCard = z.infer<typeof truckCard>;
const records = z.record(z.string(), z.object({
  message: z.string(), version: z.string(), title: z.string(),
}));
const pesos = (cents: number) => (cents / 100).toLocaleString("en-PH", { style: "currency", currency: "PHP" });
const title = (card: TruckCard) =>
  (card.kind === "rent" ? "Truck rent" : "Owner settlement") + " · " + escapeMarkdown(card.plate).slice(0, 100) + " · " + card.period;

function truckMessage(card: TruckCard) {
  const shared = card.truck_count > 1;
  const embed = new EmbedBuilder().setTitle(title(card))
    .setColor(card.overdue ? 0xb42318 : 0x3677ca)
    .addFields(
      { name: "Owner", value: escapeMarkdown(card.owner || "Owner not recorded").slice(0, 256) },
      { name: shared ? "Truck share after costs" : "Amount due", value: pesos(card.truck_cents), inline: true },
      { name: card.kind === "rent" ? "Due date" : "Billing date", value: card.due_on ?? "Unspecified", inline: true },
      { name: "Status", value: card.overdue ? "Overdue" : "Unpaid", inline: true },
    );
  if (shared) embed.addFields({
    name: "One transfer for " + card.truck_count + " trucks",
    value: "**" + pesos(card.payment_cents) + "** total for this owner and cutoff. Review all trucks together before recording payment.",
  });
  embed.setFooter({ text: "Cargo Rush · Review privately before recording a completed payment." });
  const buttons = new ActionRowBuilder<ButtonBuilder>().addComponents(
    new ButtonBuilder().setCustomId("finance:truck:" + card.key + ":" + card.version)
      .setLabel(shared ? "Review owner payout" : "Review & settle").setStyle(ButtonStyle.Primary),
    new ButtonBuilder().setCustomId("budget-approval:link").setLabel("Link Cargo Rush").setStyle(ButtonStyle.Secondary),
  );
  return { embeds: [embed], components: [buttons], allowedMentions: { parse: [] as [] } };
}

const missing = (e: unknown) => e instanceof DiscordAPIError && e.code === RESTJSONErrorCodes.UnknownMessage;

// Store only message references and display titles. Cargo Rush revalidates the current bill on every click.
export async function syncTruckCards(channel: TextChannel, file: string, cards: TruckCard[]): Promise<void> {
  let prior: z.infer<typeof records> = {};
  const persist = () => {
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file + ".tmp", JSON.stringify(prior));
    renameSync(file + ".tmp", file);
  };
  try {
    prior = records.parse(JSON.parse(readFileSync(file, "utf8")));
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code !== "ENOENT") throw error;
    // Restore recently posted cards after a move to a fresh data directory.
    const recent = await channel.messages.fetch({ limit: 100 });
    for (const msg of recent.values()) {
      if (msg.author.id !== channel.client.user.id) continue;
      const row = msg.components[0];
      if (!row || !("components" in row)) continue;
      const control = row.components[0];
      if (!control || !("customId" in control)) continue;
      const match = truckButton.exec(control.customId ?? "");
      if (match) prior[match[1]!] ??= { message: msg.id, version: match[2]!, title: msg.embeds[0]?.title ?? "Truck payment" };
    }
    persist();
  }

  const active = new Set(cards.map(card => card.key));
  for (const [key, saved] of Object.entries(prior)) {
    if (active.has(key)) continue;
    const closed = new EmbedBuilder().setTitle(saved.title).setColor(0x65748a)
      .setDescription("No longer pending. Check Payables for the current payment or transfer status.");
    try {
      await channel.messages.edit(saved.message, { embeds: [closed], components: [], allowedMentions: { parse: [] } });
    } catch (error) {
      if (!missing(error)) throw error;
    }
    delete prior[key];
    persist();
  }
  for (const card of cards) {
    const saved = prior[card.key];
    if (saved?.version === card.version) continue;
    const body = truckMessage(card);
    let message: string | undefined;
    if (saved) {
      try { message = (await channel.messages.edit(saved.message, body)).id; }
      catch (error) { if (!missing(error)) throw error; }
    }
    if (!message) {
      const nonce = createHash("sha256").update("truck:" + channel.id + ":" + card.key + ":" + card.version).digest("hex").slice(0, 24);
      message = (await channel.send({ ...body, nonce, enforceNonce: true })).id;
    }
    prior[card.key] = { message, version: card.version, title: title(card) };
    persist();
  }
}
