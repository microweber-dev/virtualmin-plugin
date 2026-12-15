<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use ZipArchive;

/**
 * Install a Microweber template into a Microweber tree, from one of two
 * sources:
 *
 *  1. The package server (marketplace) — when `--server` or
 *     config('virtualmin.package_server') is set. The command reads the
 *     server's `packages.json`, finds the template, and downloads its `dist`
 *     zip (for the microweber-templates repos this is the GitHub source
 *     archive). This is the marketplace-driven path: the server decides which
 *     templates/versions exist per host and where to fetch them.
 *
 *  2. The per-template GitHub repo directly (default) —
 *     github.com/microweber-templates/<Name>-v3, a self-contained
 *     `microweber-template` composer package (code + default-content media in
 *     `mw_default_content.zip`). git clone / git pull.
 *
 * Both land at `<root>/Templates/<target_dir>` (root default =
 * config('virtualmin.shared_mw_path')). Microweber's installer resolves
 * `--template=<Name>` across the template roots and TemplateInstaller finds
 * `Templates/<Name>/mw_default_content.zip` there.
 */
class InstallTemplate extends Command
{
    protected $signature = 'microweber:install-template
                            {name : Template name, e.g. Events (repo <Name>-v3 / package target-dir)}
                            {--root= : Microweber root to install into (default: config virtualmin.shared_mw_path)}
                            {--channel=v3 : Repo suffix for the git path (default v3 → <Name>-v3)}
                            {--org=microweber-templates : GitHub org for the git path}
                            {--server= : Package-server base URL; install from its packages.json instead of git clone}
                            {--team= : Package-server team slug (uses /packages/<slug>/packages.json)}
                            {--update : Replace/refresh the template if already present}';

    protected $description = 'Install a Microweber template from the package server (marketplace) or its github.com/microweber-templates/<Name>-v3 repo';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        if (preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1) {
            $this->error("Invalid template name: {$name}");

            return self::FAILURE;
        }

        $root = (string) ($this->option('root')
            ?: config('virtualmin.shared_mw_path', '/usr/share/microweber/latest'));

        if (! is_dir($root.'/Templates')) {
            $this->error("Not a Microweber root (no Templates/): {$root}");

            return self::FAILURE;
        }

        $server = trim((string) ($this->option('server') ?: config('virtualmin.package_server', '')));

        if ($server !== '') {
            return $this->installFromServer($name, $root, rtrim($server, '/'));
        }

