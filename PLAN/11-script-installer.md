# 11 — Research: Microweber as a Virtualmin Script Installer

> **Operator question**: "can you check if we can make the Web App
> Installers" — referring to Virtualmin's *Install Scripts*
> feature at `/virtual-server/edit_newscripts.cgi`.
>
> **Answer**: **Yes, we can, and it's additive.** Roughly 500 lines
> of Perl modelled on `wordpress.pl`; all the real work delegates
> to the shell scripts we already ship. Suggested for **v1.1.0**.

---

## 1 — What a Virtualmin Script Installer actually is

A Script Installer is a Perl module under
`/usr/share/webmin/virtual-server/scripts/<name>.pl`. When the
operator clicks **Virtualmin → Install Scripts → Available Scripts**
on a virtual server, Virtualmin enumerates every `*.pl` in that
directory and shows them in a picker. The operator selects one,
picks a version, fills in a form (database name, install
path, admin credentials), and Virtualmin runs the script's
`*_install()` sub. Later, they can upgrade or uninstall from the
same UI.

On the live host the existing scripts dir looks like:

```
/usr/share/webmin/virtual-server/scripts/
├── classicpress.pl
├── phpmyadmin.pl
├── phppgadmin.pl
├── roundcube.pl
├── squirrelmail.pl
├── tikiwiki.pl
├── whmcs.pl
└── wordpress.pl   (606 lines — our template)
```

The module's public surface is **~25–30 conventionally-named
subs**. From `wordpress.pl`:

| Sub | Purpose |
|---|---|
| `script_wordpress_desc` / `tmdesc` / `longdesc` | UI labels |
| `script_wordpress_versions` | list of installable versions |
| `script_wordpress_release` | bump when the installer logic itself changes |
| `script_wordpress_category` | dropdown category (e.g. "CMS") |
| `script_wordpress_php_vers` / `php_fullver` | required PHP major/minor |
| `script_wordpress_php_modules` / `php_optional_modules` | extension requirements |
| `script_wordpress_php_vars` | recommended `php.ini` overrides |
| `script_wordpress_dbs` | database drivers supported |
| `script_wordpress_uses` | ("php", etc.) — prerequisites |
| `script_wordpress_params` | the install form definition |
| `script_wordpress_parse` | validate + normalise form values |
| `script_wordpress_check` | pre-flight checks (existing files, conflicts) |
| `script_wordpress_files` | archive URLs Virtualmin should pre-download |
| `script_wordpress_commands` | shell commands the installer needs |
| `script_wordpress_install` | **the main work** |
| `script_wordpress_uninstall` | the teardown |
| `script_wordpress_latest` | tell Virtualmin which is the newest version |
| `script_wordpress_site` / `gpl` | project homepage + license flags |

Invocation signature for `script_wordpress_install`:

```perl
sub script_wordpress_install
{
    my ($d, $version, $opts, $upgrade, $domuser, $dompass) = @_;
    # ... do the work ...
    return (1, "Installed WordPress version $version at $target.");
}
```

`$d` is the domain hash (same one our plugin feature sees).
`$opts` comes back from `script_wordpress_parse`. Return is `(ok, message)`.

## 2 — Plugin Feature vs Script Installer — side-by-side

|  | Plugin Feature (what we ship today) | Script Installer (this proposal) |
|---|---|---|
| **Trigger** | Auto-fires on `virtualmin create-domain --virtualmin-microweber` | Operator clicks Install Scripts → picks Microweber |
| **UI entry point** | Checkbox in Create Virtual Server + the "Features enabled" list | "Available Scripts" picker per domain |
| **Config surface** | One module-wide default (install type, DB driver) | Per-install form (version, path, admin creds, DB) |
| **Lifecycle hooks** | `feature_setup/delete/disable/enable/backup/restore/links/webmin` | `install`, `uninstall`, `latest` |
| **Best fit** | "Every new domain ships with Microweber" — bulk provisioning | "Install Microweber on *this existing* domain" — à la carte |
| **Dashboard webhook** | Fires automatically | Easy to fire via the same hook surface |
| **Backup hook** | We already implement `feature_backup/restore` | Script Installer has no backup hook — relies on the domain backup |

