# Cargo Rush Truck Owners

CargoOwners is the mobile app for truck owners. It shows today's trips, upcoming departures, completed trips by cutoff, billing statements, and the last GPS report for active trips. Trip times are shown in Manila time. Posted trips use their billing date to determine their cutoff. Owners can change their password and manage trip reminders in Settings.

Run `npm ci` and `npm start` from this directory. Metro starts on port 8084. Scan the QR code with an Expo Go client that supports SDK 57. A physical iPhone requires the same Expo account in Expo CLI and Expo Go. [Expo Go setup](https://docs.expo.dev/get-started/start-developing/)

For the Android emulator, run `npm run android`. It opens the app using the running Owners Metro server or starts a server when needed. If another app is using port 8084, the command chooses a free port and prints it. To rebuild Metro's cache after dependencies change, stop the running server before running `npm run android -- --clear`. You can also reopen a running server by entering `exp://10.0.2.2:8084` in Expo Go. Use the port printed by the command if it differs.

## Production API

Release builds always use `https://api.cargorush-logistics.com/api/v1`. From `CargoOwners`, sign in with `eas login` and run `npm run build:android` to build a Google Play App Bundle. The script uploads the current Owners working tree and excludes sibling projects, including Laravel's storage symlink. Use the existing Expo project and its Android upload key for updates.

For direct downloads, run `npm run build:apk` from `CargoOwners`. After verifying the signed APK, update `androidUrl` and `version` in `CargoUI/public/install.json`. Use a public HTTPS link ending in `.apk`. The download button, copy action and QR code on `/install` all use this link. Set `androidUrl` to `null` to pause downloads.

For Expo Go, set `EXPO_PUBLIC_API_URL=https://api.cargorush-logistics.com` in `CargoOwners/.env.local` and restart Expo to use the live API. The app adds `/api/v1` automatically. This override applies only to development.

For local testing, remove the override, restart Expo and run `php artisan serve --host=0.0.0.0 --port=8000` from `CargoApi`. A physical phone connects through the Metro host on the same network. The Android emulator uses `10.0.2.2:8000`.

In the back office, open **Vehicles → Owners → Add owner** or **Truckers → Add owner**. Saving creates an Owners app username using the first initial and surname without spaces. For example, Ana Reyes gets `areyes`, and the next owner with that username gets `areyes2`. The back office shows the username and temporary password `Cargorush@2026` when the account is created. Owners choose a new password during first sign-in before they can open the app.

## Existing owner accounts

For local development, run this from `CargoApi` after migrating the database. For production, use the separate live seeder below.

```sh
php artisan db:seed --class=OwnerAccountsSeeder
```

Active owners who need an account receive a generated username and the temporary password `Cargorush@2026`. They choose a new password on first sign-in. Active owners with a linked trucker account receive a username if needed and can sign in with their current password and either their username or email. The back office lists usernames under **Vehicles → Owners**. You can rerun the seeder after importing more owners.

### Live owner accounts

After deploying and migrating the production API, run this manually as the deployment user. It covers active owners across **all active companies**. Deployments do not run it automatically.

```sh
cd /var/www/cargo-rush/production/current/CargoApi &&
OWNER_CREDENTIALS_FILE="$HOME/owner-logins-$(date +%Y%m%d-%H%M%S).jsonl" \
  php8.5 artisan db:seed --class=LiveOwnerAccountsSeeder --force
```

The seeder creates a new private file in your home directory and refuses to overwrite an existing file. Each line contains the company code, owner ID, name, username and a unique temporary password for one newly created login. Linked trucker accounts keep their passwords and receive missing usernames only. A rerun with no new accounts produces an empty file.

Keep the file private. Verify each recipient and deliver only their own credentials through a secure channel. Owners must change their passwords at first sign-in. Delete the file after handoff. If a run fails, retain the partial file and rerun with a fresh filename. Check the usernames under **Vehicles → Owners** before distributing credentials from a partial run.

## Phone reminders

Link the owner app to its Expo project (`extra.eas.projectId`) and configure Android FCM and iOS APNs credentials for the native build. Install that build on a phone and choose **Settings → Enable phone reminders**. Use Expo Go to preview the owner screens. Server-sent push reminders require a native build. [Expo push setup](https://docs.expo.dev/push-notifications/push-notifications-setup/)

Run `php artisan migrate` in `CargoApi` and keep Laravel's scheduler running. The `cargo:owner-trip-reminders` task checks every minute and sends one reminder per device for each scheduled departure in the next hour. A rescheduled departure can send a new reminder. Set `OWNER_EXPO_ACCESS_TOKEN` on the API if your Expo project has enhanced push security enabled.

The GPS screen reads existing Cargo Rush trip reports. A connection to an external tracker provider can be added when its API is available.
