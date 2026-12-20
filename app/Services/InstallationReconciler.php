<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MicroweberInstallation;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Filesystem reconcile for one Microweber home, or for every home
 * under a root. The full scan and `microweber:scan-installations
 * --domain=` both upsert through here so the rules stay in one place.
 *
 * A single-home call never lists the parent directory.
 */
class InstallationReconciler
{
    /**
     * Every install under a home root. This is the full scan.
     *
     * @param  array<string, string>  $userDomains  unix user => FQDN
     * @return array<int, array{home: string, system_username: string, install_path: string, version: ?string, domain_name: ?string}>
     */
    public function scanHomeRoot(string $homeRoot, array $userDomains = []): array
    {
        $entries = glob(rtrim($homeRoot, '/').'/*', GLOB_ONLYDIR) ?: [];
        $results = [];

        foreach ($entries as $home) {
            $row = $this->detect($home);
            if ($row !== null) {
                $results[] = $row;
            }
        }

        if ($results === []) {
            return [];
        }

        $byPath = MicroweberInstallation::query()
            ->whereIn('installation_path', array_column($results, 'install_path'))
            ->get()
            ->keyBy('installation_path');

        foreach ($results as &$row) {
            $existing = $byPath->get($row['install_path']);
            $row['domain_name'] = $this->preferFqdn(
                $existing?->domain_name,
                $row['system_username'],
                $userDomains,
            );
        }
        unset($row);

        return $results;
    }

    /**
     * One home directory. Does not list or enter any sibling.
     *
     * An existing row keeps its domain name when the caller passed a
     * short label (the unix user). A value that contains a dot is a
     * domain and replaces the stored label.
     *
     * @param  array<string, string>  $userDomains  unix user => FQDN
     * @return array{0: string, 1: ?MicroweberInstallation}
     */
    public function reconcileHome(string $home, ?string $domain, bool $dryRun, array $userDomains = []): array
    {
        $row = $this->detect($home);
        if ($row === null) {
            return ['missing', null];
        }

        $existing = MicroweberInstallation::query()
            ->where('installation_path', $row['install_path'])
            ->first();

        $chosen = $this->chooseDomain(
            $domain,
            $existing?->domain_name,
            $row['system_username'],
        );
        $row['domain_name'] = $this->preferFqdn($chosen, $row['system_username'], $userDomains);

        return $this->upsertScanned($row, $dryRun);
    }

    /**
     * Home directory for one domain or unix user, without listing the
     * rest of the home root. Virtualmin is not consulted here.
     */
    public function resolveHome(string $domain, string $homeRoot): ?string
    {
        $direct = rtrim($homeRoot, '/').'/'.$domain;
        if (is_dir($direct)) {
            return $direct;
        }

        $row = MicroweberInstallation::query()
            ->where('domain_name', $domain)
            ->orWhere('system_username', $domain)
            ->first();

        if ($row === null) {
            return null;
        }

        $home = $row->home_directory;
        if ($home !== '' && is_dir($home)) {
            return $home;
        }

        return null;
    }

    /**
     * @param  array{home: string, system_username: string, install_path: string, version: ?string, domain_name: ?string}  $row
     * @return array{0: string, 1: ?MicroweberInstallation}
     */
    public function upsertScanned(array $row, bool $dryRun): array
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
                'domain_name' => $domain,
                'system_username' => $row['system_username'],
                'home_directory' => $row['home'],
                'installation_path' => $row['install_path'],
                'app_version' => $row['version'],
                'status' => MicroweberInstallation::STATUS_ACTIVE,
            ];

            if ($existing !== null) {
                if (! $dryRun) {
                    $existing->update($attrs);
                }

                return ['update', $existing];
            }

            if (! $dryRun) {
                return ['create', MicroweberInstallation::create($attrs)];
            }

            return ['create', null];
        } catch (Throwable $e) {
            Log::warning('scan-installations: reconcile failed for '.$row['install_path'].': '.$e->getMessage());

            return ['skip', null];
        }
    }

    /**
     * @return array{home: string, system_username: string, install_path: string, version: ?string, domain_name: ?string}|null
     */
    private function detect(string $home): ?array
    {
        $home = rtrim($home, '/');
        $installPath = $home.'/microweber';
        if (! is_file($installPath.'/config/microweber.php')) {
            return null;
        }

        return [
            'home' => $home,
            'system_username' => basename($home),
            'install_path' => $installPath,
            'version' => $this->readVersion($installPath),
            'domain_name' => null,
        ];
    }

    private function chooseDomain(?string $explicit, ?string $stored, string $username): string
    {
        $explicit = trim((string) $explicit);
        $stored = trim((string) $stored);

        if ($explicit !== '' && str_contains($explicit, '.')) {
            return $explicit;
        }
        if ($stored !== '') {
            return $stored;
        }
        if ($explicit !== '') {
            return $explicit;
        }

        return $username;
    }

    /**
     * Keep a stored or chosen FQDN. Otherwise use the Virtualmin domain
     * for this unix user. The username is only the last resort, so a
     * rescan replaces rows that were labeled with the unix name.
     * An explicit FQDN passed in by the caller is already in $stored
     * (chooseDomain puts it there) and is not replaced.
     *
     * @param  array<string, string>  $userDomains
     */
    private function preferFqdn(?string $stored, string $username, array $userDomains): string
    {
        $stored = trim((string) $stored);
        if ($stored !== '' && str_contains($stored, '.')) {
            return $stored;
        }

        $mapped = $userDomains[$username] ?? null;
        if (is_string($mapped) && str_contains($mapped, '.')) {
            return $mapped;
        }
        if ($stored !== '') {
            return $stored;
        }

        return $username;
    }

    private function readVersion(string $installPath): ?string
    {
        foreach (['version.txt', 'VERSION', 'src/version.txt'] as $candidate) {
            $path = $installPath.'/'.$candidate;
            if (! is_readable($path)) {
                continue;
            }
            $raw = @file_get_contents($path);
            if (! is_string($raw)) {
                continue;
            }
            $version = trim(strtok($raw, "\n") ?: '');
            if ($version !== '') {
                return substr($version, 0, 32);
            }
        }

        return null;
    }
}
