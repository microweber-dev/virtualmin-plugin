# Migration Plan: PhyrePanel → Virtualmin for Microweber

## Project Overview

This project migrates the **Microweber hosting management system** from **PhyrePanel** (a custom Laravel-based hosting panel) to **Virtualmin** (the industry-standard Webmin-based hosting panel). The result is a **two-component architecture**:

1. **Virtualmin Plugin** (`virtualmin-microweber`) — A native Perl Webmin module that hooks into Virtualmin's domain lifecycle via `virtual_feature.pl`
2. **Laravel Dashboard** — A standalone Laravel 13 application (this repo) that provides a rich Filament-based admin UI and communicates with Virtualmin via its Remote API

---

## Why Migrate?

| Concern | PhyrePanel (Old) | Virtualmin (New) |
|---------|------------------|------------------|
| **Stability** | Young, less battle-tested | 20+ years of production use |
| **Apache/Nginx config** | Custom PHP code managing vhosts | Virtualmin handles all web server config automatically |
| **User/system account mgmt** | Custom `CreateLinuxWebUser` actions | Virtualmin creates system users, home dirs, quotas |
| **SSL certificates** | Custom ACME implementation | Built-in Let's Encrypt integration |
| **DNS management** | Manual or missing | Full BIND DNS management |
| **Email** | Separate module | Integrated Postfix/Dovecot management |
| **Database management** | Custom MySQL/DB models | Virtualmin manages MySQL/PostgreSQL per-domain |
| **Backups** | Custom backup system | Virtualmin scheduled backups with rotation |
| **Multi-server** | Custom PhyreServer model | Virtualmin Cloudmin for multi-server |
| **PHP version mgmt** | Manual PHP-FPM config | Built-in multi-PHP version management |
| **Community & Support** | Small community | Large community, commercial support available |

---

## Architecture Overview

```
┌─────────────────────────────────────────────────────────────────┐
│                        VIRTUALMIN SERVER                         │
│                                                                  │
│  ┌──────────────────────┐     ┌──────────────────────────────┐  │
│  │   Virtualmin Panel    │     │   virtualmin-microweber      │  │
│  │   (Webmin Core)       │────▶│   (Perl Plugin)              │  │
│  │                       │     │                              │  │
│  │  • Domain lifecycle   │     │  • virtual_feature.pl        │  │
│  │  • Users & quotas     │     │  • Auto-install MW on        │  │
│  │  • Apache/Nginx       │     │    domain creation           │  │
│  │  • SSL / Let's Encrypt│     │  • Cleanup on deletion       │  │
│  │  • DNS / Email        │     │  • Feature toggle per domain │  │
│  │  • Databases          │     │  • Links to Laravel dashboard│  │
│  │  • Backups            │     │                              │  │
│  └──────────┬───────────┘     └──────────────────────────────┘  │
│             │                                                    │
│             │ Remote API (port 10000)                            │
│             │                                                    │
│  ┌──────────▼───────────────────────────────────────────────┐   │
│  │              Laravel Dashboard                            │   │
│  │              (This Repository)                            │   │
│  │                                                           │   │
│  │  ┌─────────────┐  ┌──────────────┐  ┌────────────────┐  │   │
│  │  │ Filament UI  │  │ Virtualmin   │  │ MW Shared      │  │   │
│  │  │              │  │ API Service  │  │ Server Scripts │  │   │
│  │  │ • Installs   │  │              │  │                │  │   │
│  │  │ • Settings   │  │ • list-domains│ │ • Scanner      │  │   │
│  │  │ • Whitelabel │  │ • create-domain│ │ • Installer   │  │   │
│  │  │ • Utilities  │  │ • modify-domain│ │ • Downloader  │  │   │
│  │  │ • Version    │  │ • delete-domain│ │ • Whitelabel  │  │   │
│  │  │ • Env Vars   │  │ • etc.       │  │                │  │   │
│  │  └─────────────┘  └──────────────┘  └────────────────┘  │   │
│  └───────────────────────────────────────────────────────────┘   │
└─────────────────────────────────────────────────────────────────┘
```

---

## Plan Documents

| # | Document | Description |
|---|----------|-------------|
| 01 | [01-phyre-audit.md](./01-phyre-audit.md) | Complete audit of the PhyrePanel Microweber module — every file, model, job, listener, and Filament page |
| 02 | [02-virtualmin-plugin.md](./02-virtualmin-plugin.md) | Design & implementation plan for the native Perl Virtualmin plugin (`virtualmin-microweber`) |
| 03 | [03-laravel-dashboard.md](./03-laravel-dashboard.md) | Plan for the Laravel dashboard — Virtualmin API integration, replacing PhyrePanel models/services |
| 04 | [04-domain-lifecycle.md](./04-domain-lifecycle.md) | How domain create/delete/modify events flow through both components |
| 05 | [05-microweber-installer.md](./05-microweber-installer.md) | Microweber installation logic — symlink vs standalone, database provisioning, PHP version handling |
| 06 | [06-filament-ui.md](./06-filament-ui.md) | Filament admin panel pages — what to keep, adapt, and rebuild |
| 07 | [07-shell-and-permissions.md](./07-shell-and-permissions.md) | Shell execution adapter, file permissions, chown/chmod strategy under Virtualmin |
| 08 | [08-database-migrations.md](./08-database-migrations.md) | Database schema changes — new tables, modified columns, migration strategy |
| 09 | [09-deployment.md](./09-deployment.md) | Deployment guide — installing both the Perl plugin and Laravel dashboard on a Virtualmin server |
| 10 | [10-testing.md](./10-testing.md) | Test plan — unit tests, integration tests, manual verification steps |

---

## Key Decisions

1. **Virtualmin handles all server infrastructure** — domains, users, Apache config, SSL, DNS, email, databases
2. **Laravel dashboard is the Microweber-specific management layer** — installations, whitelabel, version management, utilities
3. **The Perl plugin is thin** — it hooks into domain lifecycle events and delegates to shell scripts / the Laravel app
4. **Communication**: Laravel ↔ Virtualmin via the Remote API (`remote.cgi` on port 10000)
5. **PhyrePanel-specific code is removed** — `ShellApi`, `ApacheBuild`, `CreateLinuxWebUser`, custom vhost builders, etc.
