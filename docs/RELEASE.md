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
    --archive=dist/virtualmin-microweber-1.0.0.wbm.gz

# 3. Optional: smoke-test the archive's install path in a container
#    (matches what an operator will see on their Virtualmin host)
docker run --rm -v "$PWD:/work" -w /work --user root ubuntu:24.04 bash -lc '
  apt-get update -qq && apt-get install -qq -y perl libdigest-sha-perl tar gzip
  install -d /usr/share/webmin/virtual-server
  echo stub > /usr/share/webmin/virtual-server/.placeholder
  tar -C /usr/share/webmin -xzf dist/virtualmin-microweber-1.0.0.wbm.gz
  install -d /etc/webmin/virtual-server
  echo "plugins=virtualmin-microweber" > /etc/webmin/virtual-server/config
  scripts/verify-plugin-registration.sh \
      --webmin-root=/usr/share/webmin \
      --webmin-config-dir=/etc/webmin \
      --skip-systemctl --skip-virtualmin-cli
'

# 4. Tag + publish
git tag -a v1.0.0 -m "Release v1.0.0"
git push origin v1.0.0

# 5. Attach the three artefacts to the GitHub release:
#    dist/virtualmin-microweber-1.0.0.wbm.gz
#    dist/virtualmin-microweber-1.0.0.wbm.gz.sha256
#    dist/virtualmin-microweber-1.0.0.files.txt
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

## Yanking a release

If a release ships broken: bump `version=` in `module.info` to
the next patch, fix the bug, run the recipe above, and publish
the new release. Webmin's `install-module.pl` is idempotent — an
operator can re-install over the broken version without first
uninstalling.
