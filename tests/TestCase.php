<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Process;

abstract class TestCase extends BaseTestCase
{
    /**
     * Hard production safeguard: forbid ANY real child process during the
     * test run. Every test that drives Virtualmin uses Process::fake(), so
     * a stray un-faked call means a bug — and on a live host that call
     * would hit the real `virtualmin` binary against real customer
     * domains. preventStrayProcesses() turns that into a loud test
     * failure instead of a silent production mutation.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Process::preventStrayProcesses();

        // The admin panel theme is a Vite entry. public/build is
        // gitignored and produced on deploy, so the suite must not
        // require the manifest. FilamentPanelThemeBuildTest opts out
        // and skips itself when the build is absent.
        if ($this->shouldFakeVite()) {
            $this->withoutVite();
        }
    }

    protected function shouldFakeVite(): bool
    {
        return true;
    }
}
