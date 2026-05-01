# Project Summary

## Architecture
- Laravel 13 app with a single Filament 5 `admin` panel mounted at `/admin`; it manages Virtualmin and Microweber from the same codebase.
- Virtualmin remains the source of truth for domains; the dashboard mirrors state locally and drives writes through `App\Services\VirtualminCliService`.
- The Webmin/Virtualmin plugin lives under `plugin/` and calls back into Laravel via the signed `/api/virtualmin/webhook` endpoint.

## Naming & Conventions
- Operator-facing HTTP APIs live under `routes/api.php` and return the shared `{status,message,data?}` envelope from `App\Http\Controllers\Api\ApiController`.
- Domains-page mutations should stay aligned across Filament and API surfaces; when create defaults change, update both paths and their regression tests together.
- Browser auth is the stock Filament `web` session; short-lived external login links now use the `dashboard_login_tokens` table rather than reviving old PhyrePanel models.

## Key Files
- `app/Services/VirtualminCliService.php` — command builder and parser for every Virtualmin CLI interaction.
- `app/Filament/Clusters/Microweber/Pages/Domains.php` — operator UI for create/change/DKIM/delete flows.
- `plugin/virtual_feature.pl` and `plugin/virtualmin-microweber-lib.pl` — Virtualmin feature hooks, links, plan-setting resolution, and webhook emitter.
- `routes/api.php` / `routes/web.php` — public surfaces, including API-key endpoints and token-login routes.

## Build & Run
- Build frontend assets with `npm run build`.
- Verify PHP formatting with `vendor/bin/pint --test`.
- Run the PHP suite with `composer test` or targeted `php artisan test ...` slices while iterating.

## Gotchas & Known Issues
- Live host route/code changes may need `php artisan optimize:clear` and a `php8.4-fpm` reload before browser verification reflects the current checkout.
- `virtualmin create-domain` must include `--dir` on this host; omitting it fails with “A domain cannot have an administration user without a home directory”.
- Whole-suite `composer test` has hit a pre-existing `MigrationTest` MySQL-vs-`sqlite_master` assumption in this checkout; targeted slices are more reliable while that remains unfixed.

## Decisions
- Create/delete domain flows run on the queue because Virtualmin restarts PHP-FPM mid-operation and can kill the initiating HTTP request.
- Page-created domains should use the same Microweber-ready defaults as the API (`mail`, `mysql`, `dns`, `web`, `unix`, `dir`, `default-features`, `virtualmin-microweber`).
- External one-click dashboard access mirrors the old PhyrePanel token-login idea but targets current `User` accounts with one-time, 1-minute tokens.

## Dependencies (non-obvious)
- `microweber-packages/shared-server-scripts` provides the installer, downloader, whitelabel, and WHMCS/SaaS connector logic used by jobs and plugin hooks.
