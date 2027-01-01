# Cargo Rush Discord assistant

A conversational assistant on Discord that answers questions about the business from live Cargo Rush data: sales, income, expenses, trips and trip history, schedules, trucks, drivers, customers, invoices, assets, payroll.

Use **Administration → Assistant Settings** to enable the bot, select an AI provider and manage access to chat. Changes reach the bot within a minute. AI chat is read-only. Separate buttons and forms handle authorized finance actions.

## How people use it

- Before channels are configured, **DM the bot**, **@mention it** in a channel, or **reply** to one of its messages.
- It remembers the conversation (per DM, per channel), so follow-ups like "how about last month?" work.
- Say `reset` or `new topic` to start fresh.
- Only Discord IDs listed in Assistant Settings get answers.

## Private channels and finance updates

1. In Discord, create private server text channels such as **#assistant**, **#finance-bot**, and optionally **#finance-alerts**. Deny **View Channel** for **@everyone**, then give access to the bot and the staff who should be able to read the conversation and reports. Give the bot **Send Messages**, **Read Message History**, and **Attach Files** in the appropriate channels.
2. Save the channel IDs or Discord channel links under **Development → Automation Dashboard → Manage Discord bots** in Cargo Rush. Optionally set the minimum PHP amount for large payment alerts. In **Administration → Roles**, grant **Development → Developer Access** to your Developer role.
3. Once any channel is configured, authorized users can ask questions directly in the configured Assistant and Finance channels without a mention. The Alerts channel is for notifications. If it is blank, alerts go to the Finance channel.

Finance posts a report for the previous date after midnight in the bot's configured timezone (Asia/Manila by default). It includes recorded payments, invoice statuses the overdue check changed, and the check run history. Completed checks that marked invoices overdue, failed checks, and payments at or above the configured threshold are reported on the next polling cycle. Reports run independently of the AI provider while the assistant switch is on. Keep the bot's data directory between deployments to retain delivery progress.

Finance also sends billing cutoff reminders from 9:00 a.m. Manila time. On each day of the billing window, it lists the count and balance of trip invoices still to be marked billed. On the recommended payment date, it reports billed trip invoices that still have a balance. The dates come from **Billing & Invoice**, and the reminders go to the private Finance Alerts channel or its Finance channel fallback.

## Virtual Office agents

In **Development → Automation Dashboard**, users with **Developer Access** can add an agent with a name and purpose. Administrators can also add agents in **Virtual Operations → AI Agent Office**. Select a Discord server when the bot has reported its servers. Agents saved before that wait for the bot to connect. The bot uses its only server or the server of the configured private Assistant channel. If it cannot pick a server, open the agent in Virtual Office and choose one there.

The paired bot creates the private text channel on its next check and the Virtual Office shows a link when it is ready. Grant the bot **Manage Channels**, **View Channel**, **Send Messages**, and **Read Message History** in that server. Update the permissions for an existing installation if needed.

Discord administrators can grant other members access to the channel. A Cargo Rush administrator approves their Discord IDs in **Assistant Settings → Who can message it**. Approved users can ask questions directly in the agent’s designated private channel. The agent replies there, and users can ask follow-up questions or type `reset` to clear their conversation in that channel.

Virtual Office agents use live Cargo Rush records and their configured purpose to answer or hand off questions to specialists. Discord requests and handoffs use the bot role selected under **Assistant Settings → What the bot can see**. In-app requests and handoffs use the signed-in Cargo Rush account’s permissions.

## Expense receipts

Upload a JPEG, PNG, or WebP receipt of up to 2 MB directly in the private Finance channel. The bot saves the original, uses the configured AI provider to read the image, and shows an Other Expenses preview. **Update** sends the uploader a private link to the authenticated Cargo Rush editor. Save the draft and click **Update** in Discord to refresh the preview. **Confirm** creates one expense after the required fields validate. **Cancel** archives the draft and original image.

An administrator grants the uploader **Confirm receipts** under **Administration → Assistant Settings → Who can message it**. Only the uploader can use the preview buttons. **Other Expenses → Expense archive** contains the original images, draft revisions, and archived expense entries. Confirmed receipt expenses appear in the daily finance report.

## Payroll alerts

