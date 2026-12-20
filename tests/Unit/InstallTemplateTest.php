<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers `microweber:install-template` — git-clone of a per-template
 * github.com/microweber-templates/<Name>-v3 repo into <root>/Templates/<Name>.
 */
class InstallTemplateTest extends TestCase
{
    public function test_clones_the_v3_repo_into_templates_dir(): void
    {
        $root = sys_get_temp_dir().'/mwroot-'.bin2hex(random_bytes(4));
        @mkdir($root.'/Templates', 0755, true);
        // Pin the git-clone path; a configured package server (the config
        // default) would route install-template through the dist-zip path.
        config(['virtualmin.package_server' => '']);
        Process::fake(['*' => Process::result(output: 'Cloning…', exitCode: 0)]);

        try {
            $this->artisan('microweber:install-template', ['name' => 'Events', '--root' => $root])
                ->assertSuccessful();

            Process::assertRan(function ($process) use ($root) {
                $cmd = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

                return str_contains($cmd, 'git')
                    && str_contains($cmd, 'clone')
                    && str_contains($cmd, 'microweber-templates/Events-v3.git')
                    && str_contains($cmd, $root.'/Templates/Events');
            });
        } finally {
            @rmdir($root.'/Templates');
            @rmdir($root);
        }
    }

    public function test_rejects_an_invalid_template_name(): void
    {
        Process::fake();
        $this->artisan('microweber:install-template', ['name' => 'evil; rm -rf /'])
            ->assertFailed();
        Process::assertNothingRan();
    }

    public function test_channel_option_changes_the_repo_suffix(): void
    {
        $root = sys_get_temp_dir().'/mwroot-'.bin2hex(random_bytes(4));
        @mkdir($root.'/Templates', 0755, true);
        config(['virtualmin.package_server' => '']);
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        try {
            $this->artisan('microweber:install-template', ['name' => 'Big', '--root' => $root, '--channel' => 'v4'])
                ->assertSuccessful();

            Process::assertRan(fn ($p) => str_contains(
                is_array($p->command) ? implode(' ', $p->command) : (string) $p->command,
                'microweber-templates/Big-v4.git'
            ));
        } finally {
            @rmdir($root.'/Templates');
            @rmdir($root);
        }
    }

    public function test_installs_from_package_server_dist_zip(): void
    {
        $base = sys_get_temp_dir().'/mwsrv-'.bin2hex(random_bytes(4));
        $root = $base.'/root';
        @mkdir($root.'/Templates', 0755, true);

        // A GitHub-style source archive: everything under one wrapper dir.
        $zipPath = $base.'/events.zip';
        @mkdir($base.'/events-main', 0755, true);
        file_put_contents($base.'/events-main/composer.json',
            '{"name":"microweber-templates/events","type":"microweber-template"}');
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFile($base.'/events-main/composer.json', 'events-main/composer.json');
        $zip->close();

        // The package server lists the template with a dist pointing at the zip.
        Http::fake(['pkg.test/*' => Http::response([
            'packages' => [
                'microweber-templates/events' => [
                    '1.0.0' => [
                        'name' => 'microweber-templates/events',
                        'version' => '1.0.0',
                        'dist' => ['type' => 'zip', 'url' => 'file://'.$zipPath],
                        'extra' => ['target-dir' => 'Events'],
                    ],
                ],
            ],
        ], 200)]);

        try {
            $this->artisan('microweber:install-template', [
                'name' => 'Events',
                '--server' => 'http://pkg.test',
                '--root' => $root,
            ])->assertSuccessful();

            // Flattened: the wrapper dir is stripped, files land directly in Events/.
            $this->assertFileExists($root.'/Templates/Events/composer.json');
            $this->assertStringNotContainsString('events-main',
                implode('', scandir($root.'/Templates/Events') ?: []));
        } finally {
            Process::run(['rm', '-rf', $base]);
        }
    }

    public function test_server_path_reports_not_found_for_unknown_template(): void
    {
        $root = sys_get_temp_dir().'/mwroot-'.bin2hex(random_bytes(4));
        @mkdir($root.'/Templates', 0755, true);

        Http::fake(['pkg.test/*' => Http::response([
            'packages' => [
                'microweber-templates/events' => [
                    '1.0.0' => ['dist' => ['url' => 'file:///nope.zip'], 'extra' => ['target-dir' => 'Events']],
                ],
            ],
        ], 200)]);

        try {
            $this->artisan('microweber:install-template', [
                'name' => 'ThisTemplateDoesNotExist',
                '--server' => 'http://pkg.test',
                '--root' => $root,
            ])->assertFailed();

            $this->assertDirectoryDoesNotExist($root.'/Templates/ThisTemplateDoesNotExist');
        } finally {
            @rmdir($root.'/Templates');
            @rmdir($root);
        }
    }
}
