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
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests for the env-vars apply flow.
 *
 * Pins the contract between
 * MicroweberInstallationService::applyEnvVars() and the
 * shared-server-scripts package's MicroweberEnvFileWebsiteApply
 * class. The real class is production-only; a recording stub from
 * tests/Fixtures/SharedServerScriptsShim.php captures each call.
 *
 * Also pins the `setting('microweber.env_vars')` parsing contract:
 * empty settings short-circuit, blank lines get skipped, lines
 * without `=` get skipped, and only valid KEY=VALUE pairs reach
 * the shared package.
 */
class EnvVarsApplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        MicroweberEnvFileWebsiteApply::reset();
        $GLOBALS['__mw_setting_store'] = [];
    }

    protected function tearDown(): void
    {
        MicroweberEnvFileWebsiteApply::reset();
        unset($GLOBALS['__mw_setting_store']);
        parent::tearDown();
    }

    protected function service(): MicroweberInstallationService
    {
        return new MicroweberInstallationService(
            Mockery::mock(VirtualminCliService::class),
        );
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

    /** Call the protected applyEnvVars() via reflection. */
    protected function invokeApply(MicroweberInstallation $installation): void
    {
        $service = $this->service();
        $method = (new ReflectionClass($service))->getMethod('applyEnvVars');
        $method->setAccessible(true);
        $method->invoke($service, $installation);
    }

    public function test_early_return_when_no_settings_configured(): void
    {
        // Nothing in $__mw_setting_store — setting() returns null.
        $this->invokeApply($this->installation());

        $this->assertSame([], MicroweberEnvFileWebsiteApply::$calls,
            'applyEnvVars must not touch the shared package when no settings exist');
    }

    public function test_early_return_when_custom_env_is_empty_string(): void
    {
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = ['custom_env' => ''];

        $this->invokeApply($this->installation());

        $this->assertSame([], MicroweberEnvFileWebsiteApply::$calls);
    }

    public function test_early_return_when_custom_env_has_no_parsable_lines(): void
    {
        // All lines either blank or missing `=` — nothing to apply.
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = [
            'custom_env' => "\n   \n# a comment line without equals\n\n",
        ];

        $this->invokeApply($this->installation());

        $this->assertSame([], MicroweberEnvFileWebsiteApply::$calls);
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

        $this->invokeApply($this->installation('/home/example/microweber'));

        // Two calls: setWebPath then applyEnvVars with the parsed hash.
        $this->assertCount(2, MicroweberEnvFileWebsiteApply::$calls);
        $this->assertSame(
            ['setWebPath', '/home/example/microweber'],
            MicroweberEnvFileWebsiteApply::$calls[0],
        );

        [$method, $envVars] = MicroweberEnvFileWebsiteApply::$calls[1];
        $this->assertSame('applyEnvVars', $method);

        $this->assertSame([
            'APP_DEBUG'  => 'false',
            'MAIL_DRIVER' => 'smtp',
            'MAIL_HOST'   => 'smtp.example.com',
        ], $envVars);
    }

    public function test_splits_only_on_the_first_equals_sign(): void
    {
        // DB URLs with embedded `=` in the value must survive
        // intact — explode('=', $line, 2) guarantees this.
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = [
            'custom_env' => 'APP_URL=https://example.com/?tracking=true',
        ];

        $this->invokeApply($this->installation());

        [, $envVars] = MicroweberEnvFileWebsiteApply::$calls[1];
        $this->assertSame(
            'https://example.com/?tracking=true',
            $envVars['APP_URL'],
        );
    }

    public function test_swallows_throwable_and_logs_warning(): void
    {
        $GLOBALS['__mw_setting_store']['microweber.env_vars'] = [
            'custom_env' => 'APP_DEBUG=false',
        ];
        MicroweberEnvFileWebsiteApply::$throwOnApply =
            new RuntimeException('disk full');

        // Must not propagate.
        $this->invokeApply($this->installation());

        // setWebPath + applyEnvVars both recorded before the throw.
        $this->assertCount(2, MicroweberEnvFileWebsiteApply::$calls);
        $this->assertSame('applyEnvVars', MicroweberEnvFileWebsiteApply::$calls[1][0]);

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg)
                     && str_contains($msg, 'Env vars apply failed')
                     && str_contains($msg, 'disk full')
        )->once();
    }
}
