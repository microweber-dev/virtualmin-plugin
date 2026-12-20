<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\ApplyEnvVarsToWebsites;
use App\Models\MicroweberInstallation;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\MicroweberEnvFileWebsiteApply;
use MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply;
use Throwable;

/**
 * Orchestrates per-domain Microweber installation lifecycle. Called from
 * the webhook controller after the Virtualmin Perl plugin reports a
 * domain event, so every public method receives the already-validated
 * triple (domain, unix user, home directory) plus any extras the
 * plugin put in the JSON payload (install_path, install_type,
 * db_driver, language, template, php_binary).
 *
 * Design notes:
 *
 * - The Virtualmin plugin IS the install authority. By the time this
 *   service sees an `installed` webhook, `install-microweber.sh` has
 *   already laid out the Microweber tree on disk, wired the
 *   public_html symlink, and set ownership. This service's job is to
 *   *record* the install in the dashboard DB and apply any
 *   dashboard-side customizations (whitelabel + env vars) — NOT to
 *   re-install. Re-installing would race the plugin's work and
 *   double-provision MySQL.
 * - Runs as root. We never shell out as another user manually; any
 *   per-domain commands go through `sudo -u <domain-user>` so file
 *   ownership stays with the domain.
 * - Non-fatal errors are logged and swallowed. The dashboard mirrors
 *   state — if a single MW customization fails, Virtualmin's own
 *   domain record is still the source of truth and we don't want one
 *   broken apply step to prevent webhook acknowledgement.
 */
class MicroweberInstallationService
{
    public function __construct(
        protected VirtualminCliService $virtualmin,
    ) {}

    /**
     * Called on `installed` webhook events. The Virtualmin plugin
     * has already installed Microweber on disk; we upsert the
     * corresponding dashboard row and apply whitelabel + env
     * customizations.
     *
     * @param  array<string, mixed>  $extras  Caller-supplied fields
     *                                        (install_path, install_type, db_driver, language, template,
     *                                        php_binary). Everything else in the webhook JSON is ignored.
     */
    public function onDomainCreated(string $domain, string $user, string $home, array $extras = []): void
    {
        $installPath = (string) ($extras['install_path'] ?? ($home.'/microweber'));
        $installType = (string) ($extras['install_type']
            ?? config('virtualmin.default_install_type', 'symlink'));
        $dbDriver = (string) ($extras['db_driver']
            ?? config('virtualmin.default_db_driver', 'sqlite'));
        $language = (string) ($extras['language']
            ?? config('virtualmin.default_language', 'en'));
        $appVersion = (string) ($extras['app_version'] ?? 'latest');
        $template = isset($extras['template']) && $extras['template'] !== ''
            ? (string) $extras['template']
            : null;

        $attributes = [
            'system_username' => $user,
            'home_directory' => $home,
            'installation_path' => $installPath,
            'app_version' => $appVersion,
            'installation_type' => $installType,
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ];
        if ($template !== null) {
            $attributes['template'] = $template;
        }
        // The webhook and the Installations "Create" action both pass
        // db_driver. There is no db_driver column; db_engine is the
        // stored field. Only an explicit extra is written, so a payload
        // that omits it does not overwrite a driver already on the row.
        if (array_key_exists('db_driver', $extras) && $extras['db_driver'] !== null && $extras['db_driver'] !== '') {
            $attributes['db_engine'] = (string) $extras['db_driver'];
        }

        // Upsert — the operator can re-fire an install webhook
        // (disable + re-enable the feature) without duplicating rows.
        // `language` isn't a persisted column; it's carried through
        // the log line below for ops visibility.
        $installation = MicroweberInstallation::updateOrCreate(
            ['domain_name' => $domain],
            $attributes,
        );

        $sharedPath = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');
        $this->applyWhitelabel($installPath, $sharedPath);
        $this->applyEnvVars($installation);

        Log::info("Microweber installation recorded for {$domain}", [
            'install_path' => $installPath,
            'install_type' => $installType,
            'db_driver' => $dbDriver,
            'language' => $language,
            'template' => $template,
            'installation' => $installation->id,
            'was_recently' => $installation->wasRecentlyCreated ? 'created' : 'updated',
        ]);
    }

