# Cargo Rush Shareholders

CargoShareholders is a standalone Angular application with its own production,
staging, and development builds. It uses CargoApi for sign-in and currently opens
the shareholder overview for Cargo Rush accounts with company management access.

Run `npm ci` and `npm start` from this directory to start the local app on
`http://localhost:4202`. In CargoApi, set `SHAREHOLDER_URL=http://localhost:4202`
and include `localhost:4202` in `SANCTUM_STATEFUL_DOMAINS`.

Use `npm test -- --no-watch` and `npm run build` to verify the app. The shared
GitHub deploy workflow packages both staging and production builds. See
[deployment setup](../deploy/README.md#enable-the-shareholder-subdomain) for the
reverse proxy configuration for `https://elink-shareholders.cargorush-logistics.com`.
