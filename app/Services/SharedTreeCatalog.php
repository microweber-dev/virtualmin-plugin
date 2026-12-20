<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Read-only listing of templates and modules installed in the shared
 * Microweber tree. Paths come from config('virtualmin.shared_mw_path')
 * and config('virtualmin.modules_path'). The filament-5 tree stores
 * modules in Modules/ beside Templates/. There is no
 * microweber.sharedPaths.modules key in that tree.
 */
class SharedTreeCatalog
{
    /**
     * @return array<int, array{name: string, version: string, published: bool, has_thumbnail: bool, path: string}>
     */
    public function templates(): array
    {
        $root = $this->templatesRoot();
        if (! is_dir($root)) {
            return [];
        }

        $rows = [];
        foreach ($this->childDirectories($root) as $name => $path) {
            if (str_contains($name, '.real-')) {
                continue;
            }
            $rows[] = [
                'name' => $name,
                'version' => $this->readVersion($path),
                'published' => is_dir($this->publishedTemplateDir($name)),
                'has_thumbnail' => $this->templateThumbnailFile($name) !== null,
                'path' => $path,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @return array<int, array{name: string, alias: string, version: string, description: string, path: string}>
     */
    public function modules(): array
    {
        $root = $this->modulesRoot();
        if (! is_dir($root)) {
            return [];
        }

        $rows = [];
        foreach ($this->childDirectories($root) as $dirname => $path) {
            $meta = $this->readJson($path.'/module.json');
            $name = is_string($meta['name'] ?? null) && $meta['name'] !== '' ? $meta['name'] : $dirname;
            $alias = is_string($meta['alias'] ?? null) ? $meta['alias'] : '';
            $description = is_string($meta['description'] ?? null) ? $meta['description'] : '';
            $rows[] = [
                'name' => $name,
                'alias' => $alias,
                'version' => $this->readVersion($path),
                'description' => $description,
                'path' => $path,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    public function templatesRoot(): string
    {
        return $this->sharedRoot().'/Templates';
    }

    public function modulesRoot(): string
    {
        $configured = trim((string) config('virtualmin.modules_path', ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        return $this->sharedRoot().'/Modules';
    }

    /**
     * Absolute thumbnail path inside the shared tree, or null.
     * The name must be a single path segment. realpath must stay
     * under the shared root.
     */
    public function templateThumbnailFile(string $name): ?string
    {
        if (! $this->isSafeName($name)) {
            return null;
        }

        $root = realpath($this->sharedRoot());
        if ($root === false) {
            return null;
        }

        foreach ($this->thumbnailCandidates($name) as $candidate) {
            if (! is_file($candidate)) {
                continue;
            }
            $real = realpath($candidate);
            if ($real !== false && $this->isInside($real, $root)) {
                return $real;
            }
        }

        return null;
    }

    public function sharedRoot(): string
    {
        return rtrim((string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest'), '/');
    }

    /**
     * @return array<string, string> basename => absolute path
     */
    protected function childDirectories(string $root): array
    {
        $found = [];
        $entries = scandir($root);
        if ($entries === false) {
            return [];
        }
        foreach ($entries as $entry) {
            if (! $this->isSafeName($entry)) {
                continue;
            }
            $path = $root.'/'.$entry;
            if (is_dir($path)) {
                $found[$entry] = $path;
            }
        }

        return $found;
    }

    protected function readVersion(string $directory): string
    {
        foreach (['composer.json', 'module.json'] as $file) {
            $json = $this->readJson($directory.'/'.$file);
            $version = $json['version'] ?? null;
            if (is_string($version) && trim($version) !== '') {
                return trim($version);
            }
        }

        return '—';
    }

    /**
     * @return array<string, mixed>
     */
    protected function readJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function publishedTemplateDir(string $name): string
    {
        return $this->sharedRoot().'/public/templates/'.strtolower($name);
    }

    /**
     * @return array<int, string>
     */
    protected function thumbnailCandidates(string $name): array
    {
        $slug = strtolower($name);
        $template = $this->templatesRoot().'/'.$name;
        $published = $this->publishedTemplateDir($name);

        return [
            $published.'/screenshot.jpg',
            $published.'/screenshot.png',
            $published.'/screenshot_large.jpg',
            $template.'/resources/assets/screenshot.jpg',
            $template.'/resources/assets/screenshot.png',
            $template.'/screenshot.jpg',
        ];
    }

    protected function isSafeName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,80}$/', $name) === 1;
    }

    protected function isInside(string $realFile, string $root): bool
    {
        return $realFile === $root || str_starts_with($realFile, $root.'/');
    }
}
