<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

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
}
