# Cargo Rush Marketing

CargoMarketing is a standalone Angular application organized like CargoUI.
It uses the existing CargoApi and Cargo Rush sign-in. Run these commands
from the repository root:

```sh
cd CargoMarketing
npm ci
npm start
```

Open `http://localhost:4201` with CargoApi running at `http://localhost:8000`.
For an existing local API environment, set `MARKETING_URL=http://localhost:4201`
in `CargoApi/.env` and append `localhost:4201` to `SANCTUM_STATEFUL_DOMAINS`.
Use `localhost` in the browser so CargoUI, Marketing, and CargoApi share the
same cookie host. Sign in with a Cargo Rush account that has `company.manage`.

`npm run build` writes the production build to
`CargoMarketing/dist/CargoMarketing/browser`. The deploy workflow publishes that build
to its own vhost. See [Deployment](../deploy/README.md#enable-the-marketing-subdomain).
