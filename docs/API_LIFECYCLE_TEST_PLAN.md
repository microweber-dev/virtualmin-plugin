# API Lifecycle Test Plan

End-to-end coverage for the dashboard's HTTP API
(`/api/*`) — every state transition a real-world MW
site goes through, exercised against the live host.

## Surface under test

| Verb   | Path                              | Action                       |
|--------|-----------------------------------|------------------------------|
| GET    | `/api/health`                     | Liveness probe (no auth)     |
| GET    | `/api/domains`                    | List Virtualmin domains      |
| POST   | `/api/domains`                    | Create site (queued, 202)    |
| GET    | `/api/domains/{d}`                | Domain detail                |
| PATCH  | `/api/domains/{d}`                | Modify (description/plan/pw) |
| POST   | `/api/domains/{d}/disable`        | Suspend                      |
| POST   | `/api/domains/{d}/enable`         | Resume                       |
| DELETE | `/api/domains/{d}`                | Terminate                    |
| GET    | `/api/installations`              | List MW installs             |
| GET    | `/api/installations/{id}`         | Install detail               |
| GET    | `/api/webhook-logs`               | Audit tail                   |

Auth: `X-Api-Key` + `X-Api-Secret` header pair on
every endpoint except `/api/health`.

## Test layers

### 1. Unit (PHPUnit, fast — runs on every push)

`tests/Feature/Api/ApiEndpointsTest.php` covers every
endpoint with mocked `VirtualminCliService`. Each
verb has at least:
- happy path
- 401 (missing/wrong creds)
- 404 (domain not found, where applicable)
- 422 (validation failure, where applicable)
- 502 (CLI returned error status)

### 2. Single-shot client smoke (`scripts/api-client-test.sh`)

Six-step happy-path-only walk: health → auth → create →
poll → detail → optional cleanup. Useful as a 30-second
sanity check after a deploy. Used in
[`plugin/TEST_RESULTS.md`](../plugin/TEST_RESULTS.md)
for the mw10/mw11/mw12 sandbox runs.

### 3. Full lifecycle (`scripts/api-lifecycle-test.sh`)

Walks every state transition on one fresh domain:
**create → poll → modify → disable → enable → terminate**.
Each step asserts the expected HTTP status; any
non-match fails the script. Same `_lib_color.sh`
TTY-aware output as the other simulators.

```
bash scripts/api-lifecycle-test.sh \
  --domain mw-lifecycle.example.com \
  --new-description "Updated by lifecycle test" \
  --suspend-reason  "planned maintenance"
```

The script auto-cleans up at the end (DELETE step
6); pass `--keep` to leave the test domain running.
Both 502 and 503 are treated as transient — retried
3× with 5 s backoff — to absorb the FPM-reload
window Virtualmin's `create-domain` opens.

## Live acceptance criteria

A run is **PASS** when:

1. All six steps return their expected HTTP status
   (202, then 200 on every subsequent step).
2. The MW install row appears in
   `microweber_installations` after step 2.
3. The PATCH actually changes the description in
   Virtualmin's domain record (verifiable via
   `virtualmin list-domains --domain X --multiline`).
4. After DISABLE, the domain shows
   `Disabled? Yes` in the multiline record.
5. After ENABLE, `Disabled? No`.
6. After DELETE, the domain is gone from
   `virtualmin list-domains --name-only` and the
   install row is purged.

## Failure-mode drills (manual)

Each can be reproduced by tweaking the script:

- **Auth wrong** — `--key wrongkey` → step 2 returns
  401 immediately, no retry, script exits 1.
- **Domain already exists** — re-run the script
  without changing `--domain`. Step 1 still gets
  202, but the queue worker fails the create-domain
  CLI; step 2 polls and the row appears anyway
  (idempotent updateOrCreate). Step 3+ proceed
  normally.
- **CLI down** — stop `webmin` for the duration. All
  steps that hit the CLI 502; the retry loop tries
  3× then fails the step.

## Running the suite

```bash
# 1. PHPUnit (mocked, no host)
./vendor/bin/phpunit tests/Feature/Api/ApiEndpointsTest.php

# 2. Smoke against live host
export MW_API_KEY=…  MW_API_SECRET=…
bash scripts/api-client-test.sh --domain mw-smoke.example.com --cleanup

# 3. Full lifecycle against live host
bash scripts/api-lifecycle-test.sh --domain mw-life.example.com
```

## What this plan deliberately does NOT cover

- **PHP version switching** — `virtualmin modify-web --php-version`
  is supported by the CLI and `VirtualminCliService::setPhpVersion()`,
  but the API doesn't expose it yet because operator demand isn't
  validated. Add when first asked.
- **Backup/restore** — same deferral. The CLI methods exist
  (`backupDomain` / `restoreDomain`), they're just not on the
  HTTP surface yet.
- **Per-call template change AFTER install** — MW's template can
  be set at install time via the per-call override (verified by
  mw9/mw10/mw11/mw12), but changing it post-install requires a
  re-run of `microweber:install --template=…` which would also
  reset content. Out of scope for the lifecycle.
