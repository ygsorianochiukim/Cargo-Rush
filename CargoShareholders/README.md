# Cargo Rush Shareholders

CargoShareholders is a standalone Angular application with its own production,
staging, and development builds. It uses CargoApi for sign-in and currently opens
the shareholder dashboard. It shows posted revenue, expenses, gross profit, net
income, and financial position alongside billing and payment totals.

**Financial Activity** lists open receivable and payable records, posted expense
entries, and payments. Expenses and payments can be filtered by date.

Shareholders can open **Cash Flow** from the sidebar and switch between
**Shareholder View**, **Monthly Cash**, and **4-Week Outlook**. Company managers
publish the latest company cash report from this menu.

Give a shareholder role the **View shareholder dashboard** permission in Access
Control for read-only access. Company managers can open the dashboard and maintain
the share register. The register shows current holdings and ownership percentages
based on shares entered for the company.

Run `npm ci` and `npm start` from this directory to start the local app on
`http://localhost:4202`. CargoApi allows this origin by default in its local
environment. For a custom portal origin, set `SHAREHOLDER_URL` to the full URL
and include its host and port in `SANCTUM_STATEFUL_DOMAINS`.

Use `npm test -- --no-watch` and `npm run build` to verify the app. The shared
GitHub deploy workflow packages both staging and production builds. See
[deployment setup](../deploy/README.md#enable-the-shareholder-subdomain) for the
reverse proxy configuration for `https://elink-shareholders.cargorush-logistics.com`.
