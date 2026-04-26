<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Filament\Clusters\Microweber\Pages\Settings as SettingsPage;
use App\Filament\Clusters\Microweber\Pages\Whitelabel;
use App\Jobs\ApplyEnvVarsToWebsites;
use App\Jobs\ApplyWhitelabelToWebsites;
use App\Jobs\ApplyWhmcsConnectorToWebsites;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * REST API surface for the operator-facing Microweber Filament
 * pages added in phy01 / phy02 / phy03 / 0431a4.
 *
 * Three resources, each with read + write endpoints:
 *
 *   /api/microweber/settings        — defaults consumed by the
 *                                     install pipeline (install_type,
 *                                     db_driver, language). Backed by
 *                                     the same `microweber_settings`
 *                                     table the Settings Filament page
 *                                     writes; the
 *                                     `MicroweberSettingsServiceProvider`
 *                                     merges them into config() at boot.
 *
 *   /api/microweber/whitelabel      — branding_saas.json that gets
 *                                     symlinked into every install.
 *                                     POST also dispatches the apply
 *                                     job so the JSON change is fanned
 *                                     out to /home/<user>/microweber/
 *                                     storage/branding_saas.json on
 *                                     every install.
 *
 *   /api/microweber/env-vars        — cluster-wide KEY=VALUE pairs
 *                                     that get rewritten into every
 *                                     install's .env between
 *                                     `### MW_ENV_VARS_APPLY ###`
 *                                     markers.
 *
 * Each POST returns the canonical envelope `{status: ok, …}` and
 * dispatches the relevant fan-out job. Each GET returns the current
 * persisted value (NOT what's necessarily on disk for whitelabel —
 * since the JSON file is the source of truth, GET reads the file).
 *
 * Same auth as the rest of /api/* — `ApiKeyMiddleware` requires
 * X-Api-Key + X-Api-Secret headers (see the middleware group in
 * routes/api.php).
 */
class MicroweberSettingsController extends ApiController
{
    // ----------------------------------------------------------------
    // Settings (defaults that consumers read via config('virtualmin.*'))
    // ----------------------------------------------------------------

    public function showSettings(): JsonResponse
    {
        return $this->ok('Settings found', [
            'settings' => [
                'default_install_type' => Setting::get(
                    'default_install_type',
                    (string) config('virtualmin.default_install_type'),
                ),
                'default_db_driver' => Setting::get(
                    'default_db_driver',
                    (string) config('virtualmin.default_db_driver'),
                ),
                'default_language' => Setting::get(
                    'default_language',
                    (string) config('virtualmin.default_language'),
                ),
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'default_install_type' => ['nullable', 'string', 'in:' . implode(',', SettingsPage::INSTALL_TYPES)],
            'default_db_driver'    => ['nullable', 'string', 'in:' . implode(',', SettingsPage::DB_DRIVERS)],
            'default_language'     => ['nullable', 'string', 'in:' . implode(',', SettingsPage::LANGUAGES)],
        ]);
        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        $changed = [];
        foreach (['default_install_type', 'default_db_driver', 'default_language'] as $key) {
            if ($request->has($key)) {
                Setting::set($key, (string) $request->input($key));
                config(["virtualmin.{$key}" => (string) $request->input($key)]);
                $changed[] = $key;
            }
        }

        if ($changed === []) {
            return $this->error('No settings supplied (allowed: default_install_type, default_db_driver, default_language)', 400);
        }

        return $this->ok('Settings updated', ['changed' => $changed]);
    }

    // ----------------------------------------------------------------
    // Whitelabel (branding_saas.json source of truth)
    // ----------------------------------------------------------------

    public function showWhitelabel(): JsonResponse
    {
        $raw     = Whitelabel::readBrandingJson();
        $decoded = Whitelabel::tryDecode($raw) ?? [];

        return $this->ok('Whitelabel found', [
            'path'     => Whitelabel::brandingPath(),
            'branding' => $decoded,
            'raw'      => $raw,
        ]);
    }

    public function updateWhitelabel(Request $request): JsonResponse
    {
        // Two ways to send the new branding:
        //   1. `branding`: a JSON object (preferred, structured)
        //   2. `raw`:      the entire branding_saas.json as a string
        // If both are sent, `branding` wins — same precedence as the
        // Filament page's structured-fields-over-textarea behaviour.
        $v = Validator::make($request->all(), [
            'branding' => ['nullable', 'array'],
            'raw'      => ['nullable', 'string'],
        ]);
        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        $merged = [];
        if ($request->filled('raw')) {
            $decoded = Whitelabel::tryDecode((string) $request->input('raw'));
            if ($decoded === null) {
                return $this->error('Invalid raw JSON: ' . json_last_error_msg(), 422);
            }
            $merged = $decoded;
        }
        if ($request->has('branding') && is_array($request->input('branding'))) {
            $merged = array_merge($merged, $request->input('branding'));
        }

        if ($merged === [] && !$request->has('branding') && !$request->has('raw')) {
            return $this->error('No branding supplied (provide `branding` object or `raw` JSON string)', 400);
        }

        $encoded = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return $this->error('Failed to encode JSON: ' . json_last_error_msg(), 500);
        }

        try {
            Whitelabel::writeBrandingJsonAtomic($encoded);
        } catch (Throwable $e) {
            return $this->error('Failed to write branding_saas.json: ' . $e->getMessage(), 500);
        }

        ApplyWhitelabelToWebsites::dispatch();

        return $this->ok('Whitelabel updated and apply queued', [
            'path'     => Whitelabel::brandingPath(),
            'branding' => $merged,
        ]);
    }

