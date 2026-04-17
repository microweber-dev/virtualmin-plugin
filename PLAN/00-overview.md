# Migration Plan: PhyrePanel → Virtualmin for Microweber

## Project Overview

This project migrates the **Microweber hosting management system** from **PhyrePanel** (a custom Laravel-based hosting panel) to **Virtualmin** (the industry-standard Webmin-based hosting panel). The result is a **two-component architecture**:

1. **Virtualmin Plugin** (`virtualmin-microweber`) — A native Perl Webmin module that hooks into Virtualmin's domain lifecycle via `virtual_feature.pl`
2. **Laravel Dashboard** — A standalone Laravel 13 application installed at `/usr/share/microweber/virtualmin-plugin` that runs as **root** with its own **Nginx reverse proxy** on a dedicated port, and controls Virtualmin via **CLI commands** (not the Remote API)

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
┌──────────────────────────────────────────────────────────────────────────┐
│                          VIRTUALMIN SERVER                               │
│                                                                          │
│  ┌─────────────────────────┐    ┌──────────────────────────────────────┐ │
│  │   Virtualmin Panel       │    │   virtualmin-microweber              │ │
│  │   (Webmin Core :10000)   │────│   (Perl Plugin)                     │ │
│  │                          │    │                                      │ │
│  │  • Domain lifecycle      │    │  • virtual_feature.pl                │ │
│  │  • Users & quotas        │    │  • Auto-install MW on domain create  │ │
│  │  • Apache/Nginx          │    │  • Cleanup on deletion               │ │
│  │  • SSL / Let's Encrypt   │    │  • Feature toggle per domain         │ │
│  │  • DNS / Email           │    │  • Links to Laravel dashboard        │ │
│  │  • Databases             │    │                                      │ │
│  │  • Backups               │    └──────────────────────────────────────┘ │
│  └─────────────────────────┘                                             │
│                                                                          │
│  ┌───────────────────────────────────────────────────────────────────┐   │
│  │  Laravel Dashboard (runs as ROOT)                                 │   │
│  │  Location: /usr/share/microweber/virtualmin-plugin                │   │
│  │                                                                   │   │
│  │  ┌──────────┐  ┌────────────────┐  ┌──────────────────────────┐  │   │
│  │  │ Nginx    │  │ PHP-FPM (root) │  │ Supervisor               │  │   │
│  │  │ :8443    │──│                │  │                          │  │   │
│  │  │ SSL/TLS  │  │ Laravel 13     │  │ • php artisan serve      │  │   │
│  │  └──────────┘  │                │  │ • queue:work             │  │   │
│  │                │                │  │ • schedule:run           │  │   │
│  │                └────────────────┘  └──────────────────────────┘  │   │
│  │                                                                   │   │
│  │  Uses Virtualmin CLI directly (shell_exec / Process):             │   │
│  │  • virtualmin create-domain ...                                   │   │
│  │  • virtualmin delete-domain ...                                   │   │
│  │  • virtualmin list-domains ...                                    │   │
│  │  • virtualmin modify-domain ...                                   │   │
│  │  • virtualmin create-database ...                                 │   │
│  │  • virtualmin list-php-versions ...                               │   │
│  │  • virtualmin generate-letsencrypt-cert ...                       │   │
│  │  • virtualmin backup-domain ...                                   │   │
│  │                                                                   │   │
│  │  ┌─────────────┐  ┌──────────────┐  ┌────────────────┐          │   │
│  │  │ Filament UI  │  │ Virtualmin   │  │ MW Shared      │          │   │
│  │  │              │  │ CLI Service  │  │ Server Scripts │          │   │
│  │  │ • Installs   │  │              │  │                │          │   │
│  │  │ • Settings   │  │ • shell cmds │  │ • Scanner      │          │   │
│  │  │ • Whitelabel │  │ • JSON parse │  │ • Installer    │          │   │
│  │  │ • Utilities  │  │ • timeout    │  │ • Downloader   │          │   │
│  │  │ • Version    │  │              │  │ • Whitelabel   │          │   │
│  │  │ • Env Vars   │  │              │  │                │          │   │
│  │  └─────────────┘  └──────────────┘  └────────────────┘          │   │
│  └───────────────────────────────────────────────────────────────────┘   │
│                                                                          │
│  ┌───────────────────────────────────────────────────────────────────┐   │
│  │  Microweber Shared Files                                          │   │
│  │  Location: /usr/share/microweber/latest                           │   │
│  │  (Downloaded & managed by the Laravel dashboard)                  │   │
│  └───────────────────────────────────────────────────────────────────┘   │
│                                                                          │
│  ┌───────────────────────────────────────────────────────────────────┐   │
│  │  Per-Domain MW Installations                                      │   │
│  │  /home/{user}/microweber/  (symlinked to public_html)             │   │
│  └───────────────────────────────────────────────────────────────────┘   │
└──────────────────────────────────────────────────────────────────────────┘
```

---

## Key Architecture Decisions

1. **Dashboard runs as root** — Required because it executes Virtualmin CLI commands which need root privileges
2. **Located at `/usr/share/microweber/virtualmin-plugin`** — System-level location, not inside any domain's home directory
3. **Own Nginx on port 8443 with SSL** — Separate from Virtualmin's Webmin (port 10000) and the main Apache/Nginx serving domains
4. **Virtualmin CLI, not Remote API** — Direct `virtualmin` command execution is faster, simpler, and doesn't require API authentication setup
5. **Supervisor manages all processes** — PHP-FPM, queue workers, and scheduler
6. **Self-signed or Let's Encrypt SSL** — Dashboard must be HTTPS-only for security (it runs as root)

---

## Plan Documents

| # | Document | Description |
|---|----------|-------------|
| 01 | [01-phyre-audit.md](./01-phyre-audit.md) | Complete audit of the PhyrePanel Microweber module — every file, model, job, listener, and Filament page |
| 02 | [02-virtualmin-plugin.md](./02-virtualmin-plugin.md) | Design & implementation plan for the native Perl Virtualmin plugin (`virtualmin-microweber`) |
| 03 | [03-laravel-dashboard.md](./03-laravel-dashboard.md) | Plan for the Laravel dashboard — Virtualmin CLI integration, replacing PhyrePanel models/services |
| 04 | [04-domain-lifecycle.md](./04-domain-lifecycle.md) | How domain create/delete/modify events flow through both components |
| 05 | [05-microweber-installer.md](./05-microweber-installer.md) | Microweber installation logic — symlink vs standalone, database provisioning, PHP version handling |
| 06 | [06-filament-ui.md](./06-filament-ui.md) | Filament admin panel pages — what to keep, adapt, and rebuild |
| 07 | [07-shell-and-permissions.md](./07-shell-and-permissions.md) | Shell execution adapter, file permissions, chown/chmod strategy under Virtualmin |
| 08 | [08-database-migrations.md](./08-database-migrations.md) | Database schema changes — new tables, modified columns, migration strategy |
| 09 | [09-deployment.md](./09-deployment.md) | Deployment guide — Nginx setup, SSL, Supervisor, installing the plugin and dashboard |
| 10 | [10-testing.md](./10-testing.md) | Test plan — unit tests, integration tests, manual verification steps |
