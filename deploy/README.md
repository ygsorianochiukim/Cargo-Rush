# Deployment

Two environments, one VPS each (or one box with both — the layout keeps them
apart either way), driven entirely by which branch you push to.

| Branch    | GitHub Environment | Deploy path                     | What it is |
|-----------|--------------------|---------------------------------|------------|
| `staging` | `staging`          | `/var/www/cargo-rush/staging`    | Where work lands first |
| `main`    | `production`       | `/var/www/cargo-rush/production` | Live |

`cargoApp` (Expo) is not part of this. It ships through EAS to the Play Store
and has its own `eas.json`.

## Promotion rules

Open a pull request from a `feature/*` branch in this repository into `staging`.
Wait for CI, merge the PR, and verify the staging deployment. Open a second
PR from `staging` into `main` to promote that tested revision to production.

GitHub requires the `Feature into staging` and `Staging into main` checks on
their respective target branches. Both checks validate the PR source and CI
results. Production also requires a successful deployment of the PR head to
the `staging` environment. Direct pushes are blocked for both targets.

## How a deploy works

A push runs `.github/workflows/deploy.yml`:

1. **test** — the full Pest suite and an Angular production build, the same job
   pull requests run. A failure here stops everything.
2. **build** — installs Composer dependencies with `--no-dev`, builds CargoUI
   and CargoMarketing for the target environment, and tars the result. The VPS never needs
   Composer, Node, or a build toolchain.
3. **deploy** — uploads the tarball into `releases/<run>-<sha>/`, then runs
   `bin/release.sh` on the server, which migrates, caches config, and flips the
   `current` symlink. A smoke test hits `/up` and `/`.

Releases are kept for rollback; the five most recent survive pruning.

### On-disk layout

```
/var/www/cargo-rush/staging/
├── shared/
│   ├── .env                    written once by provision.sh, never deployed
│   └── storage/                uploads, logs, sessions — survives every release
├── releases/
│   ├── 41-a1b2c3d/
│   │   ├── CargoApi/           .env and storage are symlinks into shared/
│   │   ├── CargoUI/browser/
│   │   └── CargoMarketing/browser/
│   └── 42-e4f5g6h/
└── current -> releases/42-e4f5g6h
```

### Hosts per environment

The API and the SPA are separate origins:

| | API | SPA |
|---|---|---|
| production | `api.cargorush-logistics.com` | `app.cargorush-logistics.com` |
| staging | `staging.cargorush-logistics.com` | `staging-app.cargorush-logistics.com` |

The API and CargoUI have their own nginx vhosts, from two templates:
`api.conf.template` serves `CargoApi/public` through php-fpm,
`spa.conf.template` serves `CargoUI/browser` as static files with an
`index.html` fallback for the Angular router. Both point into the same
`current` symlink. The optional Marketing vhost serves
`current/CargoMarketing/browser` from the same release.

Three things make the cross-origin part work, and all three live in
`shared/.env` rather than in nginx:

- **`FRONTEND_URL`** names the SPA host. `config/cors.php` reads it, and a
  credentialed request cannot use a wildcard, so it has to be exact.
- **`SANCTUM_STATEFUL_DOMAINS`** names the SPA host too. Without it Sanctum
  treats the call as a token request rather than a first-party session one,
  and every authenticated route answers 401 while login itself looks fine.
- **`SESSION_DOMAIN`** is the parent both hosts share — `.cargorush-logistics.com`.
  This is the subtle one. CargoUI's `csrfInterceptor` reads `XSRF-TOKEN` out
  of `document.cookie` to echo back as `X-XSRF-TOKEN`; a host-only cookie set
  by the API host is not readable by JavaScript on the SPA host, so every
  write comes back 419. `provision.sh` derives it as the common suffix of the
  two hostnames.

`SESSION_SAME_SITE=lax` is still correct despite the different host: "site"
means the registrable domain, and both sit under the same one.

Because `apiUrl` is compiled into the bundle, the SPA is built with a
different Angular configuration per environment — `production` uses
`environment.prod.ts`, `staging` uses `environment.staging.ts`, and
`deploy.yml` picks by branch. Build the wrong one and you get an app that
looks correct and talks to the other environment's database.

## First-time setup

### 1. Provision each server

Clone the repo on the box and run it as root, once per environment. It takes
the API host and the SPA host, in that order:

```bash
ssh root@148.113.192.33
git clone https://github.com/ygsorianochiukim/Cargo-Rush.git /tmp/cargo
bash /tmp/cargo/deploy/scripts/provision.sh staging \
       staging.cargorush-logistics.com staging-app.cargorush-logistics.com
bash /tmp/cargo/deploy/scripts/provision.sh production \
       api.cargorush-logistics.com app.cargorush-logistics.com
```

Both environments can share one box — they get separate directories,
databases, nginx vhosts and systemd units. Pass the same name twice
(`provision.sh staging host host`) for a same-origin setup instead; the
cookie is then scoped to that single host, which is simpler and safer.

It installs nginx, PHP 8.5 + FPM, MySQL and certbot; creates the `deploy` user
and a `cargo_staging` database; writes `shared/.env` with a generated `APP_KEY`
and database password; installs the vhost, the queue worker and the scheduler
timer; and prints what is left to do.

Override the defaults with environment variables if you need to:
`PHP_VERSION`, `DEPLOY_USER`, `DEPLOY_ROOT`.

Re-running it is safe. The two files that other things also write —
`shared/.env` and the nginx vhost — are left alone once they exist, and it
says so rather than doing it quietly. The vhost matters because `certbot`
rewrites it to add TLS; regenerating from the template would throw that away.
`FORCE_NGINX=1` regenerates anyway and keeps a timestamped backup, after which
you re-run certbot. The database and its password are likewise left alone if
the database already exists.

### 2. Give GitHub a key

On your laptop, one key pair per environment:

```bash
ssh-keygen -t ed25519 -C cargo-rush-ci-staging -f ~/.ssh/cargo_ci_staging -N ''
```

Append the **public** half to the server:

```bash
ssh root@<host> "cat >> /home/deploy/.ssh/authorized_keys" < ~/.ssh/cargo_ci_staging.pub
```

### 3. DNS and TLS

Point all four hostnames at the box, then route them at the Caddy container
that owns :80 and :443 here. nginx listens on the docker bridge address
(`docker0`, printed by `provision.sh`), one port per host:

```caddy
staging.cargorush-logistics.com {
    reverse_proxy <bridge-ip>:3020
}
staging-app.cargorush-logistics.com {
    reverse_proxy <bridge-ip>:3021
}
api.cargorush-logistics.com {
    reverse_proxy <bridge-ip>:3010
}
app.cargorush-logistics.com {
    reverse_proxy <bridge-ip>:3011
}
```

Caddy issues the certificates itself; there is no certbot step. Do this **before** the first
deploy: the smoke test requests both hosts over HTTPS, and
`SESSION_SECURE_COOKIE=true` means sessions would not work over plain HTTP
anyway.

### 4. Create the GitHub Environments

`Settings → Environments`, one named `staging` and one named `production`.

Secrets, per environment:

| Secret            | Value |
|-------------------|-------|
| `SSH_HOST`        | The server's hostname or IP |
| `SSH_PRIVATE_KEY` | Contents of `~/.ssh/cargo_ci_staging` — the private half, whole file including the BEGIN/END lines |
| `SSH_KNOWN_HOSTS` | Output of `ssh-keyscan -t rsa,ecdsa,ed25519 148.113.192.33` |

Variables, per environment — `staging` shown, production takes the other pair:

| Variable      | Value |
|---------------|-------|
| `SSH_USER`    | `deploy` |
| `DEPLOY_PATH` | `/var/www/cargo-rush/staging` |
| `API_URL`     | `https://staging.cargorush-logistics.com` |
| `APP_URL`     | `https://staging-app.cargorush-logistics.com` |
| `MARKETING_URL` | Optional Marketing origin, for example `https://staging-marketing.cargorush-logistics.com` |
| `SHAREHOLDER_URL` | Shareholder portal origin. Production uses `https://elink-shareholders.cargorush-logistics.com`. |
| `SSH_PORT`    | Only if not 22 |
| `DISCORD_BOT` | `on` to run the Discord assistant from this environment. Leave it unset (off) everywhere else |

`API_URL` and `APP_URL` are both needed because the smoke test checks each
host and then checks that the API actually allows the SPA's origin — a CORS
mistake leaves both hosts healthy on their own while the app is unusable.

`SSH_USER` is a variable rather than a secret on purpose. A username is not
sensitive, and GitHub redacts every secret's literal text from all log output
— so storing the value `deploy` as a secret turns `deploy/README.md` into
`***/README.md` in every run, across the whole repository. Secrets are for
things that would matter if they leaked, not for everything to do with
deployment.