    /**
     * Called on `deleted` webhook events. Virtualmin has already removed
     * the virtual server and its home directory by the time we get
     * here, so we only reconcile our own record.
     */
    public function onDomainDeleted(string $domain): void
    {
        $removed = MicroweberInstallation::query()
            ->where('domain_name', $domain)
            ->delete();

        Log::info("Microweber installation records removed for {$domain}", [
            'rows' => $removed,
        ]);
    }

    /**
     * Called on `modified` webhook events. Flushes the per-domain cache
     * so that any MW setting change surfaces on the next request.
     */
    public function onDomainModified(string $domain, string $user, string $home): void
    {
        $installation = MicroweberInstallation::query()
            ->where('domain_name', $domain)
            ->first();

        if ($installation === null) {
            return;
        }

        $artisan = $installation->installation_path.'/artisan';
        if (! is_file($artisan)) {
            Log::warning("Cache clear skipped for {$domain} — {$artisan} not found");

            return;
        }

        $result = Process::timeout(60)->run([
            'sudo', '-u', $user, '-H', 'php', $artisan, 'cache:clear',
        ]);

        if ($result->failed()) {
            Log::warning("Cache clear failed for {$domain}", [
                'exit' => $result->exitCode(),
                'stderr' => $result->errorOutput(),
            ]);

            return;
        }

        Log::info("Microweber cache cleared for {$domain}");
    }

    // ================================================================
    // Helpers
    // ================================================================

    protected function applyWhitelabel(string $installPath, string $sharedPath): void
    {
        try {
            $apply = $this->makeWhitelabelApplier();
            $apply->setWebPath($installPath);
            $apply->setSharedPath($sharedPath);
            $apply->apply();
        } catch (Throwable $e) {
            Log::warning('Whitelabel apply failed: '.$e->getMessage());
        }
    }

    protected function applyEnvVars(MicroweberInstallation $installation): void
    {
        try {
            // Source of truth post-phy03: the Setting row written by
            // the Microweber → Global Env Vars Filament page. Falls
            // back to the legacy `setting('microweber.env_vars')`
            // helper if it happens to be present (PhyrePanel days);
            // returns early if neither is set.
            // Storage key matches `Filament\…\Pages\EnvVars::SETTING_KEY`.
            $textarea = Setting::get('microweber.env_vars', '') ?? '';
            if ($textarea === '' && function_exists('setting')) {
                $legacy = setting('microweber.env_vars');
                if (is_array($legacy) && ! empty($legacy['custom_env'])) {
                    $textarea = (string) $legacy['custom_env'];
                }
            }

            $envVars = ApplyEnvVarsToWebsites::parseTextarea($textarea);
            if ($envVars === []) {
                return;
            }

            $envApply = $this->makeEnvFileApplier();
            $envApply->setWebPath($installation->installation_path);
            $envApply->applyEnvVars($envVars);
        } catch (Throwable $e) {
            Log::warning('Env vars apply failed: '.$e->getMessage());
        }
    }

    /**
     * Factory seam for the shared-server-scripts whitelabel applier.
     * Tests override this to inject a Mockery double — the real class
     * is constructed via `new` because that's how the upstream package
     * is shaped (no container binding, no constructor args).
     */
    protected function makeWhitelabelApplier(): MicroweberWhitelabelWebsiteApply
    {
        return new MicroweberWhitelabelWebsiteApply;
    }

    /** Same factory seam for the env-file applier. */
    protected function makeEnvFileApplier(): MicroweberEnvFileWebsiteApply
    {
        return new MicroweberEnvFileWebsiteApply;
    }
}
