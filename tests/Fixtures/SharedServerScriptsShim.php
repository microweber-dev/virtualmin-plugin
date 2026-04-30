<?php

declare(strict_types=1);

/**
 * Test-only shim for the microweber-packages/shared-server-scripts
 * interfaces. These exist as real classes in the Microweber composer
 * package on production hosts but aren't in this repo's vendor/ —
 * the dashboard uses them only at runtime inside Virtualmin itself.
 *
 * Without this shim PHP's autoloader errors out when a unit test tries
 * to load any class that `implements` one of these interfaces (the
 * resolution happens at class-load time, not use time). The shim is
 * guarded by interface_exists() so when the real package is present
 * the real interface wins and no conflict can happen.
 */

namespace MicroweberPackages\SharedServerScripts\Shell\Adapters {
    if (! interface_exists(IShellExecutor::class)) {
        interface IShellExecutor
        {
            public function executeFile(string $file, array $args): mixed;

            public function executeCommand(array $command, $path, $args): mixed;
        }
    }
}

namespace {
    /**
     * Stub for the `setting()` helper used by
     * MicroweberInstallationService::applyEnvVars(). The real
     * helper comes from a Filament settings package in production
     * (not yet wired in this dashboard); tests drive it through
     * this configurable global state.
     *
     * Tests control the return value via
     * $GLOBALS['__mw_setting_store'][$key].
     */
    if (! function_exists('setting')) {
        function setting(string $key, $default = null)
        {
            $store = $GLOBALS['__mw_setting_store'] ?? [];

            return $store[$key] ?? $default;
        }
    }
}
