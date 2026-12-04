import { ActionRowBuilder, ButtonBuilder, ButtonStyle, MessageFlags, type Interaction } from "discord.js";

import { CargoApiError, type CargoClient } from "./cargo.js";

export async function reviewMarketingPost(interaction: Interaction, cargo: CargoClient): Promise<void> {
  if (!interaction.isButton() || !interaction.inGuild() || interaction.message.author.id !== interaction.client.user.id) return;
  const match = /^marketing:([0-9A-HJKMNP-TV-Z]{26}):(\d+):(confirm|reject|retry)$/i.exec(interaction.customId);
  if (!match) return;

  const [, id, revision, action] = match;
  await interaction.deferReply({ flags: MessageFlags.Ephemeral });
  try {
    await cargo.reviewMarketingPost(id!, {
      reviewer_id: interaction.user.id,
      channel_id: interaction.channelId,
      message_id: interaction.message.id,
      revision: Number(revision),
      action,
    });
  } catch (error) {
    const content = error instanceof CargoApiError && error.status === 403
      ? "Only the configured reviewer can act on posts in this channel."
      : error instanceof CargoApiError && error.status === 409
        ? error.message
        : "Cargo Rush could not save this review. Please try again.";
    await interaction.editReply({ content });
    return;
  }

  if (action === "confirm") {
    await interaction.message.edit({ components: [] }).catch(() => undefined);
    await interaction.editReply("Confirmed. This post is scheduled for the date and time above.");
  } else if (action === "reject") {
    const retry = new ButtonBuilder().setCustomId(`marketing:${id}:${revision}:retry`)
      .setLabel("Retry this day").setStyle(ButtonStyle.Secondary);
    await interaction.message.edit({ components: [new ActionRowBuilder<ButtonBuilder>().addComponents(retry)] }).catch(() => undefined);
    await interaction.editReply("Rejected. This day will be skipped unless you retry it and approve a new version.");
  } else {
    await interaction.editReply("Retry queued for this day. Cargo Rush will send a replacement here for review.");
  }
}
