<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\UpdateTemplates;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class UpdateTemplatesTest extends TestCase
{
    public function test_command_dispatches_job_to_queue_by_default(): void
    {
        Bus::fake();
        $this->artisan('microweber:update-templates')
            ->expectsOutputToContain('dispatched to queue')
            ->assertSuccessful();
        Bus::assertDispatched(UpdateTemplates::class);
    }

    public function test_resolve_template_names_reads_the_config_list(): void
    {
        Config::set('virtualmin.templates', ['Events', 'Fitpower', 'Yoga']);
        $this->assertSame(['Events', 'Fitpower', 'Yoga'], (new UpdateTemplates)->resolveTemplateNames());
    }

    public function test_only_restricts_to_given_templates(): void
    {
        Config::set('virtualmin.templates', ['Events', 'Fitpower', 'Yoga']);
        $job = new UpdateTemplates(['Fitpower']);
        // `only` wins over the config list.
        $this->assertSame(['Fitpower'], $job->only);
    }

    public function test_job_clones_each_configured_template_into_the_shared_tree(): void
    {
        $root = sys_get_temp_dir().'/mwroot-'.bin2hex(random_bytes(4));
        @mkdir($root.'/Templates', 0755, true);
        Config::set('virtualmin.shared_mw_path', $root);
        Config::set('virtualmin.templates', ['Events', 'Fitpower']);
        Config::set('virtualmin.templates_org', 'microweber-templates');
        Config::set('virtualmin.templates_channel', 'v3');
        // This test pins the git-clone path; with a package server configured
        // (the config default) install-template takes the dist-zip/curl path
        // instead, so disable it explicitly here.
        Config::set('virtualmin.package_server', '');
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        try {
            (new UpdateTemplates)->handle();

            foreach (['Events', 'Fitpower'] as $t) {
                Process::assertRan(fn ($p) => str_contains(
                    is_array($p->command) ? implode(' ', $p->command) : (string) $p->command,
                    "microweber-templates/{$t}-v3.git"
                ));
            }
        } finally {
            @rmdir($root.'/Templates');
            @rmdir($root);
        }
    }
}
