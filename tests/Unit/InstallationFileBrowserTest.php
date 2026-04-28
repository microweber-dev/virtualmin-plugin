<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filament\Clusters\Microweber\Pages\FileBrowser;
use App\Models\MicroweberInstallation;
use App\Services\InstallationFileBrowser;
use RuntimeException;
use Tests\TestCase;

class InstallationFileBrowserTest extends TestCase
{
    private string $sandboxRoot = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sandboxRoot = sys_get_temp_dir() . '/mw-fb-test-' . bin2hex(random_bytes(4));
        @mkdir($this->sandboxRoot . '/sub', 0755, true);
        file_put_contents($this->sandboxRoot . '/hello.txt', "hello world\n");
        file_put_contents($this->sandboxRoot . '/sub/inner.txt', "inner\n");
    }

    protected function tearDown(): void
    {
        // Walk + remove (no Filesystem facade dependency).
        $rii = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->sandboxRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($rii as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getRealPath()) : @unlink($f->getPathname());
        }
        @rmdir($this->sandboxRoot);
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

    // ----------------------------------------------------------------
    // resolveSandboxed — security-critical
    // ----------------------------------------------------------------

    public function test_resolves_root_when_relative_path_empty(): void
    {
        $abs = InstallationFileBrowser::resolveSandboxed($this->install(), '');
        $this->assertSame(realpath($this->sandboxRoot), $abs);
    }

    public function test_resolves_simple_subpath(): void
    {
        $abs = InstallationFileBrowser::resolveSandboxed($this->install(), 'sub/inner.txt');
        $this->assertSame(realpath($this->sandboxRoot . '/sub/inner.txt'), $abs);
    }

    public function test_rejects_dotdot_escape_attempt(): void
    {
        $this->expectException(RuntimeException::class);
        // The exception message is one of two — depending on whether
        // the parent path resolves on disk. Both indicate the same
        // outcome (caller cannot reach paths outside the sandbox).
        $this->expectExceptionMessageMatches('/(escapes|resolves outside) the install root/');

        InstallationFileBrowser::resolveSandboxed($this->install(), '../etc/passwd');
    }

    public function test_rejects_absolute_path_via_leading_slash(): void
    {
        // Leading-slash gets stripped (operators are editing
        // RELATIVE paths). The remaining path '/etc/passwd' →
        // 'etc/passwd' doesn't exist under the install root, AND
        // even its parent doesn't exist there, so resolveSandboxed
        // throws. Either way the operator can't reach /etc/passwd.
        $this->expectException(RuntimeException::class);
        InstallationFileBrowser::resolveSandboxed($this->install(), '/etc/passwd');
    }

    public function test_rejects_dotdot_traversal_inside_a_subpath(): void
    {
        $this->expectException(RuntimeException::class);
        InstallationFileBrowser::resolveSandboxed($this->install(), 'sub/../../outside.txt');
    }

    // ----------------------------------------------------------------
    // listDir / readFile — happy paths
    // ----------------------------------------------------------------

    public function test_list_dir_returns_dirs_first_then_files_alphabetical(): void
    {
        $rows = InstallationFileBrowser::listDir($this->install(), '');
        $names = array_column($rows, 'name');

        // 'sub' is a dir, 'hello.txt' is a file → dirs come first
        $this->assertSame('sub', $names[0]);
        $this->assertSame('hello.txt', $names[1]);
    }

    public function test_list_dir_throws_for_missing_path(): void
    {
        $this->expectException(RuntimeException::class);
        InstallationFileBrowser::listDir($this->install(), 'nonexistent-dir');
    }

    public function test_read_file_returns_contents(): void
    {
        $this->assertSame(
            "hello world\n",
            InstallationFileBrowser::readFile($this->install(), 'hello.txt'),
        );
    }

    public function test_read_file_throws_for_missing_file(): void
    {
        $this->expectException(RuntimeException::class);
        InstallationFileBrowser::readFile($this->install(), 'no-such-file.txt');
    }

    public function test_read_file_refuses_oversized_file(): void
    {
        $big = $this->sandboxRoot . '/big.txt';
        file_put_contents($big, str_repeat('x', InstallationFileBrowser::MAX_READ_BYTES + 1));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('too large to load');
        InstallationFileBrowser::readFile($this->install(), 'big.txt');
    }

    public function test_read_file_refuses_binary_content(): void
    {
        // NUL bytes in the first 8 KiB → flagged as binary by the
        // sniff fallback (and finfo, if present).
        file_put_contents($this->sandboxRoot . '/bin', "\x00\x01\x02binary\x00data");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a text file');
        InstallationFileBrowser::readFile($this->install(), 'bin');
    }

    // ----------------------------------------------------------------
    // FileBrowser::join / parent — pure helpers
    // ----------------------------------------------------------------

    public function test_join_handles_empty_base(): void
    {
        $this->assertSame('foo', FileBrowser::join('', 'foo'));
    }

    public function test_join_combines_base_and_segment(): void
    {
        $this->assertSame('a/b', FileBrowser::join('a', 'b'));
    }

    public function test_join_strips_extra_slashes(): void
    {
        $this->assertSame('a/b', FileBrowser::join('a/', '/b/'));
    }

    public function test_parent_of_root_is_root(): void
    {
        $this->assertSame('', FileBrowser::parent(''));
    }

    public function test_parent_of_top_level_is_root(): void
    {
        $this->assertSame('', FileBrowser::parent('foo'));
    }

    public function test_parent_of_nested_strips_last_segment(): void
    {
        $this->assertSame('a/b', FileBrowser::parent('a/b/c'));
    }
}
