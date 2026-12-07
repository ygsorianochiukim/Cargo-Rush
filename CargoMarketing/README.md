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

## Reel Studio

Open **Reel Studio** in Marketing. It uses the company AI provider configured in
**Publishing settings** and reuses the saved brand profile when available.
To enable MP4 rendering, run the CargoApi migrations and keep its normal queue
worker running. Install FFmpeg (with H.264 and AAC encoding) on the
API server and queue worker, and enable the PHP GD extension with FreeType.
If the binary is outside the process PATH, set `MARKETING_FFMPEG` to its
absolute path in the API environment.
The API and worker need access to the same private Laravel local storage.
For recordings, configure PHP and the reverse proxy to accept a multipart
request of at least 26 MB and individual files of 5 MB.

Choose an idea, approve the edited script, and render a preview. For narrated
video, record each caption and upload one audio file per scene. You can also
render a silent captioned video. Approve the preview to download the MP4, then
publish it manually. Recording publication opens the review after seven days.
Enter the available metrics and a lesson for the next round of ideas.
