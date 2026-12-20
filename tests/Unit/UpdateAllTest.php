<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\UpdateAll;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class UpdateAllTest extends TestCase
{
    public function test_command_dispatches_update_all_to_queue_by_default(): void
    {
        Bus::fake();
        $this->artisan('microweber:update')
            ->expectsOutputToContain('dispatched to queue')
            ->assertSuccessful();
        Bus::assertDispatched(UpdateAll::class);
    }

    public function test_command_fails_when_both_halves_skipped(): void
    {
        Bus::fake();
        $this->artisan('microweber:update', ['--no-core' => true, '--no-templates' => true])
            ->assertFailed();
        Bus::assertNotDispatched(UpdateAll::class);
    }

    public function test_branch_defaults_to_filament_5_when_nothing_configured(): void
    {
        Config::set('virtualmin.mw_release_branch', '');
        $this->assertSame('filament-5', (new UpdateAll)->resolveBranch());
    }

    public function test_branch_honours_configured_release_branch(): void
    {
        Config::set('virtualmin.mw_release_branch', 'develop');
        $this->assertSame('develop', (new UpdateAll)->resolveBranch());
    }

    public function test_explicit_branch_arg_wins_over_config(): void
    {
        Config::set('virtualmin.mw_release_branch', 'develop');
        $this->assertSame('master', (new UpdateAll(branch: 'master'))->resolveBranch());
    }

    public function test_only_and_skip_flags_are_carried_onto_the_job(): void
    {
        Bus::fake();
        $this->artisan('microweber:update', ['--only' => ['Events'], '--no-core' => true])
            ->assertSuccessful();
        Bus::assertDispatched(UpdateAll::class, function (UpdateAll $job) {
            return $job->only === ['Events'] && $job->core === false && $job->templates === true;
        });
    }
}
