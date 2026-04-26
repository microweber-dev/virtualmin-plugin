<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\DownloadMicroweber;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers DownloadMicroweber::resolveReleaseSource() — the precedence
 * chain that picks which release channel the download will use.
 *
 * Precedence (highest first):
 *   1. constructor arg
 *   2. Setting('microweber.release_source')
 *   3. RELEASE_STABLE (safe default)
 *
 * Anything other than 'stable' or 'dev' is coerced to 'stable' so an
 * operator typo cannot downgrade prod to a dev build.
 */
class DownloadMicroweberReleaseSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_constructor_arg_wins_over_setting(): void
    {
        Setting::set('microweber.release_source', DownloadMicroweber::RELEASE_DEV);

        $job = new DownloadMicroweber(DownloadMicroweber::RELEASE_STABLE);

        $this->assertSame(DownloadMicroweber::RELEASE_STABLE, $job->resolveReleaseSource());
    }

    public function test_falls_back_to_setting_when_constructor_arg_is_null(): void
    {
        Setting::set('microweber.release_source', DownloadMicroweber::RELEASE_DEV);

        $job = new DownloadMicroweber();

        $this->assertSame(DownloadMicroweber::RELEASE_DEV, $job->resolveReleaseSource());
    }

    public function test_falls_back_to_stable_when_setting_missing(): void
    {
        $job = new DownloadMicroweber();

        $this->assertSame(DownloadMicroweber::RELEASE_STABLE, $job->resolveReleaseSource());
    }

    public function test_coerces_invalid_value_to_stable(): void
    {
        $job = new DownloadMicroweber('totally-bogus');

        $this->assertSame(DownloadMicroweber::RELEASE_STABLE, $job->resolveReleaseSource());
    }

    public function test_coerces_invalid_setting_to_stable(): void
    {
        Setting::set('microweber.release_source', 'rogue-channel');

        $job = new DownloadMicroweber();

        $this->assertSame(DownloadMicroweber::RELEASE_STABLE, $job->resolveReleaseSource());
    }

    public function test_empty_string_constructor_arg_falls_through_to_setting(): void
    {
        Setting::set('microweber.release_source', DownloadMicroweber::RELEASE_DEV);

        $job = new DownloadMicroweber('');

        $this->assertSame(DownloadMicroweber::RELEASE_DEV, $job->resolveReleaseSource());
    }
}