Set a dedicated private **HR assistant channel** in the Automation Dashboard. Give access to the bot and the staff authorized to see employee pay. The bot sends Office and Crew payroll alerts with the planned pay date, total payroll cost, and each employee’s net pay.

Under **Benefits → Payroll cutoff**, set any planned pay date overrides and enable **Prepare Office and Crew payroll drafts automatically**. Laravel checks daily at noon Manila time and creates drafts on their planned pay date after the cutoff has closed. Review, approval, and payment continue through the existing payroll screens.

## Budget approvals

Save a private text channel under **Development → Automation Dashboard → Manage Discord bots → Budget approvals channel**. Give the bot access to view the channel, send messages, embed links, and read message history. The bot checks for budget and transfer requests every five seconds. If someone decides a request before its first delivery, the bot posts the decision and reviewer in the channel.

Each approver opens **Budget Approvals → Link Discord** in Cargo Rush, clicks **Link Cargo Rush** on a request in Discord, and pastes the one-time code in the dialog. The bot records **Approve** and **Decline** under the linked Cargo Rush account and updates the card when a request is decided in either app.

## Finance approvals and settlements

1. Deploy the API with its migrations, the web app and the paired Discord bot. Check that the bot is connected in **Administration → Assistant Settings**. Finance buttons work independently of the AI key.
2. In **Development → Automation Dashboard → Manage Discord bots**, enable **Finance approvals and settlements**. Enter an existing private **Budget approvals channel** or leave it empty to create **#finance-approvals** on the same server as the private **Finance channel**. Automatic creation requires **Manage Channels**. The bot saves the new ID as the Budget approvals channel.
3. Grant access to authorized Finance staff in Discord. A new channel starts with access for the bot and server administrators. Keep **View Channel** off for **@everyone**. Everyone in the channel can see request cards and aggregate balances.
4. Each reviewer selects **Link Discord** in Treasury or Budget Approvals, then **Link Cargo Rush** in Discord and enters the code within ten minutes. Never post codes in chat. Cargo Rush checks the linked user's current permissions on each action.

The bot updates one queue message each minute. Keep the bot data directory persistent across restarts. The queue excludes nonpositive balances and transfers already in transit. Older owner balances remain available in statements.

Each outstanding PHP truck rental and each positive truck share on a closed owner cutoff gets its own settlement card. **Review & settle** opens the linked bill privately. A truck card stays tied to that bill when the queue changes. A changed bill requires a fresh review. Once a bill leaves the queue the bot removes the card's controls on its next sync.

When several trucks share an owner cutoff, **Review owner payout** shows all truck shares, including deductions, and the combined transfer amount. Record the full transfer once. The other cards for that payout close together. The cards record completed payments using the linked staff member's existing permissions.

The server's Laravel scheduler posts the **Finance · due dates and cutoffs** report at 9 AM Manila time when there are dates to report. It checks hourly through 11 PM, updating the same day's message if anything changes. Longer reports use additional pages. It covers overdue items, today and the following seven days, including scheduled bills, owner and payroll cutoffs, office and crew pay dates, outstanding remittances and today's billing follow-ups. Payroll drafts are flagged for review. Individual pay and employee names stay out of this report.

Finance cutoff reporting begins with 6–15 December 2026. Open subcontracted cutoffs appear first, including those with billing dates beyond the seven-day preview. Older periods remain in historical statements. Standalone bills follow their own due dates.

Deployment enables recurring delivery only in the server environment running the Discord bot. Confirm that the server has the correct channel ID, a readable token and the Finance approvals switch enabled. Use `php artisan cargo:finance-dates --company=COMPANY_CODE --preview` for a read-only preview.

The same private channel receives a daily fund report at 8 PM Manila time for the current day from midnight through the run. Preview it with `php artisan cargo:finance-dates --daily-funds --company=COMPANY_CODE --preview`. It lists posted cash movements, separates transfers and reversals, and shows the closing total across cash, checking and savings. The existing finance activity digest and deadline reports continue independently.

