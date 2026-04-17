# Plugin Test Results

Record of what has been verified for the `virtualmin-microweber` Webmin
plugin, and the tooling used to reproduce it.

## Tooling

| Script | Purpose | Environment |
|---|---|---|
| `scripts/validate-plugin.sh` | Static checks: required files, perl/bash syntax, config parity, scan smoke test | Any host with perl + bash |
| `scripts/package-plugin.sh` | Build `.wbm.gz` archive + manifest + SHA-256 | Any host with perl + tar + gzip |
| `scripts/test-plugin-on-target.sh` | Full domain lifecycle smoke test | Real Virtualmin host (root) |

## Ubuntu 24.04

- `validate-plugin.sh` — PASS, run inside `ubuntu:24.04` Docker container
  with `perl libdigest-sha-perl coreutils` installed. All file, syntax,
  config-parity, executability, and scanner smoke checks succeeded against
  both the source tree and the built `.wbm.gz` archive.
- `test-plugin-on-target.sh` — NOT RUN. Needs a live Virtualmin 7.x
  installation. Script is ready; an operator runs:
  ```
  sudo scripts/test-plugin-on-target.sh test.example.com \
      --archive=dist/virtualmin-microweber-1.0.0.wbm.gz
  ```
  and expects a green summary at the end.

## AlmaLinux 9

- Planned — `validate-plugin.sh` is distro-agnostic and will be run inside
  `almalinux:9` once that task is active.

## Reproducing locally

```bash
# Offline structural + syntax check of the source tree
scripts/validate-plugin.sh

# Build an archive and validate it
scripts/package-plugin.sh
scripts/validate-plugin.sh --archive=dist/virtualmin-microweber-1.0.0.wbm.gz

# Run the same checks on a fresh Ubuntu 24.04 container
docker run --rm -v "$PWD:/work" -w /work ubuntu:24.04 bash -lc '
  apt-get update -qq && apt-get install -qq -y perl libdigest-sha-perl
  scripts/validate-plugin.sh
'
```
