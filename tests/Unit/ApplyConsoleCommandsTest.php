<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ApplyEnvVarsToWebsites;
use App\Jobs\ApplyWhitelabelToWebsites;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ApplyConsoleCommandsTest extends TestCase
{
    use RefreshDatabase;

    // ----------------------------------------------------------------
    // microweber:apply-whitelabel
    // ----------------------------------------------------------------

    public function test_apply_whitelabel_queue_mode_dispatches_job_and_does_not_run_inline(): void
    {
        Queue::fake();

        $this->artisan('microweber:apply-whitelabel', ['--queue' => 'true'])
            ->expectsOutput('Dispatched ApplyWhitelabelToWebsites to the queue.')
            ->assertExitCode(0);

        Queue::assertPushed(ApplyWhitelabelToWebsites::class);
    }

    public function test_apply_whitelabel_inline_mode_does_not_queue(): void
    {
        Queue::fake();

        // No installation rows → job's foreach is empty → inline path
        // runs cleanly and returns SUCCESS without queueing anything.
        $this->artisan('microweber:apply-whitelabel')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    // ----------------------------------------------------------------
    // microweber:apply-env-vars
    // ----------------------------------------------------------------

    public function test_apply_env_vars_warns_and_no_ops_when_setting_empty(): void
    {
        Queue::fake();

        $this->artisan('microweber:apply-env-vars')
            ->expectsOutputToContain('is empty — nothing to apply')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_apply_env_vars_queue_mode_dispatches_when_setting_present(): void
    {
        Setting::set('microweber.env_vars', 'FOO=bar');
        Queue::fake();

        $this->artisan('microweber:apply-env-vars', ['--queue' => 'true'])
            ->expectsOutput('Dispatched ApplyEnvVarsToWebsites to the queue.')
            ->assertExitCode(0);

        Queue::assertPushed(ApplyEnvVarsToWebsites::class);
    }

    public function test_apply_env_vars_inline_mode_runs_without_queueing(): void
    {
        Setting::set('microweber.env_vars', 'FOO=bar');
        Queue::fake();

        // No installation rows → inline path returns SUCCESS without
        // pushing to the queue.
        $this->artisan('microweber:apply-env-vars')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
    }
}
