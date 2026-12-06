import { ActionRowBuilder, ButtonBuilder, ButtonStyle, MessageFlags, type Interaction } from "discord.js";

import { CargoApiError, type CargoClient } from "./cargo.js";

export async function reviewMarketingPost(interaction: Interaction, cargo: CargoClient): Promise<void> {
  if (!interaction.isButton() || !interaction.inGuild() || interaction.message.author.id !== interaction.client.user.id) return;
  const match = /^marketing:([0-9A-HJKMNP-TV-Z]{26}):(\d+):(confirm|post_now|reject|retry)$/i.exec(interaction.customId);
  if (!match) return;

  const [, id, revision, action] = match;
  await interaction.deferReply({ flags: MessageFlags.Ephemeral });
  let status: string | undefined;
  let replacementPlanned = false;
  try {
    const result = await cargo.reviewMarketingPost(id!, {
      reviewer_id: interaction.user.id,
      channel_id: interaction.channelId,
      message_id: interaction.message.id,
      revision: Number(revision),
      action,
    });
    status = result.data?.status;
    replacementPlanned = result.data?.replacement_planned === true;
  } catch (error) {
    const content = error instanceof CargoApiError && error.status === 403
      ? "Only the configured reviewer can act on posts in this channel."
      : error instanceof CargoApiError && error.status === 409
        ? error.apiMessage ?? "This review is no longer current. Check the plan in Marketing."
        : "Cargo Rush could not save this review. Please try again.";
    const latest = error instanceof CargoApiError && error.status === 409 ? error.latestReviewMessageId : undefined;
    const link = latest && /^\d{17,20}$/.test(latest) && latest !== interaction.message.id
      ? ` [Go to current review](https://discord.com/channels/${interaction.guildId}/${interaction.channelId}/${latest})` : "";
    await interaction.editReply({ content: content + link });
    return;
  }

  if (action === "confirm" || action === "post_now") {
    await interaction.message.edit({ components: [] }).catch(() => undefined);
    const message = action === "confirm" ? "Confirmed. This post is scheduled for the date and time above."
      : status === "published" ? "Published to the configured Facebook test Page."
      : status === "publish_failed" ? "Facebook did not confirm delivery. Check the Page and Cargo Rush before retrying."
      : "Queued for immediate posting to the configured Facebook test Page.";
    const replacement = action === "post_now" && replacementPlanned && status !== "publish_failed" && status !== "missed"
      ? " A fresh draft for the original slot will be sent here for review after Facebook confirms the early post."
      : "";
    await interaction.editReply(message + replacement);
  } else if (action === "reject") {
    const retry = new ButtonBuilder().setCustomId(`marketing:${id}:${revision}:retry`)
      .setLabel("Retry this day").setStyle(ButtonStyle.Secondary);
    await interaction.message.edit({ components: [new ActionRowBuilder<ButtonBuilder>().addComponents(retry)] }).catch(() => undefined);
    await interaction.editReply("Rejected. This day will be skipped unless you retry it and approve a new version.");
  } else {
    await interaction.editReply("Retry queued for this day. Cargo Rush will send a replacement here for review.");
  }
}
