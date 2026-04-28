<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MicroweberInstallation;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Generic per-installation file browser + editor.
 *
 * Generalises the .env-only InstallationEnvFile service (added in
 * fil02) so operators can list directories, read text files, and
 * write text files anywhere under one install's tree — not just
 * `.env`.
 *
 * Sandboxed to the install root: every public method checks the
 * resolved real path is still inside `$installation->installation_path`
 * (or under `$installation->home_directory` as a wider fallback
 * for installs that pre-date the column). A path-traversal attempt
 * via `..`, an absolute path, or a symlink that escapes the root
 * throws a `RuntimeException` so the caller (Filament page) shows
 * a clear error notification rather than serving an unrelated
 * file.
 *
 * Write path matches InstallationEnvFile's contract:
 *   - tmp file in same dir → sudo chown → sudo chmod 644 → sudo mv
 *   - rename(2) on same filesystem is atomic, so the running site
 *     never sees a half-written file
 *   - per-install ownership preserved (`<user>:<user>`)
 *
 * What this service deliberately does NOT do:
 *   - binary file editing (caller checks `isLikelyText` first)
 *   - directory create/delete/rename (out of scope for "edit
 *     existing config files" — operators wanting that should use
 *     virtualmin's File Manager or shell)
 *   - file delete (same reason — single-purpose editor only)
 */
class InstallationFileBrowser
{
    /** Default file size cap for read — refuse to load anything larger. */
    public const MAX_READ_BYTES = 1_048_576; // 1 MiB

    /** Likely-text MIME prefixes. Anything else is treated as binary. */
    private const TEXT_MIME_PREFIXES = [
        'text/',
        'application/json',
        'application/xml',
        'application/javascript',
        'application/x-yaml',
        'application/x-sh',
        'application/x-php',
        'application/x-empty',  // finfo for tiny/empty files
    ];

    /**
     * List one directory's contents.
     *
     * @return array<int, array{name: string, type: 'dir'|'file'|'link', size: int, modified: int}>
     */
    public static function listDir(MicroweberInstallation $installation, string $relativePath = ''): array
    {
        $abs = self::resolveSandboxed($installation, $relativePath);
        if (!is_dir($abs)) {
            throw new RuntimeException("Not a directory: {$relativePath}");
        }

        $entries = @scandir($abs);
        if ($entries === false) {
            throw new RuntimeException("Cannot read directory: {$relativePath}");
        }

        $rows = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $childAbs = $abs . DIRECTORY_SEPARATOR . $entry;
            $type = is_link($childAbs) ? 'link' : (is_dir($childAbs) ? 'dir' : 'file');
            $rows[] = [
                'name'     => $entry,
                'type'     => $type,
                'size'     => $type === 'file' ? (int) @filesize($childAbs) : 0,
                'modified' => (int) (@filemtime($childAbs) ?: 0),
            ];
        }

        // Stable sort: dirs first, then alphabetical case-insensitive.
        usort($rows, static function (array $a, array $b): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'dir' ? -1 : 1;
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return $rows;
    }

    /**
     * Read a file's contents. Refuses files over MAX_READ_BYTES
     * and refuses to load anything that doesn't look like text
     * (caller can override by passing `$forceBinary = true`, but
     * that's an explicit opt-in — the editor UI never sets it).
     */
    public static function readFile(
        MicroweberInstallation $installation,
        string $relativePath,
        bool $forceBinary = false,
    ): string {
        $abs = self::resolveSandboxed($installation, $relativePath);
        if (!is_file($abs)) {
            throw new RuntimeException("Not a file: {$relativePath}");
        }
        $size = @filesize($abs);
        if ($size === false || $size > self::MAX_READ_BYTES) {
            throw new RuntimeException(sprintf(
                "File too large to load (size=%s, max=%d). Edit it via SSH instead.",
                $size === false ? 'unknown' : (string) $size,
                self::MAX_READ_BYTES,
            ));
        }
        if (!$forceBinary && !self::isLikelyText($abs)) {
            throw new RuntimeException("File is not a text file (binary content detected). Refusing to load.");
        }
        $contents = @file_get_contents($abs);
        if ($contents === false) {
            throw new RuntimeException("Cannot read file: {$relativePath}");
        }
        return $contents;
    }

    /**
     * Atomic write — same shape as InstallationEnvFile::write().
     * Creates the parent dir if missing (since operators editing a
     * config the install doesn't ship by default — say, a fresh
     * `.htaccess` — would otherwise hit "directory missing").
     */
    public static function writeFile(
        MicroweberInstallation $installation,
        string $relativePath,
        string $contents,
    ): void {
        $abs  = self::resolveSandboxed($installation, $relativePath);
        $dir  = dirname($abs);
        $user = $installation->system_username;
        if ($user === '' || $user === null) {
            throw new RuntimeException('Installation has no system_username on record');
        }

        if (!is_dir($dir)) {
            // Use sudo mkdir so the new directory is owned by the
            // domain user, not www-data.
            $mkdir = Process::fromShellCommandline(sprintf(
                'sudo mkdir -p %s && sudo chown %s:%s %s',
                escapeshellarg($dir),
                escapeshellarg($user),
                escapeshellarg($user),
                escapeshellarg($dir),
            ));
            $mkdir->setTimeout(30);
            $mkdir->run();
            if (!$mkdir->isSuccessful()) {
                throw new RuntimeException(
                    "Failed to create dir {$dir}: " . trim($mkdir->getErrorOutput() ?: $mkdir->getOutput()),
                );
            }
        }

        $tmp = $abs . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $contents) === false) {
            throw new RuntimeException("Failed to write temp file: {$tmp}");
        }

        $cmd = sprintf(
            'sudo chown %s:%s %s && sudo chmod 644 %s && sudo mv -f %s %s',
            escapeshellarg($user),
            escapeshellarg($user),
            escapeshellarg($tmp),
            escapeshellarg($tmp),
            escapeshellarg($tmp),
            escapeshellarg($abs),
        );

        $proc = Process::fromShellCommandline($cmd);
        $proc->setTimeout(30);
        $proc->run();

        if (!$proc->isSuccessful()) {
            @unlink($tmp);
            throw new RuntimeException(
                "Failed to install file (chown/mv): " . trim($proc->getErrorOutput() ?: $proc->getOutput()),
            );
        }
    }

    /**
     * Resolve `$relativePath` against the installation's root,
     * refusing any path that escapes the root via `..`, an
     * absolute path, or a resolved-symlink that points outside.
     *
     * Returns the absolute on-disk path the caller can hand to
     * stat/read/write helpers.
     */
    public static function resolveSandboxed(
        MicroweberInstallation $installation,
        string $relativePath,
    ): string {
        $root = self::root($installation);
        $rootReal = realpath($root);
        if ($rootReal === false) {
            throw new RuntimeException("Install root not on disk: {$root}");
        }

        // Reject absolute paths outright (operators are editing
        // FILES IN this install, not arbitrary system paths).
        $relativePath = ltrim($relativePath, '/');

        $combined = $relativePath === '' ? $rootReal : $rootReal . DIRECTORY_SEPARATOR . $relativePath;

        // realpath() returns false for files we want to CREATE
        // (writeFile case) — fall back to dirname-realpath +
        // basename so the sandbox check still works.
        $resolved = realpath($combined);
        if ($resolved === false) {
            $parent = realpath(dirname($combined));
            if ($parent === false) {
                throw new RuntimeException("Path resolves outside the install root: {$relativePath}");
            }
            $resolved = $parent . DIRECTORY_SEPARATOR . basename($combined);
        }

        if ($resolved !== $rootReal && !str_starts_with($resolved . DIRECTORY_SEPARATOR, $rootReal . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("Path escapes the install root: {$relativePath}");
        }

        return $resolved;
    }

    /**
     * Resolve the install root. Prefers the canonical
     * `installation_path` column; falls back to `home_directory`
     * for legacy rows that pre-date the column being non-null.
     */
    public static function root(MicroweberInstallation $installation): string
    {
        $path = (string) ($installation->installation_path ?: $installation->home_directory);
        return rtrim($path, '/');
    }

    /**
     * Best-effort text/binary detection. Uses finfo for the MIME
     * type and falls back to a NUL-byte sniff (binaries almost
     * always have NULs in the first 8 KiB; text files almost never
     * do).
     */
    public static function isLikelyText(string $absolutePath): bool
    {
        if (function_exists('finfo_open')) {
            $f = @finfo_open(FILEINFO_MIME_TYPE);
            if ($f !== false) {
                $mime = (string) @finfo_file($f, $absolutePath);
                @finfo_close($f);
                foreach (self::TEXT_MIME_PREFIXES as $prefix) {
                    if (str_starts_with($mime, $prefix)) {
                        return true;
                    }
                }
                if ($mime !== '') {
                    // finfo gave us a MIME and it didn't match.
                    return false;
                }
            }
        }

        // NUL-byte sniff fallback.
        $fp = @fopen($absolutePath, 'rb');
        if ($fp === false) {
            return false;
        }
        $head = (string) fread($fp, 8192);
        fclose($fp);
        return $head === '' || strpos($head, "\0") === false;
    }
}
