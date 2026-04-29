<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MicroweberInstallation;
use App\Services\InstallationVersion;
use Tests\TestCase;

class InstallationVersionTest extends TestCase
{
    private string $sandboxRoot = '';
    private string $sharedRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        InstallationVersion::clearCache();
        $this->sandboxRoot = sys_get_temp_dir() . '/mw-iv-test-' . bin2hex(random_bytes(4));
        $this->sharedRoot  = sys_get_temp_dir() . '/mw-iv-shared-' . bin2hex(random_bytes(4));
        @mkdir($this->sandboxRoot, 0755, true);
        @mkdir($this->sharedRoot, 0755, true);
        config(['virtualmin.shared_mw_path' => $this->sharedRoot]);
    }

    protected function tearDown(): void
    {
        // Recursive cleanup that doesn't blow up on missing files.
        foreach ([$this->sandboxRoot, $this->sharedRoot] as $dir) {
            if (!is_dir($dir)) { continue; }
            $rii = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($rii as $f) {
                $f->isDir() && !$f->isLink() ? @rmdir($f->getRealPath()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        }
        InstallationVersion::clearCache();
        parent::tearDown();
    }

    private function install(): MicroweberInstallation
    {
        $i = new MicroweberInstallation();
        $i->installation_path = $this->sandboxRoot;
        $i->home_directory    = $this->sandboxRoot;
        $i->system_username   = 'someuser';
        return $i;
    }

    public function test_read_returns_version_from_canonical_version_txt(): void
    {
        file_put_contents($this->sandboxRoot . '/version.txt', "2.0.20\n");

        $this->assertSame('2.0.20', InstallationVersion::read($this->install()));
    }

    public function test_read_falls_back_to_src_version_txt(): void
    {
        // Older MW 1.x layout — version under src/version.txt.
        @mkdir($this->sandboxRoot . '/src', 0755, true);
        file_put_contents($this->sandboxRoot . '/src/version.txt', '1.5.0');

        $this->assertSame('1.5.0', InstallationVersion::read($this->install()));
    }

    public function test_read_falls_back_to_VERSION(): void
    {
        file_put_contents($this->sandboxRoot . '/VERSION', "0.9.0\n");

        $this->assertSame('0.9.0', InstallationVersion::read($this->install()));
    }

    public function test_read_returns_null_when_no_version_files_exist(): void
    {
        $this->assertNull(InstallationVersion::read($this->install()));
    }

    public function test_read_strips_whitespace(): void
    {
        file_put_contents($this->sandboxRoot . '/version.txt', "  3.0.0  \n\n");

        $this->assertSame('3.0.0', InstallationVersion::read($this->install()));
    }

    public function test_read_returns_null_for_empty_version_file(): void
    {
        // Empty file — the string is "" after trim, which the
        // service correctly skips and falls through to the next
        // candidate (also missing here) → null.
        file_put_contents($this->sandboxRoot . '/version.txt', "\n\n");

        $this->assertNull(InstallationVersion::read($this->install()));
    }

    public function test_read_shared_returns_shared_version(): void
    {
        file_put_contents($this->sharedRoot . '/version.txt', '2.5.0');

        $this->assertSame('2.5.0', InstallationVersion::readShared());
    }

    public function test_read_shared_returns_null_when_shared_path_empty(): void
    {
        config(['virtualmin.shared_mw_path' => '']);
        $this->assertNull(InstallationVersion::readShared());
    }

    public function test_has_update_available_compares_versions_correctly(): void
    {
        // Newer shared > local installs → update available.
        file_put_contents($this->sandboxRoot . '/version.txt', '2.0.20');
        file_put_contents($this->sharedRoot . '/version.txt', '2.1.0');

        $this->assertTrue(InstallationVersion::hasUpdateAvailable($this->install()));
    }

    public function test_has_update_available_handles_double_digit_minor(): void
    {
        // version_compare orders 2.10.0 > 2.9.0 (string compare would
        // get this wrong); confirm the service uses version_compare.
        file_put_contents($this->sandboxRoot . '/version.txt', '2.9.0');
        file_put_contents($this->sharedRoot . '/version.txt', '2.10.0');

        $this->assertTrue(InstallationVersion::hasUpdateAvailable($this->install()));
    }

    public function test_has_update_available_returns_false_when_versions_equal(): void
    {
        file_put_contents($this->sandboxRoot . '/version.txt', '2.0.20');
        file_put_contents($this->sharedRoot . '/version.txt', '2.0.20');

        $this->assertFalse(InstallationVersion::hasUpdateAvailable($this->install()));
    }

    public function test_has_update_available_returns_false_when_local_newer(): void
    {
        // Install is somehow ahead of shared (manual override). Don't
        // prompt for "update" — the operator clearly knows what
        // they're doing.
        file_put_contents($this->sandboxRoot . '/version.txt', '2.5.0');
        file_put_contents($this->sharedRoot . '/version.txt', '2.0.20');

        $this->assertFalse(InstallationVersion::hasUpdateAvailable($this->install()));
    }

    public function test_has_update_available_returns_false_when_either_unknown(): void
    {
        // Neither file present → can't compare → don't claim an
        // update is available (avoids spurious prompts on partial
        // installs).
        $this->assertFalse(InstallationVersion::hasUpdateAvailable($this->install()));

        // Only shared exists.
        file_put_contents($this->sharedRoot . '/version.txt', '2.0.0');
        InstallationVersion::clearCache();
        $this->assertFalse(InstallationVersion::hasUpdateAvailable($this->install()));

        // Only local exists.
        @unlink($this->sharedRoot . '/version.txt');
        file_put_contents($this->sandboxRoot . '/version.txt', '2.0.0');
        InstallationVersion::clearCache();
        $this->assertFalse(InstallationVersion::hasUpdateAvailable($this->install()));
    }
}
