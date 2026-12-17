import { createHash } from "node:crypto";
import { PermissionFlagsBits, type Client } from "discord.js";
import { z } from "zod";

import type { CargoClient } from "./cargo.js";
import { privateTextChannel } from "./channels.js";
import type { BotSettings } from "./settings.js";

const deliveries = z.object({
  data: z.array(z.object({ id: z.string(), number: z.string().regex(/^SR-\d{4}-\d{4,10}$/), change: z.string() })),
  meta: z.object({ register_url: z.url({ protocol: /^https?$/ }).nullable() }),
});

export async function deliverShareholderResolutions(client: Client, cargo: CargoClient, settings: BotSettings): Promise<void> {
  const channelId = settings.discord_shareholders_channel_id;
  if (!settings.enabled || !channelId) return;

  const { data, meta } = deliveries.parse(await cargo.shareholderResolutions(channelId));
  if (!data.length) return;
  const channel = await privateTextChannel(client, channelId);
  if (!client.user || !channel.permissionsFor(client.user)?.has(PermissionFlagsBits.MentionEveryone)) {
    throw new Error("Allow the bot to mention @everyone in the private Shareholders channel.");
  }
  for (const row of data) {
    const nonce = createHash("sha256").update(`shareholder:${channelId}:${row.id}`).digest("hex").slice(0, 24);
    const destination = meta.register_url ? new URL(meta.register_url) : null;
    destination?.searchParams.set("number", row.number);
    const message = await channel.send({
      content: `@everyone **${row.number} · Shareholder update**\n${row.change}. ${destination
        ? `[View resolution](<${destination}>)`
        : "See the Resolutions page in the Shareholder Portal."}`,
      allowedMentions: { parse: ["everyone"] },
      nonce,
      enforceNonce: true,
    });
    await cargo.markShareholderResolutionDelivered(row.id, channelId, message.id);
  }
}
