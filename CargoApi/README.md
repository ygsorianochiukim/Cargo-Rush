<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Employee sign-in while SMS is unavailable

Deploy CargoApi, CargoUI and the updated CargoApp together. Run `php artisan migrate`,
set `CARGO_INTERNAL_DRIVER_SIGN_IN=true` and refresh cached configuration if used.
Older mobile builds that send a full name cannot use contact sign-in.

In **People → Employees**, registration creates a login for active employees with
an eligible sign-in identifier and no conflicting account. HR sees a unique
temporary password once. Give it privately to the employee after verifying their
identity. It expires after 24 hours. The employee chooses a personal password
of at least 8 characters before receiving access. No SMS is sent.

- For existing staff without accounts, use **Create login → Enable contact sign-in**.
- For a lost or expired password, use **Manage access → Issue temporary password**.
  This ends existing mobile and database-backed web sessions. Some roles require
  an administrator to issue a password.
- Existing personal passwords are preserved. The old `STAFF_DEFAULT_PASSWORD`
  is blocked on contact sign-in.
- In CargoApp, CargoRush drivers and helpers can use their employee number
  (for example `EMP-0001`) or a unique mobile number. Employees who share a
  mobile number should use their individual employee numbers.

### Create existing driver and helper logins

For production, follow the [live crew login instructions](../deploy/README.md#live-driver-and-helper-logins).
Use `php artisan cargo:preview-crew-logins` to review the live roster before
running `php artisan db:seed --class=LiveCrewAccountsSeeder --force`.
The live account seeder reports how many logins still need a first password.
HR can issue individual passwords, or an operator supervising a group can run
`php artisan db:seed --class=CrewDefaultPasswordSeeder --force` from an interactive
terminal. Enter a fresh temporary password twice at the hidden prompts. The
group password expires in one hour and each person must replace it at sign-in.
This seeder skips personal passwords and all previously issued passwords.

From `CargoApi`, run `php artisan db:seed --class=CrewAccountsSeeder` for
`cargorush-trucking-services`. This is a separate, repeatable operation. It
skips inactive staff, existing logins, records without a usable identifier,
and conflicting account or fleet details. A missing or shared mobile number
is fine when a crew member has a valid employee number. The seeder leaves
archived fleet records untouched.

The seeder prints counts only. By default, each new login stays locked until HR uses
**People → Employees → Manage access → Issue temporary password**.
The 24-hour window starts when HR issues the password.

For local CargoRush testing, set `LOCAL_CREW_INITIAL_PASSWORD` in the ignored
`CargoApi/.env` and rerun the seeder. Only `APP_ENV=local` uses this value.
It applies to new internal crew accounts and existing unissued ones.
The 24-hour window starts immediately. Rerunning does not renew it or
overwrite an issued password. HR resets still generate unique passwords.
Keep this setting empty outside the local test environment.

## Install CargoRush pricing on another installation

Run the normal migrations and company setup first. The target must be an active
company with code `cargorush-trucking-services`. This is also the default for
`QUOTATIONS_COMPANY_CODE`. From `CargoApi`, preview the additions, then install.

```sh
php artisan cargo:seed-pricing --dry-run
php artisan cargo:seed-pricing
```

The preview only reads data. The install runs in a single transaction. It is
also available as `php artisan db:seed --class=CargorushPricingSeeder`. The
normal application seed and release scripts do not install these customer cards.

| Pricing | Initial values and behavior on rerun |
| --- | --- |
| Published rates | Adds the 2026 book, including published trucking routes, if absent. |
| Editable freight | Adds missing routes by service, origin and destination. A fresh install gets 76 air, 268 land and 110 sea rates. Existing prices and listing choices are kept. |
| Truck quotations | Fills only unconfigured sizes. Small Truck gets ₱1,500 for the first 15 kg plus ₱45 per extra kg, and ₱120 for the first 15 km plus ₱120 per extra km. Standard Truck and 10 Wheeler get ₱150/km and ₱300/km. |
| Additional charges | Uses the existing quotation terms with the saved 50% late cancellation rate on a new settings record. Leaves existing settings intact. Unsaved waiting and extra-stop examples stay unset. |
| Company bands | Installs 17 bands with 51 rates, diesel rules, driver and helper pay and allowances only when there is no existing band or bracket table data. |
| CDI CDO | An empty card receives an independent copy of the active company bands. Subsequent edits to either card stay separate. |
| Contis | An empty card receives 36 independent chilled rates. The 10 and 17 CBM tables cover A through N. The 22 CBM table ends at E2. |
| Safeexpress | An empty card receives 117 rates for 39 destinations. New accounts use ₱85/L fixed diesel. Aurora AUV has ₱1,200 driver pay, ₱1,000 helper pay and ₱1,000 allowance. Other routes have no saved crew amounts. |
| Company diesel index | Starts with the recorded ₱80/L on 17 December 2026 only if the index is empty. Review the current diesel price before booking. |

Missing CDI CDO, Contis and Safeexpress accounts are created with blank contacts.
Populated customer cards are skipped as a whole, including renamed rates.
Resolve duplicate or inactive accounts before retrying. No trips, invoices,
payments or quotation history are imported.

## Install only Contis in production

After deploying the updated API, run the following on the server.

```sh
cd /var/www/cargo-rush/production/current/CargoApi
php8.5 artisan db:seed --class=ContisCustomerRateSeeder --force
```

This targets the active company with code `cargorush-trucking-services`.
It creates Contis if missing and adds 36 chilled rates to an empty card.
It preserves existing cards, including partial cards, and leaves company
bands and other customers unchanged. Duplicate or inactive Contis accounts
stop the import. The separate `ContisRateCardSeeder` supplies the formulas
and must be deployed with this seeder.

## Copy the current company rate card to a linked CDI account

This separate command is for a linked card. Skip it for an independent CDI
card created by `cargo:seed-pricing`.

After the pricing migrations, preview the import from the CargoApi directory.

```sh
php artisan cargo:seed-cdi-rates --company=cargorush-trucking-services --customer="Convenience Distribution Inc. (CDI) - CDO" --dry-run
```

Run the same command without `--dry-run` to populate **Rate Card → Customer
rates → Convenience Distribution Inc. (CDI) - CDO**. The import copies the
active company bands and their rate rows. CDI rates retain the distance
range, truck class and size, base amount, distance and weight charges,
minimum, and diesel rule. The customer's **Fuel preference** in that rate
card controls whether new quotes and bookings use the latest recorded diesel
price, a fixed price per litre, or no diesel adjustment. Existing customers
default to the latest recorded price. When a diesel price applies, the rate
card shows the adjusted base and the fuel difference.

Rerunning the import refreshes the rows previously copied from the same
source. Rates entered separately on CDI's card and existing trip prices
are preserved. The company band editor continues to use its own rate card.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
