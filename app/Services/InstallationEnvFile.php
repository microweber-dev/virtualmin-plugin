<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MicroweberInstallation;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Reads + writes a per-domain Microweber `.env` file from the
 * dashboard. The dashboard runs as `www-data` (PHP-FPM pool uid)
 * under nginx-on-:8443; the per-domain `.env` lives at
 * `/home/<user>/microweber/.env` and is owned by `<user>:<user>`.
 *
 * Read path: best-effort `file_get_contents`. Returns `''` if the
 * file doesn't exist yet (MW hasn't been through its setup wizard,
 * or the operator deleted it manually).
 *
 * Write path is more involved because of two constraints:
 *
 * 1. **Ownership.** A direct write from the dashboard user would
 *    leave the file owned by `www-data`, which breaks the
 *    domain-user-runs-php-via-fcgid model. Workaround: write to a
 *    `.tmp` file in the same directory, then `sudo mv` it into
 *    place with `chown` to the domain user. The dashboard's
 *    sudoers config is permissive enough that root commands work
 *    (the dashboard already runs root-equivalent operations like
 *    `virtualmin create-domain`).
 *
 * 2. **Atomicity.** A half-written `.env` would break the running
 *    site mid-PATCH. The temp-file-then-rename pattern guarantees
 *    the running process either sees the old file or the new
 *    file, never a partial one — `rename(2)` is atomic on the
 *    same filesystem.
 *
 * Throws RuntimeException on permission/IO failure so the caller
 * (Filament action) can surface a clear error notification rather
 * than silently swallowing it.
 */
class InstallationEnvFile
{
    /** Read the on-disk .env, or '' if absent. */
    public static function read(MicroweberInstallation $installation): string
    {
        $path = self::path($installation);
        if (!is_file($path)) {
            return '';
        }
        // is_readable check: we run as www-data and the file is
        // typically `chmod 644` so this works, but bail with a
        // clear error if the operator tightened it manually.
        if (!is_readable($path)) {
            throw new RuntimeException("Cannot read {$path} (permission denied — file is "
                . (function_exists('posix_getpwuid') && file_exists($path)
                    ? posix_getpwuid(fileowner($path))['name'] ?? 'unknown'
                    : 'unknown') . '-owned)');
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Failed to read {$path}");
        }
        return $contents;
    }

    /**
     * Atomically write `$contents` to the install's .env file,
     * preserving (or restoring) `<user>:<user>` ownership and
     * 0644 mode.
     */
    public static function write(MicroweberInstallation $installation, string $contents): void
    {
        $path = self::path($installation);
        $dir  = dirname($path);
        $user = $installation->system_username;

        if (!is_dir($dir)) {
            throw new RuntimeException("Install directory missing: {$dir}");
        }
        if ($user === '' || $user === null) {
            throw new RuntimeException('Installation has no system_username on record');
        }

        // Same dir so rename(2) stays atomic (on the same filesystem).
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));

        // Step 1: write the temp file as the dashboard user.
        if (@file_put_contents($tmp, $contents) === false) {
            throw new RuntimeException("Failed to write temp file: {$tmp}");
        }

        // Step 2: hand it over to the domain user + correct mode + atomic
        // rename. Single sudo invocation so a partial failure leaves the
        // tmp file behind for inspection rather than half-applied state.
        $cmd = sprintf(
            'sudo chown %s:%s %s && sudo chmod 644 %s && sudo mv -f %s %s',
            escapeshellarg($user),
            escapeshellarg($user),
            escapeshellarg($tmp),
            escapeshellarg($tmp),
            escapeshellarg($tmp),
            escapeshellarg($path),
        );

        $proc = Process::fromShellCommandline($cmd);
        $proc->setTimeout(30);
        $proc->run();

        if (!$proc->isSuccessful()) {
            @unlink($tmp);
            throw new RuntimeException(
                "Failed to install .env (chown/mv): " . trim($proc->getErrorOutput() ?: $proc->getOutput())
            );
        }
    }

    /**
     * Resolve the absolute path of the .env for one installation.
     * Uses `installation_path` if recorded (post-2026-04-20 rows
     * always have it), otherwise derives from `home_directory`.
     */
    public static function path(MicroweberInstallation $installation): string
    {
        $base = (string) ($installation->installation_path
            ?: rtrim((string) $installation->home_directory, '/') . '/microweber');
        return $base . '/.env';
    }
}
