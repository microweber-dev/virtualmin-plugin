<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ApplyEnvVarsToWebsites;
use App\Models\MicroweberInstallation;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use MicroweberPackages\SharedServerScripts\MicroweberEnvFileWebsiteApply;
use Mockery;
use Tests\TestCase;

class ApplyEnvVarsToWebsitesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // parseTextarea — pure helper, no side effects
    // ----------------------------------------------------------------

    public function test_parse_textarea_handles_basic_pairs(): void
    {
        $out = ApplyEnvVarsToWebsites::parseTextarea("FOO=bar\nBAZ=qux");
        $this->assertSame(['FOO' => 'bar', 'BAZ' => 'qux'], $out);
    }

    public function test_parse_textarea_skips_blank_and_comment_lines(): void
    {
        $out = ApplyEnvVarsToWebsites::parseTextarea("# comment\n\nFOO=bar\n#another\n");
        $this->assertSame(['FOO' => 'bar'], $out);
    }

    public function test_parse_textarea_skips_lines_without_equals(): void
    {
        $out = ApplyEnvVarsToWebsites::parseTextarea("garbage\nFOO=bar");
        $this->assertSame(['FOO' => 'bar'], $out);
    }

    public function test_parse_textarea_preserves_value_with_equals_signs(): void
    {
        $out = ApplyEnvVarsToWebsites::parseTextarea('JWT_SECRET=abc=def=ghi');
        $this->assertSame(['JWT_SECRET' => 'abc=def=ghi'], $out);
    }

    public function test_parse_textarea_handles_crlf_and_cr_line_endings(): void
    {
        $out = ApplyEnvVarsToWebsites::parseTextarea("A=1\r\nB=2\rC=3");
        $this->assertSame(['A' => '1', 'B' => '2', 'C' => '3'], $out);
    }

    public function test_parse_textarea_returns_empty_for_empty_input(): void
    {
        $this->assertSame([], ApplyEnvVarsToWebsites::parseTextarea(''));
        $this->assertSame([], ApplyEnvVarsToWebsites::parseTextarea("\n\n"));
    }

    // ----------------------------------------------------------------
    // handle() — fan-out across installs
    // ----------------------------------------------------------------

    public function test_handle_returns_early_when_no_env_vars_set(): void
    {
        // No Setting row → no apply → no applier construction.
        $job = new class extends ApplyEnvVarsToWebsites {
            public bool $applierCalled = false;
            protected function makeApplier(): MicroweberEnvFileWebsiteApply
            {
                $this->applierCalled = true;
                return new MicroweberEnvFileWebsiteApply();
            }
        };
        $job->handle();
        $this->assertFalse($job->applierCalled);
    }

    public function test_handle_walks_every_install_and_applies(): void
    {
        Setting::set('microweber.env_vars', "FOO=bar");

        $tmpA = sys_get_temp_dir() . '/mw-test-' . bin2hex(random_bytes(4));
        $tmpB = sys_get_temp_dir() . '/mw-test-' . bin2hex(random_bytes(4));
        @mkdir($tmpA);
        @mkdir($tmpB);

        MicroweberInstallation::create([
            'domain_name'       => 'a.test',
            'system_username'   => 'a',
            'home_directory'    => $tmpA,
            'installation_path' => $tmpA,
            'status'            => MicroweberInstallation::STATUS_ACTIVE,
        ]);
        MicroweberInstallation::create([
            'domain_name'       => 'b.test',
            'system_username'   => 'b',
            'home_directory'    => $tmpB,
            'installation_path' => $tmpB,
            'status'            => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        $applier = Mockery::mock(MicroweberEnvFileWebsiteApply::class);
        $applier->shouldReceive('setWebPath')->twice();
        $applier->shouldReceive('applyEnvVars')->twice()->with(['FOO' => 'bar']);

        $job = new class ($applier) extends ApplyEnvVarsToWebsites {
            public function __construct(private MicroweberEnvFileWebsiteApply $injectedApplier) {}
            protected function makeApplier(): MicroweberEnvFileWebsiteApply
            {
                return $this->injectedApplier;
            }
        };
        $job->handle();
        $this->addToAssertionCount(1);

        @rmdir($tmpA);
        @rmdir($tmpB);
    }
}
