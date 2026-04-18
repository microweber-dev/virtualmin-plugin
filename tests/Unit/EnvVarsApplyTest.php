<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MicroweberInstallation;
use App\Services\MicroweberInstallationService;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use MicroweberPackages\SharedServerScripts\MicroweberEnvFileWebsiteApply;
use Mockery;
use Mockery\MockInterface;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests for the env-vars apply flow.
 *
 * Pins both:
 *
 *   - the contract between
 *     `MicroweberInstallationService::applyEnvVars()` and the
 *     shared-server-scripts package's
 *     `MicroweberEnvFileWebsiteApply` class (via the
 *     `makeEnvFileApplier()` factory seam), AND
 *
 *   - the parsing rules for `setting('microweber.env_vars')['custom_env']`.
 *
 * The `setting()` helper is provided by the test shim
 * (`tests/Fixtures/SharedServerScriptsShim.php`) and driven through
 * `$GLOBALS['__mw_setting_store']`.
 */
class EnvVarsApplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        $GLOBALS['__mw_setting_store'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__mw_setting_store']);
        parent::tearDown();
    }

    /**
     * Build a service whose makeEnvFileApplier() returns the given
     * Mockery spy (or a default no-op spy if no expectations matter).
     */
    protected function serviceWithApplier(?MockInterface $applier = null): MicroweberInstallationService
    {
        $applier = $applier ?? Mockery::mock(MicroweberEnvFileWebsiteApply::class)
            ->shouldIgnoreMissing();

        return new class (
            Mockery::mock(VirtualminCliService::class),
            $applier,
        ) extends MicroweberInstallationService {
            public function __construct(VirtualminCliService $virtualmin, private MockInterface $applier)
            {
                parent::__construct($virtualmin);
            }

            protected function makeEnvFileApplier(): MicroweberEnvFileWebsiteApply
            {
                /** @var MicroweberEnvFileWebsiteApply $a */
                $a = $this->applier;
                return $a;
            }
        };
    }

    protected function installation(string $installPath = '/home/example/microweber'): MicroweberInstallation
    {
        return MicroweberInstallation::create([
            'domain_name'        => 'example.com',
            'system_username'    => 'example',
            'home_directory'     => '/home/example',
            'installation_path'  => $installPath,
            'installation_type'  => MicroweberInstallation::TYPE_SYMLINK,
            'language'           => 'en',
        ]);
    }

    protected function invokeApply(MicroweberInstallationService $service, MicroweberInstallation $installation): void
    {
        $method = (new ReflectionClass($service))->getMethod('applyEnvVars');
        $method->setAccessible(true);
        $method->invoke($service, $installation);
    }

    public function test_early_return_when_no_settings_configured(): void
    {
        $applier = Mockery::mock(MicroweberEnvFileWebsiteApply::class);
        $applier->shouldNotReceive('setWebPath');
        $applier->shouldNotReceive('applyEnvVars');

        $this->invokeApply($this->serviceWithApplier($applier), $this->installation());
    }

    public function test_early_return_when_custom_env_is_empty_string(): void
    {
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = ['custom_env' => ''];

        $applier = Mockery::mock(MicroweberEnvFileWebsiteApply::class);
        $applier->shouldNotReceive('applyEnvVars');

        $this->invokeApply($this->serviceWithApplier($applier), $this->installation());
    }

    public function test_early_return_when_custom_env_has_no_parsable_lines(): void
    {
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = [
            'custom_env' => "\n   \n# a comment line without equals\n\n",
        ];

        $applier = Mockery::mock(MicroweberEnvFileWebsiteApply::class);
        $applier->shouldNotReceive('applyEnvVars');

        $this->invokeApply($this->serviceWithApplier($applier), $this->installation());
    }

    public function test_parses_custom_env_and_invokes_shared_package(): void
    {
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = [
            'custom_env' => <<<ENV
APP_DEBUG=false
MAIL_DRIVER=smtp
   MAIL_HOST = smtp.example.com
# ignored comment

blank-line-skipped
ENV,
        ];

        $applier = Mockery::mock(MicroweberEnvFileWebsiteApply::class);
        $applier->shouldReceive('setWebPath')->once()->with('/home/example/microweber');
        $applier->shouldReceive('applyEnvVars')->once()->with([
            'APP_DEBUG'   => 'false',
            'MAIL_DRIVER' => 'smtp',
            'MAIL_HOST'   => 'smtp.example.com',
        ]);

        $this->invokeApply($this->serviceWithApplier($applier), $this->installation('/home/example/microweber'));
    }

    public function test_splits_only_on_the_first_equals_sign(): void
    {
        // DB URLs with embedded `=` in the value must survive
        // intact — explode('=', $line, 2) guarantees this.
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = [
            'custom_env' => 'APP_URL=https://example.com/?tracking=true',
        ];

        $applier = Mockery::mock(MicroweberEnvFileWebsiteApply::class);
        $applier->shouldReceive('setWebPath')->once();
        $applier->shouldReceive('applyEnvVars')->once()->with([
            'APP_URL' => 'https://example.com/?tracking=true',
        ]);

        $this->invokeApply($this->serviceWithApplier($applier), $this->installation());
    }

    public function test_swallows_throwable_and_logs_warning(): void
    {
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = [
            'custom_env' => 'APP_DEBUG=false',
        ];

        $applier = Mockery::mock(MicroweberEnvFileWebsiteApply::class);
        $applier->shouldReceive('setWebPath')->once();
        $applier->shouldReceive('applyEnvVars')->once()
            ->andThrow(new RuntimeException('disk full'));

        $this->invokeApply($this->serviceWithApplier($applier), $this->installation());

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg)
                     && str_contains($msg, 'Env vars apply failed')
                     && str_contains($msg, 'disk full')
        )->once();
    }
}