## Enable the marketing subdomain

Marketing uses the existing Cargo Rush accounts, company permissions, and
CargoApi. Choose the Marketing hostname under the same parent domain as the
API and CargoUI so the session and CSRF cookies work across all three hosts.

1. Point the new DNS record at the existing edge proxy.
2. Run `provision.sh` from an updated server checkout with the Marketing host
   as its fourth argument. For the current production hosts, for example:

   ```bash
   sudo bash deploy/scripts/provision.sh production \
     api.cargorush-logistics.com app.cargorush-logistics.com marketing.cargorush-logistics.com
   ```

   Add the Caddy route shown in the script output. The default Marketing
   upstream ports are `3012` for production and `3022` for staging.

   ```caddy
   marketing.cargorush-logistics.com {
       reverse_proxy <bridge-ip>:3012
   }
   ```

3. Set `MARKETING_URL` to the new HTTPS origin in the matching GitHub
   Environment. A push to `main` or `staging` then ships both UIs together and
   checks the Marketing route and API CORS when that environment has a
   Marketing URL. You can also rerun Deploy after changing the variable.

The CargoUI Marketing link forwards to the new host and preserves plan IDs
in existing links. New Discord review links go straight to the Marketing
host. An environment with an empty `MARKETING_URL` shows a setup message on
the CargoUI Marketing route.

## Enable the quotations subdomain

CargoQuotations is packaged in the staging and production releases. The
published rates and calculator run in the browser, and saved estimates stay
in that browser. Visitors can calculate quotes without signing in. To edit
route rates in the portal, use a Quotations hostname under the Cargo Rush
session cookie domain and sign in with a pricing manager account.

1. Point the chosen hostname at the existing edge proxy. Production uses
   `quotation.cargorush-logistics.com`.
2. Pass the hostname as the seventh argument to `deploy/scripts/provision.sh`.
   Keep the existing API, CargoUI and portal hostnames in their current
   positions. Pass an empty argument for each unused optional portal.
3. Add the Caddy route printed by provisioning. The default Quotations upstream
   port is `3015` in production or `3025` in staging.
4. Set `QUOTATIONS_URL` to the HTTPS origin in the matching GitHub Environment.
   Deploy passes `API_URL` to the portal, allows the portal origin in CargoApi
   CORS and enables the link from CargoUI.
5. Set `GOOGLE_MAPS_BROWSER_KEY` and `GOOGLE_MAPS_MAP_ID` in the API's shared
   `.env`. Allow the portal hostname on the browser key for map pins, place
   search and driving routes. The portal defaults to the company
   with code `cargorush-trucking-services`. Set `QUOTATIONS_COMPANY_CODE` to
   select a different company in that environment.

## Enable the shareholder subdomain

CargoShareholders ships with the same release as CargoUI and Marketing. Give the
portal a hostname under the same parent domain as the API for shared sign-in.

1. Point the shareholder hostname at the existing edge proxy.
2. Pass it as the fifth argument to the provisioning script. The fourth
   argument is the existing Marketing hostname. Use an empty fourth argument
   if the environment has no Marketing hostname.

   ```bash
   sudo bash deploy/scripts/provision.sh production \
     api.cargorush-logistics.com app.cargorush-logistics.com \
     marketing.cargorush-logistics.com elink-shareholders.cargorush-logistics.com
   ```

3. Add the Caddy route printed by the script, then reload Caddy. The default
   Shareholders upstream port is `3013` for production and `3023` for staging.
4. Set `SHAREHOLDER_URL` in the matching GitHub Environment to the new HTTPS
   origin, then run Deploy. The workflow checks the portal and its API access
   before reporting success.

### Changing `.env` without logging in

`shared/.env` is the base, and `APP_KEY` and `DB_PASSWORD` stay there, but
every deploy rewrites some keys in it from GitHub:

- `APP_URL`, `FRONTEND_URL`, `MARKETING_URL`, `SHAREHOLDER_URL`,
  `SANCTUM_STATEFUL_DOMAINS` and `SESSION_DOMAIN` are derived from the
  `API_URL`, `APP_URL`, `MARKETING_URL` and `SHAREHOLDER_URL` GitHub
  variables. Edit the origins, then rerun the deploy.