        return $this->installFromGit($name, $root);
    }

    /**
     * Marketplace path: resolve the template in the server's packages.json and
     * download its dist zip into <root>/Templates/<target_dir>.
     */
    private function installFromServer(string $name, string $root, string $server): int
    {
        $teamSlug = trim((string) ($this->option('team') ?: config('virtualmin.package_server_team', '')));
        $jsonUrl = $teamSlug !== ''
            ? "{$server}/packages/{$teamSlug}/packages.json"
            : "{$server}/packages.json";

        $this->info("Resolving '{$name}' from package server {$jsonUrl} …");

        try {
            $resp = Http::timeout(60)
                ->withHeaders(['User-Agent' => 'microweber-manager', 'Accept' => 'application/json'])
                ->get($jsonUrl);
        } catch (\Throwable $e) {
            $this->error('Package server request failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $resp->successful()) {
            $this->error("Package server returned HTTP {$resp->status()} for {$jsonUrl}");

            return self::FAILURE;
        }

        $packages = (array) ($resp->json('packages') ?? []);
        if ($packages === []) {
            $this->error('Package server listed no packages.');

            return self::FAILURE;
        }

        $resolved = $this->resolvePackage($packages, $name);
        if ($resolved === null) {
            $this->error("Template '{$name}' not found on the package server.");
            $this->line('  Available: '.implode(', ', array_map(
                fn ($p) => $p['target_dir'] ?: $p['name'],
                array_map(fn ($pn, $pv) => $this->versionInfo($pn, $pv), array_keys($packages), $packages)
            )));

            return self::FAILURE;
        }

        [$packageName, $distUrl, $targetDir] = [$resolved['name'], $resolved['dist_url'], $resolved['target_dir']];
        $dest = rtrim($root, '/').'/Templates/'.$targetDir;

        if ($distUrl === '') {
            $this->error("Package '{$packageName}' has no downloadable dist url (paid/licensed?).");

            return self::FAILURE;
        }

        if (is_dir($dest) && ! $this->option('update')) {
            $this->warn("Template already present at {$dest} — pass --update to reinstall.");

            return self::SUCCESS;
        }

        $this->info("Downloading {$packageName}\n  {$distUrl}");

        return $this->downloadAndExtract($distUrl, $dest, $packageName, $targetDir);
    }

    /**
     * Download the dist zip, extract, flatten the single wrapper dir, and move
     * into place at $dest.
     */
    private function downloadAndExtract(string $distUrl, string $dest, string $packageName, string $targetDir): int
    {
        $tmpBase = sys_get_temp_dir().'/mw-tpl-'.bin2hex(random_bytes(6));
        $tmpZip = $tmpBase.'.zip';
        $tmpDir = $tmpBase.'.d';

        // Stream to file (dist urls redirect to a CDN; -L follows).
        $dl = Process::timeout(900)->run(['curl', '-fsSL', '-o', $tmpZip, $distUrl]);
        if ($dl->failed() || ! is_file($tmpZip) || filesize($tmpZip) === 0) {
            @unlink($tmpZip);
            $this->error('Download failed: '.trim($dl->errorOutput()));

            return self::FAILURE;
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            $this->error('Could not open downloaded zip.');

            return self::FAILURE;
        }
        @mkdir($tmpDir, 0775, true);
        $zip->extractTo($tmpDir);
        $zip->close();
        @unlink($tmpZip);

        // A GitHub source archive wraps everything in a single <repo>-<ref>/
        // dir; flatten to that if it's the only entry.
        $root = $tmpDir;
        $entries = array_values(array_diff(scandir($tmpDir) ?: [], ['.', '..']));
        if (count($entries) === 1 && is_dir($tmpDir.'/'.$entries[0])) {
            $root = $tmpDir.'/'.$entries[0];
        }

        // Replace destination atomically-ish.
        if (is_dir($dest)) {
            Process::timeout(120)->run(['rm', '-rf', $dest]);
        }
        @mkdir(dirname($dest), 0775, true);
        $mv = Process::timeout(120)->run(['bash', '-c', 'mv '.escapeshellarg($root).' '.escapeshellarg($dest)]);
        if ($mv->failed()) {
            // Cross-device fallback: copy then remove.
            Process::timeout(300)->run(['cp', '-a', $root, $dest]);
        }
        Process::timeout(60)->run(['rm', '-rf', $tmpDir]);

        if (! is_dir($dest)) {
            $this->error("Install failed: {$dest} was not created.");

            return self::FAILURE;
        }

        $hasZip = is_file($dest.'/mw_default_content.zip');
        $this->info("Installed template {$targetDir} at {$dest}".($hasZip ? ' (self-contained default content bundled)' : ''));
        $this->line("  Activate on a site:  php artisan microweber:install --template={$targetDir} --default-content=1");

        return self::SUCCESS;
    }

    /**
     * Find the requested template in the packages map. Matches (in order):
     * exact target-dir, exact package short-name, case-insensitive either,
     * then a contains fallback. Returns name/dist_url/target_dir of the latest
     * version, or null.
     *
     * @param  array<string,array<string,mixed>>  $packages
     * @return array{name:string,dist_url:string,target_dir:string}|null
     */
    private function resolvePackage(array $packages, string $name): ?array
    {
        $want = strtolower($name);
        $candidates = [];

        foreach ($packages as $packageName => $versions) {
            $info = $this->versionInfo($packageName, $versions);
            $shortName = strtolower(substr((string) $packageName, strrpos((string) $packageName, '/') !== false
                ? strrpos((string) $packageName, '/') + 1 : 0));
            $targetLower = strtolower($info['target_dir']);

            if ($targetLower === $want || $shortName === $want) {
                return $info; // exact
            }
            if (str_contains($targetLower, $want) || str_contains($shortName, $want)) {
                $candidates[] = $info;
            }
        }

        return $candidates[0] ?? null;
    }

    /**
     * Extract the latest-version dist url + target-dir from a package's
     * version map.
     *
     * @param  array<string,mixed>  $versions
     * @return array{name:string,dist_url:string,target_dir:string}
     */
    private function versionInfo(string $packageName, array $versions): array
    {
        $latest = end($versions) ?: [];
        $shortName = strrpos($packageName, '/') !== false
            ? substr($packageName, strrpos($packageName, '/') + 1)
            : $packageName;

        return [
            'name' => $packageName,
            'dist_url' => (string) ($latest['dist']['url'] ?? ''),
            'target_dir' => (string) ($latest['extra']['target-dir'] ?? ucfirst($shortName)),
        ];
    }

    /**
     * Default path: git clone / pull the per-template repo.
     */
    private function installFromGit(string $name, string $root): int
    {
        $version = trim((string) $this->option('channel')) ?: 'v3';
        $org = (string) $this->option('org');
        $repo = "{$name}-{$version}";
        $url = "https://github.com/{$org}/{$repo}.git";
        $dest = rtrim($root, '/')."/Templates/{$name}";

        if (is_dir($dest)) {
            if (! $this->option('update')) {
                $this->warn("Template already present at {$dest} — pass --update to git pull.");

                return self::SUCCESS;
            }
            $this->info("Updating {$name} (git pull) …");
            $result = Process::path($dest)->timeout(600)->run(['git', 'pull', '--ff-only']);
        } else {
            $this->info("Cloning {$url} → {$dest} …");
            $result = Process::timeout(600)->run(['git', 'clone', '--depth', '1', $url, $dest]);
        }

        if ($result->failed()) {
            $this->error('git failed: '.trim($result->errorOutput()));

            return self::FAILURE;
        }

        // Drop the clone's own .git so the template tree stays a plain
        // drop-in (and doesn't nest a repo inside the MW tree).
        $dotGit = $dest.'/.git';
        if (is_dir($dotGit)) {
            Process::timeout(60)->run(['rm', '-rf', $dotGit]);
        }

        $hasZip = is_file($dest.'/mw_default_content.zip');
        $this->info("Installed template {$name} at {$dest}".($hasZip ? ' (self-contained default content bundled)' : ''));
        $this->line("  Activate on a site:  php artisan microweber:install --template={$name} --default-content=1");

        return self::SUCCESS;
    }
}
