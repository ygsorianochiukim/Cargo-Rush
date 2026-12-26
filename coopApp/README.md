# Cargo Rush Coop

Standalone Expo mobile app for the employee eMart. Use a Cargo Rush account
with Coop access and a linked active employee record. Grant access in Developer
Settings under Portal access → General access → Coop (eMart), or assign the
Access Coop eMart permission to the employee’s role. Catalog, purchases and balances use CargoApi.

Run `npm ci` in this folder, then `npm start` (Metro port 8085) or
`npm run android`. Run `npm run typecheck` to check TypeScript.

Development uses port 8000 on the host machine by default. To override it,
set `EXPO_PUBLIC_API_URL` in an untracked `.env.local` and restart Expo.

Android and iOS use `ph.cargorush.coop`. Before the first cloud build,
link a separate Coop project with `eas init` from this folder using the
global EAS CLI. Use `npm run build:android:preview` for the staging APK
or `npm run build:android` for the production app bundle.
