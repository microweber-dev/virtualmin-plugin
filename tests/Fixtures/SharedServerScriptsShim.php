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
    if (!interface_exists(IShellExecutor::class)) {
        interface IShellExecutor
        {
            public function executeFile(string $file, array $args): mixed;

            public function executeCommand(array $command, $path, $args): mixed;
        }
    }
}

namespace MicroweberPackages\SharedServerScripts {
    /**
     * Stub for MicroweberWhitelabelWebsiteApply. Records each setter
     * call and the apply() invocation in static buffers so tests can
     * assert the service/command code calls the real package's API
     * correctly without that package being in vendor/. Reset via
     * ::reset() between tests. Configure ::$throwOnApply to exercise
     * the catch branch.
     */
    if (!class_exists(MicroweberWhitelabelWebsiteApply::class)) {
        class MicroweberWhitelabelWebsiteApply
        {
            public static array $calls = [];
            public static ?\Throwable $throwOnApply = null;

            public static function reset(): void
            {
                self::$calls = [];
                self::$throwOnApply = null;
            }

            public function setWebPath(string $path): void
            {
                self::$calls[] = ['setWebPath', $path];
            }

            public function setSharedPath(string $path): void
            {
                self::$calls[] = ['setSharedPath', $path];
            }

            public function apply(): void
            {
                self::$calls[] = ['apply'];
                if (self::$throwOnApply !== null) {
                    throw self::$throwOnApply;
                }
            }
        }
    }

    /**
     * Stub for MicroweberEnvFileWebsiteApply. Same recording pattern
     * as MicroweberWhitelabelWebsiteApply but for the .env writer.
     */
    if (!class_exists(MicroweberEnvFileWebsiteApply::class)) {
        class MicroweberEnvFileWebsiteApply
        {
            public static array $calls = [];
            public static ?\Throwable $throwOnApply = null;

            public static function reset(): void
            {
                self::$calls = [];
                self::$throwOnApply = null;
            }

            public function setWebPath(string $path): void
            {
                self::$calls[] = ['setWebPath', $path];
            }

            public function applyEnvVars(array $envVars): void
            {
                self::$calls[] = ['applyEnvVars', $envVars];
                if (self::$throwOnApply !== null) {
                    throw self::$throwOnApply;
                }
            }
        }
    }
}

namespace {
    /**
     * Stub for the `setting()` helper used by
     * MicroweberInstallationService::applyEnvVars(). The real
     * helper comes from a Filament settings package in production;
     * tests drive it through this configurable global state.
     *
     * Tests control the return value via
     * $GLOBALS['__mw_setting_store'][$key].
     */
    if (!function_exists('setting')) {
        function setting(string $key, $default = null)
        {
            $store = $GLOBALS['__mw_setting_store'] ?? [];
            return $store[$key] ?? $default;
        }
    }
}
