# Cargo Rush Quotations

Standalone Angular portal for estimates based on the four Road2Go 2026
published rate sheets. It includes air, sea LCL and RoRo, land, and dedicated
trucking rate cards, a charge breakdown, and a print layout for PDF export.
Saved estimates stay in the current browser. **Download PDF** exports a branded
quotation estimate from the calculator or Saved quotations. The download uses
the portal's CargoApi origin and includes the route, itemized charges and rate
sources when available.

**New quotation → Trucking → Route quote** starts from the saved Cargorush
Trucking Services map pin. Add drop-offs to price the one-way road route in
order. Truck rates can use road distance, cargo weight, or both. When both apply, the
quote includes each starting price and any excess weight and distance charges. The
portal reads the rates from **CargoUI → Settings →
Billing & pricing → Trucking**. Published trucking lanes are
available under **Published route**.

Pricing managers can open **Rate settings** beside the truck selector, or
choose **Settings → Trucking** in the sidebar. The editor uses the existing
Cargo Rush session and saves to the same rates as CargoUI.

To fill blank CargoRush route rates with the Zone B starting values, run
`php artisan db:seed --class=CargorushRouteQuotationRateSeeder` from
`CargoApi`. The seeder uses the Zone B base trip charges divided by its
80 km upper limit and preserves any rates already saved in Settings.

Quotations can include cargo, pickup and delivery addresses, contact details,
validity, and a resolution statement. The breakdown and printout show the
calculation and source for each charge. CargoUI pricing managers can record a
company resolution and find it again under **Quotations → Resolutions**.
Official numbers use the Manila issue date with a daily sequence, for example
`12172026- Series 0.00001`. The standalone portal prints resolution drafts.

CargoUI uses the same rate data for customer-free quotes. The release runs
`Road2GoRateBookSeeder`, which can also be run locally after migrations with
`php artisan db:seed --class=Road2GoRateBookSeeder` from `CargoApi`.
Pricing managers can choose the starting method in **Settings → Billing &
pricing → Default quotation pricing**. This preference applies to the
Quotations screen. Distance-based trip pricing and customer rate cards
continue to use their own data.

Run `npm ci` then `npm start` from this directory. Open
`http://localhost:4204`. Run `npm test -- --no-watch` and `npm run build`
to verify the app.

The estimate distinguishes published charges, approved extras supplied by
the user, and pending fuel or accessorial charges. The rate sheets describe
minimums and excess rates. The calculator treats the weight minimum as
covering the first 5 kg, applies the 1-ton air tier at 1,000 kg and prorates
larger sea volumes at the 1 m³ rate. The printout identifies these assumptions
and the source page. Confirm current fuel and any route-specific or variable
fees before issuing a final quotation.

See the [subdomain deployment instructions](../deploy/README.md#enable-the-quotations-subdomain)
for DNS, reverse proxy and GitHub Environment configuration.