The two are complementary, not redundant. Big hosting shops will
want BOTH: the plugin feature for their "click-to-host-a-Microweber-site"
reseller plan, and the script installer for the "I already have a
domain, add MW to it" flow.

## 3 — Implementation plan for v1.1.0

### 3.1 Deliverable

A new file **`plugin/scripts-virtualmin/microweber.pl`** shipped
inside the `.wbm.gz`. The existing `scripts/install.sh` bootstrap
(and Webmin's `install-module.pl` flow) gets extended by one line:

```sh
install -m 0755 "$MOD_DIR/scripts-virtualmin/microweber.pl" \
    /usr/share/webmin/virtual-server/scripts/microweber.pl
```

Uninstall removes the same file. No other build-system changes.

### 3.2 Sub inventory — ~30 subs, most are one-liners

Following the `wordpress.pl` shape. The ones that carry real logic
are **`install`** (delegates) and **`uninstall`** (delegates).
Everything else is metadata.

```perl
sub script_microweber_desc      { return "Microweber CMS"; }
sub script_microweber_tmdesc    { return "MW"; }
sub script_microweber_longdesc  { return "A drag-and-drop CMS / shop builder ..."; }
sub script_microweber_uses      { return ("php"); }
sub script_microweber_category  { return ("CMS", "Shop"); }
sub script_microweber_site      { return "https://microweber.com/"; }
sub script_microweber_gpl       { return 1; }  # Apache-2.0 is close enough for this flag
sub script_microweber_testable  { return 1; }
sub script_microweber_release   { return 1; }

sub script_microweber_versions       { return ("latest"); }
sub script_microweber_latest         { return "latest"; }
sub script_microweber_preferred_version { return "latest"; }

sub script_microweber_php_vers       { return (8); }
sub script_microweber_php_fullver    { return "8.3"; }
sub script_microweber_php_modules    {
    return ("mbstring", "xml", "curl", "zip", "gd", "intl", "bcmath");
}
sub script_microweber_php_optional_modules { return ("sqlite3", "mysql"); }
sub script_microweber_php_vars {
    return ([ 'memory_limit',       '256M', '+' ],
            [ 'upload_max_filesize','32M',  '+' ],
            [ 'post_max_size',      '32M',  '+' ],
            [ 'max_execution_time', 300,    '+' ]);
}
sub script_microweber_dbs            { return ("mysql", "sqlite"); }
sub script_microweber_required_quota { return 1024*1024*512; }  # 512 MiB
```

The form (`script_microweber_params`) asks for: install path
(default `public_html`), DB driver (mysql/sqlite), admin email,
admin password. All of that is what `install-microweber.sh`
already accepts as CLI args.

The install + uninstall subs are where we earn our keep:

```perl
sub script_microweber_install
{
    my ($d, $version, $opts, $upgrade, $domuser, $dompass) = @_;

    my $plugin_scripts = "/usr/share/webmin/virtualmin-microweber/scripts";
    my $installer      = "$plugin_scripts/install-microweber.sh";

    # Delegate to the shared installer. We already reuse it from the
    # feature_setup() hook in virtual_feature.pl, so there is ONE
    # code path for "install Microweber on a Virtualmin domain".
    my @cmd = (
        $installer,
        '--domain',     $d->{dom},
        '--user',       $d->{user},
        '--home',       $d->{home},
        '--install-type', ($opts->{install_type} || 'symlink'),
        '--db-driver',  ($opts->{db_driver}      || 'sqlite'),
    );
    push @cmd, '--admin-email', $opts->{admin_email} if $opts->{admin_email};
    push @cmd, '--admin-pass',  $opts->{admin_pass}  if $opts->{admin_pass};

    my $out = &backquote_logged(join(' ', map { quotemeta } @cmd));
    if ($?) {
        return (0, "Microweber install failed: $out");
    }
    return (1, "Microweber installed at $d->{home}/microweber.");
}

sub script_microweber_uninstall
{
    my ($d, $version, $opts) = @_;

    my $plugin_scripts = "/usr/share/webmin/virtualmin-microweber/scripts";
    my $uninstaller    = "$plugin_scripts/uninstall-microweber.sh";

    my @cmd = ($uninstaller, '--domain', $d->{dom}, '--home', $d->{home});

    my $out = &backquote_logged(join(' ', map { quotemeta } @cmd));
    if ($?) {
        return (0, "Microweber uninstall failed: $out");
    }
    return (1, "Microweber removed from $d->{home}.");
}
```

The call into `install-microweber.sh` is identical to what
`virtual_feature.pl::feature_setup()` already does — which is
the whole point: **one install pipeline, two entry points**.

### 3.3 Tests (reuse the existing surface)

We already have `scripts/simulate-domain-create-mw-install.sh`
that simulates the feature-setup path end-to-end in docker. Add
a sibling `scripts/simulate-script-installer.sh` that exercises
the same flow through the `script_microweber_install` sub by
stubbing out the Virtualmin context hash and asserting the
resulting filesystem shape is identical.

No new PHP tests — the dashboard side doesn't change. The
script installer fires the same webhook as the feature setup,
so `VirtualminWebhookControllerTest` + `VirtualminWebhookAuditLogTest`
already cover the receiver.

### 3.4 Packaging

- `scripts/package-plugin.sh` picks up the new `scripts-virtualmin/`
  dir automatically via the tarball glob — one line change in the
  manifest-generation step.
- `scripts/install.sh` + `scripts/install-microweber-manager.sh`
  get a new phase that symlinks (not copies — so plugin upgrades
  propagate) `microweber.pl` into Virtualmin's scripts dir after
  the `.wbm.gz` install step.
- `scripts/uninstall-microweber.sh` removes the symlink.

### 3.5 Rough effort

| Piece | Lines | Effort |
|---|---|---|
| `microweber.pl` | ~500 (mostly metadata subs) | 4–6 h |
| `install-microweber.sh` flag plumbing (accept the new long-opts above) | ~20 | 1 h |
| `scripts/simulate-script-installer.sh` | ~150 | 2 h |
| Docs: new section in `docs/INSTALLATION.md` + `docs/USER_GUIDE.md` | ~40 lines | 1 h |
| Packaging wiring (package + install + uninstall scripts) | ~15 lines | 1 h |
| **Total** | — | **~1 dev-day** |

## 4 — Why not do it right now (in v1.0.x)?

Three reasons to hold it for v1.1.0:

1. **It's additive**, so it doesn't unblock anything on the live
   launch. The plugin-feature install flow is what makes `*.vibecode.takebesthosting.com`
   work today, and that path is verified green.
2. **Release hygiene** — shipping a second integration surface
   inside a "pre-launch hardening" window is how you introduce new
   bugs to a known-good release.
3. **We don't yet know the operator demand**. If the reseller
   audience never clicks "Install Scripts → Microweber" because
   they already get MW auto-installed via the plugin feature, then
   we've spent a dev-day on dead code. Shipping v1.0 as the
   reference install, then doing the script installer when the
   first operator actually asks for à-la-carte MW, is the cheaper
   path.

## 5 — Decision

**Recommended**: land this as **v1.1.0**, right after the upstream
Microweber composer registry starts returning modules + templates
again (so the shared tree is fully populated for fresh installs).

**Not recommended for v1.0.x**: it's a new surface; hold until
the plugin feature has soaked in production for a few days.

## 6 — Next action

- Open a v1.1.0 tracking issue referencing this document.
- Close this research task as "yes — specced, deferred".
