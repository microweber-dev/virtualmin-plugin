<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Filament\Clusters\Microweber\Pages\Whitelabel;
use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\MicroweberModuleConnectorsDownloader;
use MicroweberPackages\SharedServerScripts\MicroweberTemplatesDownloader;
use Throwable;

/**
 * Downloads the shared Microweber core, modules and templates into the
 * configured shared-MW tree so per-domain installs can symlink from it.
 *
 * chmod of the shared scripts uses Laravel's Process facade and a
 * base_path() lookup so the job is deploy-location-agnostic. The download pipeline
 * itself (MicroweberDownloader, ModuleConnectorsDownloader,
 * TemplatesDownloader from shared-server-scripts) does not shell out
 * for chmod. If an individual stage fails we log
 * at ERROR and continue so one broken remote doesn't wedge the rest.
 */
class DownloadMicroweber implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Full core + modules + templates download can take a while on a
     * cold cache, so we give the job most of the queue worker's
     * budget before letting the supervisor kill it.
     */
    public int $timeout = 1800;

    public static string $displayName = 'Download Microweber';

    public static string $displayDescription = 'Download Microweber core, modules and templates';

    public const RELEASE_STABLE = 'stable';

    public const RELEASE_DEV = 'dev';

    /**
     * @param  string|null  $releaseSource  'stable' or 'dev'. null = use
     *                                      the value persisted via the Versions Filament page (Setting key
     *                                      `microweber.release_source`); falls back to RELEASE_STABLE if
     *                                      that's also unset. Anything other than 'stable' or 'dev' is
     *                                      coerced to 'stable' so an operator typo can't downgrade a
     *                                      production cluster to dev.
     * @param  string|null  $branch  A git branch to download the core from
     *                               (e.g. 'filament-5') instead of the stable/dev composer channel.
     *                               Non-empty = "branch mode": the core is git-cloned/pulled at that
     *                               branch and `composer install`-ed in place. A branch checkout already
     *                               ships Modules/ and Templates/ in-tree, so the separate module/template
     *                               connector downloads are skipped. null/'' = use $releaseSource.
     * @param  string|null  $repo  Override the git remote to clone from (defaults to
     *                             config('virtualmin.mw_git_repo')). Only consulted in branch mode.
     */
    public function __construct(
        public ?string $releaseSource = null,
        public ?string $branch = null,
        public ?string $repo = null,
    ) {}

    public function handle(): void
    {
        $sharedApp = $this->sharedPath('app');
        $sharedModules = $this->sharedPath('modules');
        $sharedTemplates = $this->sharedPath('templates');

        // Ensure the parent dir exists so the downloaders don't have to.
        $parent = dirname($sharedApp);
        if (! is_dir($parent)) {
            @mkdir($parent, 0755, true);
        }

        $this->chmodShellScripts();

        // Branch mode wins over the stable/dev composer channel: pull the
        // core straight from a git branch (e.g. filament-5) and composer
        // install it in place. A branch checkout is self-contained
        // (core + Modules/ + Templates/ in-tree), so we skip the separate
        // module/template connector downloads and go straight to the
        // per-install fan-out.
        $branch = $this->resolveBranch();
        if ($branch !== '') {
            Log::info("DownloadMicroweber: branch mode = {$branch}");
            $this->downloadBranch($sharedApp, $branch);
            $this->downloadExtraModules($sharedApp);
            $this->reinstallInstallations();

            return;
        }

        $resolvedReleaseSource = $this->resolveReleaseSource();
        Log::info("DownloadMicroweber: release source = {$resolvedReleaseSource}");

        $this->runDownloader(
            label: 'core',
            dest: $sharedApp,
            runner: function ($helper) use ($sharedApp, $resolvedReleaseSource): mixed {
                $downloader = $helper->getMicroweberDownloaderInstance();
                $downloader->setReleaseSource($resolvedReleaseSource);

                return $downloader->download($sharedApp);
            },
        );

        // License key (if any) flows from branding_saas.json's
        // `license_key` field through the composer client's
        // Authorization header. Empty key = free tier (only public
        // packages download); a valid key unlocks premium templates
        // and module connectors.
        $licenseKey = $this->resolveLicenseKey();
        if ($licenseKey !== '') {
            Log::info('DownloadMicroweber: license key present — premium downloads enabled');
        } else {
            Log::info('DownloadMicroweber: no license key — only free packages will download');
        }

        $this->runDownloader(
            label: 'modules',
            dest: $sharedModules,
            runner: function ($helper) use ($sharedModules, $licenseKey): mixed {
                $downloader = new MicroweberModuleConnectorsDownloader;
                $client = $helper->getComposerClientInstance();
                if ($licenseKey !== '') {
                    $client->setLicenses([$licenseKey]);
                }
                $downloader->setComposerClient($client);

                return $downloader->download($sharedModules);
            },
        );

        $this->runDownloader(
            label: 'templates',
            dest: $sharedTemplates,
            runner: function ($helper) use ($sharedTemplates, $licenseKey): mixed {
                $downloader = new MicroweberTemplatesDownloader;
                $client = $helper->getComposerClientInstance();
                if ($licenseKey !== '') {
                    $client->setLicenses([$licenseKey]);
                }
                $downloader->setComposerClient($client);

                return $downloader->download($sharedTemplates);
            },
        );

        $this->downloadExtraModules($sharedApp);

        $this->reinstallInstallations();
    }

    /** Fan the new shared tree into every existing install. */
    protected function reinstallInstallations(): void
    {
        try {
            Artisan::call('microweber:reinstall-installations');
        } catch (Throwable $e) {
            Log::warning('DownloadMicroweber: reinstall-installations failed: '.$e->getMessage());
        }
    }

    /**
     * Resolve the git branch to download, if any. Constructor arg wins;
     * otherwise the operator-set Setting (`microweber.release_branch`);
     * otherwise the config default (`virtualmin.mw_release_branch`,
     * normally empty). An empty result means "not branch mode" — use the
     * stable/dev composer channel instead.
     */
    public function resolveBranch(): string
    {
        $candidate = $this->branch;
        if ($candidate === null || $candidate === '') {
            try {
                $candidate = Setting::get('microweber.release_branch', '');
            } catch (Throwable $e) {
                $candidate = '';
            }
        }
        if ($candidate === null || $candidate === '') {
            $candidate = (string) config('virtualmin.mw_release_branch', '');
        }

        return trim((string) $candidate);
    }

    /**
     * Download the Microweber core from a git branch into $dest and
     * composer-install it in place. Clones on first run, fast-forwards
     * (fetch + hard-reset) on subsequent runs so re-downloading a branch
     * is idempotent. `composer install` failure is logged but non-fatal:
     * a branch checkout commits its public assets, so a vendor-less tree
     * still serves the front-end while the operator fixes composer.
     *
     * The branch name is validated against a conservative ref charset
     * before it ever reaches the shell (Process escapes args anyway, but
     * a fast fail gives a clearer error than a git "unknown revision").
     */
    protected function downloadBranch(string $dest, string $branch): void
    {
        if (preg_match('/^[A-Za-z0-9._\/-]+$/', $branch) !== 1) {
            Log::error("DownloadMicroweber: refusing unsafe branch name '{$branch}'");

            return;
        }

        $repo = $this->repo !== null && $this->repo !== ''
            ? $this->repo
            : (string) config('virtualmin.mw_git_repo', 'https://github.com/microweber/microweber.git');

        $parent = dirname($dest);
        if (! is_dir($parent)) {
            @mkdir($parent, 0755, true);
        }

        if (is_dir($dest.'/.git')) {
            Log::info("DownloadMicroweber: fetching branch {$branch} into existing {$dest}");
            $steps = [
                ['git', '-C', $dest, 'fetch', '--depth', '1', 'origin', $branch],
                ['git', '-C', $dest, 'checkout', '-B', $branch, 'FETCH_HEAD'],
                ['git', '-C', $dest, 'reset', '--hard', 'FETCH_HEAD'],
            ];
        } else {
            Log::info("DownloadMicroweber: cloning {$repo} branch {$branch} → {$dest}");
            $steps = [
                ['git', 'clone', '--depth', '1', '--single-branch', '--branch', $branch, $repo, $dest],
            ];
        }

        foreach ($steps as $step) {
            $result = Process::timeout($this->timeout)->run($step);
            if ($result->failed()) {
                Log::error('DownloadMicroweber: git step failed: '.implode(' ', $step), [
                    'exit' => $result->exitCode(),
                    'stderr' => $result->errorOutput(),
                ]);

                return;
            }
        }

        // Pull PHP dependencies. Committed public assets mean the branch
        // tree already renders; vendor is what `composer install` adds.
        $composer = Process::timeout($this->timeout)->run([
            'composer', 'install', '--no-dev', '--prefer-dist',
            '--no-interaction', '--optimize-autoloader',
            '--working-dir', $dest,
        ]);
        if ($composer->failed()) {
            Log::warning('DownloadMicroweber: composer install failed (non-fatal — committed assets still serve): '
                .$composer->errorOutput());
        }

        $this->buildBranchAssets($dest);

        Log::info("DownloadMicroweber: branch {$branch} ready at {$dest}");
    }

    /**
     * Clone/refresh the configured extra drop-in modules into the shared
     * tree's ExtraModules/ folder. ExtraModules/ is a gitignored scan root
     * (config/microweber.php), so these add-ons survive the branch-mode git
     * hard-reset, and shared-server-scripts symlinks ExtraModules/* into
     * every install — so each site can see and enable them. They are made
     * available only; enabling stays a per-site choice.
     *
     * Idempotent per module: a git checkout is fetch+hard-reset, a fresh
     * one is a shallow clone. Best-effort — one module's failure is logged
     * and the rest continue. `dir` is validated to a single safe path
     * segment (no traversal) and `branch` to a conservative ref charset
     * before either reaches git (Process escapes args anyway; a fast fail
     * gives a clearer error).
     */
    protected function downloadExtraModules(string $dest): void
    {
        $modules = (array) config('virtualmin.extra_modules', []);
        if ($modules === []) {
            return;
        }

        $extraRoot = $dest.'/ExtraModules';
        if (! is_dir($extraRoot) && ! @mkdir($extraRoot, 0755, true) && ! is_dir($extraRoot)) {
            Log::warning("DownloadMicroweber: could not create {$extraRoot} — skipping extra modules");

            return;
        }

        foreach ($modules as $module) {
            $repo = (string) ($module['repo'] ?? '');
            $dir = (string) ($module['dir'] ?? '');
            $branch = trim((string) ($module['branch'] ?? 'main'));
            if ($branch === '') {
                $branch = 'main';
            }

            if ($repo === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,80}$/', $dir) !== 1) {
                Log::warning('DownloadMicroweber: skipping extra module with empty repo or unsafe dir', ['dir' => $dir]);

                continue;
            }
            if (preg_match('/^[A-Za-z0-9._\/-]+$/', $branch) !== 1) {
                Log::warning("DownloadMicroweber: skipping extra module '{$dir}' — unsafe branch '{$branch}'");

                continue;
            }

            $target = $extraRoot.'/'.$dir;
            if (is_dir($target.'/.git')) {
                Log::info("DownloadMicroweber: refreshing extra module '{$dir}' ({$branch}) in {$target}");
                $steps = [
                    ['git', '-C', $target, 'fetch', '--depth', '1', 'origin', $branch],
                    ['git', '-C', $target, 'checkout', '-B', $branch, 'FETCH_HEAD'],
                    ['git', '-C', $target, 'reset', '--hard', 'FETCH_HEAD'],
                ];
            } else {
                // A stale non-git directory would make clone fail; clear it.
                if (is_dir($target)) {
                    Process::timeout($this->timeout)->run(['rm', '-rf', $target]);
                }
                Log::info("DownloadMicroweber: cloning extra module '{$dir}' ({$branch}) → {$target}");
                $steps = [
                    ['git', 'clone', '--depth', '1', '--single-branch', '--branch', $branch, $repo, $target],
                ];
            }

            $ok = true;
            foreach ($steps as $step) {
                $result = Process::timeout($this->timeout)->run($step);
                if ($result->failed()) {
                    Log::warning('DownloadMicroweber: extra module git step failed: '.implode(' ', $step), [
                        'dir' => $dir,
                        'exit' => $result->exitCode(),
                        'stderr' => $result->errorOutput(),
                    ]);
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                Log::info("DownloadMicroweber: extra module '{$dir}' ready at {$target}");
            }
        }
    }

    /**
     * Build the front-end asset tree after a branch clone. Microweber's
     * entire published public/ tree — public/templates/<t>/img (hero +
     * demo images), public/js, public/css, public/modules, public/vendor —
     * is .gitignore'd build OUTPUT, not committed source. A git branch
     * clone therefore ships the Templates/<T>/resources/assets sources but
     * NOT the published copies the content references (e.g.
     * /templates/bootstrap/img/hero.jpg), so without a build the site
     * renders with broken images and unstyled pages. `npm run build`
     * (run-build.js) fans the per-package/template Vite+Webpack builds out
     * and populates public/.
     *
     * Config `virtualmin.mw_branch_build` (default true) gates it, so an
     * operator who ships a prebuilt public/ (or builds out-of-band) can
     * skip it. Best-effort: a failed/absent build is logged, not fatal —
     * the git + composer tree is still in place for a manual build.
     */
    protected function buildBranchAssets(string $dest): void
    {
        if (! (bool) config('virtualmin.mw_branch_build', true)) {
            Log::info('DownloadMicroweber: branch asset build disabled (mw_branch_build=false) — '
                .'public/ assets (templates/img, js, css, vendor) must be prebuilt or the site renders broken images');

            return;
        }
        if (! is_file($dest.'/package.json')) {
            Log::info("DownloadMicroweber: no package.json at {$dest} — skipping asset build");

            return;
        }

        // npm install (the run-build.js orchestrator + its deps) then
        // npm run build (fans out across packages/Modules/Templates).
        foreach ([['npm', 'install'], ['npm', 'run', 'build']] as $step) {
            $result = Process::path($dest)->timeout($this->timeout)->run($step);
            if ($result->failed()) {
                Log::warning('DownloadMicroweber: asset build step failed ('.implode(' ', $step).') — '
                    .'public/ images/js/css may be missing; build manually: '.$result->errorOutput());

                return;
            }
        }

        // npm run build compiles JS/CSS. Template images and other
        // resources/assets are copied into public/templates/<slug> by
        // template:publish. Per-site installs symlink that directory,
        // so it has to be populated here, in the shared tree, before
        // any domain is created.
        $this->publishSharedTemplateAssets($dest);

        Log::info("DownloadMicroweber: branch assets built at {$dest}");
    }

    /**
     * Run `php artisan template:publish <dir>` for every template
     * directory in the shared tree. Best-effort: one template that
     * has nothing to publish does not stop the others. Directory
     * names that are not a safe artisan argument are skipped.
     */
    protected function publishSharedTemplateAssets(string $dest): void
    {
        $templatesDir = $dest.'/Templates';
        if (! is_dir($templatesDir)) {
            Log::info("DownloadMicroweber: no Templates/ at {$dest} — skipping template:publish");

            return;
        }
        if (! is_file($dest.'/artisan')) {
            Log::warning("DownloadMicroweber: no artisan at {$dest} — skipping template:publish");

            return;
        }

        $dirs = glob($templatesDir.'/*', GLOB_ONLYDIR) ?: [];
        sort($dirs);
        if ($dirs === []) {
            Log::info("DownloadMicroweber: Templates/ at {$dest} is empty — skipping template:publish");

            return;
        }

        foreach ($dirs as $dir) {
            $name = basename($dir);
            if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1) {
                Log::warning("DownloadMicroweber: skipping unsafe template directory name '{$name}'");

                continue;
            }

            $result = Process::path($dest)->timeout($this->timeout)->run([
                PHP_BINARY, 'artisan', 'template:publish', $name, '--no-interaction',
            ]);
            if ($result->failed()) {
                Log::warning("DownloadMicroweber: template:publish {$name} failed (non-fatal): "
                    .$result->errorOutput());

                continue;
            }

            Log::info("DownloadMicroweber: template:publish {$name} → {$dest}/public/templates");
        }
    }

    /**
     * Read the license key from `branding_saas.json` (the Whitelabel
     * page's structured `license_key` field). The composer client
     * sends this as a Base64-encoded `Authorization: Basic` header
     * to MW's package server, which then returns premium templates
     * and module connectors instead of just the free tier.
     *
     * Returns '' if no branding file exists, the file is unparseable,
     * or no `license_key` is set. Empty key just degrades to the
     * free tier — never throws.
     */
    public function resolveLicenseKey(): string
    {
        try {
            $raw = Whitelabel::readBrandingJson();
            $decoded = Whitelabel::tryDecode($raw) ?? [];

            return trim((string) ($decoded['license_key'] ?? ''));
        } catch (Throwable $e) {
            Log::warning('DownloadMicroweber: license key resolution failed: '.$e->getMessage());

            return '';
        }
    }

    /**
     * Resolve which release channel to download from. Constructor arg
     * wins; otherwise read the operator-set Setting; otherwise stable.
     * Anything other than 'stable' or 'dev' is coerced to 'stable' so
     * an operator typo can't downgrade prod to a dev build.
     */
    public function resolveReleaseSource(): string
    {
        $candidate = $this->releaseSource;
        if ($candidate === null || $candidate === '') {
            try {
                $candidate = Setting::get('microweber.release_source', self::RELEASE_STABLE);
            } catch (Throwable $e) {
                // Pre-migration / DB offline — fall back to stable.
                $candidate = self::RELEASE_STABLE;
            }
        }

        return in_array($candidate, [self::RELEASE_STABLE, self::RELEASE_DEV], true)
            ? $candidate
            : self::RELEASE_STABLE;
    }

    /**
     * Chmod +x on shared-server-scripts shell scripts so MicroweberInstaller
     * can invoke them directly. Looks up the vendor path via base_path()
     * so the job works regardless of where the dashboard is deployed.
     */
    protected function chmodShellScripts(): void
    {
        $scriptsDir = base_path('vendor/microweber-packages/shared-server-scripts/shell-scripts');

        if (! is_dir($scriptsDir)) {
            Log::info("DownloadMicroweber: shell-scripts dir not present at {$scriptsDir}, skipping chmod");

            return;
        }

        $scripts = glob($scriptsDir.'/*') ?: [];
        if ($scripts === []) {
            return;
        }

        $result = Process::timeout(30)->run(['chmod', '+x', ...$scripts]);
        if ($result->failed()) {
            Log::warning(
                "DownloadMicroweber: chmod +x failed (exit {$result->exitCode()}): "
                .$result->errorOutput()
            );
        }
    }

    /**
     * Resolve a shared-microweber sub-path, preferring the Microweber-
     * specific config keys when they exist (so a later MW integration
     * can relocate things) and falling back to subdirs of the
     * dashboard's own virtualmin.shared_mw_path.
     */
    protected function sharedPath(string $kind): string
    {
        $mwKey = match ($kind) {
            'app' => 'microweber.sharedPaths.app',
            'modules' => 'microweber.sharedPaths.modules',
            'templates' => 'microweber.sharedPaths.templates',
        };

        $configured = config($mwKey);
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $base = rtrim((string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest'), '/');

        return match ($kind) {
            'app' => $base,
            'modules' => $base.'/Modules',
            'templates' => $base.'/Templates',
        };
    }

    /**
     * Instantiate the Composer client helper lazily. The class may be
     * absent when the package is not installed; callers get null
     * instead of a hard crash.
     */
    protected function getComposerClientHelper(): ?object
    {
        $candidates = [
            '\\App\\Microweber\\MicroweberComposerClientHelper',
            '\\Modules\\Microweber\\MicroweberComposerClientHelper',
        ];

        foreach ($candidates as $class) {
            if (class_exists($class)) {
                /** @var object $helper */
                $helper = new $class;
                if (method_exists($helper, 'getComposerClientInstance')) {
                    $helper->getComposerClientInstance()->prepareHeaders();
                }

                return $helper;
            }
        }

        Log::warning('DownloadMicroweber: no MicroweberComposerClientHelper available');

        return null;
    }

    /**
     * Run a downloader stage and log a success/failure line without
     * letting it throw — Microweber's downloaders occasionally trip on
     * upstream mirrors going away, and we want the other stages to
     * still run.
     */
    protected function runDownloader(string $label, string $dest, callable $runner): void
    {
        $helper = $this->getComposerClientHelper();
        if ($helper === null) {
            return;
        }

        try {
            $status = $runner($helper);
            Log::info("DownloadMicroweber: {$label} → {$dest} OK", [
                'status' => $status,
            ]);
        } catch (Throwable $e) {
            Log::error("DownloadMicroweber: {$label} → {$dest} failed: ".$e->getMessage());
        }
    }
}
