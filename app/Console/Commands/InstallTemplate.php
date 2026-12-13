<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

/**
 * Install a Microweber template from its per-template GitHub repo
 * (github.com/microweber-templates/<Name>-v3) into a Microweber tree.
 *
 * Each <Name>-v3 repo is a self-contained `microweber-template` composer
 * package: template code + default-content media bundled inside
 * `mw_default_content.zip` (restored locally on install — no external
 * media dependency). This command is the git-clone install path; the
 * composer path (the stated future default) is the same package via
 *
 *     composer require microweber-templates/<name>
 *
 * which the microweber-composer-installers plugin places in
 * `Templates/{target_dir}/` — the same destination this command clones to,
 * so the two paths are interchangeable.
 *
 * The clone target is `<root>/Templates/<Name>` (default root =
 * config('virtualmin.shared_mw_path')). Microweber's installer resolves
 * `--template=<Name>` across the template roots and TemplateInstaller
 * finds `Templates/<Name>/mw_default_content.zip` there.
 */
class InstallTemplate extends Command
{
    protected $signature = 'microweber:install-template
                            {name : Template name, e.g. Events (repo <Name>-v3)}
                            {--root= : Microweber root to install into (default: config virtualmin.shared_mw_path)}
                            {--channel=v3 : Repo suffix (default v3 → <Name>-v3)}
                            {--org=microweber-templates : GitHub org}
                            {--update : git pull if the template is already present}';

    protected $description = 'Install a Microweber template from its github.com/microweber-templates/<Name>-v3 repo';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        if (preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1) {
            $this->error("Invalid template name: {$name}");

            return self::FAILURE;
        }

        $root = (string) ($this->option('root')
            ?: config('virtualmin.shared_mw_path', '/usr/share/microweber/latest'));
        $version = trim((string) $this->option('channel')) ?: 'v3';
        $org = (string) $this->option('org');
        $repo = "{$name}-{$version}";
        $url = "https://github.com/{$org}/{$repo}.git";
        $dest = rtrim($root, '/')."/Templates/{$name}";

        if (! is_dir($root.'/Templates')) {
            $this->error("Not a Microweber root (no Templates/): {$root}");

            return self::FAILURE;
        }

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
