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
 * Ported from PhyrePanel's Modules\Microweber\Jobs\DownloadMicroweber.
 * The single shell-out in the old job was:
 *
 *   ShellApi::exec('chmod +x ' . $phyreVendorShellScriptsPath . '/*')
 *
 * pointing at a hard-coded /usr/local/phyre/... path. That call is
 * replaced here with Laravel's Process facade and a base_path()-derived
 * lookup so the job is deploy-location-agnostic. The download pipeline
 * itself (MicroweberDownloader, ModuleConnectorsDownloader,
 * TemplatesDownloader from shared-server-scripts) does not use ShellApi
 * and is carried over unchanged. If an individual stage fails we log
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
     */
    public function __construct(public ?string $releaseSource = null) {}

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

        // Fan the new shared tree into every existing install.
        try {
            Artisan::call('microweber:reinstall-installations');
        } catch (Throwable $e) {
            Log::warning('DownloadMicroweber: reinstall-installations failed: '.$e->getMessage());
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
     * Instantiate the Microweber Composer client helper lazily. The
     * class lives in the PhyrePanel-era module tree and may not exist
     * in every deployment yet; callers get a null back instead of a
     * hard crash if that's the case.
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
