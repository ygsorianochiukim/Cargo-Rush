# Developer ticket agent

Staff report a page issue from the CargoUI header and follow it under **Support → My Tickets**. Developers open **Development → Reported Issues** to see all reports in their company. They can download the submitted screenshot, retry a failed or stalled attempt, open the GitHub PR, and mark a report resolved after checking the fix.

The browser asks which tab to capture. Staff can crop the preview or upload an image. The API keeps the submitted image in private storage. With the runner enabled, Codex receives the issue text, page path, and submitted image. GitHub receives the feature branch and a technical summary. Ask staff to crop out payroll, customer information, and credentials before sending a report.

## Configure the API

Deploy the migration and navigation seeder through the normal release process. Set these values in the API’s shared environment and rebuild its configuration cache.

```dotenv
DEVELOPER_TICKETS_COMPANY=your-company-code
DEVELOPER_TICKETS_REPOSITORY=owner/repository
DEVELOPER_TICKETS_RUNNER_TOKEN=your-random-secret
```

Generate the runner secret with `openssl rand -hex 32`. Use the code of the company that should supply the queue. Each API deployment has one configured company and repository. Ticket submission and tracking are available while the runner is offline.

## Start the runner

Run the script under a dedicated Linux user or container with Node.js 22, Git, GitHub CLI, and Codex CLI. Give it a clean home and workspace without deployment keys, production data, or stored GitHub credentials. Let the runner use a separate GitHub account with a repository-scoped token for writing feature branches and pull requests. Keep that account outside the bypass list for the `staging` and `main` rulesets.

Inject the following environment variables through the runner’s service or secret manager.

| Variable | Value |
| --- | --- |
| `DEVELOPER_TICKETS_API_URL` | CargoApi origin over HTTPS |
| `DEVELOPER_TICKETS_RUNNER_TOKEN` | Same secret configured on CargoApi |
| `GH_TOKEN` | Agent account token restricted to the target repository with Contents and Pull requests write access |
| `OPENAI_API_KEY` | Key for the dedicated agent |

```bash
node deploy/scripts/developer-ticket-agent.mjs --watch
```

Omit `--watch` for a single pass. Each pass refreshes PR statuses and claims at most one queued ticket. The runner clones `staging`, asks Codex to work in the clone, and creates a draft PR from `feature/ticket-<ticket-id>` to `staging`. The agent shell runs with workspace write access and network access disabled. Preinstall toolchains and cache dependencies on the runner if you want the agent to run tests offline. GitHub CI runs as configured for the PR.

## Discord PR alerts

Create an incoming webhook in the private **#developer-pr-alerts** channel. Store its URL as `DEVELOPER_TICKETS_DISCORD_WEBHOOK` in `/etc/cargo-developer-agent/discord.env` with mode `0600` and restart the runner. Optionally set `DEVELOPER_TICKETS_WEB_URL` to the full **Reported Issues** URL to link back to Cargo Rush.

The runner posts the PR description, diff size, and GitHub link for new draft PRs. It also alerts when a run ends in **Needs attention** or **Awaiting reply**, with the ticket title and reference. The conversation and screenshot stay on the ticket. Unsent alerts are retried without rerunning the ticket.

## Ticket conversations

When the agent needs a decision, it asks a question and the ticket moves to **Awaiting reply**. The reporter and company developers can reply in the ticket. Their reply queues the same ticket, and the runner receives the most recent conversation messages alongside the original report. A ticket with a pull request keeps its conversation for reference while review continues in GitHub.

Deploy the CargoApi migration before updating the standalone runner on the VPS. Restart the runner after installing the matching script so it can ask structured clarification questions.

## Review and deploy

Require a human approving review and passing CI checks on `staging` and `main`. Assign the repository’s review requirement to the authorized reviewer where supported. The script pushes only the ticket’s feature branch and has no merge or deployment command. GitHub branch rules enforce the same boundary for the runner account. [GitHub rulesets](https://docs.github.com/en/repositories/configuring-branches-and-merges-in-your-repository/managing-rulesets/available-rules-for-rulesets)

Review the issue, diff, and verification in the draft PR. When you are satisfied, mark it ready and approve and merge it through GitHub. The existing deployment pipeline handles the resulting `staging` push. The ticket shows **PR merged** after the runner syncs. Mark it **Resolved** after verifying the fix on staging. A stopped attempt becomes retryable after 45 minutes.
