# Cargo Rush Truck Owners

CargoOwners is the Expo Go app for truck owners. It shows linked trucks, billing cutoffs for the current and two previous months, and statement PDFs you can save or share on your phone.

Run `npm ci` and `npm start` from this directory. Metro starts on port 8084. Scan the QR code with an Expo Go client that supports SDK 57. `npm run android` also opens the app in an Android emulator. A physical iPhone requires the same Expo account in Expo CLI and Expo Go. [Expo Go setup](https://docs.expo.dev/get-started/start-developing/)

For a local CargoApi, run `php artisan serve --host=0.0.0.0 --port=8000` from `CargoApi`. A physical phone connects to the API through the Metro host on the same network. The Android emulator uses `10.0.2.2:8000`. To use another API, set `EXPO_PUBLIC_API_URL` to its origin in `.env.local` inside `CargoOwners` and restart Expo.

Sign in with a Cargo Rush trucker account linked to an active truck owner record. To create a login for an existing owner, run `php artisan cargo:user --company=<company-code> --role=trucker --owner=<trucker-id>` from `CargoApi`. The command prompts for the account details and password.
