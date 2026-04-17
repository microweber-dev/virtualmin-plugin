<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MicroweberInstallation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Walks the Virtualmin home-root looking for Microweber installs and
 * reconciles what it finds against the microweber_installations table.
 *
 * Created fresh for the Virtualmin migration. There is no PhyrePanel
 * equivalent — under the old panel a Domain record was the source of
 * truth for "what's installed"; under Virtualmin the filesystem itself
 * is, so we need a way to (re)populate our dashboard's view of reality
 * after a manual intervention or a migration from an older panel.
 *
 * Behaviour:
 *
 *  - Scans {home-root}/{user}/microweber/config/microweber.php. If the
 *    config file exists the install is considered present. Version is
 *    read from the first of {version.txt, VERSION, src/version.txt}
 *    that's readable, trimmed and capped at 32 chars.
 *  - For each hit the command upserts a MicroweberInstallation row by
 *    domain_name — the Virtualmin domain owning that home directory.
 *    Domain → home mapping is derived by matching the home path to a
 *    MicroweberInstallation row if one exists, otherwise falling back
 *    to the unix username as the domain label so the operator can see
 *    the orphan and fix it.
 *  - Installations in the DB that *don't* show up on disk aren't
 *    deleted. Instead `--prune` will mark them status=error so the
 *    Filament Domains page surfaces the drift; without --prune the
 *    command just reports them.
 *  - `--dry-run` reports what *would* happen without writing anything,
 *    so an operator can inspect the plan before committing.
 */
class ScanInstallations extends Command
{
    protected $signature = 'microweber:scan-installations
                            {--home-root=/home : Parent directory to scan for per-user installs}
                            {--dry-run : Report findings without touching the database}
                            {--prune : Mark DB rows absent from disk as status=error}';

    protected $description = 'Scan the filesystem for Microweber installations and reconcile DB state';

    public function handle(): int
    {
        $homeRoot = (string) $this->option('home-root');
        $dryRun   = (bool) $this->option('dry-run');
        $prune    = (bool) $this->option('prune');

        if (!is_dir($homeRoot)) {
            $this->error("home-root is not a directory: {$homeRoot}");
            return self::FAILURE;
        }

        $found  = $this->scanDisk($homeRoot);
        $byPath = array_column($found, null, 'install_path');

        $this->info(sprintf('Found %d Microweber install(s) under %s', count($found), $homeRoot));

        $created = 0;
        $updated = 0;

        foreach ($found as $row) {
            [$op, $inst] = $this->reconcileFoundRow($row, $dryRun);
            match ($op) {
                'create' => $created++,
                'update' => $updated++,
                default  => null,
            };

            $this->line(sprintf(
                '  %-8s %-30s %-25s %s',
                $op,
                $row['domain_name'] ?? '(none)',
                $row['system_username'] ?? '-',
                $row['install_path'],
            ));
        }

        // Find DB rows that no longer exist on disk.
        $missing = MicroweberInstallation::query()
            ->whereNotIn('installation_path', array_keys($byPath))
            ->get();

        $flagged = 0;
        foreach ($missing as $installation) {
            if ($installation->status === MicroweberInstallation::STATUS_ERROR) {
                continue; // already flagged
            }

            if ($prune && !$dryRun) {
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

    /**
     * Walk home-root and return one assoc-array per detected install.
     *
     * @return array<int, array<string, string|null>>
     */
    protected function scanDisk(string $homeRoot): array
    {
        $entries = glob(rtrim($homeRoot, '/') . '/*', GLOB_ONLYDIR) ?: [];
        $results = [];

        foreach ($entries as $home) {
            $installPath = $home . '/microweber';
            if (!is_file($installPath . '/config/microweber.php')) {
                continue;
            }

            $results[] = [
                'home'            => $home,
                'system_username' => basename($home),
                'install_path'    => $installPath,
                'version'         => $this->readVersion($installPath),
                // domain_name is enriched against the DB below if we
                // already know this install by path.
                'domain_name'     => null,
            ];
        }

        // Enrich with domain_name from any existing DB row that matches
        // the install path exactly. This lets an orphan install keep
        // its domain when its row is present under a different user.
        if ($results !== []) {
            $paths = array_column($results, 'install_path');
            $byPath = MicroweberInstallation::query()
                ->whereIn('installation_path', $paths)
                ->get()
                ->keyBy('installation_path');

            foreach ($results as &$row) {
                $existing = $byPath->get($row['install_path']);
                if ($existing) {
                    $row['domain_name'] = $existing->domain_name;
                }
            }
            unset($row);
        }

        return $results;
    }

    protected function readVersion(string $installPath): ?string
    {
        foreach (['version.txt', 'VERSION', 'src/version.txt'] as $candidate) {
            $path = $installPath . '/' . $candidate;
            if (is_readable($path)) {
                $raw = @file_get_contents($path);
                if (is_string($raw)) {
                    $version = trim(strtok($raw, "\n") ?: '');
                    if ($version !== '') {
                        return substr($version, 0, 32);
                    }
                }
            }
        }
        return null;
    }

    /**
     * Upsert a MicroweberInstallation row for a scanned install.
     *
     * @param array<string, string|null> $row
     * @return array{0: string, 1: ?MicroweberInstallation}
     */
    protected function reconcileFoundRow(array $row, bool $dryRun): array
    {
        $domain = $row['domain_name'] ?? $row['system_username'] ?? null;
        if ($domain === null || $domain === '') {
            return ['skip', null];
        }

        try {
            $existing = MicroweberInstallation::query()
                ->where('installation_path', $row['install_path'])
                ->first();

            $attrs = [
                'domain_name'       => $domain,
                'system_username'   => $row['system_username'] ?? '',
                'home_directory'    => $row['home'] ?? '',
                'installation_path' => $row['install_path'],
                'app_version'       => $row['version'],
                'status'            => MicroweberInstallation::STATUS_ACTIVE,
            ];

            if ($existing !== null) {
                if (!$dryRun) {
                    $existing->update($attrs);
                }
                return ['update', $existing];
            }

            if (!$dryRun) {
                $created = MicroweberInstallation::create($attrs);
                return ['create', $created];
            }

            return ['create', null];
        } catch (Throwable $e) {
            Log::warning("scan-installations: reconcile failed for {$row['install_path']}: " . $e->getMessage());
            return ['skip', null];
        }
    }
}