- **`ENV_OVERRIDES`** — an optional environment *secret* of `KEY=VALUE` lines,
  one per line, applied last. It can override those keys:

  ```
  MAIL_MAILER=smtp
  MAIL_HOST=smtp.example.com
  MAIL_PASSWORD="value with spaces goes in quotes"
  ```

Each key replaces its line in `shared/.env`, or is appended if new; every
other line is left alone. The previous file is kept as `shared/.env.bak`, and
the deploy log lists the names (never values) of keys that changed.

To apply a change without a code change: **Actions → Deploy → Run workflow**
on the branch. Removing a key from `ENV_OVERRIDES` does not delete it from the
server — set it to the value you want instead.

Production deploys also fill in absent marketing defaults for the RP Inquiry
test Page, the CargoRush company, and 09:00 Manila time. Staging does not receive
these production defaults. To manage credentials from GitHub, use the
`MARKETING_FACEBOOK_TEST_PAGE_TOKEN` environment secret and the
`MARKETING_DISCORD_REVIEWER_ID` environment variable. Existing server values
are kept when those GitHub entries are blank. `ENV_OVERRIDES` takes precedence.

`SSH_KNOWN_HOSTS` is a secret rather than an `ssh-keyscan` at deploy time on
purpose: keyscan trusts whatever answers on the night, which is not
verification.

On the `production` environment, also turn on **Required reviewers**. It is the
one thing that stops an accidental push to `main` going straight to live.

Until an environment has all six, its deploy job fails on the first step and
names what is missing. Tests and the release build still run, so a push before
the server exists tells you whether the code is good — it just has nowhere to
put it.

### The Discord assistant

Set `DISCORD_BOT=on` on **one** environment only. Both environments' bots
would otherwise log in with the same Discord token and answer every message
twice. Nothing else goes into GitHub: the bot's only setting is `API_URL`,
which the deploy already has.

Each deploy ships the bot with its own Node runtime, keeps it running from a
crontab line as the deploy user (no root, no systemd unit, back within a minute
after a crash or reboot), and restarts it on the new release. The first time it
starts it asks to connect: approve the code under **Administration → Assistant
Settings**, then paste the Discord bot token and the AI key on the same page.
Its log is `shared/discord-bot/bot.log`; its saved credentials and memory are in
`shared/discord-bot/data/`.

The deploy workflow also sets `DISCORD_FINANCE_REPORTS=true` for the API in the environment with `DISCORD_BOT=on`. The Laravel scheduler checks Finance deadlines hourly from 9 AM through 11 PM Manila time. In that server's **Manage Discord bots**, enable **Finance approvals and settlements** and set **Budget approvals channel** to the existing private finance approvals channel. The server must have a readable Discord bot token in **Assistant Settings**. Local database settings do not travel with a code deployment. Check the preview with `php artisan cargo:finance-dates --company=COMPANY_CODE --preview`.

At 8 PM Manila time every day, the same server posts that day's cash-on-hand report through the time of the run to the private Finance approvals channel. Check `php artisan cargo:finance-dates --daily-funds --company=COMPANY_CODE --preview` against Company Fund History. The report uses the date each movement was recorded in Manila. For postings after 8 PM, use the manual run for that date to refresh the Discord post. It works back from current account balances to exclude later postings. A negative opening or closing balance triggers a warning. The same report goes to the company’s **Daily cash report email** in Settings → Automation & integrations → Manage Discord bots. The migration initializes the approved Cargo Rush contact when it matches the company record. Verify the address after deployment. Clearing the address disables email. Configure a delivering Laravel mailer such as `MAIL_MAILER=smtp` and the SMTP and sender settings on the scheduler host. Log and array transports are treated as unavailable. A failed email does not prevent Discord posting. The manual preview lists both destinations and sends nothing until confirmed.

### Invoice email workflow

Set the authorized sender in **Development → Automation Dashboard → Invoice email sender**. Newly billed trip invoices go to the customer's **Billing email**, or to **Contact** when it contains an email address. If either address is missing, **Billing & Invoice → Email history** shows the skipped transaction. After correcting the addresses, choose **Retry email** on that transaction.

For each **Mark as billed** action, CargoApi's queue worker posts one JSON request per customer, billing cutoff, and currency to `https://n8n.cargorush-logistics.com/webhook/cargomail`. Each email includes one A3 trip billing sheet with the newly billed invoices in that group. Set `INVOICE_EMAIL_WEBHOOK_URL` to use a separate workflow for an environment. If the webhook uses Header Auth with an `Authorization: Bearer …` value, set `INVOICE_EMAIL_WEBHOOK_TOKEN` to the token on the API server. [n8n Webhook node](https://docs.n8n.io/integrations/builtin/core-nodes/n8n-nodes-base.webhook/)

