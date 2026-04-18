<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\MicroweberInstallationService;
use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Log;
use MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply;
use Mockery;
use Mockery\MockInterface;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests for the whitelabel apply flow.
 *
 * Pins the contract between
 * `MicroweberInstallationService::applyWhitelabel()` and the
 * shared-server-scripts package's `MicroweberWhitelabelWebsiteApply`
 * class. The service exposes a protected `makeWhitelabelApplier()`
 * factory seam; tests subclass the service to inject a Mockery
 * spy in place of the real class so we can assert the exact call
 * sequence without touching the upstream package's internals.
 */
class WhitelabelApplyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    /**
     * Build a service whose makeWhitelabelApplier() returns the
     * given Mockery spy.
     */
    protected function serviceWithApplier(MockInterface $applier): MicroweberInstallationService
    {
        return new class (
            Mockery::mock(VirtualminCliService::class),
            $applier,
        ) extends MicroweberInstallationService {
            public function __construct(VirtualminCliService $virtualmin, private MockInterface $applier)
            {
                parent::__construct($virtualmin);
            }

            protected function makeWhitelabelApplier(): MicroweberWhitelabelWebsiteApply
            {
                /** @var MicroweberWhitelabelWebsiteApply $a */
                $a = $this->applier;
                return $a;
            }
        };
    }

    protected function invokeApply(MicroweberInstallationService $service, string $installPath, string $sharedPath): void
    {
        $method = (new ReflectionClass($service))->getMethod('applyWhitelabel');
        $method->setAccessible(true);
        $method->invoke($service, $installPath, $sharedPath);
    }

    public function test_apply_whitelabel_sets_paths_and_calls_apply_in_order(): void
    {
        $applier = Mockery::mock(MicroweberWhitelabelWebsiteApply::class);
        $applier->shouldReceive('setWebPath')->once()->ordered()->with('/home/example/microweber');
        $applier->shouldReceive('setSharedPath')->once()->ordered()->with('/usr/share/microweber/latest');
        $applier->shouldReceive('apply')->once()->ordered();

        $this->invokeApply(
            $this->serviceWithApplier($applier),
            '/home/example/microweber',
            '/usr/share/microweber/latest',
        );
    }

    public function test_apply_whitelabel_swallows_throwable_and_logs_warning(): void
    {
        $applier = Mockery::mock(MicroweberWhitelabelWebsiteApply::class);
        $applier->shouldReceive('setWebPath')->once();
        $applier->shouldReceive('setSharedPath')->once();
        $applier->shouldReceive('apply')->once()
            ->andThrow(new RuntimeException('boom from shared package'));

        // Must not propagate.
        $this->invokeApply(
            $this->serviceWithApplier($applier),
            '/home/example/microweber',
            '/usr/share/microweber/latest',
        );

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg)
                     && str_contains($msg, 'Whitelabel apply failed')
                     && str_contains($msg, 'boom from shared package')
        )->once();
    }

    public function test_apply_whitelabel_is_called_per_install_with_distinct_paths(): void
    {
        // Each invocation creates a fresh applier instance — verifying
        // both the per-install isolation AND the path threading.
        $a = Mockery::mock(MicroweberWhitelabelWebsiteApply::class);
        $a->shouldReceive('setWebPath')->once()->with('/home/a/microweber');
        $a->shouldReceive('setSharedPath')->once()->with('/usr/share/microweber/latest');
        $a->shouldReceive('apply')->once();

        $b = Mockery::mock(MicroweberWhitelabelWebsiteApply::class);
        $b->shouldReceive('setWebPath')->once()->with('/home/b/microweber');
        $b->shouldReceive('setSharedPath')->once()->with('/usr/share/microweber/latest');
        $b->shouldReceive('apply')->once();

        $this->invokeApply($this->serviceWithApplier($a), '/home/a/microweber', '/usr/share/microweber/latest');
        $this->invokeApply($this->serviceWithApplier($b), '/home/b/microweber', '/usr/share/microweber/latest');
    }
}
