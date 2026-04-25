<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MicroweberInstallation;
use App\Services\InstallationEnvFile;
use RuntimeException;
use Tests\TestCase;

class InstallationEnvFileTest extends TestCase
{
    public function test_path_uses_installation_path_when_present(): void
    {
        $i = new MicroweberInstallation();
        $i->installation_path = '/home/foo/microweber';
        $i->home_directory    = '/home/foo';

        $this->assertSame('/home/foo/microweber/.env', InstallationEnvFile::path($i));
    }

    public function test_path_falls_back_to_home_directory(): void
    {
        $i = new MicroweberInstallation();
        $i->home_directory = '/home/bar';
        // installation_path null

        $this->assertSame('/home/bar/microweber/.env', InstallationEnvFile::path($i));
    }

    public function test_read_returns_empty_string_when_file_missing(): void
    {
        $i = new MicroweberInstallation();
        $i->installation_path = '/tmp/mw-env-test-' . bin2hex(random_bytes(4));
        $this->assertSame('', InstallationEnvFile::read($i));
    }

    public function test_read_returns_file_contents_when_present(): void
    {
        $dir  = sys_get_temp_dir() . '/mw-env-test-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0755, true);
        file_put_contents("{$dir}/.env", "APP_KEY=base64:abc\nAPP_DEBUG=true\n");

        $i = new MicroweberInstallation();
        $i->installation_path = $dir;

        $this->assertSame("APP_KEY=base64:abc\nAPP_DEBUG=true\n", InstallationEnvFile::read($i));

        @unlink("{$dir}/.env");
        @rmdir($dir);
    }

    public function test_write_throws_when_install_dir_is_missing(): void
    {
        $i = new MicroweberInstallation();
        $i->installation_path = '/tmp/never-existed-' . bin2hex(random_bytes(4));
        $i->system_username   = 'someuser';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Install directory missing');

        InstallationEnvFile::write($i, 'APP_KEY=x');
    }

    public function test_write_throws_when_system_username_missing(): void
    {
        $dir = sys_get_temp_dir() . '/mw-env-test-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0755, true);

        $i = new MicroweberInstallation();
        $i->installation_path = $dir;
        $i->system_username   = null;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no system_username');

        try {
            InstallationEnvFile::write($i, 'APP_KEY=x');
        } finally {
            @rmdir($dir);
        }
    }
}
