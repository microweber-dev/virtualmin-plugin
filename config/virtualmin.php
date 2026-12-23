<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Dashboard (this Laravel app)
    |--------------------------------------------------------------------------
    |
    | Nginx serves this app on a dedicated HTTPS port so it never collides
    | with Apache on 80/443. The port and base URL here must match the
    | values baked into the Nginx site config (deploy/nginx/) and the
    | Virtualmin plugin's webhook target (plugin/config::dashboard_url).
    |
    */

    'dashboard_port' => (int) env('MW_DASHBOARD_PORT', 8443),
    'dashboard_url' => env('MW_DASHBOARD_URL', 'https://localhost:8443'),

    /*
    |--------------------------------------------------------------------------
    | Virtualmin CLI
    |--------------------------------------------------------------------------
    |
    | The dashboard runs as root and drives Virtualmin via the `virtualmin`
    | CLI (not the Remote API). Override `cli_path` if the binary isn't in
    | PATH, and bump `cli_timeout` for bulk operations like backups.
    |
    */

    'cli_path' => env('VIRTUALMIN_CLI_PATH', 'virtualmin'),

    /*
    | How to acquire root for `virtualmin` CLI calls. The dashboard's
    | production php-fpm pool runs as root, so no escalation is needed
    | there ('auto' detects uid 0 and runs the binary directly). When
    | the dashboard (or an operator running artisan / tests) is NOT
    | root, 'auto' transparently prefixes `sudo -n` so the privileged
    | call still works without forcing the whole app to run as root.
    |
    |   auto    (default) — sudo only when the current process isn't root
    |   always            — always prefix sudo (e.g. a sandboxed service user)
    |   never             — never prefix sudo (force direct exec; used by tests)
    |
    | `-n` keeps sudo non-interactive: a missing NOPASSWD rule fails fast
    | instead of hanging on a password prompt. Configure the service user
    | with `NOPASSWD: /usr/sbin/virtualmin` in sudoers for 'auto'/'always'.
    */
    'use_sudo' => env('VIRTUALMIN_USE_SUDO', 'auto'),
    'sudo_path' => env('VIRTUALMIN_SUDO_PATH', 'sudo'),

    // 300s default — `modify-domain` (web reconfig + Apache reload),
    // `disable-domain`, and `enable-domain` routinely take 30-120s on
    // a busy host with multiple plugins. The old 120s default would
    // 502 the API mid-call. Bump VIRTUALMIN_CLI_TIMEOUT to 600+ for
    // backup/restore.
    'cli_timeout' => (int) env('VIRTUALMIN_CLI_TIMEOUT', 300),

    /*
    |--------------------------------------------------------------------------
    | Default PHP execution mode for API-created domains
    |--------------------------------------------------------------------------
    |
    | `virtualmin create-domain` provisions each new domain in whatever PHP
    | execution mode the Virtualmin server template dictates — on a stock
    | install that is FPM, which spins up a per-domain php-fpm pool and
    | triggers a system-wide `systemctl restart php8.4-fpm` to register it.
    | That restart is exactly what 502s in-flight requests (hence creates
    | run from the queue, see CreateVirtualminDomainJob).
    |
    | For hosted Microweber sites we want the durable mode to be a
    | CGI-family mode (fcgid, else plain cgi) — no long-lived fpm pool, no
    | restart-on-every-create at steady state. The webmin plugin's
    | `feature_setup` already flips the mode (plugin/config `php_mode`),
    | but that only fires when the Microweber webmin FEATURE is enabled on
    | the domain. Domains created straight through this dashboard's API do
    | not always go through that path, so we flip the mode here too.
    |
    | Value is a space-separated, ordered preference list (mirrors the Perl
    | plugin's `php_mode`): we try `modify-web --mode <m>` for each in turn
    | and stop at the first that sticks, so a host without fcgid falls back
    | to cgi. The flip is best-effort — it never fails a create. Set to an
    | empty string (or just `fpm`) to leave create-domain's mode untouched.
    |
    */
    'php_default_mode' => env('VIRTUALMIN_PHP_DEFAULT_MODE', 'fcgid cgi'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem paths
    |--------------------------------------------------------------------------
    |
    | `app_path` is where this dashboard lives on disk; `shared_mw_path`
    | holds the shared Microweber source tree that per-domain installs
    | symlink or copy from. Both must match what the Perl plugin sees.
    |
    */

    'app_path' => env('MW_APP_PATH', '/usr/share/microweber/virtualmin-plugin'),
    'shared_mw_path' => env('MW_SHARED_APP', '/usr/share/microweber/latest'),

    /*
    | Installed Microweber modules. The filament-5 shared tree keeps
    | them in Modules/ next to Templates/. This checkout has no
    | config('microweber.sharedPaths.modules'). Leave MW_MODULES_PATH
    | empty to use {shared_mw_path}/Modules.
    */
    'modules_path' => env('MW_MODULES_PATH', ''),
    'api_override_dir' => env('MW_VIRTUALMIN_OVERRIDE_DIR', '/tmp/mw-virtualmin-overrides'),

    /*
    |--------------------------------------------------------------------------
    | Webhook (from the Virtualmin plugin → this dashboard)
    |--------------------------------------------------------------------------
    |
    | virtual_feature.pl POSTs a signed JSON payload here after every
    | domain event (installed / deleted / disabled / enabled / modified).
    |
    | `webhook_key` is the HMAC shared secret. `webhook_allowed_ips` is a
    | comma-separated allowlist — in the default single-server topology
    | webhooks always come from localhost.
    |
    */

    'webhook_path' => env('VIRTUALMIN_WEBHOOK_PATH', '/api/virtualmin/webhook'),
    'webhook_key' => env('VIRTUALMIN_WEBHOOK_KEY', ''),
    'webhook_allowed_ips' => array_values(array_filter(array_map(
        'trim',
        explode(',', env('VIRTUALMIN_WEBHOOK_ALLOWED_IPS', '127.0.0.1,::1'))
    ))),
    'webhook_max_skew' => (int) env('VIRTUALMIN_WEBHOOK_MAX_SKEW', 300),

    /*
    |--------------------------------------------------------------------------
    | Microweber installation defaults
    |--------------------------------------------------------------------------
    |
    | Defaults used by MicroweberInstallationService when the plugin's
    | webhook doesn't override them. Mirror the values in plugin/config.
    |
    */

    'default_install_type' => env('MW_DEFAULT_INSTALL_TYPE', 'symlink'),
    'default_db_driver' => env('MW_DEFAULT_DB_DRIVER', 'sqlite'),
    'default_language' => env('MW_DEFAULT_LANGUAGE', 'en'),

    /*
    |--------------------------------------------------------------------------
    | Microweber source — git branch channel
    |--------------------------------------------------------------------------
    |
    | Besides the stable/dev composer channels, the shared tree can be
    | populated directly from a git branch (e.g. `filament-5`) via
    | `php artisan microweber:download --branch=filament-5`. `mw_git_repo`
    | is the remote cloned from; `mw_release_branch` (normally empty) lets
    | an operator pin a default branch cluster-wide without passing --branch
    | every time. Empty branch = use the stable/dev channel.
    |
    */

    'mw_git_repo' => env('MW_GIT_REPO', 'https://github.com/microweber/microweber.git'),
    'mw_release_branch' => env('MW_RELEASE_BRANCH', ''),

    /*
    |--------------------------------------------------------------------------
    | Per-template repos (github.com/<templates_org>/<Name>-v3)
    |--------------------------------------------------------------------------
    |
    | Templates ship as self-contained repos (code + bundled default-content
    | media) and install into the shared tree's Templates/ via
    | `microweber:install-template` / the dashboard "Update templates" action.
    | `templates` is the default install/update set; empty it to auto-discover
    | every <org>/*-v3 repo via the GitHub API instead.
    |
    */

    'templates_org' => env('MW_TEMPLATES_ORG', 'microweber-templates'),
    'templates_channel' => env('MW_TEMPLATES_CHANNEL', 'v3'),

    /*
    |--------------------------------------------------------------------------
    | Microweber package server (marketplace)
    |--------------------------------------------------------------------------
    |
    | When `package_server` is set, `microweber:install-template` installs from
    | the package server's `packages.json` (downloads the template's `dist`
    | zip) instead of git-cloning the per-template repo directly. This is the
    | marketplace-driven path: the server (laravel-package-server) decides
    | which templates/versions are available per host and where to fetch them.
    |
    | `package_server` is the base URL — it defaults to the live Microweber
    | package manager, https://package-manager.microweberapi.com, whose
    | host-matched root `/packages.json` lists the available templates.
    | `package_server_team` optionally targets a team's slug route
    | (`/packages/<slug>/packages.json`) instead of the root; leave it empty to
    | use the root. Set MW_PACKAGE_SERVER='' to fall back to the git-clone path.
    |
    */

    'package_server' => env('MW_PACKAGE_SERVER', 'https://package-manager.microweberapi.com'),
    'package_server_team' => env('MW_PACKAGE_SERVER_TEAM', ''),

    'templates' => array_values(array_filter(array_map('trim', explode(',', env('MW_TEMPLATES',
        'Art,Barbershop,Beauty,Big,Burger,CarServices,Coffeeshop,Conference,Events,Fitpower,'
        .'Freelancer,HomeRestoration,Hospital,MobileApp,Nomad,NotaryServices,Office,OnlineLearning,'
        .'Photographer,Portfolio,ProteinStore,Resume,Simple,Tattoo,WebDesigner,Yoga,Yummy'
    ))))),

    // After a --branch clone, run `npm install && npm run build` so the
    // .gitignore'd public/ asset tree (templates/img, js, css, vendor) is
    // generated — otherwise content references like /templates/bootstrap/
    // img/hero.jpg 404 and pages render unstyled. Set false if you ship a
    // prebuilt public/ or build out-of-band.
    'mw_branch_build' => (bool) env('MW_BRANCH_BUILD', true),

    /*
    |--------------------------------------------------------------------------
    | Extra drop-in modules (github.com/<org>/<Repo>)
    |--------------------------------------------------------------------------
    |
    | Add-on modules that are NOT part of the Microweber core tree but are
    | pulled into the shared tree's ExtraModules/ folder on every
    | `microweber:download`. ExtraModules/ is a gitignored drop-in scan root
    | (config/microweber.php `extra_modules_paths`), so these survive the
    | branch-mode git hard-reset, and shared-server-scripts symlinks
    | ExtraModules/* into every install — so each site sees them. They are
    | made AVAILABLE (listed in the admin, enable-able per site), never
    | auto-enabled.
    |
    | Each entry: 'repo' (git URL), 'dir' (folder under ExtraModules/, must
    | match the module's Studly name / target-dir), 'branch' (default main).
    | Empty the list to pull no extras.
    |
    */
    'extra_modules' => [
        [
            'repo' => env('MW_EXTRA_MODULE_SAASCONNECTOR_REPO', 'https://github.com/microweber-modules/SaasConnector.git'),
            'dir' => 'SaasConnector',
            'branch' => env('MW_EXTRA_MODULE_SAASCONNECTOR_BRANCH', 'main'),
        ],
        [
            'repo' => env('MW_EXTRA_MODULE_LOGINWITHTOKEN_REPO', 'https://github.com/microweber-modules/LoginWithToken.git'),
            'dir' => 'LoginWithToken',
            'branch' => env('MW_EXTRA_MODULE_LOGINWITHTOKEN_BRANCH', 'main'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Wildcard SSL for the SaaS base domain
    |--------------------------------------------------------------------------
    |
    | Every hosted site is a subdomain of `base_domain` (e.g.
    | foo.sites.microweber.page) and DNS is a wildcard A record, so ANY
    | subdomain — provisioned or not, and a brand-new site in the window
    | before its own cert issues — resolves to this host. Without a cert
    | that matches, Apache's default vhost serves a name-mismatched cert
    | and the browser shows "Your connection is not private".
    |
    | A single wildcard cert `*.base_domain` (+ the apex) installed on the
    | default vhost covers every subdomain at once and sidesteps Let's
    | Encrypt's per-registered-domain rate limit (50 certs/week) that
    | per-site issuance would hit at SaaS scale.
    |
    | Wildcards REQUIRE the DNS-01 challenge. DNS for microweber.page is on
    | Cloudflare, so `WildcardSslService` drives certbot's dns-cloudflare
    | plugin with an API token (scoped to Zone:DNS:Edit + Zone:Zone:Read).
    | The token lives in a root-owned 0600 credentials file referenced by
    | `cloudflare_credentials` — NEVER in this config or the DB.
    |
    | Set up / renew from the dashboard (Microweber → Settings → "Wildcard
    | SSL") or the CLI: `php artisan microweber:setup-wildcard-ssl`.
    |
    | When `prefer_for_new_sites` is on, a freshly created site vhost gets
    | the existing wildcard installed onto it instead of triggering its own
    | per-host Let's Encrypt issuance — "prefer the wildcard if we have one,
    | otherwise fall back to per-host".
    |
    */
    'wildcard_ssl' => [
        'enabled' => (bool) env('MW_WILDCARD_SSL_ENABLED', true),

        // Base domain all sites live under. Empty = derive from the
        // Virtualmin default (catch-all) vhost's ServerName at runtime.
        'base_domain' => env('MW_WILDCARD_SSL_BASE_DOMAIN', 'sites.microweber.page'),

        // Virtualmin domain to install the wildcard onto (the catch-all
        // default vhost). Empty = same as base_domain.
        'install_domain' => env('MW_WILDCARD_SSL_INSTALL_DOMAIN', ''),

        // DNS provider for the ACME DNS-01 challenge. Only 'cloudflare'
        // is wired today.
        'dns_provider' => env('MW_WILDCARD_SSL_DNS_PROVIDER', 'cloudflare'),

        // Path to the certbot dns-cloudflare credentials INI
        // (dns_cloudflare_api_token = ...). Root-owned, chmod 600.
        'cloudflare_credentials' => env('MW_WILDCARD_SSL_CF_CREDENTIALS', '/root/.secrets/cloudflare.ini'),

        // Seconds certbot waits for the TXT record to propagate before
        // asking Let's Encrypt to validate.
        'propagation_seconds' => (int) env('MW_WILDCARD_SSL_PROPAGATION', 30),

        // ECDSA keeps the cert small/fast; set 'rsa' if a legacy client
        // on this base domain needs it.
        'key_type' => env('MW_WILDCARD_SSL_KEY_TYPE', 'ecdsa'),

        // Contact email for the ACME account (''‌ = register without one).
        'email' => env('MW_WILDCARD_SSL_EMAIL', ''),

        // Prefer an existing wildcard over per-host issuance for new sites.
        'prefer_for_new_sites' => (bool) env('MW_WILDCARD_SSL_PREFER_NEW', true),

        // certbot binary + the deploy-hook script the service writes (runs
        // after each renewal to reinstall the cert into Virtualmin + reload
        // Apache, since Virtualmin keeps its own copy of the cert files).
        'certbot_path' => env('MW_WILDCARD_SSL_CERTBOT', 'certbot'),
        'deploy_hook_path' => env('MW_WILDCARD_SSL_DEPLOY_HOOK', '/usr/local/sbin/mw-wildcard-cert-deploy.sh'),
    ],

];
