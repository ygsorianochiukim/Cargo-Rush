import { join } from "node:path";
import { Client, Events, GatewayIntentBits } from "discord.js";

import { reviewBudgetRequest } from "./budget-approvals.js";
import { CargoClient } from "./cargo.js";
import { privateTextChannel } from "./channels.js";
import { loadConfig } from "./config.js";
import { CredentialStore, pair } from "./pairing.js";
import { RemoteSettings } from "./settings.js";

// For a local API using the same Discord application as a deployed bot. The
// API posts advances. Do not start the other polling or reporting workflows.
async function listen() {
  const config = loadConfig({
    CARGO_API_URL: process.env.CARGO_API_URL || "http://127.0.0.1:8000/api/v1",
    DATA_DIR: process.env.DATA_DIR || "data/local-advances",
    CARGO_BOT_TOKEN: process.env.CARGO_BOT_TOKEN,
  });
  const credentials = new CredentialStore(join(config.DATA_DIR, "credentials.json"));
  let token = config.CARGO_BOT_TOKEN || credentials.load();
  if (!token) {
    token = await pair(config.CARGO_API_URL);
    credentials.save(token);
  }
  const cargo = new CargoClient(config.CARGO_API_URL, token);
  const settings = await new RemoteSettings(cargo).get();
  const id = settings.discord_budget_channel_id;
  if (!settings.budget_approvals_enabled || !id || !settings.discord_token) {
    throw new Error("Missing private channel or bot settings.");
  }

  const client = new Client({ intents: [GatewayIntentBits.Guilds] });
  client.once(Events.ClientReady, async () => {
    try {
      await privateTextChannel(client, id);
      console.log("Listening for cash advance buttons in the private approvals channel.");
    } catch {
      console.error("Check the private approvals channel and bot permissions.");
      await client.destroy();
      process.exitCode = 1;
    }
  });
  client.on(Events.InteractionCreate, interaction => {
    if (interaction.isButton() && interaction.channelId === id && interaction.customId.startsWith("cash-advance:")) {
      void reviewBudgetRequest(interaction, cargo).catch(() => console.error("Cash advance interaction failed."));
    }
  });
  await client.login(settings.discord_token);
}

listen().catch(() => {
  console.error("Could not start the cash advance listener. Check the API connection, pairing and Discord settings.");
  process.exit(1);
});