For a live test, open Settings → Automation & integrations → Manage Discord bots → Daily cash report. Operators with automation management and finance access can choose yesterday or today (Manila), then select **Run now** to preview actual cash movements. The preview shows the saved private Budget approvals channel and email recipient. **Send to Discord and email** refreshes the Discord post for that date and sends the report to the saved mailbox. Finance managers can change **Daily cash report email** or clear it to use Discord alone. The scheduled report uses the same destinations. A manual test may send an additional email before the 8 PM report. Today is selected by default. The scheduled report shows its snapshot time. For later transactions, run it again that evening or select yesterday the following day. Set `DISCORD_MANUAL_DAILY_FUNDS=false` on the API and refresh Laravel's configuration cache to hide the control and disable the endpoint. The scheduled report is controlled separately.

- **Approve** and **Decline** normally require a linked approver. When a company's `discord_cash_advance_approval_channel_id` matches its private Budget approvals channel, anyone with access to that channel can decide cash advances without account linking or the OIC role. The API records the Discord user ID. Keep channel membership limited to authorized reviewers. Loans and budget requests retain their usual rules. Approved employee loans and advances still need a separate **Fund releases** action.
- **Review settlements** displays one bill privately. For a completed PHP expense payment or owner bank transfer, enter the exact peso amount without commas, funding account and budget subcategory. Owner transfers require a bank reference and remain in transit until receipt is confirmed. Reviews expire after five minutes and a changed bill requires a fresh review.
- Recording a payment updates Cash Flow. It never instructs a bank to transfer funds. Use Cargo Rush for payroll, supplier invoices, unassigned cards, other currencies and other payment types.

Disabling **Finance approvals and settlements** stops the settlement queue and blocks payment submissions. The existing Budget approvals channel continues to receive request cards while configured and enabled.

### Local cash advance buttons

When a development API shares the deployed Discord application, you can run only the cash advance buttons for that API. Run `npm run build` and then `npm run start:cash-advances`. The listener defaults to `http://127.0.0.1:8000/api/v1` and stores its pairing in `data/local-advances`. Check any `CARGO_API_URL`, `DATA_DIR` and `CARGO_BOT_TOKEN` overrides before starting it. Approve the connection code in the local Assistant Settings if prompted. This process handles channel-based cash advance decisions while the API sends the cards. Use one listener per channel. The full bot already handles these buttons when paired with the same API.

## Billing fuel reviews

Open **Development → Automation Dashboard → Manage Discord bots**. Choose a server under **Create private Billing channel in** and save the settings. The bot needs **Manage Channels** to create **#billing**. You can also enter an existing private channel ID. Grant the billing team access to the channel and allow the uploaders in Assistant Settings.

The bot sends a reminder three days before the billing window ends in Manila time. Upload one JPEG, PNG, or WebP table up to 2 MB with dates, CDO, and Butuan diesel prices. The upload belongs to the cutoff covering the image dates. Send separate images for different cutoffs. To specify a cutoff explicitly, add `cutoff YYYY-MM-DD` to the message with a date in that cutoff.

Ask directly in **#billing**, for example `What are the latest diesel prices?`, `What was the CDO price on 2026-11-20?`, `What about Butuan?`, `Any reviews pending?`, or `When do we bill?`. The bot identifies prices awaiting review and the prices already approved. Type `reset` to start a new conversation.

Open **Billing → Changes history** to verify or adjust the extracted prices and approve the review. Cargo Rush applies the existing rate card by delivery date and trip origin. The change history shows the prices before and after. Marking invoices billed also applies the approved prices to matching trips added after approval.

## Setup

1. **Bot settings file.** `cp .env.example .env` and set `CARGO_API_URL`. That is the only setting it needs, and it never changes.
2. `npm ci && npm run build && npm start`. The bot prints a connection code.
3. **Cargo Rush → Administration → Assistant Settings.** Approve the request showing that code. The bot saves its own token in `data/credentials.json`.
4. On the same page: paste the Discord bot token and the AI key (both stored encrypted), add the Discord IDs that may ask, and switch it on. The bot picks these up within a minute.
5. The bot log prints the invite link; open it to add the bot to your server.

Disconnecting the bot on the page makes it ask to connect again; approve the new code. Discord needs **Message Content Intent** turned on (Developer Portal → Bot).

## Development

```
npm run dev        # restarts on change
npm test
npm run typecheck
```

## On the server

The deploy workflow builds and runs it. Set the GitHub environment variable DISCORD_BOT=on on one environment; see deploy/README.md, "The Discord assistant".
