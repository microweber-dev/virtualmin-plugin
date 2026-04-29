<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MicroweberInstallation;

/**
 * Reads the running Microweber version of one installation off
 * disk + compares it to the shared-tree version.
 *
 * Why on-disk and not from the install row: the `app_version`
 * column on `microweber_installations` is set when the row is
 * first created and isn't kept in sync afterwards. The truth
 * lives in `<install_path>/version.txt` — that's what
 * `microweber:reinstall-installations` and the upstream
 * MicroweberInstaller both stamp.
 *
 * Detection covers two file layouts MW has shipped over time:
 *   - `<install>/version.txt`         (MW 2.x, current)
 *   - `<install>/src/version.txt`     (older MW 1.x layout)
 *   - `<install>/VERSION`             (very-old fallback)
 *
 * Returns null if none of the candidates exist (fresh / partial
 * install) — callers render that as "—" rather than a stale
 * `app_version` column value.
 */
class InstallationVersion
{
    private const VERSION_FILE_CANDIDATES = [
        'version.txt',
        'src/version.txt',
        'VERSION',
    ];

    /** @var array<string, string|null> in-process cache keyed by abs path */
    private static array $cache = [];

    /**
     * Read the per-installation MW version. Cheap — caches the
     * result for the request lifetime so repeated reads from the
     * same Filament render only stat once.
     */
    public static function read(MicroweberInstallation $installation): ?string
    {
        $base = self::base($installation);
        if ($base === '') {
            return null;
        }
        if (array_key_exists($base, self::$cache)) {
            return self::$cache[$base];
        }

        foreach (self::VERSION_FILE_CANDIDATES as $candidate) {
            $f = $base . '/' . $candidate;
            if (is_file($f) && is_readable($f)) {
                $raw = (string) @file_get_contents($f);
                $version = trim($raw);
                if ($version !== '') {
                    return self::$cache[$base] = $version;
                }
            }
        }

        return self::$cache[$base] = null;
    }

    /** Read the version of the shared MW tree under config('virtualmin.shared_mw_path'). */
    public static function readShared(): ?string
    {
        $shared = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');
        if ($shared === '') {
            return null;
        }
        if (array_key_exists($shared, self::$cache)) {
            return self::$cache[$shared];
        }
        foreach (self::VERSION_FILE_CANDIDATES as $candidate) {
            $f = $shared . '/' . $candidate;
            if (is_file($f) && is_readable($f)) {
                $version = trim((string) @file_get_contents($f));
                if ($version !== '') {
                    return self::$cache[$shared] = $version;
                }
            }
        }
        return self::$cache[$shared] = null;
    }

    /**
     * True when the installation reports an older version than the
     * shared tree. Compares as strings via `version_compare()` so
     * `2.0.20 < 2.1.0 < 2.10.0` orders correctly. Returns false
     * when either side is null (no comparison possible — defaults
     * to "no upgrade available" to avoid spurious "update" prompts).
     */
    public static function hasUpdateAvailable(MicroweberInstallation $installation): bool
    {
        $local  = self::read($installation);
        $shared = self::readShared();
        if ($local === null || $shared === null) {
            return false;
        }
        return version_compare($local, $shared, '<');
    }

    /** Reset the in-process cache. Used by tests; rarely needed in app code. */
    public static function clearCache(): void
    {
        self::$cache = [];
    }

    private static function base(MicroweberInstallation $installation): string
    {
        $path = (string) ($installation->installation_path ?: $installation->home_directory);
        return rtrim($path, '/');
    }
}
