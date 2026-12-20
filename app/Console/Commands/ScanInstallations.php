<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MicroweberInstallation;
use App\Services\InstallationReconciler;
use App\Services\VirtualminCliService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Walks the Virtualmin home-root looking for Microweber installs and
 * reconciles what it finds against the microweber_installations table.
 * The filesystem is the source of truth, so this rebuilds dashboard
 * rows after a manual install.
 *
 * With no --domain, every home under --home-root is visited. With
 * --domain, only that one home is read (/home/<user>/microweber or the
 * home already stored for that domain). The rest of the tree is not
 * listed.
 *
 * A full scan asks Virtualmin once for the unix-user → FQDN map and
 * stores that domain. A name that already contains a dot is left as
 * it is. The unix username is only used when Virtualmin has no domain
 * for that user.
 *
 * Installations in the DB that don't show up on disk aren't deleted.
 * `--prune` marks them status=error. A single-domain run never prunes
 * any other domain.
 */
class ScanInstallations extends Command
{
    protected $signature = 'microweber:scan-installations
                            {--home-root=/home : Parent directory to scan for per-user installs}
                            {--domain= : Reconcile only this domain or unix user. Does not walk the rest of home-root.}
                            {--dry-run : Report findings without touching the database}
                            {--prune : Mark DB rows absent from disk as status=error}';

    protected $description = 'Scan the filesystem for Microweber installations and reconcile DB state';

    public function handle(InstallationReconciler $reconciler): int
    {
        $homeRoot = (string) $this->option('home-root');
        $dryRun = (bool) $this->option('dry-run');
        $prune = (bool) $this->option('prune');
        $only = trim((string) $this->option('domain'));

        if (! is_dir($homeRoot)) {
            $this->error("home-root is not a directory: {$homeRoot}");

            return self::FAILURE;
        }

        if ($only !== '') {
            return $this->scanOne($reconciler, $homeRoot, $only, $dryRun, $prune);
        }

        $found = $reconciler->scanHomeRoot($homeRoot, $this->userDomainMap());
        $byPath = [];
        foreach ($found as $row) {
            $byPath[$row['install_path']] = $row;
        }

        $this->info(sprintf('Found %d Microweber install(s) under %s', count($found), $homeRoot));

        $created = 0;
        $updated = 0;

        foreach ($found as $row) {
            [$op] = $reconciler->upsertScanned($row, $dryRun);
            if ($op === 'create') {
                $created++;
            } elseif ($op === 'update') {
                $updated++;
            }

            $this->line(sprintf(
                '  %-8s %-30s %-25s %s',
                $op,
                $row['domain_name'] ?? '(none)',
                $row['system_username'],
                $row['install_path'],
            ));
        }

        $missing = MicroweberInstallation::query()
            ->whereNotIn('installation_path', array_keys($byPath))
            ->get();

        $flagged = 0;
        foreach ($missing as $installation) {
            if ($installation->status === MicroweberInstallation::STATUS_ERROR) {
                continue;
            }

            if ($prune && ! $dryRun) {
                $installation->update(['status' => MicroweberInstallation::STATUS_ERROR]);
                $flagged++;
            }

            $this->warn(sprintf(
                '  %-8s %-30s %-25s %s',
                $prune ? 'flag' : 'orphan',
                $installation->domain_name,
                $installation->system_username,
                $installation->installation_path,
            ));
        }

        $this->info(sprintf(
            'Summary: created=%d updated=%d orphaned=%d flagged=%d%s',
            $created,
            $updated,
            $missing->count(),
            $flagged,
            $dryRun ? ' (dry-run, nothing written)' : '',
        ));

        return self::SUCCESS;
    }

    private function scanOne(
        InstallationReconciler $reconciler,
        string $homeRoot,
        string $domain,
        bool $dryRun,
        bool $prune,
    ): int {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,253}$/', $domain) !== 1) {
            $this->error('Invalid --domain value.');

            return self::FAILURE;
        }

        $userDomains = $this->userDomainMap();
        $home = $reconciler->resolveHome($domain, $homeRoot) ?? $this->homeFromVirtualmin($domain, $homeRoot);
        if ($home === null) {
            $this->error("No home directory for {$domain}. The rest of {$homeRoot} was not scanned.");

            return self::FAILURE;
        }

        $this->info("Reconciling only {$home}");

        [$op, $installation] = $reconciler->reconcileHome($home, $domain, $dryRun, $userDomains);

        if ($op === 'missing') {
            $this->warn("No Microweber install under {$home}");
            $flagged = 0;
            if ($prune && ! $dryRun) {
                $flagged = MicroweberInstallation::query()
                    ->where(function ($query) use ($domain, $home): void {
                        $query->where('domain_name', $domain)
                            ->orWhere('system_username', $domain)
                            ->orWhere('home_directory', $home);
                    })
                    ->where('status', '!=', MicroweberInstallation::STATUS_ERROR)
                    ->update(['status' => MicroweberInstallation::STATUS_ERROR]);
            }
            $this->info(sprintf(
                'Summary: created=0 updated=0 orphaned=%d flagged=%d%s',
                $flagged > 0 ? 1 : 0,
                $flagged,
                $dryRun ? ' (dry-run, nothing written)' : '',
            ));

            return self::SUCCESS;
        }

        $this->line(sprintf(
            '  %-8s %-30s %s',
            $op,
            $installation?->domain_name ?? $domain,
            $home.'/microweber',
        ));
        $this->info(sprintf(
            'Summary: created=%d updated=%d orphaned=0 flagged=0%s',
            $op === 'create' ? 1 : 0,
            $op === 'update' ? 1 : 0,
            $dryRun ? ' (dry-run, nothing written)' : '',
        ));

        return self::SUCCESS;
    }

    private function homeFromVirtualmin(string $domain, string $homeRoot): ?string
    {
        try {
            $cli = app(VirtualminCliService::class);
            $home = $cli->getDomainHome($domain);
            if (is_string($home) && $home !== '' && is_dir($home)) {
                return $home;
            }
            $user = $cli->getDomainUser($domain);
            if (! is_string($user) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/', $user) !== 1) {
                return null;
            }
            $candidate = rtrim($homeRoot, '/').'/'.$user;
            if (is_dir($candidate)) {
                return $candidate;
            }
        } catch (Throwable $e) {
            $this->warn('Virtualmin lookup failed: '.$e->getMessage());
        }

        return null;
    }

    /**
     * One list-domains call. A failure leaves the map empty so the
     * scan still records the unix username.
     *
     * @return array<string, string>
     */
    private function userDomainMap(): array
    {
        try {
            return app(VirtualminCliService::class)->mapUsersToDomains();
        } catch (Throwable $e) {
            $this->warn('Could not resolve Virtualmin domains: '.$e->getMessage());

            return [];
        }
    }
}