    // ----------------------------------------------------------------
    // Env vars (cluster-wide KEY=VALUE applied to every install's .env)
    // ----------------------------------------------------------------

    public function showEnvVars(): JsonResponse
    {
        $raw    = Setting::get('microweber.env_vars', '') ?? '';
        $parsed = ApplyEnvVarsToWebsites::parseTextarea($raw);

        return $this->ok('Env vars found', [
            'raw'    => $raw,
            'parsed' => $parsed,
        ]);
    }

    public function updateEnvVars(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'env_vars'      => ['nullable', 'array'],
            'env_vars_raw'  => ['nullable', 'string'],
            'apply'         => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        // Build textarea from either form (object preferred for
        // structured callers; raw textarea for ops piping a heredoc).
        if (is_array($request->input('env_vars'))) {
            $lines = [];
            foreach ($request->input('env_vars') as $k => $v2) {
                $lines[] = trim((string) $k) . '=' . trim((string) $v2);
            }
            $textarea = implode("\n", $lines);
        } elseif ($request->filled('env_vars_raw')) {
            $textarea = (string) $request->input('env_vars_raw');
        } else {
            return $this->error('No env_vars supplied (provide `env_vars` object or `env_vars_raw` string)', 400);
        }

        Setting::set('microweber.env_vars', $textarea);

        $parsed = ApplyEnvVarsToWebsites::parseTextarea($textarea);

        $apply = filter_var($request->input('apply', true), FILTER_VALIDATE_BOOLEAN);
        if ($apply && $parsed !== []) {
            ApplyEnvVarsToWebsites::dispatch();
        }

        return $this->ok('Env vars updated' . ($apply && $parsed !== [] ? ' and apply queued' : ''), [
            'parsed'      => $parsed,
            'apply_queued' => $apply && $parsed !== [],
        ]);
    }

    // ----------------------------------------------------------------
    // WHMCS / SaaS connector (per-install settings.json under
    // userfiles/modules/whmcs-connector/)
    // ----------------------------------------------------------------

    public function showWhmcsConnector(): JsonResponse
    {
        return $this->ok('WHMCS connector found', [
            'whmcs_url' => Setting::get(ApplyWhmcsConnectorToWebsites::SETTING_KEY, '') ?? '',
        ]);
    }

    public function updateWhmcsConnector(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'whmcs_url' => ['required', 'string', 'max:500', 'url'],
            'apply'     => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        $url = trim((string) $request->input('whmcs_url'));
        Setting::set(ApplyWhmcsConnectorToWebsites::SETTING_KEY, $url);

        $apply = filter_var($request->input('apply', true), FILTER_VALIDATE_BOOLEAN);
        if ($apply) {
            ApplyWhmcsConnectorToWebsites::dispatch();
        }

        return $this->ok('WHMCS connector updated' . ($apply ? ' and apply queued' : ''), [
            'whmcs_url'    => $url,
            'apply_queued' => $apply,
        ]);
    }
}
