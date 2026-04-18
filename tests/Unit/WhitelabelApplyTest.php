<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\MicroweberInstallationService;
use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Log;
use MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply;
use Mockery;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests for the whitelabel apply flow.
 *
 * Pins the contract between MicroweberInstallationService and the
 * shared-server-scripts package's MicroweberWhitelabelWebsiteApply
 * class: set the web path, set the shared path, then call apply().
 * The real class is production-only; we swap in a recording stub via
 * the test shim in tests/Fixtures/SharedServerScriptsShim.php.
 *
 * Also pins the error-handling contract: a Throwable from apply()
 * must be caught and downgraded to a Log::warning, so a whitelabel
 * failure doesn't abort the whole domain create.
 */
class WhitelabelApplyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        MicroweberWhitelabelWebsiteApply::reset();
    }

    protected function tearDown(): void
    {
        MicroweberWhitelabelWebsiteApply::reset();
        parent::tearDown();
    }

    protected function service(): MicroweberInstallationService
    {
        return new MicroweberInstallationService(
            Mockery::mock(VirtualminCliService::class),
        );
    }

    /** Call the protected applyWhitelabel() via reflection. */
    protected function invokeApply(string $installPath, string $sharedPath): void
    {
        $service = $this->service();
        $ref = new ReflectionClass($service);
        $method = $ref->getMethod('applyWhitelabel');
        $method->setAccessible(true);
        $method->invoke($service, $installPath, $sharedPath);
    }

    public function test_apply_whitelabel_sets_paths_and_calls_apply_in_order(): void
    {
        $this->invokeApply(
            installPath: '/home/example/microweber',
            sharedPath:  '/usr/share/microweber/latest',
        );

        $this->assertSame(
            [
                ['setWebPath',    '/home/example/microweber'],
                ['setSharedPath', '/usr/share/microweber/latest'],
                ['apply'],
            ],
            MicroweberWhitelabelWebsiteApply::$calls,
            'whitelabel apply must set web path, set shared path, then call apply() in that order',
        );
    }

    public function test_apply_whitelabel_swallows_throwable_and_logs_warning(): void
    {
        MicroweberWhitelabelWebsiteApply::$throwOnApply =
            new RuntimeException('boom from shared package');

        // Must not propagate the exception — whitelabel failure is
        // non-fatal for the overall onDomainCreated flow.
        $this->invokeApply('/home/example/microweber', '/usr/share/microweber/latest');

        // setWebPath + setSharedPath + apply() all recorded before the throw.
        $this->assertSame(
            ['setWebPath', '/home/example/microweber'],
            MicroweberWhitelabelWebsiteApply::$calls[0],
        );
        $this->assertSame(
            ['setSharedPath', '/usr/share/microweber/latest'],
            MicroweberWhitelabelWebsiteApply::$calls[1],
        );
        $this->assertSame(['apply'], MicroweberWhitelabelWebsiteApply::$calls[2]);

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'Whitelabel apply failed')
                                       && str_contains($msg, 'boom from shared package')
        )->once();
    }

    public function test_apply_whitelabel_is_called_per_install_with_distinct_paths(): void
    {
        $this->invokeApply('/home/a/microweber', '/usr/share/microweber/latest');
        $this->invokeApply('/home/b/microweber', '/usr/share/microweber/latest');

        // Two full 3-call cycles, one per install, with the right
        // webPath each time.
        $this->assertCount(6, MicroweberWhitelabelWebsiteApply::$calls);
        $this->assertSame('/home/a/microweber', MicroweberWhitelabelWebsiteApply::$calls[0][1]);
        $this->assertSame('/home/b/microweber', MicroweberWhitelabelWebsiteApply::$calls[3][1]);
    }
}
