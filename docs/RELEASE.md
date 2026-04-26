# Cutting a release

Recipe for building the `virtualmin-microweber-<version>.wbm.gz`
artefact that operators install via Webmin.

## What "a release" is

A release is one `.wbm.gz` file plus its sidecar
`.files.txt` manifest and `.sha256` checksum. They land under
`dist/` and are NOT committed to git (gitignored on purpose —
binaries shouldn't bloat the repo). Attach all three to the
GitHub release / wherever you publish them.

## Cutting v1.0.0 (or whatever the current `version=` line in
`plugin/module.info` says)

```bash
# 1. Bump plugin/module.info → version=<new> (skip if you're shipping
#    the version that's already in module.info)

# 2. Build + verify in one shot
rm -rf dist
scripts/package-plugin.sh
scripts/validate-plugin.sh \
    --archive=dist/virtualmin-microweber-1.1.0.wbm.gz

# 3. Optional: smoke-test the archive's install path in a container
#    (matches what an operator will see on their Virtualmin host)
docker run --rm -v "$PWD:/work" -w /work --user root ubuntu:24.04 bash -lc '
  apt-get update -qq && apt-get install -qq -y perl libdigest-sha-perl tar gzip
  install -d /usr/share/webmin/virtual-server
  echo stub > /usr/share/webmin/virtual-server/.placeholder
  tar -C /usr/share/webmin -xzf dist/virtualmin-microweber-1.1.0.wbm.gz
  install -d /etc/webmin/virtual-server
  echo "plugins=virtualmin-microweber" > /etc/webmin/virtual-server/config
  scripts/verify-plugin-registration.sh \
      --webmin-root=/usr/share/webmin \
      --webmin-config-dir=/etc/webmin \
      --skip-systemctl --skip-virtualmin-cli
'

# 4. Tag + publish
git tag -a v1.1.0 -m "Release v1.1.0"
git push origin v1.1.0

# 5. Attach the three artefacts to the GitHub release:
#    dist/virtualmin-microweber-1.1.0.wbm.gz
#    dist/virtualmin-microweber-1.1.0.wbm.gz.sha256
#    dist/virtualmin-microweber-1.1.0.files.txt
```

## What `package-plugin.sh` does

1. Reads `version=` from `plugin/module.info` (overridable with
   `--version=`).
2. Runs `perl -c` on every `.pl` and `.cgi` under `plugin/` with a
   stubbed `WebminCore` so the source is checkable on hosts that
   don't have Webmin installed.
3. Runs `bash -n` on every `plugin/scripts/*.sh`.
4. Stages a clean copy under `<tmp>/virtualmin-microweber/`,
   excluding `.DS_Store`, `*.swp`, `*.bak`, and `*.md`. Webmin
   doesn't consume markdown at runtime — it stays in the source
   tree under `plugin/TEST_RESULTS.md` for developers.
5. Forces `0755` on `*.cgi` and `*.sh`, `0644` on `*.pl` +
   `module.info` so archive permissions don't depend on the
   working tree.
6. `tar czf` into `dist/<module>-<version>.wbm.gz`.
7. Writes a sorted manifest `<archive>.files.txt`.
8. Writes a SHA-256 `<archive>.sha256` if `sha256sum` is available.

## Sanity checks before tagging

| Check                                | Command                                                                |
|--------------------------------------|------------------------------------------------------------------------|
| Source tree builds + validates       | `scripts/validate-plugin.sh`                                           |
| Archive validates (file shape, syntax)| `scripts/validate-plugin.sh --archive=dist/virtualmin-microweber-*.wbm.gz` |
| Archive installs into Webmin cleanly | run the docker block in step 3 above                                   |
| Test suite green                     | `php artisan test`                                                     |
| Plan/spec docs reflect the change    | grep `PLAN/` for stale references                                      |

## Releasing through GitHub Actions (CI)

The manual recipe above is the source of truth — `.github/workflows/release.yml`
just runs the same commands on a clean Ubuntu runner so the human
doesn't have to.

### How to trigger it

- **Normal path**: cut a GitHub release (UI: `Releases → Draft a new release`,
  pick a tag like `v1.1.0`, publish). The workflow fires on
  `release: published` and:
  1. builds via `scripts/package-plugin.sh`,
  2. validates via `scripts/validate-plugin.sh --archive=...`,
  3. uploads the three artefacts (`*.wbm.gz`, `*.files.txt`,
     `*.wbm.gz.sha256`) to the FTP server,
  4. attaches the same three artefacts to the GitHub release page.
- **Manual / re-upload**: `Actions → Release plugin → Run workflow`.
  Optional inputs:
  - `version` — override the version baked in `plugin/module.info`.
  - `skip_ftp` — build + validate only, no upload (use this when
    re-validating a build without re-shipping it).

### Required secrets

Set these once under `Settings → Secrets and variables → Actions →
New repository secret`:

| Secret | Purpose | Required? |
|---|---|---|
| `FTP_HOST` | Hostname of the FTP server (no scheme). | Required |
| `FTP_USER` | FTP username. | Required |
| `FTP_PASSWORD` | FTP password. | Required |
| `FTP_REMOTE_DIR` | Target dir on the FTP server (e.g. `/public_html/releases`). | Optional — defaults to `/`. |
| `FTP_USE_SSL` | Set to `true` to use FTP-over-TLS (ftps://). | Optional — defaults to plain FTP. |

`GITHUB_TOKEN` is automatic — no need to configure it.

### Why FTP and not just GitHub release attachments?

GitHub release attachments are the public canonical download. The
FTP destination is for the operator's self-hosted distribution
mirror (intranet installer URLs, downstream packagers). The
workflow ships to both so neither channel becomes a single point
of failure — if FTP credentials lapse, the GitHub release still
publishes; if the GitHub release attachment step is removed
upstream, the FTP mirror still gets fed.

### Failure modes

| Symptom | Likely cause |
|---|---|
| Workflow fails at "Upload to FTP" with `FTP_HOST / FTP_USER / FTP_PASSWORD must all be set` | One of the three required secrets is missing — set it in repo settings. |
| `Certificate verification: Not trusted` | `FTP_USE_SSL=true` but server uses a self-signed cert. The workflow's lftp block already sets `ssl:verify-certificate no` to tolerate this — if you still see it, your lftp version is older; pin a newer one in the apt-get step. |
| `Login failed: 530` | Wrong `FTP_USER` / `FTP_PASSWORD`, or the server requires explicit FTPS — flip `FTP_USE_SSL=true`. |
| Build step fails on `perl -c` | Same as the manual recipe — fix the perl source and re-run. CI uses the exact same `package-plugin.sh`, so `bash scripts/package-plugin.sh` locally should reproduce the failure. |
| GitHub release attachment fails ("not authorized") | The workflow's `permissions: contents: write` should cover this — but if you've further restricted the workflow's GITHUB_TOKEN at the repo or org level, loosen it. |

## Yanking a release

If a release ships broken: bump `version=` in `module.info` to
the next patch, fix the bug, run the recipe above, and publish
the new release. Webmin's `install-module.pl` is idempotent — an
operator can re-install over the broken version without first
uninstalling.
