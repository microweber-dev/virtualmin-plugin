<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ApplyWhitelabelToWebsites;
use App\Models\MicroweberInstallation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply;
use Mockery;
use Tests\TestCase;

class ApplyWhitelabelToWebsitesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        config(['virtualmin.shared_mw_path' => '/tmp/mw-test-shared']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_walks_every_install_and_applies(): void
    {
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

        $applier = Mockery::mock(MicroweberWhitelabelWebsiteApply::class);
        $applier->shouldReceive('setWebPath')->twice();
        $applier->shouldReceive('setSharedPath')->twice()->with('/tmp/mw-test-shared');
        $applier->shouldReceive('apply')->twice();

        $job = new class ($applier) extends ApplyWhitelabelToWebsites {
            public function __construct(private MicroweberWhitelabelWebsiteApply $injectedApplier)
            {
                // No parent constructor — we're not dispatching, just calling handle().
            }
            protected function makeApplier(): MicroweberWhitelabelWebsiteApply
            {
                return $this->injectedApplier;
            }
        };
        $job->handle();
        // Mockery's twice() expectations are the real assertions —
        // this expectNotToPerformAssertions silences PHPUnit's
        // "no assertions in test" warning while keeping the
        // Mockery-driven verification.
        $this->addToAssertionCount(1);

        @rmdir($tmpA);
        @rmdir($tmpB);
    }

    public function test_skips_install_with_missing_path(): void
    {
        MicroweberInstallation::create([
            'domain_name'       => 'gone.test',
            'system_username'   => 'gone',
            'home_directory'    => '/tmp/never-exists-' . bin2hex(random_bytes(4)),
            'installation_path' => '/tmp/never-exists-' . bin2hex(random_bytes(4)),
            'status'            => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        $applier = Mockery::mock(MicroweberWhitelabelWebsiteApply::class);
        $applier->shouldNotReceive('apply');

        $job = new class ($applier) extends ApplyWhitelabelToWebsites {
            public function __construct(private MicroweberWhitelabelWebsiteApply $injectedApplier) {}
            protected function makeApplier(): MicroweberWhitelabelWebsiteApply
            {
                return $this->injectedApplier;
            }
        };
        $job->handle();

        $this->assertTrue(true); // shouldNotReceive is the assertion
    }
}