The webhook body provides `event` (`invoice.billed`), `delivery_id`, `invoice_id`, `invoice_number`, `billing_number`, `invoice_ids`, `invoice_numbers`, `to`, `from`, `from_name`, `subject`, `message`, `billing_cutoff`, and `attachment`. For newly issued billing sheets, `invoice_number` and `billing_number` contain the same sequence number, such as `001`. The `invoice_ids` and `invoice_numbers` arrays identify the underlying trip invoices, and `invoice_id` identifies the first. Use `message` as the plain-text body to include the customer greeting and billing cutoff. The attachment has `filename`, `mime_type`, and `base64` fields. Pass `body.attachment.base64` into a binary field, then attach that field in the email step. `Idempotency-Key` matches `delivery_id`. [n8n binary data format](https://docs.n8n.io/build/work-with-data/understand-n8ns-data-structure/)

Return `{"status":"sent"}` after the email step succeeds so Cargo Rush can record **Sent**. A successful HTTP response without that body records **Webhook accepted**. After a timeout, check the n8n execution before sending another copy. [n8n webhook response modes](https://docs.n8n.io/integrations/builtin/core-nodes/n8n-nodes-base.webhook/#respond)

### 5. Push

```bash
git push origin staging
```

Watch it under Actions. The run ends with a `GET /up -> 200`.

## Facebook test Page publishing

After deploying the API, Marketing app and Discord bot, open **Marketing → Publishing settings**.
Set the AI and Discord connection, approve the bot pairing if needed, and save the Discord
review channel. Under **Facebook test Page publishing**, save the test Page ID, Page access
token and Discord reviewer user ID. CargoRush uses the signed-in company and
defaults to 09:00 Manila time. The token is stored encrypted and can be replaced
in the form. The Meta token needs the Page content creation task and
`pages_manage_posts`, `pages_read_engagement` and `pages_show_list` permissions.

Generate a new plan to get the Discord review buttons. Its first posting slot
is the next morning, and the Laravel scheduler and queue worker publish
confirmed posts on their dates. Existing environment settings serve as a
fallback for the configured company until its settings are saved in Marketing.

**Post now** sends the current draft to Facebook immediately. Once Facebook confirms it,
Marketing moves the post to **Published early** and generates fresh content for the original
slot if that time is still in the future. The replacement gets its own Discord review and
must be confirmed before it is scheduled. A failed replacement can be retried from the campaign plan.

## Lead attribution

Set `MARKETING_LEADS_COMPANY_ID` to the company that owns the marketing plans.
The optional `MARKETING_QUOTE_URL` defaults to the CargoRush public quote form.

**Website.** Configure the same server-only `MARKETING_QUOTE_WEBHOOK_TOKEN` on
CargoApi and the public website, and set the website's `CARGO_MARKETING_API_URL`
to the matching API origin. Website quote and contact forms preserve campaign
attribution and use a stable reference for retries. The endpoint accepts the
form type, name, email, phone and request details for lead follow-up.

```http
POST /api/v1/marketing/webhooks/quote
Authorization: Bearer <website integration secret>
Content-Type: application/json

{"quote_reference":"QUOTE-123","website_form":"quote","utm_content":"<campaign draft ID>"}
```

The public website also sends aggregate page views and contact link clicks to
`POST /api/v1/marketing/webhooks/website-activity` using the same token.
Marketing's Analytics page groups activity by Philippine date and shows the
lead pipeline, sources and top posts with links to the matching lead records.

**Messenger.** Set `MARKETING_MESSENGER_APP_SECRET` to the Meta App Secret and
`MARKETING_MESSENGER_VERIFY_TOKEN` to the token you enter while verifying
`/api/v1/marketing/webhooks/messenger` in Meta. Subscribe the publishing Page to
`messages`, `messaging_postbacks` and `messaging_referrals`. If another Meta
app already handles Page moderation, use a separate app for Messenger intake.
The Page ID must match the company’s configured Facebook publishing Page.

New Facebook posts include the tracking links for the enabled integrations.
Marketing shows website forms and Messenger contacts per post. An inbound
message counts once per Messenger contact per attributed post, within 24 hours
of the referral. Direct leads are counted under company leads without a source
post.

The Marketing dashboard shows which automatic lead channels are configured and
when each last received a lead. The dashboard and Leads page refresh every
30 seconds while visible. A channel marked Configured has the required CargoApi
settings. The latest lead timestamp confirms when a submission was received.

## Website quotations

Set the following in the matching CargoApi GitHub environment's `ENV_OVERRIDES`
secret or in its VPS `shared/.env`. The production file is
`/var/www/cargo-rush/production/shared/.env`. Use the same settings and pricing
company for the matching website environment.

| Setting | Value |
| --- | --- |
| `MARKETING_LEADS_COMPANY_ID` | Reuse the Marketing intake company ID. Company owners can verify it in `data.id` from `GET /api/v1/company`. |
| `MARKETING_QUOTE_WEBHOOK_TOKEN` | Reuse the website integration token. For a new integration, generate it on the server with `openssl rand -hex 32` and copy it to the website's runtime environment. |
| `ORS_API_KEY` | Copy the OpenRouteService key from the [HeiGIT account dashboard](https://account.heigit.org/). |
| `ORS_URL` | Use `https://api.heigit.org/openrouteservice`. Update any existing override that points at the retired endpoint. [HeiGIT migration notice](https://heigit.org/changes-in-the-openrouteservice-universe/) |
| `MARKETING_WEBSITE_QUOTATION_BOUNDS` | Enter the approved service area's bounding coordinates in `south latitude,west longitude,north latitude,east longitude` order. Both route pins must be inside. |
| `MARKETING_WEBSITE_QUOTATION_MAILER` | Use `website_quotations` for the dedicated account, or `smtp` to use the default CargoApi SMTP settings. |
| `QUOTATION_SMTP_HOST`, `QUOTATION_SMTP_PORT` | Use the same SMTP host and port as the website form mailer. |
| `QUOTATION_SMTP_USERNAME`, `QUOTATION_SMTP_PASSWORD` | Supply the main account and its SMTP password in the protected runtime environment. |
| `QUOTATION_SMTP_FROM` | Set to the monitored sender address. Defaults to the SMTP username. |

For Resend over SMTP, verify your sending domain and create a sending key.
Set `MAIL_HOST=smtp.resend.com`, `MAIL_PORT=465`, `MAIL_SCHEME=smtps`,
`MAIL_USERNAME=resend`, and use the sending key as `MAIL_PASSWORD`.
Set `MAIL_FROM_ADDRESS` to a monitored address on the verified domain.
[Resend SMTP setup](https://resend.com/changelog/smtp-service)

After editing the VPS environment directly, run `php8.5 artisan config:cache`
from `current/CargoApi`. A normal CargoApi deploy rebuilds that cache.
Then set `CARGO_MARKETING_API_URL` to the matching `API_URL`, copy the shared
token, and set `WEBSITE_INSTANT_QUOTES_ENABLED=true` in the website runtime
environment. Restart the website service and send a staging quotation to a
test inbox to verify the total and PDF attachment.

## Marketing prospecting

Set `MARKETING_OUTREACH_COMPANY_ID` to the Cargo Rush company that should own
outreach. Marketing → Prospecting offers a free OpenStreetMap directory search.
It queries public listings on demand by business type and Philippine area and
shows addresses, websites, public phone numbers, and eligible company inboxes
where listed. Coverage depends on the directory. Searches are cached and the
screen credits OpenStreetMap. If Overpass is unavailable or returns no listings,
Photon can still look up names and addresses. To use dedicated instances, set
`MARKETING_OSM_GEOCODER_URL`, `MARKETING_OSM_OVERPASS_URL`, or
`MARKETING_OSM_PHOTON_URL` to their endpoints.

Optional in-app providers are available when configured.

- **Google Places** searches by business type and Philippine city or region.
  Enable [Places API (New) in a billing-enabled Google Cloud project](https://developers.google.com/maps/documentation/places/web-service/get-api-key).
  Restrict the key to Places API (New) and your API server's outbound IP when
  it is static. Put the key in the Laravel server environment as
  `MARKETING_GOOGLE_PLACES_API_KEY` and rebuild the Laravel config cache if used.
  Website links use the [Text Search Enterprise SKU](https://developers.google.com/maps/documentation/places/web-service/text-search).
  The portal displays Google results for the current search. Save prospect
  details separately from the business's official contact page. **Search on
  Google Maps** opens the query directly in Google Maps and needs no API key.
- **Brave Search** uses the server-side `MARKETING_BRAVE_SEARCH_KEY` to find
  official pages and published company inboxes. Use a search plan that supports
  your use of the results.

Search results with a company website show the matching tenant's prospect
status and sent date. Once saved, Prospecting records an accepted portal send and
blocks a second send to that company domain.

To also check messages sent directly from Gmail, authorize the Cargo Rush
outreach mailbox using [Gmail's read-only OAuth scope](https://developers.google.com/workspace/gmail/api/auth/scopes).
Store the OAuth client ID, client secret and offline refresh token as
`MARKETING_GMAIL_SENT_CLIENT_ID`, `MARKETING_GMAIL_SENT_CLIENT_SECRET`, and
`MARKETING_GMAIL_SENT_REFRESH_TOKEN` in the server environment and rebuild the
config cache. The app checks Gmail Sent for the saved recipient address and
records a confirmed match. A send from Prospecting rechecks the approved
recipient when Gmail is connected. The check reads recipient headers and dates
from the connected mailbox.

Set `MARKETING_OUTREACH_MAILER` to the name of a configured delivery mailer,
such as `smtp`, after verifying its sender configuration. A reviewer confirms
the recipient and message before sending. The portal sends one email per saved
business, with at most 20 attempts per rolling day. Replies go to the Cargo Rush
inbox. Mark opt-out requests **Do not contact** in Prospecting.

## eMart employee store

Deploy the Laravel API and CargoUI together to install the catalog and add
**Accounting → eMart** for payroll managers. Release a new mobile build with
`expo-camera` for barcode scanning. Employees need an active employee record
linked to their Cargo Rush login. Office staff see **eMart** in the tab bar,
and fleet drivers can open it from **More**.

Add products with their package barcode, price, and opening stock. Payroll
checkout is off by default. Review the arrangement under
[DOLE Department Order 195-18](https://www.dole.gov.ph/wp-content/uploads/2019/01/DO-195-18-Rule-Amending-Section-10-of-Rule-VIII-of-the-Implementing-Rules-and-Regulations-of-the-Labor-Code-on-Wage-Reduction.pdf)
before enabling it. For an approved company, put its company ID in
`EMART_PAYROLL_COMPANY_IDS` in the API's shared environment and rebuild the
Laravel config cache. Separate multiple company IDs with commas.

The employee authorizes each purchase at checkout. Checkout locks inventory and
records one receipt in the existing employee store ledger. The payroll cutoff
takes up to 50% of pay after other deductions, rounds the cap down to the
nearest cent, and carries the unpaid balance forward. Payroll managers can
review the receipt or record a direct repayment in the employee's store tab.

## Day-to-day

**Ship to staging** — merge into `staging`, or push to it.

**Promote to production** — open a PR from `staging` to `main` and merge it.
CI runs on the PR, then again on the push to `main`.

**Redeploy without a code change** — Actions → Deploy → Run workflow, pick the
branch.

**Roll back**:

Every release carries the script, so it is already on the box:

```bash
ssh deploy@<host>
P=/var/www/cargo-rush/production
$P/current/bin/rollback.sh $P              # step back one release
$P/current/bin/rollback.sh $P 41-a1b2c3d   # or to a named one
```

`ls -t $P/releases` shows what you can go back to.

Rollback does **not** reverse migrations. Schema is forward-only: if the
release you are backing out of dropped a column, the older code will not find
it. Fix that with a corrective migration, not a rollback.

**Logs**:

```bash
tail -f /var/www/cargo-rush/staging/shared/storage/logs/laravel-*.log
tail -f /var/log/cargo-rush/staging-queue.log
tail -f /var/log/nginx/cargo-staging-error.log
journalctl -u cargo-queue-staging -f
systemctl list-timers cargo-scheduler-staging
```

## Things that will bite you

**The queue worker runs old code until it is restarted.** `release.sh` calls
`queue:restart`, which asks workers to finish the job in hand and exit; systemd
starts them again against the new symlink. If jobs behave like the previous
release, check `systemctl status cargo-queue-<env>`.

**`opcache.validate_timestamps = 0`.** Deploys swap a symlink so the resolved
path changes and opcache invalidates on its own — but this means editing a file
in place on the server does nothing until FPM is reloaded. Which is the point:
don't edit files on the server.

**The three cross-origin settings fail in ways that don't point at
themselves.** `SANCTUM_STATEFUL_DOMAINS` missing the SPA host gives 401 on
every authenticated request while login appears to succeed.
`SESSION_DOMAIN` too narrow gives 419 on every write, because the SPA cannot
read the XSRF cookie to echo it back. `FRONTEND_URL` wrong gives a browser
CORS error with both hosts perfectly healthy. The deploy's smoke test catches
the third; the first two only show up in a browser. After editing any of them
in `shared/.env`, run `php8.5 artisan config:cache` or the change does
nothing.

**Mail is `log` by default.** Password resets and invoice delivery are written
to `storage/logs` rather than sent until you put real SMTP credentials in
`shared/.env` and change `MAIL_MAILER`. Run `php artisan config:cache` after
editing that file, or the change will not take effect.

**Company accounts are seeded separately.** The release refreshes shared
permissions, navigation and the rate book. For a fresh staging database,
run the initial setup once.

```bash
cd /var/www/cargo-rush/staging/current/CargoApi && php8.5 artisan db:seed --force
```

## Live driver and helper logins

Deploy the password-based CargoApi, CargoUI and CargoApp first. The normal
release runs the migration for temporary password expiry. Leave sign-in
disabled on any older release that accepts a name in place of a password.

The production GitHub Environment variable `CARGO_INTERNAL_DRIVER_SIGN_IN`
sets the API switch on deploy. To run the seeder for a single release, set
`CREW_SEED_COMMIT` to the full SHA being pushed to `main`. The workflow previews
totals, seeds, then checks the remaining totals before activating the release.
It clears the local test password setting. Remove the SHA after verification.
A rerun of the same commit is safe.

For manual setup, preview the active CargoRush crew roster on the live server.
Run Artisan as the deployment account (`deploy` by default). Re-enter
`current` after each release so the shell uses the active copy of the API.

```bash
cd -P /var/www/cargo-rush/production/current/CargoApi
sudo -u deploy php8.5 artisan cargo:preview-crew-logins
```

The preview is read-only and works with sign-in disabled. It lists employee
numbers and roles for proposed changes and skips. Review conflicts against
the employee and fleet records. Only the company with code
`cargorush-trucking-services` is eligible. The source is the live roster.
No local employees or passwords are imported.

Set `CARGO_INTERNAL_DRIVER_SIGN_IN=true` in
`/var/www/cargo-rush/production/shared/.env`. Keep `LOCAL_CREW_INITIAL_PASSWORD`
unset. Run the following from the same directory.

```bash
sudo -u deploy php8.5 artisan config:cache
sudo -u deploy php8.5 artisan db:seed --class=LiveCrewAccountsSeeder --force
sudo -u deploy php8.5 artisan cargo:preview-crew-logins
```

The final preview should show zero accounts to create unless new staff were
added. Check the separate count of accounts awaiting a first password in the
output from `LiveCrewAccountsSeeder`. Existing accounts can still need a password.
Rerunning the account seeder skips existing logins and never issues passwords.

HR opens **People → Employees → Manage access → Issue temporary password**
for each new login. The employee has 24 hours to sign in with a unique
mobile number or their employee number and set a personal password.

### Supervised first sign-in for a crew group

Prefer individual HR passwords. A shared password lets anyone who knows it
and a login identifier claim a pending account. For supervised onboarding,
preview the number of eligible logins and only apply when the crew is ready.

```bash
cd -P /var/www/cargo-rush/production/current/CargoApi
sudo -u deploy php8.5 artisan cargo:seed-crew-passwords
sudo -u deploy php8.5 artisan db:seed --class=CrewDefaultPasswordSeeder --force
```

The first command previews the eligible count. The seeder runs the same
interactive setup as `cargo:seed-crew-passwords --apply`. Use either method once.
Enter a fresh temporary password of at least 12 characters and at most 72 bytes
twice at the hidden prompts. The legacy staff default is blocked. Keep it out of
shell arguments, environment files and deployment logs. Each account receives
a separately hashed password that expires in one hour. No session is issued
until the employee sets a different personal password of at least eight
characters. The command skips personal passwords and all previously issued
passwords, including expired ones. HR can issue individual replacements for
anyone who misses the window. Routine deployments never issue group passwords.
Run the preview again to verify the remaining count. If an employee still
cannot sign in, check their password status in **People → Employees → Manage access**.
